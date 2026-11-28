<?php
/**
 * LMS Video Module — database configuration (template).
 *
 * Copy this file to config.php and fill in your real values:
 *   cp config.example.php config.php
 * Or run setup.php, which writes config.php for you (including a fresh
 * random APP_SECRET).
 *
 * config.php is generated / private: keep it out of version control and
 * never share it — it contains the database password and APP_SECRET.
 *
 * APP_SECRET signs the HMAC stream tokens used by the safe player
 * (video id + user id + expiry, 2 hours). It must be a long random
 * value, unique to this install. Generate one with, for example:
 *   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
 * or use the value setup.php generated. Do not change APP_SECRET on a
 * live install: existing stream links will stop validating.
 */

// MySQL hostname. On InfinityFree this looks like sqlXXX.infinityfree.com;
// for local development use localhost.
define('DB_HOST', 'sqlXXX.infinityfree.com');

// MySQL database name.
define('DB_NAME', 'your_db_name');

// MySQL username.
define('DB_USER', 'your_db_user');

// MySQL password.
define('DB_PASS', 'your_db_password');

// Secret used to HMAC-sign stream tokens (video id + user id + expiry,
// 2 hours). Placeholder only — replace with a random 32-byte hex string
// (64 hex characters). Never commit a real secret here.
define('APP_SECRET', 'change-me-generate-a-random-32-byte-hex');
