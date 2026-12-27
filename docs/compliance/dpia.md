# Data Protection Impact Assessment (DOC-02)

> **Draft. Needs Jana's approval.** Jana decided to write it in all cases. It must also be entered in the privacy impact assessment tool of the National Data Governance Platform once Bayanuk is registered (to_confirm).

## 1. Purpose and legal basis

Bayanuk reads a job offer or employment contract that the user uploads, shows its terms and the points that need attention, and answers questions about it. Basis: the contract with the user (CON-01). Optional uses rest on separate consents (`ai_training`, not used; `keep_documents`).

## 2. Data, sources and recipients

- **Data:** account (email, optional name, Google ID), the uploaded document and its text, the analysis, chat questions, consents, usage rows with hashed identifiers, logs. Full list: `data-map.yaml`.
- **Source:** the user. The document also holds data about other people (the employer's representative, sometimes witnesses).
- **Recipients:** Hostinger (hosting), Google Gemini and Voyage AI (masked text only), Resend (email), Google (sign-in). No disclosure to other parties (DIS-03).

## 3. Geographic scope

Users in the Kingdom. Data is hosted in Lithuania and processed by vendors in other countries (see `transfer-risk.md`).

## 4. Necessity and proportionality

- Names, IDs, IBANs, phones, emails and home addresses are masked before the text is stored or sent to an AI vendor (XFER-06). The employer's name is kept, because it is a term of the analysis.
- Documents are deleted after 24 hours (guests) or 30 days (users). With the `keep_documents` consent they stay until the user deletes them, or until a year without a visit, with a warning email 30 days before; nothing is deleted without that email (RET-03, Jana 2026-12-23). Guest documents moved to an account at sign-in are kept 30 days from the sign-in (RET-01, Jana 2026-12-23). Other records have their own periods (RET-01).
- No profiling, no automated decision about the person (AI-01 `limited`).

## 5. Impact and likelihood

| Risk | Impact | Likelihood | Safeguard |
| --- | --- | --- | --- |
| A contract (salary, employer) leaks | Financial, social | Low | Owner check on every document, private storage, signed URLs of 5 minutes, audit log (SEC-04) |
| Masking misses a name | Privacy | Medium | Tests with real Arabic and English samples; paid AI tiers with no training |
| The user relies on a wrong analysis | Financial | Medium | Quote check, "not found" when unsure, AI label (AI-03, AI-06), quality monitoring (`monitoring.md`) |
| Someone else deletes or exports an account | Privacy | Low | Session login; emailed code before deletion (RGT-03) |
| Prompt injection in a document | Wrong result | Low | Prompts treat the document as data (AI-08, `security.md`) |

## 6. Safeguards still open

Paid Gemini tier, Voyage opt-out, DPAs accepted, DGP registration: all to_confirm or before launch (`data-map.yaml`, `pre_launch_conditions`).

**Known gap (SEC-02):** the server disk, the file storage and the backups are not encrypted yet (Jana, 2026-12-24). How and when this is closed, and whether it changes the likelihoods in section 5: to_confirm.

**Backups (RET-04):** the database is backed up every night and the last 7 copies are kept, so deleted data disappears from the backups after about a week (Jana, 2026-12-24). Backups of the uploaded files: to_confirm.

## 7. Decision

To be signed by Jana: _not yet approved_.
