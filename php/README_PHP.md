# LMS — Python & Java (PHP + MySQL) v2.0

Beginner Python & Java course LMS with strict batch isolation:
Batch 01, Batch 02, Batch 03, plus dynamically created Upcoming Batches.
Students only see videos from batches they are enrolled in.

Live site: **https://lmspjsa.42web.io**

## Important — GitHub cannot host this app

This repo is for **code** only. GitHub Pages is free static hosting
(HTML/CSS/JS only) — it cannot run PHP or MySQL, so the LMS will not
work there: no login, no batches, no database, no player.

Live hosting stays on **InfinityFree (also free)** — see
[README_INFINITYFREE.md](README_INFINITYFREE.md). That is where the
PHP + MySQL app actually runs.

## What is in v2.0

- v1 full app (`php-app`): admin dashboard, student course view,
  separate safe player, signed-token video streaming, progress tracking
- v2 update (`php-update-pack` merged in): restyled admin / student /
  player UI (mobile-first), course playlist in the player, admin
  search & filters, toast notifications, progress ring
- `update.php`: one-time updater, v1.0 → v2.0. Run once as admin,
  then **delete it**.

## Deploy on InfinityFree (free)

1. Create a MySQL database in the InfinityFree control panel.
2. Upload the contents of this repo into `htdocs`.
   Do **not** upload a `config.php` — the installer creates it.
3. Visit `https://yourdomain/setup.php`, fill in the DB details and
   create the first admin account.
4. **Delete `setup.php`** after install.
5. If you are upgrading a live v1 site: upload this v2 code over
   `htdocs`, log in as admin, visit `update.php`, run it, confirm
   "Update complete. LMS is now on version 2.0", then
   **delete `update.php`**.
6. Replace the seeded Google sample videos with the real lesson
   recordings (Admin → video → Playback URL).

Full steps: [README_INFINITYFREE.md](README_INFINITYFREE.md) and
[README_UPDATE.md](README_UPDATE.md).

## Run locally

- PHP 8.1+ with `pdo_mysql`, MySQL 8 / MariaDB 10.11+
- `php -S localhost:8000`
- Create an empty database, visit `http://localhost:8000/setup.php`
- Delete `setup.php` afterwards.

## File layout

```
index.php            Entry point: redirects to login / learn / admin
setup.php            First-run installer (DELETE after install)
update.php           One-time v1 → v2 updater (DELETE after running)
login.php            Sign in + student self-registration
learn.php            Student course view (their batches only)
admin.php            Admin dashboard: batches, videos, students
player.php           Lesson player (separate page, not embedded)
stream.php           Signed-token proxy for direct video files
progress.php         Saves watch progress (AJAX + form posts)
config.php           Created by setup.php — never commit this
config.example.php   Template for manual installs
.htaccess            Blocks config.php, disables directory listing
includes/            db.php, auth.php, helpers.php, video.php,
                     student.php, admin_actions.php
assets/css/          style.css, player.css
assets/js/           app.js, player.js (custom player controls)
database/database.sql  Schema + seed data (16 lessons)
```

## How the safe player works

`player.php` resolves the stored Playback URL server-side. YouTube,
Vimeo and Facebook play by server-resolved video id only. Direct
`.mp4` / `.webm` / `.mov` / `.m3u8` files play through
`stream.php` with an HMAC-signed token, bound to one video and one
user, expiring after 2 hours. The raw video URL never appears in the
page. This is not DRM — it hides the source URL and blocks casual
sharing; a determined user can still capture a stream.

## Security notes

- Never commit `config.php` — it holds the DB password and APP_SECRET.
- Delete `setup.php` after install and `update.php` after upgrading.
- Seeded lessons use public Google sample videos as placeholders.
