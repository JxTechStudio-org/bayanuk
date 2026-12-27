# Bayanuk Backend (بيانك)

Backend for **Bayanuk**, an AI review service for job offers and employment contracts. Built with Laravel.

## Tech Stack

- PHP 8.3+ (with the `redis` extension)
- Laravel 13+
- PostgreSQL 16+ with pgvector
- Redis (queues, cache, and sessions)
- RustFS (private S3-compatible file storage)
- ClamAV (antivirus file scanner)

## Ports Reference

| Service | Container Port | Host Port | Purpose |
| --- | --- | --- | --- |
| **API / Nginx** | 80 | `8000` (or proxy) | Backend API access |
| **PostgreSQL** | 5432 | `5466` | Database connection |
| **RustFS S3 API** | 9000 | `9000` | File storage API |
| **RustFS Console** | 9001 | `9010` | S3 storage dashboard |
| **Redis** | 6379 | `6379` | Cache & Queues |
| **ClamAV** | 3310 | `3310` | Antivirus scanner |

## Local Setup Instructions (Run with Docker)

Everything runs with Docker Compose from the repository root: API (PHP-FPM), queue worker (Horizon), scheduler, PostgreSQL + pgvector, Redis, RustFS, ClamAV. You only need Docker Desktop.

**Note:** Run all commands from the repository root directory where docker-compose.yml is located.

1. **Clone the repository and navigate to the root folder:**
```bash
   git clone https://github.com/JxTechStudio-org/bayanuk bayanuk
   cd bayanuk
```

2. **Configure environment variables:**
```bash
   cp backend/.env.example backend/.env
```
   Open `backend/.env` and ensure your database credentials and RustFS container endpoint are set correctly:
```env
   DB_CONNECTION=pgsql
   DB_HOST=postgres
   DB_PORT=5432
   FORWARD_DB_PORT=5466
   DB_DATABASE=bayanuk
   DB_USERNAME=postgres
   DB_PASSWORD=postgres

   REDIS_CLIENT=phpredis
   REDIS_HOST=redis
   REDIS_PORT=6379

   FILESYSTEM_DISK=s3
   AWS_ACCESS_KEY_ID=rustfsadmin
   AWS_SECRET_ACCESS_KEY=rustfsadmin
   AWS_DEFAULT_REGION=us-east-1
   AWS_BUCKET=bayanuk
   AWS_USE_PATH_STYLE_ENDPOINT=true
   AWS_ENDPOINT=http://rustfs:9000

   MAIL_MAILER=log
   RESEND_API_KEY=
   MAIL_SCHEME=null
   MAIL_HOST=127.0.0.1
   MAIL_PORT=2525
   MAIL_USERNAME=null
   MAIL_PASSWORD=null
   MAIL_FROM_ADDRESS="no-reply@bayanuk.test"
   MAIL_FROM_NAME="${APP_NAME}"

   CLAMAV_HOST=clamav
```
**Email Configuration:**
  - Local Development: Configured with MAIL_MAILER=log in .env.example so developers can run the app locally without needing a real email API key.

  - Production: Real mail credentials and API keys are injected securely via the Jenkins Pipeline variables at deployment time.

   **Gemini:** document analysis needs `GEMINI_API_KEY` (create one in Google AI Studio). Without it the app works, but every document ends as `failed` with `analysis_failed`. On a free key Google may use what is sent to improve its products, so use made-up contracts only. After changing the key, restart the worker: `docker compose --env-file backend/.env restart horizon`.

   Google sign-in and Voyage settings (`GOOGLE_*`, `VOYAGE_API_KEY`) can stay empty until those features are implemented.

3. **Start all Docker services (PostgreSQL, Redis, RustFS, ClamAV, API, Horizon, Scheduler):**
```bash
     docker compose --env-file backend/.env --profile local up -d --build
```
 You can check container statuses with:
