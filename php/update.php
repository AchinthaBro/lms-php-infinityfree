<?php
/**
 * update.php — LMS Video Module one-time updater, v1.0 -> v2.0.
 *
 * Upload to htdocs root (next to config.php, login.php, admin.php), log in
 * as admin, open update.php, review the change list, and submit the form.
 * DELETE THIS FILE from htdocs immediately after a successful update —
 * it must not be left on the live site.
 *
 * What v2.0 changes (additive only — nothing is dropped, deleted, or
 * overwritten, and existing data is never touched):
 *   - New `settings` table (setting_key / setting_value / updated_at),
 *     with app_version = '2.0' and site_name = 'LMS Python & Java'
 *     (site_name is only set when it is not already present).
 *   - videos.thumbnail_url   VARCHAR(500) NULL   (already in the v1
 *     schema, so on a v1 install this step reports SKIPPED)
 *   - videos.chapters_json   TEXT NULL
 *   - users.avatar_color     VARCHAR(20) NULL
 *   - users.last_seen        DATETIME NULL
 *   - video_progress.completed_at DATETIME NULL
 *
 * Idempotent: every step first checks with SHOW TABLES / SHOW COLUMNS
 * whether its target already exists and skips it if so. A second run
 * detects app_version = '2.0' with all columns present and reports
 * "Already updated to v2.0 — nothing to do" without running anything.
 * Each step is wrapped so one failure is reported per-step (OK / SKIPPED /
 * FAILED with the database error) instead of silently passing.
 *
 * Auth / CSRF reuse the app's own helpers (includes/auth.php +
 * includes/helpers.php, loaded via auth.php): currentUser(), isAdmin(),
 * redirect(), flash(), e(), csrf_token(), verify_csrf(), csrf_field().
 * requireAdmin() is deliberately NOT used: it redirects non-admins to
 * learn.php, while this updater must answer 403 to a signed-in non-admin.
 *
 * Order matters: config.php is checked BEFORE includes/auth.php is loaded,
 * because includes/db.php redirects to setup.php when config.php is missing
 * and this script must instead show its own "run setup.php first" message.
 * The database connection is then tested explicitly so a failed connection
 * shows the PDO error plainly and stops before anything is written.
 *
 * PHP 7.4+ / 8.x, PDO only, no frameworks, no Composer, no shell commands.
 * DDL is not wrapped in a transaction: MySQL / MariaDB implicitly commit
 * on DDL (see setup.php), so each migration runs as its own statement.
 */

declare(strict_types=1);

define('LMS_UPDATE_TARGET_VERSION', '2.0');
define('LMS_UPDATE_DEFAULT_VERSION', '1.0');

// ---------------------------------------------------------------------------
// 0. config.php must exist. Checked BEFORE loading auth.php/db.php, because
//    db.php redirects to setup.php when config.php is missing.
// ---------------------------------------------------------------------------
$configPath = __DIR__ . '/config.php';

if (!file_exists($configPath)) {
    http_response_code(500);
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>LMS — Update to v2.0</title>'
        . '<link rel="stylesheet" href="assets/css/style.css">'
        . '<style>body{font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;'
        . 'max-width:640px;margin:48px auto;padding:0 16px;color:#1f2937}'
        . '.box{border:1px solid #fca5a5;background:#fef2f2;color:#991b1b;'
        . 'padding:16px 20px;border-radius:8px}a{color:#2563eb}</style>'
        . '</head><body><h1>LMS — Update to v2.0</h1>'
        . '<div class="box"><strong>config.php is missing.</strong>'
        . '<p>This updater cannot run before the LMS is installed. '
        . 'Run <a href="setup.php">setup.php</a> first to create the database '
        . 'tables and write <code>config.php</code>, then open this page again.</p></div>'
        . '<p><a href="setup.php">Run setup.php</a></p>'
        . '</body></html>';
    exit;
}

require_once __DIR__ . '/includes/auth.php';

// ---------------------------------------------------------------------------
// Helpers (local to this updater).
// ---------------------------------------------------------------------------

/**
 * Render a full page using the app stylesheet (assets/css/style.css) with
 * a small inline fallback so the page stays readable if the stylesheet
 * is missing. $statusCode is sent when given.
 */
