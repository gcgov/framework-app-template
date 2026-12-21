# Running and deploying this application

This template builds two container images from one context — **php** (PHP-FPM running the
application) and **nginx** (static assets, proxying everything else to php). They are tagged
together, so the pair can never disagree about which release it is serving.

A **Release** is one immutable image identified by content digest. Deploying and rolling back are
the same operation: point a host at a different digest and restart. Nothing is built, resolved, or
updated on a production host.

> Production topology — compose files, the Traefik stack, and secrets — lives in the **ops
> repository**, `gcgov/deploy`, not here. This repository builds Releases; the ops repository
> decides what runs.

---

## Local development

**[LOCAL-DEVELOPMENT.md](LOCAL-DEVELOPMENT.md) is the walkthrough** — bootstrap through a
signed-in request, with a troubleshooting table; the framework's
[local-development.md](https://github.com/gcgov/framework/blob/main/readme/local-development.md) has the rules behind it. The short
version:

```bash
cp .env.example .env                                          # what docker compose needs
docker compose build php
docker compose run --rm php vendor/bin/gf init --title="…"    # appends what config.json needs
# fill in the blanks in .env, then:
docker compose up --build
docker compose exec php vendor/bin/gf user:create --email=… --roles="User.Read,User.Write"
open http://localhost:8080/health
```

One `.env`, not two: docker compose interpolates `${HTTP_PORT}` and the CORS origins from `.env`
and never reads `.env.local`, so a compose variable put there is ignored silently.

The working tree is bind-mounted into the php container and opcache revalidates on every request
(`docker/php/conf.d/dev.ini`), so edits are live.

```bash
docker compose exec php vendor/bin/gf env         # does the configuration resolve?
docker compose exec php vendor/bin/gf cli:list
docker compose exec php composer ci
```

The compose stack runs MongoDB as a **single-member replica set**, not a standalone. That is a
correctness requirement: every write the framework makes runs in a transaction, which MongoDB
offers only on a replica set or a sharded cluster, so a standalone serves every read and fails
every write.

---

## Configuration

One committed `config.json`. Every `%env(...)%` reference in it is **required** — there are no
defaults, and a variable set to the empty string counts as unset. A production container that
forgets a variable fails to start and names it, rather than booting in some half-configured state.

```bash
vendor/bin/gf env --list      # what this application needs, and which are secrets
vendor/bin/gf env             # resolve it against the current environment
```

The full reference is `readme/environment-variables.md` in the framework.

---

## Secrets

Secrets reach a container as **files**, never as environment variables:

```jsonc
// config.json — the same file in every environment
"uri": "%env(secret:MONGO_URI)%"
```

`%env(secret:MONGO_URI)%` reads the file named by `MONGO_URI_FILE` when that variable is set, and
falls back to `MONGO_URI` otherwise. A developer sets `MONGO_URI` in `.env`; production sets
`MONGO_URI_FILE=/run/secrets/<app>/mongo_uri` and mounts the file. One config file, both worlds.

A `_FILE` variable naming a missing file is a **hard error**. It does not fall back to the plain
variable — that would silently substitute a stale environment value for a secret that failed to
mount, which is the failure you would least want to happen quietly.

Why files rather than environment variables: a value in the environment is visible in
`docker inspect`, readable from `/proc/<pid>/environ`, and inherited by every child process. A
mounted file is none of those things.

**Where the values come from.** Encrypted with SOPS in `gcgov/deploy`, against an Azure Key Vault
key — one vault per Zone — plus an offline break-glass key. An operator decrypts on their own
workstation and provisions the files to the host — a step deliberately separate from deploying, so
no host holds a decryption key and CI never sees a secret. See
`gcgov/deploy docs/adr/0001-secrets-never-decrypt-in-ci-or-on-hosts.md`, and
`gcgov/deploy docs/adr/0004-azure-key-vault-per-zone-for-deployment-secrets.md` for why Azure Key Vault.

### The two variables that differ by side

`.env` is read by both the host `gf` CLI and the php container, and two variables cannot hold one
value correct for both. Both are pinned in `docker-compose.yml`'s `environment:` block, which wins
over `env_file:`, so `.env` carries the host's value and the container quietly gets its own:

| | local dev — `.env`, read by the host gf CLI | local dev — the container | a Zone |
|---|---|---|---|
| `APP_JWT_KEY_PATH` | `srv/jwtCertificates/`, relative to the application root; where `gf cert:generate-auth` writes | `/var/www/app/srv/jwtCertificates/` — the same directory through the bind mount | `/run/secrets/<app>/jwt/`, the directory `bin/provision` fills, mounted read-only |
| `MONGO_URI` | `mongodb://localhost:27017/?directConnection=true` — the published port. `directConnection` because the set advertises `mongodb:27017`, which the host cannot resolve | `mongodb://mongodb:27017/?replicaSet=rs0` — the compose service name | the provisioned secret file, via `MONGO_URI_FILE` |

### JWT signing keys

These are secrets too, and they are gitignored — so they are **not in the build context and not in
the image**. `config.json` reads the directory from `%env(APP_JWT_KEY_PATH)%`, which every
environment must set — the two halves are only useful together, and mounting the keys without
pointing the application at them is the failure that looks like success.

Get it wrong and `/api/health/ready` fails: when `services.auth` is enabled, readiness checks
that the key directory holds usable signing keys, precisely so an unmounted or empty key mount
stops a deploy at the health gate instead of surfacing as a `configException` the moment
someone tries to sign in. Plain `/api/health` stays I/O-free and keeps the container alive —
missing keys are a readiness problem, not a liveness one.

Every replica must have the same keys; regenerating them signs every user out.

### Rules

- **Never bake a secret into an image.** `ENV`, `ARG` and `COPY` all persist in layers and in
  `docker history`. Anyone who can pull the image can read them.
- **Never put a real value in a compose file.** They are committed.
- **Rotation is a provision plus a restart, not a rebuild.** The image does not change.

---

## Headless Chrome

The framework renders PDFs through `\gcgov\framework\services\chrome\chrome`, which runs the
chrome-headless-shell binary from `srv/chrome/`. The `chrome` build stage installs it with
`vendor/bin/gf chrome:install`, and the php image copies it in, along with the shared libraries
the binary needs. There is nothing to run on a host. The dev image carries the same binary, and
`docker-compose.yml` keeps the bind mount from hiding it.

The base image is pinned to `php:8.4-fpm-bookworm` for that reason: those library names differ
between Debian releases (`libasound2` became `libasound2t64` in trixie), and a floating base would
break PDF rendering at build time.

An application that renders no PDFs can remove the `chrome` stage, the two `COPY --from=chrome`
lines, the shared-library `RUN` steps in the `dev` and `php` stages, and the CI step that runs
the binary. The download is about 150 MB.

---

## Scheduled Tasks

A **Scheduled Task** is a CLI route that runs on a cron schedule, unattended.

The php image runs Scheduled Tasks itself. `gcgov/deploy` starts a second container from the same
image, the **scheduler service**, with the php service's environment and secrets and a different
command: `gcgov-scheduler`. That service runs no php-fpm and joins no network but the stack's own.
The schedule lives in `gcgov/deploy`, beside the rest of the production topology. Its
`docs/runbooks/schedule-a-task.md` describes how to add or change a task.

| Part | Where | What it does |
|---|---|---|
| `SCHEDULE` | the scheduler service in `gcgov/deploy` | The tasks, one per line: `*/15 * * * * cli /cli/widgets` |
| `TZ` | the same service | The time zone the schedule is read in, `America/New_York` |
| `gcgov-scheduler` | `docker/scheduler/gcgov-scheduler`, copied to `/usr/local/bin` | Checks `SCHEDULE`, turns it into a crontab, and starts supercronic |
| `supercronic` | the `supercronic` build stage | Runs each task at its time, as `vendor/bin/gf cli <route>` |
| `gcgov-scheduler --health` | the service's healthcheck | Passes once every check passed and the schedule runs |

The comment at the top of `docker/scheduler/gcgov-scheduler` defines the line format. In short:
five cron fields or one `@macro`, then the kind, then the target. `cli` is the only kind.

The scheduler fails closed. Each of these stops the container before its healthcheck passes, so a
deploy fails and rolls back instead of shipping a task that never runs:

- a line it cannot read, or a kind other than `cli`;
- `SCHEDULE` or `TZ` not set, or a `TZ` that is not a time zone;
- a route that this Release does not have. The script compares each route with
  `vendor/bin/gf cli:list` at start. So a Release that removes or renames a scheduled route fails
  its deploy until `gcgov/deploy` changes the schedule.

`SCHEDULE` set but empty is not an error: the service starts and runs nothing. That is how a Zone
pauses its tasks without a change to the stack.

supercronic never starts a task while the previous run of the same task still goes. It writes a
line to the container's output when each run starts and ends, with the exit code, and passes each
line the task prints. A route exits 1 when its response status is 400 or higher.

Check a schedule without a container:

```bash
TZ=America/New_York SCHEDULE='*/15 * * * * cli /cli/widgets' docker/scheduler/gcgov-scheduler --check
```

Run the scheduler in the local stack. The route check reads `.env` like any `gf` command:

```bash
docker compose run --rm -e TZ=America/New_York -e SCHEDULE='* * * * * cli /cli/widgets' php gcgov-scheduler
```

**Write a route for the scheduler.** A route that runs unattended needs three properties:

1. It is safe to run again. The next run picks up where the last one stopped.
2. It bounds its own work, so one run cannot outlast its interval by hours.
3. It reports in its response. Counts in a `controllerDataResponse` reach the journal on every run.

Give the route a description (the last argument of `new route(...)`), so `gf cli:list` explains it.

---

## Health

| Route | Checks | Used by |
|---|---|---|
| `GET {basePath}/health` | Configuration resolved. No I/O. | Container `HEALTHCHECK`, Traefik |
| `GET {basePath}/health/ready` | Pings every configured database. 503 when one is down. | The deploy gate |

They are separate on purpose. If the container's healthcheck also pinged the database, a brief
database outage would fail the probe, restart every replica, and turn a dependency blip into a
crash loop.

Both come from the framework, so every application has them — a deploy pipeline cannot gate on an
endpoint an application might have skipped. `/health` reports the deployed version from
`APP_VERSION`, baked in at build time, which is how you confirm a deploy actually landed.

The nginx image's healthcheck URL is `HEALTH_URL`, defaulting to `http://localhost/health`. Set it
to match when the application is not served at the domain root.

---

## Logs

The `php` container writes every log line to stderr, which is the container's output:

| What | Line format |
|---|---|
| PHP's own errors, warnings and fatal errors | `[19-Oct-2026 16:29:24 America/New_York] PHP Warning:  …` |
| Framework log records | One JSON object per line |
| PHP-FPM's own lines, and one access line per request | `[19-Oct-2026 20:29:19] NOTICE: …`, `172.18.0.4 -  19/Oct/2026:20:29:24 +0000 "GET /index.php" 200` |

`config.json` sets `logging.destination` to `stderr`. `docker/php/conf.d/app.ini` and
`docker/php/php-fpm.d/zz-app.conf` set PHP's `error_log` to `/proc/self/fd/2`, which is stderr.
The pool also raises FPM's `log_limit` to 65536 bytes, so a long JSON record stays on one line.

An uncaught exception prints several lines: the message, `Stack trace:`, one line per frame, and
`thrown in`. Each line is a separate log entry. A CLI command run with `docker exec` sends its
errors to the terminal that ran it, not to the container's output.

The database layer's log follows `logging.destination` too, so it goes to stderr with everything
else. It writes only when the first database in `mongoDatabases` sets `logging` to `true`.
`config.json` sets it to `false`. Turned on, it writes a line for every database operation, which
the host's journal and Blumira then hold. That many lines can reach journald's rate limit, which
every container on the host shares. Turned off, it also drops the database layer's own warning and
error lines. An exception that the database layer throws still reaches the code that called it.
Turn it on to trace a problem, and turn it off again when you are done.

The image keeps no log of its own. The ops repository keeps the output: its compose files use
Docker's `journald` log driver, so the host's journal holds a container's output after a deploy
removes the container. `docs/runbooks/review-logs.md` in `gcgov/deploy` says how to read it.

---

## Building

```bash
docker build --target php   -t ghcr.io/gcgov/<app>/php   --build-arg APP_VERSION=$(git rev-parse --short HEAD) .
docker build --target nginx -t ghcr.io/gcgov/<app>/nginx .
```

In practice `.github/workflows/release.yml` does this: a push to `main` builds and publishes, a
`v*` tag also deploys. Both call a reusable workflow in `gcgov/deploy`, so changing how deployment
works is one pull request rather than one per application. A Dependabot update can also tag and
deploy a Release on its own. [Dependency updates](#dependency-updates) has the details.

`composer.lock` is committed and `config.platform.php` pins resolution to the runtime the image
runs. Without that pin, resolving on a newer PHP locks packages that will not install in the image.

The pin is a floor, not the runtime. Composer accepts only an exact version there, so it names
the newest 8.4 patch release. The `php:8.4-fpm-bookworm` tag and CI's `PHP_VERSION: '8.4'` both float to
the newest patch, so they never run below the floor. Raise the pin when `composer update` reports
that a package needs a newer patch than the pin, or when a new 8.4 patch ships.

---

## Dependency updates

Dependabot keeps the composer packages, the Dockerfile base images, and the GitHub Actions up to
date. A minor, patch, or security update merges and deploys with no person involved:

1. Every Monday at 05:00 Eastern, Dependabot opens one pull request per ecosystem. It groups the
   minor and patch updates (`.github/dependabot.yml`). A security update arrives as soon as a
   Dependabot alert opens.
2. `dependabot-auto-merge.yml` arms auto-merge on a minor or patch update, and on a security
   update that is not a major bump. The pull request merges when the required CI checks pass.
3. CI runs again on `main`. When it passes, `auto-release.yml` tags the next patch version as a
   GitHub Release, for example `v1.1.14` to `v1.1.15`.
4. `auto-release.yml` starts `release.yml` on the new tag. `release.yml` builds the images and
   asks `gcgov/deploy` to deploy them.

A person still decides these cases:

- A major update, including a major security update.
- A PHP minor version, for example 8.4 to 8.5. `dependabot.yml` ignores it, because
  `composer.json`, `config.platform.php`, and CI's `PHP_VERSION` move with it.
- A Release when `main` holds a commit since the last tag that is not Dependabot's.
  `auto-release.yml` does not tag it, so a person reviews and tags that work.
- The first Release. `auto-release.yml` counts from the newest `vX.Y.Z` tag, so a person
  pushes the first one.

`auto-release.yml` also skips a Release when the updates change only `.github/`. A GitHub
Actions update changes no image. `SUPERCRONIC_VERSION` in the Dockerfile is a build argument,
not an image, so Dependabot does not move it: bump it by hand.

### One-time setup

Until the settings below exist, Dependabot still opens pull requests, but nothing merges on
its own. The auto-merge workflow logs a warning that names the missing secrets.

1. Open **Settings** → **General**. Turn on **Allow auto-merge**.
2. On the same page, turn on **Allow squash merging**. `auto-release.yml` identifies a
   Dependabot change by the author of the squash commit, `dependabot[bot]`.
3. Open **Settings** → **Rules** → **Rulesets**. Add a branch ruleset for `main` that requires
   the CI status checks. Leave its bypass list empty. Without a required check, GitHub merges at
   once instead of waiting for CI, and the auto-merge workflow fails.
4. Open **Settings** → **Advanced Security**. Turn on **Dependabot alerts** and **Dependabot
   security updates**.
5. Register a GitHub App that the `gcgov` organization owns, for example
   `gcgov-<app>-automerge`. Give it these repository permissions, and install it on
   `gcgov/<app>` only:

   | Permission | Access | Why |
   | --- | --- | --- |
   | Contents | Read and write | To merge. |
   | Pull requests | Read and write | To arm auto-merge. |
   | Workflows | Read and write | GitHub refuses a GitHub Actions update from an App without it. |
   | Dependabot alerts | Read | To tell a security update from a version update. |

   Do not put the App on any bypass list. Auto-merge waits for CI only because the ruleset
   holds the App back too.
6. Add the App's client ID and private key as **Dependabot** secrets, not Actions secrets.
   A workflow that Dependabot starts can read only Dependabot secrets.

   ```bash
   gh secret set AUTOMERGE_APP_CLIENT_ID --app dependabot --repo gcgov/<app>
   ```

   ```bash
   gh secret set AUTOMERGE_APP_PRIVATE_KEY --app dependabot --repo gcgov/<app> < app-private-key.pem
   ```

The merge uses the App's token, not `GITHUB_TOKEN`, for two reasons. A merge that
`GITHUB_TOKEN` makes fires no push event, so CI never runs on `main` and `auto-release.yml`
never starts. Also, `GITHUB_TOKEN` cannot read Dependabot alerts.

`auto-release.yml` itself needs no secret. It uses `GITHUB_TOKEN` to create the tag, and it
starts `release.yml` by `workflow_dispatch`. The deploy itself still passes through
`gcgov/deploy`. If the Zone Environment there has required reviewers, a reviewer still approves
each deploy.

---

## TLS and the forwarded scheme

TLS terminates at Traefik, one instance per Zone, with certificates from Let's Encrypt over DNS-01
— the only challenge type that works for a Zone with no inbound path from the internet, which is why
all three Zones use it.

The container never terminates TLS and never redirects to HTTPS. It needs the original scheme
forwarded:

```
proxy_set_header X-Forwarded-Proto $scheme;
```

The bundled nginx config maps that to the `HTTPS` and `REQUEST_SCHEME` FastCGI params, so PHP sees
the real client scheme for absolute URLs, secure cookies, and redirects.

## The client address

PHP records `REMOTE_ADDR` in the audit log and on each refresh token. nginx sets it with two rules
in `docker/nginx/default.conf.template`:

| Rule | Why |
|---|---|
| The client address comes from `X-Forwarded-For`, and only when the peer has a private address. | Without the rule, PHP gets Traefik's address for every request. |
| On a request that carries Traefik's proof of the edge client certificate, the client address comes from `CF-Connecting-IP`. | Behind the Cloudflare proxy, Traefik sees a Cloudflare server. An internal user reaches Traefik directly and can write `CF-Connecting-IP`, so nginx reads it only with the proof header, `X-Forwarded-Tls-Client-Cert-Info`. Traefik writes that header only on port 8443, which Cloudflare reaches and which requires the edge client certificate. No Cloudflare address is in the template. ADR 0017 and ADR 0018 in `gcgov/deploy` have the design. |

`tests/nginx-client-address.sh` checks both rules in a real nginx and a real PHP-FPM. It needs
Docker. The `Nginx config lint` job in CI runs it.

---

---

## What the nginx config does

`docker/nginx/default.conf.template` reproduces the five behaviours the IIS `web.config` provided:
the scheme from the edge, trailing-slash stripping, static pass-through for `theme/` and
`favicon.ico`, front-controller routing to `index.php` with `REQUEST_URI` preserved, and CORS with
an origin allowlist and preflight handling.

The CORS origins come from `CORS_ORIGIN_APP`, `CORS_ORIGIN_FRONTEND` and `CORS_ORIGIN_SWAGGER`,
substituted at container start. **Keep all three distinct** — they become keys in an nginx `map`,
and a duplicate key stops nginx from starting.

The preflight's `Access-Control-Allow-Headers` names every header the front end sends:
`Authorization`, `Content-Type`, `X-MsAccessToken`, and `X-Request-Id`, which `@gcgov/apiservice`
sets on every request. A header missing from that list fails the preflight, and the browser
blocks the request before it reaches PHP, so nothing is logged. Add a header there when the front
end starts to send one.

---

## What is deliberately not here

- **A production compose file.** It is in `gcgov/deploy`, under the Zone that runs this application.
- **Swarm or Kubernetes manifests.** The deployment target is Docker on three Ubuntu hosts.
- **Anything that writes to the container filesystem and expects it to survive.** Uploads and
  sessions under `srv/tmp` are scratch space that a deploy discards, and so is `logs/`. Every log
  line goes to the container's output instead. See [Logs](#logs).
