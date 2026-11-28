<?php
/**
 * index.php — LMS entry point.
 * Not logged in -> login.php. Admin -> admin.php. Student -> learn.php.
 *
 * Uses the real backend: includes/auth.php (currentUser(), session keys
 * user_id / user_role / user_email / user_name), includes/db.php (db()).
 * NOTE (fixed 2026-11-24 by verification): includes/auth.php used to
 * select users.full_name while the schema column is `name`; it now
 * selects `name AS full_name`, so currentUser() works. This page still
 * prefers the session record written by login.php (see
 * lms_current_user) and only then falls back to currentUser().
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

$user = lms_current_user();
if ($user === null) {
    redirect('login.php');
}
if (($user['role'] ?? 'student') === 'admin') {
    redirect('admin.php');
}
redirect('learn.php');
