<?php
/**
 * login.php — Sign-in + student self-registration.
 *
 * Backend contract used: includes/auth.php (login() / logout() /
 * currentUser()), includes/db.php (db()), includes/helpers.php
 * (e(), csrf_field(), verify_csrf(), flash(), displayFlash(), redirect()).
 *
 * NOTE (fixed 2026-11-24 by verification): includes/auth.php used to
 * select users.full_name, but the schema column is users.name. auth.php
 * now selects `name AS full_name`, so login() / currentUser() work
 * against the shipped schema. This page still checks credentials
 * directly against the real schema (users.name, email, password_hash)
 * and writes the same session keys auth.php uses (user_id, user_role,
 * user_email, user_name) plus a $_SESSION['user'] record.
 *
 * Tables: users(id, name, email, password_hash, role, created_at).
 * Self-registration always creates role 'student'; an admin is promoted
 * by setup.php / an existing admin, never here.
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
if (!function_exists('lms_sign_in_user')) {
    /** Write the session exactly as includes/auth.php login() does. */
    function lms_sign_in_user(array $user): void
    {
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_role'] = $user['role'] ?? 'student';
        $_SESSION['user_email'] = $user['email'];
        $_SESSION['user_name'] = $user['name'] ?? $user['full_name'] ?? '';
        $_SESSION['user'] = [
            'id' => (int) $user['id'],
            'email' => $user['email'],
            'name' => $user['name'] ?? $user['full_name'] ?? '',
            'full_name' => $user['name'] ?? $user['full_name'] ?? '',
            'role' => $user['role'] ?? 'student',
        ];
    }
}

/* ---- Logout (?logout=1) ---- */
if (isset($_GET['logout'])) {
    if (function_exists('logout')) { logout(); } else { $_SESSION = []; session_destroy(); }
    redirect('login.php');
}

try {
    $pdo = db();
} catch (Throwable $ex) {
    http_response_code(500);
    echo 'Could not connect to the database. Please run setup.php first.';
    exit;
}

if (lms_current_user() !== null) {
    redirect('index.php');
}

$error = '';
$mode = ($_GET['mode'] ?? 'login') === 'register' ? 'register' : 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Security check failed. Please try again.';
    } elseif ($action === 'login') {
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($email === '' || $password === '') {
            $error = 'Enter your email and password.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } else {
            try {
                $st = $pdo->prepare('SELECT id, email, name, password_hash, role FROM users WHERE email = ? LIMIT 1');
                $st->execute([$email]);
                $row = $st->fetch();
            } catch (Throwable $ex) {
                $row = false;
                $error = 'Could not sign in right now. Please try again later.';
            }
            if ($error === '') {
                if ($row && password_verify($password, (string) $row['password_hash'])) {
                    lms_sign_in_user($row);
                    redirect('index.php');
                }
                $error = 'Incorrect email or password.';
            }
        }
    } elseif ($action === 'register') {
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm = (string) ($_POST['password_confirm'] ?? '');
        $batchId = (int) ($_POST['batch_id'] ?? 0);
        if ($fullName === '' || $email === '' || $password === '') {
            $error = 'Fill in your name, email and password.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Enter a valid email address.';
        } elseif (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif ($password !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            try {
                $st = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
                $st->execute([$email]);
                if ($st->fetch()) {
                    $error = 'An account with that email already exists. Sign in instead.';
                } else {
                    $pdo->beginTransaction();
                    $st = $pdo->prepare("INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, 'student')");
                    $st->execute([$fullName, $email, password_hash($password, PASSWORD_DEFAULT)]);
                    $newId = (int) $pdo->lastInsertId();
                    if ($batchId > 0) {
                        // Self-registration may request one batch; an admin
                        // can revoke the enrolment at any time.
                        $st = $pdo->prepare('INSERT IGNORE INTO enrollments (user_id, batch_id) VALUES (?, ?)');
                        $st->execute([$newId, $batchId]);
                    }
                    $pdo->commit();
                    lms_sign_in_user(['id' => $newId, 'email' => $email, 'name' => $fullName, 'role' => 'student']);
                    redirect('learn.php');
                }
            } catch (Throwable $ex) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $error = 'Registration failed. Please try again.';
            }
        }
    }
    $mode = $action === 'register' ? 'register' : 'login';
}

