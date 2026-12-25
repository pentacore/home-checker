# Development

Set up a local copy with the [quick start](../README.md#quick-start). While you work on the frontend, run Vite so that changes show at once:

```bash
vendor/bin/sail pnpm run dev
```

## Where things are

| Path | Holds |
|---|---|
| `app/<Domain>/` | The rules, one folder per area: `Costs`, `Ledger`, `Invoices`, `Mortgage`, `Statistics`, `Personal` and so on |
| `app/Http/` | Thin controllers, request validation, API resources and middleware |
| `app/Mcp/` | The MCP server and its generated tool manifest |
| `routes/` | `api.php` for `/api/v1`, `web.php` and `settings.php` for the pages, `ai.php` for `/mcp` |
| `resources/js/` | The Vue pages, components and tests |
| `lang/` | Swedish and English texts |
| `tests/` | `Unit`, `Feature` and `Responsive` (browser) tests |
| `docker/` | The development and production images |
| `.ai/guidelines/` | The project's rules in full, for people and coding agents |

## Rules that matter

- **Money is never a float.** It is a whole number of minor units with a currency (`App\Money\Money`). Rates and percentages are decimal strings.
- **History doesn't change.** Costs, incomes and loan terms get new versions, and closed months are frozen.
- **The AI saves nothing.** It only suggests; a confirmation books the invoice.
- **Every feature is in the API and MCP.** The web app has no abilities of its own, apart from tokens, account security and managing accounts.
- **Contributors are refused by default.** Every named route is listed in `App\Http\RouteAccess`, as open to contributors or as for managers; a test fails for one that isn't.
- **Every change is audited.** Write household data through models that use `Audited`, never with bulk queries. What is on a personal page is the exception: it is in no history.
- **What is personal starts from the caller.** Look it up through the signed-in person, never through the household. `App\Personal\PersonalAccess` is the only way to someone else's, and it asks what is shared now. Personal texts and amounts are marked `#[SensitiveParameter]` and never logged.
- **A debt is projected in one place,** `App\Personal\Debts\DebtProjector`, for the pages, the months and the API alike. The frontend never works out interest or a month to come. Debts are changed only through `DebtEditor`, which keeps the lines of the open months in step.
- **Every text is translated.** Add it to both `lang/sv.json` and `lang/en.json`.
- **Every page works from 375 px wide**, without scrolling sideways.

## Generated code

| Files | Generated from | Command | Committed |
|---|---|---|---|
| `resources/js/actions`, `routes`, `wayfinder` | Routes | `artisan wayfinder:generate --with-form` | No |
| `resources/js/typefinder` | Models, enums, requests and resources | `artisan typefinder:generate --strict` | Yes |
| `app/Mcp/schema` | API routes, validation and controller comments | `artisan homechecker:generate-mcp-tools` | Yes |

Run the commands with `vendor/bin/sail`. CI fails if the committed files are out of date.

To add an API operation, add its route, request and controller, name its tool in `ToolMap::NAMES`, and regenerate the MCP files. The tool's description is the controller's comment.

## Tests

```bash
vendor/bin/sail composer test
```

This runs the formatting check, Rector, PHPStan, the frontend checks and all tests except the browser tests. Install the browser once, then run those separately:

```bash
vendor/bin/sail pnpm exec playwright install chromium
vendor/bin/sail composer test:responsive
```

`tests/Feature/Personal/LeakTest.php` asks for every page, API route and reading MCP tool as someone else, and searches the answers for what is on a personal page. It goes by the router, so a new route is included by itself. If the route has a parameter of a new name, give it a value in `householdParameters()`; until then the test fails. The page it searches for has payments, a debt that is shown to others, one that isn't and a card. If you add a figure or a text to a personal page, add it there, with a value that occurs nowhere else.

To run one file:

```bash
vendor/bin/sail artisan test tests/Feature/Invoices/InvoiceConfirmApiTest.php
```

To fix formatting:

```bash
vendor/bin/sail composer lint
vendor/bin/sail pnpm run check:fix
```

To check the production image:

```bash
docker build -f docker/production/Dockerfile -t home-checker:local .
docker/production/smoke-test.sh home-checker:local
```

## CI and releases

Every pull request runs all of the above, plus a check for known vulnerabilities in the dependencies. The `ci` check must pass before merging.

On `main`, a passing run publishes the `main` image. After that, [semantic-release](https://semantic-release.gitbook.io) decides from the commit messages whether to make a release:

| Commit | Release |
|---|---|
| `fix:`, `perf:`, or any type with the scope `deps` | Patch, `1.2.3` → `1.2.4` |
| `feat:` | Minor, `1.2.3` → `1.3.0` |
| A `BREAKING CHANGE:` footer | Major, `1.2.3` → `2.0.0` |
| `docs:`, `chore:`, `test:`, `ci:`, `refactor:` | None |

A release updates `CHANGELOG.md`, creates the tag and the GitHub release, and publishes the versioned image. Don't edit the changelog or create tags by hand.

The release job needs the secret `RELEASE_DISPATCH_PAT` in the GitHub environment of the same name. It is a fine-grained token from an administrator, limited to this repository, with read and write access to Contents and Actions. Releases stop when it expires.
