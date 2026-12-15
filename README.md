# review-apps

Shared infrastructure for review environments on a single Docker host – one per merge request, plus long-lived deployments of protected branches (e.g. `main`, `develop`):

- **Traefik v3** – routing via Docker labels, Let's Encrypt certificates via the TLS-ALPN challenge (no DNS API required)
- **Access control** – `none`, `basic` (htpasswd) or `oidc` (GitLab login via oauth2-proxy, optionally plus basic auth for automated tests), applied centrally as the `review-auth@file` middleware
- **Dashboard** – lists all protected branch deployments and MR environments (in separate sections), including sub-services (Mailpit, DB, …), based on their labels; shows container logs and stops / starts environments
- **Docker gateway** – small PHP service, the only one with Docker access; accepts only short-lived tokens signed by the dashboard
- **Live updates** – Docker events of review containers are pushed to every open dashboard via Mercure (built into FrankenPHP)
- **Image cleanup** – nightly `docker image prune` for old MR images

The stacks themselves belong in the respective application repository (see `examples/docker-compose.review.yml`, the same file serves both deployment types) and are deployed by GitLab CI via `DOCKER_HOST=ssh://…`.

## Requirements

- Linux host with Docker Engine and the Compose plugin (`docker compose version`)
- Ports **80** and **443** reachable from the internet (for the TLS challenge)
- DNS: `*.<BASE_DOMAIN>` (wildcard A record) points to the host
- The host can reach GitLab and its container registry (add internal `/etc/hosts` entries if necessary, e.g. `10.10.10.18 gitlab.example.org`). oauth2-proxy mounts the host's `/etc/hosts`, so these entries apply to the GitLab login as well.

## Installation

```bash
git clone <repo-url> /opt/review-infra
cd /opt/review-infra
sudo ./install.sh          # creates .env
nano .env                  # BASE_DOMAIN, DASHBOARD_HOST, ACME_EMAIL, AUTH_MODE
sudo ./install.sh          # installs and starts everything
```

`install.sh` is idempotent – running it again applies changes to `.env`, updates images, rebuilds the dashboard and restarts changed services.

**Tip:** For the initial setup, configure the Let's Encrypt staging CA in `.env` so failed attempts don't count against the rate limit. The limit (50 certificates/week) applies to the entire registered domain, including production. Afterwards switch back to the production CA and empty `acme/acme.json`.

## Access control

Set `AUTH_MODE` in `.env` and run `./install.sh` again. The MR stacks don't need to be redeployed – they only reference `review-auth@file`.

### `basic`

```bash
sudo ./install.sh add-user kay       # prompts for the password
sudo ./install.sh remove-user kay
./install.sh users
```

Changes take effect immediately, without a restart.

### `oidc` (GitLab)

1. Create an application in GitLab (Group → Settings → Applications):
   - Redirect URI: `https://<AUTH_HOST>/oauth2/callback`
   - Confidential: yes
   - Scopes: `openid`, `email`, `profile`
2. In `.env`: `AUTH_MODE=oidc`, `AUTH_HOST`, `GITLAB_URL`, `GITLAB_CLIENT_ID`, `GITLAB_CLIENT_SECRET`, `GITLAB_GROUPS`
3. `sudo ./install.sh` – the cookie secret is generated automatically.

A single login is valid for all MR environments and the dashboard (cookie on `.<BASE_DOMAIN>`). Only members of the groups listed in `GITLAB_GROUPS` get access.

#### Basic auth for automated tests

Humans log in with GitLab, while automated tests (Playwright, Cypress, curl, …) can't click through an OAuth login. For them, add basic-auth users – in `oidc` mode they are accepted **in addition** to the GitLab login:

```bash
sudo ./install.sh add-user e2e        # prompts for the password, restarts oauth2-proxy
```

```bash
curl -u e2e:<password> https://mr-42.tests.example.org/
# Playwright: use({ httpCredentials: { username: 'e2e', password: process.env.REVIEW_PASSWORD } })
```

- Browsers without credentials are still redirected to GitLab; there is no password form.
- Basic-auth users are treated as members of all `GITLAB_GROUPS`.
- The feature is only active while at least one user exists. `install.sh` warns which users are active, so leftovers from an earlier `basic` setup don't go unnoticed – remove them with `./install.sh remove-user <name>`.
- Changes are applied by recreating oauth2-proxy. Use `./install.sh` (not a plain `docker compose up`) to restart it, otherwise basic auth is disabled until the next `./install.sh`.
- Use a long random password per consumer and store it as a masked CI variable.

