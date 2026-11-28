<?php
/**
 * includes/auth.php — Session authentication for the PHP LMS.
 *
 * Only the user id, role, email and name are stored in the session.
 * Passwords are stored as password_hash() values in users.password_hash
 * and checked with password_verify(). Never store a password (plain or
 * hashed) in the session.
 *
 * Depends on includes/db.php and includes/helpers.php (for redirect/flash).
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'use_strict_mode' => true,
    ]);
}

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

/**
 * Attempt to log a user in.
 *
 * @param string $email
 * @param string $password Plain-text password from the login form.
 * @return array{success:bool, message:string, user?:array} On success the
 *               session is populated and the user row is returned.
 */
function login(string $email, string $password): array
{
    $email = trim($email);

    if ($email === '' || $password === '') {
        return ['success' => false, 'message' => 'Email and password are required.'];
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Please enter a valid email address.'];
    }

    try {
        $stmt = db()->prepare(
            'SELECT id, email, password_hash, name AS full_name, role FROM users WHERE email = :email LIMIT 1'
        );
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        error_log('login DB error: ' . $e->getMessage());
        return ['success' => false, 'message' => 'Could not sign in right now. Please try again later.'];
    }

    if ($user === false || !is_string($user['password_hash'] ?? null)
        || !password_verify($password, $user['password_hash'])
    ) {
        // Generic message: do not reveal whether the email exists.
        return ['success' => false, 'message' => 'Incorrect email or password.'];
    }

    // Prevent session fixation: fresh id on every successful login.
    session_regenerate_id(true);

    $_SESSION['user_id']    = (int) $user['id'];
    $_SESSION['user_role']  = $user['role'];
    $_SESSION['user_email'] = $user['email'];
    $_SESSION['user_name']  = $user['full_name'];

    unset($user['password_hash']);

    return ['success' => true, 'message' => 'Signed in.', 'user' => $user];
}

/**
 * Log the current user out: clear and destroy the session.
 * The caller redirects afterwards (e.g. redirect('login.php')).
 */
function logout(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(
            session_name(),
            '',
            time() - 42000,
            $params['path'],
            $params['domain'],
            $params['secure'],
            $params['httponly']
        );
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
}

/**
 * Fetch the currently signed-in user from the database, or null.
 * If the session id no longer matches a user row, the session is cleared.
 *
 * @return array{id:int, email:string, full_name:string|null, role:string}|null
 */
function currentUser(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    try {
        $stmt = db()->prepare(
            'SELECT id, email, name AS full_name, role FROM users WHERE id = :id LIMIT 1'
        );
        $stmt->execute([':id' => (int) $_SESSION['user_id']]);
        $user = $stmt->fetch();
    } catch (PDOException $e) {
        error_log('currentUser DB error: ' . $e->getMessage());
        return null;
    }

    if ($user === false) {
        logout();
        return null;
    }

    $user['id'] = (int) $user['id'];

    return $user;
}

/**
 * True when the current user is signed in as an admin.
 */
function isAdmin(): bool
{
    return !empty($_SESSION['user_id'])
        && isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'admin';
}

/**
 * True when the current user is signed in as a student.
 */
function isStudent(): bool
{
    return !empty($_SESSION['user_id'])
        && isset($_SESSION['user_role']) && $_SESSION['user_role'] === 'student';
}

/**
 * Require a signed-in user; otherwise redirect to login.php.
 * Never returns when the user is not signed in.
 */
function requireLogin(): void
{
    if (currentUser() === null) {
        flash('error', 'Please sign in to continue.');
        redirect('login.php');
    }
}

/**
 * Require a signed-in admin; students are sent to the student dashboard.
 * Never returns unless the current user is an admin.
 */
function requireAdmin(): void
{
    requireLogin();

    if (!isAdmin()) {
        flash('error', 'This page is for administrators only.');
        redirect('learn.php');
    }
}

/**
 * Require a signed-in student; admins are sent to the admin area.
 * Never returns unless the current user is a student.
 */
function requireStudent(): void
{
    requireLogin();

    if (!isStudent()) {
        if (isAdmin()) {
            redirect('admin.php');
        }
        flash('error', 'This page is for students only.');
        redirect('login.php');
    }
}
