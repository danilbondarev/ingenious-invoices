# Invoices module — design

## 1. Scope

Implement the Invoices module (create / view / send, delivery confirmation) on top of the
provided Notifications module, which is treated as an external, stable contract.

## 2. Integration contract with Notifications (as found in the code)

| Direction | Contract | Notes |
|---|---|---|
| Invoices → Notifications | `Notifications\Api\NotificationFacadeInterface::notify(NotifyData)` | `NotifyData.resourceId` = invoice UUID. `DummyDriver` does nothing, never fails, never calls the webhook. |
| Notifications → Invoices | `Notifications\Api\Events\WebhookDeliveredEvent(resourceId)` | Dispatched synchronously by `NotificationService` when `GET /api/notification/hook/delivered/{uuid}` is called. |

Facts that drive the design:
- The event carries **only a UUID, no resource type**. Any module may use the same webhook,
  so Invoices will receive UUIDs that are not invoices.
- The webhook controller answers `204` for `delivered` with a well-formed UUID; an unknown
  action or a malformed UUID gets `404` before any event is dispatched. If our listener
  throws, the provider gets a `500`; whether and how it retries is provider-specific. **The
  listener must never throw on expected business situations.**
- The event is dispatched synchronously. A queued listener would require a worker that
  `docker-compose.yml` does not run, so the listener is **synchronous** by decision.
- Only `Modules\Notifications\Api\*` is public. Invoices must not import Notifications'
  `Application`, `Infrastructure` or `Presentation` namespaces. This is a convention, not
  something Notifications enforces (its own layers cross each other), so Invoices enforces it
  on its side (§3).

## 3. Module layout

```
src/Modules/Invoices/
  Domain/            pure PHP (ramsey/uuid allowed), no Illuminate, no other modules
    Enums/StatusEnum.php            (provided) + transition rules
    Models/Invoice.php              aggregate root
    ValueObjects/ProductLine.php    non-empty name, quantity, unitPrice, total()
    ValueObjects/Customer.php       non-empty name, valid email
    Exceptions/…                    InvalidStatusTransition, InvoiceCannotBeSent, InvalidProductLine,
                                    InvalidCustomer, InvoiceTotalOverflow
    Repositories/InvoiceRepositoryInterface.php
  Application/
    Ports/InvoiceNotifierInterface.php   what Invoices needs from "some notifier"
    Services/CreateInvoice.php           generates the invoice UUID
    Services/GetInvoice.php              the invoice or InvoiceNotFound (GET /invoices/{id})
    Services/SendInvoice.php
    Services/ConfirmInvoiceDelivery.php
    Exceptions/…                         InvoiceNotFound, ConcurrentInvoiceUpdate, InvoiceDeliveryFailed
  Infrastructure/
    Persistence/InvoiceModel.php, ProductLineModel.php   (Eloquent, internal only)
    Persistence/EloquentInvoiceRepository.php
    Notifications/NotificationFacadeInvoiceNotifier.php  ACL adapter → NotificationFacadeInterface
    Listeners/WebhookDeliveredListener.php               translator → ConfirmInvoiceDelivery
    Providers/InvoiceServiceProvider.php
  Presentation/
    Http/InvoiceController.php, Requests/CreateInvoiceRequest.php, Resources/InvoiceResource.php
    routes.php                      (required from routes/api.php, same convention as Notifications)
```

Dependency rules (enforced by `vendor/bin/phparkitect check`, rules in `phparkitect.php`;
they apply to `Modules\Invoices` only, since Notifications is not ours to change):
- `Domain` → nothing except `Ramsey\Uuid` and PHP core.
- `Application` → `Domain`, `Ramsey\Uuid` and `Psr\Log` only (the logger is needed for ADR-5).
- The boundary with Notifications has three crossings, all in `Infrastructure`.
  **Outbound:** `NotificationFacadeInvoiceNotifier`, the adapter behind
  `InvoiceNotifierInterface`, calls `NotificationFacadeInterface::notify(NotifyData)`.
  **Inbound:** `WebhookDeliveredListener` handles the public `WebhookDeliveredEvent`.
  **Registration:** `InvoiceServiceProvider` registers that listener for the event. No
  Invoices class references `Modules\Notifications\Application|Infrastructure|Presentation`.
- `Presentation` → `Application` (+ `Domain` read types); never `Infrastructure`.

