# Integration Contract: Frontend and Backend

How the Bayanuk frontend (`frontend/`) and backend (`backend/`) talk to each other. Both sides build against this document, so connecting them later is plug-in, not rework.

- **Owners:** Danah (backend) and Jumana (frontend).
- **Changes:** any change after approval is approved again before it is applied.
- **References:** Technical Plan v1.2 (sections 5, 6.5, 7, 8 and 11), Database Schema v1.2 (sections 3, 4 and 5), AI Stack Decision v2.0 (section 4.3), MVP Definition (section 5). The Technical Plan's API section (7) will be updated after this contract is approved.

All points are agreed by Danah and Jumana. The guest token, magic link, Google sign-in and question limit follow the decisions on the Integration Contract card.

Sections 13 and 14 were added later, for the result page and the chat. They are agreed by Danah and Jumana too.

Section 15 was added for the compliance card (#194): consents and the copy of the user's data. It needs Jana's approval before the frontend builds on it.

**Change on 2026-12-20 (compliance follow-up, RGT-03):** `DELETE /me` now needs a code sent to the user's email (`POST /me/deletion-code`). A `DELETE /me` without a code answers `422`. Three new error codes. See section 15, "Account deletion". Needs Jana's approval, and Bashayer updates the frontend and its mock.

**Change on 2026-12-20 (DATA-05):** a document rejected with `not_employment_document` loses its file and content at once. Its status still answers (`rejected`, `not_employment_document`) for up to 24 hours, then `404`/`410` like any expired document. In `GET /documents` its `original_filename` is `""`. See section 6, "Rejected documents".

**Change on 2026-12-20 (file URL):** `GET /documents/{id}/file` answers `404` `document_not_found` when the file no longer exists (a rejected document, or a file missing from storage), instead of a signed URL to a missing file. See section 9.

**Change on 2026-12-22 (Jana's decisions, RET-03 and RGT-01):** for Bashayer.
- `expires_at` of a document can be `null`: the user chose to keep their documents, so there is no expiry date to show. It affects `GET /documents` and `GET /documents/{id}`. See section 15, "Consents".
- `PATCH /me` accepts `name`, and its response now has `name`. See section 15, "Profile".
- `GET /me/export` has one more field, `account.last_active_at`.
- The text shown next to the `keep_documents` choice must say what it now does (see section 15).

**Change on 2026-12-23 (Jana's decisions, RET-03 and RET-01):** for Bashayer. No endpoint, status or error code changes.
- Guest documents claimed at sign-in now have `expires_at` 30 days after the sign-in, not 24 hours after the upload. See section 5.
- A user with kept documents gets one email 30 days before they are deleted for inactivity. Its button opens the frontend page `/sign-in`. See section 15, "Consents".
- `GET /me/export` has one more field, `account.kept_documents_warned_at` (a date or `null`).

## Checklist

Where each point of the Integration Contract card is covered.

| # | Point | Section |
| --- | --- | --- |
| 1 | Shared values | 3 |
| 2 | Who translates error messages | 4 |
| 3 | Error format and codes | 4 |
| 4 | Queue wait | 6 |
| 5 | Guest token | 5 |
| 6 | Magic link | 10 |
| 7 | Google sign-in | 11 |
| 8 | Documents list pagination | 7 |
| 9 | Duplicate upload | 6 |
| 10 | Sanctum cookies and local development | 2 |
| 11 | Status polling | 6 |
| 12 | Question limit | 8 |
| 13 | Signed file URLs | 9 |
| 14 | Frontend mock API | 12 |
| 15 | Consents, data export and account deletion | 15 |

## 1. Base URL

All endpoints are under `/api/v1`, as JSON over HTTPS (Technical Plan, section 7). IDs are UUIDs (Technical Plan, section 8).

## 2. Sanctum cookies and local development

Signed-in users use Sanctum SPA cookie sessions (Technical Plan, section 7).

1. Before the first request that changes data (for example, an upload), the frontend calls `GET /sanctum/csrf-cookie`.
2. Every request is sent with credentials (cookies included).
3. The frontend reads the `XSRF-TOKEN` cookie and sends its value in the `X-XSRF-TOKEN` header.
4. If a request returns `419` (`csrf_token_mismatch`), the frontend calls `GET /sanctum/csrf-cookie` again and repeats the request **once**.

**Local development:** the backend runs on `http://localhost:8000`. The frontend dev server (Vite) proxies `/api` and `/sanctum` to it, so both sides share the same origin and the cookies work.

**Production:** the domain setup is part of the deployment task.

## 3. Shared values

The exact strings, the same in `backend/app/Enums` and in the frontend.

| Value | Strings | Enum |
| --- | --- | --- |
| Document status | `uploaded`, `scanning`, `extracting`, `classifying`, `analyzing`, `indexing`, `ready`, `failed`, `rejected` | `DocumentStatus` |
| Document type | `job_offer`, `employment_contract`, `other` | `DocumentType` |
| Document language | `ar`, `en`, `mixed` | `DocumentLanguage` |
| Attention severity | `info`, `attention`, `high` | `FindingSeverity` |
| Attention category | `non_compete`, `long_notice`, `long_probation`, `penalties`, `salary_mismatch`, `missing_info`, `one_sided_change`, `working_time`, `other` | `FindingCategory` |
| Reason for `rejected` | `unsafe_file`, `too_many_pages`, `not_employment_document` | In `status_detail` (section 6) |
| Reason for `failed` | `file_unreadable`, `analysis_failed` | In `status_detail` (section 6) |
| Reason for a pause | `ai_budget_reached` | In `status_detail` (section 6) |
| Error codes | Section 4 | |

## 4. Error format and codes

Every error has the same shape (Technical Plan, section 7). The `code` is the same in both languages, and the `message` follows the interface language:

```json
{
  "error": {
    "code": "file_too_large",
    "message": "حجم الملف يتجاوز الحد المسموح به (10 ميجابايت)."
  }
}
```

```json
{
  "error": {
    "code": "file_too_large",
    "message": "The file is larger than the allowed limit (10 MB)."
  }
}
```

`code` is always lowercase words joined by `_`, and the frontend compares it as an exact string. `details` is used only by `validation_error` (see below).

### Who translates

- **Error `message`: the backend.** It returns a translated message that is safe to show to the user (Technical Plan, section 7).
- **Language:** the frontend sends the interface language in the `Accept-Language` header (`ar` or `en`), and the backend returns `message` in that language.
- **`status_detail`: the frontend.** The backend stores a code (section 6), and the frontend shows its own translated message for it.

### Codes

| Case | Status | Code | Notes |
| --- | --- | --- | --- |
| Wrong file type | 422 | `file_type_not_supported` | Returned by the upload |
| File larger than 10 MB | 422 | `file_too_large` | Returned by the upload |
| A field is missing or not valid | 422 | `validation_error` | `details` lists the messages of each field (example below) |
| Not signed in, on a request that needs sign-in | 401 | `unauthorized` | Missing or invalid session. The frontend sends the user to sign in |
| CSRF token expired | 419 | `csrf_token_mismatch` | The frontend refreshes the CSRF cookie and repeats the request once (section 2) |
| Guest token missing or not in the right format | 400 | `invalid_guest_token` | Section 5 |
| Document does not exist or is not the user's | 404 | `document_not_found` | The same code for both, so a document's existence is never revealed |
| Document deleted after the retention period | 410 | `document_expired` | Section 6 |
| Daily upload limit reached | 429 | `upload_limit_reached` | 2 a day for guests, 10 for signed-in users (section 6) |
| Question limit reached | 429 | `question_limit_reached` | 3 per document for guests, 20 for signed-in users |
| Chat is not available for the document | 409 | `chat_unavailable` | The document is not ready yet, or preparing it for chat failed (section 14) |
| Daily AI budget reached | 429 | `ai_budget_reached` | Returned by the upload and by the ask endpoint, until the budget resets (sections 6 and 8) |
| Too many sign-in link requests | 429 | `magic_link_limit_reached` | Section 10 |
| Too many requests (any other rate limit) | 429 | `too_many_requests` | Rate limits per IP, guest token and user (Technical Plan, section 8) |
| Sign-in link expired | 410 | `link_expired` | Section 10 |
| Sign-in link already used | 410 | `link_used` | Section 10 |
| Sign-in link token unknown or changed | 400 | `link_invalid` | Section 10 |
| Account deletion code wrong, or none requested | 400 | `deletion_code_invalid` | Section 15 |
| Account deletion code expired | 410 | `deletion_code_expired` | Section 15 |
| Too many wrong account deletion codes | 429 | `deletion_code_attempts_exceeded` | Section 15. The user requests a new code |
| Unexpected server error | 500 | `server_error` | `message` is general ("Internal server error") and never shows internal details. The frontend shows it with an option to try again |

`validation_error` example. `details` uses Laravel's format: each field with its list of messages.

```json
{
  "error": {
    "code": "validation_error",
    "message": "Please check the highlighted fields.",
    "details": { "email": ["Enter a valid email address."] }
  }
}
```

A rejected file (more than 30 pages, unsafe, or not an employment document) and failed processing are not upload errors. The document is created, then ends with `status = rejected` or `status = failed`, and the reason in `status_detail` (section 6; Technical Plan, section 5).

## 5. Guest token

Agreed on the Integration Contract card (October 12). It replaces the Technical Plan v1.2 wording ("random value created by the frontend") until section 7 is updated.

1. **The backend generates the token.** Before the first upload, if no token is stored, the frontend calls the guest endpoint, which returns a random token once. The backend stores only its SHA-256 hash (Database Schema, `documents.guest_token_hash`).
2. The frontend keeps the token in the browser (`localStorage`).
3. The frontend sends the guest token in the `X-Guest-Token` HTTP request header on every **document and question request**, while the user is **not signed in**. The token is sent only in this header, never in the request body or the URL.
4. After sign-in, the frontend sends the token once in the `X-Guest-Token` header, so the guest documents are claimed, then deletes it. A claimed document becomes a normal user document: `expires_at` is 30 days after the sign-in, or `null` with the `keep_documents` consent. One that already expired, or was rejected as `not_employment_document`, keeps its earlier expiry.
5. If the backend answers `invalid_guest_token`, the frontend deletes the token and starts as a new guest (asks the guest endpoint for a new one).
6. If the token is valid but the document is not the guest's, the backend answers `document_not_found` (404).

**Guest endpoint:**

```
POST /api/v1/guest-token
→ 201 { "token": "..." }
```

## 6. Upload and status polling

### Upload

`POST /api/v1/documents`, multipart form with one field, `file`. Answers `202`:

```json
{ "id": "0193...", "status": "uploaded" }
```

### Duplicate upload

A duplicate is the same file (same `sha256`) from the same owner: the user, or the guest token for a guest (Technical Plan, section 6.5; Database Schema, `documents (user_id, sha256)`).

| The existing document is | What happens | Response |
| --- | --- | --- |
| `ready` or still processing | Returned as it is. No new record, no new processing | `202 { "id": "<existing id>", "status": "<its status>" }` |
| `rejected` | Returned with its reason. The checks give the same result for the same file | `202 { "id": "<existing id>", "status": "rejected" }` |
| `failed`, under the retry limit | The **same document** is queued again: same `id`, `status` back to `uploaded`, `status_detail` back to `null` | `202 { "id": "<existing id>", "status": "uploaded" }` |
| `failed`, retry limit reached | The existing failure is returned. Nothing is queued | `202 { "id": "<existing id>", "status": "failed" }` |

- **Retryable:** every `failed` reason (`analysis_failed` and `file_unreadable`), because a failure can come from a temporary problem in an AI or OCR call.
- **Retry limit:** 2 per document. The pipeline already retries the analysis once by itself (Technical Plan, section 5, step 4).
- **Storage:** when an existing document is returned or queued again, the newly uploaded copy of the file is not stored.
- The frontend opens the document from the response the same way in every case.

### Daily upload limit

Guests: 2 uploads a day (per device and IP). Signed-in users: 10 a day (Technical Plan, section 6.5). Only a new, distinct document uses an upload. Returning an existing document or retrying a failed one does not.

### Rejected documents

A document rejected with `not_employment_document` is not kept (COMPLIANCE DATA-05): its file, pages and analysis are deleted as soon as it is rejected.

- `GET /documents/{id}/status` still answers `rejected` with `not_employment_document`, so the frontend shows the reason as before.
- `expires_at` becomes at most 24 hours from the rejection. After that the document is gone, like any expired one.
- In `GET /documents`, its `original_filename` is an empty string `""`. The frontend shows a generic label (for example "Rejected document").
- `GET /documents/{id}/file` answers `404` `document_not_found`, because the file no longer exists. The frontend does not offer to open a rejected document.
- Uploading the same file again within those 24 hours returns the same rejected document, without a new analysis (duplicate rule above). After that it is analyzed again.

### Status

`GET /api/v1/documents/{id}/status` answers:

```json
{ "id": "0193...", "status": "analyzing", "status_detail": null }
```

- The frontend asks every **2 seconds**.
- It stops when the status is `ready`, `failed` or `rejected`, or when the answer is `404` (`document_not_found`) or `410` (`document_expired`). It does not retry after a `410`, and shows a translated message.
- The backend decides when a document expires, from the retention policy (`expires_at`, or `null` when the user keeps their documents, section 15). This contract does not set a duration.

### What the user sees for each status

The MVP Definition (section 5, step 3) sets four progress stages. Each status maps to one of them, so the user sees 4 steps, not 9:

| Status | Meaning | What the user sees |
| --- | --- | --- |
| `uploaded` | Accepted, waiting for the first job | Stage 1 "Checking file", and under the stages: "Your document is in the queue and will start shortly." |
| `scanning` | Safety scan and page count | Stage 1 "Checking file" |
| `extracting` | Reading the text | Stage 2 "Reading document" |
| `classifying` | Checking the document type | Stage 3 "Finding key terms" |
| `analyzing` | Extracting the terms and summary | Stage 3 "Finding key terms" |
| `indexing` | Preparing chat | Stage 4 "Looking for points that need attention" |
| `ready` | Done | The result opens |
| `rejected` | Not supported | "This document is not supported", with the reason |
| `failed` | Could not be analyzed | "We could not analyze this file", with the reason |

The queue message shows only while the status is `uploaded`, never on a final state.

### Daily AI budget

The daily AI budget is $2, and every AI call checks it first (AI Stack v2.0, section 4.3). It resets at **00:00 Riyadh time (UTC+3)**, for both the pipeline and chat.

- **During processing:** the document **pauses**. It does not fail. `status` stays at the last stage reached, and `status_detail` is `ai_budget_reached`. Processing resumes the next day on its own, and `status_detail` goes back to `null`.
- **New upload while the budget is reached:** refused with `429 ai_budget_reached`. No document is created and no upload is used.
- **Frontend while paused:** the stages stay on screen with the pause message under them, and the status is checked every 60 seconds instead of 2. It goes back to 2 seconds when the pause ends.

```json
{ "id": "0193...", "status": "analyzing", "status_detail": "ai_budget_reached" }
```

### `status_detail`

`status_detail` holds a **code**, and the frontend shows a translated message for it. Processing stops at the first failure (Technical Plan, section 5), so there is one reason only. It is `null` while processing normally and when the document is `ready`.

| Status | Code | Meaning |
| --- | --- | --- |
| `rejected` | `unsafe_file` | The file failed the safety scan |
| `rejected` | `too_many_pages` | More than 30 pages |
| `rejected` | `not_employment_document` | Not a job offer or employment contract |
| `failed` | `file_unreadable` | The text could not be read |
| `failed` | `analysis_failed` | The analysis failed after its retry |
| Any processing status | `ai_budget_reached` | Paused until the daily AI budget resets |

## 7. Documents list pagination

`GET /api/v1/documents` returns the signed-in user's documents, paginated (Technical Plan, section 7). The format is Laravel's standard paginated resource:

```
GET /api/v1/documents?page=2
→ 200 {
    "data": [ ... ],
    "meta": { "current_page": 2, "last_page": 3, "per_page": 15, "total": 40 }
  }
```

The backend sets `per_page`. The frontend reads `current_page` and `last_page` only.

## 8. Question limit

Agreed on the Integration Contract card: the ask endpoint returns the number of questions left. **The frontend never calculates it.** When none are left, the backend answers `question_limit_reached`.

- `POST /api/v1/documents/{id}/chat` returns it with the answer.
- `GET /api/v1/documents/{id}/chat` returns it with the chat history (Technical Plan, section 7).

**Field name:** `remaining_questions`.

**Daily AI budget reached:** `POST /chat` answers `429 ai_budget_reached`, and no AI call is made. The question is not counted, so `remaining_questions` does not change. The frontend shows the message in the chat and keeps the question in the input.

```json
{
  "error": {
    "code": "ai_budget_reached",
    "message": "Daily AI usage limit reached. Please try again after the budget resets."
  }
}
```

## 9. Signed file URLs

Built in the document viewer task.

1. The viewer asks `GET /api/v1/documents/{id}/file`. The backend answers with a signed URL valid for 5 minutes (Technical Plan, sections 7 and 8).
2. The file is served from storage, never from the API domain (Technical Plan, section 8).
3. When the URL has expired, the viewer asks for a new one and reloads the file. The user sees no error.

**Response:**

```
GET /api/v1/documents/{id}/file
→ 200 { "url": "...", "expires_at": "2026-11-20T10:05:00Z" }
```

**Errors:** when the file no longer exists (a rejected document, whose file is deleted at once, or a file missing from storage), the backend answers `404` `document_not_found` instead of a URL to nothing. It is the same code as for a document that does not exist or is not the user's. The opening is not recorded in the audit log.

## 10. Magic link sign-in

Agreed on the Integration Contract card (October 12). Built in the sign-in task.

1. The email link opens a frontend page: `/auth/verify?token=...`.
2. That page sends the token to the backend verify endpoint with `POST`, never `GET`. Email scanners open links on their own and could use up the single-use token.
3. The backend sets the session cookie in the response.
4. If a guest token exists, the frontend sends it in the `X-Guest-Token` header of the same request, so the guest documents are claimed.
5. An expired, already-used or unknown link shows a clear message on the same page, with an option to request a new link.

**Endpoints** (Technical Plan, section 7):

```
POST /api/v1/auth/magic-link          { "email": "..." }
POST /api/v1/auth/magic-link/verify   { "token": "..." }
```

**Errors:**

| Endpoint | Case | Status | Code |
| --- | --- | --- | --- |
| `/auth/magic-link` | The email is missing or not valid | 422 | `validation_error` |
| `/auth/magic-link` | Too many link requests | 429 | `magic_link_limit_reached` |
| `/auth/magic-link/verify` | The link has expired | 410 | `link_expired` |
| `/auth/magic-link/verify` | The link was already used | 410 | `link_used` |
| `/auth/magic-link/verify` | The token is unknown or was changed | 400 | `link_invalid` |

## 11. Google sign-in

Agreed on the Integration Contract card (October 12). Built in the sign-in task.

1. The frontend saves the page the user is on, then calls the backend with `POST`, with the guest token in the `X-Guest-Token` header if one exists.
2. The backend saves the guest token with a random `state` value and returns the Google sign-in URL.
3. The frontend opens that URL as a full page.
4. Google returns to the backend callback (`/api/v1/auth/google/callback`). The backend checks `state`, signs the user in, claims the guest documents, sets the session cookie, and redirects to the frontend page `/auth/callback`.
5. On success, the frontend deletes the guest token, loads `/me`, and returns the user to the saved page.
6. On failure, the backend redirects with an error code, and the frontend shows a clear message with an option to try again.

The paths are from the Technical Plan (section 7). The redirect endpoint uses `POST` (Integration Contract card), not `GET`.

**Response and failure codes:**

```
POST /api/v1/auth/google/redirect
→ 200 { "url": "https://accounts.google.com/..." }

On failure, the backend redirects to:
/auth/callback?error=google_cancelled
/auth/callback?error=google_invalid_state
/auth/callback?error=google_sign_in_failed
```

## 12. Frontend mock API

In development, the frontend uses a mock API (MSW) until the backend is ready. It follows this document exactly: the same endpoints, values, `status_detail` codes, error shape and error codes. The mock is never part of the production build.

## 13. Result

Built in the Result Dashboard task. The endpoint and the shape are from the Technical Plan v1.3 (sections 7.2 and 7.7).

```
GET /api/v1/documents/{id}
→ 200 {
    "id": "0193...",
    "status": "ready",
    "document_type": "employment_contract",
    "language": "ar",
    "page_count": 12,
    "expires_at": "2026-11-20T10:00:00Z",
    "analysis": {
      "id": "0193...",
      "summary": "...",
      "summary_language": "ar",
      "terms": [
        { "key": "compensation.basic_salary", "value": 8000, "unit": "SAR", "found": true, "page": 3, "quote": "..." },
        { "key": "probation_days", "value": 90, "unit": "days", "found": true, "page": 2, "quote": "..." },
        { "key": "probation_extension_allowed", "value": "yes", "found": true, "page": 2, "quote": "..." },
        { "key": "notice.employer_days", "found": false }
      ],
      "findings": [
        { "category": "non_compete", "severity": "attention", "title": "...", "explanation": "...", "page": 9, "quote": "..." }
      ]
    }
  }
```

- A term that is not found has `"found": false` and no `value`, `unit`, `page` or `quote`. The frontend shows "not found".
- `unit` is, for example, `SAR`, `days`, `months` or `hours_per_week` (Database Schema, `extracted_terms.unit`).
- `findings` are sorted high severity first (Database Schema, `findings.sort_order`). `category` and `severity` are codes from section 3, and the frontend translates them. `title` is in the summary language (Database Schema, `findings.title`).

### Term names

The `key` of a term is its path in `analyses.result`, as in the example in the Database Schema (section 6). The fields are from the MVP Definition (section 6). The frontend shows its own translated label for each key.

| Group | Key | Value |
| --- | --- | --- |
| Document | `employer_name` | text |
| Document | `job_title` | text |
| Contract | `contract.type` | code: `fixed_term`, `indefinite`, `specific_task` or `other` |
| Contract | `contract.start_date` | text, `YYYY-MM-DD` |
| Contract | `contract.duration_months` | number |
| Contract | `contract.renewal` | text |
| Probation | `probation_days` | number |
| Probation | `probation_extension_allowed` | `yes` or `no` |
| Notice | `notice.employee_days` | number |
| Notice | `notice.employer_days` | number |
| Compensation | `compensation.basic_salary` | number |
| Compensation | `compensation.housing` | number |
| Compensation | `compensation.transportation` | number |
| Compensation | `compensation.other` | text |
| Compensation | `compensation.total_monthly` | number |
| Compensation | `compensation.pay_frequency` | code: `monthly`, `biweekly` (every two weeks), `weekly`, `daily` or `other` |
| Working time | `working_time.hours_per_week` | number |
| Working time | `working_time.working_days` | text |
| Working time | `working_time.overtime` | text |
| Leave | `annual_leave_days` | number |
| Leave | `other_leave` | text |
| Benefits | `benefits.medical_insurance` | `yes` or `no` |
| Benefits | `benefits.tickets` | `yes` or `no` |
| Benefits | `benefits.bonus` | `yes` or `no` |
| Benefits | `benefits.training` | `yes` or `no` |
| Benefits | `benefits.end_of_service` | `yes` or `no` |
| Restrictions | `non_compete.exists` | `yes` or `no` |
| Restrictions | `non_compete.duration_months` | number |
| Restrictions | `non_compete.scope` | text |
| Restrictions | `confidentiality` | `yes` or `no` |
| Restrictions | `exclusivity` | `yes` or `no` |
| Termination | `termination.conditions` | text |
| Termination | `termination.penalties` | text |
| Termination | `termination.training_repayment` | text |

The currency of the amounts is in `unit` (for example `SAR`), not a term of its own.

### Language of the values

- **Codes** (`contract.type` and `compensation.pay_frequency`): the same in both languages, and the frontend translates them. `other` means the document states another type or frequency, which the `quote` shows.
- **Text values**: in the language of their `quote`, not translated, so the user can check them against the document.
- **Summary and findings**: in the interface language at upload (`Accept-Language`), whatever the document language.

### Yes or no values

A field whose answer is yes or no has the text value `yes` or `no`, because `extracted_terms` has `value_text` and `value_number` only. The details (for example, medical insurance that covers the family) come from the `quote`. `no` means the document says so. When the document does not mention it, the term is not found.

### Feedback

From the Database Schema (`analysis_feedback`). `rating` is `1` (thumbs up) or `-1` (thumbs down). `field_key` (one of the term names above) and `comment` (up to 1000 characters) are optional.

```
POST /api/v1/analyses/{id}/feedback
{ "rating": 1 }
{ "rating": -1, "field_key": "notice.employer_days", "comment": "..." }
→ 201
```

It answers `201` with no body, because it creates a new rating. An analysis that does not exist or is not the user's answers `document_not_found` (404).

## 14. Chat

Built in the Attention Points, Ask Your Document & Viewer task. The question limit is in section 8.

### History

Each message has the columns of `chat_messages` (Database Schema). A citation is `{ page, quote }`, without `chunk_id`, which the frontend does not need. `answer_found` is `null` on the user's messages.

```
GET /api/v1/documents/{id}/chat
→ 200 {
    "messages": [
      { "role": "user", "content": "What is my notice period?", "citations": [], "answer_found": null, "created_at": "2026-11-01T09:00:00Z" },
      { "role": "assistant", "content": "...", "citations": [ { "page": 7, "quote": "..." } ], "answer_found": true, "created_at": "2026-11-01T09:00:04Z" }
    ],
    "remaining_questions": 2
  }
```

### Ask

```
POST /api/v1/documents/{id}/chat
{ "question": "Can I resign during probation?" }
→ 200 {
    "answer": "...",
    "citations": [ { "page": 2, "quote": "..." } ],
    "answer_found": true,
    "remaining_questions": 1
  }
```

When the answer is not in the document, `answer_found` is `false`, and the frontend shows a clear message (MVP Definition, section 8).

- `question` is required, up to 500 characters.
- `answer` is never empty. With `answer_found: false` it is a fixed text in the language of the question: not found, or, for a question that asks for a legal opinion, a suggestion to ask a specialist.
- Personal identifiers in a question (ID, IBAN, phone, email, the name of a person after a label or title, a home address) are masked, so the history can show `[PHONE]` or `[NAME]` in place of what the user typed. The employer's name is never masked.
- When preparing the document for chat failed, the result still works, and `POST /chat` answers `409 chat_unavailable`. `GET /chat` still answers `200`.
- A question that ends in an error is not counted.

## 15. Profile, consents, data export and account deletion

For signed-in users only. A guest gets `401 unauthorized`. COMPLIANCE.md rules CON-02, CON-03, CON-05, RGT-01, RGT-03 and RGT-04.

### Profile

The user corrects their name, and changes the language (COMPLIANCE RGT-01):

```
PATCH /api/v1/me
{ "name": "سارة العتيبي" }
→ 200 { "id": "0193...", "name": "سارة العتيبي", "locale": "ar", "keep_documents": false }
```

- Every field is optional: `name`, `locale` (`ar` or `en`) and `keep_documents`. Only the fields sent are changed.
- `name` has 1 to 120 characters. Spaces around it are removed. An empty name, only spaces, `null` or more than 120 characters answers `422 validation_error`, with `details.name`.
- `name` in the response, and in `GET /me`, is `null` for a user who signed in by email and never gave one.

### Consents

Two optional choices, each given and withdrawn on its own. Neither is given by default, and the frontend never shows one already ticked.

| `purpose` | Meaning |
| --- | --- |
| `ai_training` | The user's documents may be used to improve the AI. Not used in the MVP. |
| `keep_documents` | The user's documents are kept until the user deletes them, or until a year passes without opening the account (with a warning email 30 days before). |

```
GET /api/v1/me/consents
→ 200 {
    "consents": [
      { "purpose": "ai_training", "granted": false, "text_version": null, "granted_at": null, "withdrawn_at": null },
      { "purpose": "keep_documents", "granted": true, "text_version": "1.0", "granted_at": "2026-12-15T09:00:00+00:00", "withdrawn_at": null }
    ]
  }

PUT /api/v1/me/consents/{purpose}
{ "granted": true }
→ 200 { "purpose": "keep_documents", "granted": true, "text_version": "1.0", "granted_at": "...", "withdrawn_at": null }
```

- `granted: false` withdraws the consent at once, with the same call that gave it.
- `text_version` is the version of the consent text the user saw (`BAYANUK_CONSENT_TEXT_VERSION`). The frontend shows that text next to each choice.
- Giving a consent that is already given changes nothing.
- An unknown `purpose` answers `404`. A missing or non-boolean `granted` answers `422 validation_error`.
- `PATCH /me` with `keep_documents` still works, and records the same consent.
- Giving `keep_documents` removes the expiry of the user's documents, and of the ones uploaded later: `expires_at` is `null`. A document that already expired does not come back.
- Withdrawing it deletes nothing at once: `expires_at` becomes 30 days after the withdrawal. The frontend reads the documents again after either change.
- After a year without a visit, the kept documents are deleted and answer `404 document_not_found`. The account stays. The user gets one email 30 days before, with the date and a link to `/sign-in`. Any visit cancels the deletion, and nothing is deleted if the email could not be sent.

### Data export

```
GET /api/v1/me/export
→ 200 application/json, Content-Disposition: attachment; filename="bayanuk-data-2026-12-15.json"
```

One JSON file with `account`, `consents`, `documents` (with their pages, analyses, terms, findings, feedback and chat), `usage` and `requests`. The files themselves are downloaded from `GET /documents/{id}/file`. Each export is recorded as a request.

### Account deletion

Deleting an account needs a one-time code sent to the account's email, so only its owner can do it (COMPLIANCE RGT-03). Two steps:

```
POST /api/v1/me/deletion-code
→ 200 { "message": "A confirmation code was sent to your email.", "expires_at": "2026-12-20T10:10:00+00:00" }

DELETE /api/v1/me
{ "code": "483920" }
→ 204
```

- The code has 6 digits and is valid for 10 minutes, once. A new request replaces the previous code.
- Up to 3 codes per 15 minutes for one user, then `429 too_many_requests`.
- After 5 wrong codes the code stops working, even the right one: `429 deletion_code_attempts_exceeded`. The frontend offers to send a new code.

| Case | Status | Code |
| --- | --- | --- |
| `code` missing or not 6 characters | 422 | `validation_error` |
| Wrong code, or no code was requested | 400 | `deletion_code_invalid` |
| Code expired | 410 | `deletion_code_expired` |
| 5 wrong codes | 429 | `deletion_code_attempts_exceeded` |
| Too many code requests | 429 | `too_many_requests` |
| The email could not be sent | 500 | `server_error` |

On `204` the account, its documents and files are deleted and the session ends. The frontend clears its state and goes to the home page.
