<?php
/**
 * player.php — Standalone lesson player (separate file, NOT inline).
 * URL: player.php?video=<id>  — never a raw video URL from the user.
 *
 * Backend used: includes/auth.php (session), includes/db.php (db()),
 * includes/video.php (playbackInfo(), generateStreamToken(),
 *   extractYouTubeId(), extractVimeoId(), extractFacebookVideoId()),
 * includes/student.php (videoEntitled()).
 *
 * Safety model (honest note — this is NOT DRM):
 *  - The raw playback URL NEVER appears in this page's HTML, view-source,
 *    iframe src, or any download link. Students only ever see
 *    player.php?video=<id> and stream.php?token=<short-lived token>.
 *  - Direct files are served through stream.php with a signed,
 *    user-bound, 2-hour HMAC token (generateStreamToken, APP_SECRET from
 *    config.php — setup.php generates a random one on install).
 *    stream.php never redirects to or reveals the real file URL.
 *  - YouTube/Vimeo are embedded by server-resolved video ID only
 *    (rel=0, modestbranding=1; Vimeo byline/title/portrait off).
 *  - The <video> element has controlsList="nodownload", no native
 *    controls, and the context menu is disabled (player.js). A
 *    determined user can still capture a stream from their browser —
 *    this hides the URL and blocks casual downloading/sharing.
 *
 * Access is verified before anything renders: the viewer must be
 * logged in AND (be an admin, OR videoEntitled() is true — enrolled in
 * the video's batch AND published AND release_at null or due).
 * Admins may preview any video in any state.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/video.php';
require_once __DIR__ . '/includes/student.php';

if (!function_exists('lms_current_user')) {
    function lms_current_user(): ?array
    {
        if (!empty($_SESSION['user']) && is_array($_SESSION['user'])) {
            $u = $_SESSION['user'];
            $u['name'] = $u['name'] ?? $u['full_name'] ?? (string) ($_SESSION['user_name'] ?? '');
            $u['full_name'] = $u['name'];
            return $u;
        }
        if (function_exists('currentUser')) {
            try { $u = currentUser(); } catch (Throwable $e) { $u = null; }
            if (is_array($u) && !empty($u)) {
                $u['name'] = $u['full_name'] ?? $u['name'] ?? '';
                $u['full_name'] = $u['name'];
                return $u;
            }
        }
        if (!empty($_SESSION['user_id'])) {
            $name = (string) ($_SESSION['user_name'] ?? '');
            return [
                'id' => (int) $_SESSION['user_id'],
                'email' => (string) ($_SESSION['user_email'] ?? ''),
                'name' => $name, 'full_name' => $name,
                'role' => (string) ($_SESSION['user_role'] ?? 'student'),
            ];
        }
        return null;
    }
}
if (!function_exists('lms_stream_secret')) {
    /** APP_SECRET from config.php; session-bound fallback if not set yet. */
    function lms_stream_secret(): string
    {
        if (defined('APP_SECRET') && APP_SECRET !== '') { return (string) APP_SECRET; }
        $env = getenv('APP_SECRET');
        if (is_string($env) && $env !== '') { return $env; }
        // Same fallback as stream.php: tokens then only validate inside
        // the same login session and expire in 2 hours. Run setup.php so
        // config.php gets a real random APP_SECRET.
        return 'session-fallback:' . session_id();
    }
}
if (!function_exists('lms_resolve_playback')) {
    /**
     * Classify a video row for the player using includes/video.php
     * playbackInfo() when available (kind iframe/file/none + normalised
     * URL), then reduce the normalised URL to a bare provider ID.
     * Returns ['mode' => 'file|youtube|vimeo|facebook|none', ...ids,
     * 'label' => string]. The file URL is internal only — player.php
     * turns it into a stream.php token; it is never printed.
     */
    function lms_resolve_playback(array $video): array
    {
        $raw = trim((string) ($video['playback_url'] ?? ''));
        $provider = (string) ($video['provider'] ?? '');
        $providerId = trim((string) ($video['provider_video_id'] ?? ''));
        // Meta provider with a stored Facebook video id.
        if ($provider === 'meta' && preg_match('/^\d+$/', $providerId)) {
            return ['mode' => 'facebook', 'facebook_id' => $providerId, 'label' => 'Facebook video.'];
        }
        if ($raw === '') {
            return ['mode' => 'none', 'label' => 'No playable video link saved.'];
        }
        if (function_exists('playbackInfo')) {
            $info = playbackInfo($raw);
            if ($info['kind'] === 'file') {
                return ['mode' => 'file', 'file_url' => (string) $info['url'], 'label' => 'Direct video file.'];
            }
            if ($info['kind'] === 'iframe') {
                $url = (string) $info['url'];
                if (function_exists('extractYouTubeId')) {
                    $yt = extractYouTubeId($url);
                    if ($yt !== null) { return ['mode' => 'youtube', 'youtube_id' => $yt, 'label' => 'YouTube video.']; }
                }
                if (function_exists('extractVimeoId')) {
                    $vm = extractVimeoId($url);
                    if ($vm !== null) { return ['mode' => 'vimeo', 'vimeo_id' => $vm, 'label' => 'Vimeo video.']; }
                }
                // Facebook embed: recover the id/code from the original URL
                // (never print the original URL itself into the page).
                $fbId = function_exists('extractFacebookVideoId') ? extractFacebookVideoId($raw) : null;
                if ($fbId !== null) {
                    return ['mode' => 'facebook', 'facebook_id' => (string) $fbId, 'label' => 'Facebook video.'];
                }
            }
            return ['mode' => 'none', 'label' => 'No playable video link saved.'];
        }
        // Fallback if includes/video.php is unavailable: direct-file check.
        $path = strtolower(preg_split('/[?#]/', $raw)[0]);
        foreach (['.mp4', '.webm', '.mov', '.m3u8'] as $ext) {
            if (substr($path, -strlen($ext)) === $ext) {
                return ['mode' => 'file', 'file_url' => $raw, 'label' => 'Direct video file.'];
            }
        }
        return ['mode' => 'none', 'label' => 'No playable video link saved.'];
    }
}

