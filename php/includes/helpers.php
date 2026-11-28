<?php
/**
 * includes/helpers.php — Small shared helpers for the PHP LMS.
 *
 * Escaping, redirects, flash messages, CSRF tokens, durations, dates
 * and slugs. Pure output helpers only; no database access here.
 * PHP 7.4+ / 8.x, no frameworks.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

/**
 * Escape a value for safe HTML output.
 *
 * @param mixed $value
 */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

/** Alias of e() — both names are used across the frontend pages. */
function esc($value): string
{
    return e($value);
}

/**
 * Redirect to a (relative) URL and stop execution.
 */
function redirect(string $url): void
{
    if (!headers_sent()) {
        header('Location: ' . $url);
    }
    exit;
}

/**
 * Flash messages, stored in the session and shown once.
 *
 *   flash('success', 'Batch saved.');   // set
 *   flash('error', 'Something failed.'); // set
 *   $flash = flash();                    // get + clear: ['type'=>..., 'message'=>...] or null
 *
 * @param string|null $type    'success' or 'error' when setting.
 * @param string|null $message Message text when setting.
 * @return array{type:string, message:string}|null
 */
function flash(?string $type = null, ?string $message = null): ?array
{
    if ($type !== null && $message !== null) {
        $_SESSION['flash'] = [
            'type'    => $type === 'success' ? 'success' : 'error',
            'message' => $message,
        ];
        return $_SESSION['flash'];
    }

    if (empty($_SESSION['flash']) || !is_array($_SESSION['flash'])) {
        return null;
    }

    $flash = $_SESSION['flash'];
    unset($_SESSION['flash']);

    return $flash;
}

/**
 * Render any pending flash message as HTML and clear it.
 * Returns '' when there is no message.
 */
function displayFlash(): string
{
    $flash = flash();
    if ($flash === null) {
        return '';
    }

    $class = $flash['type'] === 'success' ? 'flash flash-success' : 'flash flash-error';

    return '<div class="' . $class . '" role="alert">' . e($flash['message']) . '</div>';
}

/**
 * Return (creating if needed) the CSRF token for this session.
 */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

/**
 * Check a submitted CSRF token against the session token.
 * Always use hash_equals() so the comparison is timing-safe.
 *
 * @param mixed $token
 */
function verify_csrf($token): bool
{
    if (!is_string($token) || $token === ''
        || empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])
    ) {
        return false;
    }

    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Hidden <input> carrying the current CSRF token, for use inside <form>s.
 */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * Format a duration in seconds as H:MM:SS (or M:SS under one hour).
 * Examples: 65 -> "1:05", 3723 -> "1:02:03", 0 -> "0:00".
 *
 * @param mixed $seconds
 */
function formatDuration($seconds): string
{
    $seconds = max(0, (int) $seconds);
    $hours   = (int) floor($seconds / 3600);
    $minutes = (int) floor(($seconds % 3600) / 60);
    $secs    = $seconds % 60;

    if ($hours > 0) {
        return sprintf('%d:%02d:%02d', $hours, $minutes, $secs);
    }

    return sprintf('%d:%02d', $minutes, $secs);
}

/**
 * Human-readable relative time, e.g. "just now", "5 minutes ago",
 * "2 hours ago", "3 days ago", "12 Jan 2026" for older dates.
 * Future dates read as "in 5 minutes" etc.
 *
 * @param string|int|DateTimeInterface|null $datetime 'Y-m-d H:i:s', timestamp, DateTime, or null.
 */
function timeAgo($datetime): string
{
    if ($datetime === null || $datetime === '') {
        return '';
    }

    if ($datetime instanceof DateTimeInterface) {
        $time = $datetime->getTimestamp();
    } elseif (is_int($datetime)) {
        $time = $datetime;
    } else {
        $time = strtotime((string) $datetime);
        if ($time === false) {
            return '';
        }
    }

    $diff    = time() - $time;
    $future  = $diff < 0;
    $diff    = abs($diff);
    $suffix  = $future ? 'from now' : 'ago';

    if ($diff < 60) {
        return $future ? 'in a moment' : 'just now';
    }

    $units = [
        [31536000, 'year'],
        [2592000,  'month'],
        [604800,   'week'],
        [86400,    'day'],
        [3600,     'hour'],
        [60,       'minute'],
    ];

    foreach ($units as [$seconds, $label]) {
        if ($diff >= $seconds) {
            $value  = (int) floor($diff / $seconds);
            $plural = $value === 1 ? '' : 's';
            return $future
                ? "in {$value} {$label}{$plural}"
                : "{$value} {$label}{$plural} ago";
        }
    }

    return date('j M Y', $time);
}

/**
 * Turn text into a URL-safe slug: "Batch 01 — Python!" -> "batch-01-python".
 */
function slugify(string $text): string
{
    $text = trim($text);

    if (function_exists('iconv')) {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
        if (is_string($converted) && $converted !== '') {
            $text = $converted;
        }
    }

    $text = strtolower($text);
    $text = preg_replace('/[^a-z0-9]+/', '-', $text);
    $text = trim((string) $text, '-');

    return $text === '' ? 'item' : $text;
}
