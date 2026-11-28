<?php
/**
 * learn.php — Student course view.
 *
 * Data comes from includes/student.php getStudentVideos($pdo, $userId)
 * when it works; getStudentBatches() / getNextUnfinished() supply the
 * per-batch counts and the Continue target.
 *
 * NOTE (fixed 2026-11-24 by verification): includes/student.php used
 * to select/insert watched_seconds, but the schema stores
 * watched_percent. student.php now reads/writes watched_percent
 * (deriving watched_seconds from percent + duration for callers that
 * need seconds). The fallback query below is kept as a safety net.
 *
 * Strict batch isolation is enforced in SQL either way: a student sees
 * a video ONLY with an enrollments row for its batch AND status =
 * 'published' AND release_at null or due.
 *
 * The player is NOT embedded here. Every lesson links to
 * player.php?video=<id>, which re-checks enrolment server-side.
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/includes/video.php';
require_once __DIR__ . '/includes/student.php';

if (!function_exists('lms_current_user')) {
    function lms_current_user(): ?array
    {
        if (!empty($_SESSION['user']) && is_array($_SESSION['user'])) {
            $u = $_SESSION['user'];
            $u['name'] = $u['name'] ?? $u['full_name'] ?? (string) ($_SESSION['user_name'] ?? '');
            $u['full_name'] = $u['name'];
            return $u;
        }
        if (function_exists('currentUser')) {
            try { $u = currentUser(); } catch (Throwable $e) { $u = null; }
            if (is_array($u) && !empty($u)) {
                $u['name'] = $u['full_name'] ?? $u['name'] ?? '';
                $u['full_name'] = $u['name'];
                return $u;
            }
        }
        if (!empty($_SESSION['user_id'])) {
            $name = (string) ($_SESSION['user_name'] ?? '');
            return [
                'id' => (int) $_SESSION['user_id'],
                'email' => (string) ($_SESSION['user_email'] ?? ''),
                'name' => $name, 'full_name' => $name,
                'role' => (string) ($_SESSION['user_role'] ?? 'student'),
            ];
        }
        return null;
    }
}

$user = lms_current_user();
if ($user === null) { redirect('login.php'); }
if (($user['role'] ?? 'student') === 'admin') { redirect('admin.php'); }

try {
    $pdo = db();
} catch (Throwable $ex) {
    http_response_code(500);
    echo 'Could not connect to the database. Please run setup.php first.';
    exit;
}
$userId = (int) $user['id'];

/** Group flat getStudentVideos() rows (or grouped input) into batches. */
function lms_group_student_videos(array $raw): array
{
    $batches = [];
    if (isset($raw['batches']) && is_array($raw['batches'])) { $raw = $raw['batches']; }
    foreach ($raw as $item) {
        if (isset($item['videos']) && is_array($item['videos'])) {
            $bid = (int) ($item['id'] ?? $item['batch_id'] ?? 0);
            if ($bid <= 0) { continue; }
            $batches[$bid] = [
                'id' => $bid,
                'name' => (string) ($item['name'] ?? $item['batch_name'] ?? ('Batch ' . $bid)),
                'status' => (string) ($item['status'] ?? $item['batch_status'] ?? ''),
                'videos' => array_values($item['videos']),
            ];
            continue;
        }
        $bid = (int) ($item['batch_id'] ?? 0);
        if ($bid <= 0) { continue; }
        if (!isset($batches[$bid])) {
            $batches[$bid] = ['id' => $bid, 'name' => (string) ($item['batch_name'] ?? ('Batch ' . $bid)), 'status' => (string) ($item['batch_status'] ?? ''), 'videos' => []];
        }
        $batches[$bid]['videos'][] = $item;
    }
    foreach ($batches as &$b) {
        usort($b['videos'], function ($a, $c) { return ((int) ($a['session_number'] ?? 0)) <=> ((int) ($c['session_number'] ?? 0)); });
    }
    unset($b);
    return array_values($batches);
}

