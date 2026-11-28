<?php
/**
 * includes/db.php — PDO database connection for the PHP LMS.
 *
 * Contract with config.php (created by setup.php):
 *   config.php must define the constants DB_HOST, DB_NAME, DB_USER, DB_PASS
 *   (DB_PORT and DB_CHARSET are optional). As a fallback, config.php may
 *   instead define $db_config = ['host'=>..., 'name'=>..., 'user'=>...,
 *   'pass'=>..., 'port'=>..., 'charset'=>...].
 *
 * If config.php is missing, the visitor is redirected to setup.php.
 *
 * Expected MySQL schema (see database.sql):
 *   users          (id, email UNIQUE, password_hash, name, role ENUM('admin','student'), created_at)
 *   batches        (id, name, slug UNIQUE, status ENUM('upcoming','active','completed','archived'),
 *                   description, start_date, end_date, created_at)
 *   enrollments    (id, user_id, batch_id, granted_by, granted_at, UNIQUE(user_id, batch_id))
 *   videos         (id, batch_id, session_number, title, description, language ENUM('Python','Java','General'),
 *                   topic, duration_seconds, status ENUM('draft','scheduled','published','archived'),
 *                   release_at DATETIME NULL, notes, resources_url, playback_url, thumbnail_url,
 *                   provider, provider_video_id, sync_status,
 *                   created_at, updated_at, UNIQUE(batch_id, session_number))
 *   video_progress (id, user_id, video_id, watched_percent, completed, updated_at, UNIQUE(user_id, video_id))
 *
 * PHP 7.4+ / 8.x, no frameworks. All queries elsewhere use prepared
 * statements against the PDO instance returned by db().
 */

$configPath = __DIR__ . '/../config.php';

if (!file_exists($configPath)) {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        throw new RuntimeException('config.php is missing. Run setup.php first.');
    }
    header('Location: setup.php');
    exit;
}

require_once $configPath;

// Resolve credentials: constants first, $db_config array as fallback.
if (defined('DB_HOST') && defined('DB_NAME') && defined('DB_USER') && defined('DB_PASS')) {
    $dbHost    = DB_HOST;
    $dbName    = DB_NAME;
    $dbUser    = DB_USER;
    $dbPass    = DB_PASS;
    $dbPort    = defined('DB_PORT') ? (int) DB_PORT : 3306;
    $dbCharset = defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4';
} elseif (isset($db_config) && is_array($db_config)
    && !empty($db_config['host']) && !empty($db_config['name'])
    && isset($db_config['user']) && array_key_exists('pass', $db_config)
) {
    $dbHost    = $db_config['host'];
    $dbName    = $db_config['name'];
    $dbUser    = $db_config['user'];
    $dbPass    = $db_config['pass'];
    $dbPort    = isset($db_config['port']) ? (int) $db_config['port'] : 3306;
    $dbCharset = isset($db_config['charset']) ? $db_config['charset'] : 'utf8mb4';
} else {
    if (PHP_SAPI === 'cli' || headers_sent()) {
        throw new RuntimeException('config.php does not define database credentials. Run setup.php first.');
    }
    header('Location: setup.php');
    exit;
}

/** @var PDO|null $pdo Shared connection, created lazily by db(). */
$pdo = null;

/**
 * Return the shared PDO connection (created on first call).
 *
 * @return PDO
 * @throws PDOException if the connection fails.
 */
function db(): PDO
{
    global $pdo, $dbHost, $dbName, $dbUser, $dbPass, $dbPort, $dbCharset;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $dbHost,
        $dbPort,
        $dbName,
        $dbCharset
    );

    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);

    return $pdo;
}
