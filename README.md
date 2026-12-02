<div align="center">

<img src="docs/assets/logo.png" alt="stillup logo" width="120" />

# stillup

**Self-hostable uptime monitoring with clean public status pages.**

Add a URL, get alerted when it goes down, and publish a status page your users can trust.

![Laravel](https://img.shields.io/badge/Laravel-13-FF2D20?logo=laravel&logoColor=white)
![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![React](https://img.shields.io/badge/React-19-61DAFB?logo=react&logoColor=black)
![Vite](https://img.shields.io/badge/Vite-8-646CFF?logo=vite&logoColor=white)
![TypeScript](https://img.shields.io/badge/TypeScript-7-3178C6?logo=typescript&logoColor=white)
![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-4-06B6D4?logo=tailwindcss&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-17-4169E1?logo=postgresql&logoColor=white)
![Redis](https://img.shields.io/badge/Redis-7-DC382D?logo=redis&logoColor=white)
![Docker](https://img.shields.io/badge/Docker_Compose-ready-2496ED?logo=docker&logoColor=white)

[Features](#features) · [Quick start](#quick-start) · [Development](#development) · [Customize](#customization) · [Project map](#project-map) · [Design notes](#design-notes) · [Roadmap](#roadmap)

> **Early development.** Only the scaffold exists today. The status page shows an empty state and no monitoring runs yet.

</div>

---

## Features

| Feature | Status |
|---|---|
| Laravel API with Sanctum, PostgreSQL and Redis | Done |
| Health endpoints (`/api/v1/health/live`, `/api/v1/health/ready`) | Done |
| Setup wizard, minimal sign-in, password reset, app shell | Done |
| Team page and invite-only account creation | Done |
| Public status page UI at `/status` (empty state; real data needs monitors, see #12) | Done |
| Docker Compose stack and CI | Done, images built and smoke-tested in CI |
| Auth, workspaces, roles, OpenAPI starter | Done (member invitations pending) |
| HTTP checks, incidents and state machine | Planned |
| Email, Telegram, Discord and webhook alerts | Planned |
| Custom domains, manual incidents, subscribers | Planned |
| Multi-region probes and quorum decisions | Later |

## Quick start

Needs Docker with Compose.

```bash
cp .env.example .env
```

Fill in `APP_KEY` and `DB_PASSWORD` in `.env`. The file explains how to generate each. To send real password-reset emails, set `MAIL_MAILER=smtp` and the `MAIL_*` values; with the default `log`, password-reset and invitation emails are only written to the API log, so invitations cannot be delivered until SMTP is set.

```bash
docker compose up -d --build
```

```bash
docker compose run --rm api php artisan migrate --force
```

Open <http://localhost>. Change the port with `HTTP_PORT` in `.env`.

Checks run only once a probe is registered. Create one, put its token in `.env` as `PROBE_TOKEN`, then start the probe:

```bash
docker compose exec api php artisan probes:create local
```

```bash
docker compose up -d probe
```

The `scheduler` service starts with the stack. The probe sits on its own network with only the proxy and the internet, so it cannot reach Postgres or Redis.

> The Docker images have not been built and run end to end yet. Treat this path as untested until CI covers it.

## Development

Needs PHP 8.4+, Composer, Node 24+, PostgreSQL 17 and Redis.

**API** (runs on port 8100):

```bash
cd apps/api
composer install
cp .env.example .env
php artisan key:generate
```

Create the `stillup` and `stillup_test` databases and a `stillup` role (or edit `DB_USERNAME` in `.env`), then:

```bash
php artisan migrate
php artisan serve --port=8100
php artisan test
```

**Web** (proxies `/api` and `/sanctum` to port 8100):

```bash
cd apps/web
npm ci
npm run dev
```

```bash
npm run lint && npm run build
```

## Customization

| Want to change | Where |
|---|---|
| Logo and favicon | `apps/web/public/logo.png` (README copy: `docs/assets/logo.png`) |
| Status colors | `--color-ok`, `--color-warn`, `--color-bad` in `apps/web/src/index.css` |
| Status page layout and copy | `apps/web/src/StatusPage.tsx` |
| Sample components and history | `apps/web/src/sample.ts` |
| Dev API port | `target` in `apps/web/vite.config.ts` and `APP_URL` in `apps/api/.env.example` |
| Published port, secrets | `.env` (see `.env.example`) |
| Service versions | image tags in `compose.yaml` |

## Project map

```text
apps/
  api/            Laravel API (Sanctum, auth, workspaces, health, tests)
  web/            Vite + React + Tailwind UI and status page
packages/contracts OpenAPI spec (checked against routes by a test)
infra/            Dockerfiles and nginx config (one origin for SPA + API)
.github/workflows CI: API tests on Postgres, web lint and build
compose.yaml      postgres, redis, api (php-fpm), scheduler, proxy (nginx), probe
```

## Design notes

<details>
<summary>Why one origin?</summary>

Sanctum cookie authentication needs the dashboard and API on the same origin. nginx serves the built SPA and forwards `/api` and `/sanctum` to PHP-FPM. In development, the Vite dev server proxies the same paths.
</details>

<details>
<summary>Why PostgreSQL and Redis?</summary>

PostgreSQL gives partial indexes, range partitioning and transactional constraints for check history and incidents. Redis backs queues, cache and sessions.
</details>

<details>
<summary>How is uptime calculated?</summary>

Only known, eligible time counts. Gaps in observation are shown as unknown, never as uptime, and monitoring failures are not treated as target downtime.
</details>

## Roadmap

Work is tracked in [GitHub issues](https://github.com/yanaalvasiu/stillup/issues). Next up: the monitoring engine and the public status page on real data.

## License

Not chosen yet.
