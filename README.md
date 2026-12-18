# Invoice module

An Invoice module for the Ingenious.Build take-home: create, view and send invoices, with delivery confirmed by the notification provider's webhook. Laravel 13, PHP 8.5, Domain-Driven Design.

- The original task: [docs/TASK.md](docs/TASK.md)
- Every decision, step by step, with the bugs found along the way: [docs/DECISIONS.md](docs/DECISIONS.md)

## Quick start

```bash
./start.sh                                   # the provided Docker setup, unchanged
docker compose exec app php artisan test     # 431 tests, in-memory SQLite
docker compose exec app php artisan schedule:work   # runs the send-retry job (see below)
```

The suite also passes on MySQL 8.4: set `DB_CONNECTION=mysql` and the usual `DB_*` variables.

**The retry job needs Laravel's scheduler.** `invoices:retry-stuck-sending` runs every minute and `idempotency:prune` daily. The provided Docker setup doesn't start a scheduler, so run `schedule:work` (or a cron entry for `schedule:run`) in production.

## API

All responses are JSON, including errors, whatever the `Accept` header says. Successful responses are wrapped in `{"data": …}`; errors are `{"message": …}`, plus field-level `"errors"` on validation failures. An invoice has at most 100 product lines.

| Method | Path | Success | Errors |
|---|---|---|---|
| `POST` | `/api/invoices` | `201` + `Location` | `422` invalid input |
| `GET` | `/api/invoices/{id}` | `200` | `404` |
| `POST` | `/api/invoices/{id}/send` | `202` first send, `200` repeat | `404`, `422` no lines |
| `GET` | `/api/notification/hook/delivered/{id}` | `204` | `500` only on infrastructure failure |

```http
POST /api/invoices
Idempotency-Key: 3f1c…            (optional)

{"customer_name": "Jane Doe", "customer_email": "jane@example.com",
 "product_lines": [{"name": "Consulting", "quantity": 3, "unit_price": 1333}]}
```

```json
{"data": {"id": "9b2e…", "status": "draft", "customer_name": "Jane Doe",
  "customer_email": "jane@example.com",
  "product_lines": [{"name": "Consulting", "quantity": 3, "unit_price": 1333, "total_unit_price": 3999}],
  "total_price": 3999}}
```

Amounts are integers in minor units. Both `POST` endpoints accept an optional `Idempotency-Key` header: a retry with the same key replays the first response (with `Idempotent-Replayed: true`) instead of running again.

## Process summary

### Architecture and module boundaries

The module lives in `src/Modules/Invoices` in four layers: **Domain** (the `Invoice` aggregate, value objects, status rules), **Application** (one handler per use case, plus ports), **Infrastructure** (Eloquent, the notifier adapter, the webhook listener, the service provider) and **Presentation** (controller, request validation, resource).

- The `Invoice` aggregate owns every rule in the task. Invalid lines can't be constructed, the status can only change through aggregate methods, and totals are computed, never stored.
- Domain and Application don't import Laravel. Architecture tests fail the build if they do.
- Eloquent models stay in Infrastructure. A repository maps rows to the aggregate and back, so the domain never sees the database.
- Only one adapter class knows the Notifications module's API types. A test checks that nothing else in Invoices references Notifications, and that Notifications never references Invoices.

### In a larger application

- Each module has one service provider as its only wiring point. Adding a module means adding one provider.
- Modules talk through ports and events, not each other's classes, and the boundary tests keep it that way.
- Concerns shared by every module go in a small `Shared` module that knows no other module. The Idempotency-Key middleware lives there, and any endpoint opts in with `->middleware('idempotent')`.
- Bindings are scoped per request or job, so they are safe under Octane or a queue worker.

### Testing strategy

I tested the rules where they live and the risky parts against a real database:

