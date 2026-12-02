# laravel-saas-api

A multi-tenant REST API on Laravel 13. It is the backend of a B2B SaaS: every company
(tenant) sees only its own data, each plan unlocks a set of features and limits, and
slow work runs on queues instead of inside the request.

## Stack

- PHP 8.3, Laravel 13
- MySQL 8.4, Redis 7 (cache and queues)
- JWT authentication (php-open-source-saver/jwt-auth)
- Docker Compose for local development
- PHPUnit and Pint on GitHub Actions

## Running locally

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan jwt:secret
docker compose exec app php artisan migrate --seed
```

The API is served at `http://localhost:8080/api/v1`. The seeder creates a demo company on
the Growth plan; log in with `owner@demo.test` / `password`.

| Service   | Purpose                                          |
|-----------|--------------------------------------------------|
| app       | PHP-FPM running the application                  |
| nginx     | HTTP entry point on port 8080                    |
| worker    | Queue worker for the `default` and `bulk` queues |
| scheduler | Runs `schedule:work` for periodic jobs           |
| mysql     | Database, exposed on 3307 for local tools        |
| redis     | Cache and queue backend                          |

## Tests

```bash
docker compose exec app php artisan test
```

Tests use an in-memory SQLite database and the sync queue.

## How it works

**Tenancy.** Every tenant-owned model uses the `BelongsToTenant` trait. It adds a global
scope on `tenant_id` and fills `tenant_id` on create. The current tenant lives in
`TenantContext`, a scoped binding set by the `tenant` middleware from the authenticated
user. That middleware runs before route model binding, so `/customers/{id}` of another
company resolves to a 404 instead of someone else's record. Queued jobs carry the tenant
id and switch the context with `TenantContext::run()`.

**Authorization.** Each company gets owner, admin and member roles at sign-up. Permissions
are listed in `config/permissions.php`, a Gate is registered for each one and endpoints
use `can:` middleware. The last owner of a company cannot be demoted or removed.

**Plans.** `Features` reads a company's plan features and caches them per tenant and plan.
Limits are checked when something is created (`ensureWithinLimit`), whole endpoints are
gated with `feature:` middleware, and both answer with a 403 and a machine-readable `code`.

**Audit log.** The `Auditable` trait records created, updated and deleted events with only
the changed fields. Hidden attributes such as passwords are never stored. Entries are
written by a queued job dispatched after the transaction commits.

**Bulk import and export.** An upload returns 202 straight away. The file is split into
500-row chunks that run as a job batch on the `bulk` queue; each row is validated and
matched by email, and progress plus per-line errors are kept on the import record.
Exports stream rows with `lazyById` and are downloaded through a 15-minute signed URL.

**Webhooks.** Customer events are delivered to subscribed endpoints with an
`X-Webhook-Signature` header (HMAC-SHA256 over `timestamp.body`), a timestamp to stop
replays and an idempotency id. Failed deliveries retry with backoff from 10 seconds up to
an hour, and every attempt is logged. Endpoint URLs pointing at localhost or private
networks are rejected to avoid SSRF.

## Endpoints

All routes are under `/api/v1`. Send `Authorization: Bearer <token>` except for register,
login and signed downloads.

| Method | Path | Permission | Notes |
|---|---|---|---|
| POST | `/auth/register` | | Creates the company and its owner |
| POST | `/auth/login` | | Returns a JWT |
| POST | `/auth/refresh` | | New token, old one is blacklisted |
| POST | `/auth/logout` | | |
| GET | `/auth/me` | | Current user with role and company |
| GET | `/customers` | customers.view | `search`, `sort=name`, `per_page` |
| POST | `/customers` | customers.create | Counts against the plan limit |
| GET, PATCH, DELETE | `/customers/{id}` | customers.view / update / delete | |
| POST | `/customers/import` | imports.manage | CSV upload, plan feature `bulk_import` |
| GET | `/imports/{id}` | imports.manage | Progress and row errors |
| POST | `/customers/export` | imports.manage | |
| GET | `/exports/{id}` | imports.manage | Includes a signed `download_url` when ready |
| GET, POST | `/users` | users.view / users.manage | Plan limit on create |
| GET, PATCH, DELETE | `/users/{id}` | users.view / users.manage | |
| GET | `/roles` | users.view | |
| GET | `/audit-logs` | audit.view | Filters: `event`, `subject_type`, `subject_id`, `user_id`, `from`, `to` |
| GET | `/billing/plan` | | Plan, limits and usage |
| PUT | `/billing/plan` | billing.manage | `{ "plan": "growth" }` |
| GET, POST | `/webhooks` | webhooks.manage | Secret is returned once on create |
| GET, PATCH, DELETE | `/webhooks/{id}` | webhooks.manage | |
| GET | `/webhooks/{id}/deliveries` | webhooks.manage | Delivery attempts and results |

```bash
curl -X POST http://localhost:8080/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"owner@demo.test","password":"password"}'

curl "http://localhost:8080/api/v1/customers?search=acme" \
  -H "Authorization: Bearer $TOKEN"
```

Errors use Laravel's JSON shape (`message`, plus `errors` for validation). Plan errors add
`code` (`plan_limit_reached` or `feature_not_in_plan`) and `feature`.

## Roadmap

- [x] Project setup, Docker environment, CI
- [x] Tenants, users and tenant scoping
- [x] JWT auth (login, refresh, logout)
- [x] Roles and permissions
- [x] Plans, feature flags and usage limits
- [x] Audit log
- [x] Bulk import and export on queues
- [x] Webhooks with signature checks and retries
- [x] API documentation