## Deploy user for GitLab CI

```bash
sudo ./scripts/setup-deploy-user.sh tests.example.org,10.10.10.124
```

Creates the user `deploy` (member of the `docker` group) and generates a key that is restricted via `authorized_keys` to `docker system dial-stdio` – it can only open the Docker API tunnel, not a shell. All given names/IPs end up in the `known_hosts` line. The output contains the three CI variables:

| Variable | Type |
|---|---|
| `REVIEW_SSH_TARGET` | Variable |
| `REVIEW_SSH_KNOWN_HOSTS` | Variable |
| `REVIEW_SSH_KEY` | File, *Protected* off (MR branches are usually not protected; protected branch jobs can use it as well) |

Running it again rotates the key.

## Label convention for review stacks

Complete example: `examples/docker-compose.review.yml`.

**Traefik:** Every router needs a unique name (`${STACK}`, `${STACK}-mail`, …), the `websecure` entrypoint and the `review-auth@file` middleware. Containers with web access are attached to the external `traefik` network.

**Dashboard:**

| Label | Where | Meaning |
|---|---|---|
| `review.type` | all containers of the stack | `mr` (default) or `branch` (protected branch deployment) |
| `review.project` | all containers of the stack | GitLab project path (`${CI_PROJECT_PATH}`); together with `review.mr` or `review.branch` it groups the containers, since MR IIDs and branch names are only unique per project |
| `review.mr` | all containers of the stack (`mr`) | MR IID (`${CI_MERGE_REQUEST_IID}`) |
| `review.branch` | all containers of the stack | Branch name (`${CI_COMMIT_REF_NAME}`); groups the containers of `branch` deployments, for `mr` only shown |
| `review.variant` | all containers of the stack, optional | Variant name (`${REVIEW_VARIANT:-}`), see below; empty = default variant |
| `review.role` | all | `app` (metadata) or `service` (sub-service) |
| `review.title`, `review.commit`, `review.author`, `review.url`, `review.deployed_at` | `app` | Shown in the dashboard |
| `review.mr_url` | `app` (`mr`) | Link of the MR number |
| `review.branch_url`, optional | `app` | Link of the branch name |
| `review.service.name` | `service` | Chip label |
| `review.service.url` | `service`, optional | Turns the chip into a link |
| `review.service.order` | `service`, optional | Sort order |

**Variants:** An MR or branch can be deployed several times from the same image for different use cases (e.g. `demo` with sample data, `empty` for installation tests). Set `REVIEW_VARIANT` in the deploy job – the stack file sets `"review.variant=${REVIEW_VARIANT:-}"` on all containers – and make the compose project name, `STACK` and `REVIEW_HOST` unique per variant (e.g. `review-mr-42-demo`, `mr-42-demo.<BASE_DOMAIN>`). The dashboard groups all variants of an MR / branch in one card: every variant gets its own row with a ▶ button (named after the variant, `Default` without variant) that opens its app, followed by its sub-services and notes such as `stopped` or `older deployment: <commit>`. Title, commit and author of the card are taken from the most recently deployed variant.

The dashboard provides the same data in machine-readable form at `/api/environments` (`?format=json` still works): `branches` holds the protected branch deployments, `environments` the MR environments. Each entry lists its `variants` (`name`, `app`, `services`), `app` holds the metadata of the most recently deployed variant. Both the page and the API accept `?project=<CI_PROJECT_PATH>` to show a single project only. The page itself loads its data exclusively through this API and refreshes every 30 seconds.

**Logo:** `DASHBOARD_LOGO` in `.env` shows a logo in the dashboard header, `DASHBOARD_LOGO_LINK` makes it a link. The logo can be an http(s) URL, a data URI (quote it, because `install.sh` sources `.env` and the `;` would break the line) or plain base64 image data (paste the output of `base64 -w0 logo.png`; the image type is detected automatically). Run `./install.sh` afterwards to apply it.

The logo is also used as favicon (`/icon`, `/favicon.ico`) and app icon (web manifest, `apple-touch-icon`):

- Inline logos (data URI or base64) are served by the dashboard. SVGs are centered on the smallest enclosing square, so wide or tall logos are neither stretched nor cropped.
- URL logos are referenced directly (`/icon` redirects to them) and used as they are.
- iOS does not support SVG touch icons; for a home screen icon on iPhone/iPad use a square PNG (ideally 180×180).

## Logs, stop and start