function player_error_page(string $title, string $msg, int $code = 403): void
{
    http_response_code($code);
    ?><!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title) ?> — LMS</title><link rel="stylesheet" href="assets/css/style.css"></head>
    <body><main class="wrap"><div class="card" style="max-width:640px;margin:3rem auto">
    <h1><?= e($title) ?></h1><p><?= e($msg) ?></p>
    <p><a class="btn" href="learn.php">Back to My Course</a> <a class="btn secondary" href="index.php">Home</a></p>
    </div></main></body></html><?php
    exit;
}

$user = lms_current_user();
if ($user === null) { redirect('login.php'); }

try {
    $pdo = db();
} catch (Throwable $ex) {
    http_response_code(500);
    echo 'Could not connect to the database. Please run setup.php first.';
    exit;
}
$userId = (int) $user['id'];
$isAdmin = ($user['role'] ?? 'student') === 'admin';
$videoId = (int) ($_GET['video'] ?? $_GET['id'] ?? 0);
if ($videoId <= 0) { player_error_page('No lesson selected', 'Choose a lesson from your course to watch it.', 400); }

/* Load the video; students must pass videoEntitled() (enrolled +
   published + due, checked in SQL by includes/student.php). */
$st = $pdo->prepare('SELECT v.*, b.name AS batch_name, b.id AS batch_id FROM videos v JOIN batches b ON b.id = v.batch_id WHERE v.id = ? LIMIT 1');
$st->execute([$videoId]);
$video = $st->fetch();
if (!$video) {
    player_error_page('Lesson not found', 'That lesson does not exist.', 404);
}
if (!$isAdmin) {
    $entitled = false;
    if (function_exists('videoEntitled')) {
        try { $entitled = videoEntitled($pdo, $userId, $videoId); } catch (Throwable $e) { $entitled = false; }
    } else {
        $st = $pdo->prepare(
            "SELECT COUNT(*) FROM videos v JOIN enrollments en ON en.batch_id = v.batch_id AND en.user_id = ?
             WHERE v.id = ? AND v.status = 'published' AND (v.release_at IS NULL OR v.release_at <= NOW())"
        );
        $st->execute([$userId, $videoId]);
        $entitled = (int) $st->fetchColumn() > 0;
    }
    if (!$entitled) {
        player_error_page('Lesson not available', 'This lesson is not available to you yet — it may not be published, its release date may not have arrived, or you may not be enrolled in its batch. Ask your admin if you think this is a mistake.', 403);
    }
}

