# Deploying the LMS on InfinityFree

Plain PHP + MySQL only. No framework, no Composer, no Node, no cron
jobs, nothing to build. The app runs on InfinityFree's free hosting.

**What you need:** an InfinityFree account, a domain (the free
subdomain InfinityFree gives you is fine, e.g.
`yourname.infinityfreeapp.com`), and about 15 minutes.

## 1. Create the MySQL database (do this first)

1. Log in at the [InfinityFree client area](https://app.infinityfree.net/)
   and open your hosting account's **Control Panel** (VistaPanel).
2. Go to **MySQL Databases**.
3. Under **Create a New Database**, pick a database name (e.g. `lms`)
   and click **Create Database**. InfinityFree prefixes the name, so
   the real database name will look like `if0_12345678_lms` — **write
   down the full name exactly as shown**.
4. On the same page, note the three other values shown for that
   database:
   - **MySQL Hostname** — looks like `sqlXXX.infinityfree.com`
     (the `XXX` is a number, e.g. `sql212.infinityfree.com`).
     It is **not** `localhost`.
   - **MySQL Username** — also prefixed, e.g. `if0_12345678`.
   - **MySQL Password** — the password shown on that page (it is the
     hosting account password; if you changed it, use the current one).
5. The database is empty at this point — that is correct. The
   installer creates the tables.

> If the page shows the database already exists from an earlier
> attempt, you can reuse it — the installer is safe to re-run only
> **before** `config.php` exists. Once installed, delete `config.php`
> first if you ever want to reinstall from scratch (and drop the
> tables if you want a clean database).

## 2. Upload the files to `htdocs`

1. In the Control Panel, open **File Manager** (or connect with FTP —
   FileZilla works; host, username and password are under **FTP
   Details** in the Control Panel).
2. Open the **`htdocs`** folder. That is your web root.
3. Upload the contents of this `php-app/` folder **into `htdocs`**
   (not into a subfolder, unless you want the LMS at
   `yourdomain.com/lms/` — in that case upload into
   `htdocs/lms/` and use `yourdomain.com/lms/setup.php` below).
   - Easiest: zip the contents of `php-app/` on your computer, upload
     the zip to `htdocs`, then use File Manager's **Extract**.
   - Or upload the files/folders directly by FTP.
4. Check the upload includes: `index.php`, `setup.php`, `admin.php`,
   `learn.php`, `login.php`, `player.php`, `stream.php`,
   `progress.php`, `.htaccess`, `config.example.php`, `includes/`,
   `assets/`, `database/`. Do **not** upload a `config.php` — the
   installer creates it. If one is present from an earlier attempt,
   delete it before running setup.

## 3. Run the installer

1. Visit **`https://yourdomain/setup.php`** in your browser.
2. Fill in the form:
   - **Database host:** the MySQL Hostname from step 1
     (e.g. `sql212.infinityfree.com`).
   - **Database name:** the full prefixed name (e.g.
     `if0_12345678_lms`).
   - **Database username:** the full prefixed username
     (e.g. `if0_12345678`).
   - **Database password:** the MySQL password from step 1.
   - **Admin name / email / password:** the first admin account.
     Use a strong password (at least 8 characters). This is the
     account you will log in with to manage batches and videos.
3. Click **Install LMS**. On success you will see "Installation
   complete" with the counts: 3 batches (Batch 01, Batch 02,
   Batch 03), 16 lessons (12 published, 4 draft), and the admin
   account. The installer also writes `config.php` with a fresh
   random `APP_SECRET` (used to sign the video stream tokens).
4. **Delete `setup.php`** from `htdocs` now (File Manager → select
   `setup.php` → Delete). The installer refuses to run while
   `config.php` exists, but leaving an installer on a live site is
   still bad practice.

## 4. Log in and set up the course

1. Visit **`https://yourdomain/`** and sign in with the admin email
   and password you just created. You land on the **Admin dashboard**.
2. Check the seeded content: Batch 01 and Batch 02 have 6 published
   lessons each; Batch 03 has 4 drafts. The seeded lessons use public
   Google sample videos as placeholders — replace each lesson's
   **Playback URL** with the real recording (YouTube watch link,
   Vimeo link, Facebook link, or direct `.mp4` URL) and publish it.
3. Create students (Admin → Students → Create student) or let
   students self-register at `https://yourdomain/login.php` and then
   enrol them in a batch from the Admin → Students tab. A student
   only ever sees videos from batches they are enrolled in.
4. To add a new batch (e.g. Batch 04): Admin → **+ Create batch**.
   There is no hard-coded limit of three batches.

## 5. File layout

```
htdocs/
  index.php            Entry point: redirects to login / learn / admin
  setup.php            First-run installer (DELETE after install)
  login.php            Sign in + student self-registration
  learn.php            Student course view (their batches only)
  admin.php            Admin dashboard: batches, videos, students
  player.php           Lesson player (separate page, not embedded)
  stream.php           Signed-token proxy for direct video files
  progress.php         Saves watch progress (AJAX + form posts)
  config.php           Created by setup.php — DB password + APP_SECRET (private)
  config.example.php   Template for manual installs
  .htaccess            Blocks config.php, disables directory listing
  includes/            db.php, auth.php, helpers.php, video.php,
                       student.php, admin_actions.php
  assets/css/          style.css, player.css
  assets/js/           app.js, player.js (custom player controls)
  database/database.sql  Schema + seed data (manual-install alternative)
```