function lms_update_page(string $title, string $body, int $statusCode = 200): void
{
    if ($statusCode !== 200) {
        http_response_code($statusCode);
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . ' — LMS</title>'
        . '<link rel="stylesheet" href="assets/css/style.css">'
        . '<style>'
        . '.steps{list-style:none;margin:0;padding:0}'
        . '.steps li{padding:.45rem 0;border-bottom:1px solid #dfe5ea}'
        . '.steps li:last-child{border-bottom:0}'
        . '.status{font-weight:700}'
        . '.status-ok{color:#15803d}.status-skipped{color:#5b6673}'
        . '.status-failed{color:#b91c1c}'
        . '.delete-warning{border:2px solid #b91c1c;background:#fee2e2;color:#7f1d1d;'
        . 'padding:1rem 1.1rem;border-radius:10px;font-weight:600}'
        . '.delete-warning strong{font-size:1.05rem}'
        . 'code{background:#f3f4f6;padding:1px 5px;border-radius:4px}'
        . '</style></head><body>'
        . '<header class="site-header"><div class="wrap">'
        . '<a class="brand" href="index.php">LMS <span>Python &amp; Java</span></a>'
        . '<nav><a href="admin.php">Admin</a><a href="index.php">Home</a></nav>'
        . '</div></header>'
        . '<main class="wrap"><div class="page-head"><h1>' . e($title) . '</h1></div>'
        . $body
        . '</main></body></html>';
}

/** True when a table exists (SHOW TABLES check, literal name only). */
function lms_table_exists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->query("SHOW TABLES LIKE '" . $table . "'");
    return $stmt !== false && $stmt->fetch() !== false;
}

/** True when a column exists on a table (SHOW COLUMNS check, literals only). */
function lms_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->query('SHOW COLUMNS FROM `' . $table . "` LIKE '" . $column . "'");
    return $stmt !== false && $stmt->fetch() !== false;
}

/**
 * Current app version: settings.app_version when the settings table and
 * the row exist, otherwise '1.0' (a v1 install has no settings table).
 */
function lms_current_version(PDO $pdo): string
{
    try {
        if (!lms_table_exists($pdo, 'settings')) {
            return LMS_UPDATE_DEFAULT_VERSION;
        }
        $stmt = $pdo->prepare(
            "SELECT setting_value FROM settings WHERE setting_key = 'app_version' LIMIT 1"
        );
        $stmt->execute();
        $value = $stmt->fetchColumn();
        if ($value === false || $value === null || trim((string) $value) === '') {
            return LMS_UPDATE_DEFAULT_VERSION;
        }
        return (string) $value;
    } catch (PDOException $e) {
        return LMS_UPDATE_DEFAULT_VERSION;
    }
}

/** The five new columns this update adds (table, column, definition). */
function lms_update_columns(): array
{
    return [
        ['videos', 'thumbnail_url', 'VARCHAR(500) NULL'],
        ['videos', 'chapters_json', 'TEXT NULL'],
        ['users', 'avatar_color', 'VARCHAR(20) NULL'],
        ['users', 'last_seen', 'DATETIME NULL'],
        ['video_progress', 'completed_at', 'DATETIME NULL'],
    ];
}

/** True when every v2.0 column is already present. */
function lms_all_columns_present(PDO $pdo): bool
{
    foreach (lms_update_columns() as [$table, $column]) {
        if (!lms_column_exists($pdo, $table, $column)) {
            return false;
        }
    }
    return true;
}

/** True when the install is already fully on v2.0 (version + all columns). */
function lms_already_updated(PDO $pdo): bool
{
    return lms_current_version($pdo) === LMS_UPDATE_TARGET_VERSION
        && lms_table_exists($pdo, 'settings')
        && lms_all_columns_present($pdo);
}

/** One checklist row for a migration step. */
function lms_step_row(array $step): string
{
    $class = $step['status'] === 'OK' ? 'status-ok'
        : ($step['status'] === 'SKIPPED' ? 'status-skipped' : 'status-failed');
    $html = '<li><span class="status ' . $class . '">' . e($step['status']) . '</span>'
        . ' — ' . e($step['label']);
    if (!empty($step['detail'])) {
        $html .= ' <span class="muted">(' . e($step['detail']) . ')</span>';
    }
    return $html . '</li>';
}

/** The delete-this-file warning shown on every success / already-updated screen. */
function lms_delete_warning(): string
{
    return '<div class="delete-warning" role="alert"><strong>'
        . 'Delete update.php from htdocs now.</strong><br>'
        . 'This updater must not be left on the live site: anyone who can reach '
        . 'it could re-run database changes. Delete <code>update.php</code> from '
        . 'the server as soon as the update above is confirmed.</div>';
}