$playback = lms_resolve_playback($video);
$mode = $playback['mode'];
$streamUrl = '';
if ($mode === 'file') {
    $streamUrl = 'stream.php?token=' . urlencode(generateStreamToken($videoId, $userId, lms_stream_secret()));
}
$fbEmbed = '';
if ($mode === 'facebook') {
    // Build the embed href from the id/code only — the original watch
    // URL the admin pasted is never printed to the page.
    $fbId = (string) $playback['facebook_id'];
    $fbHref = preg_match('/^\d+$/', $fbId)
        ? 'https://www.facebook.com/facebook/videos/' . rawurlencode($fbId) . '/'
        : 'https://fb.watch/' . rawurlencode($fbId) . '/';
    $fbEmbed = 'https://www.facebook.com/plugins/video.php?href=' . rawurlencode($fbHref) . '&show_text=false&width=1280';
}

/* Previous / next lesson in the same batch (same visibility rules). */
$navWhere = $isAdmin ? '' : " AND v.status = 'published' AND (v.release_at IS NULL OR v.release_at <= NOW())";
$st = $pdo->prepare(
    "SELECT id, session_number, title FROM videos v WHERE v.batch_id = ? AND v.session_number < ? $navWhere ORDER BY v.session_number DESC LIMIT 1"
);
$st->execute([(int) $video['batch_id'], (int) $video['session_number']]);
$prev = $st->fetch();
$st = $pdo->prepare(
    "SELECT id, session_number, title FROM videos v WHERE v.batch_id = ? AND v.session_number > ? $navWhere ORDER BY v.session_number ASC LIMIT 1"
);
$st->execute([(int) $video['batch_id'], (int) $video['session_number']]);
$next = $st->fetch();

/* Current progress for this student (real schema: watched_percent). */
$progress = ['completed' => 0, 'watched_percent' => 0];
try {
    $st = $pdo->prepare('SELECT completed, watched_percent FROM video_progress WHERE user_id = ? AND video_id = ? LIMIT 1');
    $st->execute([$userId, $videoId]);
    $row = $st->fetch();
    if ($row) { $progress = $row; }
} catch (Throwable $e) { /* progress table missing: player still works */ }

/* Chapters, stored in videos.chapters_json (added by update.php v2.0;
   JSON: [{title, time_seconds}]). A legacy `chapters` column, if one
   ever exists, is read as a fallback. When neither exists this is
   skipped silently. (Fixed in verification: the v2 player read only
   the `chapters` column, which the v1 schema never had, so chapters
   written to chapters_json never rendered.) */
$chapters = [];
try {
    $chapterCol = null;
    foreach (['chapters_json', 'chapters'] as $candidate) {
        $cols = $pdo->query("SHOW COLUMNS FROM videos LIKE '" . $candidate . "'")->fetchAll();
        if ($cols) { $chapterCol = $candidate; break; }
    }
    if ($chapterCol !== null) {
        $st = $pdo->prepare('SELECT `' . $chapterCol . '` AS chapters_json FROM videos WHERE id = ? LIMIT 1');
        $st->execute([$videoId]);
        $chRow = $st->fetch();
        $decoded = json_decode((string) ($chRow['chapters_json'] ?? ''), true);
        if (is_array($decoded)) {
            foreach ($decoded as $ch) {
                $t = (int) ($ch['time_seconds'] ?? $ch['start'] ?? $ch['time'] ?? 0);
                $title = trim((string) ($ch['title'] ?? $ch['label'] ?? ''));
                if ($title !== '') { $chapters[] = ['title' => $title, 'time_seconds' => $t]; }
            }
            usort($chapters, function ($a, $b) { return $a['time_seconds'] <=> $b['time_seconds']; });
        }
    }
} catch (Throwable $e) { $chapters = []; }