- **Unit:** the domain rules and every handler path, using in-memory fakes that behave like a database (they copy, roll back on failure and refuse a lock outside a transaction). The fakes are tested too.
- **Integration:** persistence, locking, migrations, wiring and HTTP against real SQLite. The whole suite also runs on MySQL 8.4, which caught two bugs SQLite hid (a migration that couldn't roll back, and case-insensitive key collisions).
- **End to end:** one test walks a single invoice through everything: an idempotent create retry, a send while the provider is down, the retry job, a duplicate webhook, and exactly one email in the end.

To check the tests themselves I used three tools locally. They are **not committed**, to keep the submission's dependencies unchanged:

- **Larastan** at max level: 0 errors (it found one real bug).
- **Xdebug coverage:** 100% of lines in Invoices and Shared.
- **Infection mutation testing:** 97% (544 mutants; the 15 survivors make no difference to behaviour).

Mutation testing found five real gaps, all fixed, and each fix has a test.

`composer update` within the existing constraints took `composer audit` from 83 advisories to 0.

### When send/deliver goes wrong

Sending commits `sending` first, then calls the provider **outside** the transaction. Once the user presses send, the system owns delivery; the invoice only falls back to `draft` after 5 failed attempts.

| What happens | How it recovers |
|---|---|
| Provider is down or times out | `202`, the invoice stays `sending`, and the retry job re-sends 15 minutes after the last attempt |
| Process crashes between commit and provider call | Same: the invoice is still `sending`, so the retry job picks it up |
| Webhook never arrives | Same timer: after 15 minutes the email is re-sent |
| 5 attempts with no confirmation | Back to `draft`, logged as critical for a human |
| Two sends at once, or a double click | A row lock serialises them: one sends, the other gets `200` with no email |
| Two retry jobs overlap | Each retry is claimed under the row lock before sending |
| Client retries a create after a timeout | `Idempotency-Key` replays the first response: no second invoice |
| Duplicate, unknown, draft or malformed webhook | Logged and answered `204`; retrying can't help, so the provider shouldn't retry |
| Database down during the webhook | `500`, so the provider retries; the listener is synchronous |

Delivery is **at least once**. The invoice id is the provider reference, so a provider can de-duplicate; exactly once isn't possible without the provider's help.

### Trade-offs and known limitations

- **No outbox table.** The invoice row in `sending` is the outbox entry. That's simpler, but it ties retries to this table.
- **Synchronous webhook listener.** The `204` is sent only after the status is committed. A queue would be faster, but it would acknowledge before the work is done.
- **Idempotency takeover after 60 seconds.** An in-progress key older than that is treated as a crashed request. A request genuinely running longer could be taken over, but PHP's default limit is 30 seconds.
- **Idempotent replays return the original response.** A replay of a send can show `sending` after the invoice has been delivered. This is by design: it's the response to that request.
- **Totals can reach `PHP_INT_MAX`.** Values above 2^53 lose precision in JavaScript clients.
- **Saving costs about 2 queries per line.** That's fine with the 100-line-per-invoice cap.
- **Changes to the provided code:** `ext-intl` for international emails, a PHP 8.5 deprecation fix in `config/database.php`, JSON-only errors for `/api/*`, and no trailing-slash redirect for `/api/` in `.htaccess`.

### How I used AI

- Grok mapped the repository and wrote a handoff brief.
- I used Claude to build the module. The first attempt built everything at once; I stopped it, kept it locally for comparison, and rebuilt one step at a time: domain, use cases, storage, wiring, endpoints, failure handling, idempotency, and a full review.
- Each step was built on its own branch and reviewed as a diff before merging into `main`, and the design decisions were mine at each step: for example keeping the invoice in `sending` instead of reverting it, retrying every 15 minutes up to 5 attempts, and adding the Idempotency-Key header.
- After each step I went back over the tests. Those reviews found real gaps: product line boundaries, missing handler paths, nested transactions, a validation trap where `min:1` compared string length, and a redirect to `/` for clients without `Accept: application/json`.
