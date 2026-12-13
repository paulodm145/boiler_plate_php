# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this project is

`prb_admin_php` is a **boilerplate**, not a product: a hand-rolled PHP MVC core extracted from two sibling projects (`blog`, paulorb.dev, and `mydaily`, a multi-tenant daily-standup SaaS) that share the same deploy target: a server with PHP CLI, cron and a process supervisor (Supervisor or systemd) for queue workers, MySQL/MariaDB or PostgreSQL, and still no Composer and no Node build in production. (It started on FTP-only shared hosting; since 2026-12 the target requires CLI, cron and workers — see `docs/filas-e-agendamento.md`.) It ships a working `/admin` panel (login, user CRUD, settings) and a visual `/install` wizard, and exists so a new PHP-puro project can start from a proven core instead of re-deriving install flow, routing, auth and migrations from scratch. When this repo is copied to bootstrap a new project, update this file's "What this project is" section to describe *that* project — the rest (Architecture, Coding constraints, gotchas) stays valid as inherited documentation, the same way `mydaily`'s own CLAUDE.md credits `blog` as its boilerplate.

There is no product-specific domain logic here on purpose. `App\Controllers`/`App\Repositories` beyond `User`/`Setting` are meant to be added per-project; `App\Core` is the part meant to stay stable across projects unless you're deliberately improving the boilerplate itself.

## Commands

```bash
# Dev environment (PHP 8.2 + Apache + MySQL 8, Docker; PostgreSQL 16 optional via profile)
docker compose up -d --build       # build + start; first run lands on /install
docker compose logs -f app         # tail app logs
docker compose down                # stop, keep data
docker compose down -v             # stop, wipe DB volume

# Inside the app container
docker compose exec app php scripts/migrate.php      # run pending migrations (CLI, outside /install)
docker compose exec app php scripts/test_install.php # run the test suite (see below)
docker compose exec app php scripts/doctor.php       # CLI checks: pcntl/posix, DB version (SKIP LOCKED), tables, Postgres extensions
docker compose exec app php scripts/queue-restart.php # workers exit after the current job (run on every deploy)
docker compose exec app php scripts/schedule-list.php # scheduled tasks and their next run

# The `worker` (scripts/queue-work.php) and `scheduler` (scripts/schedule-work.php) services start with `docker compose up`.
# Production: Supervisor/systemd for the worker and one cron line for scripts/schedule-run.php (docs/filas-e-agendamento.md).

# No Docker
php -S localhost:8000 -t public public/dev-router.php
```

App runs at `localhost:8002`, MySQL at `localhost:3308` in this boilerplate — pick different host ports per project cloned from it, so more than one can run at once without a port clash (see how `blog`/8000/3306 and `mydaily`/8001/3307 already coexist).

### Tests

There's no Composer/PHPUnit — `scripts/test_install.php` is a self-contained runner (defines `it()`/`assertSame()`/etc., no external deps) that requires each file in `scripts/tests/`.

```bash
docker compose exec app php scripts/test_install.php
```

Two things to know before trusting a run:
- **Writable-permission tests** (`Requirements`, `EnvWriter`) need to run as a non-root user, or `chmod 0555` has no effect and those assertions pass vacuously: `docker compose exec --user www-data app php scripts/test_install.php`.
- **Postgres run:** with the `pgsql` profile up, run the whole suite against PostgreSQL with `docker compose exec -e TEST_DB_CONNECTION=pgsql -e TEST_DB_HOST=pgsql -e TEST_DB_PORT=5432 -e TEST_DB_USERNAME=user -e TEST_DB_PASSWORD=password --user www-data app php scripts/test_install.php`. Fixtures stay MySQL DDL; `fixtureExec()` + the test-only `mysqlToPgsql()` translate them. `docker/pgsql/init.sql` creates `app` and `app_test` only on a fresh volume; otherwise `docker compose exec pgsql psql -U user -d app -c 'CREATE DATABASE app_test'`.
- **DB-backed tests** (`Migrator`, `UserRepository`, etc.) run against `TEST_DB_DATABASE` (default `app_test`) — `testDatabase()` in `scripts/test_install.php` refuses to run against `app`/`db`/the configured `DB_DATABASE` as a safety check. Create the DB once and grant the app's MySQL user access to it (the default `user`/`password` account from `docker-compose.yml` only has privileges on `app` by default):
  ```bash
  docker compose exec db mysql -uroot -proot -e "CREATE DATABASE IF NOT EXISTS app_test; GRANT ALL PRIVILEGES ON app_test.* TO 'user'@'%'; FLUSH PRIVILEGES;"
  ```
- **S3 run:** `docker compose --profile s3 up -d`, then add `-e TEST_S3_ENDPOINT=http://minio:9000 -e TEST_S3_KEY=user -e TEST_S3_SECRET=password12345` to run `diskContract` against MinIO; without it those tests are skipped. Google Drive runs against an in-memory fake API (`scripts/tests/fakes/FakeDriveApi.php`).
- **Queue, cache, locks, scheduler and search have different SQL per database:** whoever touches `App\Lock`, `App\Cache`, `App\Queue`, `App\Scheduling` or `App\Search` (or their migrations 006–009) runs the suite on **both** MySQL and PostgreSQL before committing. Their tests build tables from the real migrations (`runMigrationFixture()`), not from translated MySQL DDL, and need two sessions at once (`testConnection()`). Driver contracts have reusable test cases in `scripts/tests/contracts/` — a new backend (Redis) must pass the same functions.
- **Never run the suite concurrently against the same `TEST_DB_DATABASE`.** Every fixture's `testDatabase()` call does `DROP TABLE IF EXISTS` + `CREATE TABLE` for whatever that test file needs — two `scripts/test_install.php` processes running at once race on the same schema and produce failures that look real but vanish on the next solo run. If a run reports failures, re-run once, alone, before trusting the result.

Controllers are thin HTTP glue over well-tested repositories and generally aren't unit-tested themselves — verify them end-to-end with `curl` (cookie jar for session state) against a running `docker compose` stack instead. There's no lint script configured; `php -l` per file is the practical syntax check (see the PHP 8.2 constraint below).

## Architecture