/* Playlist for the sidebar: same-batch lessons the viewer may see.
   Students: getStudentVideos() — the same enrolled + published + due
   isolation as learn.php, so a Batch 01 student never sees Batch 02
   here either. Admins: all videos in the batch (preview, matching the
   nav query above, which also drops the published/due filter for
   admins). Rows carry completed / watched_percent for students. */
$playlist = [];
try {
    if ($isAdmin) {
        $st = $pdo->prepare('SELECT id, session_number, title, language, topic, duration_seconds FROM videos WHERE batch_id = ? ORDER BY session_number ASC, id ASC');
        $st->execute([(int) $video['batch_id']]);
        foreach ($st->fetchAll() as $plRow) {
            $plRow['completed'] = 0;
            $plRow['watched_percent'] = 0;
            $playlist[] = $plRow;
        }
    } elseif (function_exists('getStudentVideos')) {
        foreach (getStudentVideos($pdo, $userId, (int) $video['batch_id']) as $plRow) {
            $playlist[] = $plRow;
        }
    }
} catch (Throwable $e) { $playlist = []; }
$playlistTotal = count($playlist);
$playlistDone = 0;
foreach ($playlist as $plRow) { if (!empty($plRow['completed'])) { $playlistDone++; } }
$playlistPct = $playlistTotal > 0 ? (int) round($playlistDone / $playlistTotal * 100) : 0;

$noLinkMessage = 'No playable video link saved — admin: paste a YouTube watch link, Vimeo link, or direct .mp4 URL into Playback URL.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($video['title'] ?? 'Lesson') ?> — <?= e($video['batch_name'] ?? '') ?> — LMS</title>
<link rel="stylesheet" href="assets/css/style.css">
<link rel="stylesheet" href="assets/css/player.css">
</head>
<body class="player-page">
<header class="site-header">
  <div class="wrap">
    <a class="brand" href="index.php">LMS <span>Python &amp; Java</span></a>
    <nav>
      <a href="learn.php">My Course</a>
      <?php if ($isAdmin): ?><a href="admin.php">Admin</a><?php endif; ?>
      <a href="login.php?logout=1">Sign out</a>
    </nav>
  </div>
