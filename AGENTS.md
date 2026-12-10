# AGENTS.md — SiroPHP application guide for coding agents

This is a SiroPHP API application (skeleton `sirosoft/api`, framework core
`sirosoft/core`, PHP >= 8.4.1). One runtime dependency: the core engine in
`vendor/sirosoft/core`. Everything else in this repo is application code you
own and may edit.

Read this file before changing code. It is the contract; the full reference
lives in `docs/` (start with `docs/guides/QUICKSTART.md`,
`docs/api/CLI.md`, `docs/conventions/responses.md`).

## Hard rules

- **Never edit `vendor/`** — including `vendor/sirosoft/core`. Framework
  fixes belong in the core repo, not in a generated app. If a core behavior
  looks wrong, work around it in `app/` and say so.
- **Never commit `.env`** or real secrets. `.env.example` documents every
  variable; copy it to `.env` for local runs.
- **PHPStan level max is the bar** (`phpstan.neon` already sets
  `level: max`, paths `app/ config/ database/ routes/ public/ tests/`).
  New code must add zero new errors. Do not grow `phpstan-baseline.neon`
  to silence errors in code you just wrote — fix the types instead.
- Every PHP file starts with `declare(strict_types=1);`. Classes are
  `final` unless designed for extension. Follow the existing layering
  (below) instead of inventing a parallel one.
- Verify before claiming done: run the test suite, PHPStan, and hit the
  changed endpoint (see "Verify your change").

## Layout

```
app/Controllers/    HTTP layer — parse request, validate, delegate, respond
app/Services/       Business logic (extends AbstractService/BaseService)
app/Repositories/   Data access (extends BaseRepository)
app/Models/         Active Record models (Siro\Core\Model): $table, $fillable, $casts, $hidden
app/Resources/      Response shaping (XxxResource::collection(...))
app/Middleware/     App middleware (auth, security headers)
app/Events|Listeners|Jobs|Mails|Exceptions|Support/
routes/api.php      API routes + middleware groups (auth, throttle, cors, json)
routes/web.php      Web/welcome routes
routes/schedule.php Scheduled tasks
config/             app, database, jwt, cors, cache, mail, mercure
database/migrations/  Timestamped migrations: YYYYMMDDHHMMSS_name.php
database/seeds/       Seeders (DatabaseSeeder orchestrates)
database/factories/   Test factories
tests/              unit/ feature/ integration/ cli/ edge_case/ + TestCase.php
docs/               Guides + API reference shipped with the app
public/index.php    Front controller; public/openapi.json is generated
siro                CLI entry point: php siro <command>
storage/            Logs, cache, SQLite DB (storage/app/database.sqlite)
```

Request flow: `routes/api.php` → middleware (`auth`, `throttle:N,1`,
`cors`, `json`) → Controller → Service → Repository → Model → Resource →
response envelope.

## Response envelope (do not break)

Every API response is:

```json
{ "success": true, "message": "Human-readable", "data": {}, "meta": {} }
```

Use the controller helpers (`$this->success(...)`, `$this->error($msg, $code)`,
`$this->paginated($items, $meta, $message)`) or `Siro\Core\Response::*`.
Never echo raw JSON from a controller. Contract: `docs/conventions/responses.md`.

## Commands that matter

```bash
php siro list                    # all CLI commands (105)
php siro serve                   # dev server (--port=8080 --host)
php siro route:list              # routes + middleware
php siro migrate                 # run pending migrations
php siro migrate:status --pending
php siro migrate:rollback --step=N
php siro migrate:fresh --seed    # drop all tables, re-migrate, seed (dev only)
php siro db:seed
php siro key:generate            # JWT secret (see traps)
php siro make:crud widgets       # controller+model+migration+routes+tests (--simple, --seed, --force)
php siro make:crud gadgets --seed
php siro make:model <name>       # also: make:controller, make:migration, make:test, make:observer
php siro make:auth               # JWT auth scaffolding (already installed in this skeleton)
php siro api:test GET /api/products        # alias: php siro t GET /api/products (auto-auth)
php siro api:why POST /api/orders          # trace why a request failed
composer test                    # phpunit --no-coverage
composer analyse                 # phpstan level max
composer check                   # phpstan + phpunit
```

## Adding a resource (the fast path)

1. `php siro make:crud widgets --seed` — generates controller, model,
   migration, routes, tests. Prefer this over hand-writing five files.
2. Edit the migration (`database/migrations/..._create_widgets_table.php`)
   for real columns, then `php siro migrate`.
