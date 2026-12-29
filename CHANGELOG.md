# Changelog

One entry per release. The version lives in `backend/monad-backend/VERSION` only; the image carries
that file and `GET /api/health` reports it as `version`. Nothing else holds the number
(`composer.json` has no `version` field, and keeps none).

Versions follow SemVer. While the series is 0.x:

| Change | Bump |
|---|---|
| Breaks an existing client: a route, field, MCP tool or capability token removed or renamed, a field's meaning changed, a migration that drops, renames or narrows what a client reads | minor, and the line starts **Breaking:** |
| New route, field, MCP tool, live engine or command, an additive migration, or a change in what the server computes or records | minor |
| A fix that changes no contract and no recorded data | patch |

1.0.0 comes when the researcher declares the API stable. A change in what the server records (for
example the solver behind the radio hunt's `hint` positions) is a minor bump even when no client
breaks: the version is how a game day's evidence names the server that produced it.

To release: after the merge, push the tag `X.Y.Z` (no `v`). The Docker build workflow publishes
`ghcr.io/monad-wireless/monad-backend:X.Y.Z` for it. Never reuse a version that was tagged.

Line prefixes: **Breaking:**, **Schema:** (a migration), **Recorded data:** (what the evidence
means from this version on), **Deploy:** (an operator step beyond the image).

## 0.4.0 — 2026-12-29

- `POST /api/auth/login` refuses password guessing: 5 failures per account and client IP in 15
  minutes, and 100 failures per client IP over all accounts (`login_throttling` on the `login`
  firewall, limits in `rate_limiter.yaml`). A refused sign-in answers HTTP 429 with `AUTH_015`, the
  wait in the message and in `Retry-After`. That status is new on this route, so this is a minor
  version. Only failures count. A correct password is also refused until the window ends.
- Test: `tests/Controller/ApiLoginThrottlingTest.php`.

## 0.3.1 — 2026-12-29

- The admin login (`/admin/login`, public since 2026-09-18) refuses password guessing: 5 failures
  per account and client IP in 15 minutes, and 25 failures per client IP over all accounts
  (`login_throttling` on the `admin` firewall). The login page shows Symfony's "Too many failed
  login attempts" message. `/api/auth/login` and `/mcp` are unchanged.
- Test: `tests/Controller/Admin/AdminLoginThrottlingTest.php`.

## 0.3.0 — 2026-12-19

- **Recorded data:** the start of a pooled quest draws uniformly among the routes that the account
  has completed the fewest times (`Quest::drawRoute($walked)`, monad-knowledge IP-187). Until this
  version the draw was uniform over the whole pool for every run. From this version on,
  `quest_enrollments.realised_steps` of one account's runs are not independent draws: after N
  counted runs the route counts differ by at most 1. A counted run is `completed` and not
  quarantined (`QuestEnrollmentRepository::findCountedRoutes`); `failed`, `abandoned` and open runs
  do not count. A quest without a pool is unchanged and costs no extra query.
- Tests: `tests/Entity/QuestRouteDrawTest.php`, `tests/Repository/CountedRoutesTest.php`,
  `tests/Controller/QuestStartRouteTest.php`.

## 0.2.0 — 2026-12-13

- **Recorded data:** `RadioModel::locate` solves for the phone's power offset as a third unknown
  (prior SD 6 dB, soft bound 4 m outside the node box), a port of monad-knowledge
  `lab_atlas.trilaterate_free_power`. From this version on, radio-hunt `hint` positions come from
  this solver. Replayed on the Open Day scans: Android median error 10.1 → 2.6 m, iPhone 1.80 →
  1.75 m (study `2026-12-11-open-day-radio-hunt`).
- **Recorded data:** a completed radio-hunt hold stores its median RSSI per node as a stop
  (event `fingerprint`). The position arm matches what is heard against the floor's stops
  (`Guidance\Fingerprints`: newest 20 per card, no match below 5 cards) and blends the match into
  the fix. `hint` rows gain `fix`, `alpha` and `matched`.
- **Schema:** `radio_fingerprints` (`Version20261213130000`), additive.
- Command `app:live:fingerprints:import <file> [--apply]`: replaces one floor's seed stops, keeps
  the live ones.
- `GET /api/health` reports `version`.
- Tests: parity fixtures `tests/fixtures/live/fingerprints.json` and new keys in `radio-model.json`;
  a test that truncates `quest_live_runs` lists `radio_fingerprints` too.
- **Deploy:** once after the image, seed the Open Day stops from monad-knowledge `infra/ansible`:
  `ansible-playbook playbooks/monad-api.yml --tags fingerprints`. Without a seed the blend stays off
  until five cards have stops from live games.

## 0.1.0 — 2026-12-13 (baseline)

- The state at commit `7a24a6a` ("Admin notifications"). Earlier history is in the git log; nothing
  before this entry carries a version.
