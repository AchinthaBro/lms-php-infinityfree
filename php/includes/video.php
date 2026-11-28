<?php
/**
 * includes/video.php — Playback URL normalisation + signed stream tokens.
 *
 * Pure functions: no echo, no database, no session. Safe to unit test
 * and to include from any page (admin, student player, stream.php).
 *
 * normalisePlaybackUrl() turns whatever an admin pasted (YouTube watch /
 * youtu.be / Shorts / live, Vimeo, Facebook watch / fb.watch / videos,
 * or a direct media file) into the URL the student player should use:
 * an embed URL for an <iframe>, or the file URL itself for a <video> tag.
 * Empty or unrecognised input returns '' and the caller shows guidance.
 *
 * Stream tokens (for stream.php, owned by the frontend/player worker):
 *   generateStreamToken($videoId, $userId, $secret) — HMAC-SHA256 signed
 *   token, valid for 2 hours. $secret is APP_SECRET from config.php.
 *   verifyStreamToken($token, $secret) — returns
 *   ['video_id'=>int, 'user_id'=>int, 'expires_at'=>int] or false.
 *   Tokens are NOT a substitute for the enrolment check: stream.php must
 *   still verify the user is enrolled in the video's batch (see
 *   includes/student.php: videoEntitled()) before serving anything.
 */

const NO_PLAYBACK_LABEL = 'No playable link saved — paste a YouTube, Vimeo, Facebook or direct .mp4 link in the admin form.';

/** Stream token lifetime: 2 hours. */
const STREAM_TOKEN_TTL = 7200;

/** Media extensions that play in a <video> tag (path part only, query strings allowed). */
const PLAYBACK_FILE_EXTENSIONS = ['.mp4', '.webm', '.mov', '.m3u8'];

/**
 * Normalise a pasted video URL to a player URL.
 *
 *   YouTube watch / youtu.be / shorts / live / embed
 *       -> https://www.youtube.com/embed/<id>
 *   Vimeo vimeo.com/<id> / player.vimeo.com/video/<id>
 *       -> https://player.vimeo.com/video/<id>
 *   Facebook watch?v= / fb.watch/<code> / .../videos/<id>
 *       -> https://www.facebook.com/plugins/video.php?href=<urlencoded original>
 *   Direct .mp4 / .webm / .mov / .m3u8 (query strings allowed)
 *       -> returned unchanged, for a <video> tag
 *   Already an embed URL -> returned unchanged.
 *   Empty string, non-URL text, or an unrecognised host -> ''.
 *
 * @param mixed $url
 */
function normalisePlaybackUrl($url): string
{
    $info = playbackInfo($url);

    if ($info['kind'] === 'none') {
        return '';
    }

    return $info['url'];
}

/**
 * True when the value normalises to something the player can show.
 *
 * @param mixed $url
 */
function isPlayableUrl($url): bool
{
    return playbackInfo($url)['kind'] !== 'none';
}

/**
 * Full classification of a pasted URL.
 *
 * @param mixed $url
 * @return array{kind:string, url:string, label:string}
 *         kind is 'iframe', 'file' or 'none'; url is '' when kind is 'none'.
 */
function playbackInfo($url): array
{
    $trimmed = trim((string) ($url ?? ''));

    if ($trimmed === '') {
        return ['kind' => 'none', 'url' => '', 'label' => NO_PLAYBACK_LABEL];
    }

    // Already an embed URL — pass through unchanged.
    if (isAlreadyEmbedUrl($trimmed)) {
        return ['kind' => 'iframe', 'url' => $trimmed, 'label' => 'Embedded player link.'];
    }

    // Direct media file (query strings allowed, e.g. file.mp4?token=abc).
    if (isDirectFileUrl($trimmed)) {
        return ['kind' => 'file', 'url' => $trimmed, 'label' => 'Direct video file.'];
    }

    $ytId = extractYouTubeId($trimmed);
    if ($ytId !== null) {
        return [
            'kind'  => 'iframe',
            'url'   => 'https://www.youtube.com/embed/' . $ytId,
            'label' => 'YouTube video.',
        ];
    }

    $vimeoId = extractVimeoId($trimmed);
    if ($vimeoId !== null) {
        return [
            'kind'  => 'iframe',
            'url'   => 'https://player.vimeo.com/video/' . $vimeoId,
            'label' => 'Vimeo video.',
        ];
    }

    if (extractFacebookVideoId($trimmed) !== null) {
        return [
            'kind'  => 'iframe',
            'url'   => 'https://www.facebook.com/plugins/video.php?href='
                . rawurlencode($trimmed) . '&show_text=false',
            'label' => 'Facebook video.',
        ];
    }

    // Not a recognised provider and not a media file: nothing playable.
    return ['kind' => 'none', 'url' => '', 'label' => NO_PLAYBACK_LABEL];
}