Every card in the dashboard has a **Logs** button. It opens a page with the logs of all containers of the card (all variants), like `docker logs -t`: pick the container and the number of lines; with *Follow* new lines appear live, like `docker logs -f`. The page links directly to a container via `#container=<name>`.

The view stays fast with large logs: only the lines on screen (plus a few around them) are in the page, the rest is kept in memory, up to the last 100,000 lines per container (older ones are dropped). *Filter* shows only lines containing a text (case-insensitive), *Download* saves the loaded lines as a text file. While you scroll up, new lines don't move the view; at the bottom it follows them.

The live stream runs from the gateway through the dashboard to the browser (NDJSON over a normal HTTP response, so Traefik needs no configuration). A stream ends after 5 minutes or when the container stops, and the page reopens it from the last line it has, so nothing is lost. While the tab is hidden, no stream is open. If streaming keeps failing, e.g. behind a buffering proxy, the page fetches new lines every 3 seconds instead. Every open stream occupies one PHP thread in the dashboard and one in the gateway (FrankenPHP, `max_threads 64` each).

**Stop** / **Start** act on the whole card, i.e. all containers of all variants (start: sub-services before the app). Stopped containers keep their data and stay stopped across Docker restarts. GitLab still lists the environment as available, and the next deployment starts it again.

Who may do what:

| | Logs | Stop / start |
|---|---|---|
| `DASHBOARD_ADMINS` empty | everyone with dashboard access | everyone with dashboard access |
| `DASHBOARD_ADMINS=kay,ops@example.org` | everyone with dashboard access | only the listed users |

`DASHBOARD_ADMINS` (in `.env`, apply with `./install.sh`) is a comma-separated list of user names or e-mail addresses, compared case-insensitively. With `oidc` these are the GitLab user name or e-mail, with `basic` the user name. With `AUTH_MODE=none` there are no users, so a non-empty list means nobody can stop or start.

Who stopped or started what is logged by the gateway: `docker compose logs gateway`.

### Live updates

The dashboard updates itself as soon as a review container is created, started, stopped, removed or changes its health – no reload, no waiting for the next poll. The page shows `live` instead of `updated hh:mm:ss` while connected.

```
Docker ─events─► gateway ─NDJSON─► events service ─publish─► Mercure hub (dashboard) ─SSE─► browsers
```

- The **events service** (same image as the dashboard, `php bin/console app:publish-events`) follows the gateway's event stream and publishes every event of a review container to the Mercure hub. It reconnects by itself and then tells the pages to reload, since events may have been missed (`docker compose logs events`).
- The **Mercure hub** runs inside the dashboard container (Caddy module of FrankenPHP) at `https://<DASHBOARD_HOST>/.well-known/mercure`, so subscribing goes through `review-auth` like the dashboard. Open dashboards cost no PHP threads.
- Only the events service can publish: it signs short-lived tokens with `MERCURE_PUBLISHER_JWT_KEY` (generated by `install.sh`), allowed to publish on the `environments` topic only. Subscribing needs no token: updates only say which environment changed, the page then loads the data through the normal API.
- After an update the page asks the API for data not older than the event, so the dashboard's short cache can't show the state from before it.
- If the hub can't be reached, the page falls back to polling every 30 seconds; while live updates work it only polls every 5 minutes as a safety net.

### On the command line

`install.sh` does the same with full Docker rights, plus removing environments for good:

```bash
./install.sh env list                                    # one line per card with running/total containers
./install.sh env stop   group/app mr:42                  # stop all containers of !42
./install.sh env start  group/app branch:main            # start the branch deployment
./install.sh env remove group/app mr:42                  # docker compose down for every variant, incl. volumes (asks first)
./install.sh env remove group/app mr:42 -y --keep-volumes
```

### How it is secured

```
Browser ──► Traefik (review-auth) ──► Dashboard (PHP) ──token──► Docker gateway (PHP) ──► Docker socket
                                          ▲ Mercure hub ◄─publish token── events service ──token──┘
```

- **Only the gateway talks to Docker.** It answers four requests (list, logs, stop, start) and only for containers carrying review labels, never e.g. Traefik. It sits on an internal network that only the dashboard can reach.
- **Short-lived tokens:** every gateway request carries an HS256 JWT signed with `GATEWAY_SECRET` (generated by `install.sh`). A token is bound to one action and one card, the dashboard's own tokens live 30 seconds. The logs page gets a logs token for its card (10 minutes) and renews it while it is open; even a leaked token only reads the logs of that card for a few minutes.
- **User identity** comes from the headers set by Traefik after login (`X-Auth-Request-*`). `review-auth` drops these headers from incoming requests (also aliases like `X_Auth_Request_User`), and the dashboard is not on the shared `traefik` network, so review apps can't call it directly with forged headers.
- **Cross-site requests:** review apps run on sibling subdomains and share the login cookie. That's why stop / start and token renewal only accept JSON requests whose `Origin` is the dashboard itself.

