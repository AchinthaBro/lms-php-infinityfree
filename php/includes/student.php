<?php
/**
 * includes/student.php — Student-side video access for the PHP LMS.
 *
 * STRICT BATCH ISOLATION: every video query in this file joins
 * enrollments and requires ALL of:
 *   (a) an enrollments row for this student and the video's batch,
 *   (b) videos.status = 'published', and
 *   (c) videos.release_at IS NULL OR videos.release_at <= NOW().
 * There is no query path here that returns a video without those
 * three conditions. Draft / scheduled / archived / future-dated videos
 * and videos from batches the student is not enrolled in are invisible.
 *
 * Progress writes (markComplete / saveProgress) re-check entitlement
 * with videoEntitled() before touching video_progress, so a student
 * cannot record progress for a video they cannot see.
 *
 * All SQL uses prepared statements. Assumed tables (see includes/db.php):
 * users, batches, enrollments, videos, video_progress.
 */

require_once __DIR__ . '/helpers.php';

/**
 * The isolation fragment shared by every student video query.
 * $videoAlias is the alias of the videos table in the query.
 */
function studentVideoConditions(string $videoAlias = 'v'): string
{
    return "{$videoAlias}.status = 'published' "
        . "AND ({$videoAlias}.release_at IS NULL OR {$videoAlias}.release_at <= NOW())";
}

/**
 * All videos this student may watch right now: published, due, and in
 * a batch they are enrolled in. Ordered by batch, then session number.
 * Each row carries batch_name / batch_slug and the student's progress
 * (completed, watched_percent 0–100, null progress = not started).
 * watched_seconds is derived from watched_percent and duration_seconds
 * for callers that need seconds; the database stores watched_percent
 * only (see database.sql / setup.php).
 *
 * @param int|null $batchId Optional: restrict to one enrolled batch.
 * @return array<int, array>
 */
function getStudentVideos(PDO $pdo, int $userId, ?int $batchId = null): array
{
    $sql = 'SELECT v.*, b.name AS batch_name, b.slug AS batch_slug,
                   p.completed AS progress_completed,
                   p.watched_percent AS progress_watched_percent
              FROM videos v
              JOIN batches b ON b.id = v.batch_id
              JOIN enrollments e ON e.batch_id = v.batch_id AND e.user_id = :user_id
              LEFT JOIN video_progress p ON p.video_id = v.id AND p.user_id = :user_id2
             WHERE ' . studentVideoConditions('v');

    $params = [':user_id' => $userId, ':user_id2' => $userId];

    if ($batchId !== null) {
        $sql .= ' AND v.batch_id = :batch_id';
        $params[':batch_id'] = $batchId;
    }

    $sql .= ' ORDER BY b.created_at ASC, b.id ASC, v.session_number ASC, v.id ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $videos = $stmt->fetchAll();

    foreach ($videos as &$video) {
        $percent = !empty($video['progress_completed'])
            ? 100
            : (int) ($video['progress_watched_percent'] ?? 0);
        $percent = max(0, min(100, $percent));
        $duration = isset($video['duration_seconds']) && (int) $video['duration_seconds'] > 0
            ? (int) $video['duration_seconds'] : null;
        $video['completed']       = !empty($video['progress_completed']);
        $video['watched_percent'] = $percent;
        $video['watched_seconds'] = $duration !== null
            ? (int) round($duration * $percent / 100) : 0;
        $video['percent']         = (float) $percent;
        unset($video['progress_completed'], $video['progress_watched_percent']);
    }
    unset($video);

    return $videos;
}

/**
 * Batches this student is enrolled in, each with counts of the videos
 * currently available to them and how many they have completed.
 *
 * @return array<int, array> Rows: batch columns + available_count + completed_count.
 */
function getStudentBatches(PDO $pdo, int $userId): array
{
    $stmt = $pdo->prepare(
        'SELECT b.*,
                (SELECT COUNT(*) FROM videos v
                  WHERE v.batch_id = b.id AND ' . studentVideoConditions('v') . ') AS available_count,
                (SELECT COUNT(*) FROM videos v
                  JOIN video_progress p ON p.video_id = v.id AND p.user_id = :user_id2 AND p.completed = 1
                  WHERE v.batch_id = b.id AND ' . studentVideoConditions('v') . ') AS completed_count
           FROM batches b
           JOIN enrollments e ON e.batch_id = b.id AND e.user_id = :user_id3
          ORDER BY b.created_at ASC, b.id ASC'
    );
    $stmt->execute([':user_id' => $userId, ':user_id2' => $userId, ':user_id3' => $userId]);
    return $stmt->fetchAll();
}

/**
 * The next video this student has not finished: the first available
 * (published, due, enrolled batch) video with no completed progress
 * row, in batch/session order. Returns null when everything available
 * is complete, or when the student has no available videos.
 */
function getNextUnfinished(PDO $pdo, int $userId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT v.*, b.name AS batch_name, b.slug AS batch_slug
           FROM videos v
           JOIN batches b ON b.id = v.batch_id
           JOIN enrollments e ON e.batch_id = v.batch_id AND e.user_id = :user_id
           LEFT JOIN video_progress p ON p.video_id = v.id AND p.user_id = :user_id2
          WHERE ' . studentVideoConditions('v') . '
            AND (p.completed IS NULL OR p.completed = 0)
          ORDER BY b.created_at ASC, b.id ASC, v.session_number ASC, v.id ASC
          LIMIT 1'
    );
    $stmt->execute([':user_id' => $userId, ':user_id2' => $userId]);
    $row = $stmt->fetch();

    return $row === false ? null : $row;
}