```bash
     docker compose --env-file backend/.env --profile local ps
```
To stop all Docker services:
```bash
     docker compose --env-file backend/.env --profile local down
```
4. **Set up RustFS (S3-compatible storage):**
- Open the RustFS console in your browser at `http://localhost:9010` and log in with `rustfsadmin / rustfsadmin`.
- Create a bucket named `bayanuk` (it must match `AWS_BUCKET` in your .env).

5. **Generate application key:**
```bash
   docker compose --env-file backend/.env exec api php artisan key:generate
```

6. **Run migrations:**
```bash
   docker compose --env-file backend/.env exec api php artisan migrate
```
   *(This enables pgvector and creates all application tables, plus the Laravel sessions, cache, and jobs tables.)*

   To load development seed data instead, run:
   ```bash
   docker compose --env-file backend/.env exec api php artisan migrate --seed
   ```

7. **Install the Arabic word list (for PDF ligature repair):**
```bash
   docker compose --env-file backend/.env exec api php artisan wordlist:install "https://github.com/CAMeL-Lab/Camel_Arabic_Frequency_Lists/releases/download/v1.0/MSA_freq_lists.tsv.zip"
```
   *(Populates `storage/app/dictionary/arabic_wordlist.tsv` with 200,000 Arabic frequency words. See `resources/NOTICE-arabic-wordlist.md` for source and licensing).*

   This manual command is for local development only. Production images install the list at build time (see the `production` stage in the root `Dockerfile`), so nothing needs to be run on the server. The list itself is never committed to git (CC BY-SA 4.0).

   The list is optional. Ligature repair only runs on pages that show reversed lam-alif ligatures (`األول`, `اإلشعار`, `اآلخر`, `االلتزام`, `إال`, `خالل` or `هللا`). `ال`, `وال` and `فال` alone do not count, because they also appear in correct text (`تلتزم ال شركة`), and they are only turned into `لا`, `ولا` and `فلا` on a page with one of those markers. On those pages a short built-in list fixes the common words (`إلا`, `خلال`, `ولا`, `العلاوة`...) with or without the word list, and the word list repairs the rest. On other pages, a word that is in the list is never changed.

**Note:** The local environment includes an Nginx container via --profile local which automatically proxies HTTP requests to the PHP-FPM API container.

## Document Analysis

After the text is extracted, `ClassifyDocument` reads the first pages and rejects anything that is not a job offer or an employment contract. `AnalyzeDocument` then extracts the terms and writes the summary. A value whose quote is not in its page is saved as "not found".

Then two steps run in parallel, and the document becomes `ready` when both end, also when one of them fails:
- `DetectFindings`: the rules in `app/Services/Findings/FindingRules.php` (thresholds in `config/bayanuk.php`), then an AI check for clauses the rules did not find. All texts are in `lang/{ar,en}/findings.php`.
- `IndexChunks`: splits the pages into chunks and saves their `voyage-4` embeddings. It needs `VOYAGE_API_KEY`. Without it everything works except the chat (`chat_unavailable`).

The chat answers "not found" without calling Gemini when no chunk is similar enough to the question (`BAYANUK_CHAT_MIN_SIMILARITY`, 0.15). It is low because Arabic questions about an English contract score low (0.20) even when the answer is there. It was measured on two short contracts: check it again with longer ones before launch.

- Provider, model, prices and limits: `config/bayanuk.php`, `ai`. Every call goes through `app/Services/AI/AIService.php`, which checks the daily budget first.
- Prompts: `resources/prompts/{version}/`. To change one, copy the folder to a new version and set `prompt_version`, so old analyses keep pointing to the prompt that made them.
- `BAYANUK_VISION_FALLBACK_ENABLED` (off by default) sends pages Tesseract cannot read to Gemini as images. Personal identifiers cannot be masked in an image.

Measure accuracy on the golden set (`tests/Golden`) before every prompt or model change. It calls the real AI and uses the daily budget:
```bash
  docker compose --env-file backend/.env exec api php artisan bayanuk:eval --delay=15
```

