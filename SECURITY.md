# Security Policy

## Reporting a vulnerability

Please **do not open a public GitHub issue** for security problems.

Report privately through GitHub's **Security → Report a vulnerability**
(private vulnerability reporting) on this repository. If that is not
available, contact the repository owner through their GitHub profile and
ask for a private channel before sharing details.

Include what you found, the affected file or URL, steps to reproduce, and the
impact you expect. You should get an acknowledgement within a few working
days. Please give us reasonable time to fix the issue before disclosing it.

## How secrets are configured

No secrets live in this repository. Every credential is read from
**environment variables** at runtime (`config/env.php`):

| Where | How |
|---|---|
| Production (HostForge / Docker) | Set the variables in the platform's Environment Variables settings. Do **not** upload a `.env` file. |
| Local development (XAMPP) | Copy `.env.example` to `.env` and fill in values. `.env` is git-ignored. |

`config/database.php` and `config/email.php` are created from the committed
`*.example.php` files and only call `getenv()`; they contain no values.

Variables that must be set to strong, unique values in production:

- `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`
- `SMTP_USERNAME`, `SMTP_PASSWORD` (use an app password, not an account password)
- `API_SHARED_KEY` — shared key for `api/upload_document.php` and `api/search.php`.
  Generate with `php -r "echo bin2hex(random_bytes(32));"`
- `OCR_API_KEY`, `BERT_API_KEY` — set the same value on the PHP app and on
  the matching Python service so the services only accept the app's requests
- `S3_ACCESS_KEY`, `S3_SECRET_KEY` when object storage is used
- `SESSION_COOKIE_SECURE=1` when the site is served over HTTPS behind a proxy

If a secret is ever committed or exposed, **rotate it at the provider first**,
then remove it from the code. Deleting it from git does not make it safe.

## Demo accounts

`database/seed.php` is for local demos only and runs from the command line
(`php database/seed.php`). It generates random passwords that are printed once
and forces a password change at first sign-in. Never run it against a live
database. Test and seed scripts are excluded from the Docker image
(`.dockerignore`).

## Security checks

- `php bin/security_preflight.php` before deploying
- `python bin/audit_secrets.py` to scan for committed secrets
- `composer audit` and `pip-audit -r ocr_service/requirements.txt -r bert_service/requirements.txt`
  for vulnerable dependencies