### How the safe player works

- `player.php` resolves the stored Playback URL server-side. The raw
  URL never appears in the page: YouTube/Vimeo/Facebook play by
  server-resolved video id only, and direct files play through
  `stream.php?token=…`.
- The token is HMAC-SHA256, bound to one video and one user, and
  expires after 2 hours. `stream.php` re-checks enrolment, published
  status and release date on every request, streams with HTTP Range
  support, and never redirects to the real file URL.
- **This is not DRM.** It hides the source URL and blocks casual
  downloading/sharing; a determined user can still capture a stream
  from their browser.

## 6. `.htaccess` notes

The shipped `.htaccess` does three things:

- **Blocks `config.php`** (and `.env` / `composer.*` if ever present)
  from direct web access — `Require all denied`. Your database
  password and `APP_SECRET` must never be downloadable.
- **Disables directory listing** (`Options -Indexes`), so visitors
  cannot browse `includes/`, `database/` or `assets/` as a file list.
- Sets `DirectoryIndex index.php`. The `php_value` lines are wrapped
  in `<IfModule mod_php.c>` because InfinityFree usually runs PHP via
  FPM, where a bare `php_value` line would cause a 500 error.

If you deleted `setup.php` as instructed, you can also uncomment the
`<Files "setup.php">` block in `.htaccess` — it is a no-op while the
file is gone, and belt-and-braces if it is ever re-uploaded.

## 7. PHP version notes

- The app needs **PHP 7.4 or newer** and the **PDO MySQL**
  extension (`pdo_mysql`) — both are standard on InfinityFree.
- Recommended: **PHP 8.1 or 8.2** (pick it in the Control Panel
  under **Select PHP Version** if your account shows an older one).
  The app was verified on PHP 8.3.6 locally.
- No other extensions are required. cURL is used when available for
  remote video files; otherwise PHP falls back to `fopen` URL
  wrappers (`allow_url_fopen`).

## 8. Manual install (no setup.php)

If you prefer not to run the web installer:

1. In the Control Panel, open **phpMyAdmin**, select your database,
   and import `database/database.sql`. (It creates the tables and
   seeds Batch 01/02/03 with the 16 placeholder lessons.)
2. Copy `config.example.php` to `config.php` and fill in `DB_HOST`,
   `DB_NAME`, `DB_USER`, `DB_PASS`, and a long random `APP_SECRET`
   (generate one with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`).
3. Create the first admin by inserting a row into `users` with a
   `password_hash()` value, or sign up as a student and promote the
   row: `UPDATE users SET role='admin' WHERE email='you@example.com';`

## 9. Troubleshooting

| Symptom | Likely cause / fix |
|---|---|
| `setup.php` says "Database error: Access denied" / "Unknown database" | Host, database name, username or password is wrong. Copy them exactly from the MySQL Databases page — including the `if0_…` prefix. The database must already exist (create it in step 1); the installer cannot create it on InfinityFree. |
| `setup.php` says "There is no active transaction" | Fixed in this version (schema is created outside the transaction). If you see it, you have an old copy — re-upload `setup.php`. |
| "Already installed — delete config.php to re-run" | `config.php` already exists. Delete it (and drop the tables in phpMyAdmin if you want a clean database), then open `setup.php` again. |
| Blank page / 500 error after upload | Usually a missing file or a PHP version problem. Check the Control Panel's **Error Logs**, confirm PHP 7.4+ is selected, and re-upload any file that failed to transfer (FTP in binary mode for `.php` is fine; the usual culprit is a partial upload). |
| Login fails with "Incorrect email or password" | The admin account is the one created in setup. If you are unsure of the password, create a new admin in phpMyAdmin (see §8) or re-run setup after deleting `config.php`. |
| Student sees "No lessons yet" | They are not enrolled in any batch with published lessons. Admin → Students → grant access to their batch. Draft / scheduled / future-dated lessons are hidden until published and due. |
| Video shows "No playable video yet" | The lesson has no Playback URL, or the URL is not a recognised YouTube / Vimeo / Facebook / direct-file link. Edit the video in Admin and paste a watch link or `.mp4` URL. |
| Video file "could not be played" / 502 from `stream.php` | The direct file URL is unreachable from the server (removed, private, or blocking hotlinking). For YouTube/Vimeo the equivalent is the provider blocking the embed. Check the URL in a browser first. |
| `config.php` downloads or shows in the browser | Your `.htaccess` is missing or not applied. Re-upload it (note: File Manager sometimes hides dotfiles — enable "show hidden files"). |

## 10. Security checklist after install

- [ ] `setup.php` deleted from `htdocs`.
- [ ] `config.php` exists and is **not** reachable at
      `https://yourdomain/config.php` (should be 403).
- [ ] Admin password is strong and known only to the admin(s).
- [ ] Students are enrolled only in their own batch(es).
- [ ] Real lesson recordings replace the Google sample placeholders.
