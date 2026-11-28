# VERIFICATION.md — PHP LMS UI UPDATE PACK v2

Verified 2026-11-25 (Asia/Colombo) by Worker 4 (verification + packaging).
Pack: `~/workspace/lms-video-module/php-update-pack/`
Reference v1 (not edited): `~/workspace/lms-video-module/php-app/`
Live site target: https://lmspjsa.42web.io (not tested live — see §7 caveats).

## Verdict

**PASS with one fix applied.** All lint, compatibility, and live tests pass.
One real bug was found and fixed in the pack (`player.php` chapters wiring,
§5). One empty directory was removed. No other pack file needed changes.

## 1. Pack contents (final)

| File | Lines | Purpose |
|---|---|---|
| `update.php` | 521 | One-time admin-only updater, v1.0 → v2.0 |
| `admin.php` | 885 | Admin UI v2 |
| `index.php` | 56 | Redirect-only entry point (byte-identical to v1 — correct, it renders no HTML) |
| `login.php` | 258 | Auth UI v2 |
| `learn.php` | 409 | Student course UI v2 |
| `player.php` | 497 | Player UI v2 + playlist (fixed, §5) |
| `assets/css/style.css` | 452 | App CSS v2 |
| `assets/css/player.css` | 291 | Player CSS v2 |
| `assets/js/app.js` | 230 | App JS v2 (toasts, admin search/filter) |

NOT in the pack (unchanged v1 files already on the live site): `player.js`,
`stream.php`, `includes/*`, `setup.php`, `database/*`, `progress.php`,
`config.php` (never shipped). An empty `includes/` directory that was in the
pack was removed — it contained nothing and must not ship.

## 2. Lint results

Command: `php -l` on every `.php` file in the pack; `node --check` on
`assets/js/app.js` (`player.js` is not in the pack — it is an unchanged v1 file).

| File | Result |
|---|---|
| `update.php` | PASS — No syntax errors |
| `admin.php` | PASS — No syntax errors |
| `index.php` | PASS — No syntax errors |
| `login.php` | PASS — No syntax errors |
| `learn.php` | PASS — No syntax errors |
| `player.php` | PASS — No syntax errors (also after the §5 fix, re-run) |
| `assets/js/app.js` | PASS — `node --check` clean |

PHP 8.3.6 CLI, Node present in this VM.

## 3. Diff / compatibility checks (pack vs v1)

### 3.1 Form compatibility — exact match

A script compared every `<form>`, hidden `name="…" value="…"` pair and every
input/select/textarea `name=` between v1 and v2 for each page. Results are
identical for all five pages:

- `admin.php`: 15 forms; actions `create_batch` / `update_batch`,
  `save_video`, `copy_video`, `video_action`, `delete_batch`,
  `duplicate_batch`, `publish_all_drafts`, `create_student`,
  `grant_access`, `revoke_access`; ops `publish`, `archive`, `delete`,
  `move_up`, `move_down`, `schedule`; all field names identical
  (`batch_id`, `description`, `duration_minutes`, `email`, `full_name`,
  `id`, `language`, `name`, `new_name`, `notes`, `op`, `password`,
  `playback_url`, `provider`, `provider_video_id`, `release_at`,
  `resources_url`, `session_number`, `start_date`, `status`,
  `student_id`, `target_batch_id`, `thumbnail_url`, `title`, `topic`,
  `video_id`). No form action URL changed.
- `login.php`: 2 forms, actions `login` / `register`, fields
  `action`, `batch_id`, `email`, `full_name`, `password`,
  `password_confirm` — identical. (Only markup/classes around them changed.)
- `index.php`: byte-identical to v1 (md5 `a4e96121db5401aabcbcd3a2513092e4`).
  Correct: it only redirects (not logged in → `login.php`, admin →
  `admin.php`, student → `learn.php`) and renders no HTML, so the v2
  restyle reaches it through `style.css` alone.
- `learn.php`: 1 form (`progress.php`, `video_id` / `completed` /
  `redirect=learn.php`) — identical.
- `player.php`: 1 form (`progress.php`, `video_id` / `completed` /
  `redirect=player.php?video=…`) — identical.

### 3.2 `learn.php` preamble — byte-identical

`diff` of the first 152 lines (the whole PHP preamble: auth, batch/video
loading, progress computation) between v1 and v2: **no differences**. All
v2 changes are below line 152 (inline `<style>` block and restyled markup).
Batch isolation therefore still comes from the same v1 queries.

### 3.3 `player.php` security logic — preserved

