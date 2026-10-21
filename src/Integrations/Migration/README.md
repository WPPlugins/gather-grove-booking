# Booking → Migrate Integration (`src/Integrations/Migration/`)

This subsystem is Gather Grove Booking's implementation of the **Target** half of the migration contract documented in [`gather-grove-core/docs/migration-contract.md`](../../../../gather-grove-core/docs/migration-contract.md). When the `gather-grove-migrate` plugin runs a migration (from MindBody, Acuity, Mariana Tek, etc.), this code is what writes the imported records into Booking's existing tables and CPTs.

If `gather-grove-migrate` is **not** installed, this directory's code is inert — `Registrar::register()` returns at the `class_exists` gate before anything else loads.

---

## Files

```
src/Integrations/Migration/
├── BookingTarget.php                          # Thin orchestrator; routes by record_type
├── Registrar.php                              # plugins_loaded priority 25 deferred wiring
├── Writers/
│   ├── ClientWriter.php                       # → wp_users + gg_clients (via ClientService::get_or_create)
│   ├── InstructorWriter.php                   # → gg_instructor CPT (depends on client being migrated first)
│   ├── ClassTypeWriter.php                    # → gg_class CPT + meta + taxonomy
│   ├── LocationWriter.php                     # → gg_location CPT
│   ├── PackageWriter.php                      # → gg_package CPT + meta
│   ├── SessionWriter.php                      # → direct $wpdb->insert into gg_sessions
│   ├── BookingWriter.php                      # → direct $wpdb->insert into gg_bookings (+ gg_attendance)
│   └── PackagePurchaseWriter.php              # → direct $wpdb->insert into gg_client_packages
└── Support/
    ├── NotificationSilencer.php               # Detaches NotificationService + AutomationManager during runs
    └── MigrationStateGate.php                 # Static is_migration_active() flag for unrelated code to check
```

## Linking to existing packages (1.263.0)

A `package` record may carry `existing_id`: the id of a `ggrove_package` the
studio already set up (Migrate's CSV import asks via the
`gather_grove/migrate/existing_entities` filter, which `Registrar` answers).
`PackageWriter` then records the link in the migration log and creates
nothing, so `PackagePurchaseWriter` puts clients' remaining classes on the
real package. A missing or non-package id is ignored and the package is
created as before. `Registrar` also answers
`gather_grove/migrate/default_currency` with the studio's currency.

## Design

### One writer per record type

Each writer is a small final class with two methods: `plan( MigrationRecord, MigrationContext ): TargetPlan` and `commit( MigrationRecord, MigrationContext ): TargetResult`. The `BookingTarget` orchestrator does nothing but route by `record_type` to the right writer — no business logic of its own. This keeps each writer's blast radius narrow and unit-testable in isolation.

### Why bypass `BookingService::create_booking()`?

`BookingWriter` writes directly to `gg_bookings` with `$wpdb->insert()` instead of going through `BookingService::create_booking()`. Historical imports must:

