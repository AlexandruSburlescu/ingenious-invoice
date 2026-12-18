# Decisions, step by step

The [README](../README.md) gives the summary. This file has the detail: what I decided at each step, why, and what the reviews of the tests found. Each step was built on its own branch and reviewed as a diff before merging into `main`.

## 1. Domain

- The `Invoice` aggregate holds every rule in the task. Value objects (`InvoiceId`, `CustomerName`, `CustomerEmail`, `Quantity`, `UnitPrice`) reject invalid values when they're created, so an invalid line can't exist.
- Quantity and unit price must be positive and fit the 32-bit database column.
- The status is a private enum limited to the three values in the task. It changes only through aggregate methods, which check every transition.
- Totals are computed, never stored. The total is computed once, and each addition is checked against `PHP_INT_MAX` before it happens.
- Loading an inconsistent invoice (for example one that isn't a draft but has no lines) fails loudly instead of being repaired quietly.
- Emails: international (unicode) addresses are accepted and stored as typed. The maximum is 254 octets per RFC 5321, counted in bytes rather than characters. The first version allowed 255; a test caught it.
- The nil UUID is rejected as an id, and ids are normalised to lowercase.

## 2. Use cases

- There is one handler class per use case: create, view, send, mark delivered, retry stuck sends.
- **Send** commits `sending` first and calls the notifier outside the transaction. A database lock is never held during an external call.
- **Webhook:** a duplicate, unknown, draft or malformed reference is logged and acknowledged, because retrying can't fix it. Only infrastructure failures throw, so the provider retries those.
- **Found in review:** a webhook with the nil UUID would have thrown, giving a 500 and endless provider retries. It's now acknowledged.

## 3. Storage

- Eloquent models are kept separate from the domain, and a repository maps between them.
- A `position` column keeps the lines in order, since UUID keys have no order. The provided migrations are untouched; mine are reversible.
- Lines are synced on save rather than deleted and reinserted: line ids stay stable and unchanged rows aren't rewritten. A save is all-or-nothing, also inside an outer transaction.
- SQLite has no row locks, so `FOR UPDATE` is proven through the MySQL and PostgreSQL query grammars. A mutation check confirms that removing the lock fails the test.
- Trade-off: a save costs about 2 queries per line. That's fine with the 100-line-per-invoice cap.

## 4. Wiring

- `InvoiceServiceProvider` is the module's single wiring point: ports to adapters (scoped bindings), the event listener, the console commands and the schedule.
- The notifier adapter is an anti-corruption layer: it is the only class that knows the Notifications module's `NotifyData`. Boundary tests check both directions.
- The webhook listener is synchronous, so the `204` is sent only after the status is committed. If the database is down, the webhook returns `500` and the provider retries; this is tested end to end.
- An end-to-end test replaces only the provided email driver with a spy. It proves the chain runs through the real `NotificationFacade` and that the driver gets the invoice id as the reference.
- The email body is plain text with amounts in minor units. Names are collapsed to one line, so a line break in a customer name can't forge an extra line such as a fake `Total:`.
- Fixed a PHP 8.5 deprecation in `config/database.php` (`Pdo\Mysql::ATTR_SSL_CA`).

## 5. Endpoints

- **Routes:** `POST /api/invoices` returns `201` with `Location`; `GET /api/invoices/{id}`; `POST /api/invoices/{id}/send`. Send is a `POST` action, not a `PATCH` of the status, because it has side effects, and clients can never set the status.
- **Validation** happens at the edge (field-level `422`s) and again in the domain. The email rule at the edge is the domain's own, so the two can never disagree. A client-sent id, status or total is ignored. The limit is 100 lines.
- **Validation traps found:**
  - Laravel's `integer` rule accepts `"5"`, `5.0` and `true`, so I added a strict check.
  - Without `integer`, `min:1` compares string length, so `-3` passed.
  - Malformed JSON returns a `422`, not a crash.
- **Big bug found in review:** without `Accept: application/json`, Laravel answered validation errors with a `302` redirect to `/`, and 404/405 with HTML. I fixed it app-wide for `/api/*`, with tests that failed before the fix.
- **Redirect audit:** the provided `public/.htaccess` redirected trailing slashes with a 301, which turns a `POST` into a `GET`. `/api/` is now excluded.

## 6a. Failure handling and idempotent send

- **Choice:** keep the invoice in `sending` and retry, rather than revert to `draft` and return `503`. Once the user says send, the system owns delivery. This also avoids the case where the customer has the email but the invoice shows `draft`.
- A provider failure returns `202`. The retry job runs every minute and re-sends 15 minutes after the last attempt, so a slow provider or webhook gets its full 15 minutes. The same timer covers a provider failure, a crash between commit and call, and a lost webhook.
- There are 5 attempts at most (a failed attempt still counts). After that the invoice goes back to `draft` with a critical log.
- Each retry is claimed under the row lock before sending, so overlapping runs can't double-send.
- Send is naturally idempotent: the first call returns `202`, and repeats return `200` with no email.
- The clock is a port backed by Carbon, so time rules are tested without sleeping. **Bug found:** a clock built on `new DateTimeImmutable()` ignored Laravel's test time. `ClockTest` now guards it.

## 6b. Idempotency-Key header

- I added an optional `Idempotency-Key` on both `POST`s, Stripe-style. Its main job is that a retried create never makes a second invoice.
- It lives in a small `Shared` module (middleware, store, table, prune command) that knows no other module.
- Status codes follow the IETF draft: a malformed key is `400`, a key still in progress is `409` with `Retry-After`, and the same key on a different request is `422`.
- `4xx` responses are stored and replayed; `5xx` responses aren't, so the client can retry. A unique `(scope, key)` index decides which request runs.
- Keys are scoped per method and path, expire after 24 hours and are pruned daily.
- JSON key order and whitespace don't make a request different, but `1` vs `1.0` vs `"1"` does. An empty body, `{}` and `[]` count as the same request.
- **Bug found:** MySQL's default collation is case-insensitive, so `abc` and `ABC` collided and could replay another client's response. Keys are now stored as SHA-256 hashes. This was proven on MySQL.

## 7. Everything together

- **Dependencies:** `composer update` within the existing constraints took `composer audit` from 83 advisories to 0, with no code changes.
- **MySQL 8.4:** the whole suite now also runs on MySQL. This found a migration that couldn't roll back, because MySQL reuses the index for the foreign key.
- **Tests now use in-memory SQLite.** Parallel mutation runs had corrupted the shared database file, and the corruption inflated the first score.
- **Local-only tools** (not committed):
  - Larastan at max level: 39 findings down to 0, including a real call to a method its interface doesn't have.
  - Coverage: 100%. It exposed an error mapping that could no longer be reached, which I removed.
  - Infection: 97%, and its honest run found real gaps:
    - one abandoned invoice stopped the rest of a retry run;
    - a stale idempotency takeover didn't refresh its lock;
    - an invoice deleted mid-run wasn't handled;
    - missing (rather than null) line fields weren't checked;
    - email length was counted in characters instead of octets.
- **A story test** walks one invoice through every feature, from an idempotent create to exactly one delivered email, on both databases.

### Running the local tools

```bash
composer require --dev larastan/larastan infection/infection   # then restore composer.json/lock
vendor/bin/phpstan analyse     # phpstan.neon: includes vendor/larastan/larastan/extension.neon, level max, src/Modules/Invoices + Shared
XDEBUG_MODE=coverage vendor/bin/infection --threads=max
```

Infection needs Xdebug or PCOV, and no `auto_prepend_file` in `php.ini` (Laravel Herd sets one on Windows).
