# LMS — Python & Java

> A modern, React-style learning management system for a beginner Python & Java course. No server, no database — it runs entirely in the browser and deploys free on GitHub Pages.

[![Live Demo](https://img.shields.io/badge/Live%20Demo-GitHub%20Pages-2563eb?style=for-the-badge&logo=github)](https://AchinthaBro.github.io/lms-php-infinityfree/)
[![React](https://img.shields.io/badge/React-18-61DAFB?style=for-the-badge&logo=react)](https://react.dev/)
[![GitHub Pages](https://img.shields.io/badge/Hosted%20on-GitHub%20Pages-222222?style=for-the-badge&logo=github)](https://pages.github.com/)
[![License: MIT](https://img.shields.io/badge/License-MIT-green?style=for-the-badge)](LICENSE)

**Live demo:** https://AchinthaBro.github.io/lms-php-infinityfree/

## ✨ Features

| Area | What works |
| --- | --- |
| 👩‍🎓 Student | Login, register, My Course, search, language filter, batch tabs |
| 🎬 Player | Sample video playback, playlist sidebar, Prev / Next, Mark complete |
| 📈 Progress | Per-batch progress ring, per-lesson completion, saved in the browser |
| 🛡️ Batch isolation | Students see only published lessons from batches they are enrolled in or granted |
| 🧑‍💼 Admin | Dashboard stats, create batches, add / edit / delete / publish videos, create students, enrol & grant batch access |
| 📱 Mobile-first | Responsive layout, tested at 360px phone width |

## 🚀 Try it — demo accounts

| Role | Email | Password | Sees |
| --- | --- | --- | --- |
| Admin | `admin@lms.local` | `admin123` | All batches, drafts, students |
| Student | `student@lms.local` | `student123` | Batch 01 only, published lessons |

You can also register a new student account and pick a batch on the login page.

## 📚 Course content

| Batch | Focus | Lessons | Status |
| --- | --- | --- | --- |
| Batch 01 | Python foundations | 6 | Published |
| Batch 02 | Java + Python | 6 | Published |
| Batch 03 | OOP & Files | 4 | Draft |

**13 published / 4 draft — 16 lessons in total.** Seeded lessons use public Google sample videos as placeholders; replace the playback URL with the real lesson recording in Admin → Videos.

## 🧰 Tech stack

- **React 18** (UMD + Babel, via CDN — no build step)
- **HTML / CSS / JavaScript** — one self-contained `index.html`
- **localStorage** — all data (batches, videos, students, progress) is saved only in the visitor's browser
- **GitHub Pages** — free static hosting

> No PHP, no MySQL, no server. That is why this version can run on GitHub Pages. The original PHP + MySQL version lives in the `php-app` history of this project and runs on InfinityFree instead.

## 📁 Project structure

```
.
├── index.html   # The whole app — React, CSS, seed data, all in one file
└── README.md    # This file
```

## 🛠️ Run it locally

```bash
# Any static server works, for example:
python3 -m http.server 8000
# then open http://localhost:8000
```

Or just open `index.html` in a browser (internet is needed for the React CDN and sample videos).

## 🌐 Deploy your own copy

1. Fork this repo.
2. Go to **Settings → Pages**.
3. Source: **Deploy from a branch**, Branch: **main**, Folder: **/ (root)**.
4. Your site will be live at `https://<your-username>.github.io/lms-php-infinityfree/`.

## 🔒 Notes & limits

- Data is **per-browser only** (localStorage). Admin changes on one phone do not appear on another phone — there is no shared database in this version.
- Use **Reset demo data** in Admin to restore the 16 seeded lessons.
- Sample videos are placeholders. This is not DRM — the player hides the source URL in the UI, but a determined user can still find a public sample URL.

## 🗺️ Roadmap

- [ ] Shared backend (Supabase) so admin changes reach every student
- [ ] Real lesson videos (YouTube / Vimeo / MP4)
- [ ] Certificates & quizzes
- [ ] Sinhala / English language switch

## 🤝 Contributing

Issues and pull requests are welcome. Keep the app to one file (`index.html`) so it stays deployable on GitHub Pages with no build step.

## 📄 License

MIT — see [LICENSE](LICENSE).