Wiring: `InvoiceServiceProvider` registers `WebhookDeliveredListener` explicitly with
`Event::listen`, because Laravel's event discovery only scans `app/Listeners`. The provider
is **not** a `DeferrableProvider` (unlike Notifications'), otherwise the listener would not
be registered until something happened to resolve an Invoices binding.

## 4. State machine

```
draft ──send()──▶ sending ──delivered──▶ sent-to-client
  ▲                  │
  └──compensation────┘   (only when the notifier call fails)
```

| From \ To | draft | sending | sent-to-client |
|---|---|---|---|
| draft | – | ✅ if sendable | ❌ |
| sending | ✅ compensation only | – | ✅ |
| sent-to-client | ❌ | ❌ | idempotent no-op |

Sendable = at least one product line. Every line has a positive quantity and unit price by
construction: `ProductLine` rejects anything below 1, so a draft may have no lines but never an
incomplete one.

## 5. Decisions (ADR-style, one paragraph each)

**ADR-1 Draft is lenient, send is strict. Superseded.** Originally, quantity and unit price
could be 0 in a draft and positivity was checked only when sending, reading the README's
separate "to be sent" rule as permission for incomplete drafts. After review this was changed
to strict positive values at creation, because the task text requires every quantity and unit
price to be positive. A draft may still have no lines (§4). Tightening a rule like this on
existing data would need a data migration (rows breaking it could no longer be loaded); this
task has no pre-existing data.

**ADR-2 Money as integers, totals computed.** `unit_price` is an integer in minor units.
Line total and invoice total are derived in the domain, never stored, so they cannot drift.
Quantity and unit price are integers from 1 to 2,147,483,647 (the 32-bit `integer` column limit on
MySQL/Postgres), and an invoice whose total would exceed `PHP_INT_MAX` is rejected at
creation, so integer arithmetic never silently turns into `float`. The HTTP request repeats
the caps to return readable `422` messages.

**ADR-3 Atomic status transitions (compare-and-set), not `lockForUpdate`.** The project runs
on SQLite, where `SELECT … FOR UPDATE` is silently ignored. Every transition is persisted as
`UPDATE invoices SET status = :to WHERE id = :id AND status = :from`; 0 affected rows means
someone else won. This is correct on any database and prevents concurrent double sends.

**ADR-4 Commit `sending` before calling the notifier.** The status change is persisted first,
then `notify()` is called. A real provider may call the webhook before `notify()` returns;
the invoice is already `sending`, so the confirmation is accepted.

**ADR-5 Compensation on notifier failure.** If `notify()` throws, the invoice is moved back
`sending → draft` with a compare-and-set, the error is logged with the invoice id, and the API
returns `502`. Only `SendInvoice` moves an invoice from `sending` back to `draft`, so if that
compare-and-set loses, the webhook has already moved the invoice to `sent-to-client` (e.g. the
provider timed out but delivered): a warning is logged and the send is reported as successful
(`200` with the delivered invoice), because the API must not report failure for a delivered
invoice. If the compensation itself fails (e.g. the database is unavailable), or the re-read that
verifies a lost revert fails, the persisted status is unknown: a critical log records the errors
and says to check the status before recovery, and the API returns `502` for the original
notifier failure. Known trade-off: if the failure is ambiguous (the provider accepted the email
but the call timed out) and the webhook has not arrived yet, the invoice goes back to draft and a
retry emails the customer twice. The same trade-off covers a webhook that races the
compensation: one that read `sending` and then lost the compare-and-set logs "status changed
concurrently"; one that arrives after the revert finds a draft and is ignored with a warning
(F9). The outcome is the same: a delivered invoice stays draft until it is corrected by hand (§7).
Accepted for this scope. Production alternative:
transactional outbox + retries (see §8).

**ADR-6 Tolerant, idempotent listener.** Unknown UUID → ignored (debug log, it may belong to
another module). Already `sent-to-client` → no-op. `draft` → warning log, no change. The
listener never throws for these cases.

**ADR-7 Anti-corruption layer.** The Application layer depends on its own
`InvoiceNotifierInterface`; one Infrastructure adapter translates it to `NotifyData`. Invoices
touches Notifications in three places, all in Infrastructure: that outbound adapter, the inbound
`WebhookDeliveredListener`, and `InvoiceServiceProvider`, which registers the listener for
`WebhookDeliveredEvent`. Swapping the notification module touches those three.

**ADR-8 Eloquent stays in Infrastructure.** The aggregate is a plain PHP object; Eloquent
models are a persistence detail mapped by the repository. Chosen over Active-Record-as-domain
to keep invariants testable without a database.

## 6. API

| Method | Path | Success | Errors |
|---|---|---|---|
| POST | `/api/invoices` | `201` + invoice, `Location: /api/invoices/{id}` | `422` validation: `customer {name, email}` required; `product_lines`, if given, must be a JSON array of at most 100 lines (a missing field creates a draft with no lines; `null` or an object is a `422`); `status` may only be `draft` (invoices are only created in draft) |
| GET | `/api/invoices/{id}` | `200` + invoice | `404` |
| POST | `/api/invoices/{id}/send` | `202` + invoice (`sending`, delivery pending); `200` + invoice if delivery was already confirmed during the send (`sent-to-client`, ADR-4/F6) | `404`, `409` not in draft (`Invoice is not a draft (status: sending)`) / lost race, `422` not sendable, `502` notifier failed |

`{id}` must be a UUID (route pattern, same as Notifications); a malformed id is a `404`.

Errors: every `/api` error is JSON whatever the client's `Accept` header (`shouldRenderJsonWhen`
in `bootstrap/app.php`), and every `422` uses one envelope:
`{"message": string, "errors"?: {"<field>": [string, ...]}}`. `errors` is present only when the
request itself fails validation; a domain `422` (not sendable, total overflow) carries
`message` only. Other errors (`404`, `405`, `409`, `502`) carry `message`. This holds with
`APP_DEBUG=false`; debug mode adds `exception`, `file`, `line` and `trace` to errors rendered by
the framework (e.g. `404` for an unknown route, `405`, `500`).