/**
 * True when this student is entitled to watch this video right now:
 * enrolled in its batch, status published, release due (or unset).
 * Used to gate progress writes and the stream endpoint.
 */
function videoEntitled(PDO $pdo, int $userId, int $videoId): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM videos v
          JOIN enrollments e ON e.batch_id = v.batch_id AND e.user_id = :user_id
         WHERE v.id = :video_id AND ' . studentVideoConditions('v')
    );
    $stmt->execute([':user_id' => $userId, ':video_id' => $videoId]);
    return (int) $stmt->fetchColumn() > 0;
}

/**
 * Mark a video complete for a student. Entitlement is checked first:
 * a video the student cannot see cannot be marked complete.
 *
 * @return array{success:bool, message:string, video_id?:int}
 */
function markComplete(PDO $pdo, int $userId, int $videoId): array
{
    if ($videoId <= 0) {
        return ['success' => false, 'message' => 'Invalid video.'];
    }

    if (!videoEntitled($pdo, $userId, $videoId)) {
        return ['success' => false, 'message' => 'You do not have access to this video.'];
    }

    try {
        // Completed = 100% watched. The schema stores watched_percent
        // (not watched_seconds); seconds are derived from percent.
        $stmt = $pdo->prepare(
            'INSERT INTO video_progress (user_id, video_id, watched_percent, completed)
             VALUES (:user_id, :video_id, 100, 1)
             ON DUPLICATE KEY UPDATE watched_percent = 100, completed = 1'
        );
        $stmt->execute([
            ':user_id'  => $userId,
            ':video_id' => $videoId,
        ]);
    } catch (PDOException $e) {
        error_log('markComplete DB error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Could not save your progress. Please try again.'];
    }

    return ['success' => true, 'message' => 'Video marked complete.', 'video_id' => $videoId];
}

/**
 * Save watch progress for a student: $percent is 0–100 (clamped).
 * Entitlement is checked first. watched_percent is stored as given;
 * completed is set at 100%. Safe to call repeatedly (heartbeat / AJAX):
 * it upserts one row.
 *
 * @param float|int $percent
 * @return array{success:bool, message:string, video_id?:int, percent?:float, completed?:bool}
 */
function saveProgress(PDO $pdo, int $userId, int $videoId, $percent): array
{
    if ($videoId <= 0) {
        return ['success' => false, 'message' => 'Invalid video.'];
    }

    $percent = max(0.0, min(100.0, (float) $percent));

    if (!videoEntitled($pdo, $userId, $videoId)) {
        return ['success' => false, 'message' => 'You do not have access to this video.'];
    }

    $completed = $percent >= 100.0;

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO video_progress (user_id, video_id, watched_percent, completed)
             VALUES (:user_id, :video_id, :watched_percent, :completed)
             ON DUPLICATE KEY UPDATE watched_percent = VALUES(watched_percent), completed = VALUES(completed)'
        );
        $stmt->execute([
            ':user_id'        => $userId,
            ':video_id'       => $videoId,
            ':watched_percent' => (int) round($percent),
            ':completed'      => $completed ? 1 : 0,
        ]);
    } catch (PDOException $e) {
        error_log('saveProgress DB error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Could not save your progress. Please try again.'];
    }

    return [
        'success'   => true,
        'message'   => 'Progress saved.',
        'video_id'  => $videoId,
        'percent'   => $percent,
        'completed' => $completed,
    ];
}

/**
 * One student's progress row for one video, or null when not started.
 * (No entitlement filter here: callers already hold an entitled video.)
 * watched_seconds is derived from watched_percent and the video's
 * duration_seconds (0 when the duration is unknown).
 */
function getStudentProgress(PDO $pdo, int $userId, int $videoId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT p.user_id, p.video_id, p.watched_percent, p.completed, p.updated_at,
                v.duration_seconds
           FROM video_progress p
           JOIN videos v ON v.id = p.video_id
          WHERE p.user_id = :user_id AND p.video_id = :video_id LIMIT 1'
    );
    $stmt->execute([':user_id' => $userId, ':video_id' => $videoId]);
    $row = $stmt->fetch();
    if ($row === false) {
        return null;
    }
    $percent = !empty($row['completed']) ? 100 : (int) ($row['watched_percent'] ?? 0);
    $row['percent'] = (float) max(0, min(100, $percent));
    $duration = isset($row['duration_seconds']) && (int) $row['duration_seconds'] > 0
        ? (int) $row['duration_seconds'] : null;
    $row['watched_seconds'] = $duration !== null
        ? (int) round($duration * $row['percent'] / 100) : 0;
    return $row;
}

/**
 * Percent watched (0–100) from watched seconds and total duration.
 * Completed forces 100; unknown duration yields 0 unless completed.
 */
function studentPercent(int $watchedSeconds, $durationSeconds, bool $completed): float
{
    if ($completed) {
        return 100.0;
    }
    if ($durationSeconds === null || (int) $durationSeconds <= 0) {
        return 0.0;
    }
    return max(0.0, min(100.0, $watchedSeconds / (int) $durationSeconds * 100));
}
