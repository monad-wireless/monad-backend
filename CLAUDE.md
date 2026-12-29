# Monad backend

API for the MonadCount mobile instrument. Symfony 7.3 (PHP 8.3) + PostgreSQL.

- **Deployment**: `api.monad.dubec.dev` — project host (Hetzner CCX33), behind the host nginx that
  already terminates TLS for `monad.dubec.dev`. Container binds loopback only; see
  `docker-compose.deploy.yml`.
- **Database**: the deployment ships **no database of its own**. The host runs exactly one
  PostgreSQL cluster — the main stack's PostGIS/pgRouting service (PG 18) — and the API is a
  tenant in it: its own `monad_db`, its own `monad_user` role, no PostGIS extension, no access to
  `monad_gis`. The role and database are created by `roles/monad_api` (`tasks/database.yml`)
  before the container starts, since the entrypoint migrates on boot. The development compose in
  this repo is unaffected and still runs a throwaway `postgres:16-alpine` on 55432 — local work
  needs nothing else running.
- **Storage**: Hetzner Object Storage via `async-aws/s3` (no AWS SDK, no AWS anything), the project's bucket — the same tenancy as
  the `csid` fleet CSI captures and the simulation artefacts. Configured by `HETZNER_S3_ENDPOINT` +
  `HETZNER_S3_USE_PATH_STYLE`; Hetzner has no wildcard certificate, so path-style addressing is required.
- **Session key layout**: `datasets/monad-app-sessions/{participantId}/{sessionId}/{filename}`,
  mirroring the fleet convention so a phone session and a radio capture are siblings in one bucket
  and joinable by session rather than by upload date.

## Surfaces

