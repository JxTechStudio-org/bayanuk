# Rights requests received by email (RGT-01 to RGT-04)

> Decided by Jana on 2026-12-22. For whoever reads info@jxtechstudio.com.

A signed-in user can do most of this alone in the app: see and export their data, correct their name, withdraw a consent, delete a document or the account. This page is for the requests that arrive by email.

Every request is answered within **30 days** of the day it arrived, free of charge. Nothing is done on anyone's data before the identity check in step 2.

The commands run in the API container (`docker compose ... exec api php artisan ...`).

## 1. Record it, the day it arrives

```bash
php artisan requests:record delete --email=person@example.com
```

- Types: `export` (a copy of the data), `access` (what is kept and why), `correct`, `delete`, `withdraw_consent`.
- `--email` is the address that wrote. It is only used to find the account, and is never stored. Without an account (a guest), the request is recorded with no user.
- If the email arrived earlier: `--received=2026-12-20`. The 30 days count from that day.
- The command prints the id of the request. Keep it in the email conversation: the table holds no address.

## 2. Check who is asking (RGT-03)

1. Write **a new message to the email of the account** (not a reply to an address that only looks like it), with the request id, and ask the person to confirm.
2. When the reply arrives from that same email:

```bash
php artisan requests:verify <id> person@example.com
```

The command compares the address with the email of the account and refuses any other. If the request had no account yet and the address has one, it is linked now. If it refuses, do not carry out the request.

## 3. Carry it out

The person who confirmed owns the email, so they can always sign in with a link sent to it. Ask them to do it in the app: export, name, consents, deletion. That keeps the logs (`audit_logs`, `deletion_logs`) complete. There is no command that does it for them. For `access`, answer from `data-map.yaml`.

**Backups** (RET-04, Jana 2026-12-24): the database is backed up every night and the last 7 copies are kept. When you confirm a deletion, say that the data is deleted from the live database now and disappears from the backups after about a week. Whether the uploaded files are backed up is to_confirm: ask Jana before saying anything about copies of the files.

**A guest** has no account to check, and nothing links an email to a guest upload. Answer that guest documents are deleted automatically after 24 hours, and close the request as not carried out. If the person signed in after the upload, the documents moved to their account and last 30 days from that sign-in (RET-01, Jana 2026-12-23): treat it as a request from a user.

**A reply to the warning email** (sent 30 days before the kept documents of an inactive user are deleted, RET-03, Jana 2026-12-23): to keep the documents, the person only has to sign in. An email reply does not stop the deletion.

## 4. Close it, the day it is answered

```bash
php artisan requests:close <id>
php artisan requests:close <id> --not-carried-out   # no account, or no reply to the check
```

A request that was not verified can only be closed with `--not-carried-out`. Its `verified_at` stays empty, which shows that nothing was done.

## Follow the deadlines

```bash
php artisan requests:open
```

Lists what is still open, the closest deadline first, with the days left or `OVERDUE`. Run it every week: nothing sends a reminder. The 30-day extension that the law allows with a reasoned notice (RGT-02) is not recorded by the system.

Requests are kept 5 years as proof (`data-map.yaml`, `data_subject_requests`).