## Cost, Limits and Performance

Every AI call writes a row in `usage_events` with its tokens, its cost and its `task` (`classify`, `extract`, `ocr`, `findings`, `embed`, `chat`). `analyses.cost_usd` holds the cost of one analysis and `chat_messages.cost_usd` the cost of one answer. See the cost per day and per task, and the average cost of an analysis and an answer:
```bash
  docker compose --env-file backend/.env exec api php artisan bayanuk:usage-report --days=7
```

Time one document through Horizon and the AI provider, from upload to result, with the cost of each task. It builds a made-up PDF (`--pages`, up to 30, and `--scanned` to send every page through OCR) and can time chat answers. It uses the daily budget, and Horizon must run the current code (`docker compose --env-file backend/.env restart horizon` after a change):
```bash
  docker compose --env-file backend/.env exec api php artisan bayanuk:benchmark --pages=10 --question="كم مدة فترة التجربة؟"
  docker compose --env-file backend/.env exec api php artisan bayanuk:benchmark --pages=30 --scanned
```

- Rate limit: `BAYANUK_API_RATE_LIMIT_PER_MINUTE` requests per minute (60) for each IP, each guest token and each user, then `429 too_many_requests`.
- Status polls (`GET /documents/{id}/status`) do not count toward that limit. They have their own: `BAYANUK_STATUS_RATE_LIMIT_PER_MINUTE` (60) for each document and requester, and five times that for one IP. The processing page polls every 2 seconds, 30 a minute for each open document.
- Scanned pages are read by Tesseract `BAYANUK_OCR_PARALLEL_PAGES` at a time (4). One page uses about one CPU core. 30 scanned pages take about 75 seconds locally.
- Every pipeline job has a timeout below `retry_after` (`config/queue.php`) and a number of tries. When the last try fails, the document ends as `failed`: it never stays in progress.
- Failed jobs stay 7 days in Horizon (`/horizon`). Outside local, only signed-in users whose email is in `BAYANUK_HORIZON_ADMIN_EMAILS` can open it.

## Privacy and Compliance