| Route | Purpose |
|---|---|
| `POST /api/storage/session-upload` | Stream one lab-session artefact to object storage. Streams first, `metadata.json` last — its presence marks the session complete. |
| `GET /api/lab/config` | The lab bundle: collector endpoint, access points, beacon plan, traffic profiles, clock policy, telemetry sink. Authenticated — it carries the handset **telemetry** credential (IP-133). It used to be AP passwords too; there are no access points any more, so the telemetry block is now the only secret in it and the only reason this route is behind a token. |
| `GET /api/lab/time` | Coarse four-timestamp fallback. The real clock discipline runs over the collector's UDP socket, on the same path the data takes. |
| `POST /api/lab/ground-truth` | Ground-truth check-in/out scans from participant devices, single or batched. Idempotent on `scan_nonce`. |
| `GET /api/lab/ground-truth/{labSessionId}` | Live room-wide people tally for one session, per zone and overall. Cheap to poll. |
| `POST /api/lab/sessions/{recordingSessionId}/evidence/seal` | IP-162. Body: a `monad-lab/evidence-manifest/v1`. The server reads every listed artefact back from the bucket, hashes it and compares; answers `pending` (an artefact is not up yet), `verified` (sealed, one accepted seal per recording), `invalid` (422: structure, ownership or a hash disagreed) or `conflict` (409: a different manifest is already sealed). Identical retries return the same receipt. Owner or superadmin. `App\Lab\Evidence\EvidenceSealService`; the bucket is behind the `ArtefactReader` port so the rules are tested against a real Postgres with a fake store. **The app never calls this route** (found 2026-10-20). The upload path seals instead: when `metadata.json` (or a late `evidence-manifest.json`) lands on a complete recording, `App\Lab\Evidence\UploadedManifestSealer` reads the uploaded manifest back and seals it as the uploader. A seal failure there is logged, never fails the upload. `app:lab-evidence:seal-uploaded [--dry-run]` backfills complete recordings that have a manifest and no seal attempt. |
| `GET /api/lab/sessions/{recordingSessionId}/references` | IP-162. Every seal attempt with its disposition and every sweep receipt (`lab_reference_receipts`, one per `(recording, sweep)`) with its reconciliation status. No radio estimate, no model output. `app:lab-evidence:reconcile` is the bounded operator retry for rows left `pending`; the MCP read is `lab_session_references`. |
| `/api/auth/*`, `/api/quest*` | Accounts and the quest schedule engine. `POST /api/quest/{id}/start` takes an optional `{"handset": {…}}` body (IP-149): the phone's description of itself, validated against a **closed key set** (`App\Quest\HandsetDescriptor`, 400 `VALIDATION_108`/`_109` on anything present and wrong) and frozen VERBATIM on the enrollment (`handset_snapshot`) beside the `handsets` row it finds-or-creates by the app's own installation UUID. An empty body is an app build that predates the descriptor and stays valid. IP-162: start now also gates on capabilities (descriptor `capabilities` ∪ `?capabilities=` query, 409 `capability_missing`); a quest carrying a room-sweep Counting step (`observe.room_sweep.v1`, derived from an observe step whose config names `monad-quest/observe/v2`) is withheld from the listing AND refused at start when the handset declares nothing, because "nothing" is a build that would render the step as five partial views. `POST /api/quest/{id}/complete` validates a sweep step's `step_data` as a `monad-lab/sweep-summary/v1` against the frozen snapshot (422 on disagreement), writes a `lab_reference_receipts` row, and returns the same 200 for an identical replay of an accepted completion instead of a 409. |
| `GET /api/auth/guest/{code}`, `POST /api/auth/guest` | **Guest login by event QR (2026-12-09).** An `AccessPass` (`access_passes`: code, label, cohort, window, optional cap, revocation) is what a printed event QR (`https://monad.dubec.dev/p/<code>`) stands for. GET is a public preview (label, `state` open/not_started/ended/revoked). POST `{code, age_confirmed: true, consent_version}` mints an anonymous account (`App\Access\GuestAccountIssuer`: synthetic `guest-…@guest.monad.invalid`, a random forgotten password, `users.access_pass_id`, the pass cohort, consent version and time) under a row lock on the pass, and answers like register with a JWT. A guest sees every public quest, unless the pass lists quests (`access_pass_quests`, 2026-12-10): then the guest sees and can start only those (list filter + 404 at start in `QuestController`; set in the admin form "Quests for guests" or MCP `quests: [names]`, `[]` clears; operator quests refused). `GuestAccessWindowListener` refuses every request of a guest whose pass is no longer open (403 `AUTH_014`), checked live, so extending or revoking a pass needs no job. Both calls rate-limited per IP (`guest_access`, 300 per 10 min: an event sits behind one NAT). Passes: console → Access passes (`/admin/console/passes`: create, edit, revoke; print output at `/admin/print/passes/{code}/qr` and `/poster` (`templates/admin/access_pass_poster.html.twig`, Slovak + English, browser Save as PDF; brand marks in `templates/admin/_brand.html.twig` are verbatim copies of monad-knowledge `device/labels/design.py`, Onest in `public/fonts/onest/`), no delete; times in MONAD_ADMIN_TIMEZONE), or `app:access-pass:create`, or MCP `lab_access_pass_list` / `_create` / `_update` (`App\Mcp\AccessPassTools`: no delete, no code change; `max_accounts: 0` removes the cap, `revoke: false` lifts a revocation; times without an offset in MONAD_ADMIN_TIMEZONE). Guests have their own People tab. |
| `POST /api/quest/live/{stepCompletionId}` | One sync of a **live step** (protocol `monad-live/v1`): the phone posts events, the server answers with the screen to draw. See "Live steps" below. |
| `POST /api/lab/live/sightings` | A node's `ble-live` reader posts `{node, rows: [[service uuid, unix ms, dBm]]}` with `X-Monad-Live-Token` (`MONAD_LIVE_INGEST_TOKEN`; empty = 503, the feature is off). Only a UUID that an active live run named as its own is stored, in the UNLOGGED `live_sightings`. |
| `GET /api/lab/fleet` | The fleet's public vital signs for `monad.dubec.dev` — per-node readings and fleet-wide scalars, from a closed PromQL allow-list (`App\Fleet\FleetMetricsReader`). Exists so the website, a host process, never needs a route into the observability stack: Mimir publishes no host port, this container is on the same `monad` network and reaches `mimir:9009` by container DNS. Unauthenticated (the site holds no JWT) and **404'd on the public vhost** — the site calls it over loopback. It kept that treatment when `/admin` was published on 2026-09-18, because an unauthenticated raw-metrics projection and a login page are different exposures. `reachable: false` is a first-class answer and must not be rendered as zeros. |