$batches = [];
$backendOk = false;
if (function_exists('getStudentVideos')) {
    try {
        $batches = lms_group_student_videos(getStudentVideos($pdo, $userId));
        $backendOk = true;
    } catch (Throwable $e) { $batches = []; }
}
if (!$backendOk) {
    // Fallback against the real schema (videos / watched_percent).
    $st = $pdo->prepare(
        'SELECT v.*, b.name AS batch_name, b.slug AS batch_slug, b.status AS batch_status,
                COALESCE(p.completed, 0) AS completed,
                COALESCE(p.watched_percent, 0) AS percent,
                COALESCE(p.watched_percent, 0) AS watched_percent
         FROM videos v
         JOIN batches b ON b.id = v.batch_id
         JOIN enrollments en ON en.batch_id = v.batch_id AND en.user_id = ?
         LEFT JOIN video_progress p ON p.video_id = v.id AND p.user_id = ?
         WHERE v.status = \'published\' AND (v.release_at IS NULL OR v.release_at <= NOW())
         ORDER BY b.created_at ASC, b.id ASC, v.session_number ASC, v.id ASC'
    );
    $st->execute([$userId, $userId]);
    $batches = lms_group_student_videos($st->fetchAll());
}

/* Next unfinished lesson + per-batch counts (backend first, else local). */
$nextLesson = null;
try {
    if (function_exists('getNextUnfinished')) { $nextLesson = getNextUnfinished($pdo, $userId); }
} catch (Throwable $e) { $nextLesson = null; }
$total = 0; $done = 0;
foreach ($batches as $b) {
    foreach ($b['videos'] as $v) {
        $total++;
        if (!empty($v['completed'])) { $done++; }
        elseif ($nextLesson === null) { $nextLesson = $v; }
    }
}
$overallPct = $total > 0 ? (int) round($done / $total * 100) : 0;