The rules come from `COMPLIANCE.md` (card #194). The record of what personal data is kept, why and for how long is `docs/compliance/data-map.yaml`: update it in the same PR as any change to a table, field, vendor or retention period.

- Before text is stored or sent to Gemini and Voyage, `PiiMasker` masks national IDs, iqama numbers, IBANs, phones, emails, the names of people after a label or title (`الطرف الثاني:`, `Employee Name:`, `السيد/`, `Mr.`) and home addresses. The employer's name is never masked: it is a term of the analysis.
- Signed-in users give and withdraw the optional consents (`ai_training`, `keep_documents`) with `PUT /api/v1/me/consents/{purpose}`. Each one is a row in `consents`, with the text version from `BAYANUK_CONSENT_TEXT_VERSION`.
- `GET /api/v1/me/export` returns a copy of the user's data in JSON. Exports, account deletions and consent withdrawals are logged in `data_subject_requests`.
- With the `keep_documents` consent, the user's documents have no `expires_at` (RET-03, `DocumentRetention`). Withdrawing it gives them the usual 30 days from that moment. `users.last_active_at` holds the last visit (`RecordUserActivity`, at most one write a day).
- `documents:warn-inactive` (every day at 09:00 Riyadh time) emails a user once, in their language (`users.locale`), 30 days before their kept documents are deleted, and saves `users.kept_documents_warned_at` (RET-03). `documents:purge-inactive` deletes nothing until 30 days after that email. A visit makes the email void. If Resend fails, only the user id and the exception class are logged, the documents stay, and the next day tries again.
- Guest documents claimed at sign-in get 30 days from the sign-in, or no expiry with the `keep_documents` consent (RET-01, `GuestDocumentClaimer`).
- Rights requests received by email are recorded with `requests:record`, checked with `requests:verify`, closed with `requests:close` and listed with their deadlines by `requests:open` (RGT-02). The steps are in `docs/compliance/rights-requests.md`.
- `DELETE /api/v1/me` needs the 6-digit code that `POST /api/v1/me/deletion-code` emails (RGT-03). Only an HMAC of the code is stored. It lasts 10 minutes and stops working after 5 wrong tries (`BAYANUK_DELETION_CODE_*`).
- Every deletion writes a row in `deletion_logs`: the category of data, when, how (`hard_delete` or `unlink`) and why, never the content (RET-05). Deleting an account is logged too, and its usage rows keep no `user_id`.
- `audit_logs` records who opened a file, exported, changed the account or consents, or deleted a document or an account, and when (SEC-04). It holds ids only, never content, and the database refuses any update of a row.
- IP addresses are stored as an HMAC with the app key (`IpHasher`, RET-06), never as plain SHA-256.
- A document rejected as `not_employment_document` is not kept (DATA-05): its file and everything read from it are deleted at once, its file name is blanked, and only the status row stays, for at most 24 hours, so the frontend can show the reason.

### Retention periods

`records:purge-expired` runs every day at 03:00 Riyadh time and deletes what is past its period. Documents have their own hourly job (`documents:purge-expired`), and kept documents a daily one (`documents:purge-inactive`). Every period is in `config/bayanuk.php` (`retention`) and `.env`:

| Data | Kept | Variable |
| --- | --- | --- |
| Guest documents | 24 hours | `BAYANUK_GUEST_RETENTION_HOURS` |
| Signed-in user documents | 30 days | `BAYANUK_USER_RETENTION_DAYS` |
| Documents kept with the `keep_documents` consent | Until the user deletes them, or 365 days without a visit | `BAYANUK_KEPT_DOCUMENTS_INACTIVE_DAYS` |
| Warning email before that deletion | Sent 30 days before | `BAYANUK_KEPT_DOCUMENTS_WARNING_DAYS` |
| Sign-in links and account deletion codes | 1 day after they expire | `BAYANUK_LOGIN_TOKEN_RETENTION_DAYS` |
| `usage_events` | 1 year | `BAYANUK_USAGE_EVENT_RETENTION_DAYS` |
| `deletion_logs` | 5 years | `BAYANUK_DELETION_LOG_RETENTION_YEARS` |
| `data_subject_requests` | 5 years | `BAYANUK_DATA_SUBJECT_REQUEST_RETENTION_YEARS` |
| `audit_logs` | 365 days | `BAYANUK_AUDIT_LOG_RETENTION_DAYS` |
| Rejected document (`not_employment_document`) | Content deleted at once; status row up to 24 hours | `BAYANUK_GUEST_RETENTION_HOURS` |

Feedback, consents and everything made from a document are deleted with the document or the account. The database is backed up every night and the last 7 copies are kept, so deleted data disappears from the backups after about a week (RET-04, Jana 2026-12-24). Backups of the uploaded files: to_confirm in `docs/compliance/data-map.yaml`. Change a period in the same PR as `data-map.yaml`.

The other compliance drafts are in `docs/compliance/`: `transfer-risk.md`, `dpia.md`, `model-card.md`, `security.md` and `monitoring.md`. How to answer a rights request is in `rights-requests.md`.

## Code Quality & Testing

The bayanuk_test database is created automatically when PostgreSQL initializes a new data volume. If it does not exist, create it manually:
```bash
  docker compose --env-file backend/.env exec postgres psql -U postgres -d postgres -c "CREATE DATABASE bayanuk_test;"
```

- **Run Tests (Pest):**
```bash
  docker compose --env-file backend/.env exec api vendor/bin/pest
```
- **Run Static Analysis (PHPStan Level 6):**
```bash
  docker compose --env-file backend/.env exec api vendor/bin/phpstan analyse
```
- **Run Code Style Fixer (Pint):**
```bash
  docker compose --env-file backend/.env exec api vendor/bin/pint
```