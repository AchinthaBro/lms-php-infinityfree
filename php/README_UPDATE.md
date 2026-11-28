# LMS PHP — Update Pack v2.0 — Deploy Guide for lmspjsa.42web.io

This pack upgrades the live LMS at **https://lmspjsa.42web.io** from **v1.0 to
v2.0**: restyled admin / student / player UI (mobile-first), a course
playlist in the player, admin search & filters, toast notifications, and
small additive database changes. Nothing is dropped or deleted.

**Read the whole guide once before starting. Do the backup (step 1) — do not
skip it.**

## What is in this zip (`lms-php-update-v2.zip`)

| File | What it does |
|---|---|
| `update.php` | **New.** One-time updater. Run once, then **delete it**. |
| `admin.php`, `index.php`, `login.php`, `learn.php`, `player.php` | Updated pages (v2 UI). Overwrite the live copies. |
| `assets/css/style.css`, `assets/css/player.css` | Updated styles (v2). Overwrite the live copies. |
| `assets/js/app.js` | Updated script (v2). Overwrite the live copy. |
| `README_UPDATE.md` (this file), `VERIFICATION.md` | Docs — safe to upload, or just keep locally. |

Not in the zip (already on the live site, unchanged): `player.js`,
`stream.php`, `includes/*`, `setup.php`, `database/*`, `progress.php`,
`config.php`.

## Deploy steps

### 1. Back up files + database (InfinityFree)

1. In the InfinityFree control panel, open **File Manager** → `htdocs`.
   Download a copy of the whole `htdocs` folder (or at least
   `admin.php`, `index.php`, `login.php`, `learn.php`, `player.php`,
   `assets/css/style.css`, `assets/css/player.css`, `assets/js/app.js`,
   and `config.php`) to your computer. Keep this backup until v2 is
   confirmed working.
2. Open **phpMyAdmin** for the LMS database, click **Export** → **Go**,
   and save the `.sql` file to your computer. This is your database
   rollback.

### 2. Upload the update pack over `htdocs`

1. Extract `lms-php-update-v2.zip` on your computer.
2. Upload its contents into `htdocs`, **overwriting** the files with the
   same names. Keep the folder structure:
   - `update.php`, `admin.php`, `index.php`, `login.php`, `learn.php`,
     `player.php` → directly in `htdocs/`
   - `assets/css/style.css`, `assets/css/player.css` → `htdocs/assets/css/`
   - `assets/js/app.js` → `htdocs/assets/js/`
3. Do **not** upload anything else, and do **not** touch `config.php` —
   the updater needs the live `config.php` to find the database.
4. Confirm in File Manager that `htdocs/update.php` exists and that
   `htdocs/config.php` is still there.

### 3. Run the updater as admin

1. Log in at https://lmspjsa.42web.io/login.php with your **admin**
   account.
2. Visit **https://lmspjsa.42web.io/update.php**.
3. You should see "Update LMS to v2.0", **Current version: 1.0 →
   Target version: 2.0**, and the list of changes. (If it says
   "config.php is missing", stop — run `setup.php` first or restore
   `config.php`; the update has not run.)
4. Click **"Run update to v2.0"**.

What it does (additive only — nothing is dropped, deleted, or
overwritten):
- Creates a `settings` table and sets `app_version = '2.0'` and
  `site_name = 'LMS Python & Java'` (an existing site name is kept).
- Adds `videos.chapters_json`, `users.avatar_color`,
  `users.last_seen`, `video_progress.completed_at`.
- `videos.thumbnail_url` already exists in v1, so that step reports
  **SKIPPED** — that is expected, not an error.

### 4. Confirm success

The updater must show **"Update complete. LMS is now on version 2.0."**
with every step `OK` or `SKIPPED` and **0 failed**. Then check:

1. **Admin:** https://lmspjsa.42web.io/admin.php loads, shows Batch 01 /
   Batch 02 / Batch 03, the Published/Draft/Scheduled counts, and your
   videos and students are all still there.
2. **Student:** log in as a test student (or ask one student) and open
   https://lmspjsa.42web.io/learn.php — they must see **only their own
   batch's** lessons, and a lesson must play in
   `player.php` (the playlist sidebar should list the same batch).
3. **Cross-batch check:** a Batch 01 student opening a Batch 02 lesson
   URL must get "Lesson not available" (403), as in v1.

If any step shows **FAILED**, do not delete `update.php`: fix the database
error shown on the page and re-run it — steps that already succeeded are
skipped on the next run, and the version is only bumped to 2.0 when
everything succeeds. Running it twice is safe: a second run reports
**"Already updated to v2.0 — nothing to do."**

### 5. Delete `update.php`

As soon as step 4 is confirmed, **delete `htdocs/update.php`** (File
Manager → select `update.php` → Delete). It must not be left on the live
site: anyone who can reach it could re-run database changes. Also delete
`README_UPDATE.md` / `VERIFICATION.md` from `htdocs` if you uploaded
them — they are docs, not part of the app.

### 6. Hard-refresh

On every device/browser you test with, do a hard refresh so the new CSS/JS
is picked up instead of the cached v1 files:

- **Windows / Linux:** `Ctrl + Shift + R` (Chrome/Edge/Firefox) or
  `Ctrl + F5`.
- **Mac:** `Cmd + Shift + R`.
- **Phone:** close the LMS tab completely and reopen it; if the old
  design still shows, clear the browser cache for the site.

Check the site at a phone width (about 360px): admin stats, lesson
cards, and player controls should fit without sideways scrolling.

## Rollback

If anything goes wrong, the update is reversible because it never drops
or deletes anything:

1. **Files:** restore the backup copies from step 1 over `htdocs`
   (the v1 `admin.php`, `learn.php`, `player.php`, `login.php`,
   `index.php`, CSS and `app.js`). Delete `update.php` if it is still
   there.
2. **Database:** in phpMyAdmin, import the `.sql` export you saved in
   step 1 (or just leave the database as-is — the new columns
   `chapters_json`, `avatar_color`, `last_seen`, `completed_at` and the
   `settings` table are harmless if left in place; v1 code ignores
   them, and a later re-run of the updater will simply skip the steps
   that already exist).
3. Hard-refresh (step 6) and confirm the v1 site is back.

## If the updater reports "Already updated" but the site still looks like v1

That means the database is on v2 but the new files did not actually
overwrite the old ones (wrong folder, or the upload went to a different
`htdocs`). Re-check step 2: the files must be in the same `htdocs`
folder as `config.php`, with `assets/css/style.css` and
`assets/js/app.js` in their subfolders. Then hard-refresh.