</header>
<main class="player-shell">
  <?= displayFlash() ?>
  <p class="crumbs"><a href="learn.php">My Course</a> &rsaquo; <a href="learn.php"><?= e($video['batch_name'] ?? '') ?></a> &rsaquo; Lesson <?= e((string) ($video['session_number'] ?? '')) ?></p>
  <div class="vp-title-row">
    <h1>Lesson <?= e((string) ($video['session_number'] ?? '')) ?> — <?= e($video['title'] ?? 'Untitled lesson') ?></h1>
    <?php if (!empty($progress['completed'])): ?><span class="vp-done-pill">&#10003; Completed</span><?php endif; ?>
  </div>
  <p class="lesson-meta">
    <span class="badge <?= e((string) ($video['language'] ?? 'General')) ?>"><?= e((string) ($video['language'] ?? 'General')) ?></span>
    <?php if (!empty($video['topic'])): ?> · <?= e($video['topic']) ?><?php endif; ?>
    · <?= e(formatDuration($video['duration_seconds'] ?? null)) ?>
    <?php if ($isAdmin): ?> · <span class="badge <?= e((string) ($video['status'] ?? '')) ?>"><?= e((string) ($video['status'] ?? '')) ?></span> <span class="muted">(admin preview)</span><?php endif; ?>
  </p>

  <div class="vp-layout">
    <div class="vp-main">
      <div id="vp-stage" class="vp-stage" tabindex="0"
           role="region" aria-label="Lesson video player"
           data-mode="<?= e($mode) ?>"
           data-video-id="<?= (int) $video['id'] ?>"
           data-csrf="<?= e(csrf_token()) ?>"
           data-is-admin="<?= $isAdmin ? '1' : '0' ?>"
           data-stream-url="<?= e($streamUrl) ?>"
           data-youtube-id="<?= e((string) ($playback['youtube_id'] ?? '')) ?>"
           data-vimeo-id="<?= e((string) ($playback['vimeo_id'] ?? '')) ?>">
        <?php if ($mode === 'file'): ?>
          <video id="vp-video" src="<?= e($streamUrl) ?>" preload="metadata" playsinline
                 controlsList="nodownload" disablepictureinpicture
                 oncontextmenu="return false"></video>
        <?php elseif ($mode === 'youtube'): ?>
          <div id="vp-yt-wrap" style="position:absolute;inset:0"><div id="vp-yt" style="position:absolute;inset:0"></div></div>
        <?php elseif ($mode === 'vimeo'): ?>
          <div id="vp-vimeo-wrap" style="position:absolute;inset:0"><div id="vp-vimeo" style="position:absolute;inset:0"></div></div>
        <?php elseif ($mode === 'facebook'): ?>
          <iframe src="<?= e($fbEmbed) ?>" title="<?= e((string) ($video['title'] ?? 'Lesson video')) ?>"
                  scrolling="no" frameborder="0" allowfullscreen="true"
                  allow="autoplay; clipboard-write; encrypted-media; picture-in-picture; web-share"></iframe>
        <?php else: ?>
          <div class="vp-fallback" role="status">
            <strong>No playable video yet</strong>
            <p><?= e($noLinkMessage) ?></p>
            <p class="muted"><?= e((string) ($video['title'] ?? '')) ?></p>
          </div>
        <?php endif; ?>

        <?php if ($mode === 'file' || $mode === 'youtube' || $mode === 'vimeo'): ?>
        <button id="vp-bigplay" class="vp-bigplay" type="button" aria-label="Play"><span class="disc" aria-hidden="true">&#9654;</span></button>
        <div class="vp-controls" id="vp-controls">
          <div class="vp-seek" id="vp-seek" role="slider" aria-label="Seek" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" tabindex="0">
            <div class="vp-seek-track">
              <div class="vp-seek-buffered" id="vp-seek-buffered"></div>
              <div class="vp-seek-played" id="vp-seek-played"></div>
            </div>
            <div class="vp-seek-knob" id="vp-seek-knob"></div>
          </div>
          <div class="vp-buttons">
            <button class="vp-btn" id="vp-play" type="button" aria-label="Play"><span aria-hidden="true">&#9654;</span></button>
            <button class="vp-btn" id="vp-back" type="button" aria-label="Back 10 seconds" title="Back 10s">&#8634; 10s</button>
            <button class="vp-btn" id="vp-fwd" type="button" aria-label="Forward 10 seconds" title="Forward 10s">10s &#8635;</button>
            <span class="vp-time"><span id="vp-time-cur">0:00</span> / <span id="vp-time-dur">0:00</span></span>
            <span class="vp-spacer"></span>
            <span class="vp-volume">
              <button class="vp-btn" id="vp-mute" type="button" aria-label="Mute" aria-pressed="false"><span aria-hidden="true">&#128266;</span></button>
              <input type="range" id="vp-volume" min="0" max="100" value="100" aria-label="Volume">
            </span>
            <span class="vp-speed-wrap">
              <button class="vp-btn" id="vp-speed" type="button" aria-label="Playback speed" aria-haspopup="true"><span class="lbl">1x</span></button>
              <span class="vp-speed-menu" id="vp-speed-menu" hidden>
                <?php foreach ([0.5, 0.75, 1, 1.25, 1.5, 2] as $r): ?>
                  <button type="button" data-rate="<?= $r ?>" class="<?= $r == 1 ? 'active' : '' ?>"><?= $r == 1 ? '1x (Normal)' : $r . 'x' ?></button>
                <?php endforeach; ?>
              </span>
            </span>
            <button class="vp-btn" id="vp-theatre" type="button" aria-label="Theatre mode" aria-pressed="false" title="Theatre / wide">&#8596;</button>
            <button class="vp-btn" id="vp-fullscreen" type="button" aria-label="Fullscreen" title="Fullscreen (F)">&#9974;</button>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <p class="vp-error" id="vp-error" hidden></p>
      <p class="vp-saved" id="vp-saved" role="status"></p>
      <?php if ($mode === 'facebook'): ?>
        <p class="vp-note">Facebook videos play in Facebook's own embed — custom play/pause and seek controls are not available for this source. Your progress is still saved when you mark the lesson complete below.</p>
      <?php endif; ?>
      <?php if ($mode === 'file' || $mode === 'youtube' || $mode === 'vimeo'): ?>
        <p class="vp-note">Keyboard: <strong>Space / K</strong> play-pause · <strong>&larr; / &rarr;</strong> seek 10s · <strong>&uarr; / &darr;</strong> volume · <strong>F</strong> fullscreen · <strong>M</strong> mute. Progress saves automatically.</p>
      <?php endif; ?>

      <div class="vp-under">
        <?php if ($prev): ?>
          <a class="btn secondary" href="player.php?video=<?= (int) $prev['id'] ?>">&larr; Previous: Lesson <?= e((string) $prev['session_number']) ?></a>
        <?php else: ?>
          <a class="btn secondary" href="learn.php">Back to My Course</a>
        <?php endif; ?>
        <?php if ($next): ?>
          <a class="btn" href="player.php?video=<?= (int) $next['id'] ?>">Next: Lesson <?= e((string) $next['session_number']) ?> &rarr;</a>
        <?php endif; ?>
        <?php if (!$isAdmin && empty($progress['completed'])): ?>
          <form method="post" action="progress.php" style="display:inline">
            <?= csrf_field() ?>
            <input type="hidden" name="video_id" value="<?= (int) $video['id'] ?>">
            <input type="hidden" name="completed" value="1">
            <input type="hidden" name="redirect" value="player.php?video=<?= (int) $video['id'] ?>">
            <button class="btn success" id="vp-complete" type="submit"
                    data-mark-complete="<?= (int) $video['id'] ?>"
                    data-csrf="<?= e(csrf_token()) ?>">Mark complete</button>
          </form>
        <?php elseif (!empty($progress['completed'])): ?>
          <span style="color:#15803d;font-weight:700">&#10003; Completed</span>
        <?php endif; ?>
      </div>

      <?php if ($chapters !== []): ?>
      <section class="vp-chapters" aria-label="Chapters">
        <h2>Chapters</h2>
        <?php foreach ($chapters as $ch): ?>
          <button type="button" class="vp-chapter" data-seek="<?= (int) $ch['time_seconds'] ?>">
            <span class="t"><?= e(formatDuration($ch['time_seconds'])) ?></span>
            <span><?= e($ch['title']) ?></span>
          </button>
        <?php endforeach; ?>
      </section>
      <?php endif; ?>

      <?php if (!empty($video['description']) || !empty($video['notes']) || !empty($video['resources_url'])): ?>
      <section class="vp-desc">
        <h2>About this lesson</h2>
        <?php if (!empty($video['description'])): ?><p><?= e($video['description']) ?></p><?php endif; ?>
        <?php if (!empty($video['notes'])): ?><p><strong>Notes:</strong> <?= e($video['notes']) ?></p><?php endif; ?>
        <?php if (!empty($video['resources_url'])): ?><p><a href="<?= e($video['resources_url']) ?>" target="_blank" rel="noopener">Resources / slides &#8599;</a></p><?php endif; ?>
      </section>
      <?php endif; ?>
    </div>

    <aside class="vp-playlist" id="vp-playlist" aria-label="Course playlist">
      <div class="vp-pl-head">
        <div>
          <h2>Course playlist</h2>
          <p><?= e($video['batch_name'] ?? '') ?> · <?= $playlistDone ?> / <?= $playlistTotal ?> complete</p>
        </div>
        <button type="button" class="vp-pl-toggle" id="vp-pl-toggle" aria-expanded="true" aria-controls="vp-pl-list">Lessons</button>
      </div>
      <div class="vp-pl-progress" role="progressbar" aria-valuenow="<?= $playlistPct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Batch progress"><span style="width:<?= $playlistPct ?>%"></span></div>
      <?php if ($playlist === []): ?>
        <p class="vp-pl-empty">No other lessons in this batch yet.</p>
      <?php else: ?>
        <ol class="vp-pl-list" id="vp-pl-list">
          <?php foreach ($playlist as $pl):
              $plDone = !empty($pl['completed']);
              $plPct = (int) ($pl['watched_percent'] ?? $pl['percent'] ?? 0);
              $plPct = max(0, min(100, $plPct));
              if ($plDone) { $plPct = 100; }
              $plLang = (string) ($pl['language'] ?? 'General');
              $plMono = $plLang === 'Python' ? 'Py' : ($plLang === 'Java' ? 'Ja' : '&#9654;');
              $isCurrent = (int) $pl['id'] === (int) $video['id'];
          ?>
          <li>
            <a class="vp-pl-item<?= $isCurrent ? ' is-current' : '' ?><?= $plDone ? ' is-done' : '' ?>" href="player.php?video=<?= (int) $pl['id'] ?>"<?= $isCurrent ? ' aria-current="true"' : '' ?>>
              <span class="vp-pl-thumb vp-pl-thumb--<?= e($plLang) ?>" aria-hidden="true"><span><?= $plMono ?></span></span>
              <span class="vp-pl-body">
                <span class="vp-pl-title">Lesson <?= e((string) ($pl['session_number'] ?? '')) ?> — <?= e($pl['title'] ?? 'Untitled lesson') ?><?php if ($isCurrent): ?> <span class="vp-pl-now">Now playing</span><?php endif; ?></span>
                <span class="vp-pl-meta"><?= e($plLang) ?><?php if (!empty($pl['topic'])): ?> · <?= e($pl['topic']) ?><?php endif; ?> · <?= e(formatDuration($pl['duration_seconds'] ?? null)) ?></span>
                <span class="vp-pl-bar" aria-hidden="true"><span style="width:<?= $plPct ?>%"></span></span>
              </span>
              <span class="vp-pl-status" aria-label="<?= $plDone ? 'Completed' : ($plPct > 0 ? $plPct . ' percent watched' : 'Not started') ?>"><?= $plDone ? '&#10003;' : ($plPct > 0 ? $plPct . '%' : '') ?></span>
            </a>
          </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
      <p class="vp-pl-foot"><a href="learn.php">&larr; Back to My Course</a></p>
    </aside>
  </div>
</main>
<script src="assets/js/player.js"></script>
<script>
/* Playlist collapse on mobile only (desktop: always open). Plain JS. */
(function () {
  'use strict';
  var toggle = document.getElementById('vp-pl-toggle');
  var panel = document.getElementById('vp-playlist');
  if (!toggle || !panel) { return; }
  var mq = window.matchMedia('(max-width: 1023px)');
  function sync() {
    if (mq.matches) {
      panel.classList.add('is-collapsed');
      toggle.setAttribute('aria-expanded', 'false');
    } else {
      panel.classList.remove('is-collapsed');
      toggle.setAttribute('aria-expanded', 'true');
    }
  }
  toggle.addEventListener('click', function () {
    var collapsed = panel.classList.toggle('is-collapsed');
    toggle.setAttribute('aria-expanded', String(!collapsed));
  });
  if (mq.addEventListener) { mq.addEventListener('change', sync); }
  sync();
})();
</script>
</body>
</html>