`MONAD_METRICS_URL` (`http://mimir:9009/prometheus`) is read by two things, because it is one
dependency: the fleet endpoint above, and the IP-128 quest-arming check ("is this node
capturing?"). The arming check **fails open** and was inert while the variable was unset — setting
it turns it on, so a measurement quest at a resting node stops being offered. That is the designed
behaviour and it is a change to the participant path; set it to `""` to keep it off. An UNSET
variable is the empty string too (`services.yaml` declares the default): until 2026-09-04 the
`default::` processor handed the readers `null`, and the container crashed at `cache:clear` on
any host without the variable — the dev compose, a laptop, the test suite.

## Two kinds of provenance on an enrollment (IP-128, IP-149)

`quest_enrollments.device_id` says which fleet node listened; `quest_enrollments.handset_id` says
which phone walked. A **`Device`** is a fleet node — the box a sticker is stuck to. A **`Handset`** is
one app installation on one phone, keyed by a UUID the app mints once and keeps; a reinstall is a
new row by decision, and no platform device identifier (`identifierForVendor`, `ANDROID_ID`) is
accepted or stored. `handsets.last_descriptor` is a read model for the inventory page; the evidence
for a given run is the per-run `handset_snapshot`, never normalised. Both columns are written once
at start and rendered read-only, for the reason ground-truth scans are.

## Live steps (`App\Quest\Live`)

A `live` quest step has no script. Its config names an engine and its options (`{engine, options}`),
the server holds the state, and the phone draws the widgets it is sent (`LiveView`: text, meter,
stats, scan, number, choice, hold, button, progress). A new mechanic made of these widgets is one
server class and no app release. A new widget needs a new capability token.

- **Adding a mechanic:** implement `LiveEngine` (`open`, `handle`, `advance`, `view`, `isDone`,
  `result`) and a `LiveEngineSpec` (option checks, capabilities, scanned values). Both are found by
  their service tags. `Questions` is the smallest example, `RadioHunt` the full one.
- **One run per step completion** (`quest_live_runs`, state as jsonb, row-locked per sync). Every
  event and every `$context->log()` line goes to `quest_live_events`, which is append-only and is the
  server's half of the evidence. A resent event id is handled once and acknowledged again.
- **`TargetAllocator`** gives players of one pool different resources through `quest_live_leases`;
  a lease expires by itself when a phone goes away.
- **Guidance** lives in `Guidance/`: `RadioModel` is a port of `lab_atlas.trilaterate_free_power`
  (same constants, pinned by `tests/fixtures/live/radio-model.json`, key `position_free_power`),
  arms `position`, `pattern`, `none`. Every hint that was shown is logged with the estimate behind it.
  Since 2026-12-13 `locate()` solves for the phone's power offset too (prior SD 6 dB, soft bound 4 m
  outside the node box): on the Open Day replay Android fixes went from a median 10.1 m to 2.6 m from
  the scanned card, iPhone unchanged (monad-knowledge study `2026-12-11-open-day-radio-hunt`,
  `validate_free_power.py`). Regenerate the fixture with that study's `fixture_free_power.py`.
