# Model card (AI-12)

> **Draft. Needs Jana's approval.** Results must be signed off after user acceptance testing, before production.

## Features and models

| Feature | Provider and model | Where it is set |
| --- | --- | --- |
| Classify, extract terms, find clauses, chat answers | Google Gemini, `gemini-3.8-flash` | `config/bayanuk.php` `ai.model` (`GEMINI_MODEL`) |
| Chat search | Voyage AI, `voyage-4` embeddings, 1024 dimensions | `ai.embedding_model` |
| Scanned pages | Tesseract on the server. Gemini vision stays **off for good** in production: it would send the whole page image, unmasked (Jana) | `ai.vision_fallback_enabled` |

Every call goes through `app/Services/AI/AIService.php`, which checks the daily budget first (`BudgetGuard`). Temperature 0.

## Prompts

Versioned in the repository: `backend/resources/prompts/v1/` (`classify.md`, `extract.md`, `clauses.md`, `answer.md`, `ocr.md`). The version in use is `ai.prompt_version` (`v1`). Each analysis stores the prompt version that made it. A change means a new folder (`v2`) and a new run of the evaluation.

## Known limits

- Only job offers and employment contracts; anything else is rejected.
- Personal identifiers are masked before the AI sees the text, so the model never returns them. Masking can miss a name written in an unusual way.
- A value whose quote is not in its page is saved as "not found".
- Arabic questions about an English contract score low in the chat search (0.20); the threshold was measured on two short contracts only (`backend/README.md`).
- The result is not legal advice (AI-06). Bayanuk takes no decision about the person (AI-01 `limited`).
- The golden set has 6 documents; the Technical Plan asks for 30 (15 Arabic, 15 English, 5 scanned).

## Evaluation results (`php artisan bayanuk:eval`)

**No accuracy measured yet.** The command was run once, on 2026-12-20, and the free Gemini tier stopped it (see the attempt below). The results are added here after the move to the paid Gemini tier (Jana, 2026-12-22), with the date, model, prompt version and accuracy of each field:

| Date | Model | Prompts | Documents | Accuracy |
| --- | --- | --- | --- | --- |
| After the move to paid Gemini | gemini-3.8-flash | v1 | 6 | Not measured yet |

**Attempt on 2026-12-20** (`php artisan bayanuk:eval --delay=30`, gemini-3.8-flash, prompts v1, free API key): all 6 documents stopped with `analysis_failed` / `ai_unavailable`. The cause in the log was `PrismRateLimitedException` (HTTP 429, the Gemini rate limit) on all 5 tries of each document. No accuracy was measured (the command reported 0% with 6 documents unfinished, cost $0), so it is not a result.

## Training

No user data is used to train any model (AI-10). See `data-map.yaml`, `ai_features`.
