# Homie

[![CI](https://github.com/loki495/homie/actions/workflows/ci.yml/badge.svg)](https://github.com/loki495/homie/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/loki495/homie/graph/badge.svg)](https://codecov.io/gh/loki495/homie)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg)](LICENSE)

A self-hosted, configurable homepage/dashboard for home lab services — cards for each
service or module, grouped and reorderable, with live output widgets (CPU/mem/disk,
custom commands) and optional API integrations for common self-hosted apps (the *arr
stack, nzbget, etc).

Built to be **distributable**: no service, machine, or credential is hardcoded anywhere
in the app. Everything — services, machine targets, output-card commands, API
connections, card order, and groups — is user-configured data, not code.

**Live demo:** <https://homie-demo.ac495.net> — sample data only; the login page pre-fills the shared demo credentials, and each visitor gets a private copy of the data.

## Screenshots

| Light | Dark |
| --- | --- |
| ![Dashboard, light mode](docs/screenshots/dashboard.png) | ![Dashboard, dark mode](docs/screenshots/dashboard-dark.png) |

Shown with a small set of sample cards (`php artisan db:seed --class=DemoDashboardSeeder`) — a
real dashboard fills in with whatever services you configure.

## Stack

- Laravel 13
- Livewire 4 (single-file components) + Alpine.js (bundled with Livewire)
- Tailwind CSS v4 (via `@tailwindcss/vite`)
- Flux UI (free tier) for form/button components
- SQLite
- Docker Compose for local development and deployment

## Features

- Service cards that open the linked site on click, each with an optional icon — paste
  any image URL, or search recognized self-hosted apps (sonarr, plex, etc.) against the
  free homarr-labs/dashboard-icons index for a one-click suggestion, with a Heroicons
  fallback (generic folder/router/link-shaped icons) for anything not app-branded
- Dark mode, following your system preference or toggled manually
- Docker service discovery: save a scan target (name + host) in the **Discovery** tab of the Manage sidebar, run a manual
  scan against its Docker Engine API (or `docker ps` over SSH), and turn discovered
  containers into cards. Prefers a container's Traefik `Host()` label for the URL when
  present, so services with no host-published port are still discovered correctly.
  Falls back to the image's declared `EXPOSE` port for `--network host` containers,
  which never show a port mapping otherwise — and still surfaces them with a bare host
  URL (no port) when the image declares none at all, rather than dropping them
- Manual custom links for anything discovery doesn't cover
- Editable "output" cards: user-defined shell commands (local or remote, e.g. via SSH),
  run non-blockingly on page load and optionally on an auto-refresh interval you set per
  card (5s and up), rendering raw output (disk space, load, etc.).
  If a command SSHes into a saved machine, that machine needs a key saved in the
  **Discovery** tab first — saving one auto-syncs it to `storage/ssh/{machine-name}` for the command to
  use (e.g. `-i /var/www/html/storage/ssh/media`); commands referencing a machine with
  no saved key will fail with a permission-denied error
- "Trigger" cards: the same kind of shell command, but run only when you click a
  confirmed **Run** button, never on load or on a timer. Disabled in demo mode
- API-connected cards for services with an API — Sonarr and Radarr show series/movies,
  missing, and queue counts, plus a "Recently downloaded"/"Recently deleted" list; Prowlarr
  shows enabled indexers, grabs, and failures; Bazarr shows missing subtitle counts; NZBGet
  shows download speed, status, remaining size, and the name of the file currently
  downloading. API key or username/password auth, whichever the service needs.
  Clicking the card opens the service, same as a link card. A generic fallback covers
  any other API with a plain reachability check
- Drag-and-drop reordering for both cards and groups in Arrange mode (native HTML5 drag,
  batched into a single save on drop). Up/down arrow buttons remain alongside it as a
  fallback, since native HTML5 drag doesn't work on touch devices
- Expandable/collapsible groups ("folders") of cards
- Category filter chips above the dashboard (shown when there is more than one
  category); filtering happens in the browser
- Backup: export the whole config (groups, cards, scan targets) as one JSON file, and
  restore from it later or on a new box. API keys, passwords, and SSH private keys are
  never included in the export — re-enter those after a restore. Only version-1 backups
  containing the groups, ungrouped cards, and machines lists are accepted; invalid
  files leave existing configuration untouched. Individual invalid rows are still
  skipped with warnings. Importing replaces
  everything currently configured, it doesn't merge

## Major implementation decisions

Longer write-ups of the harder problems are in [docs/engineering-notes.md](docs/engineering-notes.md).

- **Discovery prefers a container's Traefik label over its published port.** An earlier
  version required a host-published port even when a Traefik `Host()` label was present,
  which silently dropped every container only reachable through Traefik's internal
  Docker-network routing — the common case when only the reverse proxy itself publishes
  ports. Label-first ordering is now load-bearing; see `app/Support/Discovery/MachineDiscovery`.
- **Host-network containers get an `EXPOSE`-port fallback, not a dropped result.**
  `docker ps`/`/containers/json` report empty ports for `--network host` containers, so a
  real scan was silently missing things like Home Assistant and ESPHome. Discovery now
  falls back to the image's declared `EXPOSE` port, and — for images that declare none —
  still surfaces the container with a bare host URL rather than dropping it. A hardcoded
  per-image default port was considered and rejected as exactly the kind of
  lab-specific special-casing this project's distributability rule forbids.
- **Config export never includes secrets.** Backup/restore (`app/Support/Config/ConfigExporter`
  and `ConfigImporter`) walks the whole config into one JSON file, but API keys, passwords,
  and SSH private keys are replaced with a boolean (`has_api_key`, etc.) rather than
  exported — a JSON backup is far more likely to end up copied or committed somewhere
  by accident than the SQLite file it's backing up.
- **Card icon/name render eagerly; only fetched content is lazy-loaded.** Output/API cards
  are lazy-loaded Livewire components so a slow shell command or HTTP call doesn't block
  first paint — but the icon and name are plain, already-loaded `Card` attributes, so they
  moved out into an eagerly-rendered Blade partial instead of sitting behind the same
  lazy boundary as the fetch itself.
- **A single hand-rolled login, not a package.** Homie has no per-user data model —
  cards/groups/machines aren't owned by anyone — so Breeze/Fortify-style registration,
  profile management, and password-reset-by-email would all be scaffolding for
  something the app can't actually use. Auth is one Livewire login form against the
  `web` session guard, gated by `app/Http/Middleware/RequireAuthentication`, plus
  `php artisan homie:make-admin` to create or reset the one credential that matters.
  The public demo deployment goes through this exact same login rather than a
  separate mechanism — its shared, publicly-known credentials are provisioned
  automatically and pre-filled on the login page itself.
- **Fixing the cause instead of the symptom, for CSRF inside an iframe.** This dashboard
  is meant to be embeddable (e.g. in a Home Assistant dashboard), a different-origin
  iframe — which meant no session cookie under the default `SameSite=Lax`, hence no CSRF
  token, hence every POST failing. An earlier fix waived CSRF for requests from private/
  reserved IP ranges, which turned out to be exploitable: combined with `trustProxies(at:
  '*')`, an attacker-controlled `X-Forwarded-For` header could spoof a private IP and
  bypass CSRF entirely. The actual fix was two `.env` settings
  (`SESSION_SAME_SITE=none` + `SESSION_SECURE_COOKIE=true`) so the session cookie itself
  survives the cross-origin embed — removing the need for any exemption. Laravel's normal
  CSRF check now runs on every request, strictly more protection than the workaround it
  replaced, not less. Embedding is opt-in on the framing side too: every response sends
  `Content-Security-Policy: frame-ancestors 'self'` unless `HOMIE_FRAME_ANCESTORS` lists the
  embedding origin(s), so a stranger's page cannot frame the dashboard (clickjacking) even
  once the cookie settings allow cross-site sessions.

## Production deployment

For a self-hosted installation, use the production Compose file, which binds Apache to
loopback so that the dashboard has no direct public port:

```bash
cp .env.production.example .env.production
# set APP_URL to the public HTTPS URL, then generate a unique application key:
docker compose --env-file .env.production -f docker-compose.production.yml run --rm --build --entrypoint php app artisan key:generate --show
# paste the generated key as APP_KEY in .env.production
docker compose --env-file .env.production -f docker-compose.production.yml up -d --build --wait
docker compose --env-file .env.production -f docker-compose.production.yml exec -u www-data app php artisan homie:make-admin
```

Configure an HTTPS reverse proxy on the same host to forward the chosen public
hostname to `http://127.0.0.1:8090`. Do not change the loopback bind to `0.0.0.0`
or publish the port directly to the internet. Every page still requires the
admin login created above; Homie has no registration route and ships no default
private-installation credentials. Keep the persistent Docker volumes in backups:
they contain the SQLite database, session data, and encrypted SSH/API credentials.
Back up `.env.production` too, especially `APP_KEY`: without that key, encrypted
credentials in a restored database cannot be decrypted.

The production Compose file builds the application image from this checkout. Set
`HOMIE_IMAGE` to a trusted image reference if you maintain your own image registry.

### Backups, upgrades, and lost keys

All persistent state is the `homie-storage` volume plus `.env.production`. To back up
the volume, stop the stack so SQLite is not mid-write:

```bash
docker compose --env-file .env.production -f docker-compose.production.yml stop
docker run --rm -v homie-production_homie-storage:/data -v "$PWD":/backup alpine \
  tar czf /backup/homie-storage-$(date +%F).tar.gz -C /data .
docker compose --env-file .env.production -f docker-compose.production.yml start
```

To restore, stop the stack, extract the archive into the volume with
`tar xzf /backup/<file> -C /data` in the same `docker run` form, and start it again
with the original `APP_KEY`.

To upgrade, take a backup, check out the release tag you want, and rebuild. The
container runs pending migrations on start:

```bash
git fetch --tags && git checkout <tag>
docker compose --env-file .env.production -f docker-compose.production.yml up -d --build --wait
```

If `APP_KEY` is lost, stored SSH keys and API credentials cannot be decrypted. Set a
new `APP_KEY`, sign in, export the configuration from the Backup tab, import that same
file, then re-enter the SSH keys and API credentials: the export never includes
secrets, so the import replaces the undecryptable ones with empty fields.

## Local development

For development work, use the local development Compose setup. Requires Docker. Nothing
external is required — `docker-compose.yml` has no dependency on a pre-existing network
or any other host-specific setup.

```bash
git clone https://github.com/loki495/homie.git
cd homie
docker compose up -d --build
docker exec -u www-data homie-app composer setup   # composer install, .env, APP_KEY, migrate
docker exec -u www-data homie-app php artisan homie:make-admin  # create your login
docker compose run --rm vite npm install           # first time only
docker compose run --rm vite npm run build
```

The `homie-vite` dev server starts with `docker compose up` before `npm install` has run, so
it restarts in a loop (and shows unhealthy in `docker ps`) until the install step finishes.
That is expected; it settles on its own afterwards.

The dev container assumes your host user is UID 1000 (it creates `www-data` with that
UID so bind-mounted files stay yours); on another UID, adjust `docker/setup-dev-container.sh`.

Site: http://localhost:8090 (override the host port with `APP_PORT` in `.env` if
8090 collides with something else already running)

`homie:make-admin` prompts for an email and password (or accepts `--email`/
`--password`/`--name` for a non-interactive setup) and is also how you reset the
password later — it's an upsert by email, not a one-time bootstrap step. There's
exactly one login for the whole dashboard; homie has no per-user data model, so a
full user-management system would be scaffolding nothing here actually needs.

`.env.example` ships with `APP_DEBUG=false` — flip it to `true` locally if you want
Laravel's debug error pages while developing, but leave it off anywhere the dashboard
stays running day-to-day: an exception thrown before the login check runs (a bad
request, a misconfigured `.env`) would still render a debug page — full stack trace,
file paths, query bindings — to anyone who can reach the app at all, logged in or not.

### Testing and code quality

Run from the host — these wrap `docker exec` into the `homie-app` container, so they need
PHP and Composer installed on the host. With Docker only, run the same tools inside the
container, e.g. `docker exec -u www-data homie-app composer pest`.

```bash
composer pest         # run the test suite (Pest)
composer pest:browser # real-browser smoke tests (Pest + Playwright, separate image)
composer pint         # code style (auto-fix)
composer phpstan      # static analysis (level 6)
composer rector       # modernization suggestions (dry-run only)
composer rector:apply # apply rector changes (review the diff first)
```

`pest:browser` runs in its own `app-test` Docker service (`docker compose --profile
test ...`) rather than in `homie-app` — it needs Node.js and a Chromium binary that
have no business being baked into the image that serves the app.
It builds on first run (~1–2 minutes, mostly downloading Chromium); after that
it's fast. GitHub Actions runs all three suites — Pest, the frontend build, and the
browser suite — on every push to `main` and every pull request; see
`.github/workflows/ci.yml`.

### Ownership note

Commands that write files inside the container should run as `www-data` (UID 1000,
matching the host user) to avoid root-owned files on the bind mount:

```bash
docker exec -u www-data homie-app <command>
```

The composer script wrappers above already do this. If you run `docker exec` directly
as root and end up with permission errors editing files afterward, fix ownership with:

```bash
docker exec -u root homie-app chown -R 1000:1000 /var/www/html
```

### Optional: Traefik hostnames and Cloudflare Tunnel

This repo doesn't ship any Traefik network or routing — the steps above are enough on
their own. If you do run a Traefik instance and want nicer hostnames instead of the
published port (this extends the local development Compose file above):

```bash
cp docker-compose.override.yml.example docker-compose.override.yml
# edit the hostnames inside it, then:
docker compose up -d --build
```

`docker compose` auto-merges `docker-compose.override.yml` (gitignored, never
clobbered by a `git pull`) on top of `docker-compose.yml`, so nothing in the tracked
compose file needs hand-editing. That routing lives entirely in your own Traefik
config; nothing in this repo assumes or ships one.

An optional Cloudflare Tunnel deployment can expose the dashboard at the
`APP_URL` hostname. Set `STATIC_ASSET_HOSTS` to the externally exposed hostname
so remote requests use the built Vite assets instead of exposing the
development server. Run `npm run build` after frontend changes intended for
remote access.

## Shell command execution

Output and trigger cards run the command text you configure, exactly as written, through `sh`
inside the app container. Trigger cards run only on a click of their **Run** button:

- **When:** when the dashboard renders the card, then every N seconds while the page
  stays open if the card has a refresh interval. Nothing runs while no one has the
  dashboard open, and a run that would overlap one still in progress for the same card
  is skipped (the last output is shown instead).
- **As whom:** the web server user (`www-data`) in the app container, with the app's own
  file access, which includes the SQLite database and the SSH keys synced to
  `storage/ssh/`.
- **Remote machines:** there is no separate remote mode. Write the `ssh` call into the
  command, using the key synced for a machine saved in the **Discovery** tab, e.g.
  `ssh -i /var/www/html/storage/ssh/nas user@nas.lan df -h`. That part then runs as the
  SSH user on the remote machine.
- **Output:** stdout is shown; when stdout is empty, stderr is shown instead. The exit
  code is recorded with it.
- **Timeout:** 10 seconds. A longer command is stopped and the card shows "Command timed
  out after 10s."

Anyone who can sign in can run any command with that access, so treat the admin login
like shell access to the container, and only give Homie SSH keys for accounts whose
permissions you are comfortable exposing that way. See [SECURITY.md](SECURITY.md).

SSH host keys are not verified: discovery over SSH connects with
`StrictHostKeyChecking=accept-new` and discards `known_hosts`, so the first (and every)
connection trusts whatever answers. Only point it at machines on a network you trust.
Output-card commands use whatever `ssh` options you write yourself.

## Owner auto-login (optional)

Off by default. For a single-owner deployment you can skip the login page for yourself with three `.env` settings:

| Variable | Effect |
|---|---|
| `AUTO_LOGIN_EMAIL` | An existing account to sign in as. It is never created. In demo mode it defaults to the shared demo admin. |
| `AUTO_LOGIN_LAN=true` | Signs that account in for requests that carry no Cloudflare edge header (`CF-Connecting-IP`/`CF-Ray`) and come from a private address. |
| `AUTO_LOGIN_OWNER_EMAIL` | Signs it in when Cloudflare Access itself reports that email (`Cf-Access-Authenticated-User-Email`). |

`AUTO_LOGIN_OWNER_EMAIL` trusts the plain `Cf-Access-Authenticated-User-Email` header and does not verify `Cf-Access-Jwt-Assertion`, so every route to the origin, including any other tunnel hostname, must pass through Cloudflare Access; anything that can reach the app without it can forge that header.

Only enable `AUTO_LOGIN_LAN` when nothing but your tunnel and your LAN can reach the app (no public port-forward), since that is what makes "no Cloudflare header" mean "on the LAN". Never combine it with the same-host reverse-proxy setup in [Production deployment](#production-deployment): the proxy reaches the app from a private address and adds no Cloudflare header, so every internet visitor would be signed in as the owner. `X-Forwarded-For` is never trusted, because a client can append to it. Apply a change with `docker compose up -d`; a plain image pull keeps the old environment. See `AutoLoginForTrustedRequests`.

## Passkeys (optional)

Passkey (WebAuthn) sign-in is on by default and is off in demo mode. Set `HOMIE_PASSKEYS=false` to remove the login button, the **Security** tab and every passkey route.

1. Run `php artisan migrate` (adds the `passkeys` table; the production image does this on boot).
2. Set `APP_URL` to the exact https URL you browse to. A passkey is bound to that host, and browsers only allow WebAuthn on https (or `localhost`).
3. Behind a reverse proxy, set `TRUSTED_PROXIES` to the proxy's address or CIDR (for example `127.0.0.1,172.16.0.0/12`) so the forwarded https scheme and host match `APP_URL`. Unset or blank keeps the previous behavior of trusting every proxy.
4. Sign in with your password, open **Manage > Security** (the `/security` page) and choose **Add passkey** from that same URL. Adding or removing a passkey asks for your password again after a few hours.

## Current limitations

- A single shared admin login gates the whole dashboard (see `homie:make-admin`
  above) — there's no per-user accounts, roles, or registration, since homie has no
  per-user data model to scope any of that to. Still put it behind your own reverse
  proxy/VPN for anything beyond a trusted LAN; this is one password, not a hardened
  perimeter.
- Docker discovery only understands the Docker Engine API and `docker ps` over SSH —
  no Kubernetes, Podman, or other container runtimes.
- Output cards run whatever shell command you configure with no sandboxing beyond
  the container it runs in; treat this the same as you would any other tool that
  runs arbitrary shell commands you wrote yourself.
- API integrations cover the *arr stack (Sonarr/Radarr/Prowlarr/Bazarr) and NZBGet —
  anything else falls back to a plain reachability check, not real stats.

## Contributing

Issues and pull requests are welcome; see [CONTRIBUTING.md](CONTRIBUTING.md).