3. Set `$fillable`/`$casts`/`$hidden` on the model. Mass assignment only
   accepts `$fillable` fields — a field missing there is silently dropped.
4. Add validation rules in the controller via `$this->validate([...])`
   using pipe rules, e.g. `'name' => 'required|min:1|max:255'`,
   `'price' => 'required|numeric|min:0'`, `'stock' => 'required|integer|min:0'`.
5. Shape output in `app/Resources/WidgetResource.php`; keep business rules
   in the Service, queries in the Repository.
6. Verify: `php siro t GET /api/widgets`, `composer check`.

## Auth

JWT auth ships installed: `POST /api/auth/register|login|refresh|logout`,
`GET /api/auth/me`, forgot/reset password, verify-email. Protected routes
use the `auth` middleware; `php siro api:test` auto-authenticates for local
checks. `make:auth` is a no-op when auth already exists (prints
`Auth already exists, skipped.`, exits 0) — that is expected, not an error.
Roles live in `app/Role.php`; controllers gate with `$this->requireAdmin($request)`.

## Validation is strict

The core validator rejects unknown/misspelled rule names by throwing instead
of ignoring them, and type rules (`integer`, `numeric`, `string`, `boolean`,
`array`, `image`, ...) are enforced, not coerced. If validation throws on a
rule you invented, the rule does not exist — check `docs/api/Validation.md`
and `docs/guides/VALIDATION.md` for the real rule list. Validation failures
return 422 with field errors in the standard envelope.

## Traps (learned the hard way)

- **`key:generate`**: the installer already generated `JWT_SECRET`.
  Re-running outside production prints `JWT_SECRET already exists, skipped.`
  and exits 0. On a manual `composer create-project` install you must run
  it once (after copying `.env.example` to `.env`) or auth fails.
- **Throttle defaults**: routes ship with `throttle:30,1` / `throttle:60,1`
  (requests per minute). Load tests and test suites that hammer an endpoint
  will get 429s — that is the limiter working, not a bug. Rate limiting
  needs Redis or `THROTTLE_FALLBACK=file` locally; outside
  local/testing a degraded limiter fails closed (503) rather than silently
  disabling abuse controls. Do not "fix" 429/503 by removing throttle
  middleware from production routes.
- **`APP_DEBUG=false` by default**, even locally (debug tracing slows
  requests several-fold). Set `APP_DEBUG=true` in `.env` only while
  debugging locally; never in production.
- **First registered user becomes admin** in a fresh DB. Tests that assume
  the first user is a plain user will see 200 where they expect 403 — use
  the `TestCase::registerUser()` helper, which forces the role.
- **Fresh checkout E2E**: run `php siro migrate` before the full suite;
  `UploadE2eTest` boots a real server against `storage/test.db` and fails
  with `no such table: users` on an unmigrated checkout. If it leaves an
  orphan `php -S` on port 8099, kill it by PID before re-running.
- **SQLite foreign keys** are not enforced just because
  `DB_FOREIGN_KEYS=ON` is in `.env.example` — verify enforcement before
  relying on FK cascades in tests. See `docs/KNOWN_ISSUES.md`.
- **Uploads**: `MAX_BODY_SIZE_MB` must be >= `UPLOAD_MAX_MB`, and PHP's
  `upload_max_filesize`/`post_max_size` must allow it too. After deploy,
  `php siro storage:link` exposes `public/storage`.
- **Migrations roll back by step count**, not by name:
  `migrate:rollback --step=N` reverts the last N batches.

## Verify your change

```bash
composer check                              # PHPStan max + full phpunit suite
php vendor/bin/phpunit --filter ProductTest # one test class while iterating
php siro t GET /api/products                # hit the endpoint (auto-auth)
php siro api:why POST /api/products         # if it failed, see why
php siro route:list                         # confirm the route + middleware exist
```

A change is done when: tests pass, PHPStan max reports no new errors, and
the affected endpoint returns the standard envelope with the expected
status. If you changed routes or responses, regenerate/inspect
`public/openapi.json` rather than hand-editing it.

## Where to look next

- `docs/guides/QUICKSTART.md`, `docs/guides/STARTER_TEMPLATE.md` — copy-run path
- `docs/api/CLI.md` — every CLI command
- `docs/guides/AUTHENTICATION.md`, `docs/guides/VALIDATION.md`,
  `docs/guides/DATABASE.md`, `docs/guides/TESTING.md`
- `docs/conventions/responses.md` — response contract
- `docs/KNOWN_ISSUES.md` — verified limitations of this version
- `llms.txt` — machine-readable index of these docs
- https://sirophp.com/docs — online documentation
