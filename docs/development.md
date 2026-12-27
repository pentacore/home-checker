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
- **Errors of the database hold no values.** `App\Database\PostgresConnection` takes them out of every error, and keeps the SQLSTATE, the table, the constraint and the columns.
- **A debt is projected in one place,** for the pages, the months and the API alike: `DebtProjector` in `App\Personal\Debts`, and `CollectedProjector` for loans that are paid together. `DebtForecasts` chooses between them. The frontend never works out interest or a month to come.
- **Debts are changed only through `DebtEditor`,** and the loans of a collected debt only through `LoanEditor`. Both use `DebtMoves`, for debts that become part of a collected one, and `DebtChanges`, which has the lock, the refusals and the lines of the open months that follow.
- **The categories and Left are tied to the öre.** `App\Personal\Overview\Explanation` holds the rule. Anything new that takes from Left, or counts in a category, needs its place there. Read overviews in tests through `Tests\Support\OverviewRule`, which checks it; `tests/Feature/Personal/RandomHomes` does so for households made at random.
- **Personal changes take one lock first.** `App\Personal\OwnerLock` locks the owner's row in `users`, then come their months, in month order. Personal code neither locks nor writes a table of the household. `ExpenseSharer` is the exception: it locks the household first and then the owner, and whatever takes both must do it in that order. Fetch exchange rates before any lock.
- **What others see of the expenses goes through `App\Personal\SharedExpenses`.** A card that paid an entry of the ledger is kept in `personal_card_marks`, and nothing of the household may tell that it is there.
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

The leak tests, `tests/Feature/Personal/Leak*Test.php` with what they share in `tests/Support/leaks.php`, ask for every page, API route and reading MCP tool as someone else, and search the answers for what is on a personal page. They go by the router, so a new route is included by itself. If the route has a parameter of a new name, give it a value in `householdParameters()`; until then the test fails. The page they search for has payments, a debt that is shown to others, one that isn't, a card, collected loans that are shown and some that aren't, a debt that has moved, expenses and shared expenses. They also compare whole answers with and without what is private, so a count, an order or a sum that gives something away fails too. They do not search what a new query parameter changes, the answers to requests that send something, or headers and redirects, so test those where you add them. If you add a figure or a text to a personal page, add it there, with a value that occurs nowhere else.

Give each text that must be missing an assertion of its own: `->not->toContain('a')->not->toContain('b')`. Pest lets `->not->toContain('a', 'b')` pass when only one of them is there, so `tests/Unit/NegatedAssertionsTest.php` refuses it.

To run one file:

```bash
vendor/bin/sail artisan test tests/Feature/Invoices/InvoiceConfirmApiTest.php
```

CI splits both runs over several runners with Pest's `--shard`, and balances them by how long each test class took: `tests/.pest/shards.json` for the unit and feature tests, `tests/.pest/shards-responsive.json` for the browser tests. A class that is missing there still runs, but the shard's log says that the file is out of date. Refresh the file of the suite and commit it whenever you add, change or remove tests, in the same pull request. A new test in a class that is already there gives no warning, so don't wait for one. Refresh it too when a log says so, or when the shards take very different times:

```bash
vendor/bin/sail pest --parallel --exclude-testsuite=Responsive --update-shards
vendor/bin/sail composer test:responsive -- --update-shards
```

Run all of the suite, since the file keeps only the classes that ran. Pest writes it only when every test passes. `artisan test --parallel` doesn't know `--update-shards`, so the first command calls Pest itself. A test file is never divided, so the slowest one decides how short a run can be: split it before you add a shard. The number of shards is the list `shard` of each job in `.github/workflows/ci.yml`.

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

## Going back a version

An older version runs on the newer database, since it doesn't undo migrations, and `migrate:rollback` is refused in production. So write a migration with that in mind, and try the code of the latest release against it. The steps for whoever runs a server are in [Deployment](deployment.md#upgrade).

2.8.0 on the database of the version with the history of debts works as it did before: it reads none of the new columns, and they have defaults for what it writes. What was entered for the history stays, but isn't shown. Look over two things after going forward again:

| What | Why |
|---|---|
| A balance that 2.8.0 replaced keeps what was borrowed with the old one | It changes only the amount, and doesn't know `borrowed_minor` |
| Older balances of a collected debt may be about no loan | It can delete the last loan they are about, which the newer version refuses |

2.6.0 on the database of the version with collected loans shows what it did before to everyone without such loans. It doesn't know the kind `collected`, so for a person who has a debt of that kind these fail with an error. 2.7.0 has the same kinds of debts as 2.6.0, so expect the same of it.

| What | Why |
|---|---|
| My month, My expenses and My debts. In the API a month, the coming ones, the debts and the overview. The same for those who see the whole page | They read all the person's debts |
| Closing a month, adding a line to it and entering an actual amount | The same |
| Opening the month at night, for that person. The others get theirs, and `homechecker:open-personal-months` ends with exit code 1 | The same |
| Picked payments, when the collected debt is one of them | They read the debts that are shown |
| The page of the collected debt, and any change of it | It reads the kind |
| Deleting it, when a debt has moved into it | The foreign key `personal_debts_moved_to_id_foreign` |

The page of a debt that has moved works, but shows it as if it hadn't. A balance or a payment can then be entered from after the move, which the newer version refuses. So going back takes the backup here too.

2.5.0 on the database of the version with expenses starts and shows what it did before, but these fail with an error, because the new constraints refuse what it writes:

| What | Why |
|---|---|
| Sharing picked payments, new or instead of the whole page | `personal_shares_expenses_with_all` wants `includes_expenses` to be false then, and 2.5.0 leaves it as it is |
| Reopening a personal month that the newer version closed | `personal_months_spending_frozen` allows frozen sums only in a closed month, and 2.5.0 doesn't clear them |
| Deleting a card that expenses are marked with | The foreign keys of `personal_expenses` and `personal_card_marks` |

It also knows nothing of the expenses, so Left is too high in open months, and in a closed one it isn't the sum of what is shown. That is why going back takes the backup.

In a development database, `migrate:rollback` undoes what was migrated last. For the history of debts it deletes the older balances, what was marked as new and what was told as borrowed, and nothing else. For collected loans it deletes them and their lines in every month, also closed ones, and brings back the debts that moved into them. For the four migrations of the expenses it deletes the expenses, the card marks, the categories and every answer about sharing.

## CI and releases

Every pull request runs all of the above, plus a check for known vulnerabilities in the dependencies. The `ci` check must pass before merging.

On `main`, a passing run publishes the `main` image. After that, [semantic-release](https://semantic-release.gitbook.io) decides from the commit messages whether to make a release:

| Commit | Release |
|---|---|
| `fix:`, `perf:`, or any type with the scope `deps` | Patch, `1.2.3` → `1.2.4` |
| `feat:` | Minor, `1.2.3` → `1.3.0` |
| A `BREAKING CHANGE:` footer | Major, `1.2.3` → `2.0.0` |
| `docs:`, `chore:`, `test:`, `ci:`, `refactor:` | None |

A release updates `CHANGELOG.md`, creates the tag and the GitHub release, and publishes the versioned image. The run on the tag doesn't repeat the tests: the release commit adds only the changelog to a commit that passed on `main`. If `.github/scripts/release-is-tested.sh` can't prove that, they run there too. Don't edit the changelog or create tags by hand.

The release job needs the secret `RELEASE_DISPATCH_PAT` in the GitHub environment of the same name. It is a fine-grained token from an administrator, limited to this repository, with read and write access to Contents and Actions. Releases stop when it expires.
