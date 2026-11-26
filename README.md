# Solution

The Invoices module is in `src/Modules/Invoices`. [docs/DESIGN.md](docs/DESIGN.md), written
before the code, holds the decisions (ADRs), the API contract and the failure-mode matrix. The
original task is kept unchanged below, under [Task](#task-original-text).

## 1. Quick start

From a clean clone. `docker-compose.yml` builds from `vendor/laravel/sail`, so install the
dependencies with the `composer:2` image first:

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD":/app -w /app composer:2 \
  composer install --ignore-platform-reqs --no-scripts
./start.sh                                  # build and start the containers, install, migrate
docker compose exec app php artisan test    # tests, on in-memory SQLite
```

**Warning:** `start.sh` runs `php artisan migrate:fresh --seed`, which drops every table in
`database/database.sqlite` each time it runs.

The API is on `http://localhost` ([DESIGN.md §6](docs/DESIGN.md#6-api)). In PhpStorm,
[docs/api.http](docs/api.http) runs the full flow (create → view → send → delivered webhook →
view) and the main errors. Invoices come wrapped in `{"data": {...}}`. JSON errors are guaranteed
for `/api/*` routes, whatever the `Accept` header: `{"message": "...", "errors"?: {...}}` with `APP_DEBUG=false`, where
`errors` appears only when request validation fails; debug mode adds `exception`, `file`, `line`
and `trace`.

```bash
docker compose exec app vendor/bin/phpstan analyse      # PHPStan + Larastan, level max
docker compose exec app vendor/bin/phparkitect check    # architecture rules
docker compose exec app vendor/bin/pint --test          # code style
docker compose exec -e XDEBUG_MODE=coverage app php artisan test --coverage
```

A GitHub Actions workflow is included ([ci.yml](.github/workflows/ci.yml)): tests, PHPStan,
phparkitect and Pint on PHP 8.5. Coverage is a local check (the last command above).

## 2. Structure and boundaries

```
src/Modules/Invoices/
  Domain/          Invoice aggregate, value objects, StatusEnum transitions, repository interface
  Application/     CreateInvoice, GetInvoice, SendInvoice, ConfirmInvoiceDelivery, notifier port
  Infrastructure/  Eloquent repository, Notifications adapter, webhook listener, service provider
  Presentation/    controller, form request, JSON resource, routes
```

The Notifications module is crossed in three places, all in Infrastructure:

- **Outbound:** `NotificationFacadeInvoiceNotifier` implements our `InvoiceNotifierInterface` by
  calling `NotificationFacadeInterface::notify(NotifyData)`, with the invoice id as resource id.
- **Inbound:** `WebhookDeliveredListener` handles the public `WebhookDeliveredEvent` and calls
  `ConfirmInvoiceDelivery`. It runs synchronously.
- **Registration:** `InvoiceServiceProvider` registers that listener for `WebhookDeliveredEvent`.
  It is not deferred (see F11).

phparkitect enforces the layering as class dependencies (it does not check function calls):
- Domain depends only on itself and `ramsey/uuid`.
- Application depends only on Domain, `ramsey/uuid` and `psr/log`.
- Only Infrastructure touches Notifications, and only its `Api` namespace.
- Presentation never uses Infrastructure.

PHPStan runs at level max on the module and its tests.

## 3. Key decisions ([DESIGN.md §5](docs/DESIGN.md#5-decisions-adr-style-one-paragraph-each))

- **ADR-1** (superseded) Drafts first accepted zero values; after review every line must be positive, as the task requires.
- **ADR-2** Money is an integer in minor units (1 to 2,147,483,647); totals are computed, never stored.
- **ADR-3** Each status change is one compare-and-set `UPDATE … WHERE id = ? AND status = ?`,
  which prevents concurrent double sends.
- **ADR-4** `sending` is committed before the notifier is called, so an early webhook is accepted.
- **ADR-5** A notifier failure reverts the invoice to draft by compare-and-set and returns `502`.
  If delivery was confirmed meanwhile, the send returns `200` with the delivered invoice.
- **ADR-6** The webhook listener never throws for an unknown id, a repeated webhook or a draft.
- **ADR-7, ADR-8** Three Infrastructure classes know Notifications (the outbound adapter, the inbound
  listener and the service provider that registers it); Eloquent stays in Infrastructure.

## 4. Failure modes ([DESIGN.md §7](docs/DESIGN.md#7-failure-mode-matrix), with manual recovery)

| # | Scenario | Behaviour |
|---|---|---|
| F1 | Send without lines | `422`, stays draft, not notified |
| F2 | Zero or negative quantity or unit price | `422` on create, nothing stored |
| F3 | Send an invoice that is not a draft | `409`, not notified |
| F4 | Two concurrent sends | one notifies, the other gets `409` |
| F5 | Notifier throws | back to draft, error logged, `502` |
| F6 | Notifier throws after delivery was confirmed | stays `sent-to-client`, `200`, warning logged |
| F7–F9 | Webhook repeated / for another module's id / for a draft | `204`, nothing changes (a draft is logged as a warning) |
| F10 | Unknown or malformed id | `404` |
| F11 | Webhook is the first request a fresh application handles | the listener still runs |
| F12 | Notifier throws and the revert, or its verification, fails too | `502`; status unknown, check it before recovery; critical log |
| F13 | Process dies between committing `sending` and notifying | stays `sending`; recovered manually |
| F14 | Provider times out with an unknown outcome | handled as F5; a resend may email twice |

## 5. Testing strategy

- **Domain** (plain PHPUnit): every state transition, value limits, total overflow.
- **Application**: the use cases with an in-memory repository, a fake notifier and a recording
  logger. Races are deterministic: the repository can run another request's write just before
  its next compare-and-set.
- **Repository contract**: one abstract test runs against Eloquent and the in-memory double, so
  the double behaves like the database, including a lost race forced via `DB::table`.
- **HTTP and webhook**: every row of DESIGN.md §6 (including raw-JSON payloads and errors without
  an `Accept` header), F7–F9 through the real webhook, F11 in an application booted through the
  HTTP kernel, and one end-to-end create → send → webhook → view.

Not tested on purpose: real multi-process races, databases other than SQLite, a failing real
driver (a fake notifier stands in), and the wording of logs and emails. Line coverage of the
module is 100%.

Each bug below was introduced on purpose, the suite was run, and the file was restored:

| Deliberate bug | Caught by |
|---|---|
| `add()` without its transaction | the atomic-add test |
| `changeStatus()` as read-then-write | the single-statement test (the lost-race test still passes) |
| `notify()` before the compare-and-set | 7 tests, including the early-webhook and race tests |
| No compensation after a notifier failure | 6 tests, including F5, F6 and F12 |
| JSON error rule, or raw-JSON object check, removed | the plain-request error tests, or the `{}` tests |
| Provider made deferred | only F11; its first version, using `refreshApplication()`, stayed green |

## 6. Findings

- **Laravel tests cannot see a deferred provider.** The test harness boots through the console
  kernel, which loads every deferred provider; a real request uses the HTTP kernel, which does
  not. F11 therefore boots its application through the HTTP kernel.
- **`lockForUpdate()` is a no-op on SQLite.** `SQLiteGrammar::compileLock()` returns `''`, so a
  "locked" read-modify-write still races. The compare-and-set `UPDATE` works on every database.
- **The test suite wiped the dev database.** `phpunit.xml` set no `DB_*` variables, so
  `RefreshDatabase` ran `migrate:fresh` on `database/database.sqlite`. Tests now force
  `:memory:`, also through `<server>`, because Laravel reads `$_SERVER` before `$_ENV`.

## 7. What I would do in production

- A transactional outbox for the notify call, with retries and provider-side deduplication keyed
  by the invoice id. This closes F13 and F14 and the double email.
- A signed `POST` webhook (HMAC + timestamp), and an idempotency key on `POST /send`.
- A status history, a currency on money values, a correlation id across modules, and editing drafts.
- Update dependencies: `composer audit` (2026-11-26) reports 15 advisories in `laravel/framework`
  and its dependencies (one dev-only: `symfony/yaml`, via `laravel/sail`), none of them in
  packages added for this task.

## 8. How I used AI

I wrote the spec (DESIGN.md) and the agent rules (CLAUDE.md) first, then implemented with Claude
Code in small commits. I reviewed every diff together with its test and static-analysis output,
and made the open decisions myself. Every layer got deliberate mutation checks (§5), which is how
we found that the first F11 test could not catch a deferred provider. Two independent AI reviews
followed, from a fresh Claude Code session and from Codex; their findings were applied before submission.

---

# Task (original text)

## Invoice Structure:

The invoice should contain the following fields:
* **Invoice ID**: Auto-generated during creation.
* **Invoice Status**: Possible states include `draft,` `sending,` and `sent-to-client`.
* **Customer Name** 
* **Customer Email** 
* **Invoice Product Lines**, each with:
  * **Product Name**
  * **Quantity**: Integer, must be positive. 
  * **Unit Price**: Integer, must be positive.
  * **Total Unit Price**: Calculated as Quantity x Unit Price. 
* **Total Price**: Sum of all Total Unit Prices.

## Required Endpoints:

1. **View Invoice**: Retrieve invoice data in the format above.
2. **Create Invoice**: Initialize a new invoice.
3. **Send Invoice**: Handle the sending of an invoice.

## Functional Requirements:

### Invoice Criteria:

* An invoice can only be created in `draft` status. 
* An invoice can be created with empty product lines. 
* An invoice can only be sent if it is in `draft` status. 
* An invoice can only be marked as `sent-to-client` if its current status is `sending`. 
* To be sent, an invoice must contain product lines with both quantity and unit price as positive integers greater than **zero**.

### Invoice Sending Workflow:

* **Send an email notification** to the customer using the `NotificationFacade`. 
  * The email's subject and message may be hardcoded or customized as needed. 
  * Change the **Invoice Status** to `sending` when the invoice is sent.

### Delivery:

* Upon successful delivery by the Dummy notification provider:
  * The **Notification Module** triggers a `WebhookDeliveredEvent` via webhook.
  * The **Invoice Module** listens for and captures this event.
  * The **Invoice Status** is updated from `sending` to `sent-to-client`.
  * **Note**: This transition requires that the invoice is currently in the `sending` status.

## Technical Requirements:

* **Preferred Approach**: Domain-Driven Design (DDD) is preferred for this project. If you have experience with DDD, please feel free to apply this methodology. However, if you are more comfortable with another approach, you may choose an alternative structure.
* **Alternative Submission**: If you have a different, comparable project or task that showcases your skills, you may submit that instead of creating this task.
* **Tests**: Core invoice logic must be covered by tests. Choose the testing strategy that best demonstrates the correctness of your solution.
* **Documentation**: Candidates are encouraged to document their decisions and reasoning in comments or a README file, explaining why specific implementations or structures were chosen.

## Evaluation Criteria

We look at the overall shape of the solution, not a checklist. In particular:
* Architecture, separation of concerns, and clarity of module boundaries.
* Testing strategy — what you chose to test and why.
* How the send/deliver workflow behaves when things do not go as expected.

## Note on the Notification Module:

The Notification module included in this repository is a minimal, mock integration example. It is intentionally simple and should not be treated as a reference for DDD structure or for the expected invoice design.

## Setup Instructions:

* Start the project by running `./start.sh`.
* To access the container environment, use: `docker compose exec app bash`.
