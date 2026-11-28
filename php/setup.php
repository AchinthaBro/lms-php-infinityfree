<?php
/**
 * LMS Video Module — first-run installer.
 *
 * 1. Upload this whole php-app/ folder to InfinityFree (or run it locally).
 * 2. Create a MySQL database in the InfinityFree control panel first
 *    (or use an existing one) and open setup.php in the browser.
 * 3. Fill in the database details and the first admin account, submit,
 *    and setup.php will test the connection, create all tables, seed
 *    Batch 01 / 02 / 03 with 16 lessons, create the admin, generate a
 *    random APP_SECRET, and write config.php. APP_SECRET signs the
 *    HMAC stream tokens used by the safe player (video id + user id +
 *    expiry, 2 hours); keep it secret and never change it on a live
 *    install, or existing stream links will stop validating.
 * 4. Delete setup.php afterwards — it refuses to run while config.php
 *    exists, but leaving an installer on a live site is still bad practice.
 *
 * PHP 7.4+ / 8.x, PDO only, prepared statements only, no frameworks.
 * The password is never printed, echoed back, or written to any file
 * except as a password_hash() in the database.
 */

declare(strict_types=1);

$configPath = __DIR__ . '/config.php';

// ---------------------------------------------------------------------------
// Already installed? Stop here.
// ---------------------------------------------------------------------------
if (file_exists($configPath)) {
    http_response_code(200);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>LMS — Already installed</title>'
        . '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;'
        . 'max-width:640px;margin:48px auto;padding:0 16px;color:#1f2937}'
        . '.box{border:1px solid #f59e0b;background:#fffbeb;padding:16px 20px;border-radius:8px}'
        . 'a{color:#2563eb}</style></head><body>'
        . '<h1>LMS Video Module</h1>'
        . '<div class="box"><strong>Already installed — delete config.php to re-run.</strong>'
        . '<p>The installer will not run again while <code>config.php</code> exists, '
        . 'so an existing installation cannot be overwritten by accident.</p>'
        . '<p>To reinstall from scratch, delete <code>config.php</code> (and, if you '
        . 'want a clean database, drop the tables first), then open this page again.</p></div>'
        . '<p><a href="index.php">Go to the LMS</a></p>'
        . '</body></html>';
    exit;
}

$errors = [];
$success = null;
$successDetails = [];

// Form values that are safe to echo back (never the passwords).
$values = [
    'db_host'    => 'localhost',
    'db_name'    => '',
    'db_user'    => '',
    'admin_name' => '',
    'admin_email' => '',
];