/**
 * Safe player HTML for a video URL: an <iframe> for embeds, a
 * <video controls> tag for direct files, or a guidance message when
 * there is no playable link. All URLs are escaped; nothing is echoed.
 *
 * @param mixed  $url
 * @param string $title Accessible title for the iframe / video element.
 */
function embedHtml($url, string $title = 'Course video'): string
{
    $info = playbackInfo($url);

    if ($info['kind'] === 'iframe') {
        return '<iframe src="' . htmlspecialchars($info['url'], ENT_QUOTES, 'UTF-8') . '"'
            . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"'
            . ' allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"'
            . ' allowfullscreen loading="lazy" frameborder="0"></iframe>';
    }

    if ($info['kind'] === 'file') {
        return '<video controls preload="metadata" src="'
            . htmlspecialchars($info['url'], ENT_QUOTES, 'UTF-8') . '"'
            . ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '">'
            . 'Your browser does not support the video tag.</video>';
    }

    return '<p class="video-guidance">' . htmlspecialchars(NO_PLAYBACK_LABEL, ENT_QUOTES, 'UTF-8') . '</p>';
}

/**
 * True when the URL path (ignoring any ?query / #fragment) ends in a
 * playable media extension.
 */
function isDirectFileUrl(string $url): bool
{
    $path = strtolower(preg_split('/[?#]/', $url, 2)[0]);
    foreach (PLAYBACK_FILE_EXTENSIONS as $ext) {
        if (substr($path, -strlen($ext)) === $ext) {
            return true;
        }
    }
    return false;
}

function isAlreadyEmbedUrl(string $url): bool
{
    $lower = strtolower($url);
    return strpos($lower, 'youtube.com/embed/') !== false
        || strpos($lower, 'youtube-nocookie.com/embed/') !== false
        || strpos($lower, 'player.vimeo.com/video/') !== false
        || strpos($lower, 'facebook.com/plugins/video.php') !== false;
}

/**
 * Extract a YouTube video id from watch?v=, youtu.be/, /shorts/,
 * /embed/, /live/ and /v/ URLs. Returns null when not a YouTube URL
 * or when no id can be found.
 */
function extractYouTubeId(string $raw): ?string
{
    $parts = parse_url($raw);
    if ($parts === false || empty($parts['host'])) {
        return null;
    }
    $host = strtolower(preg_replace('/^www\./', '', $parts['host']));
    $path = $parts['path'] ?? '';

    if ($host === 'youtube.com' || $host === 'm.youtube.com' || $host === 'music.youtube.com') {
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            if (!empty($query['v']) && isValidVideoId((string) $query['v'])) {
                return (string) $query['v'];
            }
        }
        if (preg_match('~^/(?:embed|shorts|live|v)/([^/?#]+)~', $path, $m)
            && isValidVideoId($m[1])
        ) {
            return $m[1];
        }
        return null;
    }

    if ($host === 'youtu.be') {
        $id = trim($path, '/');
        $id = explode('/', $id)[0];
        return isValidVideoId($id) ? $id : null;
    }

    if ($host === 'youtube-nocookie.com') {
        if (preg_match('~^/embed/([^/?#]+)~', $path, $m) && isValidVideoId($m[1])) {
            return $m[1];
        }
    }

    return null;
}

/**
 * Extract a numeric Vimeo id from vimeo.com/<id> or
 * player.vimeo.com/video/<id>. Returns null otherwise.
 */