Hand-rolled MVC, zero third-party runtime dependencies, zero build step — deliberately: projects built on this deploy by copying files plus running `scripts/migrate.php`, with no Composer or Node in production. Everything under `App\` autoloads via a tiny PSR-4-ish autoloader (`App\Core\Autoloader`), not Composer.

**Exception:** `lib/PHPMailer/` (PHPMailer v7.1.1 — `Exception.php`, `PHPMailer.php`, `SMTP.php`) is vendored manually, not via Composer, not autoloaded by `App\Core\Autoloader` (its `PHPMailer\PHPMailer\*` namespace is outside the `App\` prefix the autoloader resolves — only `App\Mail\SmtpTransport` uses it, with an explicit `require_once` of the 3 files, PHPMailer's own documented no-Composer usage). This is a deliberate exception to "zero third-party dependencies," decided with the project owner: native `mail()` can't do authenticated SMTP relay, which the password-reset e-mail flow needs. Updating PHPMailer means re-downloading the 3 files by hand from a specific tag — there's no `composer update` here. The second vendored library is **FPDF 1.86** in `lib/fpdf/` (origin and SHA-256 in `lib/fpdf/README.md`), used only by `App\Helpers\Export\Pdf\PdfDocument`. `lib/` is denied to the web (`lib/.htaccess` + the root `.htaccess`).

**Request flow:** `public/index.php` is the single entry point (document root is `public/`, but the root `.htaccess`/`index.php` shim covers hosts that serve from the project root instead — it just `require`s `public/index.php`). It: registers `ErrorHandler` → loads `.env` (which also discards any config read before it) and configures `Logger` from `config/` → starts the session (**except for `/api/*`**, which never uses session or cookies) → sends `SecurityHeaders` → checks `App\Core\InstallState::isInstalled()` and hands off to `App\Core\InstallRoutes` if not → loads the DI registrations from `app/bindings.php` into `App\Core\Container` → builds an `App\Core\Router` with that container and registers every route by `require`-ing `routes.php` (a plain script at the project root that returns a `function (Router $router): void` — no route files/attributes beyond this single one, no auto-discovery) → dispatches. Controllers and middleware classes are created per request by the container, so they can ask for dependencies in the constructor (see "Configuration and dependency injection").

**Router methods:** `get`, `post`, `put`, `patch`, `delete`, `options`, `match([...])`, `any()` and `group($prefix, fn (Router $r) => ..., $middleware)` (nestable; group middleware runs before route middleware). `HEAD` is served by `GET`; a path that exists with another method answers **405 + `Allow`**; `OPTIONS` without its own route answers **204 + `Allow`**. HTML forms can ask for `PUT`/`PATCH`/`DELETE` with a hidden `_method` field (POST only).

**Layers:**
- `App\Controllers` — one class per feature area, HTTP-flow only: read the request through a `FormRequest`, call a Service, pick the response. See `AdminUserController` as the reference.
- `App\Http\Requests` — one `FormRequest` per form/endpoint (format rules only). See "Validation" below.
- `App\Services\<Area>\<Name>Service` — business rules, transactions (`Database::transaction()`, re-entrant), orchestration of repositories and e-mail. Return an `App\Services\ServiceResult` (`ok($data)` / `fail('snake_case_code', 'mensagem')`). Dependencies are optional constructor args (`?UserRepository $users = null`) so tests inject them (the container keeps the default unless the type is registered in `app/bindings.php`); the acting user comes in as a parameter (`delete($uuid, $actor)`).
- `App\Validation` — `Validator`, `ErrorBag`, `ValidationException` (usable outside HTTP too).
- `App\Mail` — `Mailable`, `Mailer`, `Message`, transports (`SmtpTransport`, `LogTransport`, `ArrayTransport`) and `SmtpConfig`. See "E-mail".
- `App\Storage` — `Disk`/`LocalDisk`, `StoragePath`, `StoredFile`, `MimeTypes`; plus `App\Services\Storage\UploadService` and `App\Http\FileResponse`. See "Files".
- `App\Repositories` — thin query wrappers around `App\Database\Database` (a PDO wrapper over MySQL or PostgreSQL: `fetch`/`fetchAll`/`execute`). Repositories return plain arrays and go through the table's `Model` (see "Models and queries" below): simple CRUD with the `QueryBuilder`, complex queries as plain SQL. Each repository extends `App\Repositories\Repository` and names its table's model (`protected string $model = User::class;`); the connection is the model's. The constructor takes `Database|string|null` (a `Database` instance or a connection name) as a one-off override, so tests can inject an isolated connection.
- `App\Core` — the framework-shaped pieces: `Router` (with a middleware pipeline, see below), `Auth`, `Csrf`, `Env`/`EnvWriter` (hand-rolled `.env` parser/writer), `Config` (`config/*.php` reader), `Container` (DI), `View` (plain `require` of a PHP template, no template engine), `Migrator`, `InstallState`, `Requirements`, `Logger`/`ErrorHandler` (see Errors & logging), `ErrorPage` (HTML or JSON depending on the request), `Icon`. Generic utilities don't belong here — they go to `App\Helpers`.
- `App\Core\Model` + `QueryBuilder` + `Relations\*` (`HasOne`, `HasMany`, `BelongsTo`, `BelongsToMany`) — a small active-record layer for **simple** queries; one model per table in `App\Models`. Rules in "Models and queries" below.
- `App\Http` — pieces that know about the HTTP request but not about business rules: `SecurityHeaders`, `FormRequest`, `ValidationResponder`, `Form`, `Flash`, `JsonResponse`, `ListQuery`.
- `App\Crud` — declarative, immutable definitions of basic CRUD screens, built in the Service and drawn by `app/Views/crud/*.php` (**ADR 0004**, guide `docs/crud.md`). Today: `App\Crud\Grid` (`Grid`, `Column`, `Filter`, `Action`, `GridExport`, `GridResponse`) — listing with sorting from `->sortable()` columns, search, allowlisted filters, actions by public id and CSV/XLSX/PDF export; reference: `UserService::grid()` + `AdminUserController::index()`. No HTML in definitions; every cell escaped by the views.
- `App\Helpers` — pure utilities: no request, no business rules, no state. See "Helpers: what already exists" below before writing text, date, number or input handling by hand.
- `App\Core\Middleware` — `MiddlewareInterface::handle(array $routeParams): ?string` (`null` = continue, a string = redirect to that Location, `Router::HALT` = response already sent, e.g. by `ErrorPage::forbidden()` — stop, don't redirect). `Router::get/post($path, $handler, $middleware = [])` takes an array of middleware — either a class name (created by the container, so it may have constructor dependencies) or an already-built instance for middleware that needs a parameter (follow `RequireRole::organizer()`-style static factories if you add one). `Router::resolve()` does the matching + runs the middleware chain with no side effects (no `header()`, no instantiating the controller) and returns a result array; `Router::dispatch()` acts on that result. This separation is what makes the middleware chain unit-testable — see `scripts/tests/router_middleware_test.php`. Only `/admin/*` routes use `RequireAuth::class` today; add more middlewares under `App\Core\Middleware` the same way (e.g. a `RequireRole` or a tenant resolver, if the project you're building on this needs one).
- `App\Views` — plain PHP templates. The install wizard uses the `ob_start()` → build `$content` → `require '.../layout.php'` pattern. Admin pages `require partials/shell-top.php` then `partials/shell-bottom.php` around inline markup — see any `app/Views/admin/*.php`. Public pages do the same with `partials/site-top.php`/`site-bottom.php`.
- **Admin sidebar:** declared in `app/menu.php` (same shape as `routes.php`: returns `function (Menu $menu): void`), never in `partials/sidebar.php`, which only renders `App\Http\Menu\Menu::admin()->build($uri)`. `$menu->item('Clientes', '/admin/clients', 'address-book')` with optional `->badge(fn () => $count)` (0/null hides), `->when(fn () => bool)` and `->activeOn('/admin/other')`; `$menu->section('Title', fn (Menu $m) => ...)->when(...)` (one level, hidden when empty). Declaration order is display order; the active item is the one with the longest path matching the URL on a segment boundary. Icons must exist in `App\Core\Icon` (checked when declared). Tests: `scripts/tests/menu_test.php`.

Who may do what:

| Layer | May | May not |
|---|---|---|
| Controller | read the request via a `FormRequest`, call a Service, choose the response (view, redirect, JSON), `Flash` | SQL, business rules, `new Database()`, private validation methods |
| FormRequest | **format** rules (`required`, `email`, `cpf`, `unique`...) and input normalization (`prepare()`/`transform()`) | business rules (who may, state, limits) |
| Service | business rules, transactions, orchestrate repositories and e-mail, return `ServiceResult` | superglobals, `header()`, `echo`, session |
| Repository | the table's Model: QueryBuilder for simple CRUD, plain SQL for complex | rules, session |
| View | display, escaping with `e()` | queries, rules |

**Install & migrations:** no seeded account anywhere in the code. The wizard offers MySQL or PostgreSQL and writes `DB_CONNECTION=mysql|pgsql`. First request when `.env` lacks `APP_INSTALLED=true` is captured entirely by `InstallRoutes`/`InstallController`, a 5-step wizard gated by `.env.install`'s `INSTALL_KEY` (session flags gate each step server-side) that: checks `Requirements`, writes `.env` via `EnvWriter`, runs `database/migrations/*.sql` one at a time through `Migrator` (polled from JS, each migration's result individually visible), and creates the first user. Post-launch schema changes ship as new numbered `database/migrations/NNN_*.sql` files; `AdminUpdateController` (`/admin/atualizar`, requires login) re-runs the same `Migrator::runNextPending()` polling loop from inside the app — kept as an alternative; the official deploy now runs `php scripts/migrate.php` followed by `php scripts/queue-restart.php`.

**CSRF:** every POST route outside the installer gets `VerifyCsrfToken::class` in its middleware list, and every `<form method="post">` includes `<?= \App\Core\Csrf::field() ?>` (enforced by `scripts/tests/csrf_forms_test.php`). `fetch` calls send the token in the `X-CSRF-Token` header (`Csrf::token()`; see `migrate-progress.js`). The installer routes have no CSRF on purpose — they're gated by the `INSTALL_KEY`.

**Errors & logging:** `ErrorHandler::register()` runs first in `public/index.php` (and in `scripts/migrate.php`): uncaught exceptions, PHP warnings and fatals go to `storage/logs/app-YYYY-MM-DD.log` (UTC date) through `Logger`, which redacts sensitive keys (`password`, `token`, `secret`, `csrf`, ...) at any depth and masks tokens in URL paths (`LogPath::mask()` → `:token`). The 500 page shows the request's `request_id` (same id as the log line); JSON requests get `{"error": "server_error", "request_id": "..."}`. Details only reach the screen with `APP_DEBUG=true`. Tune with `LOG_LEVEL` (`debug`…`critical`; default `debug` with `APP_DEBUG=true`, else `warning`) and `LOG_RETENTION_DAYS` (default 14).

**Security headers:** `SecurityHeaders::send()` adds a CSP without script rules (`object-src 'none'; base-uri 'self'; frame-ancestors 'self'; form-action 'self'`), `Permissions-Policy`, COOP and HSTS (HTTPS only); `X-Frame-Options`, `nosniff` and `Referrer-Policy` come from both `.htaccess` files so static files get them too. The root `.htaccess` also refuses `app/`, `config/`, `database/`, `scripts/`, `storage/`, `lib/`, `docs/`, `docker/`, `routes.php`, `schedule.php`, hidden files and `*.md|yml|yaml|sql|sh|lock|example|docker` for hosts that serve the project root.

**E-mail:** one class per e-mail type, Laravel-Mailable style, sent through `App\Mail\Mailer`:

```php
final class InvoiceMail extends Mailable
{
    public function __construct(private readonly array $invoice) {}
    public function subject(): string { return 'Sua fatura ' . $this->invoice['code']; }
    protected function view(): string { return 'invoice'; }                    // app/Views/emails/invoice.php
    protected function data(): array { return ['invoice' => $this->invoice]; }
    protected function attachments(): array { return [['content' => $pdf, 'name' => 'fatura.pdf', 'mime' => 'application/pdf']]; }
}

Mailer::send((new InvoiceMail($invoice))->to($client['email'], $client['name']));   // bool, never throws
```

- The template is rendered inside `app/Views/emails/_layout.php` (inline CSS, tables — e-mail clients ignore external CSS) and the plain-text part is generated from it (`Mailable::textFromHtml()`, links become `text (url)`) unless `text()` is overridden. Escape with `e()` in templates.
- `Message` validates addresses and strips `\r`/`\n` from subject and names (header injection).
- Transport: `MAIL_TRANSPORT=smtp|log` in `.env`; empty = `smtp` if a host is configured, else `log` (the e-mail goes to `storage/logs` instead of vanishing; outside `APP_DEBUG` 40+-char tokens in the body are masked so log readers can't use reset links). Failures return `false` and log a warning. Tests: `$fake = Mailer::fake(); ... $fake->last()->subject` and `Mailer::reset()`.
- SMTP settings come from the admin settings page with `SMTP_*` in `.env` taking precedence field by field (`App\Mail\SmtpConfig`; the page tags those fields `.env`). `SMTP_PASSWORD` only applies together with `SMTP_HOST`, and with it the port and encryption also come from `.env` (default `587`/`tls`, never unencrypted) — otherwise anyone who can edit the settings page could point the host elsewhere and receive the `.env` password.

**Auth:** `App\Core\Auth` is a static wrapper over `$_SESSION['user']` (`id`, `uuid`, `name`, `email`, `is_admin`). This boilerplate ships a single flat role (any logged-in user can reach `/admin/*`) — `UserRepository::verifyPassword()` also transparently upgrades legacy 32-char MD5 hashes to `password_hash()` on successful login, useful if `users` ever gets seeded/imported data from elsewhere. If the project built on this needs real roles or multi-tenancy, follow the pattern `mydaily` used on top of the same boilerplate: a `Tenant` static registry (same shape as `Auth`) set only by a `ResolveTenant` middleware, tenant-scoped repositories taking the tenant id as a **required, non-nullable constructor argument**, and a `RequireRole` middleware built the same way as `RequireAuth`.

**Public identifiers:** internal `id INT AUTO_INCREMENT` shouldn't leave the data layer — avoid it in URLs, forms, or responses for anything sensitive. `App\Helpers\Uuid::v4()` is there for tables that need a public identifier; `App\Helpers\Text::slugify()` (transliterates accents rather than stripping them) is there for human-readable slugs when a table wants nicer URLs instead of a uuid.

## Models and queries

**Every table has its model** in `app/Models/<Singular>.php` (`$table`, `$fillable`, `$uuidColumn` for a public uuid, `$timestamps = false` unless the table has both `created_at` and `updated_at`, `$primaryKey` + `protected bool $incrementing = false` for a key that comes from code). A new migration that creates a table ships with its model in the same commit. Exceptions: `cache` and `jobs`, whose SQL is backend-specific and lives entirely in their adapters (`App\Cache`, `App\Queue`).

- **The connection belongs to the model**, as in Laravel: `protected ?string $connection = 'analytics';` in the model, nowhere else. `User::query()` uses it; `User::on($database|'name')` overrides it for one query (tests, two sessions at once).
- **Simple CRUD goes through the QueryBuilder.** A repository declares `protected string $model = User::class;` and calls `$this->query()` (= `User::on($this->database)`: the model's connection, or the one injected in the repository's constructor):

  ```php
  $this->query()->select('id', 'uuid', 'name')->where('uuid', $uuid)->first()?->toArray();   // one row, as array
  $this->query()->select('uuid', 'name')->orderBy('name')->toArray();                         // list of arrays
  $this->query()->create([...]);                                                              // INSERT (timestamps + uuid filled in)
  $this->query()->where('id', $id)->update([...]);                                            // returns rows changed
  $this->query()->where('id', $id)->increment('token_version', 1, ['updated_at' => $now]);    // atomic col = col + 1
  $this->query()->where('id', $id)->delete();
  $query->paginate($list, 'id ASC')->map(fn (User $u) => $u->toArray());
  ```

  Also: `with()` (see below), `whereNull`/`whereNotNull`, `whereIn`, `whereRaw($sql, $bindings)` for `OR` groups and dialect functions (`lowerEquals`, `utcNow`, `like`), `lockForUpdate()`, `exists()`, `count()`, several `orderBy()` calls. `update()`/`increment()`/`delete()` without a `where()` throw — a whole-table change is plain SQL, on purpose.
- **Relations and N+1:** relations (`hasMany`, `hasOne`, `belongsTo`, `belongsToMany`) are for the simple case — one or two related tables. A list that shows a relation loads it up front with `with()`: one extra query per relation (`WHERE ... IN`), whatever the number of rows.

  ```php
  Book::query()->with('author', 'tags')->orderBy('title')->get();   // 3 queries in total
  Author::query()->with('books.cover')->get();                       // nested: at most 2 levels
  ```

  Outside production (`APP_ENV` not `production`, and always in the test runner) touching a relation that was not loaded on a model that came from a list of more than one throws `App\Core\LazyLoadingException` naming the `with()` to add; a single model (`find()`, `first()`) may still load lazily. In production it loads lazily instead of breaking the page. `with()` refuses more than two levels (`QueryBuilder::MAX_EAGER_DEPTH`): beyond that, or with aggregations, conditions across tables or reports, write the query in plain SQL.
- **Plain SQL** (through `$this->database`) for joins, aggregations, subqueries, reports, upserts (`dialect()->upsert()`) and anything with SQL specific to one database (`ON CONFLICT`, `SKIP LOCKED`). Don't stretch the QueryBuilder to cover them.
- **Where the access lives:** the repository is the entry point and calls the model. A plain CRUD with no rules may call the model directly from the Service (or the Controller) when a repository would be an empty pass-through — pick whatever avoids duplicated or empty code. Repositories still return arrays (`->toArray()`), never models, to the layers above.

## Configuration and dependency injection

**Never read the `.env` outside `config/`.** Each `config/<name>.php` returns an array and is the only place that calls `Env::get()`, converting to the right type there (`'debug' => Env::get('APP_DEBUG', 'false') === 'true'`). Everything else reads `config('app.url')` / `Config::get('mail.smtp.host', '')` (dot notation; the file is read once per process). `scripts/tests/env_usage_test.php` fails the suite if `Env::get`, `getenv` or `$_ENV[` shows up in `app/`, `public/` or `routes.php`. New setting: add the variable to `.env.example`, read it in the matching `config/*.php` (create one per area: `cache.php`, `queue.php`...), use `config()` in code. Tests change values with `Config::set('mail.transport', 'log')` and undo with `Config::reset('mail')` in a `finally` (never `putenv`). `Env::load()` resets the config cache, because `ErrorHandler` reads config before the `.env` is loaded.

Files today: `app.php` (`name`, `env` normalized and defaulting to `production`, `debug` bool, `url` without trailing slash), `logging.php` (`level`, `retention_days`), `mail.php` (`transport`, `smtp.*` overrides), `database.php`, `cache.php` (`driver`, `prefix`), `queue.php` (`driver`, `retry_after`), `lock.php` (`driver`), `redis.php` (`host`, `port`, `password`, `timeout`, `prefix`, `databases.{cache,queue,lock}`), `jwt.php` (raw strings, validated by `App\Core\Jwt\JwtConfig::current()`), `filesystems.php` (`default`, `staging`, `disks.*`), `http.php` (`timeout`, `connect_timeout`, `attempts`, `user_agent`).

**DI container (`App\Core\Container`)**, small and explicit:

```php
// app/bindings.php: only what autowiring can't guess
return function (Container $container): void {
    $container->bind(PaymentGateway::class, fn () => new PagarmeGateway((string) config('services.pagarme.key')));
    $container->singleton(CacheManager::class);
};

final class InvoiceController
{
    public function __construct(private InvoiceService $invoices) {}   // created by the Router via the container
}

$service = app(InvoiceService::class);   // outside controllers; app() alone returns the container
```

- Autowiring resolves constructor parameters in this order: value passed in `make($class, ['name' => ...])` → registered class/interface → the parameter's default value → concrete class built recursively → `ContainerException` naming the class and parameter. Interfaces and abstract classes are never guessed. Cycles throw with the path.
- `bind` = new instance per `make`; `singleton` = one per process; `instance` = ready object (fakes in tests). Tests that need isolation build `new Container()` or `Container::setInstance($c)` and restore in `finally`.
- Keep the existing pattern for services (`?Repository $x = null` with `$x ?? new Repository()`): it keeps working with and without the container. Don't add `app()` calls deep inside services and repositories (service locator); ask for the dependency in the constructor instead.

## Queue, cache, locks, scheduler and search

Full guides: **`docs/filas-e-agendamento.md`** and **`docs/busca.md`**. Specs: `docs/superpowers/specs/2026-12-02-*`. By default everything lives in the project's own database, each backend using what that database does best (Postgres: `UNLOGGED` cache, `SKIP LOCKED` + `RETURNING`, `LISTEN`/`NOTIFY`, advisory locks, `tsvector`; MySQL: InnoDB, `SKIP LOCKED`, polling, `GET_LOCK`, `FULLTEXT`). Cache, queue and locks can each move to **Redis** (`CACHE_DRIVER`/`QUEUE_DRIVER`/`LOCK_DRIVER=redis`, extension phpredis, `config/redis.php`); search and `failed_jobs` always stay in the database.

**Pattern: Facade → Manager → contract → Adapter.** `Cache`, `Queue`, `Lock` are static facades; each gets its `CacheManager`/`QueueManager`/`LockManager` (singletons in `app/bindings.php`) which picks the adapter from `config('<area>.driver')`: `redis` → `Redis*` adapters over `App\Redis\RedisConnection::for('cache'|'queue'|'lock')` (one logical DB per use, every key prefixed with `config('redis.prefix')`); `database` → the connection's driver (`Postgres*`/`MySql*`). Contracts: `CacheStore`, `QueueDriver` + `ReservedJob`, `QueueWaiter`, `LockProvider`. **Backend SQL only inside the adapter** — never `if ($driver === 'pgsql')` elsewhere. Tests swap adapters with `Cache::swap()`, `Queue::swap($driver, $failedJobs)`, `Lock::swap()` and undo with `::reset()` in `finally`.

```php
Queue::push(new GenerateReportJob(['report_uuid' => $uuid]), 'reports', delay: 60);   // after commit if inside a transaction
Mailer::queue((new InvoiceMail($invoice))->to($email));                                // built now, sent by the worker (queue "emails")
Cache::remember('dashboard:totals', 600, fn () => $repo->totals());
Lock::attempt('import:' . $uuid, fn () => $service->import($uuid));
$search = Search::for('articles', $list->search());                                    // ['where', 'order', 'params'] or null
```

- **Jobs** extend `App\Queue\Job` (`$tries`, `$backoff`, `$timeout`, `handle()`, optional `failed()`), take a plain `array $data` in the constructor and are rebuilt with `new $class($data)` only if the class extends `Job`. Never `serialize()`/`unserialize()`: job data and cache values go through `App\Helpers\Json` (scalars and arrays only; objects throw). Pass public identifiers, not rows or secrets — the payload is stored in `jobs`/`failed_jobs`. Jobs must be idempotent.
- `Queue::push()` defers through `Database::afterCommit()` (the queue connection's transaction): rolled back → no job. Use `afterCommit()` for any side effect that must not happen before the data exists.
- `config('queue.retry_after')` (90 s) must be greater than every job's `$timeout`. Job reserved more times than `$tries` goes straight to `failed_jobs` (worker kept dying). `failed_jobs` is always in the database and stores the stack trace **without call arguments** (`FailedJobRepository::describe()`).
- The worker never keeps a transaction open while a job runs. Waiting: dedicated `LISTEN jobs` connection on Postgres (breaks behind PgBouncer in transaction mode), polling with backoff on MySQL.
- `schedule.php` (project root, same shape as `routes.php`) declares scheduled tasks; each runs inside `Lock::attempt('schedule:<name>')` unless `->allowOverlapping()`. Heavy work: `$schedule->job(...)` so the worker runs it.
- **Redis adapters:** multi-key operations (queue reserve/release, lock release) are Lua scripts, keys always built with `RedisConnection::key()`. Queue model as in Laravel: list `queues:<q>`, sorted sets `:delayed`/`:reserved`, envelope `{id, attempts, payload}`; the worker waits with `BLPOP` on `queues:<q>:notify` over its own connection (`RedisConnection::make('queue')`). Redis tests run when `ext-redis` is loaded and a Redis answers at `TEST_REDIS_HOST` (logical DB `TEST_REDIS_DB`, default 15, flushed per test); otherwise they print as skipped. phpredis wants integer timeouts in `BLPOP`.
- MySQL `expires_at`/`available_at` columns are `DATETIME` (2038 gotcha); the cache table uses `utf8mb4_bin` so keys are case-sensitive. MySQL needs 8.0.1+ / MariaDB 10.6+ for `SKIP LOCKED` (`scripts/doctor.php` checks).

## Database connections

Supports **MySQL and PostgreSQL** (Postgres 13+ — migration 003 uses `gen_random_uuid()`; dev uses 16; its session runs in UTC) and any number of named connections.

- `config/database.php` (denied to the web by `config/.htaccess` and the root `.htaccess`) declares the connections. The main one always reads `DB_*` (what the installer writes) and `DB_CONNECTION=mysql|pgsql` picks the driver (`DB_SCHEMA` sets the Postgres schema, default `public`; extra connections use `<ALIAS>_DB_SCHEMA`); extra ones use their own `<ALIAS>_DB_*` prefix (copy the commented block).
- `Database::connection('alias')` returns a cached instance; `Database::shared()` is the default one; `setConnection()`/`reset()`/`useConfig()` are for tests/installer. On an instance: `pdo()` (raw PDO, formerly `connection()`), `driver()`, `dialect()`.
- Repositories extend `App\Repositories\Repository` and take the connection of their `$model` (or a `Database|string|null` passed to the constructor). Models declare `protected ?string $connection` (`Model::setConnection()`/`forgetConnection()` in tests). Validator rules accept a connection: `unique:alias.table,column`, `exists:alias.table,column`; both are case-insensitive on both databases. `$connection` in a Model subclass MUST be declared exactly `protected ?string $connection = 'alias';` (typed like the base — PHP property types are invariant; an untyped or `string` redeclaration is a fatal error).
- Dialect (`$db->dialect()`): `upsert`, `utcNow`, `like`, `quoteIdentifier`, `lowerEquals`, `listTables`, `dropTable`. Use it instead of hand-written vendor SQL.
- Migrations: `NNN_x.sql` when the SQL is common, or `NNN_x.mysql.sql` + `NNN_x.pgsql.sql` when it differs. The Migrator picks by driver and always registers the **logical name** `NNN_x.sql`, so existing MySQL installs see nothing pending.
- Dev: `docker compose --profile pgsql up -d` starts `pgsql` (postgres:16, user/password `user`/`password`). In the installer choose PostgreSQL with host `pgsql`, port `5432` (host port `5434` from outside Docker).

## API

Full guide — how to declare API routes, versioning, request/response formats, status codes, examples: **`docs/api.md`**. Rules:

- **All API routes live in the `API REST` block at the end of `routes.php`, inside `$router->group('/api/v1', ...)`.** Versioning is optional and goes in the path: no version = `group('/api', ...)`; a new version = another group (`/api/v2`) next to the old one, with controllers in `App\Controllers\Api\V2` — never change v1 behaviour in place. Controllers: `app/Controllers/Api/V1/<Resource>Controller.php` with `index`/`show`/`store`/`update`/`destroy`, same layers as the web (FormRequest → Service → `ApiResponse`).
- Use the real verb for each action (`get` read, `post` create → 201 + `Location`, `put`/`patch` update → 200, `delete` → 204) and the status-code table in `docs/api.md`; `ApiResponse::fromResult($result, ['code' => 409])` maps Service failures.
- Responses: `{"data": ...}`, lists `{"data", "meta", "links"}` (`ApiResponse::paginated`), errors in the **single app-wide error format** `{"error": {"code", "message", "fields"?}, "request_id"}` — `ErrorPage`, validation 422, `JsonResponse`, the API and the `APP_DEBUG` error detail on `/api` all use it (only the `/install` wizard keeps its own JSON, read by its JS). `throw new ApiException(...)` from a controller **or a middleware** becomes that response.
- Request body: `ApiRequest::json()` (400 `invalid_json`, 415 `unsupported_media_type`, handled by the Router).
- `/api/*` has **no session and no panel CSRF** and always answers JSON. Never read `Auth::user()` there (it would start a session). The only cookie is the web client's refresh token, on `/api/v1/auth` only (ADR 0001).
- Routes that need a logged-in caller go inside the group protected by `App\Core\Middleware\Api\Authenticate`, which validates the JWT Bearer access token; inside, `Authenticate::user()` gives `uuid`/`name`/`email` and `Authenticate::claims()` the token claims; `Authenticate::scopes('x:y')` requires scopes (403). Public routes stay outside that group. Auth endpoints: `/api/v1/auth/{login,refresh,logout,logout-all}`. CORS is off (same origin + native clients); enabling it needs an ADR.
- **JWT authentication follows `docs/adr/0001-autenticacao-jwt.md`** — its security rules are immutable (key decides the algorithm, closed header list, `typ: at+jwt`, opaque hashed refresh tokens with rotation + family revocation on reuse, `jti` denylist + `users.token_version`, uniform 401, nothing personal in the payload, `sub` = user uuid). Don't change JWT code against it; write a new ADR instead.
- Never return the internal `id` or `password`; public identifiers only.

## Architecture decision records

`docs/adr/` holds the ADRs (index in `docs/adr/README.md`). A decision that constrains future code gets an ADR **before** the code: ADR → tests reproducing its rules → implementation. Rules an ADR marks immutable change only through a superseding ADR.

## Frontend components & CSP

Guide: **`docs/componentes-js.md`**. Zero-dependency, no-build components in `public/assets/js/app/`, loaded on every admin/site page by `app/Views/partials/scripts.php` and wired by `data-*` attributes (`window.App`): `data-mask` (cpf, **alphanumeric cnpj**, cep, phone, date, money, decimal:N, weight, integer, custom `##.###-AA`), `data-datepicker` (always `dd/mm/aaaa`; never `<input type="date">`), `form[data-ajax]` (422 paints fields + `[data-form-errors]`), `data-confirm` (+ `data-confirm-danger`), `App.http` (fetch with CSRF + single error format), `App.toast`, `App.dialog`. Masked fields post the **formatted text** the server rules expect (`cpf`, `cnpj`, `date_br`, `money`, `decimal_br`, `weight`); convert in `FormRequest::transform()`. Everything must still work without JS.

- After a POST, controllers answer with **`App\Http\Redirect::to($path)`** (303 for the browser, `{"redirect"}` for AJAX) — otherwise `fetch` follows the 303 and the intermediate GET consumes the `Flash`.
- **CSP:** `script-src 'nonce-...' 'strict-dynamic'` is enforced. Every `<script>` in a view needs `nonce="<?= e(csp_nonce()) ?>"`; inline `on*=` handlers never run (use `data-confirm`/`addEventListener`). `scripts/tests/csp_test.php` fails the suite otherwise. Page-specific scripts: `$extraScripts = ['js/x.js'];` before `shell-bottom.php`.
- No `innerHTML` with user/server data in JS — build nodes with `App.el()` and `textContent`.
- JS logic tests (pure functions in `format.js`): `docker run --rm -v "$(pwd):/app" -w /app node:20-alpine node scripts/js-tests/run.js` (own runner, no npm, Node only in dev).

## Design system

**Before building a screen, open `/admin/design-system`** (logged in, available only when `APP_ENV` is not `production` — `RequireDevelopment` answers 404 there and the menu item disappears). It shows, working, the color tokens and typography, buttons, alerts/Flash/badges/empty states, a **complete reference form** (every mask, the date picker, BR rules, `data-ajax`, per-field errors and a panel with the data already converted by `transform()`), a classic no-AJAX form, dialogs/toasts and a paginated listing — each section with a copyable "Como usar" snippet. Copy from it instead of improvising markup.

- Each section is a partial in `app/Views/admin/design-system/` that keeps the example **and** its snippet together (they change together). To add a component: create the partial, add it to `$sections` in `app/Views/admin/design-system.php`, wire any demo JS in `public/assets/js/design-system.js` (`App.register`, no inline handlers).
- The page never persists anything (`AdminDesignSystemController` + `DesignSystemExampleRequest`/`DesignSystemClassicRequest`).
- A page with more than one form passes `$formErrorFields = [...]` before including `partials/form-errors.php`, so each summary shows only its own fields.

## Helpers: what already exists

Before writing text, date, number or input handling by hand, look here. `App\Helpers` is pure (no request, no business rules, no state). Simple helpers have **no unit tests by the owner's decision** — the code that uses them (validation rules, services) is tested at its own level.

| Class | What for | Example |
|---|---|---|
| `Str` | UTF-8-safe text, Laravel-style (`after`, `before`, `between`, `contains`, `limit`, `words`, `squish`, `ascii`, `slug`, `camel`, `snake`, `kebab`, `mask`, `digits`, `alnum`, `random`...) | `Str::limit($title, 60)` |
| `Arr` | Nested arrays with dot keys, and lists of DB rows (`get`, `set`, `has`, `only`, `except`, `pluck`, `keyBy`, `groupBy`, `sortBy`, `sum`...) | `Arr::pluck($users, 'name', 'uuid')` |
| `Number` | Brazilian number format without `intl` (`format`, `percentage`, `fileSize`, `abbreviate`, `parse`, `clamp`) | `Number::format($kg, 3) . ' kg'` → `1.234,567 kg` |
| `Text` | Public slug (transliterates accents), truncation, plain-text excerpt of HTML | `Text::slugify('Ação')` → `acao` |
| `Mask` | Pattern masks (`Mask::CPF`, `CNPJ`, `CEP`, `PHONE`, `MOBILE` or `'##.###'`); letters pass, for the alphanumeric CNPJ | `Mask::apply($digits, Mask::CEP)` |
| `Lgpd` | Hide personal data **on display only** (`cpf`, `cnpj`, `email`, `phone`, `name`, `cep`, `ip`, `hide`) | `Lgpd::email('ana@x.com')` |
| `Br\Cpf`, `Br\Cnpj`, `Br\Cep`, `Br\Phone` | `clean`, `isValid`, `format` (+ `Cnpj::isAlphanumeric`, `checkDigits`; `Phone::isMobile`) | `Cnpj::isValid('12.ABC.345/01DE-35')` |
| `Br\Date` | `dd/mm/aaaa` ↔ `aaaa-mm-dd`; impossible dates → `null` | `Br\Date::parse('24/11/2026')` |
| `DateOnly` | Calendar dates (`Y-m-d`) without timezone: `normalize`, `shift`, `daysBetween` | `DateOnly::shift($day, 7)` |
| `DateFormat` | Portuguese dates: `full` (`24 de novembro de 2026`), `long` (`terça-feira, 24 de nov de 2026`), `numeric` (`24/11/2026`), `short`, `shortRange` | `DateFormat::full($date)` |
| `LocalTime` | App local time ↔ UTC of the DB (`isClockTime`, `toUtc`, `fromUtc`) | `LocalTime::toUtc('2026-11-24 09:00')` |
| `Duration` | Minutes → label | `Duration::label(90)` → `1h30` |
| `MoneyFormat` | Cents → money text (BRL default, USD) | `MoneyFormat::format(123456)` → `R$ 1.234,56` |
| `Input` | Normalize posted values: `string`, `nullableString`, `nullableInt`, `accessEmail`, `isDigitsOrBlank`, `time` (→ `HH:MM:SS` or `null`), `duration`, `money` (→ cents), `cents`, `decimal` (BR text → decimal string), `decimalFromNumberField` (`<input type="number">`, dot decimal), `date` (BR → `Y-m-d`) | `Input::money('1.234,56')` → `123456`; `Input::decimal('1.234,567', 3)` → `'1234.567'` |
| `HtmlSanitizer` | Allowlist cleanup of rich-editor HTML before saving; `isSafeLink` | `HtmlSanitizer::clean($html)` |
| `Color` | Only `#rgb`/`#rrggbb` from the DB reaches a `style=` | `Color::hexOr($color, '#6c757d')` |
| `Url` | Absolute URL from `APP_URL` (e-mails) | `Url::absolute('/admin/login')` |
| `Uuid` | UUID v4 from `random_bytes()` (no `uuid` extension) — public identifier instead of the auto-increment id | `Uuid::v4()` |
| `Asset` | Cache-busted asset URL (`?v=filemtime`) | `Asset::url('css/app.css')` |
| `LogPath` | Mask tokens in a URL path before logging | `LogPath::mask($path)` |
| `e()` | Global HTML escape for views (`app/functions.php`); `null` → `''` | `<?= e($user['name']) ?>` |

Rules:
- **Money** is stored as integer cents (`Input::money` in, `MoneyFormat` out). **Decimals and weights** travel as decimal strings (`Input::decimal`, `DECIMAL` column). Never `float` on the way to the database.
- **`Input::decimal` reads Brazilian text** (`1.234` = one thousand two hundred thirty-four). A `<input type="number">` always posts a dot decimal (`1.234` = 1,234), so read those with `Input::decimalFromNumberField` — mixing them up silently multiplies by 1000. Prefer masked text inputs (BR format) for money, weight and decimals.
- **CNPJ is alphanumeric text** (IN RFB 2.229/2024: 12 `A-Z0-9` + 2 check digits) — never store it as a number.
- **Every new view escapes with `e()`.** Replace existing `htmlspecialchars(...)` calls with `e()` only when touching that view for another reason.

## Validation (FormRequest)

A form is validated by a `FormRequest` in `app/Http/Requests/`; the controller doesn't write `if ($error) { render... }`:

```php
final class StoreClientRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'cnpj' => 'required|cnpj|unique:clients,cnpj',
            'born_on' => 'nullable|date_br',
            'credit' => 'nullable|money',
        ];
    }

    public function attributes(): array { return ['name' => 'nome', 'born_on' => 'data de nascimento']; }
    public function redirectTo(): string { return '/admin/clients/create'; }

    // After validation: convert BR input to the DB format.
    protected function transform(array $data): array
    {
        $data['born_on'] = Br\Date::parse($data['born_on'] ?? null);
        $data['credit'] = isset($data['credit']) ? Input::money($data['credit']) : null;

        return $data;
    }
}

// Controller
$data = StoreClientRequest::validate();          // invalid → back to the form with errors + old input
$result = $this->clients->create($data);         // Service
```

- On failure it throws `ValidationException`, handled by `Router::dispatch()` (`ValidationResponder`): JSON requests get **422** `{"message": "...", "errors": {"field": ["..."]}}`; forms get the errors and the typed input (never `password*` or files) in the session for **one** request and a 303 back to the `Referer` — **only if it's the same host**, else `redirectTo()`.
- A request that needs route context takes it in the constructor and is used as an instance: `(new UpdateUserRequest($uuid))->validated()` (e.g. `unique:users,email,<uuid>,uuid` to ignore the record itself — ignore by public uuid, not internal id).
- A business-rule refusal on a field (Service returned `email_taken`): `throw ValidationException::withMessages(['email' => $result->message()], $data, '/form')`.
- **Rules:** `required`, `nullable`, `string`, `email`, `min`, `max`, `between` (text counts characters; with `numeric`/`integer` compares the value; files compare KB), `in`, `numeric`, `integer`, `regex` (use the array form if the regex has `|`), `confirmed` (`<field>_confirmation`), `same`, `date` (`Y-m-d`), `before`/`after` (a `Y-m-d` literal, or another field **that has rules**), `unique:table,column[,ignore[,idColumn]]`, `exists:table,column`, `file`, `mimes:jpg,png,pdf` (type detected **by content**, `finfo`), `max_size:kb`. Brazilian: `cpf`, `cnpj` (alphanumeric), `cep`, `phone`, `date_br`, `money`, `decimal_br[:scale]`, `weight` (scale 3). Messages in pt-BR with `:attribute`; override per `'field.rule'` in `messages()`.
- A new rule is a `protected function ruleName(mixed $value, array $params, string $field): bool` + its message in `Validator::MESSAGES`, or `Validator::extend('name', fn ($value, $params, $data) => ..., 'Mensagem :attribute.')` in the project.
- `unique`/`exists` table and column names come from code and are checked against `^[a-z_][a-z0-9_]*$`. Files only pass if they came from an HTTP upload (`is_uploaded_file`), so a JSON body imitating `$_FILES` can't point at a server file.

**In the views** (`app/functions.php`, `App\Http\Form`): `old('field', $default)`, `errors()->first('field')`, `Form::invalid('field')` (` is-invalid` on the input), `Form::feedback('field')` (`<div class="invalid-feedback">`), the summary partial `admin/partials/form-errors.php` and `Flash::success()`/`error()` (shown by `shell-top.php`). Validation state lives one request (`flash_validation_state()` in `public/index.php`).

**New-form checklist** (the complete reference form is on `/admin/design-system`): summary at the top (`form-errors.php`, **inside** the `<form>`) **and** each field red with its message below (`Form::invalid` + `Form::feedback`); `<span class="text-danger">*</span>` on required labels; `value="<?= e(old('field', $current)) ?>"`; `Csrf::field()`; `novalidate` on the `<form>` so the server messages are the ones shown; **`data-mask` on every BR/number field and `data-datepicker` on every date** (see `docs/componentes-js.md`); `data-ajax` to validate without reloading; `data-confirm` on destructive actions; the controller ends with `Redirect::to()`. Existing forms may keep only the summary.

## Listing (pagination)

**Basic CRUD listings use `App\Crud\Grid`** (`docs/crud.md`), which builds the `ListQuery` and sortable map from its columns. What follows is the underlying machinery, still used directly by hand-written listings and the API.

Every list uses the same query parameters: `page`, `per_page` (`10|25|50|100`, default 25), `sort` (only keys of the sortable map), `dir` (`asc|desc`), `q` (search, ≤ 100 chars) and `partial=1` (only the table fragment). Invalid values silently fall back to the default.

```php
// Repository
public const SORTABLE = ['name' => 'name', 'created' => 'created_at'];   // URL key => SQL expression

public function paginate(ListQuery $list): Page
{
    $sql = 'SELECT uuid, name, created_at FROM clients';
    $params = [];
    if ($list->search() !== '') {
        $sql .= ' WHERE name LIKE :q_name OR cnpj LIKE :q_cnpj';           // one placeholder per occurrence
        $params = ['q_name' => '%' . $list->search() . '%', 'q_cnpj' => '%' . $list->search() . '%'];
    }
    return Paginator::sql($this->database, $sql, $params, $list, 'id ASC');  // or Model::query()->...->paginate($list)
}

// Controller
$list = ListQuery::fromRequest(ClientRepository::SORTABLE, 'name');
$data = ['page' => $this->clients->list($list), 'list' => $list];
$list->isPartial() ? View::render('admin/partials/clients-table', $data) : View::render('admin/clients', $data + ...);
```

- `Page` has `items`, `total`, `page`, `perPage`, `pages`, `from`, `to`, `window()` and `meta()` (for JSON). A page past the last one shows the last one.
- `ORDER BY` only ever comes from the sortable map; `LIMIT`/`OFFSET` are integers built into the SQL string.
- Views: `$list->sortLink('Nome', 'name')` for sortable `<th>`, `admin/partials/pagination.php`, `admin/partials/page-size.php`, and `public/assets/js/live-grid.js` (wrap in `data-live-grid` with a GET `form[data-grid-filters]` and `[data-grid-results]`; without JS the page still works). See `app/Views/admin/users.php`.
- `public/assets/js/admin-table.js` (everything client-side) is still there for **small** lists (dozens of rows); anything that can grow uses `ListQuery`.

## Files (upload & download, local / S3 / Google Drive)

Full guide: **`docs/arquivos.md`**. Rules: **`docs/adr/0002-armazenamento-de-arquivos-em-discos.md`** (immutable: only through the `Disk` contract; the row stores disk name + relative path only; every adapter calls `StoragePath::assertSafe`; private by default; credentials only in config, never in logs/jobs/DB; optional capabilities as separate interfaces; no SDK; every adapter passes `diskContract()`).

```php
$result = (new UploadService())->store($_FILES['contract'] ?? null, 'contracts', 5 * 1024 * 1024, MimeTypes::DOCUMENTS, disk: 's3');
// ok: ['path' => 'contracts/2026/11/<uuid>.pdf', 'disk' => 's3', 'mime', 'size', 'original_name', 'pending' => false]  → save in the row
// fail: missing_file | upload_failed | file_too_large | invalid_type | could_not_save

FileResponse::send(new StoredFile(Storage::disk($row['disk']), $row['path'], $row['mime'], $row['original_name'], inline: true));
Storage::disk($row['disk'])->delete($row['path']);
```

- Disks are named in `config/filesystems.php` (`local`, `s3`, `google`; `FILESYSTEM_DISK` is the default) and built by `StorageManager` (singleton) behind the `Storage` facade. `Disk`: `put($path, $localFile, ['mime' => ...])`, `exists`, `size`, `delete`, `move`, `deleteDirectory`, `writeTo($path, $stream)`, `download($path)` (temp local file, caller deletes). Capabilities: `LocalPaths` (`absolutePath`, local only) and `TemporaryUrls` (S3 signed URL, max 15 min). Check with `instanceof`, never by driver name.
- The type is **always** detected from the content (`finfo`, `App\Storage\MimeTypes`) against the caller's allowlist (`MimeTypes::IMAGES`, `DOCUMENTS`, `SPREADSHEETS`, or your own `mime => ext` map); the browser's `type` and the file name's extension are never trusted. Size is the real file size. The stored name is `<uuid>.<ext>` under `<folder>/<YYYY>/<MM>/`; the cleaned original name (`FileName::clean`) is only for display/download. `move_uploaded_file` guarantees the file came from this request's upload.
- `async: true` (+ optional `then: ['job' => X::class, 'data' => [...]]`) writes to the staging disk (`filesystems.staging`, local) and queues `TransferFileJob` on the `files` queue; the row is born with the target disk and `pending => true`, and the `then` job marks it ready.
- `FileResponse` is the **only** way a stored file reaches the browser: `nosniff`, CSP `sandbox`, RFC 6266 `Content-Disposition` (`ContentDisposition::header`), and `inline` only for raster images and PDF; SVG/HTML always download. Default is proxy; `redirect: true` sends a 302 to a 5-minute signed URL that forces the same headers (disks with `TemporaryUrls` only). Check permission before calling it.
- Outgoing HTTP goes through `App\Http\Client` (see "Outgoing HTTP"); S3 and Drive use its low-level `HttpClient` for file bodies and stream downloads. S3 is SigV4 by hand (`S3Signer`, checked against the AWS examples); Drive uses `GoogleAccessToken` (service account JWT RS256 or OAuth refresh token, cached in `Cache::`).
- Validation side: `'contract' => 'required|file|mimes:pdf|max_size:5120'` (same `MimeTypes` map). Multiple files in one field: `UploadedFiles::fromField($_FILES['docs'])`.
- `UploadService::removeStaleStaging(time() - 3600)` cleans interrupted uploads (cron). `scripts/storage-check.php` tests every configured disk; `scripts/storage-copy.php --from=local --to=s3` migrates files (rows untouched).
- Tests swap a disk with `Storage::swap('s3', new LocalDisk(tempDir(), 's3'))` and undo with `Storage::reset()` in `finally`.

## Outgoing HTTP

Guide: **`docs/http.md`**. Rules: **`docs/adr/0003-requisicoes-http-de-saida.md`** (immutable: `curl_*`, `fsockopen`, `stream_socket_client` and `file_get_contents`/`fopen` on an `http(s)` URL only inside `App\Http\Client\CurlTransport` — `scripts/tests/http_usage_test.php` fails the suite otherwise; TLS always verified; always a timeout; no redirect following; logs without query string, headers or body; tests never hit the network).

```php
$response = Http::timeout(3)->acceptJson()->get('https://viacep.com.br/ws/' . $cep . '/json/');
$order = Http::baseUrl('https://api.x.com/v1')->withToken($token)->post('/orders', ['total' => 1000])->throw()->json('data');
```

- `Http::` builds an immutable `PendingRequest` (`baseUrl`, `withHeaders`, `withToken`, `withBasicAuth`, `acceptJson`, `asForm`, `withBody`, `timeout`, `retry`; `get`/`post`/`put`/`patch`/`delete`). Array data goes as JSON unless `asForm()`. 4xx/5xx don't throw unless `->throw()`; a network failure throws `HttpException`. Retries only on idempotent methods (429/5xx/network).
- Every request in the process goes through `Http::transport()`, so `Http::fake([...])` (queue, callable, or `'host/path/*' => Http::response([...], 200)` map) intercepts S3, Drive and any `HttpClient` too; `$fake->assertSent(fn (HttpRequest $r) => ...)`; `Http::reset()` in `finally`.
- Low level (file body, download to stream): `(new HttpClient())->send(new HttpRequest('PUT', $url, $headers, bodyFile: $path))`.

## Export (CSV, PDF, Excel)

`App\Helpers\Export\{CsvExport, PdfExport, XlsxExport}` share one base (`Export`): header + rows in, file out (`->download('name')` or `->toString()`). The Service builds the rows (business decision), the controller only hands the file over. Rows must match the header length (else `InvalidArgumentException`), and **formula protection is always on** in CSV and XLSX (text starting with `= + - @`, tab or CR gets a `'`). `XlsxExport` has typed columns (`->types([2 => 'money', 3 => 'date'])`) and needs the `zip` extension. Full guide: `docs/exportacao.md`.

## Coding constraints

The production hosting target is **PHP 8.2** (Apache + MySQL or PostgreSQL). New code may use typed properties, constructor promotion, `match`, `readonly`, enums, nullsafe `?->`, arrow functions, `str_contains`/`str_starts_with` etc. Don't refactor existing code just to modernize it — change old code only when it's being touched for another reason or when it raises an error/deprecation on 8.2. Syntax check:

```bash
docker run --rm -v "$(pwd):/app" -w /app php:8.2-cli php -l <file>
```

**No accents in code, ever.** Class, method, function, variable, constant, property, array key, route, file, table and column names are plain ASCII (enforced for PHP identifiers by `scripts/tests/ascii_identifiers_test.php`). Accents belong only in text shown to the user, messages and documentation. Prefer English names for new code.

**Commits** are atomic — one per medium/large unit of work, no tiny or superfluous commits — and semantic, with the verb in the Portuguese infinitive: `feat(escopo): adicionar ...`, `fix(escopo): corrigir ...`, `docs: documentar ...`, `chore(escopo): subir ...`.

Follow PSR-12, 4-space indentation, namespaces matching path (`App\Controllers\UserController` → `app/Controllers/UserController.php`). `PascalCase` classes, `camelCase` methods/variables, `snake_case` DB tables/columns.

Routes are hand-registered in `routes.php` (project root, required by `public/index.php`), resolved through `App\Core\Router` — no filenames or query-string IDs in URLs, and route params meant to be public should be public identifiers (`{userUuid}`, `{slug}`), never internal ids.

## Gotchas already discovered on top of this boilerplate

**Adding a column via `ALTER TABLE` migration:** if the migration backfills existing rows (e.g. `UPDATE teams SET x = created_by_user_id WHERE x IS NULL`), that backfill only covers rows that already existed — it does **not** make the corresponding `Repository::create()` populate the column for *new* rows going forward. Update the `INSERT` too, in the same commit as the migration. The same applies to `scripts/tests/*_test.php` fixtures — each test file declares its own inline `CREATE TABLE` (there's no shared schema loader), so a new column needs adding to every fixture that creates that table, not just the real migration, or those tests silently run against a stale schema (`SELECT *` on a missing column just omits the key rather than erroring in PHP).

**MySQL `UNIQUE KEY` + `NULL` + generated columns don't compose the way you'd expect:** MySQL treats `NULL` as distinct in every row of a `UNIQUE KEY`, so a dedupe key over nullable columns does **not** stop two rows that are both `NULL` in that column from being inserted twice. The "obvious" fix (`STORED` generated shadow columns coalescing `NULL` to a sentinel) runs into a second wall: MySQL refuses `ON DELETE CASCADE` on any column a `STORED` generated column depends on (`errno 1215`). Don't reach for a DB-level uniqueness constraint over nullable columns without checking this first; verify any such migration by actually running it, not just by reading the SQL.

**`GROUP_CONCAT` gotcha:** MySQL does not guarantee row order inside `GROUP_CONCAT()` unless you give it an explicit `ORDER BY` (`GROUP_CONCAT(body ORDER BY position SEPARATOR ' ')`) — without it, concatenation order is whatever the storage engine happens to return, which silently scrambles anything relying on sequence. Caught by a test, not by inspection — write one whenever a query concatenates ordered child rows.

**Timezone gotcha (any `expires_at`/absolute-instant column):** `docker/php/php.ini` sets a local `date.timezone` for display purposes, but the MySQL container's `NOW()` is UTC. `date('Y-m-d H:i:s', $ts)` in PHP therefore produces a string offset from what MySQL considers "now" — a token computed as "expires in 30 min" can come out already in the past. Always generate these with `gmdate()`, and compare in SQL against `$db->dialect()->utcNow()` (`UTC_TIMESTAMP()` on MySQL) (or, in PHP, construct `DateTime` objects with an explicit `new DateTimeZone('UTC')`), never bare `NOW()`/`date()`. Also use `DATETIME`, not `TIMESTAMP`, for any such column — `TIMESTAMP` maxes out in 2038.

**PDO native-prepare gotchas (`PDO::ATTR_EMULATE_PREPARES => false` in `App\Database\Database`):** two things that work fine with emulated prepares silently misbehave here. (1) The same named placeholder can't be reused twice in one query (`WHERE name LIKE :q OR slug LIKE :q` errors/misbinds) — give each occurrence its own name bound to the same value (`:query_name`, `:query_slug`, ...). (2) `LIMIT`/`OFFSET` bound as query parameters are unreliable across MySQL versions with native prepares — build them into the SQL string directly instead, which is safe as long as the values are already typed `int` in the calling method's signature.

**SQL that must work on both databases:** (1) Postgres `LIKE` is case-sensitive — use `$db->dialect()->like()` (the QueryBuilder already turns `LIKE` into `ILIKE`); compare e-mails with `lowerEquals()`. (2) No `ON DUPLICATE KEY` — use `dialect()->upsert()`. (3) `GROUP_CONCAT` is `STRING_AGG` on Postgres. (4) Booleans come back `true`/`false` on Postgres and `0`/`1` on MySQL — don't compare with `=== 1`. (5) Reserved column names need `quoteIdentifier()`. (6) Use `TIMESTAMP(0)` on Postgres so no fractional seconds come back, and there is no `ON UPDATE CURRENT_TIMESTAMP` — the repository writes `updated_at` where it matters.

Never commit real `.env`/`.env.install`, DB dumps, or `vendor/`/`node_modules/` (none currently exist, but the `.gitignore` already excludes them if introduced). `.env.docker` (dev-only, disposable credentials) is the one `.env*` file meant to be committed — see `.gitignore`.

