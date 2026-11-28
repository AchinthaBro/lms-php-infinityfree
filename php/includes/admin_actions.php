<?php
/**
 * includes/admin_actions.php — Admin operations for the PHP LMS.
 *
 * Used by admin.php. Every function returns
 *   ['success' => bool, 'message' => string, ...extra]
 * (or a plain list for the list* functions) and never fails silently:
 * validation problems return success=false with a clear message, and
 * database errors are caught, logged and reported the same way.
 *
 * All SQL uses prepared statements; no user input is ever concatenated
 * into a query. Multi-step writes (reorder, duplicate) run in a
 * transaction. Scheduling uses the exact release_at supplied by the
 * form — never a silently shifted date.
 *
 * Assumed tables (see includes/db.php): users, batches, enrollments,
 * videos, video_progress.
 */

require_once __DIR__ . '/helpers.php';

const ADMIN_BATCH_STATUSES  = ['upcoming', 'active', 'completed', 'archived'];
const ADMIN_VIDEO_STATUSES  = ['draft', 'scheduled', 'published', 'archived'];
const ADMIN_VIDEO_LANGUAGES = ['Python', 'Java', 'General'];
const ADMIN_VIDEO_PROVIDERS = ['muse_ai', 'meta', 'direct', 'mock'];

// ---------------------------------------------------------------------------
// Result + validation helpers
// ---------------------------------------------------------------------------

function adminResult(bool $success, string $message, array $extra = []): array
{
    return array_merge(['success' => $success, 'message' => $message], $extra);
}

/**
 * Normalise a form datetime to MySQL 'Y-m-d H:i:s'.
 * Accepts 'Y-m-d H:i:s' and HTML datetime-local 'Y-m-d\TH:i' (and with seconds).
 * Returns null for empty input; returns false for an unparseable value.
 *
 * @param mixed $value
 * @return string|null|false
 */
function adminNormaliseDatetime($value)
{
    $value = trim((string) ($value ?? ''));
    if ($value === '') {
        return null;
    }

    foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d'] as $format) {
        $dt = DateTime::createFromFormat($format, $value);
        if ($dt !== false && $dt->format($format) === $value) {
            return $dt->format('Y-m-d H:i:s');
        }
    }

    return false;
}

/**
 * Normalise a form date to 'Y-m-d'. Null for empty input, false if invalid.
 *
 * @param mixed $value
 * @return string|null|false
 */
function adminNormaliseDate($value)
{
    $value = trim((string) ($value ?? ''));
    if ($value === '') {
        return null;
    }
    $dt = DateTime::createFromFormat('Y-m-d', $value);
    if ($dt === false || $dt->format('Y-m-d') !== $value) {
        return false;
    }
    return $value;
}

function adminUniqueSlug(PDO $pdo, string $baseSlug, string $table, ?int $excludeId = null): string
{
    $slug = $baseSlug;
    $i    = 2;
    while (true) {
        $sql    = "SELECT COUNT(*) FROM {$table} WHERE slug = :slug";
        $params = [':slug' => $slug];
        if ($excludeId !== null) {
            $sql .= ' AND id <> :id';
            $params[':id'] = $excludeId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        if ((int) $stmt->fetchColumn() === 0) {
            return $slug;
        }
        $slug = $baseSlug . '-' . $i;
        $i++;
    }
}

function adminBatchById(PDO $pdo, int $batchId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM batches WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $batchId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function adminVideoById(PDO $pdo, int $videoId): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM videos WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $videoId]);
    $row = $stmt->fetch();
    return $row === false ? null : $row;
}

function adminNextSessionNumber(PDO $pdo, int $batchId): int
{
    $stmt = $pdo->prepare('SELECT COALESCE(MAX(session_number), 0) + 1 FROM videos WHERE batch_id = :batch_id');
    $stmt->execute([':batch_id' => $batchId]);
    return (int) $stmt->fetchColumn();
}

// ---------------------------------------------------------------------------
// Batches
// ---------------------------------------------------------------------------

/**
 * @param array $data name (required), slug?, status?, description?, start_date?, end_date?
 * @param int|null $createdBy Admin user id, recorded when the schema supports it.
 */
