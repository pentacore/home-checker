# HomeChecker architecture

HomeChecker is the shared household finance app of two people (Sam and Alex): recurring monthly costs and utilities, a ledger of who owes whom, a mortgage tracker, AI invoice import and statistics. It replaces a Google Sheet.
The full design is in `docs/superpowers/specs/2026-12-16-household-finance-design.md`; that folder is local only and never committed.

- Same stack as the sibling projects Loki (`~/Development/loki`), Media-manager (`~/Development/media-manager`) and riverstream (`~/Development/riverstream`): PHP 8.5, Laravel 13, Inertia 3, Vue 3.5, TypeScript, Tailwind 4, reka-ui, Wayfinder, Typefinder, Pest 5, Pint, PostgreSQL, Valkey (Redis, used for cache, queue and session), Sail, Sanctum, `laravel/mcp`. Check a sibling before inventing a structure.
- Money is an integer in minor units plus an ISO currency code. Never floats. The base currency is SEK.
- Tests are Pest only: `it('<verb>s ...')`, chained `expect(...)->and(...)`, no PHPUnit class syntax, literal URLs in HTTP tests.
- Pint runs with `declare_strict_types` and phpstan at level 7, so every PHP file starts with `declare(strict_types=1);`. `vendor/bin/sail composer test` runs lint, Rector, phpstan, the frontend check, vue-tsc, vitest and Pest, and must stay green.
- Registration is closed: the Fortify registration feature is off and `/register` answers 404. Household members are created by hand (`artisan` or a seeder).
- The UI must be responsive: every page, component and dialog works at any window size from 375 px wide to a wide desktop, with no sideways page scroll (wide tables scroll inside their own container).
- No UI-only capability: each UI action is a `/api/v1` operation, and the MCP server has one tool per operation, added in the same change. The exceptions are creating and revoking API tokens, and account security (password, two-factor, passkeys, profile name and email): both are UI only, because they must not be reachable by a token. There is no account deletion: members are created by hand, and a profile change keeps the account verified but asks for the password first.
- The API and MCP require a Sanctum personal access token whose abilities are exactly `read`, `create`, `update` or `delete`.
- Domain logic lives in `app/<Domain>/` (`Money`, `Households`, `Currency`, `Audit`, `Costs`, `Utilities`, `Sheet`, `Mcp`); controllers are thin layers over it.
- Household data is written through `Audited` models (`App\Audit\Audited`): every create, update and delete is recorded in the append-only `audits` table with the channel (`web`, `api`, `mcp`, `cli`), user, token and, for an MCP call, tool and call id. A model using it implements `auditHouseholdId()`, and each audited model needs a morph alias in `AppServiceProvider::configureMorphMap()`. A bulk query or raw SQL bypasses the trail, so do not write household data that way. A non-model event goes through `Audit::record()`.
- Design docs under `docs/superpowers/**` and `.superpowers/**` are gitignored and never committed. Commit messages carry no `Co-Authored-By` trailer and no AI attribution.
- Anti-goals, a failure even if it works: editing an old rule silently rewrites history; the AI saves anything without a person confirming it; money in floating point, or a total that cannot be explained line by line; a capability in the UI but not in the API and MCP.