$filter = $_GET['lang'] ?? 'all';
if (!in_array($filter, ['all', 'Python', 'Java'], true)) { $filter = 'all'; }
$displayName = ($user['name'] ?? '') !== '' ? $user['name'] : $user['email'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>My Course — LMS | Beginner Python &amp; Java</title>
<link rel="stylesheet" href="assets/css/style.css">
<style>
/* ---- My Course v2 (light theme, mobile-first; self-contained so this
   file deploys on its own next to the live style.css) ---- */
:root {
  --l2-accent: #2563eb; --l2-accent-dark: #1d4ed8; --l2-accent-soft: #dbeafe;
  --l2-ink: #0f172a; --l2-muted: #475569; --l2-border: #dbe2ea;
  --l2-surface: #ffffff; --l2-bg: #f1f5f9;
  --l2-success: #15803d; --l2-success-bg: #dcfce7;
  --l2-radius: 14px;
}
.l2-wrap { max-width: 1080px; }
/* Hero: progress ring + Continue */
.l2-hero {
  display: flex; gap: 1.25rem; align-items: center;
  background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 100%);
  color: #fff; border-radius: var(--l2-radius);
  padding: 1.25rem 1.35rem; margin-bottom: 1rem;
  box-shadow: 0 8px 24px rgba(15, 23, 42, .25);
}
.l2-ring { position: relative; flex: 0 0 auto; width: 120px; height: 120px; }
.l2-ring svg { display: block; width: 120px; height: 120px; transform: rotate(-90deg); }
.l2-ring-bg { fill: none; stroke: rgba(255, 255, 255, .22); stroke-width: 10; }
.l2-ring-fg { fill: none; stroke: #60a5fa; stroke-width: 10; stroke-linecap: round; }
.l2-ring-text { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; }
.l2-ring-text strong { font-size: 1.55rem; line-height: 1; }
.l2-ring-text span { font-size: .78rem; color: #bfdbfe; margin-top: .15rem; }
.l2-hero-main { flex: 1; min-width: 0; }
.l2-eyebrow { margin: 0 0 .15rem; color: #93c5fd; font-size: .82rem; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
.l2-hero h1 { margin: 0 0 .3rem; font-size: 1.7rem; line-height: 1.2; color: #fff; }
.l2-sub { margin: 0 0 .55rem; color: #cbd5e1; font-size: .95rem; }
.l2-counts { margin: 0 0 .8rem; font-size: .95rem; }
.l2-counts strong { color: #fff; }
.l2-continue { background: #fff; color: var(--l2-accent-dark); font-size: 1rem; padding: .7rem 1.15rem; min-height: 48px; }
.l2-continue:hover { background: var(--l2-accent-soft); color: var(--l2-accent-dark); }
.l2-done-msg { margin: 0; font-weight: 700; color: #bbf7d0; }
/* Filter pills */
.l2-filters { display: flex; gap: .45rem; flex-wrap: wrap; margin: 0 0 .4rem; align-items: center; }
.l2-filters .filter-btn { min-height: 42px; padding: .45rem 1rem; font-size: .92rem; }
.l2-filters .filter-btn .n { font-weight: 400; opacity: .75; }
.l2-filters .filter-btn.active { background: var(--l2-accent); border-color: var(--l2-accent); color: #fff; }
.l2-filter-note { margin: 0 0 .8rem; }
/* Batch card */
.l2-batch { background: var(--l2-surface); border: 1px solid var(--l2-border); border-radius: var(--l2-radius); box-shadow: 0 1px 3px rgba(15, 23, 42, .1); padding: 1.1rem 1.2rem; margin-bottom: 1.1rem; }
.l2-batch-head { display: flex; align-items: center; gap: .6rem; flex-wrap: wrap; margin-bottom: .6rem; }
.l2-batch-head h2 { margin: 0; font-size: 1.25rem; }
.l2-batch-head .spacer { flex: 1; }
.l2-batch-progress { display: flex; align-items: center; gap: .6rem; flex-wrap: wrap; margin-bottom: .9rem; padding-bottom: .9rem; border-bottom: 1px solid var(--l2-border); }
.l2-bar { flex: 1; min-width: 120px; height: 10px; background: #e2e8f0; border-radius: 999px; overflow: hidden; }
.l2-bar > span { display: block; height: 100%; background: var(--l2-accent); border-radius: 999px; }
.l2-bar-label { font-size: .88rem; color: var(--l2-muted); white-space: nowrap; font-variant-numeric: tabular-nums; }
/* Lesson cards */
.l2-lesson {
  display: grid; grid-template-columns: 1fr; gap: .9rem;
  padding: .95rem 0; border-top: 1px solid var(--l2-border);
}
.l2-lesson:first-of-type { border-top: 0; padding-top: .2rem; }
.l2-lesson.is-done { background: linear-gradient(0deg, rgba(21, 128, 61, .03), rgba(21, 128, 61, .03)); }
.l2-thumb {
  position: relative; display: block; aspect-ratio: 16 / 9; border-radius: 10px;
  overflow: hidden; text-decoration: none; color: #fff;
  background: linear-gradient(135deg, #334155, #64748b);
}
.l2-thumb--Python { background: linear-gradient(135deg, #1e3a8a, #2563eb 55%, #60a5fa); }
.l2-thumb--Java { background: linear-gradient(135deg, #7c2d12, #ea580c 55%, #fb923c); }
.l2-thumb-mono { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; font-size: 2.4rem; font-weight: 800; letter-spacing: .02em; text-shadow: 0 2px 10px rgba(0, 0, 0, .35); }
.l2-thumb-lesson { position: absolute; top: .5rem; left: .6rem; background: rgba(0, 0, 0, .55); padding: .15rem .55rem; border-radius: 999px; font-size: .78rem; font-weight: 700; }
.l2-thumb-dur { position: absolute; right: .5rem; bottom: .5rem; background: rgba(0, 0, 0, .65); padding: .15rem .5rem; border-radius: 6px; font-size: .8rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.l2-thumb-done { position: absolute; left: .5rem; bottom: .5rem; background: var(--l2-success); padding: .15rem .55rem; border-radius: 999px; font-size: .78rem; font-weight: 800; }
.l2-thumb:focus-visible { outline: 3px solid var(--l2-accent); outline-offset: 2px; }
.l2-body { min-width: 0; }
.l2-title { font-size: 1.08rem; font-weight: 800; line-height: 1.35; margin: 0 0 .25rem; overflow-wrap: anywhere; }
.l2-title a { color: var(--l2-ink); text-decoration: none; }
.l2-title a:hover { color: var(--l2-accent); text-decoration: underline; }
.l2-meta { display: flex; align-items: center; gap: .45rem; flex-wrap: wrap; color: var(--l2-muted); font-size: .88rem; }
.l2-status { font-weight: 800; font-size: .8rem; padding: .12rem .55rem; border-radius: 999px; white-space: nowrap; }
.l2-status.done { background: var(--l2-success-bg); color: var(--l2-success); }
.l2-status.progress { background: #fef3c7; color: #92400e; }
.l2-status.todo { background: #f1f5f9; color: var(--l2-muted); }
.l2-desc { color: var(--l2-muted); font-size: .92rem; margin: .45rem 0 0; }
.l2-prog-row { display: flex; align-items: center; gap: .6rem; margin-top: .55rem; }
.l2-prog-row .l2-bar { height: 8px; }
.l2-pct { font-size: .85rem; font-weight: 700; color: var(--l2-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
.l2-actions { display: flex; gap: .5rem; flex-wrap: wrap; align-items: center; margin-top: .7rem; }
.l2-actions .btn { min-height: 44px; }
.l2-notes { margin-top: .7rem; background: #f8fafc; border: 1px solid var(--l2-border); border-radius: 10px; padding: .55rem .8rem; }
.l2-notes summary { cursor: pointer; font-weight: 700; font-size: .92rem; min-height: 32px; }
.l2-notes summary:focus-visible { outline: 2px solid var(--l2-accent); outline-offset: 2px; }
.l2-notes p { font-size: .92rem; margin: .45rem 0 0; overflow-wrap: anywhere; }
/* Empty states */
.l2-empty { text-align: center; padding: 2.5rem 1.25rem; }
.l2-empty-icon { font-size: 2.6rem; line-height: 1; }
.l2-empty h2 { margin: .6rem 0 .4rem; }
.l2-empty p { color: var(--l2-muted); max-width: 560px; margin: 0 auto; }
.l2-empty-note { color: var(--l2-muted); padding: .8rem 0; }
@media (min-width: 640px) {
  .l2-lesson { grid-template-columns: 220px minmax(0, 1fr); }
  .l2-thumb { aspect-ratio: 16 / 9; }
}
@media (max-width: 520px) {
  .l2-hero { flex-direction: column; align-items: flex-start; padding: 1.1rem; }
  .l2-ring { width: 104px; height: 104px; }
  .l2-ring svg { width: 104px; height: 104px; }
  .l2-hero h1 { font-size: 1.45rem; }
  .l2-continue { width: 100%; text-align: center; }
  .l2-batch { padding: .95rem; }
}
@media (prefers-reduced-motion: reduce) {
  .l2-thumb-mono { text-shadow: none; }
}
</style>
</head>
<body>
<header class="site-header">
  <div class="wrap">
    <a class="brand" href="index.php">LMS <span>Python &amp; Java</span></a>
    <nav>
      <span class="who"><?= e($displayName) ?></span>
      <a href="learn.php">My Course</a>
      <a href="login.php?logout=1">Sign out</a>
    </nav>
  </div>
</header>
<main class="wrap l2-wrap">
  <?= displayFlash() ?>

  <?php if ($batches === []): ?>
    <section class="card l2-empty" aria-label="No lessons yet">
      <div class="l2-empty-icon" aria-hidden="true">&#127916;</div>
      <h2>No lessons yet</h2>
      <p>You are not enrolled in any batch with published lessons yet. If you just registered, ask your admin to enrol you in a batch — or check back after your batch's first lessons are published.</p>
    </section>
  <?php else: ?>
    <?php
      $ringC = 2 * M_PI * 52;
      $ringOff = $ringC * (1 - $overallPct / 100);
      $langCounts = ['all' => 0, 'Python' => 0, 'Java' => 0];
      foreach ($batches as $cb) { foreach ($cb['videos'] as $cv) {
          $langCounts['all']++;
          $cl = (string) ($cv['language'] ?? 'General');
          if (isset($langCounts[$cl])) { $langCounts[$cl]++; }
      } }
    ?>
    <section class="l2-hero" aria-label="Course overview">
      <div class="l2-ring" role="img" aria-label="<?= $done ?> of <?= $total ?> lessons complete (<?= $overallPct ?> percent)">
        <svg viewBox="0 0 120 120" aria-hidden="true">
          <circle class="l2-ring-bg" cx="60" cy="60" r="52"></circle>
          <circle class="l2-ring-fg" cx="60" cy="60" r="52" stroke-dasharray="<?= number_format($ringC, 2, '.', '') ?>" stroke-dashoffset="<?= number_format($ringOff, 2, '.', '') ?>"></circle>
        </svg>
        <div class="l2-ring-text" aria-hidden="true"><strong><?= $overallPct ?>%</strong><span>complete</span></div>
      </div>
      <div class="l2-hero-main">
        <p class="l2-eyebrow">Beginner Python &amp; Java</p>
        <h1>My Course</h1>
        <p class="l2-sub">Only the batches you are enrolled in are shown. Pick up where you left off — your progress saves automatically.</p>
        <p class="l2-counts"><strong><?= $done ?> of <?= $total ?></strong> lessons complete</p>
        <?php if ($nextLesson !== null): ?>
          <a class="btn l2-continue" href="player.php?video=<?= (int) $nextLesson['id'] ?>">&#9654; Continue: Lesson <?= e((string) ($nextLesson['session_number'] ?? '')) ?> — <?= e($nextLesson['title'] ?? '') ?></a>
        <?php else: ?>
          <p class="l2-done-msg">&#10003; All caught up — every published lesson is complete.</p>
        <?php endif; ?>
      </div>
    </section>

    <div class="l2-filters filter-row" role="group" aria-label="Filter lessons by language">
      <button type="button" class="filter-btn <?= $filter === 'all' ? 'active' : '' ?>" data-lang-filter="all">All <span class="n">(<?= $langCounts['all'] ?>)</span></button>
      <button type="button" class="filter-btn <?= $filter === 'Python' ? 'active' : '' ?>" data-lang-filter="Python">Python <span class="n">(<?= $langCounts['Python'] ?>)</span></button>
      <button type="button" class="filter-btn <?= $filter === 'Java' ? 'active' : '' ?>" data-lang-filter="Java">Java <span class="n">(<?= $langCounts['Java'] ?>)</span></button>
    </div>
    <p class="muted small l2-filter-note" data-lang-empty hidden>No lessons match this filter in your batches.</p>

    <?php foreach ($batches as $b):
        $bTotal = count($b['videos']);
        $bDone = 0;
        foreach ($b['videos'] as $v) { if (!empty($v['completed'])) { $bDone++; } }
        $bPct = $bTotal > 0 ? (int) round($bDone / $bTotal * 100) : 0;
        $bNext = null;
        foreach ($b['videos'] as $v) { if (empty($v['completed'])) { $bNext = $v; break; } }
    ?>
    <section class="l2-batch" aria-label="<?= e($b['name']) ?>">
      <div class="l2-batch-head">
        <h2><?= e($b['name']) ?></h2>
        <?php if (!empty($b['status'])): ?><span class="badge <?= e($b['status']) ?>"><?= e($b['status']) ?></span><?php endif; ?>
        <span class="spacer"></span>
        <?php if ($bNext !== null): ?>
          <a class="btn small" href="player.php?video=<?= (int) $bNext['id'] ?>">Continue</a>
        <?php endif; ?>
      </div>
      <div class="l2-batch-progress">
        <div class="l2-bar" role="progressbar" aria-valuenow="<?= $bPct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Progress for <?= e($b['name']) ?>"><span style="width:<?= $bPct ?>%"></span></div>
        <span class="l2-bar-label"><?= $bDone ?> / <?= $bTotal ?> complete · <?= $bPct ?>%</span>
      </div>
      <?php if ($bTotal === 0): ?>
        <p class="l2-empty-note">No published lessons in this batch yet.</p>
      <?php else: ?>
        <?php foreach ($b['videos'] as $v):
            $isDone = !empty($v['completed']);
            $lang = (string) ($v['language'] ?? 'General');
            $pct = (int) ($v['watched_percent'] ?? $v['percent'] ?? 0);
            $pct = max(0, min(100, $pct));
            if ($isDone) { $pct = 100; }
            $status = $isDone ? 'Completed' : ($pct > 0 ? 'In progress' : 'Not started');
            $statusClass = $isDone ? 'done' : ($pct > 0 ? 'progress' : 'todo');
            $mono = $lang === 'Python' ? 'Py' : ($lang === 'Java' ? 'Ja' : '&#9654;');
        ?>
        <article class="l2-lesson <?= $isDone ? 'is-done' : '' ?>" data-lang="<?= e($lang) ?>" <?= ($filter !== 'all' && $lang !== $filter) ? 'style="display:none"' : '' ?>>
          <a class="l2-thumb l2-thumb--<?= e($lang) ?>" href="player.php?video=<?= (int) $v['id'] ?>" aria-label="Watch Lesson <?= e((string) ($v['session_number'] ?? '')) ?> — <?= e($v['title'] ?? 'Untitled lesson') ?>">
            <span class="l2-thumb-mono" aria-hidden="true"><?= $mono ?></span>
            <span class="l2-thumb-lesson">Lesson <?= e((string) ($v['session_number'] ?? '')) ?></span>
            <?php if ($isDone): ?><span class="l2-thumb-done">&#10003; Done</span><?php endif; ?>
            <span class="l2-thumb-dur"><?= e(formatDuration($v['duration_seconds'] ?? null)) ?></span>
          </a>
          <div class="l2-body">
            <h3 class="l2-title"><a href="player.php?video=<?= (int) $v['id'] ?>">Lesson <?= e((string) ($v['session_number'] ?? '')) ?> — <?= e($v['title'] ?? 'Untitled lesson') ?></a></h3>
            <div class="l2-meta">
              <span class="badge <?= e($lang) ?>"><?= e($lang) ?></span>
              <?php if (!empty($v['topic'])): ?><span><?= e($v['topic']) ?></span><?php endif; ?>
              <span><?= e(formatDuration($v['duration_seconds'] ?? null)) ?></span>
              <span class="l2-status <?= $statusClass ?>"><?= $isDone ? '&#10003; ' : '' ?><?= e($status) ?></span>
            </div>
            <?php if (!empty($v['description'])): ?><p class="l2-desc"><?= e($v['description']) ?></p><?php endif; ?>
            <div class="l2-prog-row">
              <div class="l2-bar" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100" aria-label="Progress for Lesson <?= e((string) ($v['session_number'] ?? '')) ?>"><span data-progress-bar="<?= (int) $v['id'] ?>" style="width:<?= $pct ?>%"></span></div>
              <span class="l2-pct"><?= $pct ?>%</span>
            </div>
            <div class="l2-actions">
              <a class="btn small" href="player.php?video=<?= (int) $v['id'] ?>"><?= $isDone ? 'Watch again' : 'Watch' ?></a>
              <?php if (!$isDone): ?>
                <form method="post" action="progress.php" style="display:inline">
                  <?= csrf_field() ?>
                  <input type="hidden" name="video_id" value="<?= (int) $v['id'] ?>">
                  <input type="hidden" name="completed" value="1">
                  <input type="hidden" name="redirect" value="learn.php">
                  <button class="btn small secondary" type="submit"
                          data-mark-complete="<?= (int) $v['id'] ?>"
                          data-csrf="<?= e(csrf_token()) ?>">Mark complete</button>
                </form>
              <?php endif; ?>
            </div>
            <?php if (!empty($v['notes']) || !empty($v['resources_url'])): ?>
            <details class="l2-notes">
              <summary>Notes &amp; resources</summary>
              <?php if (!empty($v['notes'])): ?><p><strong>Notes:</strong> <?= e($v['notes']) ?></p><?php endif; ?>
              <?php if (!empty($v['resources_url'])): ?><p><a href="<?= e($v['resources_url']) ?>" target="_blank" rel="noopener">Resources / slides &#8599;</a></p><?php endif; ?>
            </details>
            <?php endif; ?>
          </div>
        </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </section>
    <?php endforeach; ?>
  <?php endif; ?>
</main>
<footer class="site-footer">LMS — Beginner Python &amp; Java</footer>
<script src="assets/js/app.js"></script>
</body>
</html>
