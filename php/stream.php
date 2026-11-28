<?php
/**
 * stream.php — Secure proxy for direct video files.
 * URL: stream.php?token=<signed token>  (optionally &seg=<urlencoded segment>
 *        for .m3u8 playlists, rewritten by this same endpoint)
 *
 * Token format is defined by includes/video.php: generateStreamToken()
 * produces "videoId.userId.expiry.hmac-hex" (HMAC-SHA256 with APP_SECRET
 * from config.php, 2-hour TTL); verifyStreamToken() checks it. The
 * secret resolution here MUST match player.php exactly: APP_SECRET when
 * defined, otherwise the same session-bound fallback.
 *
 * This endpoint verifies, server-side, on EVERY request:
 *   1. token signature, expiry, and that the token's user is the logged-in user;
 *   2. videoEntitled() (includes/student.php): the user is enrolled in
 *      the video's batch AND the video is published AND due — admins bypass.
 * It then streams the file with HTTP Range support (206 Partial Content)
 * and NEVER redirects to, or reveals, the real file URL.
 *
 * Honest note: this hides the source URL and blocks casual downloading /
 * sharing. It is NOT DRM — a determined user can still capture a stream
 * from their browser.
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
    /** Must match player.php exactly. */
    function lms_stream_secret(): string
    {
        if (defined('APP_SECRET') && APP_SECRET !== '') { return (string) APP_SECRET; }
        $env = getenv('APP_SECRET');
        if (is_string($env) && $env !== '') { return $env; }
        return 'session-fallback:' . session_id();
    }
}
function stream_fail(int $code, string $msg): void
{
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $msg;
    exit;
}
function stream_mime(string $path): string
{
    $ext = strtolower(pathinfo(preg_split('/[?#]/', $path)[0], PATHINFO_EXTENSION));
    $map = ['mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime',
            'm3u8' => 'application/vnd.apple.mpegurl', 'ts' => 'video/mp2t'];
    return $map[$ext] ?? 'application/octet-stream';
}
function stream_is_file_url(string $raw): bool
{
    if (function_exists('isDirectFileUrl')) { return isDirectFileUrl(trim($raw)); }
    $path = strtolower(preg_split('/[?#]/', trim($raw))[0]);
    foreach (['.mp4', '.webm', '.mov', '.m3u8', '.ts'] as $ext) {
        if (substr($path, -strlen($ext)) === $ext) { return true; }
    }
    return false;
}
/** Resolve a possibly-relative local path; must stay inside the app root. */
function stream_local_path(string $raw) {
    $raw = trim($raw);
    if (preg_match('#^https?://#i', $raw)) { return null; }
    $raw = preg_split('/[?#]/', $raw)[0];
    $raw = ltrim($raw, '/');
    $full = realpath(__DIR__ . '/' . $raw);
    if ($full === false) { return null; }
    $root = realpath(__DIR__);
    if (strpos($full, $root) !== 0) { return null; } // path traversal guard
    return $full;
}
/** Stream a local file honouring HTTP Range. */
function stream_local_file(string $file, string $mime): void
{
    $size = filesize($file);
    $start = 0; $end = $size - 1; $status = 200;
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', (string) $_SERVER['HTTP_RANGE'], $m)) {
        $start = $m[1] === '' ? 0 : (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : (int) $m[2];
        if ($start > $end || $start >= $size) {
            header('Content-Range: bytes */' . $size);
            stream_fail(416, 'Requested range not satisfiable.');
        }
        $status = 206;
    }
    $length = $end - $start + 1;
    http_response_code($status);
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Content-Length: ' . $length);
    header('Cache-Control: private, no-store');
    if ($status === 206) { header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size); }
    $fp = fopen($file, 'rb');
    if ($fp === false) { stream_fail(404, 'Video file not found.'); }
    fseek($fp, $start);
    $remaining = $length;
    while ($remaining > 0 && !feof($fp)) {
        $chunk = fread($fp, min(8192, $remaining));
        if ($chunk === false) { break; }
        echo $chunk;
        $remaining -= strlen($chunk);
        flush();
    }
    fclose($fp);
    exit;
}
/** Stream a remote file, passing the Range header through (no redirect). */
function stream_remote_file(string $url, string $mime): void
{
    $range = isset($_SERVER['HTTP_RANGE']) ? (string) $_SERVER['HTTP_RANGE'] : null;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false, // never redirect the student anywhere
            CURLOPT_HEADER => false,
            CURLOPT_HTTPHEADER => $range ? ['Range: ' . $range] : [],
            CURLOPT_WRITEFUNCTION => function ($ch, $data) { echo $data; flush(); return strlen($data); },
            CURLOPT_HEADERFUNCTION => function ($ch, $header) use ($mime) {
                static $sent = false;
                if (!$sent && preg_match('#^HTTP/\S+\s+(\d+)#i', trim($header), $m)) {
                    http_response_code((int) $m[1]);
                    header('Content-Type: ' . $mime);
                    header('Accept-Ranges: bytes');
                    header('Cache-Control: private, no-store');
                    $sent = true;
                }
                if (preg_match('#^(Content-Length|Content-Range):\s*(.+)$#i', trim($header), $m)) {
                    header($m[1] . ': ' . trim($m[2]));
                }
                return strlen($header);
            },
        ]);
        curl_exec($ch);
        $err = curl_errno($ch);
        curl_close($ch);
        if ($err) { stream_fail(502, 'Could not load the video file.'); }
        exit;
    }
    // Fallback without cURL: stream context with Range passthrough.
    $opts = ['http' => ['method' => 'GET', 'ignore_errors' => true]];
    if ($range) { $opts['http']['header'] = 'Range: ' . $range . "\r\n"; }
    $ctx = stream_context_create($opts);
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp === false) { stream_fail(502, 'Could not load the video file.'); }
    $status = 200;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d+)#i', $h, $m)) { $status = (int) $m[1]; }
        if (preg_match('#^(Content-Length|Content-Range):#i', $h)) { header($h); }
    }
    http_response_code($status);
    header('Content-Type: ' . $mime);
    header('Accept-Ranges: bytes');
    header('Cache-Control: private, no-store');
    fpassthru($fp);
    fclose($fp);
    exit;
}

