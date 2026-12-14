# Golden set

Sample documents with the result we expect. `php artisan bayanuk:eval` runs them through the real pipeline and reports accuracy per field. Run it before every prompt or model change.

All people and companies here are made up. **Never add a real contract.**

Each document is a PDF and a JSON file:

```json
{
    "file": "ar-contract-fixed-term.pdf",
    "document_type": "employment_contract",
    "language": "ar",
    "salary_mismatch": false,
    "terms": { "probation_days": 90, "employer_name": "الواحة للتجارة", "benefits.tickets": null }
}
```

- `terms`: only the listed keys are scored. `null` means the document does not state it, so it must be "not found".
- Text terms are right when the result contains the expected words. Numbers, dates and codes must be equal.
- A document that must be rejected has `"document_type": "other"` and no `terms`.

The Technical Plan (section 9) asks for 30 documents: 15 Arabic and 15 English, 5 of them scanned. There are 6 so far.
