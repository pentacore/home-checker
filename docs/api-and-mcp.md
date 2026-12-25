# API and MCP

Scripts and AI agents can work with the household's data in two ways:

- **REST API** at `/api/v1`
- **MCP server** at `/mcp`, with one tool for each API operation

Both use the same access tokens, permissions, validation and limits.

## Create a token

Go to **Settings → API tokens**, choose what the token may do and how long it lasts, and copy it. It is shown only once.

| Ability | Allows |
|---|---|
| `read` | Reading data |
| `create` | Adding new records |
| `update` | Changing existing records |
| `delete` | Removing records |

- No ability includes another. A token with only `update` can't create anything.
- Confirming an invoice needs both `create` and `update`, because it can also add a cost.
- A token lasts 30 days, 90 days (the default), a year, or until you revoke it.
- Give a token only the abilities it needs. For an agent that should only answer questions, that is `read`.

A token acts as the member who created it, with that member's role. A contributor's token can only use `me` and the four `me/*` reads below.

Tokens, passwords, two-factor authentication, passkeys and your own name and email can only be managed in the web app. So can the accounts of others: adding a member, changing an email or role, making a password link, removing two-factor login, deactivating and reactivating. A token that leaks therefore can't create or take over an account. Through the API a manager can list members, change a member's name and language, and set contributions and incomes.

## Use the API

```bash
curl https://home.example.com/api/v1/months \
    -H "Authorization: Bearer $HOMECHECKER_TOKEN" \
    -H "Accept: application/json"
```

The full reference is generated from the code. In a local development environment it is at `/docs/api`, with the OpenAPI document at `/docs/api.json`. Neither is available in production.

### Amounts

Money is always a whole number of minor units with a currency code. This is 1 234.50 kr:

```json
{ "minor": 123450, "currency": "SEK" }
```

In requests, the same amount is sent as separate fields, such as `amount_minor` and `currency`. Rates and percentages are strings, so that they aren't rounded.

### Errors

Errors are JSON with a `message`. Validation errors also have `errors`, listed per field.

| Status | Meaning |
|---|---|
| 401 | The token is missing, wrong, expired or revoked |
| 403 | The token lacks the ability, or a contributor called an operation that is for managers |
| 404 | The record doesn't exist, or belongs to another household |
| 409 | The current state doesn't allow it, such as changing a closed month or an amount marked as received |
| 422 | The input isn't valid |
| 429 | Too many requests; wait the number of seconds in `Retry-After` |
| 503 | An exchange rate couldn't be fetched |

### Your own figures

These work for every member, contributors too, and tell of nobody else's figures:

| Request | MCP tool | Returns |
|---|---|---|
| `GET /api/v1/me/contributions` | `homechecker_my_contributions_list` | What you contribute, from which month |
| `GET /api/v1/me/transfers` | `homechecker_my_transfers_list` | What you transfer, month by month |
| `GET /api/v1/me/ledger/entries` | `homechecker_my_ledger_entries_list` | The ledger entries you are part of |
| `GET /api/v1/me/ledger/balances` | `homechecker_my_ledger_balances_list` | What you and others owe each other |

### Changes in 2.0.0

Callers written for 1.x need these changes:

| Where | 1.x | 2.0.0 |
|---|---|---|
| Month, and each forecast month | `partner_id` | `member_id` in each of `transfers` |
| The same | `transfer` | `transfers`, one for each person besides the payer, with the same fields and `member_id`, `kind`, `parts` and `reduction` |
| Month line | `partner_part`, `payer_part` | `part` in each of `shares`, the payer's first |
| Month totals | `partner_parts` | `parts` in each of `transfers`. New in the totals is `fixed_contributions` |
| Household | `partner_rounding` | `transfer_rounding` |
| `PATCH /household` | `partner_rounding_minor` | `transfer_rounding_minor` |
| The same | `payer_id` could be any member | Must be an active manager, and applies to months opened from then on |
| Set an override or mark as received | `PATCH /months/{month}` with `transfer_override`, `transfer_received` | `PATCH /months/{month}/transfers/{member}` with `override`, `received` |
| The same, MCP tool | `homechecker_months_update` | `homechecker_month_transfers_update` |
| Statistics overview | `partner_id` | `people`, everyone who took part |
| Each month there | `partner_id` | `member_id` in each of `members`, with their `role` |
| Each month there, and the totals | `payer_part`, `partner_part`, `transfer` | `amount` in each of `members` |
| The same | `transfer_calculated`, `partner_parts_unrounded` | `calculated`, `parts_unrounded` in each of `members` |
| Each month there | `transfer_overridden`, `transfer_override_reason` | `overridden`, `override_reason` in each of `members` |
| The totals there | `transfer_overridden_months` | `overridden_months` in each of `members` |

`payer_id` stays where it was. The answer to a changed transfer is still the month in full.

### Utilities paid the month after

A cost item has `paid_month_after`: whether a utility is paid the month after it is used. It is `false` unless it is set, and only a utility can have it.

The `{month}` in `PUT /api/v1/cost-items/{item}/readings/{month}` is always the month the cost counts in, whatever the setting. With the setting on, what was used in November is saved under `2026-12`. The month of use must have begun, so December's use can be saved under `2027-01` in December.

`used_month` says which month the utility was used in. It is in each reading, in each reading of `GET /api/v1/statistics/utilities`, and in each line of a month (`null` for a line that is not of a utility). With the setting off it is the month the cost counts in.

### Limits

| What | Default |
|---|---|
| Requests to the API and MCP together, per token | 120 a minute |
| Invoice uploads, per member | 20 a minute |
| Invoice files, per household | 200 in 24 hours |

They can be changed in the [configuration](deployment.md#optional-settings).

## Connect an AI agent

The MCP server uses streamable HTTP and needs a token in the `Authorization` header. It doesn't support OAuth, so the client must let you set a header.

For Claude Code:

```bash
claude mcp add --transport http homechecker https://home.example.com/mcp \
    --header "Authorization: Bearer $HOMECHECKER_TOKEN"
```

Tools are named `homechecker_<group>_<verb>`, such as `homechecker_months_show` and `homechecker_ledger_entries_create`. They cover:

| Area | Tool groups |
|---|---|
| Household | `me`, `household`, `members`, `member_incomes`, `member_contributions`, `contacts`, `audit` |
| Your own figures | `my_contributions`, `my_transfers`, `my_ledger_entries`, `my_ledger_balances` |
| Costs | `cost_groups`, `cost_items`, `cost_item_versions`, `utility_readings` |
| Months | `months`, `month_lines`, `month_transfers`, `forecast` |
| Ledger | `ledger_entries`, `ledger_balances`, `ledger_parties` |
| Invoices | `invoice_imports` |
| Mortgage | `mortgage`, `mortgage_parts`, `mortgage_part_terms`, `mortgage_actuals`, `mortgage_scenarios`, `mortgage_projection`, `property`, `property_valuations`, `amortisation_rules`, `amortisation_status` |
| Statistics | `statistics` |

- **Errors:** a failed call returns a tool error with the same status and message as the API.
- **Long schemas:** some tools list nested fields by name only. The full schema is in the resource `homechecker://schema/tools/{tool}`.
- **History:** every change an agent makes is recorded with the token and tool it used.

> [!CAUTION]
> An agent whose token has both `create` and `update` can confirm invoices itself. Leave out one of them if a person should always do that.