- First 246 lines (PHP head: auth, video load, entitlement gate, playback
  resolution, prev/next, progress load) are **byte-identical to v1**
  except for the one additive playlist fetch inserted after line 246
  (see below).
- `videoEntitled()` gate intact: non-admins get 403
  (`player_error_page(..., 403)`) unless enrolled + published + due;
  fallback SQL check intact when the helper is missing.
- `controlsList="nodownload"` + `disablepictureinpicture` +
  `oncontextmenu="return false"` on the `<video>` element: present.
- Raw URL never printed: no `echo` of `playback_url` / `$raw` in
  `player.php` or `learn.php`. File mode serves only
  `stream.php?token=…` (signed HMAC token via `generateStreamToken`);
  Facebook mode embeds only the id-derived plugin URL. Live-tested:
  the rendered player HTML for a direct `.mp4` lesson contains no
  `storage.googleapis.com` string (§6).
- Playlist fetch (the one allowed addition): students use
  `getStudentVideos($pdo, $userId, $batchId)` — the same enrolled +
  published + due isolation as `learn.php`. Verified in
  `includes/student.php`: it normalises rows to `completed` /
  `watched_percent` / `percent`, which is exactly what the playlist code
  reads. Admins get all videos in the batch (preview, matching the v1
  prev/next query). Live-tested: a Batch 01 student's playlist contains
  no Batch 02 lesson (§6).

### 3.4 `update.php` — claims verified

- Admin-only: anonymous → 302 redirect to `login.php`; signed-in
  student → 403 page (both live-tested, §6).
- Refuses without `config.php`: with `config.php` renamed away, returns
  HTTP 500 with "run setup.php first" (live-tested, §6).
- GET shows v1.0 → v2.0 change list (live-tested).
- POST requires CSRF (`verify_csrf`, 403 on bad token — code-reviewed;
  the live run used the real token from the GET page).
- Idempotent migrations, no `DROP` / `DELETE` / `TRUNCATE` statements
  (grep: only the words "delete" in the "Delete update.php" warning
  text and comments). Every step checks `SHOW TABLES` / `SHOW COLUMNS`
  first and SKIPs when present.
- `videos.thumbnail_url` already exists in the v1 schema (confirmed in
  `php-app/database/database.sql` line 103 and `setup.php` line 126), so
  that step correctly SKIPs on a v1 install (live-tested, §6 run 1).
- Version bump (`settings.app_version = '2.0'`) is the last step and only
  runs when no earlier step failed.

### 3.5 JS/CSS wiring spot-checks

- `app.js` v2 references `#video-search`, `#filter-language`,
  `#filter-status`, `#video-count`, `#video-filter-empty`,
  `#video-filter-clear`, `#student-search`, `#student-filter-empty`,
  `#toast-root` — all exist in v2 `admin.php` / `login.php`.
  `data-title` / `data-name` attributes in `admin.php` are lower-cased
  in PHP, matching the lower-cased query in `app.js`. Filtering only
  toggles `hidden` on cards; no form is submitted.
- Toasts: `.flash` banners are moved into `#toast-root` only when the
  element exists; pages without it keep the plain banner. `.toast`,
  `.toast-root`, `.toast-close` are defined in `style.css`.
- Playlist collapse button `#vp-pl-toggle` is wired by the small inline
  script at the end of `player.php` (collapses on ≤1023px only);
  `player.js` (v1, untouched) still handles playback/progress.
- Class audit: every real CSS class used in the four HTML pages was
  checked against `style.css` + `player.css` (+ the inline `<style>` in
  `learn.php` for `l2-*`). All are defined (`auth-hero`, `auth-card`,
  `brand-mark`, `who-avatar`, `video-card`, `student-card`,
  `batch-overview`, `batch-hero`, `section-head`, `totals-strip`,
  `stat-card`, `empty-state`, `toast-root`, …). The only "missing"
  names from a naive scan were PHP expressions inside `class="…<?= … ?>"`
  ternaries, not real classes.

## 4. Mobile rendering (360px)

No headless browser (Chromium/Firefox) is installed in this VM, so no
rendered screenshot was possible — **CSS-only check**:

- `style.css`: `* { box-sizing: border-box; }`, `img/video/iframe
  { max-width: 100%; }`, `.wrap { max-width: 1120px; }`, `min-width: 0`
  on flex children, `.table-wrap { overflow-x: auto; }`,
  `.pill-tabs { overflow-x: auto; }`, admin name truncated with
  ellipsis ≤640px, `@media (max-width: 520px)` and
  `@media (max-width: 400px)` rules (two-column stats still fit at
  360px; single column only below 360px).