Invoice representation, wrapped in `{"data": …}` (a Laravel API resource): `id, status,
customer {name, email}, product_lines [{name, quantity, unit_price, total_unit_price}],
total_price`.

## 7. Failure-mode matrix

| # | Scenario | Expected behaviour | Test |
|---|---|---|---|
| F1 | Send invoice with no lines | `422`, stays draft, notifier not called | Feature + Domain |
| F2 | Create with a zero or negative quantity / unit price | `422`, nothing stored | Domain (data provider) + Feature |
| F3 | Send invoice not in draft | `409`, unchanged, notifier not called | Feature |
| F4 | Two concurrent sends | exactly one wins; loser gets `409`; notifier called once | Repository CAS test + Application |
| F5 | Notifier throws | back to draft, `502`, error logged | Application + Feature |
| F6 | Notifier throws but webhook already confirmed | stays `sent-to-client`; `200` with the delivered invoice; warning logged | Application + Feature |
| F7 | Duplicate delivered webhook | `204`, stays `sent-to-client` | Feature |
| F8 | Webhook for unknown UUID | `204`, nothing changes, no exception | Feature |
| F9 | Webhook for draft invoice | `204`, stays draft, warning logged | Feature |
| F10 | Unknown invoice id on view / send | `404` | Feature |
| F11 | Webhook arrives in a fresh application where no Invoices service was resolved | listener still runs, invoice moves to `sent-to-client` | Feature: insert a `sending` invoice via `DB::table`, boot a fresh application through the HTTP kernel (as `public/index.php` does), `$this->restoreInMemoryDatabase()` (re-attach the `:memory:` PDO), send the delivered webhook through that kernel, assert `sent-to-client`. Not `refreshApplication()`: tests boot through the console kernel, which loads every deferred provider and would hide the bug. Must go red if `InvoiceServiceProvider` is deferred or the listener is not registered explicitly. |
| F12 | Notifier throws and the revert to draft (or the re-read that verifies a lost revert) fails too | `502` for the notifier error; the persisted status is unknown and must be checked before recovery; critical log with the errors | Application |
| F13 | Process dies after `sending` is committed, before or during `notify()` | invoice stays `sending`; the customer may or may not have been notified; nothing retries it | Not automated: manual recovery below |
| F14 | Provider times out and the outcome is unknown | treated as a failure (F5): back to draft, `502`. If the provider did deliver, its later webhook for the draft is ignored (F9) and a resend emails the customer twice | Application (the F5 and F9 paths) |

Manual recovery always starts with the provider's records for the invoice id (it is the
`NotifyData` resource id).

- **Invoice still `sending` (F13).** If the provider delivered it, replay the delivered webhook,
  which moves `sending → sent-to-client`; a replay only works while the invoice is still
  `sending`. If it did not, move the stale invoice back to draft with the same compare-and-set
  the application uses, then send again:

  ```php
  // docker compose exec app php artisan tinker
  $invoices = app(Modules\Invoices\Domain\Repositories\InvoiceRepositoryInterface::class);
  $invoice = $invoices->find(Ramsey\Uuid\Uuid::fromString('<invoice id>'));
  $invoice->revertToDraft();
  $invoices->changeStatus($invoice, Modules\Invoices\Domain\Enums\StatusEnum::Sending); // false: it changed meanwhile
  ```

- **Invoice already back in draft although the provider confirms delivery** (F14, or a webhook
  that lost the race to the compensation). A replayed webhook is ignored for a draft (F9), and the
  state machine has no `draft → sent-to-client` transition. After checking the provider's records,
  correct it by hand, deliberately outside the domain:

  ```php
  // docker compose exec app php artisan tinker
  DB::table('invoices')->where('id', '<invoice id>')->where('status', 'draft')
      ->update(['status' => 'sent-to-client', 'updated_at' => now()]); // 0: it changed meanwhile
  ```

The durable fix for both rows is a transactional outbox (the notify intent is committed together
with `sending` and retried by a worker) plus provider-side deduplication keyed by the invoice id,
so a retry cannot email the customer twice.

## 8. Out of scope / what I would do in production

- Editing drafts (adding product lines). Without it, a draft created with no lines can never
  be sent; this follows from the README allowing empty drafts.
- Transactional outbox for the notify call, retries with backoff, dead-letter handling, and
  provider-side deduplication keyed by the invoice id (F13, F14).
- Webhook as signed `POST` (HMAC + timestamp) instead of an unauthenticated `GET`.
- Idempotency key on `POST /send`.
- Status history / audit log; currency on money values; correlation id across modules.
- Postgres with row locks where compare-and-set is not enough.
