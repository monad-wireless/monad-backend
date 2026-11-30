# MonadCount backend

[![Docker](https://github.com/monad-wireless/monad-backend/actions/workflows/docker.yml/badge.svg?branch=main)](https://github.com/monad-wireless/monad-backend/actions/workflows/docker.yml)
[![Quality](https://github.com/monad-wireless/monad-backend/actions/workflows/quality.yml/badge.svg?branch=main)](https://github.com/monad-wireless/monad-backend/actions/workflows/quality.yml)
![Symfony](https://img.shields.io/badge/Symfony-7.3-000000?logo=symfony)
![PHP](https://img.shields.io/badge/PHP-8.3-777BB4?logo=php&logoColor=white)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-tenant-4169E1?logo=postgresql&logoColor=white)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue)](LICENSE)

The API behind the [MonadCount app](https://github.com/monad-wireless/monad-app), part of a Wi-Fi
sensing study at FIIT STU Bratislava. It holds accounts and quests, receives the recordings phones
upload, keeps the ground-truth people count, and gives operators an admin interface to run the
study.

The project's public site is [monad.dubec.dev](https://monad.dubec.dev). The root of this host
redirects there.

<table>
  <tr>
    <td colspan="2"><img src="docs/screenshots/admin-quest-builder.png" alt="The admin quest builder: header fields, preflight and typed step forms"></td>
  </tr>
  <tr>
    <td colspan="2" align="center">The quest builder in <code>/admin</code>. Each step type has its own form, validated by the same schema as the API.</td>
  </tr>
  <tr>
    <td><img src="docs/screenshots/admin-today.png" width="400" alt="The admin Today page with live quests"></td>
    <td><img src="docs/screenshots/admin-arming.png" width="400" alt="The arming matrix: quests by node, with window and capabilities"></td>
  </tr>
  <tr>
    <td align="center">Today: what needs attention and the live quests</td>
    <td align="center">The arming matrix: which quest runs where</td>
  </tr>
</table>

The screenshots come from a local instance loaded with the repository's demo fixtures. They contain
no study data.

## What it does

| Area | Routes | Notes |
|---|---|---|
| Accounts | `/api/auth/*`, `/api/me/*` | JWT. Registration makes `ROLE_USER` only. Operator accounts come from the console. |
| Quests | `/api/quest*` | Scheduled, versioned in place, filtered by the capabilities a phone declares |
| Live steps | `POST /api/quest/live/{id}` | The server holds the state of a live step and sends the phone the screen to draw. A new mechanic is one server class, no app release. |
| Recordings | `POST /api/storage/session-upload` | Streams each artefact to object storage. `metadata.json` goes last and marks the session complete. |
| Evidence | `/api/lab/sessions/{id}/evidence/seal`, `/references` | Reads every uploaded artefact back, hashes it, and seals the manifest once |
| Ground truth | `POST /api/lab/ground-truth`, `GET /api/lab/ground-truth/{id}` | The people channel. Idempotent on `scan_nonce`. |
| Lab bundle | `GET /api/lab/config`, `GET /api/lab/time` | Runtime configuration and a coarse clock for the phones |
| Signup | `/join` | Public form. Honeypot plus a rate limit of five per IP per hour. |
| Admin | `/admin` | EasyAdmin, `ROLE_SUPERADMIN` only |
| Legal | `/terms`, `/privacy-policy` | Linked from the app and the App Store listing |

`/api/doc` renders the full OpenAPI document.

### Ground truth, the people channel

Every other stream in the study counts phones. This one counts people: it advances only when a
participant scans a printed code or types a headcount. Phone-versus-person bias is a quantity the
study measures, so the two channels are never derived from each other.

- The wire fields are the pre-registered `ground_truth.tsv` columns, verbatim and in snake_case.
- Idempotency is a `UNIQUE` index on `scan_nonce`, not an application check. Ten handsets
  re-upload concurrently, and an application check races where the index does not.
- A contradiction (same nonce, different claim) is pre-registration exclusion E3. The stored row
  is never overwritten. The refused claim goes to `ground_truth_conflicts`.
- `participant_token` is an opaque pseudonym with no foreign key to `users`. A join from a scan to
  an account is not expressible in the schema.

### Recordings

Phone sessions land at `datasets/monad-app-sessions/{participantId}/{sessionId}/{filename}` in
Hetzner Object Storage. That mirrors the layout of the CSI fleet's captures, so a phone session and
a radio capture are siblings in one bucket and join by session. The upload path also keeps a
register of sessions (`lab_sessions`) and seals each uploaded evidence manifest.

### Admin interface

The admin is where operators run the study. It writes only what an operator owns and never edits a
measurement.

| Page | Purpose |
|---|---|
| Overview | Activity, recent runs, fleet strip |
| Quest builder | Author quests with per-step forms validated by the same schema as the API |
| Placement board | Which printed cards and nodes the live quests name, against the placement mirror |
| People desk | Signups, accounts, invitations with generated passwords, approval |
| Runs | Recording sessions, enrollments, handsets, quarantine of a run |
| Quest analytics | Funnel, durations, skip reasons, failing steps |
| Notifications | Inbox and push messages to participants, sent or scheduled |

Ground-truth scans, conflicts and step completions are read-only everywhere. An admin screen that
could fix a row would make exclusion E3 unenforceable.

## Run locally

Requirements: Docker with Docker Compose.

```bash
cp .env.example .env                               # then fill in the values
docker compose up -d                               # monad_postgres, monad_symfony, monad_worker
docker exec monad_symfony php bin/console doctrine:migrations:migrate --no-interaction
```

The API answers on `http://localhost:$SYMFONY_PORT`. `backend/README.md` lists every variable
in `.env`.

Tests run against a real PostgreSQL, because the idempotency guarantee is a unique index and a
test double cannot fail the way the database can:

```bash
docker compose up -d postgres
cd backend/monad-backend
APP_ENV=test php bin/console doctrine:database:create --if-not-exists
APP_ENV=test php bin/console doctrine:migrations:migrate --no-interaction
php vendor/bin/phpunit
```

The lab bundle is `config/lab/lab.json` (gitignored). Start from `config/lab/lab.example.json`.
`config/lab/README.md` explains the fields that are easy to get wrong.

## Deployment

A push builds and publishes the image to GHCR (`.github/workflows/docker.yml`). Feature branches
publish images too. Deployment is an Ansible play against the project host (Hetzner CCX33), in
`infra/ansible/roles/monad_api` of
[monad-knowledge](https://github.com/Sibyx/monad-knowledge). The container runs migrations on
boot. `deploy/README.md` lists the environment and the nginx vhost.

The deployment ships no database of its own. The API is a tenant in the host's PostgreSQL cluster,
with its own database and role.

## Tech stack

| Concern | Choice |
|---|---|
| Framework | Symfony 7.3, PHP 8.3 |
| Persistence | Doctrine ORM 3, PostgreSQL |
| Auth | LexikJWTAuthenticationBundle |
| Admin | EasyAdmin 4, Twig pages with small vanilla-JS islands, no build step |
| Object storage | `async-aws/s3` against Hetzner Object Storage (path-style) |
| Background work | Symfony Messenger and Scheduler in a `worker` container |
| API docs | NelmioApiDocBundle |
| Telemetry | OpenTelemetry SDK to the project's Grafana stack |

## Credits

This backend started as the work of **Martin Vančo**. He built it from October 2025 to March 2026
as the server half of his master's thesis at FIIT STU, supervised by Jakub Dubec: the Symfony
project, accounts and JWT authentication, the quest API and quest progress flow, streamed file
upload, the first container deployment, the terms and privacy pages and the original landing
page. The lab services in this repository are built on that
foundation.

Since July 2026 it has been developed further by Jakub Dubec for the doctoral research on Wi-Fi CSI
crowd sensing at FIIT STU Bratislava.

## License

[Apache License 2.0](LICENSE).