// ---------------------------------------------------------------------------
// 1. Database connection. Tested explicitly so a failed connection shows
//    the PDO error plainly and stops before anything is written.
// ---------------------------------------------------------------------------
try {
    $pdo = db();
} catch (PDOException $e) {
    lms_update_page(
        'Update to v2.0 — database error',
        '<div class="card"><div class="flash flash-error" role="alert">'
        . 'Could not connect to the database. Nothing was changed.</div>'
        . '<p><strong>Database error:</strong> ' . e($e->getMessage()) . '</p>'
        . '<p>Check the database details in <code>config.php</code> (host, '
        . 'database name, username, password) and that the MySQL server is '
        . 'running, then try again. If the LMS was never installed, run '
        . '<a href="setup.php">setup.php</a> first.</p>'
        . '<p><a class="btn secondary" href="admin.php">Back to admin</a></p></div>',
        500
    );
    exit;
}

// ---------------------------------------------------------------------------
// 2. Admin only. Not signed in -> redirect to login.php (app behaviour).
//    Signed in but not admin -> 403 (requireAdmin() would redirect to
//    learn.php instead, so the check is done explicitly here).
// ---------------------------------------------------------------------------
$user = currentUser();
if ($user === null) {
    flash('error', 'Please sign in to continue.');
    redirect('login.php');
}
if (!isAdmin()) {
    lms_update_page(
        'Forbidden',
        '<div class="card"><div class="flash flash-error" role="alert">'
        . 'This page is for administrators only.</div>'
        . '<p>You are signed in as <strong>' . e((string) ($user['email'] ?? '')) . '</strong> '
        . '(role: ' . e((string) ($user['role'] ?? 'student')) . '), which does not '
        . 'have permission to update the LMS.</p>'
        . '<p><a class="btn secondary" href="learn.php">Go to your courses</a></p></div>',
        403
    );
    exit;
}

$currentVersion = lms_current_version($pdo);
$targetVersion  = LMS_UPDATE_TARGET_VERSION;
$isPost         = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';

// ---------------------------------------------------------------------------
// 3. Already updated? A second run (GET or POST) reports it and runs nothing.
// ---------------------------------------------------------------------------
if (lms_already_updated($pdo)) {
    lms_update_page(
        'Already updated to v2.0',
        '<div class="card"><div class="flash flash-success" role="alert">'
        . 'Already updated to v2.0 — nothing to do.</div>'
        . '<p>Current version: <strong>' . e($currentVersion) . '</strong>. The '
        . '<code>settings</code> table exists and all v2.0 columns are already '
        . 'present, so no migration was run and no duplicate columns were created.</p>'
        . '<ul class="steps">'
        . '<li><span class="status status-skipped">SKIPPED</span> — settings table (already exists)</li>'
        . '<li><span class="status status-skipped">SKIPPED</span> — videos.thumbnail_url (already exists)</li>'
        . '<li><span class="status status-skipped">SKIPPED</span> — videos.chapters_json (already exists)</li>'
        . '<li><span class="status status-skipped">SKIPPED</span> — users.avatar_color (already exists)</li>'
        . '<li><span class="status status-skipped">SKIPPED</span> — users.last_seen (already exists)</li>'
        . '<li><span class="status status-skipped">SKIPPED</span> — video_progress.completed_at (already exists)</li>'
        . '</ul></div>'
        . lms_delete_warning()
        . '<p><a class="btn secondary" href="admin.php">Back to admin</a> '
        . '<a class="btn secondary" href="index.php">View LMS</a></p>'
    );
    exit;
}

// ---------------------------------------------------------------------------
// 4. GET: show what will change. Nothing runs on GET.
// ---------------------------------------------------------------------------
if (!$isPost) {
    $changes = '<ul>'
        . '<li>Create the <code>settings</code> table if it is missing '
        . '(<code>setting_key</code>, <code>setting_value</code>, <code>updated_at</code>).</li>'
        . '<li>Set <code>settings.app_version</code> to <code>2.0</code>.</li>'
        . '<li>Set <code>settings.site_name</code> to <code>LMS Python &amp; Java</code> '
        . '— only if it is not already set; an existing site name is kept.</li>'
        . '<li>Add <code>videos.thumbnail_url</code> VARCHAR(500) NULL if missing.</li>'
        . '<li>Add <code>videos.chapters_json</code> TEXT NULL if missing.</li>'
        . '<li>Add <code>users.avatar_color</code> VARCHAR(20) NULL if missing.</li>'
        . '<li>Add <code>users.last_seen</code> DATETIME NULL if missing.</li>'
        . '<li>Add <code>video_progress.completed_at</code> DATETIME NULL if missing.</li>'
        . '</ul>';

    lms_update_page(
        'Update LMS to v2.0',
        '<div class="card">'
        . '<p>Current version: <strong>' . e($currentVersion) . '</strong>'
        . ' &nbsp;→&nbsp; Target version: <strong>' . e($targetVersion) . '</strong></p>'
        . '<p>Signed in as admin: <strong>' . e((string) ($user['email'] ?? '')) . '</strong></p>'
        . '<h2>What will change</h2>'
        . $changes
        . '<p class="muted">Additive only: nothing is dropped, deleted, or '
        . 'overwritten, and no existing data is changed. Every step is checked '
        . 'first and skipped if it already exists, so running this update twice '
        . 'is safe.</p>'
        . '<form method="post" action="update.php">'
        . csrf_field()
        . '<div class="btn-row"><button class="btn" type="submit">Run update to v2.0</button>'
        . '<a class="btn secondary" href="admin.php">Cancel</a></div>'
        . '</form></div>'
        . '<div class="card"><p class="muted">After a successful update, '
        . 'delete <code>update.php</code> from htdocs — it must not be left on '
        . 'the live site.</p></div>'
    );
    exit;
}

