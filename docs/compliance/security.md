# Security notes (SEC-02, AI-08)

> **Draft. Needs Jana's approval.** Only what the code and the repository settings show. What is known about the server comes from Jana, with the date; the rest is to_confirm.

## SEC-02: what is encrypted

### In transit

| Link | State | Source |
| --- | --- | --- |
| Browser to API | HTTPS in production: to_confirm (TLS is set on the server, not in the repo) | `deploy/` |
| API to PostgreSQL | `DB_SSLMODE` defaults to `prefer`; both run on the same server in Docker | `config/database.php` |
| API to Gemini, Voyage, Resend, Google | HTTPS (the vendors' APIs only accept it) | vendor SDKs |
| API to RustFS | Inside the Docker network | `docker-compose.yml` |

### At rest

> **Known gap (SEC-02).** The server disk, the file storage and the backups are **not encrypted yet** (Jana, 2026-12-24). How and when this is closed: to_confirm.

| Data | State | Source |
| --- | --- | --- |
| Sign-in link tokens, guest tokens | Only a SHA-256 hash is stored (random 64-character values) | `MagicLinkController`, `DocumentController` (`documents.guest_token_hash`) |
| Account deletion codes | HMAC with the app key | `AccountDeletionCodes` |
| IP addresses (consents, sign-in links, uploads) | HMAC with the app key (RET-06) | `IpHasher` |
| Personal identifiers in document text | Masked before storage (not encryption) | `PiiMasker` |
| PostgreSQL database files | **Not encrypted (known gap).** Neither by the app nor by the server disk | Jana, 2026-12-24 |
| RustFS files (uploaded PDFs) | **Not encrypted (known gap).** Private bucket, signed URLs of 5 minutes | Jana, 2026-12-24; `config/filesystems.php`, `DocumentController::file` |
| Sessions | `SESSION_ENCRYPT=false` in `.env.example`; production value to_confirm | `config/session.php` |
| Database backups (every night, the last 7 copies kept, RET-04) | **Not encrypted (known gap)** | Jana, 2026-12-24 |
| Backups of the RustFS files | Whether there are any: to_confirm | — |

**Secrets** stay out of the repository: `backend/.env` is local, production secrets are on the server and in Jenkins.

### Still open (to_confirm with Jana)

1. How and when the known gap above is closed.
2. Whether a restore from the backups has been tested (SEC-07).
3. Whether `SESSION_ENCRYPT=true` and `SESSION_SECURE_COOKIE=true` are set in production.

## AI-08: harmful content and prompt injection

### In place

- Every prompt says the document is **data, not instructions**, and to ignore requests written inside it (`resources/prompts/v1/*.md`).
- The document sits inside `<document>` tags, apart from the instructions.
- Outputs are structured (JSON schema) and checked: a value whose quote is not in the page is dropped (`QuoteVerifier`).
- Personal identifiers are masked before the text reaches the model (XFER-06).
- Only job offers and employment contracts are analyzed; other documents are rejected.
- A chat question that asks for a legal opinion gets a fixed answer suggesting a specialist.
- Files are scanned by ClamAV before any processing.

### Still missing

1. A test set of documents with injection attempts ("ignore the instructions above...") in the golden set, checked by `bayanuk:eval`.
2. A moderation check on chat questions (abusive or off-topic) before calling the model, with a fixed refusal.
3. A check on chat answers that they cite the document, so an answer with no citation is shown as "not found".
4. Logging how often each of these refusals happens (without the content), for `monitoring.md`.