- `player.css`: `@media (max-width: 640px)` and
  `@media (max-width: 400px)` (volume slider hidden at 360px, mute
  stays; playlist thumb shrinks), `.vp-main { min-width: 0; }`,
  playlist stacks below the player under 1024px.
- `learn.php` inline CSS: `@media (max-width: 520px)` (hero stacks,
  Continue button full-width).
- No fixed `width`/`min-width` ≥ 360px outside media queries in either
  stylesheet (one `min-width: 110px` is a speed-menu popup, not layout).
- No horizontal-overflow risk found by inspection. A real-device /
  browser check at 360px is still recommended before calling the UI
  "verified on mobile" (see §7).

## 5. Bug found and fixed

### BUG-1 (fixed in the pack): `player.php` chapters read the wrong column

- **Found by:** live test §6 step 9.
- **Symptom:** `update.php` adds `videos.chapters_json`, but `player.php`
  looked only for a column literally named `chapters`
  (`SHOW COLUMNS FROM videos LIKE 'chapters'`), which the v1 schema
  never had and the migration never creates. Setting `chapters_json`
  on a video produced **no Chapters section** in the player — the
  migrated column was dead and the chapters UI unreachable.
- **Fix (pack `player.php` only, lines ~225–240):** the chapters block
  now checks `chapters_json` first, then falls back to a legacy
  `chapters` column if one ever exists; the JSON parsing/normalisation
  below it is unchanged. The candidate column names are hard-coded
  literals, so the interpolated identifier is safe.
- **Re-test after fix:** `php -l` clean; live staging (already-migrated
  DB, video 2 with
  `chapters_json='[{"title":"Intro","time_seconds":0},{"title":"Setup","time_seconds":120}]'`)
  now renders the Chapters section with "Intro" and "Setup"; video 3
  (no chapters) renders no Chapters section and no errors; batch
  isolation still 403 for the other batch; no raw playback URL in HTML.
- **Not changed:** `admin.php` has no chapters editor (v1 never had
  one), so `chapters_json` is still written only by direct DB edit /
  future admin work. That is a missing feature, not a breakage, and is
  recorded as a caveat in §7.

### Non-bugs / intentional

- `index.php` byte-identical to v1 — correct (redirect-only, §3.1).
- `users.avatar_color`, `users.last_seen`, `video_progress.completed_at`
  are added by the migration but no v2 code path writes them yet
  (no avatar picker, no login touch, `progress.php` is an unchanged v1
  file). They are harmless NULL-able columns reserved for future use;
  nothing breaks because they stay NULL. Not "fixed" — wiring them
  would mean editing `login.php`/`progress.php`/`includes/*` outside
  this pack's scope. Flagged for the parent to decide.
- The word "duplicate" in the run-2 "Already updated" page is
  explanatory text ("no duplicate columns were created"), not an error.

## 6. Live test (php -S + MariaDB in this VM)

Environment: PHP 8.3.6, MariaDB 10.11.14 (server already running),
`mysql` CLI as root via Unix socket. (Note: local `config.php` used
`DB_HOST=localhost` so PDO connects via the socket; root has no TCP
password here. InfinityFree uses a TCP host — that path is unchanged
v1 code and was not re-tested here.)

Exact procedure (script saved at `/tmp/lms-v2-test.sh`, output at
`/tmp/lms-v2-test-output.txt`):

```bash
rm -rf /tmp/lms-v2-stage && cp -r ~/workspace/lms-video-module/php-app /tmp/lms-v2-stage
# overlay the 9 pack files (admin/index/login/learn/player/update.php,
# assets/css/style.css, assets/css/player.css, assets/js/app.js)
mysql -u root -e "DROP DATABASE IF EXISTS lms_v2_test; CREATE DATABASE lms_v2_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
mysql -u root lms_v2_test < ~/workspace/lms-video-module/php-app/database/database.sql
# config.php written in staging only (DB lms_v2_test, root, random APP_SECRET)
# admin admin@test.local / AdminPass123 and student student@test.local /
# StudentPass123 created with password_hash(); student enrolled in Batch 01 only
php -S 127.0.0.1:8765 -t /tmp/lms-v2-stage
bash /tmp/lms-v2-test.sh   # curl with cookie jars, CSRF tokens scraped from each form
```

Seed data: Batch 01 (6 published), Batch 02 (6 published), Batch 03
(4 draft); 16 videos total. Video ids used: 2 = Batch 01 "Python Setup
& Your First Program", 7 = Batch 02 "Java Setup & Your First Java Program".

