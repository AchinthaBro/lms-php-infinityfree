-- ============================================================================
-- LMS Video Module — MySQL schema + seed data
-- Beginner Python & Java course: Batch 01 / 02 / 03 + dynamic Upcoming Batches
-- Plain PHP / MySQL (InfinityFree compatible). No frameworks, no composer.
-- Import: mysql -u <user> -p <database> < database.sql
-- Safe to re-run: CREATE TABLE IF NOT EXISTS + INSERT ... ON DUPLICATE KEY
-- UPDATE / INSERT IGNORE keep the seed idempotent.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ----------------------------------------------------------------------------
-- users
-- role: admin manages batches/videos/enrollments; student watches videos
--       assigned to their enrolled batch(es) only (enforced in PHP + RLS
--       equivalent checks in the app layer — see includes/auth.php).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(255) NOT NULL,
    email VARCHAR(255) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin', 'student') NOT NULL DEFAULT 'student',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- batches
-- status: upcoming = announced, not yet started; active = in progress;
--         completed = finished; archived = hidden from new enrolments.
-- New batches are created by an admin from the admin panel (dynamic —
-- there is no hard-coded limit of three batches).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS batches (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- enrollments — strict batch isolation lives here.
-- A student sees a video only when an enrollments row links them to that
-- video's batch (or they are an admin). No row = no access.
-- granted_by is the admin who granted access (NULL for self-service rows,
-- if ever enabled); granted_at records when access was given.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS enrollments (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- videos
-- session_number is unique per batch (Session 1, 2, 3 ... within a batch).
-- status: draft = admin only; scheduled = visible only from release_at;
--         published = visible to enrolled students; archived = hidden.
-- provider: muse_ai / meta = hosted lesson videos (playback_url holds the
--         resolved playable URL); direct = a plain .mp4 URL; mock = a
--         placeholder/sample video used until the real lesson is uploaded.
-- sync_status: pending = not yet synced from the provider; synced = the
--         playback_url was verified/resolved; failed = last sync failed;
--         mock = placeholder video, no provider sync applies.
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS videos (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ----------------------------------------------------------------------------
-- video_progress — one row per (student, video).
-- watched_percent is 0-100; completed is 1 once the student finishes
-- (or the player reports >= 95% watched — see assets/js/player.js).
-- ----------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS video_progress (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- Seed data
-- ============================================================================
-- Batches: Batch 01 and Batch 02 are active; Batch 03 is upcoming.
-- The 16 seed lessons use public Google sample .mp4 files as playable
-- placeholders (provider 'direct', sync_status 'mock') so every seeded
-- video plays immediately. Replace playback_url / provider /
-- provider_video_id with the real Muse AI or Meta lesson URLs when the
-- real recordings are ready, and set sync_status to 'synced'.
-- Sample files (https://storage.googleapis.com/gtv-videos-bucket/sample/):
--   BigBuckBunny.mp4 (596s), ElephantsDream.mp4 (653s),
--   Sintel.mp4 (888s), TearsOfSteel.mp4 (734s),
--   ForBiggerBlazes.mp4 / ForBiggerEscapes.mp4 / ForBiggerFun.mp4 /
--   ForBiggerJoyrides.mp4 / ForBiggerMeltdowns.mp4 (15s each),
--   SubaruOutbackOnStreetAndDirt.mp4 (596s).
-- ============================================================================

INSERT INTO batches (id, name, slug, status, description, start_date, end_date) VALUES
    (1, 'Batch 01', 'batch-01', 'active',
     'Python foundations for complete beginners: setup, variables, conditionals, loops and functions.',
     '2026-10-05', '2026-12-20'),
    (2, 'Batch 02', 'batch-02', 'active',
     'Java foundations plus Python comparison: Java setup, types, control flow, arrays, and a mini project in both languages.',
     '2026-11-02', '2027-01-30'),
    (3, 'Batch 03', 'batch-03', 'upcoming',
     'Object-oriented programming and files in Python and Java.',
     '2027-02-02', '2027-04-30')
ON DUPLICATE KEY UPDATE
    name = VALUES(name),
    status = VALUES(status),
    description = VALUES(description),
    start_date = VALUES(start_date),
    end_date = VALUES(end_date);

-- Batch 01 — Python foundations (6 published lessons)
INSERT INTO videos
    (batch_id, session_number, title, description, language, topic, duration_seconds,
     status, release_at, notes, provider, provider_video_id, playback_url, sync_status) VALUES
    (1, 1, 'Welcome & How to Learn Programming',
     'Course overview, how the batches work, and how to get the most out of each lesson as a complete beginner.',
     'General', 'Introduction', 596, 'published', '2026-10-05 09:00:00',
     'Sample video placeholder — replace with the real Batch 01 welcome recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/BigBuckBunny.mp4', 'mock'),
    (1, 2, 'Python Setup & Your First Program',
     'Install Python, open your editor, and run your first print("Hello, World!") program.',
     'Python', 'Setup', 653, 'published', '2026-10-07 09:00:00',
     'Sample video placeholder — replace with the real Python setup recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4', 'mock'),
    (1, 3, 'Variables, Data Types & Input',
     'Store values in variables, use strings, integers and floats, and read input from the user.',
     'Python', 'Variables', 888, 'published', '2026-10-12 09:00:00',
     'Sample video placeholder — replace with the real variables lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/Sintel.mp4', 'mock'),
    (1, 4, 'Conditionals: if / elif / else',
     'Make decisions in code with if, elif and else, comparison operators and boolean logic.',
     'Python', 'Conditionals', 734, 'published', '2026-10-14 09:00:00',
     'Sample video placeholder — replace with the real conditionals lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/TearsOfSteel.mp4', 'mock'),
    (1, 5, 'Loops: for & while',
     'Repeat work with for loops over ranges and lists, and while loops with a stopping condition.',
     'Python', 'Loops', 596, 'published', '2026-10-19 09:00:00',
     'Sample video placeholder — replace with the real loops lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/SubaruOutbackOnStreetAndDirt.mp4', 'mock'),
    (1, 6, 'Functions & Reusable Code',
     'Define functions with parameters and return values so you can reuse code instead of repeating it.',
     'Python', 'Functions', 15, 'published', '2026-10-21 09:00:00',
     'Sample video placeholder — replace with the real functions lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/ForBiggerBlazes.mp4', 'mock')
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    description = VALUES(description),
    language = VALUES(language),
    topic = VALUES(topic),
    duration_seconds = VALUES(duration_seconds),
    status = VALUES(status),
    release_at = VALUES(release_at),
    notes = VALUES(notes),
    provider = VALUES(provider),
    playback_url = VALUES(playback_url),
    sync_status = VALUES(sync_status);

-- Batch 02 — Java + Python (6 published lessons)
INSERT INTO videos
    (batch_id, session_number, title, description, language, topic, duration_seconds,
     status, release_at, notes, provider, provider_video_id, playback_url, sync_status) VALUES
    (2, 1, 'Java Setup & Your First Java Program',
     'Install the JDK, set up your editor, and write, compile and run your first Hello World program in Java.',
     'Java', 'Setup', 596, 'published', '2026-11-02 09:00:00',
     'Sample video placeholder — replace with the real Java setup recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/BigBuckBunny.mp4', 'mock'),
    (2, 2, 'Java Variables, Types & Operators',
     'Declare variables in Java, use int, double, boolean and String, and work with arithmetic operators.',
     'Java', 'Variables', 653, 'published', '2026-11-04 09:00:00',
     'Sample video placeholder — replace with the real Java variables lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4', 'mock'),
    (2, 3, 'Java Conditionals & Loops',
     'Control flow in Java: if / else if / else, switch, for loops and while loops.',
     'Java', 'Control Flow', 888, 'published', '2026-11-09 09:00:00',
     'Sample video placeholder — replace with the real Java control-flow lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/Sintel.mp4', 'mock'),
    (2, 4, 'Java Arrays & Strings',
     'Store many values in arrays, loop over them, and manipulate text with String methods.',
     'Java', 'Arrays', 734, 'published', '2026-11-11 09:00:00',
     'Sample video placeholder — replace with the real Java arrays lesson recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/TearsOfSteel.mp4', 'mock'),
    (2, 5, 'Python vs Java: Same Logic, Different Syntax',
     'Take the same small programs and write them in both Python and Java, side by side, to see what changes and what stays the same.',
     'General', 'Comparison', 596, 'published', '2026-11-16 09:00:00',
     'Sample video placeholder — replace with the real Python vs Java comparison recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/SubaruOutbackOnStreetAndDirt.mp4', 'mock'),
    (2, 6, 'Mini Project: Number Guessing Game in Python & Java',
     'Build a complete number guessing game in Python, then rebuild it in Java: input, loops, conditionals and random numbers.',
     'General', 'Mini Project', 15, 'published', '2026-11-18 09:00:00',
     'Sample video placeholder — replace with the real mini-project recording.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/ForBiggerFun.mp4', 'mock')
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    description = VALUES(description),
    language = VALUES(language),
    topic = VALUES(topic),
    duration_seconds = VALUES(duration_seconds),
    status = VALUES(status),
    release_at = VALUES(release_at),
    notes = VALUES(notes),
    provider = VALUES(provider),
    playback_url = VALUES(playback_url),
    sync_status = VALUES(sync_status);

-- Batch 03 — OOP & files (4 draft lessons, not yet visible to students)
INSERT INTO videos
    (batch_id, session_number, title, description, language, topic, duration_seconds,
     status, release_at, notes, provider, provider_video_id, playback_url, sync_status) VALUES
    (3, 1, 'OOP in Python: Classes & Objects',
     'Model real things with classes and objects: attributes, methods and __init__ in Python.',
     'Python', 'OOP', 596, 'draft', NULL,
     'Draft — sample video placeholder. Publish only when the real recording is ready.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/BigBuckBunny.mp4', 'mock'),
    (3, 2, 'OOP in Java: Classes, Constructors & Methods',
     'Build classes in Java: fields, constructors, getters/setters and methods, and create objects with new.',
     'Java', 'OOP', 653, 'draft', NULL,
     'Draft — sample video placeholder. Publish only when the real recording is ready.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/ElephantsDream.mp4', 'mock'),
    (3, 3, 'Inheritance & Polymorphism',
     'Reuse code with inheritance in Python and Java, override methods, and use polymorphism to treat objects generically.',
     'General', 'OOP', 888, 'draft', NULL,
     'Draft — sample video placeholder. Publish only when the real recording is ready.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/Sintel.mp4', 'mock'),
    (3, 4, 'Files: Reading & Writing Text Files',
     'Open, read and write text files in Python and Java, handle paths safely, and close files properly.',
     'General', 'Files', 734, 'draft', NULL,
     'Draft — sample video placeholder. Publish only when the real recording is ready.',
     'direct', NULL, 'https://storage.googleapis.com/gtv-videos-bucket/sample/TearsOfSteel.mp4', 'mock')
ON DUPLICATE KEY UPDATE
    title = VALUES(title),
    description = VALUES(description),
    language = VALUES(language),
    topic = VALUES(topic),
    duration_seconds = VALUES(duration_seconds),
    status = VALUES(status),
    release_at = VALUES(release_at),
    notes = VALUES(notes),
    provider = VALUES(provider),
    playback_url = VALUES(playback_url),
    sync_status = VALUES(sync_status);