## Protected branch deployments

Protected branches (e.g. `main`, `develop`, `staging`) can be deployed permanently with the same stack file. The deploy job differs from the MR job only in its rule and a few variables:

```yaml
review:branch:
  rules:
    - if: $CI_COMMIT_REF_PROTECTED == "true" && $CI_PIPELINE_SOURCE == "push"
  variables:
    REVIEW_TYPE: branch                                        # → label review.type=branch
    STACK: review-$CI_PROJECT_PATH_SLUG-$CI_COMMIT_REF_SLUG
    REVIEW_HOST: $CI_COMMIT_REF_SLUG-$CI_PROJECT_PATH_SLUG.tests.example.org
  script:
    - docker compose -p "$STACK" -f docker-compose.review.yml up -d   # same as the MR job
  environment:
    name: branch/$CI_COMMIT_REF_NAME
    url: https://$REVIEW_HOST/
```

Every push to the branch redeploys the same stack, so the environment keeps its data. `STACK` and `REVIEW_HOST` must be unique across all projects on the host (a DNS label has at most 63 characters). Branch deployments are not removed automatically – remove them with `./install.sh env remove <project> branch:<name>` when the branch is no longer needed.

## Operations

```bash
./install.sh status                  # infra containers + deployed environments (MR and branch)
./install.sh env list                # environments with running/total containers, see "Logs, stop and start"
docker compose logs gateway          # who stopped/started which environment
docker compose logs -f traefik       # certificate/routing problems
git pull && sudo ./install.sh        # update
```

## Tests

```bash
scripts/test.sh          # PHPUnit (dashboard + gateway) and the JavaScript tests of the log view
scripts/test.sh --e2e    # plus the end-to-end test of the whole stack
scripts/e2e.sh           # end-to-end test only
```

- `dashboard/tests/` – PHPUnit: unit tests (tokens, access policy, environment grouping and cache) and functional tests of the dashboard against a fake Docker gateway; `tests/js/` holds the `node --test` tests of the log buffer.
- `gateway/tests/` – PHPUnit tests of the gateway functions (token checks, compatibility with the dashboard's tokens, which containers belong to a card, log parsing). They run with the dashboard's PHPUnit, the gateway itself has no dependencies.
- `scripts/e2e.sh` builds the images and starts the infrastructure with Traefik and basic auth plus a fake MR stack, then checks login, header spoofing, cross-site protection, stop/start with `DASHBOARD_ADMINS`, live updates via Mercure and the logs (API, stream, token renewal). It works in a copy of the repository under its own compose project and network names on `127.0.0.1:18443` (`E2E_PORT`), so it can run next to a real installation, and removes everything afterwards (`E2E_KEEP=1` keeps it).

`scripts/test.sh` uses PHP ≥ 8.4 with Composer and Node from the host if available, otherwise Docker.

## Files

| Path | Content | In Git |
|---|---|---|
| `.env` | Configuration and secrets | no |
| `acme/acme.json` | Certificates | no |
| `auth/users.htpasswd` | Basic auth users | no |
| `dynamic/review-auth.yml` | Active auth middleware (generated from `templates/`) | no |
| `templates/` | Middleware templates per auth mode | yes |
| `dashboard/` | Dashboard (Symfony app on FrankenPHP, built as an image by `install.sh`) | yes |
| `gateway/` | Docker gateway (plain PHP without dependencies on FrankenPHP: `gateway.php` functions, `public/index.php` routes; built as an image by `install.sh`) | yes |
| `scripts/` | Test runner, end-to-end test, deploy user setup | yes |
| `dashboard/Caddyfile` | Web server of the dashboard: PHP, Mercure hub, thread limit | yes |

## Security

- The dashboard has no Docker access. It goes through the Docker gateway, which only lists, shows logs of, stops and starts review containers, and only with a valid short-lived token (see [How it is secured](#how-it-is-secured)).
- Traefik itself mounts the Docker socket read-only.
- All MR hostnames appear in the public Certificate Transparency logs – so only use `AUTH_MODE=none` for internal tests.
