# Deployment

HomeChecker is published as a Docker image, `ghcr.io/pentacore/home-checker`, for `linux/amd64`. This guide runs it with Docker Compose behind a reverse proxy.

## You need

- A Linux server (amd64) with Docker and Docker Compose
- A domain name and a reverse proxy that handles HTTPS, such as Caddy, Traefik or nginx. The guide assumes that it runs on the server itself or uses the host's network; a proxy in a container of its own can't reach `127.0.0.1:8080`
- Outgoing HTTPS from the server, for exchange rates and the AI provider

## Install

### 1. Get the Compose file

```bash
mkdir home-checker && cd home-checker
curl -fsSLO https://raw.githubusercontent.com/pentacore/home-checker/main/docker/production/compose.yaml
```

It runs these services:

| Service | Does |
|---|---|
| `migrate` | Updates the database, then exits. The next three wait for it |
| `web` | Serves the app on port 8080, reachable only from the server itself |
| `queue` | Reads uploaded invoices |
| `scheduler` | Opens the current month each night at 02:30, and the personal months at 02:35 |
| `pgsql` | PostgreSQL 18 |
| `valkey` | Sessions, cache and queue |

### 2. Write the configuration

Generate an application key:

```bash
docker run --rm --entrypoint php ghcr.io/pentacore/home-checker:main artisan key:generate --show
```

Save this as `.env` beside `compose.yaml`, with your own values:

```ini
HOME_CHECKER_IMAGE=ghcr.io/pentacore/home-checker:latest

APP_NAME=HomeChecker
APP_KEY=base64:...
APP_URL=https://home.example.com
APP_TIMEZONE=Europe/Stockholm
APP_LOCALE=sv
SANCTUM_STATEFUL_DOMAINS=home.example.com
SESSION_SECURE_COOKIE=true
TRUSTED_PROXIES=172.16.0.0/12,192.168.0.0/16

DB_DATABASE=home_checker
DB_USERNAME=home_checker
DB_PASSWORD=a-long-random-password
```

Generate the database password with `openssl rand -hex 24`. Avoid `$` in any value, because Compose reads it as a variable. Then make the file readable only by you:

```bash
chmod 600 .env
```

If port 8080 is taken, add `WEB_PORT` with another port.

Get these right before the first start:

- **`APP_URL`** must be exactly the address in the browser. Requests for any other host get a 400, and passkeys are tied to it, so changing it later makes existing passkeys unusable.
- **`SANCTUM_STATEFUL_DOMAINS`** is the host in `APP_URL`, without `https://`. If it is wrong, you can sign in but not save anything.
- **`TRUSTED_PROXIES`** is the address or range your proxy connects from, as the container sees it. For a proxy on the server itself, that is the gateway of the stack's Docker network, and the ranges above cover Docker's usual ones. If it is wrong, links and redirects use `http://`.

> [!WARNING]
> Keep `APP_KEY` safe and don't change it. Two-factor secrets are encrypted with it.

### 3. Start it

```bash
docker compose up -d
```

Point your reverse proxy at `127.0.0.1:8080`, or the port you set in `WEB_PORT`. The proxy must:

- pass on the original `Host` header and set `X-Forwarded-Proto` and `X-Forwarded-For`;
- accept request bodies of at least 128 MB, for invoice uploads.

With Caddy, this is enough:

```caddyfile
home.example.com {
    reverse_proxy 127.0.0.1:8080
}
```

### 4. Create the first member

```bash
docker compose exec web php artisan homechecker:add-member "Sam" sam@example.com
```

It asks for a password and prints the household's id. This member is a manager and pays the bills. Add everyone else in the app, under **Settings → Members**.

The command can also add a member to an existing household, with `--household=1`. Someone added that way is a manager and contributes nothing until you set a contribution under **Settings → Members**. Until then a month can be opened, with the payer carrying everything.

