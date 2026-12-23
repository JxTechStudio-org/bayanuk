# Quality monitoring after launch (AI-09)

> **Draft. Needs Jana's approval.** Owners are roles; Jana assigns the people.

## What we watch

| Signal | Where it comes from | Alert when | Owner |
| --- | --- | --- | --- |
| Thumbs down rate | `analysis_feedback.rating` | More than 20% of ratings in a week are -1 | Backend developer |
| Fields most often reported wrong | `analysis_feedback.field_key` | One field gets 5 or more reports in a week | Backend developer |
| Failed analyses | `documents.status = failed` | More than 5% of a day's documents | Backend developer |
| Wrongly rejected documents | Rejected documents the user reports | Any report | Backend developer |
| Chat "not found" rate | `chat_messages.answer_found` | More than 40% in a week | Backend developer |
| Golden set accuracy | `php artisan bayanuk:eval` | Lower than the last signed result (`model-card.md`) | Backend developer, before any prompt or model change |
| Cost per analysis | `php artisan bayanuk:usage-report` | Average cost up by 50% in a week | Jana |
| Daily budget reached | `ai_budget_reached` pauses | More than twice a week | Jana |

## Routine

- **Every week:** the backend developer reads 10 random analyses with their feedback (masked text only), and notes errors in a shared log.
- **Every month:** run `bayanuk:eval`, compare with the model card, and report to Jana.
- **On a model or provider change** (for example the move to the paid Gemini tier): run the evaluation before and after.

## Drift

A drop in golden set accuracy, or a jump in thumbs down after a provider update, is treated as drift: stop prompt changes, compare with the last good result, and decide with Jana whether to pin the model version.

## Not built yet

The alerts above are manual queries today. An automated weekly report (artisan command plus email to the owners) is a follow-up task: to_confirm with Jana.
