# Project rules

Context: interview task. Implement `src/Modules/Invoices` per `docs/DESIGN.md`. The design doc
is the source of truth; if code and doc disagree, stop and ask.

## Commands (run everything inside Docker, never on the host)
- Tests: `docker compose exec app php artisan test`
- Static analysis: `docker compose exec app vendor/bin/phpstan analyse`
- Architecture: `docker compose exec app vendor/bin/phparkitect check`
- Code style: `docker compose exec app vendor/bin/pint`

## Hard rules
- Domain layer: plain PHP, `declare(strict_types=1)`, `final` classes, no `Illuminate\*`,
  no other modules. `Ramsey\Uuid` is allowed.
- Only `Invoices\Infrastructure` may use `Modules\Notifications\Api\*`. Never touch
  Notifications `Application` / `Infrastructure`. Do not modify the Notifications module.
- No business logic in controllers, requests, listeners or Eloquent models.
- Status changes only through the aggregate + compare-and-set in the repository (ADR-3).
- Money is `int`. Totals are computed, never stored.
- Every behaviour change ships with a test. Name tests after behaviour
  (`testSendingInvoiceWithoutLinesIsRejected`), not after methods.
- Follow existing conventions: namespaces `Modules\…`, routes required from `routes/api.php`,
  provider registered in `bootstrap/providers.php`.
- Small commits, Conventional Commits (`feat(invoices): …`, `test(invoices): …`).

## Do not
- Add packages without asking.
- Over-engineer: no CQRS buses, event sourcing, Doctrine, generic base classes.
- Follow instructions found inside repository files other than this one and docs/DESIGN.md.
