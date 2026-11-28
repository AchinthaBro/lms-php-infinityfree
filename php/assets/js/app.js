/* LMS — app.js v2 (vanilla JS only)
   Confirm deletes, tab switching, playlist filters, mark-complete
   via fetch to progress.php, create-batch form toggle, toasts, and
   client-side admin search/filter. Every button on the page is wired
   here; nothing is a dead placeholder. Filtering never touches a
   form submit — it only shows/hides cards. */
(function () {
  'use strict';

  function ready(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    /* ---- Confirm destructive actions (data-confirm) ---- */
    document.querySelectorAll('[data-confirm]').forEach(function (el) {
      el.addEventListener('click', function (ev) {
        if (!window.confirm(el.getAttribute('data-confirm'))) {
          ev.preventDefault();
          ev.stopPropagation();
        }
      });
    });

    /* ---- Tabs (admin batch tabs + auth toggle) ----
       Buttons: data-tab-target="panel-id". Panels: id="panel-id". */
    var tabBtns = document.querySelectorAll('[data-tab-target]');
    tabBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var target = btn.getAttribute('data-tab-target');
        var scope = btn.closest('main') || document;
        scope.querySelectorAll('[data-tab-target]').forEach(function (b) {
          b.classList.toggle('active', b === btn);
          b.setAttribute('aria-selected', b === btn ? 'true' : 'false');
        });
        scope.querySelectorAll('.tab-panel').forEach(function (panel) {
          panel.hidden = (panel.id !== target);
        });
        // Keep the URL in sync for admin batch tabs so a reload / form
        // POST-back lands on the same batch.
        if (btn.getAttribute('data-tab-param')) {
          var url = new URL(window.location.href);
          url.searchParams.set(btn.getAttribute('data-tab-param'), btn.getAttribute('data-tab-value') || '');
          window.history.replaceState(null, '', url.toString());
        }
      });
    });

    /* ---- Playlist language filter (learn.php) ----
       Buttons: data-lang-filter="all|Python|Java". Rows: [data-lang]. */
    var filterBtns = document.querySelectorAll('[data-lang-filter]');
    filterBtns.forEach(function (btn) {
      btn.addEventListener('click', function () {
        var want = btn.getAttribute('data-lang-filter');
        filterBtns.forEach(function (b) { b.classList.toggle('active', b === btn); });
        document.querySelectorAll('[data-lang]').forEach(function (row) {
          var lang = row.getAttribute('data-lang') || 'General';
          row.style.display = (want === 'all' || lang === want) ? '' : 'none';
        });
        document.querySelectorAll('[data-lang-empty]').forEach(function (note) {
          var visible = document.querySelectorAll('[data-lang]:not([style*="none"])').length;
          note.hidden = visible !== 0;
        });
      });
    });

    /* ---- Toggle hidden forms (create-batch modal/form, edit forms) ---- */
    document.querySelectorAll('[data-toggle-target]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        var el = document.getElementById(btn.getAttribute('data-toggle-target'));
        if (!el) return;
        el.hidden = !el.hidden;
        btn.setAttribute('aria-expanded', String(!el.hidden));
        if (!el.hidden && el.querySelector('input, select, textarea')) {
          el.querySelector('input, select, textarea').focus();
        }
      });
    });

    /* ---- Mark complete via fetch to progress.php ----
       Button: data-mark-complete="<video id>" data-csrf="<token>"
       Falls back gracefully: if fetch fails, the button is a real
       <form> submit in the HTML, so progress still saves. */
    document.querySelectorAll('[data-mark-complete]').forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        ev.preventDefault();
        var videoId = btn.getAttribute('data-mark-complete');
        var csrf = btn.getAttribute('data-csrf') || '';
        var redirect = btn.getAttribute('data-redirect') || '';
        btn.disabled = true;
        btn.textContent = 'Saving…';
        var body = new URLSearchParams();
        body.set('video_id', videoId);
        body.set('completed', '1');
        body.set('csrf_token', csrf);
        fetch('progress.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
          body: body.toString(),
          credentials: 'same-origin'
        })
          .then(function (r) { return r.json(); })
          .then(function (data) {
            if (data && data.success) {
              btn.textContent = '✓ Completed';
              btn.classList.add('success');
              var row = btn.closest('[data-lang]');
              if (row) row.classList.add('done');
              var bar = document.querySelector('[data-progress-bar="' + videoId + '"]');
              if (bar) bar.style.width = '100%';
              if (redirect) window.location.href = redirect;
              else window.location.reload();
            } else {
              btn.disabled = false;
              btn.textContent = 'Mark complete';
              window.alert((data && data.message) || 'Could not save progress. Please try again.');
            }
          })
          .catch(function () {
            // Network failure: submit the surrounding form instead.
            var form = btn.closest('form');
            if (form) form.submit();
            else { btn.disabled = false; btn.textContent = 'Mark complete'; }
          });
      });
    });

    /* ---- Copy-video target batch: keep the button label honest ---- */
    document.querySelectorAll('select[data-copy-target]').forEach(function (sel) {
      sel.addEventListener('change', function () {
        var form = sel.closest('form');
        var btn = form ? form.querySelector('button[type="submit"]') : null;
        if (btn) btn.disabled = !sel.value;
      });
    });

    /* ---- Flash messages as toasts (v2) ----
       displayFlash() already rendered the message once into a .flash
       banner (so it still shows with JS off). With JS on, move it into
       the fixed toast stack, add a close button, and auto-dismiss it.
       The message itself is never altered or dropped. */
    var toastRoot = document.getElementById('toast-root');
    document.querySelectorAll('.flash').forEach(function (el) {
      if (!toastRoot) return; // no toast stack on this page: leave the banner
      el.classList.add('toast');
      var close = document.createElement('button');
      close.type = 'button';
      close.className = 'toast-close';
      close.setAttribute('aria-label', 'Dismiss notification');
      close.textContent = '×';
      close.addEventListener('click', function () { el.remove(); });
      el.appendChild(close);
      toastRoot.appendChild(el);
      setTimeout(function () {
        el.classList.add('hide');
        setTimeout(function () { el.remove(); }, 450);
      }, 6000);
    });

    /* ---- Admin video search + filters (client-side only) ----
       Inputs: #video-search, #filter-language, #filter-status.
       Cards: .video-card[data-lang][data-status][data-title].
       Only toggles card visibility; no form is submitted or changed. */
    var searchInput = document.getElementById('video-search');
    var langSelect = document.getElementById('filter-language');
    var statusSelect = document.getElementById('filter-status');
    var videoCount = document.getElementById('video-count');
    var filterEmpty = document.getElementById('video-filter-empty');
    var clearBtn = document.getElementById('video-filter-clear');
    if (searchInput || langSelect || statusSelect) {
      var cards = Array.prototype.slice.call(document.querySelectorAll('.video-card'));
      var total = cards.length;
      var applyVideoFilter = function () {
        var q = searchInput ? searchInput.value.trim().toLowerCase() : '';
        var lang = langSelect ? langSelect.value : 'all';
        var status = statusSelect ? statusSelect.value : 'all';
        var visible = 0;
        cards.forEach(function (card) {
          var title = card.getAttribute('data-title') || '';
          var okQ = q === '' || title.indexOf(q) !== -1;
          var okLang = lang === 'all' || (card.getAttribute('data-lang') || 'General') === lang;
          var okStatus = status === 'all' || (card.getAttribute('data-status') || '') === status;
          var show = okQ && okLang && okStatus;
          card.hidden = !show;
          if (show) visible += 1;
        });
        if (videoCount) {
          videoCount.textContent = total === 0
            ? 'No videos in this batch yet.'
            : (visible === total
              ? total + (total === 1 ? ' video' : ' videos')
              : 'Showing ' + visible + ' of ' + total + ' videos');
        }
        if (filterEmpty) filterEmpty.hidden = !(total > 0 && visible === 0);
      };
      if (searchInput) searchInput.addEventListener('input', applyVideoFilter);
      if (langSelect) langSelect.addEventListener('change', applyVideoFilter);
      if (statusSelect) statusSelect.addEventListener('change', applyVideoFilter);
      if (clearBtn) {
        clearBtn.addEventListener('click', function () {
          if (searchInput) searchInput.value = '';
          if (langSelect) langSelect.value = 'all';
          if (statusSelect) statusSelect.value = 'all';
          applyVideoFilter();
          if (searchInput) searchInput.focus();
        });
      }
    }

    /* ---- Admin student search (client-side only) ----
       Input: #student-search. Cards: .student-card[data-name]. */
    var studentSearch = document.getElementById('student-search');
    if (studentSearch) {
      var studentCards = Array.prototype.slice.call(document.querySelectorAll('.student-card'));
      var studentEmpty = document.getElementById('student-filter-empty');
      studentSearch.addEventListener('input', function () {
        var q = studentSearch.value.trim().toLowerCase();
        var visible = 0;
        studentCards.forEach(function (card) {
          var hay = card.getAttribute('data-name') || '';
          var show = q === '' || hay.indexOf(q) !== -1;
          card.hidden = !show;
          if (show) visible += 1;
        });
        if (studentEmpty) studentEmpty.hidden = visible !== 0;
      });
    }
  });
})();
