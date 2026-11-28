<?php
/**
 * progress.php — AJAX endpoint for saving student watch progress.
 *
 * POST (form-encoded or JSON) with:
 *   video_id    int, required — the video being watched
 *   percent     float 0–100, optional — watch percent (default: unchanged)
 *   completed   bool-ish, optional — when truthy, marks the video complete
 *   csrf_token  string, required — from csrf_token(), sent as a POST field
 *               or as an X-CSRF-Token request header
 *
 * Responds JSON: {success, message, video_id?, percent?, completed?}.
 *
 * Security, all server-side:
 *   - the caller must be signed in as a student (admins get 403);
 *   - the CSRF token must match the session token;
 *   - saveProgress()/markComplete() in includes/student.php re-check
 *     enrolment: the video must be published, due, and in a batch the
 *     student is enrolled in, or the save is refused with success=false.
 *
 * Example (fetch):
 *   fetch('progress.php', {method: 'POST',
 *     headers: {'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken},
 *     body: JSON.stringify({video_id: 12, percent: 45})})
 */

require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/student.php';

/**
 * Plain form posts (no JS: the Mark complete buttons in learn.php /
 * player.php are real <form>s) carry a `redirect` field. For those,
 * answer with a flash message + redirect back instead of a bare JSON
 * page. AJAX / JSON callers always get JSON.
 */
$progressIsAjax = (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest')
    || stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') !== false;
$progressRedirect = '';
if (!$progressIsAjax) {
    $candidate = (string) ($_POST['redirect'] ?? '');
    // Only relative in-app targets (never an external URL, never ..).
    if ($candidate !== '' && strpos($candidate, '://') === false
        && strpos($candidate, '..') === false
        && preg_match('#^[A-Za-z0-9_][A-Za-z0-9_./?=&%+-]*$#', $candidate) === 1
    ) {
        $progressRedirect = $candidate;
    }
}

function progressRespond(int $httpStatus, array $payload): void
{
    global $progressRedirect;
    if ($progressRedirect !== '') {
        flash($payload['success'] ? 'success' : 'error', (string) ($payload['message'] ?? 'Done.'));
        redirect($progressRedirect);
    }
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($httpStatus);
    echo json_encode($payload);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    progressRespond(405, ['success' => false, 'message' => 'POST only.']);
}

$user = currentUser();
if ($user === null) {
    progressRespond(401, ['success' => false, 'message' => 'Please sign in to continue.']);
}
if (!isStudent()) {
    progressRespond(403, ['success' => false, 'message' => 'This endpoint is for students only.']);
}

// Accept form-encoded or JSON bodies.
$input = $_POST;
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (stripos($contentType, 'application/json') !== false) {
    $decoded = json_decode(file_get_contents('php://input'), true);
    if (is_array($decoded)) {
        $input = $decoded;
    }
}

$csrf = $input['csrf_token'] ?? $input['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);
if (!verify_csrf($csrf)) {
    progressRespond(403, ['success' => false, 'message' => 'Invalid or missing CSRF token.']);
}

$videoId = (int) ($input['video_id'] ?? 0);
if ($videoId <= 0) {
    progressRespond(400, ['success' => false, 'message' => 'A valid video_id is required.']);
}

$completedFlag = !empty($input['completed'])
    && $input['completed'] !== '0' && $input['completed'] !== 'false';

if ($completedFlag) {
    $result = markComplete(db(), (int) $user['id'], $videoId);
    if ($result['success']) {
        $result['percent']   = 100.0;
        $result['completed'] = true;
    }
    progressRespond($result['success'] ? 200 : 403, $result);
}

if (!isset($input['percent']) || !is_numeric($input['percent'])) {
    progressRespond(400, ['success' => false, 'message' => 'percent (0–100) is required.']);
}

$result = saveProgress(db(), (int) $user['id'], $videoId, (float) $input['percent']);
progressRespond($result['success'] ? 200 : 403, $result);