/* ---------- 1. Validate token + session user ---------- */
$token = (string) ($_GET['token'] ?? '');
$verified = ($token !== '' && function_exists('verifyStreamToken'))
    ? verifyStreamToken($token, lms_stream_secret())
    : false;
if ($verified === false) { stream_fail(403, 'Invalid or expired video link. Reopen the lesson from My Course.'); }
$videoId = (int) $verified['video_id'];
$tokenUserId = (int) $verified['user_id'];
$user = lms_current_user();
if ($user === null) { stream_fail(403, 'Please sign in to watch this lesson.'); }
if ((int) $user['id'] !== $tokenUserId) { stream_fail(403, 'This video link belongs to a different account.'); }

try {
    $pdo = db();
} catch (Throwable $ex) {
    stream_fail(500, 'Database unavailable.');
}
$isAdmin = ($user['role'] ?? 'student') === 'admin';

/* ---------- 2. Verify enrolment + published + due ---------- */
if (!$isAdmin) {
    $entitled = false;
    if (function_exists('videoEntitled')) {
        try { $entitled = videoEntitled($pdo, (int) $user['id'], $videoId); } catch (Throwable $e) { $entitled = false; }
    }
    if (!$entitled) { stream_fail(403, 'This lesson is not available to you.'); }
}
$st = $pdo->prepare('SELECT playback_url FROM videos WHERE id = ? LIMIT 1');
$st->execute([$videoId]);
$video = $st->fetch();
if (!$video) { stream_fail(404, 'Lesson not found.'); }
$playbackUrl = trim((string) ($video['playback_url'] ?? ''));

/* ---------- 3. .m3u8 segment requests (rewritten playlist entries) ---------- */
$seg = (string) ($_GET['seg'] ?? '');
if ($seg !== '') {
    $playlistIsM3u8 = substr(strtolower(preg_split('/[?#]/', $playbackUrl)[0]), -5) === '.m3u8';
    if (!stream_is_file_url($playbackUrl) || !$playlistIsM3u8) {
        stream_fail(403, 'Invalid segment request.');
    }
    if (preg_match('#^https?://#i', $seg)) {
        // Remote segment: only allow the same host as the playlist.
        $listHost = strtolower((string) (parse_url($playbackUrl, PHP_URL_HOST) ?? ''));
        $segHost = strtolower((string) (parse_url($seg, PHP_URL_HOST) ?? ''));
        if ($segHost !== $listHost || $segHost === '') { stream_fail(403, 'Invalid segment host.'); }
        stream_remote_file($seg, stream_mime($seg));
    }
    $local = stream_local_path($seg);
    if ($local === null || !is_file($local)) { stream_fail(404, 'Video segment not found.'); }
    stream_local_file($local, stream_mime($local));
}

if ($playbackUrl === '' || !stream_is_file_url($playbackUrl)) {
    stream_fail(404, 'No direct video file is saved for this lesson.');
}

/* ---------- 4. .m3u8 playlists: rewrite segment URLs through this endpoint ---------- */
if (substr(strtolower(preg_split('/[?#]/', $playbackUrl)[0]), -5) === '.m3u8') {
    $isRemote = (bool) preg_match('#^https?://#i', $playbackUrl);
    if ($isRemote) {
        $body = @file_get_contents($playbackUrl);
        if ($body === false) { stream_fail(502, 'Could not load the video playlist.'); }
        $base = $playbackUrl;
    } else {
        $local = stream_local_path($playbackUrl);
        if ($local === null || !is_file($local)) { stream_fail(404, 'Video file not found.'); }
        $body = file_get_contents($local);
        $base = $local;
    }
    $lines = explode("\n", (string) $body);
    $out = [];
    foreach ($lines as $line) {
        $line = rtrim($line, "\r");
        if ($line !== '' && $line[0] !== '#') {
            $abs = $line;
            if (!preg_match('#^https?://#i', $line)) {
                if ($isRemote) {
                    $abs = rtrim(substr($playbackUrl, 0, strrpos($playbackUrl, '/') + 1), '/') . '/' . ltrim($line, '/');
                } else {
                    $dir = dirname($base);
                    $abs = $dir . '/' . ltrim($line, '/');
                    $real = realpath($abs);
                    $abs = $real !== false ? $real : $abs;
                }
            }
            $line = 'stream.php?token=' . urlencode($token) . '&seg=' . urlencode($abs);
        }
        $out[] = $line;
    }
    header('Content-Type: application/vnd.apple.mpegurl');
    header('Cache-Control: private, no-store');
    echo implode("\n", $out);
    exit;
}

/* ---------- 5. Plain direct file ---------- */
if (preg_match('#^https?://#i', $playbackUrl)) {
    stream_remote_file($playbackUrl, stream_mime($playbackUrl));
}
$local = stream_local_path($playbackUrl);
if ($local === null || !is_file($local)) { stream_fail(404, 'Video file not found.'); }
stream_local_file($local, stream_mime($local));