function createBatch(PDO $pdo, array $data, ?int $createdBy = null): array
{
    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        return adminResult(false, 'Batch name is required.');
    }

    $status = (string) ($data['status'] ?? 'upcoming');
    if (!in_array($status, ADMIN_BATCH_STATUSES, true)) {
        return adminResult(false, 'Invalid batch status.');
    }

    $startDate = adminNormaliseDate($data['start_date'] ?? null);
    if ($startDate === false) {
        return adminResult(false, 'Start date must be a valid date (YYYY-MM-DD).');
    }
    $endDate = adminNormaliseDate($data['end_date'] ?? null);
    if ($endDate === false) {
        return adminResult(false, 'End date must be a valid date (YYYY-MM-DD).');
    }
    if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
        return adminResult(false, 'End date cannot be before the start date.');
    }

    $slug = slugify(trim((string) ($data['slug'] ?? '')) !== '' ? (string) $data['slug'] : $name);
    $slug = adminUniqueSlug($pdo, $slug, 'batches');

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO batches (name, slug, status, description, start_date, end_date)
             VALUES (:name, :slug, :status, :description, :start_date, :end_date)'
        );
        $stmt->execute([
            ':name'        => $name,
            ':slug'        => $slug,
            ':status'      => $status,
            ':description' => trim((string) ($data['description'] ?? '')) !== '' ? trim((string) $data['description']) : null,
            ':start_date'  => $startDate,
            ':end_date'    => $endDate,
        ]);
    } catch (PDOException $e) {
        error_log('createBatch DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not create the batch. Please try again.');
    }

    return adminResult(true, "Batch “{$name}” created.", ['batch_id' => (int) $pdo->lastInsertId()]);
}

/**
 * Update only the fields present in $data. Slug changes stay unique.
 */
function updateBatch(PDO $pdo, int $batchId, array $data): array
{
    $batch = adminBatchById($pdo, $batchId);
    if ($batch === null) {
        return adminResult(false, 'Batch not found.');
    }

    $fields = [];
    $params = [':id' => $batchId];

    if (array_key_exists('name', $data)) {
        $name = trim((string) $data['name']);
        if ($name === '') {
            return adminResult(false, 'Batch name cannot be empty.');
        }
        $fields[]        = 'name = :name';
        $params[':name'] = $name;
    }
    if (array_key_exists('slug', $data)) {
        $slug = slugify(trim((string) $data['slug']));
        if ($slug === '') {
            return adminResult(false, 'Batch slug cannot be empty.');
        }
        $fields[]        = 'slug = :slug';
        $params[':slug'] = adminUniqueSlug($pdo, $slug, 'batches', $batchId);
    }
    if (array_key_exists('status', $data)) {
        if (!in_array($data['status'], ADMIN_BATCH_STATUSES, true)) {
            return adminResult(false, 'Invalid batch status.');
        }
        $fields[]          = 'status = :status';
        $params[':status'] = $data['status'];
    }
    if (array_key_exists('description', $data)) {
        $desc = trim((string) $data['description']);
        $fields[]               = 'description = :description';
        $params[':description'] = $desc !== '' ? $desc : null;
    }
    if (array_key_exists('start_date', $data)) {
        $startDate = adminNormaliseDate($data['start_date']);
        if ($startDate === false) {
            return adminResult(false, 'Start date must be a valid date (YYYY-MM-DD).');
        }
        $fields[]              = 'start_date = :start_date';
        $params[':start_date'] = $startDate;
    }
    if (array_key_exists('end_date', $data)) {
        $endDate = adminNormaliseDate($data['end_date']);
        if ($endDate === false) {
            return adminResult(false, 'End date must be a valid date (YYYY-MM-DD).');
        }
        $fields[]            = 'end_date = :end_date';
        $params[':end_date'] = $endDate;
    }

    if ($fields === []) {
        return adminResult(false, 'Nothing to update.');
    }

    try {
        $stmt = $pdo->prepare('UPDATE batches SET ' . implode(', ', $fields) . ' WHERE id = :id');
        $stmt->execute($params);
    } catch (PDOException $e) {
        error_log('updateBatch DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not update the batch. Please try again.');
    }

    return adminResult(true, 'Batch updated.', ['batch_id' => $batchId]);
}