/* Batches for the registration batch picker (best effort). */
$batches = [];
try {
    $batches = $pdo->query("SELECT id, name, status FROM batches WHERE status IN ('active','upcoming') ORDER BY name")->fetchAll();
} catch (Throwable $e) { $batches = []; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in — LMS | Beginner Python &amp; Java</title>
<link rel="stylesheet" href="assets/css/style.css">
</head>
<body>
<header class="site-header">
  <div class="wrap">
    <a class="brand" href="index.php"><span class="brand-mark">L</span>LMS <span>Python &amp; Java</span></a>
  </div>
</header>
<main class="wrap">
  <div class="auth-wrap">
    <div class="auth-hero">
      <span class="brand-mark" aria-hidden="true">L</span>
      <h1><?= $mode === 'register' ? 'Create your student account' : 'Sign in to your course' ?></h1>
      <p>Beginner programming course — Batch 01, Batch 02, Batch 03 and upcoming batches.</p>
    </div>
    <div class="card auth-card">
      <?= displayFlash() ?>
      <?php if ($error !== ''): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>

      <div class="auth-toggle" role="tablist" aria-label="Sign in or register">
        <a class="btn <?= $mode === 'login' ? '' : 'secondary' ?>" href="login.php?mode=login" role="tab" aria-selected="<?= $mode === 'login' ? 'true' : 'false' ?>">Sign in</a>
        <a class="btn <?= $mode === 'register' ? '' : 'secondary' ?>" href="login.php?mode=register" role="tab" aria-selected="<?= $mode === 'register' ? 'true' : 'false' ?>">Register</a>
      </div>

      <?php if ($mode === 'register'): ?>
      <form method="post" action="login.php?mode=register" autocomplete="on">
        <input type="hidden" name="action" value="register">
        <?= csrf_field() ?>
        <div class="field">
          <label for="reg-name">Full name</label>
          <input id="reg-name" type="text" name="full_name" required maxlength="255" value="<?= e($_POST['full_name'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="reg-email">Email</label>
          <input id="reg-email" type="email" name="email" required maxlength="255" value="<?= e($_POST['email'] ?? '') ?>">
        </div>
        <div class="field">
          <label for="reg-batch">Batch (optional — pick the batch you enrolled in)</label>
          <select id="reg-batch" name="batch_id">
            <option value="0">No batch yet — an admin will enrol me</option>
            <?php foreach ($batches as $b): ?>
              <option value="<?= (int) $b['id'] ?>" <?= ((int) ($_POST['batch_id'] ?? 0) === (int) $b['id']) ? 'selected' : '' ?>><?= e($b['name']) ?> (<?= e($b['status']) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field">
          <label for="reg-pass">Password (at least 8 characters)</label>
          <input id="reg-pass" type="password" name="password" required minlength="8" autocomplete="new-password">
        </div>
        <div class="field">
          <label for="reg-pass2">Confirm password</label>
          <input id="reg-pass2" type="password" name="password_confirm" required minlength="8" autocomplete="new-password">
        </div>
        <button class="btn block" type="submit">Create account</button>
        <p class="muted small">New accounts are students. Only an admin can make someone an admin.</p>
      </form>
      <?php else: ?>
      <form method="post" action="login.php?mode=login" autocomplete="on">
        <input type="hidden" name="action" value="login">
        <?= csrf_field() ?>
        <div class="field">
          <label for="login-email">Email</label>
          <input id="login-email" type="email" name="email" required maxlength="255" value="<?= e($_POST['email'] ?? '') ?>" autocomplete="username">
        </div>
        <div class="field">
          <label for="login-pass">Password</label>
          <input id="login-pass" type="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn block" type="submit">Sign in</button>
        <p class="muted small">New here? <a href="login.php?mode=register">Create a student account</a>.</p>
      </form>
      <?php endif; ?>
    </div>
  </div>
</main>
<footer class="site-footer">LMS — Beginner Python &amp; Java</footer>
<div class="toast-root" id="toast-root" aria-live="polite"></div>
<script src="assets/js/app.js"></script>
</body>
</html>