// ---------------------------------------------------------------------------
// 5. POST: verify CSRF (app helper), then run the idempotent migrations.
//    Each step is independent and wrapped in try/catch so one failure is
//    reported per-step and never silently passes. The version bump is the
//    last step and only runs when every other step succeeded or was skipped.
// ---------------------------------------------------------------------------
if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    lms_update_page(
        'Update to v2.0 — invalid request',
        '<div class="card"><div class="flash flash-error" role="alert">'
        . 'Invalid or missing CSRF token. Nothing was changed.</div>'
        . '<p>Please go back to <a href="update.php">update.php</a> and submit '
        . 'the form again.</p>'
        . '<p><a class="btn secondary" href="update.php">Back to updater</a></p></div>',
        403
    );
    exit;
}

$steps = [];

// --- Step 1: settings table ---------------------------------------------
try {
    if (lms_table_exists($pdo, 'settings')) {
        $steps[] = ['label' => 'Create settings table', 'status' => 'SKIPPED',
                    'detail' => 'already exists'];
    } else {
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS settings ('
            . 'setting_key VARCHAR(100) PRIMARY KEY, '
            . 'setting_value TEXT NULL, '
            . 'updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
        $steps[] = ['label' => 'Create settings table', 'status' => 'OK',
                    'detail' => 'table created'];
    }
} catch (PDOException $e) {
    $steps[] = ['label' => 'Create settings table', 'status' => 'FAILED',
                'detail' => $e->getMessage()];
}

// --- Steps 2–6: new columns (each checked with SHOW COLUMNS first) -------
foreach (lms_update_columns() as [$table, $column, $definition]) {
    $label = 'Add ' . $table . '.' . $column . ' (' . $definition . ')';
    try {
        if (lms_column_exists($pdo, $table, $column)) {
            $steps[] = ['label' => $label, 'status' => 'SKIPPED',
                        'detail' => 'already exists'];
        } else {
            $pdo->exec(
                'ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition
            );
            $steps[] = ['label' => $label, 'status' => 'OK',
                        'detail' => 'column added'];
        }
    } catch (PDOException $e) {
        $steps[] = ['label' => $label, 'status' => 'FAILED',
                    'detail' => $e->getMessage()];
    }
}

// --- Step 7: site_name (only when not already present) --------------------
$settingsReady = lms_table_exists($pdo, 'settings');
$hasFailures   = false;
foreach ($steps as $step) {
    if ($step['status'] === 'FAILED') {
        $hasFailures = true;
        break;
    }
}

if ($settingsReady && !$hasFailures) {
    try {
        $check = $pdo->prepare(
            "SELECT setting_value FROM settings WHERE setting_key = 'site_name' LIMIT 1"
        );
        $check->execute();
        $existingSiteName = $check->fetchColumn();
        if ($existingSiteName !== false && $existingSiteName !== null
            && trim((string) $existingSiteName) !== ''
        ) {
            $steps[] = ['label' => "Set settings.site_name = 'LMS Python & Java'",
                        'status' => 'SKIPPED',
                        'detail' => "already set to '" . (string) $existingSiteName . "' — kept"];
        } else {
            $insert = $pdo->prepare(
                'INSERT INTO settings (setting_key, setting_value) '
                . "VALUES ('site_name', 'LMS Python & Java') "
                . 'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            $insert->execute();
            $steps[] = ['label' => "Set settings.site_name = 'LMS Python & Java'",
                        'status' => 'OK', 'detail' => 'site name set'];
        }
    } catch (PDOException $e) {
        $steps[] = ['label' => "Set settings.site_name = 'LMS Python & Java'",
                    'status' => 'FAILED', 'detail' => $e->getMessage()];
        $hasFailures = true;
    }
} elseif (!$settingsReady) {
    $steps[] = ['label' => "Set settings.site_name = 'LMS Python & Java'",
                'status' => 'FAILED',
                'detail' => 'settings table is not available, so the value could not be stored'];
    $hasFailures = true;
} else {
    $steps[] = ['label' => "Set settings.site_name = 'LMS Python & Java'",
                'status' => 'FAILED',
                'detail' => 'skipped because an earlier step failed — fix the failure and re-run'];
    $hasFailures = true;
}

// --- Step 8: version bump (last, only when nothing failed) ---------------
if ($settingsReady && !$hasFailures) {
    try {
        $versionStmt = $pdo->prepare(
            'INSERT INTO settings (setting_key, setting_value) '
            . "VALUES ('app_version', '" . LMS_UPDATE_TARGET_VERSION . "') "
            . 'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
        );
        $versionStmt->execute();
        $steps[] = ['label' => "Set settings.app_version = '" . LMS_UPDATE_TARGET_VERSION . "'",
                    'status' => 'OK', 'detail' => 'version bumped'];
    } catch (PDOException $e) {
        $steps[] = ['label' => "Set settings.app_version = '" . LMS_UPDATE_TARGET_VERSION . "'",
                    'status' => 'FAILED', 'detail' => $e->getMessage()];
        $hasFailures = true;
    }
} elseif (!$settingsReady) {
    $steps[] = ['label' => "Set settings.app_version = '" . LMS_UPDATE_TARGET_VERSION . "'",
                'status' => 'FAILED',
                'detail' => 'settings table is not available, so the version could not be recorded'];
    $hasFailures = true;
} else {
    $steps[] = ['label' => "Set settings.app_version = '" . LMS_UPDATE_TARGET_VERSION . "'",
                'status' => 'FAILED',
                'detail' => 'not bumped because an earlier step failed — fix the failure and re-run'];
    $hasFailures = true;
}

// --- Result screen ---------------------------------------------------------
$failedCount  = 0;
$okCount      = 0;
$skippedCount = 0;
foreach ($steps as $step) {
    if ($step['status'] === 'FAILED') {
        $failedCount++;
    } elseif ($step['status'] === 'OK') {
        $okCount++;
    } else {
        $skippedCount++;
    }
}

$rows = '';
foreach ($steps as $step) {
    $rows .= lms_step_row($step);
}

if (!$hasFailures) {
    $newVersion = lms_current_version($pdo);
    lms_update_page(
        'Update complete — LMS v2.0',
        '<div class="card"><div class="flash flash-success" role="alert">'
        . 'Update complete. LMS is now on version ' . e($newVersion) . '.</div>'
        . '<p>Previous version: <strong>' . e($currentVersion) . '</strong>'
        . ' &nbsp;→&nbsp; Current version: <strong>' . e($newVersion) . '</strong></p>'
        . '<p class="muted">' . $okCount . ' step(s) applied, '
        . $skippedCount . ' already present, ' . $failedCount . ' failed.</p>'
        . '<ul class="steps">' . $rows . '</ul></div>'
        . lms_delete_warning()
        . '<p><a class="btn" href="admin.php">Back to admin</a> '
        . '<a class="btn secondary" href="index.php">View LMS</a></p>'
    );
    exit;
}

lms_update_page(
    'Update to v2.0 — incomplete',
    '<div class="card"><div class="flash flash-error" role="alert">'
    . 'The update did not complete: ' . $failedCount . ' step(s) failed. '
    . 'Nothing was deleted or overwritten.</div>'
    . '<p>Version was <strong>not</strong> bumped to '
    . e($targetVersion) . ' (still <strong>' . e(lms_current_version($pdo)) . '</strong>). '
    . 'Steps that already succeeded will be skipped when you re-run this page, '
    . 'so fix the database error(s) below and submit the form again.</p>'
    . '<p class="muted">' . $okCount . ' step(s) applied, '
    . $skippedCount . ' already present, ' . $failedCount . ' failed.</p>'
    . '<ul class="steps">' . $rows . '</ul>'
    . '<form method="post" action="update.php">' . csrf_field()
    . '<div class="btn-row"><button class="btn" type="submit">Re-run update</button>'
    . '<a class="btn secondary" href="admin.php">Back to admin</a></div>'
    . '</form></div>',
    500
);
