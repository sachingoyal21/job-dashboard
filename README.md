# Job dashboard

Multi-user job dashboard. Collects hiring posts (LinkedIn extension, AI web search, company career boards),
scores each against the user's resume, and drafts short application messages.
PHP + MySQL. Secrets and personal data live only on the server (`config.php`, `local-secrets.php`, `local-seed.php`).

- `api/ingest.php` – receives posts from the extension
- `api/onboard.php` + `assets/onboard.js` – first-time setup: reads the resume into details, saves each step, builds the starting company list
- `lib/ai.php` – resume match scoring, drafts, tailored resume points
- `lib/rules.php` – per-user hard rules and fit tags
- `lib/sources.php` – web job search and Greenhouse/Lever watchlists
- `cron/score.php` (every 10 min), `cron/daily.php` (daily web search)