function extractVimeoId(string $raw): ?string
{
    $parts = parse_url($raw);
    if ($parts === false || empty($parts['host'])) {
        return null;
    }
    $host = strtolower(preg_replace('/^www\./', '', $parts['host']));
    $path = $parts['path'] ?? '';

    if ($host === 'vimeo.com') {
        if (preg_match('#^/(\d+)#', $path, $m)) {
            return $m[1];
        }
        return null;
    }

    if ($host === 'player.vimeo.com') {
        if (preg_match('#^/video/(\d+)#', $path, $m)) {
            return $m[1];
        }
    }

    return null;
}

/**
 * Extract a Facebook video id from watch/?v=, fb.watch/<code> and
 * .../videos/<id> URLs. Returns null when not a Facebook video URL.
 * (The embed URL uses the original URL, not this id.)
 */
function extractFacebookVideoId(string $raw): ?string
{
    $parts = parse_url($raw);
    if ($parts === false || empty($parts['host'])) {
        return null;
    }
    $host = strtolower(preg_replace('/^www\./', '', $parts['host']));
    $path = $parts['path'] ?? '';

    if ($host === 'fb.watch') {
        $id = trim($path, '/');
        $id = explode('/', $id)[0];
        return $id !== '' ? $id : null;
    }

    if ($host === 'facebook.com' || $host === 'fb.com') {
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
            if (!empty($query['v'])) {
                return (string) $query['v'];
            }
        }
        if (preg_match('#/videos/(\d+)#', $path, $m)) {
            return $m[1];
        }
    }

    return null;
}

function isValidVideoId(string $id): bool
{
    return (bool) preg_match('/^[A-Za-z0-9_-]{6,20}$/', $id);
}

// ---------------------------------------------------------------------------
// Signed stream tokens (used by stream.php)
// ---------------------------------------------------------------------------

/**
 * Generate a signed stream token for one student and one video.
 *
 * Format: "<videoId>.<userId>.<expiry>.<hmac-hex>" where the HMAC-SHA256
 * covers "videoId.userId.expiry" with $secret (APP_SECRET from config.php).
 * Valid for STREAM_TOKEN_TTL seconds (2 hours) from creation.
 *
 * @param int|string $videoId
 * @param int|string $userId
 * @param string     $secret APP_SECRET from config.php; must be non-empty.
 * @throws InvalidArgumentException when $secret is empty.
 */
function generateStreamToken($videoId, $userId, string $secret): string
{
    if ($secret === '') {
        throw new InvalidArgumentException('Stream token secret (APP_SECRET) must not be empty.');
    }

    $videoId = (int) $videoId;
    $userId  = (int) $userId;
    $expiry  = time() + STREAM_TOKEN_TTL;

    $payload   = $videoId . '.' . $userId . '.' . $expiry;
    $signature = hash_hmac('sha256', $payload, $secret);

    return $payload . '.' . $signature;
}

/**
 * Verify a stream token produced by generateStreamToken().
 *
 * @param mixed  $token  Token string from the request.
 * @param string $secret APP_SECRET from config.php.
 * @return array{video_id:int, user_id:int, expires_at:int}|false
 *         The decoded token on success, or false when the token is
 *         malformed, the signature does not match, or it has expired.
 */
function verifyStreamToken($token, string $secret)
{
    if (!is_string($token) || $token === '' || $secret === '') {
        return false;
    }

    $parts = explode('.', $token);
    if (count($parts) !== 4) {
        return false;
    }

    [$videoId, $userId, $expiry, $signature] = $parts;

    if (!ctype_digit($videoId) || !ctype_digit($userId) || !ctype_digit($expiry)) {
        return false;
    }

    $expiry = (int) $expiry;
    if ($expiry <= time()) {
        return false; // Expired.
    }

    $payload  = $videoId . '.' . $userId . '.' . $expiry;
    $expected = hash_hmac('sha256', $payload, $secret);

    if (!hash_equals($expected, $signature)) {
        return false;
    }

    return [
        'video_id'   => (int) $videoId,
        'user_id'    => (int) $userId,
        'expires_at' => $expiry,
    ];
}