- **Stored stops (since 2026-12-13):** a completed hold writes its median RSSI per node to
  `radio_fingerprints` (event `fingerprint`; fewer than 4 nodes is logged, not stored). The position
  arm matches what is heard now against the floor's stops (`Guidance\Fingerprints`, newest 20 per
  card, no match below 5 cards) and blends the match into the fix; the `hint` row then carries `fix`,
  `alpha` and `matched`. Seed a floor with `app:live:fingerprints:import <file> --apply` (replaces
  that floor's seed rows only). Parity fixture `tests/fixtures/live/fingerprints.json`, regenerated
  by the same study's `fixture_fingerprint.py`. A test that truncates `quest_live_runs` must list
  `radio_fingerprints` too (it references the run).
- **Capability `quest.live.v1` is strict**, as `observe.room_sweep.v1` is: withheld from the listing
  and refused at start when the handset declares nothing, because an older build draws the step as
  an instruction card.
- **Reading a run afterwards (2026-11-26):** MCP `lab_live_runs` lists runs (engine, quest, recordings,
  event counts) and `lab_live_events` returns one run's timeline by run, enrollment or recording id,
  with `kinds` / `exclude_kinds` filters. The radio hunt's `hint` rows are the only continuous position
  trace of a player (the quest runs with tracking off, `live_sightings` lives 900 s). The final state is
  returned only with `include_state`, because it holds the count answers.
- Quests without a live step do not touch any of this.

## The recording-session register (IP-149)

`lab_sessions` is one row per session the app uploaded — the register behind
`datasets/monad-app-sessions/`. **Written by the upload path, never by a form**: `S3Controller`
upserts a row on every accepted artefact (`INSERT … ON CONFLICT DO UPDATE SET artefacts =
artefacts || excluded.artefacts`, because ten handsets flush concurrently) and completes it when
`metadata.json` arrives, resolving the sidecar's `identity.enrollment_id`, `identity.quest_id` and
`environment.handset.handset_id` to rows **only when they exist**. `completed_at` is set once; a
replayed sidecar does not move it. The whole sidecar is kept as `jsonb`. **NOT the ground-truth
session**: `ground_truth_scans.lab_session_id` is the event the phones stamp on scans, and a scan
joins a recording session only through `recording_session_id`. Sessions uploaded before 2026-09-04
enter the register through `app:lab-sessions:backfill` (idempotent, one-shot, doubles as the
reconciler):

```bash
docker exec -it monad_api php bin/console app:lab-sessions:backfill --dry-run   # list, write nothing
docker exec -it monad_api php bin/console app:lab-sessions:backfill             # every session on S3
```

## Management interface (`/admin`)

**The console** (a Vue 3 SPA, since 2026-12-11 the only admin; EasyAdmin, its CRUD pages and the
Symfony Form component were removed that day). Session-authenticated, `ROLE_SUPERADMIN` only.
**Published on the public Internet since 2026-09-18** at `https://api.monad.dubec.dev/admin`, by the
researcher's decision; the vhost 404'd it until then. The login form is the only gate. Since
0.3.1 (2026-12-29) `login_throttling` on the `admin` firewall refuses after 5 failures per account and
client IP in 15 minutes, and after 25 per client IP. Since 0.4.0 `/api/auth/login` has the same
per-account limit and 100 failures per client IP (a room of participants shares one address), and
answers 429 `AUTH_015` with `Retry-After`.

| Path | What |
|---|---|
| `/admin/login` | `templates/security/login.html.twig` (own page): `_username`, `_password`, `_csrf_token` (intention `authenticate`, `config/packages/csrf.yaml`), `_target_path` = the page the firewall saved (`SecurityController::returnPath`, admin pages only, never `/admin/api`). |
| `/admin` | 302 to `/admin/console/`. |
| `/admin/console/*` | The SPA shell (`ConsoleController`, `templates/admin/console.html.twig`). |
| `/admin/api/*` | Its JSON API: `ConsoleApiController` (Today, People, runs, recordings, handsets, event, search) and `ConsoleAdminController` (stats, devices, passes, notifications, signups, account edit, settings, lab, quests). |
| `/admin/print/*` | `PrintController`: pass QR and A4 poster, placement sheet (`templates/print/placements.html.twig`, `public/admin-placements.css`), marker SVG, signups CSV. |
| any other `/admin/…` (GET) | `LegacyAdminRedirectController`: a classic address (`/admin/runs/enrollments/{id}`, `/admin/people/{id}`, `/admin/access-pass`, `/admin/lab/…`, …) 302s to its console page, anything unknown to Today. Declared at priority −10 so it never shadows the routes above. |

The tailnet path still exists and is unchanged: `http://monad-api.monad.internal/admin`
(`intranet_services` in the monad-knowledge inventory). Prefer it when you want the IP-149 walk
figures, which load from `monad-web.monad.internal` and therefore render only on the tailnet.

Accounts come from the console, never from an endpoint — `/api/auth/register` can only mint
`ROLE_USER`, because an endpoint that could grant `ROLE_SUPERADMIN` would be a privilege-escalation
surface open to the world:

```bash
docker exec -it monad_api php bin/console app:user:create you@stuba.sk --admin
```

What is editable is a deliberate line, not an oversight:

| Section | Write access |
|---|---|
| Ground-truth scans, conflicts, step completions, skip records | **none** — device-reported measurement. A scan is never overwritten and a conflict is never reconciled (E3); an admin screen that could "fix" a row would make both unenforceable, invisibly, months before anyone reads the data. |
| Lab bundle | **read-only** — Ansible renders it and bind-mounts it read-only, so an edit here would be reverted by the next run while appearing to have worked. |
| Users | **People (console `/people`, desk since 2026-11-23)**: one list over accounts and beta signups (tabs: needs an account, waiting for approval, participants, guests, operators, closed) and one person page (results, quests, runs, activity, recordings, phones, access, signup notes, Edit account: e-mail, name, status, roles, anonymise; never on yourself). **Create account** on a signup row (`App\Join\AccountProvisioner`) makes an `active` account with a generated password (`xxxx-xxxx-xxxx`, no ambiguous characters), moves the signup new → invited → registered through `BetaSignupLinker`, sets cohort `beta`, and reuses a pending account with the same lower(email). The POST answers with the invitation page (private, no-store): the plaintext exists only there, never in a URL, flash or table. "New password + invitation" on the person page does the same for an existing account. Approve / hold / switch off is the access control on the list and person page. Edit + anonymise. No hard delete: `softDelete()` scrubs identity in place and leaves the pseudonymous scans countable. **Approval (2026-10-22):** `POST /api/auth/register` still makes an account `active` only for an `invited` signup and `pending` otherwise (login 403 `AUTH_009`). The participant changes the password in the app (My account → Change password, `POST /api/auth/password`); nothing forces it. 8–255 characters on every path. |
| Quests and steps | the console quest editor (`/quests/{name}`): typed per-step fields from `App\Quest\Schema` (`/admin/api/quests/schemas`; dotted names such as `features.broadcast` are paths into the config), Raw JSON, import and export, saved through `LabTools::questWrite`/`questUpdate`, the MCP code path, so the console, `lab_quest_write` and `POST /api/admin/quests` refuse the same config. **One quest per name, versioned in place (2026-10-15):** `quests.name` is unique, every changed step set goes through `App\Quest\QuestRevisionWriter`, which bumps `quests.revision` and appends the full set to `quest_revisions`; each enrollment records `quest_revision`. A run quest stays editable (each completion keeps its own `step_snapshot`); there is no Duplicate. `POST /api/admin/quests` only creates and answers 409 on a taken name. Raw JSON only behind the Advanced toggle. |
| Enrollments | status only, no NEW, **no DELETE** (2026-10-23: it cascaded into step completions and left the recording, scans and artefacts behind unmarked). State control on the console run page (`POST /admin/api/runs/{id}/status`) and MCP `lab_run_status`, both through `App\Admin\RunControl` → `QuestEnrollment::changeStatusByOperator`: only the status moves; `completed` is refused when `completion_received_at` is NULL, because the cooldown query orders by that column DESC and PostgreSQL sorts NULL first. |
| Quarantine (runs) | `quarantined_at` + `quarantine_reason` on `quest_enrollments` and `lab_sessions` (Version20261023120000, CHECK keeps the pair together). Set and released on the console run and recording pages and through MCP `lab_run_quarantine` / `lab_run_release` (all through `RunControl`); nothing recorded is changed or deleted. **Run notes (2026-12-11):** `run_notes` is append-only history on a run or a recording (kind `note|quarantine|release|state`, source `console|mcp`, author). Quarantine, release and state changes write their note in the same transaction; a free note comes from the console or MCP `lab_run_note`; `lab_run_notes` and `lab_runs` (`notes`) read them. Nothing edits or deletes a note. A recording is out of the study when it OR its enrollment is quarantined: `lab_runs` hides those by default and reports `quarantined_hidden`, `include_quarantined: true` lists them with `quarantine {at, reason, by}`; `lab_session_references` carries `quarantined`. First use: the App Store reviewer's demo account. |
| Placement mirror (`lab_placements`) | **none from the admin** — written only by the MCP tool `lab_placements_write` from `monad-knowledge lab placements-export`; PostGIS is the position of record and this database cannot see it. |
| Notifications | compose and schedule (`App\Admin\NotificationDraft` holds the rules: title ≤120, body ≤4000, an open quest only, deep link only `/d/<slug>` or `/m/<CODE>`, a future schedule, an expiry after the send); **nothing editable after send**; a scheduled one can be cancelled. |
| Fleet nodes (`devices`) | create and edit on the console Devices → Nodes tab (slug, label, location, active), validated on the entity. Devices → Phones lists the handsets seen in the time range, by model. |
| Beta signups | status changes (invited, declined, withdraw = scrub in place), notes, CSV export. Rows are created by `POST /join` only. |
| Recording sessions | **none** — written by the upload path, except the quarantine pair and notes above (SQL in `LabSessionRepository`, the entity is read-only). |
| Handsets | `label` only — an operator note next to a machine string. Everything else is what the phone reported. No NEW, no DELETE (`ON DELETE RESTRICT` from enrollments). |

**The console pages.** Navigation: Today and Event day on top; Study (Runs, People, Devices);
Content (Quests, Access passes, Notifications); Instrument (Lab: fleet vitals, arming matrix,
placements, ground-truth sessions, lab bundle; Settings). Run, recording and handset pages carry the
sidecar block by block, artefacts with 15-minute presigned links, walk figures, seals, ground truth
and the note history; they read through `App\Admin\RunPages` and write through `App\Admin\RunControl`.
**One time range for every page** (`TimeRange`: presets today, 24h, 7d, 30d, 90d, all, or from/to in
admin time; half-open; kept in the URL as `?range=` or `?from=&to=`); a range that does not end now
stops the auto-refresh. Charts are the console's own SVG (`TimelineChart`, `Bars`), each with a
legend, a table toggle and a "How to read" line; `App\Admin\ActivityStats` buckets by hour up to two
days, else by day. Live auto-refresh pauses while the tab is hidden; Ctrl/⌘ K opens a palette over
pages and records. Every clock is the stored instant in `MONAD_ADMIN_TIMEZONE` (default
`Europe/Bratislava`) with the zone beside it, never the browser's zone.

**Build and API.** Source `assets/console/` (Vite, TypeScript); the Dockerfile's `console` stage
(official `node` image) builds it into `public/console/`, which is gitignored and holds code only:
nginx serves `public/` without auth. A missing build answers 503 with a sentence. `/admin/api/*` is on
the session firewall, not the JWT `/api` one; `App\Security\AdminEntryPoint` answers a JSON 401 there
and keeps the redirect for pages. Writes need the session CSRF token `console` in `X-Console-Csrf`; a
generated password exists only in that response, `no-store`. Shared read models: `TodayReport`
(attention items, each with a console path), `PeopleDirectory`, `EventDayReport`, `LabPages`. Local
work: `npm ci && npm run build` in `assets/console/`; the dev compose runs `php -S` under
`opcache.validate_timestamps=0`, so restart `monad_symfony` after a PHP change.

**"Waiting for an account" has one definition (2026-12-11).** `BetaSignupRepository::findAwaitingAccountIds`:
a `new`/`invited` signup with no `user_id` and no account with the same lower(email). Today counted
raw `new`+`invited` until then and production showed "3 signups waiting" over an empty "Needs an
account" tab.

**Invitations (2026-11-23).** No meeting: the operator pre-creates the account and emails the
TestFlight link (`InvitationDraft::TESTFLIGHT_URL`), the sign-in e-mail and the generated password.
`App\Join\InvitationDraft` renders `templates/join/invitation.txt.twig` (Slovak; Android signups
get the APK link instead of TestFlight, unsure signups get both) and needs the plaintext password as
an argument, so a message exists only in the response that set the password. The console's
credentials panel offers Open in Mail (mailto with the edited text), Copy, and a `.eml` data
download (X-Unsent, Apple Mail Message → Send Again). There is no SMTP transport.

**The walk figures come from monad-knowledge web, not from here.** The reduction that draws a walk
lives in `monad_knowledge.walk`; re-implementing it in PHP would be a second reduction. The admin
embeds `<img>` tags pointing at `/internal/walk/{participant}/{session}/{view}.png` on
`monad-web.monad.internal:8083`, signed by `App\Service\WalkFigureUrlSigner`
(`HMAC-SHA256(key, "{participant}/{session}/{view}|{floor}|{exp}")`, one-hour expiry). The operator's
BROWSER fetches them over the tailnet; this container never does. Two env vars, both rendered by
`roles/monad_api`: `MONAD_WEB_INTERNAL_URL` (the tailnet name) and `MONAD_WALK_FIGURE_KEY`
(`vault_walk_figure_signing_key`, the same variable monad-web's `.env` gets). Both empty = figures
off and every table unaffected; the page prints one sentence. The `site` figure (mesh registered to
the floor) also needs `floor` in the lab bundle.

## Ground truth (the people channel)

Every other stream counts *phones*. This one counts *people* — it only advances when a human points
a camera at a code taped to a doorframe — and phone-vs-person bias is itself the quantity a later
experiment sets out to measure, so the two must never be derived from each other.

The wire fields are the pre-registered `ground_truth.tsv` columns verbatim, in snake_case
(`mono_ns, wall_ms, lab_session_id, participant_token, zone_id, direction, site, scan_nonce,
recording_session_id`) — deliberately unlike the camelCase quest DTOs, so one spelling runs from the
printed code through SQLite, TSV, this API and the analysis join.

- **Idempotency** is a `UNIQUE` index on `scan_nonce`, not application-level checking. Ten to twelve
  handsets each re-upload their complete set on every flush, concurrently. Duplicates keep the
  earliest `mono_ns`.
- **Contradictions** — same nonce, different `(participant_token, zone_id, direction)` — are
  pre-registration exclusion **E3**. The stored row is never overwritten; the refused claim is
  persisted to `ground_truth_conflicts` and surfaced in the aggregate, because the only moment a
  human can still find out what happened is while the session is running. Logged, never reconciled
  by judgement.
- **Privacy posture is count-without-identify.** `participant_token` is an opaque pseudonym. There
  is no foreign key to `users`, so a join from a scan to an account is not expressible in the
  schema. No names, e-mails, MACs or device identifiers are accepted, stored or returned.

Occupancy is reported two ways because they disagree informatively: `checked_in` (per participant,
latest scan wins — idempotent under a double tap) and `net_sum` (the literal cumulative sum the
pre-registration defines). At room level, `overall.checked_in` counts each participant once by their
latest scan anywhere, while `overall.zone_sum` adds the zones; the gap is exactly the set of people
who entered a new zone without scanning out of the old one.

## Tests

```bash
docker compose up -d postgres
cd backend/monad-backend
APP_ENV=test php bin/console doctrine:database:create --if-not-exists
APP_ENV=test php bin/console doctrine:migrations:migrate --no-interaction
php vendor/bin/phpunit
```

Integration tests run against a real PostgreSQL on purpose: the idempotency guarantee *is* a unique
index, and a double that returns whatever it was told cannot fail the way the database can.

## Versioning (since 2026-12-13)

`backend/monad-backend/VERSION` (one line, `X.Y.Z`) is the only place the release version lives;
`GET /api/health` reports it. `CHANGELOG.md` at the repository root has one entry per version and
the rules for major, minor and patch. Bump once per batch of server changes (src, migrations, config,
templates, the console bundle, composer files, the Dockerfile), never for tests or docs alone. A
pushed tag `X.Y.Z` makes the Docker workflow publish `ghcr.io/monad-wireless/monad-backend:X.Y.Z`.
In monad-knowledge the `backend-version-bump` skill holds the procedure.

## Lab bundle

`config/lab/lab.json` (gitignored; `lab.example.json` is the shape). Operator-authored, not a
Doctrine entity — it describes physical reality and is edited next to the hardware. See
`config/lab/README.md` for the fields that are easy to get wrong (`collector.host` must be a
literal IPv4; iOS monitors at most 20 beacon regions).

**In production this file is generated.** Ansible renders it from
`monad-knowledge/infra/ansible/inventory/group_vars/control.yml` → `monad_api_lab_bundle` (plus the
`telemetry` merge below) and bind-mounts it read-only, so a hand edit on the server is reverted by
the next `monad-api.yml` run while appearing to have worked. The copy in this repo is the local
development one.

**Three blocks are deliberately empty, as of bundle version 3 (2026-08-22).** `access_points`,
`collector.host` and `traffic_profiles` all described the 2.4 GHz `hostapd` soft AP that was switched
off fleet-wide on 2026-08-11 (0.62 Hz delivered against monitor-mode injection's 24.79 Hz — forty
times worse). On 5 GHz no node runs an AP: the capture driver keeps LAR off, and in that state the
AX210 firmware refuses one (a LAR-on AX210 AP worked on 2026-12-02, but is not deployed; see
`config/lab/README.md`). So today there is nothing for a phone to associate to, therefore no reachable collector
and no commandable pace — the app gates the illuminator role off on exactly those fields, and
**a `connect_to_ap` quest step would block a run on an association that cannot happen**.
`beacons.zones` is empty for a different reason again: the anchors are not yet reflashed to iBeacon
or surveyed. `README.md` in that directory carries the full reasoning.

**IP-133 — the bundle carries a `telemetry` block, and this API does not own it.** It names the
public OTLP endpoint handsets ship instrument health to, plus the basic-auth credential for it.
The phone posts **straight to Alloy**; nothing about that data path passes through here. This
endpoint only *delivers the credential*, because the bundle is already authenticated and an app
binary is readable — so a compiled-in secret would be a published one. (The original wording here
said the bundle "already carries AP passwords". It does not any more: `access_points` is empty,
which makes this block the only secret in the bundle rather than one more.)

Ansible renders the block from `vault_handset_telemetry_password`, the same variable that
writes Alloy's htpasswd, so the two cannot disagree about the value. Rotating means running
both `control_plane.yml --tags telemetry` and `monad-api.yml`. See
`monad-knowledge/docs/HANDSET-TELEMETRY.md`.

## Legal pages

- Terms & Conditions: `/terms`
- Privacy Policy: `/privacy-policy`
