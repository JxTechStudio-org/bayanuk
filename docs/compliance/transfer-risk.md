# Transfer risk assessment (XFER-05)

> **Draft. Needs Jana's approval.** Not legal advice. Based on the vendors' official pages read on 2026-12-20 (links in `data-map.yaml`, `vendors`). SDAIA's own risk assessment tool on the National Data Governance Platform must still be used once Bayanuk is registered (to_confirm).

## Why an assessment is needed

All personal data leaves the Kingdom: the server is in Lithuania, and the AI and email vendors process in other countries (XFER-01). The basis is the DPA of each vendor, accepted from the company account before launch (XFER-03 route b, XFER-07). No sensitive data is sent on purpose (XFER-04), but an uploaded contract may hold a salary, which counts as credit-like data in an `[AI]` feature: to_confirm with Jana.

Whether the vendors' EU standard contractual clauses meet SDAIA's SCC route is **to_confirm** (SDAIA's SCCs are their own text, "unmodified").

## Per vendor

| Vendor | What it receives | Where | Kept | Trains on it | Main risk | Mitigation | Residual risk |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Hostinger (VPS) | Everything we store | Lithuania (our choice) | 30 days after the service ends; backups not stated | Not stated for VPS data; DPA: no use beyond the service | Host staff or a breach reach the whole database | EU country, processor DPA with SCCs, masking before storage, hashed tokens | Medium: encryption at rest of disks and backups is to_confirm |
| Gemini API | Masked page text, masked questions | Not stated; logs "in any country" where Google has facilities | Free: not stated. Paid: abuse logs for a limited time; AI Studio logs up to 55 days | **Free: yes, humans may read it.** Paid: no | Training and human review on the free tier; unmasked text if masking misses a name | Paid tier before launch (Jana), masking (XFER-06), vision fallback off for good, logs off on the paid project (to_confirm) | Low after the paid tier; **high today**, so only made-up contracts until then |
| Voyage AI | Masked chunks, masked questions | Not stated; "may" be the US | Discarded at once after opt-out | **Yes by default**; opt-out needs a payment card | Training on what we send before the opt-out | Card and opt-out before launch (Jana); ask Voyage to delete earlier inputs | Low after the opt-out |
| Resend | Email address, sign-in link, deletion code | US | While the account is active; logs keep the request body | Not stated | Sign-in links and codes in Resend logs | Links last 15 minutes and codes 10, both single use | Low |
| Google sign-in | Name, email, Google ID (Google already holds them) | Not stated | Google's own periods | Not used for ads or non-security purposes | Google is a separate controller | Only the openid scopes; privacy policy URL in the OAuth client | Low |

## Open points (to_confirm)

- Encryption at rest of the Hostinger VPS disks and backups, and backup retention.
- Processing country of Gemini and Voyage AI, and the countries of their sub-processors.
- Whether the vendors' SCCs satisfy SDAIA's SCC route, or another route is needed.
- Whether a salary in a contract makes the transfer "sensitive" under XFER-04.
