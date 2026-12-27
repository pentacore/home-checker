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
| `personal` | Your personal page, with your expenses and debts, and what others share with you of theirs, together with the abilities above |

- No ability includes another. A token with only `update` can't create anything.
- A token with `personal` also reaches your debts and what you spend: what you owe, the interest and the forecasts, each expense, and which card paid. That goes for tokens made before those existed too.
- `personal` does nothing by itself: reading your personal page needs `personal` and `read`, and changing it `personal` and the ability for the change. It is off unless you choose it when you create the token, and tokens made before it existed don't have it. Create a new token to get it.
- Confirming an invoice needs both `create` and `update`, because it can also add a cost.
- A token lasts 30 days, 90 days (the default), a year, or until you revoke it.
- Give a token only the abilities it needs. For an agent that should only answer questions, that is `read`.

A token acts as the member who created it, with that member's role. A contributor's token can only use `me`, the four reads under [Your own figures](#your-own-figures), the list of [categories](#categories) and the [personal page](#your-personal-page), except sharing an expense.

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

Errors are JSON with a `message`. Validation errors also have `errors`, listed per field. So does a change of a debt that is refused because the month is before the debt, or after a card has ended: the same sentence is then in `message` and under the field, such as `month` or `from`.

| Status | Meaning |
|---|---|
| 401 | The token is missing, wrong, expired or revoked |
| 403 | The token lacks the ability, or a contributor called an operation that is for managers |
| 404 | The record doesn't exist, belongs to another household, or is personal and not shared with you |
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

### Your personal page

Everything on the [personal page](user-guide.md#personal-page) is under `/api/v1/me/personal`, for every member. The token needs the ability `personal`, besides the usual one.

| Path | Methods | What |
|---|---|---|
| `/months` | `GET`, `POST` | List your months, or open one |
| `/months/{month}` | `GET`, `PATCH` | One month; enter what the pay really was |
| `/months/{month}/close`, `/reopen` | `POST` | Close or reopen it |
| `/months/{month}/lines`, `/lines/{line}` | `POST`; `PATCH`, `DELETE` | Add a line; enter what was really paid, or remove a line |
| `/coming` | `GET` | The 12 coming months |
| `/payments`, `/payments/{payment}` | `GET`, `POST`; `PATCH`, `DELETE` | Payments and extra incomes |
| `/payments/{payment}/prices`, `/prices/{price}` | `POST`; `DELETE` | Prices from a given month |
| `/debts` | `GET`, `POST` | Your debts and what they come to; add one |
| `/debts/{debt}` | `GET`, `PATCH`, `DELETE` | One debt month by month; change its name, comment or sharing, say whether it is new, or end a card |
| `/debts/history`, `/debts/{debt}/history` | `GET` | [What happened](#the-history-of-debts) to all debts, or to one, month by month |
| `/debts/{debt}/older-balances`, `/older-balances/{older}` | `POST`; `DELETE` | What was owed before you followed the debt, for the history only |
| `/debts/instalment` | `POST` | Work out what a [loan](#collected-loans) costs each month. It stores nothing, so the token needs only `read` |
| `/debts/{debt}/try` | `POST` | Try another payment. It stores nothing, so the token needs only `read` |
| `/debts/{debt}/balances`, `/balances/{balance}` | `POST`; `DELETE` | What was owed before the payment of a month |
| `/debts/{debt}/rates`, `/rates/{rate}` | `POST`; `DELETE` | Interest and fee from a given month |
| `/debts/{debt}/plans`, `/plans/{plan}` | `POST`; `DELETE` | How it is paid from a given month |
| `/collected-debts` | `POST` | Add [collected loans](#collected-loans): several loans with one payment |
| `/debts/{debt}/loans`, `/loans/{loan}` | `POST`; `PATCH`, `DELETE` | Add loans to them; rename one, say whether it is new, or delete it |
| `/debts/{debt}/loan-balances` | `POST` | What was owed on one or more of the loans before the payment of a month |
| `/debts/{debt}/loans/{loan}/balances/{balance}` | `DELETE` | Remove the balance of a loan |
| `/debts/{debt}/loans/{loan}/terms`, `/terms/{terms}` | `POST`; `DELETE` | Interest and lowest amount of a loan from a given month |
| `/debts/{debt}/moves/{month}` | `DELETE` | Undo the move of debts into collected loans that month |
| `/months/{month}/debt-payments` | `POST` | An extra payment, in a month without a line of the debt |
| `/months/{month}/debts/{debt}/paid` | `PUT` | What was really paid on a debt in an open month, with or without a line of it. Needs `create` and `update` |
| `/expenses`, `/expenses/{expense}` | `GET`, `POST`; `PATCH`, `DELETE` | What you spent in a month, and your part of the ledger's expenses apart from it; add, change or delete one of your own |
| `/expenses/coming` | `GET` | What is entered for a day after today |
| `/expenses/{expense}/share` | `POST` | Move your own expense to the household's ledger. Needs `create` and `delete`, and is only for managers. It can't be undone |
| `/ledger-entries/{entry}/card` | `PUT` | Which of your cards paid an expense in the ledger that you paid |
| `/overview` | `GET` | Where your money went, by category, in twelve months |
| `/pay`, `/pay/{pay}` | `GET`, `POST`; `DELETE` | Pay after tax |
| `/shares`, `/shares/{member}` | `GET`; `PUT` | Who may see what: `none`, `picked` or `all`, and whether `all` includes the expenses |
| `/shared` | `GET` | Who shares with you |
| `/shared/{owner}/payments` | `GET` | Their payments: the picked ones, or all of them |
| `/shared/{owner}/months`, `/months/{month}`, `/coming` | `GET` | Their months, when they share the whole page |
| `/shared/{owner}/debts`, `/debts/{debt}` | `GET` | Their debts, when they share the whole page |
| `/shared/{owner}/debts/history`, `/debts/{debt}/history` | `GET` | The history of their debts, when they share the whole page |
| `/shared/{owner}/expenses`, `/overview` | `GET` | Their expenses and overview, when they share those too |

- A figure that isn't known is `null`, never zero.
- `left` is what is left in the month, and `spread` the same with yearly payments spread out.
- A line with `counts: false` is no longer due that month and is in neither figure.
- Closing a month answers 422 when your part of the household can still change. Send `confirmed: true` to close it anyway.
- What isn't shared with you answers 404, as if it didn't exist, whatever your role.

#### Debts

[Debts](user-guide.md#debts) in the user guide explains how they are calculated.

- A balance (`balance_minor`) is what is owed before that month's payment, without interest not yet paid. For a card it is the bill.
- `way` is `same`, `straight`, `full`, `lowest` or, for collected loans only, `minimum`, and `interval` is `month` or `quarter`. `percent` and `lowest_percent` are strings.
- `forecast.outcome` is `paid_off`, `never`, `settles`, `grows` or `moved`. Only `paid_off` has a `payoff_month`, `payments` and `interest`. With `never`, `lowest_payment` is the lowest payment that does pay the debt off within 100 years.
- `is_over` tells whether nothing more is to be paid. It is `false` for an ended card that still owes something, though `ended_from` is set.
- `in_use` is a card that is used on and on, so that it has no last payment: go by `after_12_months`. `without_purchases` is a card counted without new purchases, whose figures are too low if it is used.
- To use a payment you have tried, store the same one under `plans` with `replace_later: true`. `replaces` in the answer to the try lists the later ones that go then.
- To say what was paid, take the month and an amount from `payable` of the debt and send it as `amount_minor` to `/months/{month}/debts/{debt}/paid`. It changes the debt's line, or adds an extra payment when there is none. 0 means that nothing was paid, and `null` takes the amount away so that the plan counts again. Without a line `null` does nothing, and a `note` sent with it is not kept. A `note` that is left out stays as it is. The answer is the debt as in the list. A closed month answers 409, and one that isn't opened 404.
- One debt lists at most 600 months. When there are more, ask again with `from` set to `next_from`.
- A line of a month that comes from a debt has its `debt_id`, and `debt_left` is what is owed after the payment. In an open month of your own, `debt_payable` is the same as `payable` of the debt. `asks_for_bill` is `true` when a card has no balance for that month. `cards_without_purchases` in a coming month names the cards that make `left` and `spread` too high if they are used.

#### Collected loans

[Collected loans](user-guide.md#collected-loans) in the user guide explains how a payment is divided. That is calculated, and the lender may do it in another way: say so when you show it.

| Request | MCP tool |
|---|---|
| `POST /collected-debts` | `homechecker_personal_collected_debts_create` |
| `POST /debts/{debt}/loans` | `homechecker_personal_debt_loans_create` |
| `POST /debts/instalment` | `homechecker_personal_debt_instalment_show` |
| `PATCH /debts/{debt}/loans/{loan}` | `homechecker_personal_debt_loans_update` |
| `DELETE /debts/{debt}/loans/{loan}` | `homechecker_personal_debt_loans_delete` |
| `POST /debts/{debt}/loan-balances` | `homechecker_personal_debt_loan_balances_create` |
| `DELETE /debts/{debt}/loans/{loan}/balances/{balance}` | `homechecker_personal_debt_loan_balances_delete` |
| `POST /debts/{debt}/loans/{loan}/terms` | `homechecker_personal_debt_loan_terms_create` |
| `DELETE /debts/{debt}/loans/{loan}/terms/{terms}` | `homechecker_personal_debt_loan_terms_delete` |
| `DELETE /debts/{debt}/moves/{month}` | `homechecker_personal_debt_moves_delete` |

- They are a debt of the `kind` `collected`. Read, change, try, share and delete it as any other, but add it with `/collected-debts`: `/debts` refuses that kind.
- `way` is `same`, with the `amount_minor` of all the loans together, or `minimum`. In `plans` and `try`, `interval` and `due_from` can be left out.
- Its own `balances` and `rates` are empty, since the loans have them. `/loan-balances` takes several at once in `balances`, each with `loan_id` and `balance_minor`. All are stored, or none.
- When the lender doesn't show a loan's lowest amount, `/debts/instalment` works it out from `original_minor`, `currency`, `percent` (the nominal yearly interest) and `months`, the whole time from the start, at most 600. `monthly` is the same amount every month, rounded to the nearest minor unit so that a little can be left when the time is over, and `left` is what is owed after the number of payments in `paid`, 0 when it is left out. Nothing is stored. It is an estimate, so let the owner check it before you store it as `minimum_minor`.
- To move debts into it, send their ids in `move_debt_ids`, and `came_with_move: true` on the loans that they become. A debt can't move when it is in another currency, is collected itself, has already moved, or has a balance, an actual amount, a closed line or a purchase marked with it in that month or later. A later rate or plan doesn't stop it.
- Moving debts in, and replacing a payment with `replaces_payment_id`, need only the ability `create` (with `personal`), though they end what was there.
- `DELETE .../moves/{month}` answers with the debt, or with 204 when it had no other loans and is gone.

A debt tells more than before. Unless it says so below, the fields are there for every kind of debt. Nothing that was there has changed:

| Field | What |
|---|---|
| `loans` | Each loan with `left`, `percent`, `minimum`, what it `gets` of the next payment, `payoff_month`, `is_cleared`, `balances` and `terms`. Empty for other kinds |
| `minimums` | The lowest amounts together in the month in `counted_from`. A lower fixed payment is allowed, but say so. `null` for other kinds |
| `moved` | Where the debt went, and from which month (`from`); else `null`. `left` is 0 from that month. Before it, `is_over` is already true, but `left`, `counted_from` and `next_payment` are those of its next payment, or 0 and `null` once the last one is made, while the other debt already counts the loans it became with their first balances. Never add the two: use `total_left` |
| `payable` | The open months in which something can be entered as paid, the present one first and then the latest: `month`, whether a payment is `due`, `note`, `planned`, `actual` (`null` when nothing is entered), `all` that pays the whole debt (for a card the bill), and `lowest`, the minimums of collected loans together (`null` for other kinds, and while a loan that owes something has none). With `interest_waits` the interest so far is not in `all`: it is paid with the next payment due. No month from that of a move on is among them. Only for the owner |
| `moves` | The debts that moved here by month, with the ids of the loans that came with them. Only for the owner, as is `came_with_move` of a loan |
| `months[].loans`, `months[].overpaid` | The part of each loan in the month, and what was paid beyond all that was owed. Only for collected loans |

The list of debts has only `minimums`, `moved` and `payable` of these. The answer to a try has `loans` with the month each is paid off, `now` and `tried`.

#### The history of debts

The history tells why what you owe changed. It is worked out from what is stored each time, so a correction changes it.

| Request | MCP tool |
|---|---|
| `GET /debts/history` | `homechecker_personal_debts_history` |
| `GET /debts/{debt}/history` | `homechecker_personal_debt_history_show` |
| `POST /debts/{debt}/older-balances` | `homechecker_personal_debt_older_balances_create` |
| `DELETE /debts/{debt}/older-balances/{older}` | `homechecker_personal_debt_older_balances_delete` |
| `GET /shared/{owner}/debts/history` | `homechecker_personal_shared_debts_history` |
| `GET /shared/{owner}/debts/{debt}/history` | `homechecker_personal_shared_debt_history` |

`months` has the months up to the present one, the earliest first and at most the latest 600. Months in which nothing was owed and nothing happened are left out. In each, `owed_after` = `owed_before` + `started` + `moved` + `new` + `corrections` + `costs` - `paid`:

| Field | What |
|---|---|
| `started` | What was owed when you began to follow the debt. It isn't new debt |
| `moved` | What came with debts that moved in, below zero what left when the debt moved |
| `new` | A new debt or loan, what was borrowed, and what was bought on a card. With `expected: true` some of the purchases are only expected, since the next bill isn't entered |
| `corrections` | Any other difference between a balance you entered and what was calculated, up or down |
| `costs` | Interest and fees |
| `paid`, `planned` | What was paid, and what was to be paid. With `by_plan: true` nothing is entered and the debt has no line in a closed month, so `paid` is only the plan |
| `overpaid` | What was paid beyond all that was owed |
| `change` | `owed_after` - `owed_before`, without `started` and `moved` |

Beside the months:

| Field | What |
|---|---|
| `periods` | How much more is owed after the present month than after `from`, for the latest 12 months (`12`) and for all that are listed (`all`). Each is `null` when there are no months |
| `costs_this_year` | Interest and fees since January |
| `above_plan` | All that was paid beyond the plan since the start. The months below it aren't set off against it, and for all debts neither are the debts against each other: don't work it out from the sums in `months` |
| `below_plan` | The months in which less was paid than planned |
| `line` | What is owed after each month, with older balances and 12 months of forecast. `kind` is `known`, `between` (on a straight line between two balances), `partial` (a debt in `missing` was there but has no figure) or `coming`. In the month of an older balance, it is what was owed before that month's payment |
| `joins` | Where the line rises only because something that was there before gets its first figure. It isn't new debt |
| `older` | The older balances, each with its `id`, `amount` and the `change` from the one before. Only for one debt |

- All debts are in the household's currency at today's rate for every month, and each month has the figures of the debts that have something that month in `debts`. One debt is in its own currency.
- What isn't known is `null`, never 0 or an empty list. When an exchange rate is missing, `months`, both `periods`, `costs_this_year`, `above_plan`, `line` and `joins` of all debts are `null`. When only a debt that is still to come needs the rate, just `line` and `joins` are. When a debt has grown past what can be counted, `line` ends before that and the sums are `null`; `months` is `null` for all debts, and ends before that for the debt itself. `below_plan` is never `null`, but for such a debt it has only the months before that.
- Add `?loan=` with the id of a loan to have the history of that loan alone. It has no plan of its own, so `planned` is its share of what was paid, `overpaid` and `above_plan` are 0, and `older` isn't there. A loan of another debt answers 404.
- Send older balances as `balances`, 1 to 120 at once, each with `month` and `amount_minor`. The month must be before the first one of the debt and at most 10 years back. All are stored, or none. A balance for the same month is replaced. The answer is the history of the debt: 201 when any was added, else 200. They change no month and no forecast.
- On collected loans the older balances are what the first loans were owed together, but not those that came with a move: enter those on the debts that moved. A new debt takes none.

What the history needs to know is given with the debts. All of it is optional:

| Field | Where | What |
|---|---|---|
| `is_new` | When you add a debt or a loan, and in the `PATCH` of either | Whether it was taken in its first month, and not only followed from then. `false` when left out. A loan with `came_with_move` can't be new, nor can a debt with older balances. In answers it is `null` for a debt that is collected loans, since each loan has its own |
| `borrowed_minor` | With a balance of a debt or a loan | How much of the balance is new borrowing. The history counts it as far as the balance is above what was calculated, and the rest is a correction. 0 when left out, also when it replaces a balance. It can't be more than the balance, and not on a card or with the first balance. Answers have it as `borrowed` in `balances` |

When a value you send is refused, `errors` names its field, such as `balances.1.borrowed_minor` or `balances.1.month` for the second row. A refusal that isn't about a field, as when something can't be deleted, has only a `message`.

#### Expenses and the overview

[What counts where](user-guide.md#what-counts-where) in the user guide explains why the two differ.

- `left` of a month is after the expenses. `expenses` is what has left your money, the whole of the shared ones you paid included. `upcoming` is the part of it whose day has not come. `on_card` is what cards paid, and is in neither.
- `moves` is what the ledger says was lent and paid back, above zero for money in, and `moves_out` the part that went out. `ledger_change` is what `left` of a closed month would differ by with the ledger as it is today; `null` when that is nothing.
- `expenses` and `moves` are `null` in a month that was closed before they counted. In one that was opened before that, `expenses` has your own alone and `moves` is 0.
- `counts_ledger` is `false` for a month that was opened before the ledger counted. The shared entries are then in no figure of that month. In the list of your own expenses they are still there, with `counts: false`. In `/expenses/coming`, which is of no single month, `counts_ledger` is `null`.
- The overview gives twelve months that end with `month`. Only the last has the `entries` of each row; ask for another month to see its.
- `total` is `null` as long as something is `missing`: `household`, `rate`, `debt` or `before_start`. `incomplete` means that a cost without a figure counts as zero, and `without_figure` names those. Never compare a month that is `running`, `incomplete` or without a `total` with another, nor two months that differ in `counts_ledger`.
- `explanation` is the difference between the total and what went out of `left`, to the öre.
- A request that adds an expense has no key against repeats. If the answer is lost, read the list before you send it again.
- In a closed month only the category of an expense can be changed; anything else answers 409.

#### Sharing the expenses

- `includes_expenses` in `/shares` is `true`, `false` or `null`. `null` means that you haven't answered: the page was shared before there were expenses, or without saying. The member then sees nothing of them, and can't tell that from a no.
- To share the whole page with someone new, or to raise it to that, send `level: "all"` with `includes_expenses`, `true` or `false`. `level: "all"` alone is never a yes: the expenses stay hidden, `includes_expenses` is `null` and the app asks you. For a page that is shared already, it keeps the answer as it was.
- Send `includes_expenses` alone to answer. It never starts a sharing: when the whole page isn't shared, it answers 422, and so does `includes_expenses` with less than `all`.
- `views` in `/shared` has `expenses` when there are any to ask for.
- In a shared month, `left_before_expenses` is `true` when the owner doesn't share the expenses. `left` and `spread` are then before them, and the fields of the expenses aren't there. Nor is `category_id` on lines, payments and debts.
- `ledger_change` is never in a shared month.

A contributor who may see someone's expenses doesn't see the household's ledger, so the answers have another shape:

| | A manager gets | A contributor gets |
|---|---|---|
| Month | `expenses` with the whole of the shared ones the owner paid, `moves` and `moves_out` | `expenses`, `upcoming` and `on_card` of the owner's own alone, and `ledger`, all that the ledger adds to `left`, as one figure |
| Overview | `explanation`, and `covered` on a card's bill | Neither. The household is one row, and so are the shares of entries they have no part in, with `kind` `ledger` and no `entries` |
| Expenses | All of them | The owner's own, and the shared ones they have a part in themselves |

### Categories

| Request | MCP tool | What |
|---|---|---|
| `GET /api/v1/categories` | `homechecker_categories_list` | The household's categories, the removed ones last. For contributors too |
| `POST /api/v1/categories` | `homechecker_categories_create` | Add one. The name of a removed one brings that back, with its id |
| `PATCH /api/v1/categories/{category}` | `homechecker_categories_update` | Rename, move, remove or bring back |
| `DELETE /api/v1/categories/{category}` | `homechecker_categories_delete` | Remove. What has it keeps it |
| `GET /api/v1/statistics/categories` | `homechecker_statistics_categories` | Where the household's money went, in each month it has opened |

`category_id` is on costs, month lines, ledger entries, and personal payments, debts, lines and expenses. `null` takes it away. It can only be set on a month line that is not of a cost, a payment or a debt: any other has the category of that.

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
| Your personal page | `personal_months`, `personal_month_lines`, `personal_coming`, `personal_payments`, `personal_payment_prices`, `personal_debts`, `personal_debt_balances`, `personal_debt_rates`, `personal_debt_plans`, `personal_debt_payments`, `personal_debt_paid`, `personal_collected_debts`, `personal_debt_loans`, `personal_debt_loan_balances`, `personal_debt_loan_terms`, `personal_debt_moves`, `personal_debt_history`, `personal_debt_older_balances`, `personal_expenses`, `personal_ledger_card`, `personal_overview`, `personal_pay`, `personal_shares`, `personal_shared` |
| Costs | `cost_groups`, `cost_items`, `cost_item_versions`, `utility_readings` |
| Months | `months`, `month_lines`, `month_transfers`, `forecast` |
| Categories | `categories` |
| Ledger | `ledger_entries`, `ledger_balances`, `ledger_parties` |
| Invoices | `invoice_imports` |
| Mortgage | `mortgage`, `mortgage_parts`, `mortgage_part_terms`, `mortgage_actuals`, `mortgage_scenarios`, `mortgage_projection`, `property`, `property_valuations`, `amortisation_rules`, `amortisation_status` |
| Statistics | `statistics` |

- **Errors:** a failed call returns a tool error with the same status and message as the API.
- **Long schemas:** some tools list nested fields by name only. The full schema is in the resource `homechecker://schema/tools/{tool}`.
- **History:** every change an agent makes to the household's data is recorded with the token and tool it used. Changes to your personal page aren't recorded.

> [!CAUTION]
> An agent whose token has both `create` and `update` can confirm invoices itself. Leave out one of them if a person should always do that. With `create`, `delete` and `personal` it can move a private expense to the ledger, where others read it.
