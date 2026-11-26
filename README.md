# Job dashboard

Personal dashboard for job posts collected from LinkedIn by the Feed Job Collector extension.
PHP + MySQL. Secrets live in `config.php` and `local-secrets.php` on the server only (never in Git).

- `api/ingest.php` – receives posts from the extension
- `lib/ai.php`, `lib/rules.php` – AI reading and Best/Close/Maybe fit rules
- `lib/profile.php` – target titles, experience and locations
- `cron/score.php` – scores new posts (run by cron)
- `setup.php` – one-time screen to set the dashboard password and AI key
