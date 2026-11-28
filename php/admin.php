<?php
/**
 * admin.php — Admin dashboard: batches, videos, students.
 *
 * Backend used: includes/auth.php, includes/db.php (db()),
 * includes/helpers.php (e(), csrf_field(), verify_csrf(), flash(),
 * displayFlash(), formatDuration(), redirect()), includes/admin_actions.php
 * (createBatch/updateBatch/deleteBatch, createVideo/updateVideo/
 * deleteVideo/reorderVideo/publishVideo/scheduleVideo/archiveVideo/
 * publishAllDrafts/duplicateBatch, revokeAccess, listBatches,
 * listVideosForBatch).
 *
 * NOTE (fixed 2026-11-24 by verification): the backend mismatches
 * this page used to work around are fixed in includes/:
 *  1. enrolStudent()/grantAccess() and listStudents() now select
 *     users.name AS full_name (schema column is `name`).
 *  2. createVideo()/updateVideo()/duplicateBatch() now write the
 *     provider / provider_video_id / sync_status columns.
 *  3. requireAdmin() now redirects non-admins to learn.php (there is
 *     no dashboard.php). This page still gates access itself, and the
 *     direct-SQL helpers below are kept as a safety net.
 *
 * Every form posts to this page (POST-redirect-GET) with a CSRF token
 * and shows a flash success/error message. No dead buttons.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/video.php';
require_once __DIR__ . '/includes/student.php';
require_once __DIR__ . '/includes/admin_actions.php';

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

$user = lms_current_user();
if ($user === null) { redirect('login.php'); }
if (($user['role'] ?? 'student') !== 'admin') { redirect('learn.php'); }
$adminId = (int) $user['id'];

try {
    $pdo = db();
} catch (Throwable $ex) {
    http_response_code(500);
    echo 'Could not connect to the database. Please run setup.php first.';
    exit;
}

/** Save provider + provider_video_id (columns createVideo/updateVideo ignore). */
function admin_save_provider(PDO $pdo, int $videoId, string $provider, string $providerVideoId): void
{
    $allowed = ['muse_ai', 'meta', 'direct', 'mock'];
    if (!in_array($provider, $allowed, true)) { $provider = 'direct'; }
    $st = $pdo->prepare('UPDATE videos SET provider = ?, provider_video_id = ? WHERE id = ?');
    $st->execute([$provider, $providerVideoId !== '' ? $providerVideoId : null, $videoId]);
}
/** After duplicateBatch(): copy provider fields from source to new batch. */
function admin_copy_provider_fields(PDO $pdo, int $sourceBatchId, int $newBatchId): void
{
    $st = $pdo->prepare(
        'UPDATE videos dst JOIN videos src
            ON src.batch_id = ? AND dst.batch_id = ? AND dst.session_number = src.session_number
         SET dst.provider = src.provider, dst.provider_video_id = src.provider_video_id,
             dst.sync_status = src.sync_status'
    );
    $st->execute([$sourceBatchId, $newBatchId]);
}
/** Direct enrolment (kept alongside enrolStudent() as a safety net). */
function admin_enrol_direct(PDO $pdo, int $studentId, int $batchId, ?int $grantedBy): array
{
    try {
        $st = $pdo->prepare('SELECT id, name, email, role FROM users WHERE id = ? LIMIT 1');
        $st->execute([$studentId]);
        $u = $st->fetch();
        if (!$u) { return ['success' => false, 'message' => 'Student not found.']; }
        if ($u['role'] !== 'student') { return ['success' => false, 'message' => 'Only students can be enrolled in a batch.']; }
        $st = $pdo->prepare('SELECT id FROM batches WHERE id = ? LIMIT 1');
        $st->execute([$batchId]);
        if (!$st->fetch()) { return ['success' => false, 'message' => 'Batch not found.']; }
        $st = $pdo->prepare('INSERT INTO enrollments (user_id, batch_id, granted_by) VALUES (?, ?, ?)');
        $st->execute([$studentId, $batchId, $grantedBy]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') { return ['success' => false, 'message' => 'That student is already enrolled in this batch.']; }
        return ['success' => false, 'message' => 'Could not enrol the student. Please try again.'];
    }
    $label = ($u['name'] ?? '') !== '' ? $u['name'] : $u['email'];
    return ['success' => true, 'message' => $label . ' enrolled.'];
}
function admin_flash_result(array $result): void
{
    flash($result['success'] ? 'success' : 'error', $result['message'] ?? 'Done.');
}
function admin_back_to(int $batchId = 0, string $tab = 'videos'): void
{
    $url = 'admin.php';
    $q = [];
    if ($batchId > 0) { $q['batch'] = $batchId; }
    if ($tab !== 'videos') { $q['tab'] = $tab; }
    if ($q) { $url .= '?' . http_build_query($q); }
    redirect($url);
}

/* ================= POST handlers (all CSRF-checked, PRG) ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $batchId = (int) ($_POST['batch_id'] ?? $_GET['batch'] ?? 0);
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        flash('error', 'Security check failed. Please try again.');
        admin_back_to($batchId);
    }

    if ($action === 'create_batch') {
        admin_flash_result(createBatch($pdo, [
            'name' => $_POST['name'] ?? '', 'status' => $_POST['status'] ?? 'upcoming',
            'description' => $_POST['description'] ?? '',
            'start_date' => $_POST['start_date'] ?? '', 'end_date' => $_POST['end_date'] ?? '',
        ], $adminId));
        admin_back_to($batchId);
    } elseif ($action === 'update_batch') {
        $id = (int) ($_POST['id'] ?? 0);
        admin_flash_result(updateBatch($pdo, $id, [
            'name' => $_POST['name'] ?? '', 'status' => $_POST['status'] ?? 'upcoming',
            'description' => $_POST['description'] ?? '',
            'start_date' => $_POST['start_date'] ?? '', 'end_date' => $_POST['end_date'] ?? '',
        ]));
        admin_back_to($id);
    } elseif ($action === 'delete_batch') {
        $id = (int) ($_POST['id'] ?? 0);
        admin_flash_result(deleteBatch($pdo, $id));
        admin_back_to(0);
    } elseif ($action === 'duplicate_batch') {
        $id = (int) ($_POST['id'] ?? 0);
        $result = duplicateBatch($pdo, $id, trim((string) ($_POST['new_name'] ?? '')) !== '' ? trim((string) $_POST['new_name']) : null);
        if ($result['success'] && !empty($result['batch_id'])) {
            admin_copy_provider_fields($pdo, $id, (int) $result['batch_id']);
        }
        admin_flash_result($result);
        admin_back_to(!empty($result['batch_id']) ? (int) $result['batch_id'] : $id);
    } elseif ($action === 'save_video') {
        $videoId = (int) ($_POST['video_id'] ?? 0);
        $durationMin = trim((string) ($_POST['duration_minutes'] ?? ''));
        $durationSec = ($durationMin !== '' && is_numeric($durationMin)) ? (int) round((float) $durationMin * 60) : null;
        $data = [
            'batch_id' => (int) ($_POST['batch_id'] ?? 0),
            'title' => $_POST['title'] ?? '',
            'description' => $_POST['description'] ?? '',
            'language' => $_POST['language'] ?? 'General',
            'topic' => $_POST['topic'] ?? '',
            'duration_seconds' => $durationSec,
            'status' => $_POST['status'] ?? 'draft',
            'release_at' => $_POST['release_at'] ?? '',
            'notes' => $_POST['notes'] ?? '',
            'resources_url' => $_POST['resources_url'] ?? '',
            'playback_url' => $_POST['playback_url'] ?? '',
            'thumbnail_url' => $_POST['thumbnail_url'] ?? '',
        ];
        if (trim((string) ($_POST['session_number'] ?? '')) !== '') {
            $data['session_number'] = (int) $_POST['session_number'];
        }
        if ($videoId > 0) {
            $result = updateVideo($pdo, $videoId, $data);
            if ($result['success']) {
                admin_save_provider($pdo, $videoId, (string) ($_POST['provider'] ?? 'direct'), trim((string) ($_POST['provider_video_id'] ?? '')));
            }
        } else {
            $result = createVideo($pdo, $data);
            if ($result['success'] && !empty($result['video_id'])) {
                admin_save_provider($pdo, (int) $result['video_id'], (string) ($_POST['provider'] ?? 'direct'), trim((string) ($_POST['provider_video_id'] ?? '')));
            }
        }
        admin_flash_result($result);
        admin_back_to((int) $data['batch_id']);
    } elseif ($action === 'video_action') {
        $videoId = (int) ($_POST['video_id'] ?? 0);
        $op = $_POST['op'] ?? '';
        if ($op === 'publish') { $result = publishVideo($pdo, $videoId); }
        elseif ($op === 'archive') { $result = archiveVideo($pdo, $videoId); }
        elseif ($op === 'delete') { $result = deleteVideo($pdo, $videoId); }
        elseif ($op === 'move_up') { $result = reorderVideo($pdo, $videoId, 'up'); }
        elseif ($op === 'move_down') { $result = reorderVideo($pdo, $videoId, 'down'); }
        elseif ($op === 'schedule') {
            $v = adminVideoById($pdo, $videoId);
            if ($v === null) { $result = ['success' => false, 'message' => 'Video not found.']; }
            elseif (empty($v['release_at'])) { $result = ['success' => false, 'message' => 'Set a release date/time first — edit the video and pick a date, then schedule it.']; }
            else { $result = scheduleVideo($pdo, $videoId, (string) $v['release_at']); }
        } else { $result = ['success' => false, 'message' => 'Unknown video action.']; }
        admin_flash_result($result);
        admin_back_to($batchId);
    } elseif ($action === 'publish_all_drafts') {
        admin_flash_result(publishAllDrafts($pdo, $batchId));
        admin_back_to($batchId);
    } elseif ($action === 'copy_video') {
        $videoId = (int) ($_POST['video_id'] ?? 0);
        $targetBatch = (int) ($_POST['target_batch_id'] ?? 0);
        $src = adminVideoById($pdo, $videoId);
        if ($src === null) { $result = ['success' => false, 'message' => 'Video not found.']; }
        elseif ($targetBatch <= 0 || adminBatchById($pdo, $targetBatch) === null) { $result = ['success' => false, 'message' => 'Choose a valid target batch.']; }
        elseif ($targetBatch === (int) $src['batch_id']) { $result = ['success' => false, 'message' => 'That video is already in the selected batch.']; }
        else {
            $data = [
                'batch_id' => $targetBatch, 'title' => $src['title'], 'description' => $src['description'],
                'language' => $src['language'], 'topic' => $src['topic'],
                'duration_seconds' => $src['duration_seconds'], 'status' => 'draft',
                'release_at' => $src['release_at'], 'notes' => $src['notes'],
                'resources_url' => $src['resources_url'], 'playback_url' => $src['playback_url'],
                'thumbnail_url' => $src['thumbnail_url'],
            ];
            $result = createVideo($pdo, $data);
            if ($result['success'] && !empty($result['video_id'])) {
                admin_save_provider($pdo, (int) $result['video_id'], (string) ($src['provider'] ?? 'direct'), (string) ($src['provider_video_id'] ?? ''));
                $result['message'] = 'Video copied to the target batch as a draft.';
            }
        }
        admin_flash_result($result);
        admin_back_to($batchId);
    } elseif ($action === 'create_student') {
        $name = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $enrolBatch = (int) ($_POST['batch_id'] ?? 0);
        if ($name === '' || $email === '' || $password === '') {
            $result = ['success' => false, 'message' => 'Name, email and password are all required.'];
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $result = ['success' => false, 'message' => 'Enter a valid email address.'];
        } elseif (strlen($password) < 8) {
            $result = ['success' => false, 'message' => 'Password must be at least 8 characters.'];
        } else {
            try {
                $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $st->execute([$email]);
                if ($st->fetch()) {
                    $result = ['success' => false, 'message' => 'An account with that email already exists.'];
                } else {
                    $st = $pdo->prepare("INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'student')");
                    $st->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
                    $newId = (int) $pdo->lastInsertId();
                    $result = ['success' => true, 'message' => "Student “{$name}” created."];
                    if ($enrolBatch > 0) {
                        $enrol = admin_enrol_direct($pdo, $newId, $enrolBatch, $adminId);
                        $result['message'] .= $enrol['success'] ? ' Enrolled in the selected batch.' : ' (Could not enrol: ' . $enrol['message'] . ')';
                    }
                }
            } catch (Throwable $ex) {
                $result = ['success' => false, 'message' => 'Could not create the student. Please try again.'];
            }
        }
        admin_flash_result($result);
        admin_back_to($batchId, 'students');
    } elseif ($action === 'enrol_student' || $action === 'grant_access') {
        $studentId = (int) ($_POST['student_id'] ?? 0);
        $targetBatch = (int) ($_POST['target_batch_id'] ?? $_POST['batch_id'] ?? 0);
        admin_flash_result(admin_enrol_direct($pdo, $studentId, $targetBatch, $adminId));
        admin_back_to($batchId, 'students');
    } elseif ($action === 'revoke_access' || $action === 'remove_enrolment') {
        $studentId = (int) ($_POST['student_id'] ?? 0);
        $targetBatch = (int) ($_POST['target_batch_id'] ?? $_POST['batch_id'] ?? 0);
        admin_flash_result(revokeAccess($pdo, $studentId, $targetBatch));
        admin_back_to($batchId, 'students');
    } else {
        flash('error', 'Unknown action.');
        admin_back_to($batchId);
    }
}

/* ================= Load dashboard data ================= */
$counts = ['batches' => 0, 'videos' => 0, 'students' => 0, 'published' => 0, 'draft' => 0, 'scheduled' => 0];
try {
    $counts['batches'] = (int) $pdo->query('SELECT COUNT(*) FROM batches')->fetchColumn();
    $counts['videos'] = (int) $pdo->query('SELECT COUNT(*) FROM videos')->fetchColumn();
    $counts['students'] = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'student'")->fetchColumn();
    $counts['published'] = (int) $pdo->query("SELECT COUNT(*) FROM videos WHERE status = 'published'")->fetchColumn();
    $counts['draft'] = (int) $pdo->query("SELECT COUNT(*) FROM videos WHERE status = 'draft'")->fetchColumn();
    $counts['scheduled'] = (int) $pdo->query("SELECT COUNT(*) FROM videos WHERE status = 'scheduled'")->fetchColumn();
} catch (Throwable $e) { /* counts stay zero; tables below still try */ }

$batches = [];
try { $batches = listBatches($pdo); } catch (Throwable $e) { $batches = []; }

$selectedBatchId = (int) ($_GET['batch'] ?? 0);
if ($selectedBatchId <= 0 && $batches !== []) { $selectedBatchId = (int) $batches[0]['id']; }
$selectedBatch = null;
foreach ($batches as $b) { if ((int) $b['id'] === $selectedBatchId) { $selectedBatch = $b; break; } }

$videos = [];
if ($selectedBatch !== null) {
    try { $videos = listVideosForBatch($pdo, $selectedBatchId); } catch (Throwable $e) { $videos = []; }
}

$batchProgress = [];
try {
    $bpRows = $pdo->query("SELECT batch_id, COUNT(*) AS total, COALESCE(SUM(status = 'published'), 0) AS published FROM videos GROUP BY batch_id")->fetchAll();
    foreach ($bpRows as $r) { $batchProgress[(int) $r['batch_id']] = ['total' => (int) $r['total'], 'published' => (int) $r['published']]; }
} catch (Throwable $e) { $batchProgress = []; }

/* Students (direct query, kept alongside listStudents() as a safety net). */
$students = [];
$studentProgress = [];
$studentBatches = [];
try {
    $students = $pdo->query(
        'SELECT u.id, u.name, u.email, u.created_at,
                GROUP_CONCAT(b.name ORDER BY b.name SEPARATOR \', \') AS batch_names
           FROM users u
           LEFT JOIN enrollments e ON e.user_id = u.id
           LEFT JOIN batches b ON b.id = e.batch_id
          WHERE u.role = \'student\'
          GROUP BY u.id, u.name, u.email, u.created_at
          ORDER BY u.name ASC, u.email ASC'
    )->fetchAll();
    $progRows = $pdo->query(
        'SELECT u.id AS user_id, COUNT(DISTINCT v.id) AS total,
                COALESCE(SUM(p.completed), 0) AS done_count
           FROM users u
           JOIN enrollments e ON e.user_id = u.id
           JOIN videos v ON v.batch_id = e.batch_id
                AND v.status = \'published\' AND (v.release_at IS NULL OR v.release_at <= NOW())
           LEFT JOIN video_progress p ON p.video_id = v.id AND p.user_id = u.id
          WHERE u.role = \'student\'
          GROUP BY u.id'
    )->fetchAll();
    foreach ($progRows as $r) { $studentProgress[(int) $r['user_id']] = $r; }
    $enrolRows = $pdo->query(
        'SELECT e.user_id, e.batch_id, b.name AS batch_name FROM enrollments e JOIN batches b ON b.id = e.batch_id ORDER BY b.name'
    )->fetchAll();
    foreach ($enrolRows as $r) { $studentBatches[(int) $r['user_id']][] = $r; }
} catch (Throwable $e) { $students = []; }

$editVideo = null;
if ((int) ($_GET['edit_video'] ?? 0) > 0) {
    $editVideo = adminVideoById($pdo, (int) $_GET['edit_video']);
}
$editBatch = null;
if ((int) ($_GET['edit_batch'] ?? 0) > 0) {
    $editBatch = adminBatchById($pdo, (int) $_GET['edit_batch']);
}
$tab = ($_GET['tab'] ?? 'videos') === 'students' ? 'students' : 'videos';
$adminName = ($user['name'] ?? '') !== '' ? $user['name'] : $user['email'];

function admin_dt_local(?string $dbDatetime): string
{
    if ($dbDatetime === null || $dbDatetime === '') { return ''; }
    $ts = strtotime($dbDatetime);
    return $ts === false ? '' : date('Y-m-d\TH:i', $ts);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Admin — LMS | Beginner Python &amp; Java</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="site-header">
  <div class="wrap">
    <a class="brand" href="index.php"><span class="brand-mark">L</span>LMS <span>Python &amp; Java</span></a>
    <nav aria-label="Account">
      <span class="who"><span class="who-avatar" aria-hidden="true"><?= e(strtoupper(substr($adminName, 0, 1))) ?></span><span class="who-name"><?= e($adminName) ?></span> <span class="who-role">Admin</span></span>
      <a href="admin.php" class="active" aria-current="page">Admin</a>
      <a href="learn.php">Student view</a>
      <a href="login.php?logout=1">Sign out</a>
    </nav>
  </div>
</header>
<main class="wrap">
  <div class="page-head">
    <div class="head-text">
      <h1>Admin dashboard</h1>
      <p>Batches, videos and students for the beginner Python &amp; Java course.</p>
    </div>
    <p class="totals-strip"><strong><?= $counts['batches'] ?></strong> batches · <strong><?= $counts['videos'] ?></strong> videos · <strong><?= $counts['students'] ?></strong> students</p>
  </div>
  <?= displayFlash() ?>

  <div class="grid stats" role="region" aria-label="Totals">
    <div class="card stat-card stat-published"><div class="num"><?= $counts['published'] ?></div><div class="lbl">Published</div><div class="sub">Live for students</div></div>
    <div class="card stat-card stat-draft"><div class="num"><?= $counts['draft'] ?></div><div class="lbl">Draft</div><div class="sub">Not yet published</div></div>
    <div class="card stat-card stat-scheduled"><div class="num"><?= $counts['scheduled'] ?></div><div class="lbl">Scheduled</div><div class="sub">Drip release queued</div></div>
    <div class="card stat-card stat-students"><div class="num"><?= $counts['students'] ?></div><div class="lbl">Students</div><div class="sub">Enrolled accounts</div></div>
  </div>

  <div class="tabs" data-tabs role="tablist" aria-label="Admin sections">
    <button type="button" class="tab-btn <?= $tab === 'videos' ? 'active' : '' ?>" data-tab-target="panel-videos" role="tab" aria-selected="<?= $tab === 'videos' ? 'true' : 'false' ?>">Batches &amp; videos</button>
    <button type="button" class="tab-btn <?= $tab === 'students' ? 'active' : '' ?>" data-tab-target="panel-students" role="tab" aria-selected="<?= $tab === 'students' ? 'true' : 'false' ?>">Students <span class="tab-count"><?= count($students) ?></span></button>
  </div>

  <!-- ============ BATCHES & VIDEOS ============ -->
  <div class="tab-panel" id="panel-videos" <?= $tab === 'videos' ? '' : 'hidden' ?>>
    <section class="card">
      <div class="section-head">
        <h2>Batches</h2>
        <button type="button" class="btn" data-toggle-target="create-batch-form" aria-expanded="<?= $editBatch ? 'true' : 'false' ?>"><?= $editBatch ? 'Editing ' . e($editBatch['name']) : '+ Create batch' ?></button>
      </div>
      <div id="create-batch-form" class="form-panel" <?= $editBatch ? '' : 'hidden' ?>>
        <form method="post" action="admin.php">
          <input type="hidden" name="action" value="<?= $editBatch ? 'update_batch' : 'create_batch' ?>">
          <?php if ($editBatch): ?><input type="hidden" name="id" value="<?= (int) $editBatch['id'] ?>"><?php endif; ?>
          <?= csrf_field() ?>
          <div class="form-grid">
            <div class="field">
              <label for="batch-name">Batch name</label>
              <input id="batch-name" type="text" name="name" required maxlength="255" value="<?= e($editBatch['name'] ?? '') ?>" placeholder="e.g. Batch 04">
            </div>
            <div class="field">
              <label for="batch-status">Status</label>
              <select id="batch-status" name="status">
                <?php foreach (['upcoming', 'active', 'completed', 'archived'] as $s): ?>
                  <option value="<?= $s ?>" <?= (($editBatch['status'] ?? 'upcoming') === $s) ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field full">
              <label for="batch-desc">Description</label>
              <textarea id="batch-desc" name="description"><?= e($editBatch['description'] ?? '') ?></textarea>
            </div>
            <div class="field">
              <label for="batch-start">Start date</label>
              <input id="batch-start" type="date" name="start_date" value="<?= e($editBatch['start_date'] ?? '') ?>">
            </div>
            <div class="field">
              <label for="batch-end">End date</label>
              <input id="batch-end" type="date" name="end_date" value="<?= e($editBatch['end_date'] ?? '') ?>">
            </div>
          </div>
          <button class="btn" type="submit"><?= $editBatch ? 'Save batch' : 'Create batch' ?></button>
          <?php if ($editBatch): ?><a class="btn secondary" href="admin.php">Cancel edit</a><?php endif; ?>
        </form>
      </div>

      <?php if ($batches === []): ?>
        <div class="empty-state">
          <div class="empty-icon" aria-hidden="true">📚</div>
          <h3>No batches yet</h3>
          <p>Create the first batch to start adding lessons.</p>
          <button type="button" class="btn" data-toggle-target="create-batch-form" aria-expanded="false">+ Create batch</button>
        </div>
      <?php else: ?>
      <div class="tabs pill-tabs" role="tablist" aria-label="Batches">
        <?php foreach ($batches as $b):
          $bp = $batchProgress[(int) $b['id']] ?? ['total' => (int) ($b['video_count'] ?? 0), 'published' => 0];
        ?>
          <a class="tab-btn <?= (int) $b['id'] === $selectedBatchId ? 'active' : '' ?>"
             href="admin.php?batch=<?= (int) $b['id'] ?>" role="tab"
             aria-selected="<?= (int) $b['id'] === $selectedBatchId ? 'true' : 'false' ?>"><?= e($b['name']) ?> <span class="tab-count"><?= (int) $bp['published'] ?>/<?= (int) $bp['total'] ?></span></a>
        <?php endforeach; ?>
      </div>

      <div class="batch-overview" aria-label="Batch progress">
        <?php foreach ($batches as $b):
          $bp = $batchProgress[(int) $b['id']] ?? ['total' => 0, 'published' => 0];
          $pct = $bp['total'] > 0 ? (int) round($bp['published'] / $bp['total'] * 100) : 0;
        ?>
          <a class="batch-mini <?= (int) $b['id'] === $selectedBatchId ? 'selected' : '' ?>" href="admin.php?batch=<?= (int) $b['id'] ?>">
            <span class="bm-top"><span class="bm-name"><?= e($b['name']) ?></span><span class="badge <?= e($b['status']) ?>"><?= e($b['status']) ?></span></span>
            <span class="progress-row" style="margin-top:.5rem"><span class="progress" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Published videos in <?= e($b['name']) ?>"><span style="width:<?= $pct ?>%"></span></span><span class="progress-label"><?= $bp['published'] ?>/<?= $bp['total'] ?> published</span></span>
            <span class="bm-meta"><?= (int) ($b['student_count'] ?? 0) ?> student(s) · <?= (int) ($b['video_count'] ?? 0) ?> video(s)</span>
          </a>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php if ($selectedBatch !== null):
        $selTotal = count($videos);
        $selPub = 0; foreach ($videos as $vv) { if (($vv['status'] ?? '') === 'published') { $selPub++; } }
        $selPct = $selTotal > 0 ? (int) round($selPub / $selTotal * 100) : 0;
      ?>
      <div class="batch-hero card" style="margin-bottom:0">
        <div class="section-head">
          <h3 style="margin:0"><?= e($selectedBatch['name']) ?> <span class="badge <?= e($selectedBatch['status']) ?>"><?= e($selectedBatch['status']) ?></span></h3>
          <span class="muted small"><?= (int) ($selectedBatch['student_count'] ?? 0) ?> student(s) · <?= (int) ($selectedBatch['video_count'] ?? 0) ?> video(s)<?php if (!empty($selectedBatch['start_date'])): ?> · starts <?= e($selectedBatch['start_date']) ?><?php endif; ?></span>
        </div>
        <?php if (!empty($selectedBatch['description'])): ?><p class="muted" style="margin-top:0"><?= e($selectedBatch['description']) ?></p><?php endif; ?>
        <div class="progress-row" style="margin-bottom:.85rem">
          <div class="progress" role="progressbar" aria-valuenow="<?= $selPct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Published videos in <?= e($selectedBatch['name']) ?>"><span style="width:<?= $selPct ?>%"></span></div>
          <span class="progress-label"><?= $selPub ?> of <?= $selTotal ?> published (<?= $selPct ?>%)</span>
        </div>
        <div class="btn-row">
          <a class="btn small secondary" href="admin.php?batch=<?= $selectedBatchId ?>&amp;edit_batch=<?= $selectedBatchId ?>">Edit batch</a>
          <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
            <input type="hidden" name="action" value="duplicate_batch">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $selectedBatchId ?>">
            <input type="hidden" name="new_name" value="">
            <button class="btn small secondary" type="submit" data-confirm="Duplicate <?= e($selectedBatch['name']) ?> with all its videos as drafts?">Duplicate batch</button>
          </form>
          <form method="post" action="admin.php" class="inline-form">
            <input type="hidden" name="action" value="delete_batch">
            <?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= $selectedBatchId ?>">
            <button class="btn small danger" type="submit" data-confirm="Delete <?= e($selectedBatch['name']) ?> and ALL its videos? Blocked while students are enrolled.">Delete batch</button>
          </form>
          <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
            <input type="hidden" name="action" value="publish_all_drafts">
            <?= csrf_field() ?>
            <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
            <button class="btn small success" type="submit" data-confirm="Publish ALL draft videos in <?= e($selectedBatch['name']) ?>?">Publish all drafts</button>
          </form>
        </div>
      </div>
      <?php endif; ?>
    </section>

    <?php if ($selectedBatch !== null): ?>
    <section class="card">
      <div class="section-head">
        <h2>Videos — <?= e($selectedBatch['name']) ?></h2>
        <button type="button" class="btn" data-toggle-target="video-form-wrap" aria-expanded="<?= $editVideo ? 'true' : 'false' ?>"><?= $editVideo ? 'Editing lesson ' . (int) $editVideo['session_number'] : '+ Add video' ?></button>
      </div>

      <div id="video-form-wrap" class="form-panel" <?= $editVideo ? '' : 'hidden' ?>>
        <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>">
          <input type="hidden" name="action" value="save_video">
          <?php if ($editVideo): ?><input type="hidden" name="video_id" value="<?= (int) $editVideo['id'] ?>"><?php endif; ?>
          <?= csrf_field() ?>
          <div class="form-grid">
            <div class="field">
              <label for="v-batch">Batch</label>
              <select id="v-batch" name="batch_id">
                <?php foreach ($batches as $b): ?>
                  <option value="<?= (int) $b['id'] ?>" <?= ((int) ($editVideo['batch_id'] ?? $selectedBatchId) === (int) $b['id']) ? 'selected' : '' ?>><?= e($b['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="v-session">Session number (blank = next in batch)</label>
              <input id="v-session" type="number" name="session_number" min="1" step="1" value="<?= e((string) ($editVideo['session_number'] ?? '')) ?>">
            </div>
            <div class="field full">
              <label for="v-title">Title</label>
              <input id="v-title" type="text" name="title" required maxlength="255" value="<?= e($editVideo['title'] ?? '') ?>">
            </div>
            <div class="field full">
              <label for="v-desc">Description</label>
              <textarea id="v-desc" name="description"><?= e($editVideo['description'] ?? '') ?></textarea>
            </div>
            <div class="field">
              <label for="v-lang">Language</label>
              <select id="v-lang" name="language">
                <?php foreach (['Python', 'Java', 'General'] as $l): ?>
                  <option value="<?= $l ?>" <?= (($editVideo['language'] ?? 'General') === $l) ? 'selected' : '' ?>><?= $l ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="v-topic">Topic</label>
              <input id="v-topic" type="text" name="topic" maxlength="255" value="<?= e($editVideo['topic'] ?? '') ?>" placeholder="e.g. Loops">
            </div>
            <div class="field">
              <label for="v-duration">Duration (minutes)</label>
              <input id="v-duration" type="number" name="duration_minutes" min="0" step="0.1" value="<?= $editVideo && $editVideo['duration_seconds'] !== null ? e((string) round(((int) $editVideo['duration_seconds']) / 60, 1)) : '' ?>">
            </div>
            <div class="field">
              <label for="v-status">Status</label>
              <select id="v-status" name="status">
                <?php foreach (['draft', 'scheduled', 'published', 'archived'] as $s): ?>
                  <option value="<?= $s ?>" <?= (($editVideo['status'] ?? 'draft') === $s) ? 'selected' : '' ?>><?= $s ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="v-release">Release at (real date &amp; time — drip release)</label>
              <input id="v-release" type="datetime-local" name="release_at" value="<?= e(admin_dt_local($editVideo['release_at'] ?? null)) ?>">
              <p class="help">Leave empty for immediate release when published. Stored exactly as picked.</p>
            </div>
            <div class="field">
              <label for="v-provider">Provider</label>
              <select id="v-provider" name="provider">
                <?php foreach (['direct', 'muse_ai', 'meta', 'mock'] as $p): ?>
                  <option value="<?= $p ?>" <?= (($editVideo['provider'] ?? 'direct') === $p) ? 'selected' : '' ?>><?= $p ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="field">
              <label for="v-provider-id">Provider video ID</label>
              <input id="v-provider-id" type="text" name="provider_video_id" maxlength="255" value="<?= e($editVideo['provider_video_id'] ?? '') ?>" placeholder="Muse AI / Meta video id, if any">
            </div>
            <div class="field full">
              <label for="v-playback">Playback URL</label>
              <input id="v-playback" type="url" name="playback_url" maxlength="500" value="<?= e($editVideo['playback_url'] ?? '') ?>" placeholder="YouTube watch link, Vimeo link, or direct .mp4 URL">
              <p class="help">Students never see this URL — the player resolves it server-side and direct files stream via a signed token.</p>
            </div>
            <div class="field full">
              <label for="v-thumb">Thumbnail URL</label>
              <input id="v-thumb" type="url" name="thumbnail_url" maxlength="500" value="<?= e($editVideo['thumbnail_url'] ?? '') ?>">
            </div>
            <div class="field full">
              <label for="v-notes">Notes (shown to students)</label>
              <textarea id="v-notes" name="notes"><?= e($editVideo['notes'] ?? '') ?></textarea>
            </div>
            <div class="field full">
              <label for="v-resources">Resources URL</label>
              <input id="v-resources" type="url" name="resources_url" maxlength="500" value="<?= e($editVideo['resources_url'] ?? '') ?>" placeholder="Slides / worksheet link">
            </div>
          </div>
          <button class="btn" type="submit"><?= $editVideo ? 'Save video' : 'Add video' ?></button>
          <?php if ($editVideo): ?><a class="btn secondary" href="admin.php?batch=<?= $selectedBatchId ?>">Cancel edit</a><?php endif; ?>
        </form>
      </div>

      <?php if ($videos === []): ?>
        <div class="empty-state">
          <div class="empty-icon" aria-hidden="true">🎬</div>
          <h3>No videos in this batch yet</h3>
          <p>Add the first lesson for <?= e($selectedBatch['name']) ?> — it starts as a draft until you publish it.</p>
          <button type="button" class="btn" data-toggle-target="video-form-wrap" aria-expanded="false">+ Add video</button>
        </div>
      <?php else: ?>
      <div class="toolbar" role="search" aria-label="Search and filter videos">
        <div class="field">
          <label for="video-search">Search videos</label>
          <input id="video-search" type="search" placeholder="Search by title or topic…" autocomplete="off">
        </div>
        <div class="field">
          <label for="filter-language">Language</label>
          <select id="filter-language">
            <option value="all">All languages</option>
            <option value="Python">Python</option>
            <option value="Java">Java</option>
            <option value="General">General</option>
          </select>
        </div>
        <div class="field">
          <label for="filter-status">Status</label>
          <select id="filter-status">
            <option value="all">All statuses</option>
            <option value="published">Published</option>
            <option value="draft">Draft</option>
            <option value="scheduled">Scheduled</option>
            <option value="archived">Archived</option>
          </select>
        </div>
      </div>
      <p class="muted small filter-count" id="video-count" aria-live="polite"><?= count($videos) ?> video<?= count($videos) === 1 ? '' : 's' ?></p>
      <div class="video-list" id="video-list">
        <?php foreach ($videos as $i => $v):
            $playable = function_exists('isPlayableUrl') ? isPlayableUrl($v['playback_url'] ?? '') : !empty($v['playback_url']);
        ?>
          <article class="video-card" data-lang="<?= e($v['language']) ?>" data-status="<?= e($v['status']) ?>" data-title="<?= e(strtolower((string) $v['title'] . ' ' . ($v['topic'] ?? ''))) ?>">
            <div class="vc-top">
              <span class="vc-num" aria-label="Session <?= (int) $v['session_number'] ?>"><?= (int) $v['session_number'] ?></span>
              <div class="vc-head">
                <h3><?= e($v['title']) ?></h3>
                <div class="vc-meta">
                  <span class="badge <?= e($v['language']) ?>"><?= e($v['language']) ?></span>
                  <span class="badge <?= e($v['status']) ?>"><?= e($v['status']) ?></span>
                  <?php if (!empty($v['topic'])): ?><span><?= e($v['topic']) ?></span><span class="sep" aria-hidden="true">·</span><?php endif; ?>
                  <span><?= e(formatDuration($v['duration_seconds'] ?? null)) ?></span>
                  <span class="sep" aria-hidden="true">·</span>
                  <span>Release: <?= !empty($v['release_at']) ? e($v['release_at']) : '—' ?></span>
                </div>
                <p class="vc-sub"><?= e($v['provider'] ?? 'direct') ?><?= !empty($v['provider_video_id']) ? ' · ' . e($v['provider_video_id']) : '' ?><?= $playable ? '' : ' · <strong>No playable link</strong>' ?></p>
              </div>
            </div>
            <div class="vc-actions btn-row">
              <a class="btn small ghost" href="player.php?video=<?= (int) $v['id'] ?>" target="_blank" rel="noopener">Preview</a>
              <a class="btn small secondary" href="admin.php?batch=<?= $selectedBatchId ?>&amp;edit_video=<?= (int) $v['id'] ?>">Edit</a>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="video_action">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <input type="hidden" name="op" value="publish">
                <button class="btn small success" type="submit">Publish</button>
              </form>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="video_action">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <input type="hidden" name="op" value="schedule">
                <button class="btn small secondary" type="submit" title="Uses the release date saved on the video">Schedule</button>
              </form>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="video_action">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <input type="hidden" name="op" value="archive">
                <button class="btn small secondary" type="submit">Archive</button>
              </form>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="video_action">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <input type="hidden" name="op" value="move_up">
                <button class="btn small secondary" type="submit" <?= $i === 0 ? 'disabled' : '' ?> aria-label="Move up">↑</button>
              </form>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="video_action">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <input type="hidden" name="op" value="move_down">
                <button class="btn small secondary" type="submit" <?= $i === count($videos) - 1 ? 'disabled' : '' ?> aria-label="Move down">↓</button>
              </form>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="video_action">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <input type="hidden" name="op" value="delete">
                <button class="btn small danger" type="submit" data-confirm="Delete “<?= e($v['title']) ?>”? This also deletes student progress for it.">Delete</button>
              </form>
              <form method="post" action="admin.php?batch=<?= $selectedBatchId ?>" class="inline-form">
                <input type="hidden" name="action" value="copy_video">
                <?= csrf_field() ?>
                <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                <input type="hidden" name="batch_id" value="<?= $selectedBatchId ?>">
                <select name="target_batch_id" data-copy-target aria-label="Copy to batch">
                  <option value="">Copy to…</option>
                  <?php foreach ($batches as $b): if ((int) $b['id'] === (int) $v['batch_id']) continue; ?>
                    <option value="<?= (int) $b['id'] ?>"><?= e($b['name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <button class="btn small secondary" type="submit" disabled>Copy</button>
              </form>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
      <div class="empty-state" id="video-filter-empty" hidden>
        <div class="empty-icon" aria-hidden="true">🔍</div>
        <h3>No videos match this search</h3>
        <p>Try a different title, language or status.</p>
        <button type="button" class="btn secondary" id="video-filter-clear">Clear search &amp; filters</button>
      </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>
  </div>

  <!-- ============ STUDENTS ============ -->
  <div class="tab-panel" id="panel-students" <?= $tab === 'students' ? '' : 'hidden' ?>>
    <section class="card">
      <div class="section-head">
        <h2>Students (<?= count($students) ?>)</h2>
        <button type="button" class="btn" data-toggle-target="create-student-form" aria-expanded="false">+ Create student</button>
      </div>
      <div id="create-student-form" class="form-panel" hidden>
        <form method="post" action="admin.php?tab=students">
          <input type="hidden" name="action" value="create_student">
          <?= csrf_field() ?>
          <div class="form-grid">
            <div class="field">
              <label for="cs-name">Full name</label>
              <input id="cs-name" type="text" name="full_name" required maxlength="255">
            </div>
            <div class="field">
              <label for="cs-email">Email</label>
              <input id="cs-email" type="email" name="email" required maxlength="255">
            </div>
            <div class="field">
              <label for="cs-pass">Password (at least 8 characters)</label>
              <input id="cs-pass" type="password" name="password" required minlength="8" autocomplete="new-password">
            </div>
            <div class="field">
              <label for="cs-batch">Enrol in batch (optional)</label>
              <select id="cs-batch" name="batch_id">
                <option value="0">No batch yet</option>
                <?php foreach ($batches as $b): ?>
                  <option value="<?= (int) $b['id'] ?>"><?= e($b['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
          <button class="btn" type="submit">Create student</button>
        </form>
      </div>

      <?php if ($students === []): ?>
        <div class="empty-state">
          <div class="empty-icon" aria-hidden="true">🎓</div>
          <h3>No students yet</h3>
          <p>Create one above, or students can self-register and you enrol them.</p>
          <button type="button" class="btn" data-toggle-target="create-student-form" aria-expanded="false">+ Create student</button>
        </div>
      <?php else: ?>
      <div class="toolbar" role="search" aria-label="Search students">
        <div class="field">
          <label for="student-search">Search students</label>
          <input id="student-search" type="search" placeholder="Search by name or email…" autocomplete="off">
        </div>
      </div>
      <div class="student-list">
        <?php foreach ($students as $s):
            $sid = (int) $s['id'];
            $prog = $studentProgress[$sid] ?? null;
            $enrolled = $studentBatches[$sid] ?? [];
            $displayName = ($s['name'] ?? '') !== '' ? $s['name'] : $s['email'];
        ?>
          <article class="student-card" data-name="<?= e(strtolower($displayName . ' ' . $s['email'])) ?>">
            <div class="sc-top">
              <span class="sc-avatar" aria-hidden="true"><?= e(strtoupper(substr($displayName, 0, 1))) ?></span>
              <div class="sc-head">
                <h3><?= e($displayName) ?></h3>
                <span class="muted small"><?= e($s['email']) ?></span>
                <?php if (!empty($s['created_at'])): ?><br><span class="muted small">Joined <?= e($s['created_at']) ?></span><?php endif; ?>
              </div>
            </div>
            <div class="sc-section">
              <div class="lbl">Enrolled batches</div>
              <?php if ($enrolled === []): ?><span class="muted">Not enrolled</span><?php endif; ?>
              <?php foreach ($enrolled as $en): ?>
                <div class="enrol-row">
                  <span class="badge"><?= e($en['batch_name']) ?></span>
                  <form method="post" action="admin.php?tab=students" class="inline-form">
                    <input type="hidden" name="action" value="revoke_access">
                    <?= csrf_field() ?>
                    <input type="hidden" name="student_id" value="<?= $sid ?>">
                    <input type="hidden" name="target_batch_id" value="<?= (int) $en['batch_id'] ?>">
                    <button class="btn small danger" type="submit" data-confirm="Revoke <?= e($s['email']) ?>'s access to <?= e($en['batch_name']) ?>?">Revoke</button>
                  </form>
                </div>
              <?php endforeach; ?>
            </div>
            <div class="sc-section">
              <div class="lbl">Progress</div>
              <?php if ($prog && (int) $prog['total'] > 0): ?>
                <?= (int) $prog['done_count'] ?> / <?= (int) $prog['total'] ?> lessons complete
                <div class="progress" style="margin-top:.35rem" role="progressbar" aria-valuenow="<?= (int) round(((int) $prog['done_count']) / ((int) $prog['total']) * 100) ?>" aria-valuemin="0" aria-valuemax="100"><span style="width:<?= (int) round(((int) $prog['done_count']) / ((int) $prog['total']) * 100) ?>%"></span></div>
              <?php else: ?>
                <span class="muted">No published lessons available yet</span>
              <?php endif; ?>
            </div>
            <div class="sc-section">
              <div class="lbl">Grant / revoke access</div>
              <form method="post" action="admin.php?tab=students" class="inline-form">
                <input type="hidden" name="action" value="grant_access">
                <?= csrf_field() ?>
                <input type="hidden" name="student_id" value="<?= $sid ?>">
                <select name="target_batch_id" data-copy-target aria-label="Grant access to batch">
                  <option value="">Grant access to…</option>
                  <?php foreach ($batches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>"><?= e($b['name']) ?></option>
                  <?php endforeach; ?>
                </select>
                <button class="btn small secondary" type="submit" disabled>Grant</button>
              </form>
              <p class="help">Granting is an explicit cross-batch enrolment — one row per batch.</p>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
      <div class="empty-state" id="student-filter-empty" hidden>
        <div class="empty-icon" aria-hidden="true">🔍</div>
        <h3>No students match this search</h3>
        <p>Try a different name or email.</p>
      </div>
      <?php endif; ?>
    </section>
  </div>
</main>
<footer class="site-footer">LMS — Beginner Python &amp; Java</footer>
<div class="toast-root" id="toast-root" aria-live="polite"></div>
<script src="assets/js/app.js"></script>
</body>
</html>
