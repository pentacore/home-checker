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

Tokens, passwords, two-factor authentication, passkeys and your name and email can only be managed in the web app.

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
| 403 | The token lacks the ability |
| 404 | The record doesn't exist, or belongs to another household |
| 409 | The current state doesn't allow it, such as changing a closed month |
| 422 | The input isn't valid |
| 429 | Too many requests; wait the number of seconds in `Retry-After` |
| 503 | An exchange rate couldn't be fetched |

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
| Household | `me`, `household`, `member_incomes`, `member_contributions`, `contacts`, `audit` |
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
