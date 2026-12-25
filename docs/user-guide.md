# User guide

How to use HomeChecker from month to month. To install it, see [Deployment](deployment.md).

## Before the first month

1. **Create the first member.** There is no sign-up page. Whoever runs the server does this with a command; see [Create the first member](deployment.md#4-create-the-first-member). That person is a manager and the *payer*, the one who pays the bills.
2. **Secure your account.** Under **Settings → Security**, turn on two-factor authentication or add a passkey.
3. **Add the others** under **Settings → Members**, if you aren't alone. See [Members](#members).
4. **Enter your incomes** under **Settings → Household**. They decide the income split, so when two or more share the costs, a month can't be opened without them. You can also change the payer here, and what each transfer is rounded up to.
5. **Add your costs** under **Costs**. A new household starts with four groups:

| Group | Default split |
|---|---|
| Boende (housing) | By income |
| Lån (loans) | By income |
| El & vatten (electricity and water) | Equal |
| Övrigt (other) | Equal |

## Members

A household has one or more members. Each member signs in with their own email address and has a role:

| | Manager | Contributor |
|---|---|---|
| Months, costs, mortgage, invoices, statistics, history and everyone's incomes | Yes | No |
| Add and change members | Yes | No |
| Ledger | All of it | Reads the entries they are part of, and their own balance |
| What they pay each month, and whether it is marked as received | Everyone's | Their own |
| Their own profile, security, appearance and API tokens | Yes | Yes |

A contributor's home page shows what they pay, to whom, and earlier months. They don't see the costs behind the amount. The payer is always a manager, and there is always at least one manager.

### Contributions

What a member contributes applies from a month you choose:

- **Share of the costs:** takes part in the split of every shared cost.
- **Fixed amount:** pays the same amount every month.
- **Does not contribute.**

The payer always takes a share and never transfers anything.

Choose **Contribution** on a member to change it. The month must be after the latest closed one, so closed months don't change. Saving again with the same start month replaces the contribution; if the person's transfer is already marked as received in an open month from then on, remove the mark first. A share needs an income when two or more share the costs, and the form asks for it if it is missing.

What one person contributes also changes what the others on a share transfer. If that would alter an amount already marked as received, the change is refused, also when you add or deactivate a member. Remove the mark first, or let the change start after that month.

### Manage members

Under **Settings → Members**, a manager can, after confirming their own password:

- **Add member:** name, email, language, role and contribution. You then get a link to hand over.
- **Edit:** name, email, language and role.
- **More → New password link:** for someone who has forgotten their password. The old one works until the link is used.
- **More → Remove two-factor login:** for someone who has lost their phone. Their passkeys are removed too.
- **More → Deactivate:** choose the last month they contribute, the current month at the latest. They are signed out at once and their API tokens stop working. Their name stays in old months, the ledger and the history, and payments can still settle a balance with them.
- **Reactivate:** they sign in as before. API tokens stay revoked, and you set a contribution again.

You can't deactivate yourself, the payer or the last manager, or make any of them a contributor. The person gets a notice at their next sign-in of what was done to their account, and the history records it.

A password link is valid for 7 days, works once and is shown only when you make it. A person has one link at a time, so a new one replaces the old. It also stops working if their password is changed another way, if they are deactivated, or if the manager who made it is deactivated or made a contributor.

> [!IMPORTANT]
> A manager who makes a password link could use it to sign in as that person. It can't happen unnoticed, since the old password then stops working and it is recorded, but it means that what only you can see is private by agreement and trace, not by encryption. The same is true of anyone who can administer the server.

Changing your own password, under **Settings → Security**, signs you out of your other browsers.

## Months

A month is in one of three states:

- **Planned:** calculated from your costs. Nothing is stored yet.
- **Open:** each cost has its own line, and you can enter amounts.
- **Closed:** frozen. Later changes to incomes, costs or rounding don't affect it.

The current month opens by itself during the night. You can also open the current or an earlier month by hand, but not a future one.

**In an open month** you can:
- enter what a cost actually came to, in place of the planned amount;
- add a one-off line, such as a present;
- mark part of a cost as paid from savings, which leaves that part out of the split;
- type an exchange rate by hand for a cost in another currency;
- replace a person's calculated transfer with your own amount, giving a reason;
- mark a person's transfer as received, which you can also do after closing. While it is marked, a [contribution](#contributions) that would change its amount is refused.

A month keeps the people it was opened with, unless a contribution changes. Reopening a closed month brings back the people and fixed amounts it was closed with. A change of payer applies to months opened afterwards.

**Close the month** when the amounts are right. If you find a mistake later, reopen it, fix it and close it again. The history shows who reopened it.

### How the transfers are calculated

The payer and everyone on a share split each line by its own rule, after any part paid from savings is taken off:

- **Equal:** the same part each.
- **By income:** in proportion to their incomes on the first day of the month.

Fixed amounts then lower the costs for everyone who shares, the payer too, in proportion to what each would have paid. Each person on a share transfers their parts less that reduction, never below zero, rounded up once to the step set for the household. A fixed amount isn't rounded. The payer carries what is left, so the transfers and the payer's part always add up to the shared costs. If the transfers add up to more than the costs, the month shows the difference as a surplus.

For example, with shared costs of 18 000 kr, where Sam (the payer) would carry 11 000 kr and Alex 7 000 kr, and Kim pays a fixed 1 800 kr:

| | Before | Lower by | Pays |
|---|---|---|---|
| Alex | 7 000 kr | 1 800 × 7 000 / 18 000 = 700 kr | 6 300 kr |
| Kim | | | 1 800 kr |
| Sam | 11 000 kr | 1 100 kr | 9 900 kr |

An amount you set by hand replaces only that person's transfer, and the payer takes the difference.

Someone living alone, or the only one on a share, carries all the costs apart from any fixed amounts.

## Costs

When an amount or split changes, add a new version that applies from a given month. Earlier months keep the version they had. Open months are planned again, but closed months stay as they are.

A cost can be in another currency. It is converted at the day's rate.

## Utilities

The amount of a utility comes from a monthly reading:

- **Electricity:** spot price, variable cost and markup in öre per kWh, the usage in kWh and the grid fee. The table also shows what the electricity cost before the grid fee, and what you really paid per kWh: the total divided by the usage.
- **Other metered supplies**, such as water: a unit price and a quantity.

Until a month has a reading, the forecast uses the average of the last three.

Some utilities, such as electricity, are billed the month after they are used. Turn on **Paid the month after it is used** for such a cost, when you add it or later under **Settings** on the Costs page. You then pick the month of use when you save a reading: what you used in November counts in December, when you pay it. The usage is shown in November and the cost stays in December, and you can enter December's use before January has begun. You can turn the setting on and off at any time; no amount changes.

## Ledger

The ledger is for money outside the monthly costs. It covers the members, and contacts you add yourself. An entry is one of:

- **Expense:** one person paid, and the cost is split equally, by amount or by percentage.
- **Debt:** one person owes another an amount.
- **Payment:** someone paid back what they owed.

Each pair has one balance, with debts in both directions set off against each other. Only a payment can name a deactivated member.

## Invoices

1. **Upload** up to 10 PDFs at a time, at most 10 MB each.
2. **Wait** while the AI reads the supplier, amounts, dates and usage.
3. **Review** the result beside the PDF. Correct anything that is wrong, and choose the month and the cost it belongs to.
4. **Confirm.** Only now is it booked on the month.

You can book an invoice on an existing cost, a new cost or a one-off line. HomeChecker remembers which cost you chose for a supplier and suggests it next time. It also warns you if the invoice looks like one you have already booked, or if the month is closed.

An invoice that couldn't be read is marked as failed. Discard it and upload it again.

> [!NOTE]
> The PDF is sent to the AI provider your installation is configured with.

## Mortgage

Set it up in this order:

1. Add your home and what it was valued at when you bought it.
2. Create the mortgage.
3. Add each loan part with its balance, interest rate and monthly amortisation.
4. Link your loan cost to the mortgage, so that open months get their planned amount from it.

You can then:
- see the projected balance, interest and payments until the loan is paid off;
- enter the interest and amortisation the bank actually charged;
- compare scenarios with other rates, amortisation, lump sums or valuations;
- see what the amortisation requirement asks of you, and when you will pass a limit.

> [!IMPORTANT]
> The amortisation figures are guidance based on the data you entered. Your bank makes the actual decision.

## Forecast, statistics and history

- **Forecast** shows coming months, calculated from today's costs, incomes and exchange rates.
- **Statistics** covers closed months: totals per group and person, each cost over time, what has changed since a given month, year over year, utilities, and mortgage interest.
- **History** lists every change to the household's data: who made it, when, and whether it came from the web app, the API, an AI agent or the server. Entries can't be edited or removed.

## Language

Choose Swedish or English under **Settings → Profile**. Each member has their own setting, and a manager can also set it under **Settings → Members**. The names of groups and costs are shown as they were written.