Results — **24/24 checks passed** (the script's one "ERRORS IN run2"
line was a false positive from grepping the word "duplicate" in
explanatory text; a targeted grep confirms no fatal/warning/parse
error in that page or in the PHP server log):

| # | Check | Result |
|---|---|---|
| 0 | Anonymous `update.php` → 302 to `login.php` | PASS |
| 1 | Admin login (real CSRF) → 302, `admin.php` 200, contains "Batch 01" and "Published", no PHP errors | PASS |
| 2 | Admin GET `update.php` → 200, shows current 1.0, target 2.0, `chapters_json` | PASS |
| 3 | POST `update.php` run 1 → 200 "Update complete": settings table OK, `videos.thumbnail_url` **SKIPPED**, `videos.chapters_json` OK, `users.avatar_color` OK, `users.last_seen` OK, `video_progress.completed_at` OK, `site_name` OK, `app_version='2.0'` OK; 0 FAILED | PASS |
| 3b | DB after run 1: `settings` has `app_version=2.0`, `site_name=LMS Python & Java`; all four new columns present via `SHOW COLUMNS` | PASS |
| 4 | POST `update.php` run 2 → 200 "Already updated to v2.0 — nothing to do", no errors, no duplicate columns | PASS |
| 5 | Student GET `update.php` → **403** | PASS |
| 6 | Student `learn.php` → 200, shows Batch 01 lessons ("Python Setup", "Welcome & How to Learn Programming"), does **not** show "Java Setup", no "Batch 02" string at all, no PHP errors | PASS |
| 7 | Student `player.php?video=2` (own batch) → 200, title + "Course playlist", playlist contains no Batch 02 lesson, no raw `storage.googleapis.com` URL in HTML; `player.php?video=7` (other batch) → **403**; admin `player.php?video=7` → 200 | PASS |
| 8 | `stream.php` without token → **403** (also with `?video=2` and no token) | PASS |
| 9 | Chapters: `chapters_json` set on video 2 → **no Chapters section (BUG-1)** → fixed, re-tested: Chapters renders with Intro/Setup; video 3 unaffected | PASS after fix |
| 10 | Admin `create_student` POST (real CSRF, v2 form values) → 302; user `smoke@test.local` created as student and enrolled in Batch 01 by admin id 1 | PASS |
| 11 | `update.php` with `config.php` renamed away → 500 "run setup.php first" | PASS |

Test artefacts (staging only, not shipped): `/tmp/lms-v2-stage/`,
`/tmp/lms-v2-test.sh`, `/tmp/lms-v2-test-output.txt`,
MariaDB database `lms_v2_test`. The staging `config.php` contains only
test credentials and was never copied into the pack. The dev server was
stopped after testing.

## 7. Remaining caveats (not tested)

1. **No live InfinityFree test.** Staging used MariaDB 10.11 locally;
   InfinityFree's MySQL version, `max_execution_time`, and file
   permissions were not exercised. Deploy steps in `README_UPDATE.md`
   include a backup + rollback for this reason.
2. **No real-browser test.** No Chromium/Firefox in this VM. Mobile
   rendering is a CSS inspection only (§4); JS behaviour (toasts,
   admin search/filter, playlist collapse, player controls) was
   verified only by code inspection + the fact that the pages render
   without PHP errors. Do a quick 360px phone check on the live site
   after deploy.
3. **`chapters_json`, `avatar_color`, `last_seen`, `completed_at` have no
   writer UI yet** (§5). They are inert until a future update wires
   them; `chapters_json` can be filled by direct DB edit and now
   renders in the player.
4. `update.php` CSRF-failure path (403 on bad token) was code-reviewed,
   not live-tested with a bad token; the happy path used a real token.
5. The live test used the seed Google sample `.mp4` URLs (provider
   `direct`); YouTube/Vimeo/Facebook playback modes were not exercised
   live (their code paths are unchanged v1 code except for the
   surrounding v2 markup).

## 8. Zip verification

`~/workspace/lms-video-module/lms-php-update-v2.zip` built from the pack
directory (see `README_UPDATE.md` for deploy steps). `unzip -l` confirms:

- `update.php` at the top level (plus `admin.php`, `index.php`,
  `login.php`, `learn.php`, `player.php` at the top level).
- `assets/css/style.css`, `assets/css/player.css`,
  `assets/js/app.js` in their correct folders.
- `VERIFICATION.md` and `README_UPDATE.md` included at the top level.
- **No `config.php` inside.** No `includes/`, `setup.php`,
  `database/`, `player.js`, `stream.php`, or `progress.php` inside.