- Skip capacity / overlap / waiver gates (over-capacity historical sessions exist; we're not creating new bookings)
- Skip the `SELECT … FOR UPDATE` transaction (no concurrent writes on imported rows)
- Skip the action hooks that fire `NotificationService` (we'd send 47,000 confirmation emails)

The `NotificationSilencer` provides belt-and-suspenders by detaching the listeners during the run, but bypassing the service in the first place means even hypothetical future hooks added inside `BookingService` don't fire for migrated rows.

### Why no `TransactionService::log()` for migrated revenue?

We *do* call `TransactionService::log()` for every migrated booking and package purchase — but with `type='migration'` and `amount=0`. This is a deliberate decision (locked at session kickoff):

- **What it gives us:** audit trail. Every migrated record has a corresponding `gg_transactions` row carrying `meta.source_platform` + `meta.source_id` + entity type, so an admin can answer "where did this row come from" by joining on the migration log.
- **What it doesn't give us:** revenue pollution. `TransactionService::get_revenue()` whitelists revenue-generating types (`purchase`, `membership`, `booking_payment`, `invoice_payment`, etc.) and `'migration'` is intentionally not on that list, so migrated rows don't contaminate financial reports.

If you ever want migrated revenue to appear in reports, add `'migration'` to the `get_revenue()` whitelist — that's the single switch.

### `amount_paid` is Path D

The normalized record schema (`migration-contract.md` §3.6) doesn't currently carry per-booking pricing. `BookingWriter` reads `$record->data['amount_paid_cents'] ?? 0` — today that's always 0 for every Source. When the contract is extended (proposed in this session's Step 10 addendum) to add an optional `amount_paid_cents` field, real amounts flow through with no `BookingWriter` change.

### The NotificationSilencer pattern

`NotificationSilencer` is the most important architectural piece of this subsystem. It's worth understanding before touching anything else.

**Problem:** `NotificationService` and `AutomationManager` each listen to many `gather_grove_*` action hooks (booking confirmed, booking cancelled, client created, etc.). Every migrated record write would re-fire those hooks. A 47,000-booking migration would send 47,000 confirmation emails. This single failure mode would torpedo the migration product.

**Solution:** On `gather_grove/migrate/run_started`, the Silencer iterates the global `$wp_filter` registry and finds every listener whose callable is `[obj, method]` where `obj === $notificationService` or `obj === $automationManager`. It snapshots the `(hook, priority, callable, accepted_args)` tuple, calls `remove_action()`, and persists the snapshot to a transient (for cross-process recovery via Action Scheduler workers). On `gather_grove/migrate/run_completed` (or `run_failed`), it walks the snapshot and `add_action()`s every listener back.

**Why instance identity, not method names?** Refactoring `NotificationService` to add a new `gather_grove_*` listener must not silently break silencing. Instance-identity discovery catches new listeners automatically — no maintenance.

**Crash recovery:** if a worker crashes between `run_started` and `run_completed`, the transient outlives the request. An `admin_init` listener checks the transient's `started_at` timestamp; if older than 1 hour, it force-restores the listeners. "Better a stray email from a stale run than permanently muted notifications."

## Lifecycle

```
Booking's Plugin::boot() runs on plugins_loaded priority 10
  └─ Plugin::register_hooks() calls $this->get(MigrationRegistrar::class)->register_hooks()
       └─ Registrar attaches add_action('plugins_loaded', ..., 25)

plugins_loaded priority 25 fires
  └─ Registrar::register() runs
       ├─ if (!class_exists('\\GatherGrove\\Migrate\\Plugin')) return;  // inert when Migrate absent
       ├─ Force-load Migrate's contract files (class_alias side effects)
       ├─ Instantiate BookingTarget via container with 8 Writers
       ├─ do_action('gather_grove/migrate/register_target', $target)
       ├─ NotificationSilencer::register_hooks()  // listens for run_started/completed/failed + admin_init
       └─ MigrationStateGate::register_hooks()    // listens for run_started/completed/failed

When a migration runs (Migrate plugin orchestrates):
  do_action('gather_grove/migrate/run_started', $migration_id, ...)
    ├─ NotificationSilencer::silence()  // detaches NotificationService + AutomationManager listeners
    └─ MigrationStateGate::mark_active()

  For each record:
    BookingTarget::plan() / commit() routes to the appropriate Writer
      └─ Writer reads MigrationContext, writes to Booking tables/CPTs, calls $context->record_commit()

  do_action('gather_grove/migrate/run_completed', $migration_id, $report)
    ├─ NotificationSilencer::restore()  // reattaches all detached listeners
    └─ MigrationStateGate::mark_inactive()
```

## Idempotency

Every `commit()` starts with `$context->previously_migrated($record)`. If the `(source_platform, record_type, source_id, target_id='booking')` tuple is already in `wp_gg_migrate_log`, the writer short-circuits to `STATUS_SKIPPED` with the existing entity id. Re-running a migration is always safe.

## Type hinting against the future namespace

Writers and `BookingTarget` use `use GatherGrove\Core\Migration\TargetInterface;` (etc.), NOT `use GatherGrove\Migrate\Contracts\TargetInterface;`. The Migrate plugin's `class_alias()` calls at the bottom of each contract file register the `Core\Migration\*` names at runtime. This means **when the contract types extract to `gather-grove-core` at the Booking 1.2 / Phase 2 extraction, no signature changes are needed in this Target.**

The `Registrar::register()` method force-loads each contract file via `class_exists()` before instantiating `BookingTarget`, ensuring the aliases are registered before PHP needs to resolve them.

## Testing

- **Unit tests** that don't require WordPress / database:
  - `tests/unit/Migration/BookingTargetTest.php` — routing
  - `tests/unit/Migration/Support/MigrationStateGateTest.php` — static state
- **Stubs** (skipped pending wp-phpunit harness):
  - `tests/unit/Migration/Writers/WriterPlanStubTest.php` — what writer `plan()` tests would cover
  - `tests/integration/Migration/NotificationSilencerTest.php` — silence/restore lifecycle

The stubs document the assertions a real wp-phpunit harness would exercise. See each stub's file header for the unblocking checklist.

## See also

- [`../../../../gather-grove-core/docs/migration-contract.md`](../../../../gather-grove-core/docs/migration-contract.md) — canonical contract spec
- [`../../../docs/booking-contract.md`](../../../docs/booking-contract.md) — Booking's public surface that the Writers consume
- [`../../../CLAUDE.md`](../../../CLAUDE.md) §"Migration Target" — operational rules + hook surface