Next, follow [Before the first month](user-guide.md#before-the-first-month).

## Optional settings

Add these to `.env`, then run `docker compose up -d` again.

### Invoice reading

| Variable | Meaning |
|---|---|
| `INVOICE_AI_PROVIDER` | The provider's name in [laravel/ai](https://laravel.com/docs/ai-sdk), such as `anthropic`, `openai` or `gemini` |
| `INVOICE_AI_MODEL` | The model to use |
| `ANTHROPIC_API_KEY`, `OPENAI_API_KEY`, ... | The key for that provider |
| `INVOICE_UPLOADS_PER_MINUTE` | Upload requests per member and minute; 20 by default |
| `INVOICE_MAX_FILES_PER_DAY` | Files per household in 24 hours; 200 by default |

Without a provider, uploaded invoices are kept but marked as failed. Each file is a paid call to the provider.

### Email

Email is used only for password resets; without it, a manager can hand a member a [password link](user-guide.md#manage-members). Set `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD` and `MAIL_FROM_ADDRESS`.

### API limit

`HOMECHECKER_API_REQUESTS_PER_MINUTE` is the number of API and MCP requests per token and minute; 120 by default.

### More than one address

HomeChecker answers only on the host in `APP_URL`. To reach it on another one as well, such as a Tailscale name next to a LAN address, name that host in both settings:

```ini
TRUSTED_HOSTS=server.example.ts.net
SANCTUM_STATEFUL_DOMAINS=home.example.com,server.example.ts.net
```

`TRUSTED_HOSTS` takes names without a port. `SANCTUM_STATEFUL_DOMAINS` needs the port if the address has one. Passkeys work only on the address in `APP_URL`.

## Backups

Backups aren't automatic. You need two things, taken together: the database, and the invoice PDFs it refers to. Keep a copy of `.env` as well.

```bash
docker compose exec -T pgsql sh -c 'pg_dump -Fc -U "$POSTGRES_USER" "$POSTGRES_DB"' > database.dump
docker compose exec -T web tar -C /app/storage/app -cf - private > invoices.tar
```

Store them somewhere other than the server, and test a restore now and then.

To restore, which **deletes the current data**, including invoices uploaded after the backup:

```bash
docker compose stop web queue scheduler
docker compose up -d --wait pgsql
docker compose exec -T pgsql sh -c 'dropdb --force -U "$POSTGRES_USER" "$POSTGRES_DB" && createdb -U "$POSTGRES_USER" "$POSTGRES_DB"'
docker compose exec -T pgsql sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database.dump
docker compose up -d
docker compose exec -T web sh -c 'rm -rf /app/storage/app/private/* && tar -C /app/storage/app -xf -' < invoices.tar
```

On a new server, first put back `compose.yaml` and the saved `.env`, with the same `APP_KEY`, and skip the first command.

## Upgrade

Make a backup, then:

```bash
docker compose pull
docker compose up -d
```

Database changes are applied before the new version starts. The running version is shown at the bottom of the sidebar. What changed is listed under [Releases](https://github.com/pentacore/home-checker/releases).

| Image tag | Follows |
|---|---|
| `latest` | The latest release |
| `1.2` | The latest `1.2.x` release |
| `1.2.3` | That release only |
| `main` | Every change that passed the tests, released or not |

To go back a version, set the older tag **and** restore the backup from before the upgrade. An older version doesn't undo database changes.

### To the version with expenses

Stop the app before the database is changed:

```bash
docker compose pull
docker compose stop web queue scheduler
docker compose up -d
```

`up -d` runs `migrate` first and then starts the three again. If you leave them running, the old version meets the new database until it is replaced. Sharing picked payments then fails, and a household that is created in that time has no categories.

### Going back from the version with expenses

Going back to 2.5.0 or earlier takes the backup from before the upgrade. What was entered after it is lost, for the whole household. An older version does start on the new database, but what is left each month is then wrong, and some changes on the personal page fail; see [Development](development.md#going-back-a-version).

### Going back from the version with personal debts

This is an exception: going back from 2.5.0 to 2.3.0 or 2.4.0 needs neither the backup nor a database change. Set the older tag and run `docker compose up -d`. Never run `migrate:rollback`, which deletes the debts. Back up before the upgrade all the same.

On the older version:

- The debts are kept, but not shown. Their lines in the months that are already stored stay, and count like lines added by hand. Leave them as they are: there they can be removed, or given an amount in another currency than the debt's.
- Months opened then, and the coming ones, are counted without the debts, so what is left is too high. A payment that a debt has replaced doesn't come back.

When you upgrade again the debts are as you left them. A month that is open but lacks their lines gets them when the next month opens, or when the debt is changed. A month you closed meanwhile stays as it was closed, and the forecast takes it that the planned payment was made.

### From 1.x to 2.0.0

2.0.0 lets a household have any number of members, and stores what each of them pays in a new way.

**Before:**

- **Back up**, as described under [Backups](#backups). Going back to 1.x after the upgrade means restoring that backup.
- Note what the open month shows: the transfer, and what the payer pays.
- Choose a time when no month is about to open. The scheduler does that at 02:30, in the time zone in `APP_TIMEZONE`.
- Stop the app with `docker compose stop web queue scheduler`, then upgrade as above. If you leave it running, pages give errors for a moment, because the old version meets the new database until it is replaced.

**If `migrate` fails**, your data is unchanged. The service moves every month to the new form and compares every closed month with what it was; if a figure differs, it undoes the move and says which month. Depending on your version of Compose, the app is then down or still runs the old version. See which with `docker compose ps`, and why with `docker compose logs migrate`. To run 1.x again, set the image back to the version you had and run `docker compose up -d`.

**After:**

- Look at the open month again. Its figures are the same as before.
- Both existing members become managers and go on sharing the costs.
- Scripts and AI agents that use the API or MCP [must be adapted](api-and-mcp.md#changes-in-200). Tokens keep working. An AI agent must also read the list of tools again: reconnect it to the MCP server.
- Times saved from now on are in the app's time zone (`APP_TIMEZONE`). Times from before the upgrade, such as when a transfer was marked as received, can show one or two hours late.

## Import a spreadsheet

`homechecker:import-sheet` moves history from the spreadsheet HomeChecker was built to replace. It expects that workbook's exact layout, so it is of no use for other spreadsheets.

It works only for a household of exactly two members. Add both first, but no incomes. Copy the file in, and start with a trial run, which saves nothing:

```bash
chmod 644 household.xlsx
docker compose cp household.xlsx web:/tmp/household.xlsx
docker compose exec web php artisan homechecker:import-sheet /tmp/household.xlsx --dry-run
```

The report compares each month with the sheet. If a difference is larger than rounding, nothing is imported. When the report looks right, run it again without `--dry-run`, then remove the file:

```bash
docker compose exec -u root web rm /tmp/household.xlsx
```

## Troubleshooting

| Problem | Likely cause |
|---|---|
| Every page answers 400 | The address isn't in `APP_URL` or `TRUSTED_HOSTS`, or the proxy doesn't pass on `Host` |
| Signed in, but saving fails with 401 or 419 | `SANCTUM_STATEFUL_DOMAINS` isn't the public host |
| Links use `http://` | `TRUSTED_PROXIES` doesn't cover the proxy |
| Uploads fail with 413 | The proxy's limit on request size is too low |
| Invoices stay queued | The `queue` service isn't running |
| Invoices always fail | The AI provider, model or key is missing or wrong |
| A month can't be opened | The payer is missing, or an income when two or more share the costs |

The logs usually say more:

```bash
docker compose logs --tail=100 web queue scheduler
```
