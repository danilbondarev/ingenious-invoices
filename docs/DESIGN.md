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
- The webhook controller always answers `204`. If our listener throws, the provider gets a
  `500` and (in a real system) would retry forever. **The listener must never throw on
  expected business situations.**
- The event is dispatched synchronously. A queued listener would require a worker that
  `docker-compose.yml` does not run, so the listener is **synchronous** by decision.
- Only `Modules\Notifications\Api\*` is public. Invoices must not import Notifications'
  `Application` or `Infrastructure` namespaces.

## 3. Module layout

```
src/Modules/Invoices/
  Domain/            pure PHP (ramsey/uuid allowed), no Illuminate, no other modules
    Enums/StatusEnum.php            (provided) + transition rules
    Models/Invoice.php              aggregate root
    ValueObjects/ProductLine.php    name, quantity, unitPrice, total()
    ValueObjects/Customer.php       name, email
    Exceptions/…                    InvalidStatusTransition, InvoiceCannotBeSent, InvalidProductLine
    Repositories/InvoiceRepositoryInterface.php
  Application/
    Ports/InvoiceNotifierInterface.php   what Invoices needs from "some notifier"
    Services/CreateInvoice.php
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

Dependency rules (enforced by an architecture test):
- `Domain` → nothing except `Ramsey\Uuid`.
- `Application` → `Domain` only.
- Only `Infrastructure` may reference `Modules\Notifications\Api\*`; nothing references
  `Modules\Notifications\Application|Infrastructure`.
- `Presentation` → `Application` (+ `Domain` read types).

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

Sendable = at least one product line, and every line has `quantity > 0` and `unitPrice > 0`.

## 5. Decisions (ADR-style, one paragraph each)

**ADR-1 Draft is lenient, send is strict.** Quantity and unit price are integers ≥ 0 at
creation (negative is always rejected); a draft may also have no lines. The README states a
separate "to be sent" rule requiring positive values, which only makes sense if drafts can
hold incomplete data. The strict check lives in `Invoice::markAsSending()`.

**ADR-2 Money as integers, totals computed.** `unit_price` is an integer in minor units.
Line total and invoice total are derived in the domain, never stored, so they cannot drift.

**ADR-3 Atomic status transitions (compare-and-set), not `lockForUpdate`.** The project runs
on SQLite, where `SELECT … FOR UPDATE` is silently ignored. Every transition is persisted as
`UPDATE invoices SET status = :to WHERE id = :id AND status = :from`; 0 affected rows means
someone else won. This is correct on any database and makes double-send impossible.

**ADR-4 Commit `sending` before calling the notifier.** The status change is persisted first,
then `notify()` is called. A real provider may call the webhook before `notify()` returns;
the invoice is already `sending`, so the confirmation is accepted.

**ADR-5 Compensation on notifier failure.** If `notify()` throws, the invoice is moved back
`sending → draft` with a compare-and-set, the error is logged with the invoice id, and the API
returns `502`. If the webhook already moved the invoice to `sent-to-client` (e.g. provider
timed out but delivered), the compare-and-set fails and the invoice correctly stays delivered.
Production alternative: transactional outbox + retries (see §8).

**ADR-6 Tolerant, idempotent listener.** Unknown UUID → ignored (debug log, it may belong to
another module). Already `sent-to-client` → no-op. `draft` → warning log, no change. The
listener never throws for these cases.

**ADR-7 Anti-corruption layer.** The Application layer depends on its own
`InvoiceNotifierInterface`; one Infrastructure adapter translates it to `NotifyData`. Swapping
the notification module touches one class.

**ADR-8 Eloquent stays in Infrastructure.** The aggregate is a plain PHP object; Eloquent
models are a persistence detail mapped by the repository. Chosen over Active-Record-as-domain
to keep invariants testable without a database.

## 6. API

| Method | Path | Success | Errors |
|---|---|---|---|
| POST | `/api/invoices` | `201` + invoice | `422` validation |
| GET | `/api/invoices/{id}` | `200` + invoice | `404` |
| POST | `/api/invoices/{id}/send` | `202` + invoice (`sending`) | `404`, `409` not in draft / lost race, `422` not sendable, `502` notifier failed |

Invoice representation: `id, status, customer {name, email}, product_lines [{name, quantity,
unit_price, total_unit_price}], total_price`.

## 7. Failure-mode matrix

| # | Scenario | Expected behaviour | Test |
|---|---|---|---|
| F1 | Send invoice with no lines | `422`, stays draft, notifier not called | Feature + Domain |
| F2 | Send with a zero quantity / price line | `422`, stays draft | Domain (data provider) |
| F3 | Send invoice not in draft | `409`, unchanged, notifier not called | Feature |
| F4 | Two concurrent sends | exactly one wins; loser gets `409`; notifier called once | Repository CAS test + Application |
| F5 | Notifier throws | back to draft, `502`, error logged | Application + Feature |
| F6 | Notifier throws but webhook already confirmed | stays `sent-to-client` | Application |
| F7 | Duplicate delivered webhook | `204`, stays `sent-to-client` | Feature |
| F8 | Webhook for unknown UUID | `204`, nothing changes, no exception | Feature |
| F9 | Webhook for draft invoice | `204`, stays draft, warning logged | Feature |
| F10 | Unknown invoice id on view / send | `404` | Feature |

## 8. Out of scope / what I would do in production

- Transactional outbox for the notify call, retries with backoff, dead-letter handling.
- Webhook as signed `POST` (HMAC + timestamp) instead of an unauthenticated `GET`.
- Idempotency key on `POST /send`.
- Status history / audit log; currency on money values; correlation id across modules.
- Postgres with row locks where compare-and-set is not enough.