// ---------------------------------------------------------------------------
// Schema — identical to database/database.sql (same tables, columns, keys).
// Kept as separate CREATE TABLE statements so each one can fail with a
// clear, individual error instead of one opaque multi-statement failure.
// ---------------------------------------------------------------------------
function lms_schema_sql(): array
{
    return [
        "CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(255) NOT NULL,
            email VARCHAR(255) NOT NULL,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('admin', 'student') NOT NULL DEFAULT 'student',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_users_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS batches (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(255) NOT NULL,
            slug VARCHAR(255) NOT NULL,
            status ENUM('upcoming', 'active', 'completed', 'archived') NOT NULL DEFAULT 'upcoming',
            description TEXT NULL,
            start_date DATE NULL,
            end_date DATE NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_batches_slug (slug)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS enrollments (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            batch_id INT UNSIGNED NOT NULL,
            granted_by INT UNSIGNED NULL,
            granted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_enrollments_user_batch (user_id, batch_id),
            KEY idx_enrollments_user (user_id),
            KEY idx_enrollments_batch (batch_id),
            CONSTRAINT fk_enrollments_user
                FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_enrollments_batch
                FOREIGN KEY (batch_id) REFERENCES batches (id) ON DELETE CASCADE,
            CONSTRAINT fk_enrollments_granted_by
                FOREIGN KEY (granted_by) REFERENCES users (id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS videos (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            batch_id INT UNSIGNED NOT NULL,
            session_number INT NOT NULL,
            title VARCHAR(255) NOT NULL,
            description TEXT NULL,
            language ENUM('Python', 'Java', 'General') NOT NULL DEFAULT 'General',
            topic VARCHAR(255) NULL,
            duration_seconds INT UNSIGNED NULL,
            status ENUM('draft', 'scheduled', 'published', 'archived') NOT NULL DEFAULT 'draft',
            release_at DATETIME NULL,
            notes TEXT NULL,
            resources_url VARCHAR(500) NULL,
            provider ENUM('muse_ai', 'meta', 'direct', 'mock') NOT NULL DEFAULT 'direct',
            provider_video_id VARCHAR(255) NULL,
            playback_url VARCHAR(500) NULL,
            thumbnail_url VARCHAR(500) NULL,
            sync_status ENUM('pending', 'synced', 'failed', 'mock') NOT NULL DEFAULT 'pending',
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_videos_batch_session (batch_id, session_number),
            KEY idx_videos_batch (batch_id),
            KEY idx_videos_status (status),
            KEY idx_videos_release (release_at),
            CONSTRAINT fk_videos_batch
                FOREIGN KEY (batch_id) REFERENCES batches (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "CREATE TABLE IF NOT EXISTS video_progress (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            video_id INT UNSIGNED NOT NULL,
            watched_percent INT NOT NULL DEFAULT 0,
            completed TINYINT(1) NOT NULL DEFAULT 0,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_progress_user_video (user_id, video_id),
            KEY idx_progress_user (user_id),
            KEY idx_progress_video (video_id),
            CONSTRAINT fk_progress_user
                FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT fk_progress_video
                FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE CASCADE,
            CONSTRAINT chk_progress_percent CHECK (watched_percent BETWEEN 0 AND 100)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];
}

// ---------------------------------------------------------------------------
// Seed data — identical to database/database.sql.
// All 16 lessons use public Google sample .mp4 files as playable
// placeholders (provider 'direct', sync_status 'mock') so every seeded
// video plays immediately. Replace playback_url / provider /
// provider_video_id with the real Muse AI or Meta lesson URLs when the
// real recordings are ready, and set sync_status to 'synced'.
// ---------------------------------------------------------------------------
function lms_seed_batches(): array
{
    return [
        ['id' => 1, 'name' => 'Batch 01', 'slug' => 'batch-01', 'status' => 'active',
         'description' => 'Python foundations for complete beginners: setup, variables, conditionals, loops and functions.',
         'start_date' => '2026-10-05', 'end_date' => '2026-12-20'],
        ['id' => 2, 'name' => 'Batch 02', 'slug' => 'batch-02', 'status' => 'active',
         'description' => 'Java foundations plus Python comparison: Java setup, types, control flow, arrays, and a mini project in both languages.',
         'start_date' => '2026-11-02', 'end_date' => '2027-01-30'],
        ['id' => 3, 'name' => 'Batch 03', 'slug' => 'batch-03', 'status' => 'upcoming',
         'description' => 'Object-oriented programming and files in Python and Java.',
         'start_date' => '2027-02-02', 'end_date' => '2027-04-30'],
    ];
}

function lms_seed_videos(): array
{
    $sample = 'https://storage.googleapis.com/gtv-videos-bucket/sample/';
    // [batch_id, session, title, description, language, topic, duration,
    //  status, release_at, notes, playback_url]
    return [
        // Batch 01 — Python foundations (6 published)
        [1, 1, 'Welcome & How to Learn Programming',
         'Course overview, how the batches work, and how to get the most out of each lesson as a complete beginner.',
         'General', 'Introduction', 596, 'published', '2026-10-05 09:00:00',
         'Sample video placeholder — replace with the real Batch 01 welcome recording.',
         $sample . 'BigBuckBunny.mp4'],
        [1, 2, 'Python Setup & Your First Program',
         'Install Python, open your editor, and run your first print("Hello, World!") program.',
         'Python', 'Setup', 653, 'published', '2026-10-07 09:00:00',
         'Sample video placeholder — replace with the real Python setup recording.',
         $sample . 'ElephantsDream.mp4'],
        [1, 3, 'Variables, Data Types & Input',
         'Store values in variables, use strings, integers and floats, and read input from the user.',
         'Python', 'Variables', 888, 'published', '2026-10-12 09:00:00',
         'Sample video placeholder — replace with the real variables lesson recording.',
         $sample . 'Sintel.mp4'],
        [1, 4, 'Conditionals: if / elif / else',
         'Make decisions in code with if, elif and else, comparison operators and boolean logic.',
         'Python', 'Conditionals', 734, 'published', '2026-10-14 09:00:00',
         'Sample video placeholder — replace with the real conditionals lesson recording.',
         $sample . 'TearsOfSteel.mp4'],
        [1, 5, 'Loops: for & while',
         'Repeat work with for loops over ranges and lists, and while loops with a stopping condition.',
         'Python', 'Loops', 596, 'published', '2026-10-19 09:00:00',
         'Sample video placeholder — replace with the real loops lesson recording.',
         $sample . 'SubaruOutbackOnStreetAndDirt.mp4'],
        [1, 6, 'Functions & Reusable Code',
         'Define functions with parameters and return values so you can reuse code instead of repeating it.',
         'Python', 'Functions', 15, 'published', '2026-10-21 09:00:00',
         'Sample video placeholder — replace with the real functions lesson recording.',
         $sample . 'ForBiggerBlazes.mp4'],
        // Batch 02 — Java + Python (6 published)
        [2, 1, 'Java Setup & Your First Java Program',
         'Install the JDK, set up your editor, and write, compile and run your first Hello World program in Java.',
         'Java', 'Setup', 596, 'published', '2026-11-02 09:00:00',
         'Sample video placeholder — replace with the real Java setup recording.',
         $sample . 'BigBuckBunny.mp4'],
        [2, 2, 'Java Variables, Types & Operators',
         'Declare variables in Java, use int, double, boolean and String, and work with arithmetic operators.',
         'Java', 'Variables', 653, 'published', '2026-11-04 09:00:00',
         'Sample video placeholder — replace with the real Java variables lesson recording.',
         $sample . 'ElephantsDream.mp4'],
        [2, 3, 'Java Conditionals & Loops',
         'Control flow in Java: if / else if / else, switch, for loops and while loops.',
         'Java', 'Control Flow', 888, 'published', '2026-11-09 09:00:00',
         'Sample video placeholder — replace with the real Java control-flow lesson recording.',
         $sample . 'Sintel.mp4'],
        [2, 4, 'Java Arrays & Strings',
         'Store many values in arrays, loop over them, and manipulate text with String methods.',
         'Java', 'Arrays', 734, 'published', '2026-11-11 09:00:00',
         'Sample video placeholder — replace with the real Java arrays lesson recording.',
         $sample . 'TearsOfSteel.mp4'],
        [2, 5, 'Python vs Java: Same Logic, Different Syntax',
         'Take the same small programs and write them in both Python and Java, side by side, to see what changes and what stays the same.',
         'General', 'Comparison', 596, 'published', '2026-11-16 09:00:00',
         'Sample video placeholder — replace with the real Python vs Java comparison recording.',
         $sample . 'SubaruOutbackOnStreetAndDirt.mp4'],
        [2, 6, 'Mini Project: Number Guessing Game in Python & Java',
         'Build a complete number guessing game in Python, then rebuild it in Java: input, loops, conditionals and random numbers.',
         'General', 'Mini Project', 15, 'published', '2026-11-18 09:00:00',
         'Sample video placeholder — replace with the real mini-project recording.',
         $sample . 'ForBiggerFun.mp4'],
        // Batch 03 — OOP & files (4 draft, not visible to students yet)
        [3, 1, 'OOP in Python: Classes & Objects',
         'Model real things with classes and objects: attributes, methods and __init__ in Python.',
         'Python', 'OOP', 596, 'draft', null,
         'Draft — sample video placeholder. Publish only when the real recording is ready.',
         $sample . 'BigBuckBunny.mp4'],
        [3, 2, 'OOP in Java: Classes, Constructors & Methods',
         'Build classes in Java: fields, constructors, getters/setters and methods, and create objects with new.',
         'Java', 'OOP', 653, 'draft', null,
         'Draft — sample video placeholder. Publish only when the real recording is ready.',
         $sample . 'ElephantsDream.mp4'],
        [3, 3, 'Inheritance & Polymorphism',
         'Reuse code with inheritance in Python and Java, override methods, and use polymorphism to treat objects generically.',
         'General', 'OOP', 888, 'draft', null,
         'Draft — sample video placeholder. Publish only when the real recording is ready.',
         $sample . 'Sintel.mp4'],
        [3, 4, 'Files: Reading & Writing Text Files',
         'Open, read and write text files in Python and Java, handle paths safely, and close files properly.',
         'General', 'Files', 734, 'draft', null,
         'Draft — sample video placeholder. Publish only when the real recording is ready.',
         $sample . 'TearsOfSteel.mp4'],
    ];
}

// ---------------------------------------------------------------------------
// Handle the form submission.
// Order: validate -> test connection -> create tables + seed + admin
// (inside one transaction) -> write config.php last, only on success, so a
// failed install can simply be re-run without deleting config.php first.
// ---------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $values['db_host']     = trim((string) ($_POST['db_host'] ?? ''));
    $values['db_name']     = trim((string) ($_POST['db_name'] ?? ''));
    $values['db_user']     = trim((string) ($_POST['db_user'] ?? ''));
    $values['admin_name']  = trim((string) ($_POST['admin_name'] ?? ''));
    $values['admin_email'] = trim((string) ($_POST['admin_email'] ?? ''));
    $dbPass       = (string) ($_POST['db_pass'] ?? '');
    $adminPass    = (string) ($_POST['admin_password'] ?? '');
    $adminConfirm = (string) ($_POST['admin_password_confirm'] ?? '');

    if ($values['db_host'] === '') {
        $values['db_host'] = 'localhost';
    }
    if ($values['db_name'] === '') {
        $errors[] = 'Database name is required.';
    }
    if ($values['db_user'] === '') {
        $errors[] = 'Database username is required.';
    }
    if ($values['admin_name'] === '') {
        $errors[] = 'Admin name is required.';
    }
    if (!filter_var($values['admin_email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'A valid admin email address is required.';
    }
    if (strlen($adminPass) < 8) {
        $errors[] = 'Admin password must be at least 8 characters.';
    } elseif ($adminPass !== $adminConfirm) {
        $errors[] = 'Admin passwords do not match.';
    }

    if (empty($errors)) {
        $pdo = null;
        try {
            // --- Test the connection (to the named database) ----------------
            $dsn = 'mysql:host=' . $values['db_host'] . ';dbname=' . $values['db_name']
                . ';charset=utf8mb4';
            try {
                $pdo = new PDO($dsn, $values['db_user'], $dbPass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]);
            } catch (PDOException $e) {
                // Unknown database (1049): try to create it, then reconnect.
                // On InfinityFree the database already exists and creation
                // is not permitted, so a failure here is reported as-is.
                if ((int) $e->getCode() === 1049) {
                    $serverPdo = new PDO(
                        'mysql:host=' . $values['db_host'] . ';charset=utf8mb4',
                        $values['db_user'],
                        $dbPass,
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
                    );
                    $serverPdo->exec(
                        'CREATE DATABASE IF NOT EXISTS `' . str_replace('`', '', $values['db_name']) . '` '
                        . 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
                    );
                    $serverPdo = null;
                    $pdo = new PDO($dsn, $values['db_user'], $dbPass, [
                        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES => false,
                    ]);
                } else {
                    throw $e;
                }
            }

            // --- Create tables FIRST, outside any transaction -----------
            // MySQL / MariaDB implicitly COMMIT on DDL (CREATE TABLE), so
            // a transaction started before the CREATEs would already be
            // ended by the time commit() runs — commit() then throws
            // "There is no active transaction" and the installer reports
            // failure even though the tables were created. Schema first,
            // then one transaction for the seed rows + admin account.
            foreach (lms_schema_sql() as $tableSql) {
                $pdo->exec($tableSql);
            }

            $pdo->beginTransaction();

            $batchStmt = $pdo->prepare(
                'INSERT INTO batches (id, name, slug, status, description, start_date, end_date) '
                . 'VALUES (:id, :name, :slug, :status, :description, :start_date, :end_date) '
                . 'ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), '
                . 'description = VALUES(description), start_date = VALUES(start_date), '
                . 'end_date = VALUES(end_date)'
            );
            foreach (lms_seed_batches() as $batch) {
                $batchStmt->execute([
                    ':id' => $batch['id'],
                    ':name' => $batch['name'],
                    ':slug' => $batch['slug'],
                    ':status' => $batch['status'],
                    ':description' => $batch['description'],
                    ':start_date' => $batch['start_date'],
                    ':end_date' => $batch['end_date'],
                ]);
            }

            $videoStmt = $pdo->prepare(
                'INSERT INTO videos (batch_id, session_number, title, description, language, '
                . 'topic, duration_seconds, status, release_at, notes, provider, '
                . 'provider_video_id, playback_url, sync_status) '
                . 'VALUES (:batch_id, :session_number, :title, :description, :language, '
                . ':topic, :duration_seconds, :status, :release_at, :notes, :provider, '
                . ':provider_video_id, :playback_url, :sync_status) '
                . 'ON DUPLICATE KEY UPDATE title = VALUES(title), '
                . 'description = VALUES(description), language = VALUES(language), '
                . 'topic = VALUES(topic), duration_seconds = VALUES(duration_seconds), '
                . 'status = VALUES(status), release_at = VALUES(release_at), '
                . 'notes = VALUES(notes), provider = VALUES(provider), '
                . 'playback_url = VALUES(playback_url), sync_status = VALUES(sync_status)'
            );
            foreach (lms_seed_videos() as $video) {
                $videoStmt->execute([
                    ':batch_id' => $video[0],
                    ':session_number' => $video[1],
                    ':title' => $video[2],
                    ':description' => $video[3],
                    ':language' => $video[4],
                    ':topic' => $video[5],
                    ':duration_seconds' => $video[6],
                    ':status' => $video[7],
                    ':release_at' => $video[8],
                    ':notes' => $video[9],
                    ':provider' => 'direct',
                    ':provider_video_id' => null,
                    ':playback_url' => $video[10],
                    ':sync_status' => 'mock',
                ]);
            }

            // Refuse to silently overwrite an existing admin with this email.
            $checkStmt = $pdo->prepare('SELECT id FROM users WHERE email = :email LIMIT 1');
            $checkStmt->execute([':email' => $values['admin_email']]);
            if ($checkStmt->fetch() !== false) {
                throw new RuntimeException(
                    'An account with the admin email "' . $values['admin_email']
                    . '" already exists. Use a different email, or log in with that account.'
                );
            }

            $adminStmt = $pdo->prepare(
                'INSERT INTO users (name, email, password_hash, role) '
                . 'VALUES (:name, :email, :password_hash, :role)'
            );
            $adminStmt->execute([
                ':name' => $values['admin_name'],
                ':email' => $values['admin_email'],
                ':password_hash' => password_hash($adminPass, PASSWORD_DEFAULT),
                ':role' => 'admin',
            ]);

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            // Counts for the success message (read back, not assumed).
            $batchCount = (int) $pdo->query('SELECT COUNT(*) FROM batches')->fetchColumn();
            $videoCount = (int) $pdo->query('SELECT COUNT(*) FROM videos')->fetchColumn();
            $publishedCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM videos WHERE status = 'published'"
            )->fetchColumn();
            $pdo = null;

            // --- Write config.php only now that the database is ready -------
            // Generate a fresh random secret for HMAC-signed stream tokens
            // (video id + user id + expiry, 2 hours). One per install, never
            // reused, never displayed, never hard-coded anywhere.
            $appSecret = bin2hex(random_bytes(32));
            $configContents = "<?php\n"
                . "/**\n"
                . " * LMS Video Module — database configuration.\n"
                . " * Generated by setup.php. Keep this file out of version control\n"
                . " * and do not share it: it contains the database password and\n"
                . " * APP_SECRET, which signs the HMAC stream tokens used by the\n"
                . " * safe player (video id + user id + expiry, 2 hours).\n"
                . " */\n\n"
                . 'define(\'DB_HOST\', ' . var_export($values['db_host'], true) . ");\n"
                . 'define(\'DB_NAME\', ' . var_export($values['db_name'], true) . ");\n"
                . 'define(\'DB_USER\', ' . var_export($values['db_user'], true) . ");\n"
                . 'define(\'DB_PASS\', ' . var_export($dbPass, true) . ");\n"
                . 'define(\'APP_SECRET\', ' . var_export($appSecret, true) . ");\n";
            if (file_put_contents($configPath, $configContents, LOCK_EX) === false) {
                throw new RuntimeException(
                    'Database was created, but config.php could not be written. '
                    . 'Check that the web server can write to this folder, then copy '
                    . 'config.example.php to config.php and fill in your database details.'
                );
            }

            $success = 'Installation complete.';
            $successDetails = [
                'Database: ' . $values['db_name'] . ' on ' . $values['db_host'],
                'Tables created: users, batches, enrollments, videos, video_progress',
                'Batches seeded: ' . $batchCount . ' (Batch 01, Batch 02, Batch 03)',
                'Lessons seeded: ' . $videoCount . ' (' . $publishedCount . ' published, '
                    . ($videoCount - $publishedCount) . ' draft)',
                'Admin account created: ' . $values['admin_email'] . ' (role: admin)',
                'Config file written: config.php (including a fresh random APP_SECRET for HMAC stream tokens)',
            ];
        } catch (PDOException $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Never include the password (it is not in the exception), and
            // keep the message to the connection / SQL problem itself.
            $errors[] = 'Database error: ' . $e->getMessage();
        } catch (RuntimeException $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $errors[] = 'Installation failed: ' . $e->getMessage();
        }
    }
}

function esc(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>LMS — First-run setup</title>
<style>
body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;max-width:640px;margin:48px auto;padding:0 16px;color:#1f2937}
h1{font-size:1.6rem}h2{font-size:1.1rem;margin-top:28px}
label{display:block;font-weight:600;margin:14px 0 4px}
input{width:100%;padding:9px 10px;border:1px solid #d1d5db;border-radius:6px;font-size:1rem;box-sizing:border-box}
small{color:#6b7280;font-weight:400}
button{margin-top:22px;padding:11px 22px;background:#2563eb;color:#fff;border:0;border-radius:6px;font-size:1rem;cursor:pointer}
button:hover{background:#1d4ed8}
.error{border:1px solid #fca5a5;background:#fef2f2;color:#991b1b;padding:12px 16px;border-radius:8px}
.error ul{margin:6px 0 0;padding-left:20px}
.ok{border:1px solid #86efac;background:#f0fdf4;color:#166534;padding:12px 16px;border-radius:8px}
.ok ul{margin:6px 0 0;padding-left:20px}
a{color:#2563eb}
code{background:#f3f4f6;padding:1px 5px;border-radius:4px}
</style>
</head>
<body>
<h1>LMS Video Module — First-run setup</h1>
<p>This installer creates the database tables, seeds Batch 01, Batch 02 and
Batch 03 with 16 lessons, creates the first admin account, and writes
<code>config.php</code>. Create the MySQL database in your hosting control
panel first (on InfinityFree the database already exists — just enter its
details below).</p>

<?php if (!empty($errors)): ?>
    <div class="error"><strong>Installation did not complete. Please fix the following:</strong>
        <ul>
        <?php foreach ($errors as $error): ?>
            <li><?= esc($error) ?></li>
        <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($success !== null): ?>
    <div class="ok"><strong><?= esc($success) ?></strong>
        <ul>
        <?php foreach ($successDetails as $detail): ?>
            <li><?= esc($detail) ?></li>
        <?php endforeach; ?>
        </ul>
    </div>
    <p><strong>Next steps:</strong> delete <code>setup.php</code> from the server,
    then <a href="index.php">open the LMS</a> and log in with the admin email
    and password you just created.</p>
<?php else: ?>
    <form method="post" action="setup.php" autocomplete="off">
        <h2>Database</h2>
        <label for="db_host">Database host</label>
        <input type="text" id="db_host" name="db_host" placeholder="sqlXXX.infinityfree.com"
               value="<?= esc($values['db_host']) ?>">
        <small>Use <code>localhost</code> for local development, or the MySQL hostname
        shown in your InfinityFree control panel (for example
        <code>sqlXXX.infinityfree.com</code>).</small>

        <label for="db_name">Database name</label>
        <input type="text" id="db_name" name="db_name" required
               placeholder="your_db_name" value="<?= esc($values['db_name']) ?>">

        <label for="db_user">Database username</label>
        <input type="text" id="db_user" name="db_user" required
               placeholder="your_db_user" value="<?= esc($values['db_user']) ?>">

        <label for="db_pass">Database password</label>
        <input type="password" id="db_pass" name="db_pass" required autocomplete="new-password">
        <small>This password is used only to connect and is stored in
        <code>config.php</code> on the server. It is never displayed.</small>

        <h2>First admin account</h2>
        <label for="admin_name">Admin name</label>
        <input type="text" id="admin_name" name="admin_name" required
               value="<?= esc($values['admin_name']) ?>">

        <label for="admin_email">Admin email</label>
        <input type="email" id="admin_email" name="admin_email" required
               placeholder="admin@example.com" value="<?= esc($values['admin_email']) ?>">

        <label for="admin_password">Admin password <small>(at least 8 characters)</small></label>
        <input type="password" id="admin_password" name="admin_password" required
               minlength="8" autocomplete="new-password">

        <label for="admin_password_confirm">Confirm admin password</label>
        <input type="password" id="admin_password_confirm" name="admin_password_confirm"
               required minlength="8" autocomplete="new-password">

        <button type="submit">Install LMS</button>
    </form>
    <p><small>Prefer to install manually? Import
    <code>database/database.sql</code> into MySQL, copy
    <code>config.example.php</code> to <code>config.php</code> and fill in your
    details, then create the first admin from the admin panel or by inserting
    a <code>password_hash()</code> row into <code>users</code>.</small></p>
<?php endif; ?>
</body>
</html>