/**
 * Delete a batch. BLOCKED when any student is enrolled in it — remove
 * the enrolments first. Its videos (and their progress rows) are deleted
 * with it inside a transaction.
 */
function deleteBatch(PDO $pdo, int $batchId): array
{
    $batch = adminBatchById($pdo, $batchId);
    if ($batch === null) {
        return adminResult(false, 'Batch not found.');
    }

    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM enrollments WHERE batch_id = :batch_id');
        $stmt->execute([':batch_id' => $batchId]);
        $enrolled = (int) $stmt->fetchColumn();

        if ($enrolled > 0) {
            return adminResult(
                false,
                "Cannot delete “{$batch['name']}”: {$enrolled} student(s) are still enrolled. "
                . 'Remove their enrolments first.'
            );
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'DELETE FROM video_progress WHERE video_id IN (SELECT id FROM videos WHERE batch_id = :batch_id)'
        );
        $stmt->execute([':batch_id' => $batchId]);
        $stmt = $pdo->prepare('DELETE FROM videos WHERE batch_id = :batch_id');
        $stmt->execute([':batch_id' => $batchId]);
        $stmt = $pdo->prepare('DELETE FROM batches WHERE id = :id');
        $stmt->execute([':id' => $batchId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('deleteBatch DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not delete the batch. Please try again.');
    }

    return adminResult(true, "Batch “{$batch['name']}” deleted.", ['batch_id' => $batchId]);
}

// ---------------------------------------------------------------------------
// Videos
// ---------------------------------------------------------------------------

/**
 * @param array $data batch_id (required), title (required), session_number?,
 *   description?, language?, topic?, duration_seconds?, status?,
 *   release_at?, notes?, resources_url?, playback_url?, thumbnail_url?
 * release_at is stored EXACTLY as supplied ('' = null / immediate).
 */
function createVideo(PDO $pdo, array $data): array
{
    $batchId = (int) ($data['batch_id'] ?? 0);
    if ($batchId <= 0 || adminBatchById($pdo, $batchId) === null) {
        return adminResult(false, 'Please choose a valid batch for the video.');
    }

    $title = trim((string) ($data['title'] ?? ''));
    if ($title === '') {
        return adminResult(false, 'Video title is required.');
    }

    $status = (string) ($data['status'] ?? 'draft');
    if (!in_array($status, ADMIN_VIDEO_STATUSES, true)) {
        return adminResult(false, 'Invalid video status.');
    }

    $language = (string) ($data['language'] ?? 'General');
    if (!in_array($language, ADMIN_VIDEO_LANGUAGES, true)) {
        return adminResult(false, 'Language must be Python, Java or General.');
    }

    $provider = (string) ($data['provider'] ?? 'direct');
    if (!in_array($provider, ADMIN_VIDEO_PROVIDERS, true)) {
        $provider = 'direct';
    }
    $providerVideoId = trim((string) ($data['provider_video_id'] ?? ''));

    $releaseAt = adminNormaliseDatetime($data['release_at'] ?? null);
    if ($releaseAt === false) {
        return adminResult(false, 'Release date/time is not valid. Use the date-time picker value as-is.');
    }

    $duration = $data['duration_seconds'] ?? null;
    if ($duration !== null && $duration !== '') {
        if (!is_numeric($duration) || (int) $duration < 0) {
            return adminResult(false, 'Duration must be a non-negative number of seconds.');
        }
        $duration = (int) $duration;
    } else {
        $duration = null;
    }

    $sessionNumber = $data['session_number'] ?? null;
    if ($sessionNumber !== null && $sessionNumber !== '') {
        if (!is_numeric($sessionNumber) || (int) $sessionNumber < 1) {
            return adminResult(false, 'Session number must be a positive whole number.');
        }
        $sessionNumber = (int) $sessionNumber;
    } else {
        $sessionNumber = adminNextSessionNumber($pdo, $batchId);
    }

    try {
        $stmt = $pdo->prepare(
            'INSERT INTO videos
               (batch_id, session_number, title, description, language, topic,
                duration_seconds, status, release_at, notes, resources_url, playback_url, thumbnail_url,
                provider, provider_video_id)
             VALUES
               (:batch_id, :session_number, :title, :description, :language, :topic,
                :duration_seconds, :status, :release_at, :notes, :resources_url, :playback_url, :thumbnail_url,
                :provider, :provider_video_id)'
        );
        $stmt->execute([
            ':batch_id'        => $batchId,
            ':session_number'  => $sessionNumber,
            ':title'           => $title,
            ':description'     => trim((string) ($data['description'] ?? '')) !== '' ? trim((string) $data['description']) : null,
            ':language'        => $language,
            ':topic'           => trim((string) ($data['topic'] ?? '')) !== '' ? trim((string) $data['topic']) : null,
            ':duration_seconds' => $duration,
            ':status'          => $status,
            ':release_at'      => $releaseAt,
            ':notes'           => trim((string) ($data['notes'] ?? '')) !== '' ? trim((string) $data['notes']) : null,
            ':resources_url'   => trim((string) ($data['resources_url'] ?? '')) !== '' ? trim((string) $data['resources_url']) : null,
            ':playback_url'    => trim((string) ($data['playback_url'] ?? '')) !== '' ? trim((string) $data['playback_url']) : null,
            ':thumbnail_url'   => trim((string) ($data['thumbnail_url'] ?? '')) !== '' ? trim((string) $data['thumbnail_url']) : null,
            ':provider'        => $provider,
            ':provider_video_id' => $providerVideoId !== '' ? $providerVideoId : null,
        ]);
    } catch (PDOException $e) {
        error_log('createVideo DB error: ' . $e->getMessage());
        if ($e->getCode() === '23000') {
            return adminResult(false, "Session number {$sessionNumber} is already used in this batch.");
        }
        return adminResult(false, 'Could not create the video. Please try again.');
    }

    return adminResult(true, "Video “{$title}” created.", ['video_id' => (int) $pdo->lastInsertId()]);
}

/**
 * Update only the fields present in $data. release_at is stored EXACTLY
 * as supplied; pass '' to clear it (immediate release when published).
 */
function updateVideo(PDO $pdo, int $videoId, array $data): array
{
    $video = adminVideoById($pdo, $videoId);
    if ($video === null) {
        return adminResult(false, 'Video not found.');
    }

    $fields = [];
    $params = [':id' => $videoId];

    if (array_key_exists('batch_id', $data)) {
        $batchId = (int) $data['batch_id'];
        if ($batchId <= 0 || adminBatchById($pdo, $batchId) === null) {
            return adminResult(false, 'Please choose a valid batch for the video.');
        }
        $fields[]            = 'batch_id = :batch_id';
        $params[':batch_id'] = $batchId;
    }
    if (array_key_exists('session_number', $data)) {
        if (!is_numeric($data['session_number']) || (int) $data['session_number'] < 1) {
            return adminResult(false, 'Session number must be a positive whole number.');
        }
        $fields[]                 = 'session_number = :session_number';
        $params[':session_number'] = (int) $data['session_number'];
    }
    if (array_key_exists('title', $data)) {
        $title = trim((string) $data['title']);
        if ($title === '') {
            return adminResult(false, 'Video title cannot be empty.');
        }
        $fields[]        = 'title = :title';
        $params[':title'] = $title;
    }
    foreach (['description', 'topic', 'notes', 'resources_url', 'playback_url', 'thumbnail_url', 'provider_video_id'] as $col) {
        if (array_key_exists($col, $data)) {
            $val = trim((string) $data[$col]);
            $fields[]         = "{$col} = :{$col}";
            $params[":{$col}"] = $val !== '' ? $val : null;
        }
    }
    if (array_key_exists('language', $data)) {
        if (!in_array($data['language'], ADMIN_VIDEO_LANGUAGES, true)) {
            return adminResult(false, 'Language must be Python, Java or General.');
        }
        $fields[]            = 'language = :language';
        $params[':language'] = $data['language'];
    }
    if (array_key_exists('provider', $data)) {
        $provider = (string) $data['provider'];
        if (!in_array($provider, ADMIN_VIDEO_PROVIDERS, true)) {
            return adminResult(false, 'Provider must be muse_ai, meta, direct or mock.');
        }
        $fields[]            = 'provider = :provider';
        $params[':provider'] = $provider;
    }
    if (array_key_exists('duration_seconds', $data)) {
        $duration = $data['duration_seconds'];
        if ($duration === null || $duration === '') {
            $duration = null;
        } elseif (!is_numeric($duration) || (int) $duration < 0) {
            return adminResult(false, 'Duration must be a non-negative number of seconds.');
        } else {
            $duration = (int) $duration;
        }
        $fields[]                    = 'duration_seconds = :duration_seconds';
        $params[':duration_seconds'] = $duration;
    }
    if (array_key_exists('status', $data)) {
        if (!in_array($data['status'], ADMIN_VIDEO_STATUSES, true)) {
            return adminResult(false, 'Invalid video status.');
        }
        $fields[]          = 'status = :status';
        $params[':status'] = $data['status'];
    }
    if (array_key_exists('release_at', $data)) {
        $releaseAt = adminNormaliseDatetime($data['release_at']);
        if ($releaseAt === false) {
            return adminResult(false, 'Release date/time is not valid. Use the date-time picker value as-is.');
        }
        $fields[]              = 'release_at = :release_at';
        $params[':release_at'] = $releaseAt;
    }

    if ($fields === []) {
        return adminResult(false, 'Nothing to update.');
    }

    try {
        $stmt = $pdo->prepare('UPDATE videos SET ' . implode(', ', $fields) . ' WHERE id = :id');
        $stmt->execute($params);
    } catch (PDOException $e) {
        error_log('updateVideo DB error: ' . $e->getMessage());
        if ($e->getCode() === '23000') {
            return adminResult(false, 'That session number is already used in this batch.');
        }
        return adminResult(false, 'Could not update the video. Please try again.');
    }

    return adminResult(true, 'Video updated.', ['video_id' => $videoId]);
}

function deleteVideo(PDO $pdo, int $videoId): array
{
    $video = adminVideoById($pdo, $videoId);
    if ($video === null) {
        return adminResult(false, 'Video not found.');
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('DELETE FROM video_progress WHERE video_id = :id');
        $stmt->execute([':id' => $videoId]);
        $stmt = $pdo->prepare('DELETE FROM videos WHERE id = :id');
        $stmt->execute([':id' => $videoId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('deleteVideo DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not delete the video. Please try again.');
    }

    return adminResult(true, "Video “{$video['title']}” deleted.", ['video_id' => $videoId]);
}

/**
 * Move a video one step up or down within its batch by swapping
 * session_number with its neighbour. $direction is 'up' or 'down'.
 * The swap uses a temporary out-of-range number inside a transaction
 * so the UNIQUE(batch_id, session_number) key is never violated.
 */
function reorderVideo(PDO $pdo, int $videoId, string $direction): array
{
    if ($direction !== 'up' && $direction !== 'down') {
        return adminResult(false, 'Direction must be “up” or “down”.');
    }

    $video = adminVideoById($pdo, $videoId);
    if ($video === null) {
        return adminResult(false, 'Video not found.');
    }

    $operator = $direction === 'up' ? '<' : '>';
    $order    = $direction === 'up' ? 'DESC' : 'ASC';

    try {
        $stmt = $pdo->prepare(
            "SELECT * FROM videos
              WHERE batch_id = :batch_id AND session_number {$operator} :session_number
              ORDER BY session_number {$order} LIMIT 1"
        );
        $stmt->execute([
            ':batch_id'       => (int) $video['batch_id'],
            ':session_number' => (int) $video['session_number'],
        ]);
        $neighbour = $stmt->fetch();

        if ($neighbour === false) {
            return adminResult(false, 'That video is already at the ' . ($direction === 'up' ? 'top' : 'bottom') . ' of its batch.');
        }

        $pdo->beginTransaction();
        // Temporary number above every session in the batch: unique by construction.
        $stmt = $pdo->prepare('SELECT COALESCE(MAX(session_number), 0) + 1 FROM videos WHERE batch_id = :batch_id');
        $stmt->execute([':batch_id' => (int) $video['batch_id']]);
        $temp = (int) $stmt->fetchColumn();

        $stmt = $pdo->prepare('UPDATE videos SET session_number = :n WHERE id = :id');
        $stmt->execute([':n' => $temp, ':id' => $videoId]);
        $stmt->execute([':n' => (int) $video['session_number'], ':id' => (int) $neighbour['id']]);
        $stmt->execute([':n' => (int) $neighbour['session_number'], ':id' => $videoId]);
        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('reorderVideo DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not reorder the video. Please try again.');
    }

    return adminResult(true, 'Video moved ' . $direction . '.', ['video_id' => $videoId]);
}

function publishVideo(PDO $pdo, int $videoId): array
{
    $video = adminVideoById($pdo, $videoId);
    if ($video === null) {
        return adminResult(false, 'Video not found.');
    }

    try {
        $stmt = $pdo->prepare("UPDATE videos SET status = 'published' WHERE id = :id");
        $stmt->execute([':id' => $videoId]);
    } catch (PDOException $e) {
        error_log('publishVideo DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not publish the video. Please try again.');
    }

    // A future release_at still gates visibility for students (drip) —
    // publishing does not move or clear the release time.
    return adminResult(true, "Video “{$video['title']}” published.", ['video_id' => $videoId]);
}

/**
 * Schedule a video for the EXACT release time supplied — the value is
 * stored verbatim (after format normalisation only). It is never shifted
 * by any number of days.
 */
function scheduleVideo(PDO $pdo, int $videoId, string $releaseAt): array
{
    $video = adminVideoById($pdo, $videoId);
    if ($video === null) {
        return adminResult(false, 'Video not found.');
    }

    $normalised = adminNormaliseDatetime($releaseAt);
    if ($normalised === false || $normalised === null) {
        return adminResult(false, 'A valid release date/time is required to schedule a video.');
    }

    try {
        $stmt = $pdo->prepare(
            "UPDATE videos SET status = 'scheduled', release_at = :release_at WHERE id = :id"
        );
        $stmt->execute([':release_at' => $normalised, ':id' => $videoId]);
    } catch (PDOException $e) {
        error_log('scheduleVideo DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not schedule the video. Please try again.');
    }

    return adminResult(
        true,
        "Video “{$video['title']}” scheduled for {$normalised}.",
        ['video_id' => $videoId, 'release_at' => $normalised]
    );
}

function archiveVideo(PDO $pdo, int $videoId): array
{
    $video = adminVideoById($pdo, $videoId);
    if ($video === null) {
        return adminResult(false, 'Video not found.');
    }

    try {
        $stmt = $pdo->prepare("UPDATE videos SET status = 'archived' WHERE id = :id");
        $stmt->execute([':id' => $videoId]);
    } catch (PDOException $e) {
        error_log('archiveVideo DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not archive the video. Please try again.');
    }

    return adminResult(true, "Video “{$video['title']}” archived.", ['video_id' => $videoId]);
}

/**
 * Publish every draft video in a batch at once. Existing release_at
 * values are left untouched, so a future-dated draft stays drip-gated
 * for students until its release time. Returns the number published.
 */
function publishAllDrafts(PDO $pdo, int $batchId): array
{
    $batch = adminBatchById($pdo, $batchId);
    if ($batch === null) {
        return adminResult(false, 'Batch not found.');
    }

    try {
        $stmt = $pdo->prepare(
            "UPDATE videos SET status = 'published' WHERE batch_id = :batch_id AND status = 'draft'"
        );
        $stmt->execute([':batch_id' => $batchId]);
        $count = $stmt->rowCount();
    } catch (PDOException $e) {
        error_log('publishAllDrafts DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not publish the drafts. Please try again.');
    }

    return adminResult(
        true,
        $count === 0
            ? "No drafts to publish in “{$batch['name']}”."
            : "{$count} draft video(s) published in “{$batch['name']}”.",
        ['batch_id' => $batchId, 'count' => $count]
    );
}

/**
 * Clone a batch and all of its videos. The copy starts as 'upcoming'
 * with a unique slug, and every copied video starts as a 'draft' so
 * nothing becomes visible to students by accident. Release times and
 * session numbers are copied as-is.
 */
function duplicateBatch(PDO $pdo, int $batchId, ?string $newName = null): array
{
    $batch = adminBatchById($pdo, $batchId);
    if ($batch === null) {
        return adminResult(false, 'Batch not found.');
    }

    $name = trim((string) ($newName ?? ''));
    if ($name === '') {
        $name = $batch['name'] . ' (Copy)';
    }
    $slug = adminUniqueSlug($pdo, slugify($name), 'batches');

    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare(
            "INSERT INTO batches (name, slug, status, description, start_date, end_date)
             VALUES (:name, :slug, 'upcoming', :description, :start_date, :end_date)"
        );
        $stmt->execute([
            ':name'        => $name,
            ':slug'        => $slug,
            ':description' => $batch['description'],
            ':start_date'  => $batch['start_date'],
            ':end_date'    => $batch['end_date'],
        ]);
        $newBatchId = (int) $pdo->lastInsertId();

        $stmt = $pdo->prepare(
            'SELECT * FROM videos WHERE batch_id = :batch_id ORDER BY session_number ASC'
        );
        $stmt->execute([':batch_id' => $batchId]);
        $videos = $stmt->fetchAll();

        $insert = $pdo->prepare(
            'INSERT INTO videos
               (batch_id, session_number, title, description, language, topic,
                duration_seconds, status, release_at, notes, resources_url, playback_url, thumbnail_url,
                provider, provider_video_id, sync_status)
             VALUES
               (:batch_id, :session_number, :title, :description, :language, :topic,
                :duration_seconds, :status, :release_at, :notes, :resources_url, :playback_url, :thumbnail_url,
                :provider, :provider_video_id, :sync_status)'
        );
        foreach ($videos as $v) {
            $insert->execute([
                ':batch_id'        => $newBatchId,
                ':session_number'  => (int) $v['session_number'],
                ':title'           => $v['title'],
                ':description'     => $v['description'],
                ':language'        => $v['language'],
                ':topic'           => $v['topic'],
                ':duration_seconds' => $v['duration_seconds'],
                ':status'          => 'draft',
                ':release_at'      => $v['release_at'],
                ':notes'           => $v['notes'],
                ':resources_url'   => $v['resources_url'],
                ':playback_url'    => $v['playback_url'],
                ':thumbnail_url'   => $v['thumbnail_url'],
                ':provider'        => $v['provider'],
                ':provider_video_id' => $v['provider_video_id'],
                ':sync_status'     => $v['sync_status'],
            ]);
        }

        $pdo->commit();
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log('duplicateBatch DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not duplicate the batch. Please try again.');
    }

    return adminResult(
        true,
        "Batch duplicated as “{$name}” with " . count($videos) . ' video(s) saved as drafts.',
        ['batch_id' => $newBatchId, 'video_count' => count($videos)]
    );
}

// ---------------------------------------------------------------------------
// Enrolments / access grants
// ---------------------------------------------------------------------------

/**
 * Enrol a student in a batch. This is the ONLY way a student gains
 * access to a batch's videos; there is no implicit access.
 */
function enrolStudent(PDO $pdo, int $userId, int $batchId, ?int $grantedBy = null): array
{
    if ($userId <= 0 || $batchId <= 0) {
        return adminResult(false, 'A valid student and batch are required.');
    }

    try {
        $stmt = $pdo->prepare('SELECT id, email, name AS full_name, role FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $user = $stmt->fetch();
        if ($user === false) {
            return adminResult(false, 'Student not found.');
        }
        if ($user['role'] !== 'student') {
            return adminResult(false, 'Only students can be enrolled in a batch.');
        }
        if (adminBatchById($pdo, $batchId) === null) {
            return adminResult(false, 'Batch not found.');
        }

        $stmt = $pdo->prepare(
            'INSERT INTO enrollments (user_id, batch_id, granted_by) VALUES (:user_id, :batch_id, :granted_by)'
        );
        $stmt->execute([
            ':user_id'    => $userId,
            ':batch_id'   => $batchId,
            ':granted_by' => $grantedBy,
        ]);
    } catch (PDOException $e) {
        error_log('enrolStudent DB error: ' . $e->getMessage());
        if ($e->getCode() === '23000') {
            return adminResult(false, 'That student is already enrolled in this batch.');
        }
        return adminResult(false, 'Could not enrol the student. Please try again.');
    }

    $label = !empty($user['full_name']) ? $user['full_name'] : $user['email'];
    return adminResult(true, "{$label} enrolled.", ['user_id' => $userId, 'batch_id' => $batchId]);
}

/**
 * Explicitly grant a student access to an additional batch (e.g. a
 * cross-batch grant). Identical to enrolment: one enrollments row.
 */
function grantAccess(PDO $pdo, int $userId, int $batchId, ?int $grantedBy = null): array
{
    return enrolStudent($pdo, $userId, $batchId, $grantedBy);
}

/**
 * Revoke a student's access to one batch (delete the enrolment row).
 */
function revokeAccess(PDO $pdo, int $userId, int $batchId): array
{
    try {
        $stmt = $pdo->prepare(
            'DELETE FROM enrollments WHERE user_id = :user_id AND batch_id = :batch_id'
        );
        $stmt->execute([':user_id' => $userId, ':batch_id' => $batchId]);
        if ($stmt->rowCount() === 0) {
            return adminResult(false, 'That student is not enrolled in this batch.');
        }
    } catch (PDOException $e) {
        error_log('revokeAccess DB error: ' . $e->getMessage());
        return adminResult(false, 'Could not revoke access. Please try again.');
    }

    return adminResult(true, 'Access revoked.', ['user_id' => $userId, 'batch_id' => $batchId]);
}

/** Alias of revokeAccess(): remove a student's enrolment from a batch. */
function removeEnrolment(PDO $pdo, int $userId, int $batchId): array
{
    return revokeAccess($pdo, $userId, $batchId);
}

// ---------------------------------------------------------------------------
// Lists (admin views — no student-isolation filter here; admins see all)
// ---------------------------------------------------------------------------

/**
 * All batches, each with student and video counts, oldest first.
 */
function listBatches(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT b.*,
                (SELECT COUNT(*) FROM enrollments e WHERE e.batch_id = b.id) AS student_count,
                (SELECT COUNT(*) FROM videos v WHERE v.batch_id = b.id) AS video_count
           FROM batches b
          ORDER BY b.created_at ASC, b.id ASC'
    );
    return $stmt->fetchAll();
}

/**
 * All videos of one batch (any status), in session order.
 */
function listVideosForBatch(PDO $pdo, int $batchId): array
{
    $stmt = $pdo->prepare(
        'SELECT * FROM videos WHERE batch_id = :batch_id ORDER BY session_number ASC, id ASC'
    );
    $stmt->execute([':batch_id' => $batchId]);
    return $stmt->fetchAll();
}

/**
 * Students (role = 'student'). With $batchId, only students enrolled
 * in that batch. Each row carries a comma-separated list of their
 * enrolled batch names.
 */
function listStudents(PDO $pdo, ?int $batchId = null): array
{
    if ($batchId !== null) {
        $stmt = $pdo->prepare(
            'SELECT u.id, u.email, u.name AS full_name, u.created_at,
                    GROUP_CONCAT(b.name ORDER BY b.name SEPARATOR \', \') AS batch_names
               FROM users u
               JOIN enrollments e ON e.user_id = u.id
               JOIN batches b ON b.id = e.batch_id
              WHERE u.role = \'student\' AND e.batch_id = :batch_id
              GROUP BY u.id, u.email, u.name, u.created_at
              ORDER BY u.name ASC, u.email ASC'
        );
        $stmt->execute([':batch_id' => $batchId]);
    } else {
        $stmt = $pdo->query(
            'SELECT u.id, u.email, u.name AS full_name, u.created_at,
                    GROUP_CONCAT(b.name ORDER BY b.name SEPARATOR \', \') AS batch_names
               FROM users u
               LEFT JOIN enrollments e ON e.user_id = u.id
               LEFT JOIN batches b ON b.id = e.batch_id
              WHERE u.role = \'student\'
              GROUP BY u.id, u.email, u.name, u.created_at
              ORDER BY u.name ASC, u.email ASC'
        );
    }
    return $stmt->fetchAll();
}
