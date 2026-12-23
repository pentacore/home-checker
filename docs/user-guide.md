# User guide

How to use HomeChecker from month to month. To install it, see [Deployment](deployment.md).

## Before the first month

1. **Create both members.** There is no sign-up page. Whoever runs the server creates each member with a command; see [Create the members](deployment.md#4-create-the-members). The first member becomes the *payer*, the one who pays the bills. The other is the *partner*, who transfers their share to the payer.
2. **Secure your account.** Under **Settings → Security**, turn on two-factor authentication or add a passkey.
3. **Enter your incomes** under **Settings → Household**. A month can't be opened without them, because they decide the income split. You can also change the payer here, and what the monthly transfer is rounded up to.
4. **Add your costs** under **Costs**. A new household starts with four groups:

| Group | Default split |
|---|---|
| Boende (housing) | By income |
| Lån (loans) | By income |
| El & vatten (electricity and water) | Equal |
| Övrigt (other) | Equal |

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
- replace the calculated transfer with your own amount, giving a reason;
- mark the transfer as received, which you can also do after closing.

**Close the month** when the amounts are right. If you find a mistake later, reopen it, fix it and close it again. The history shows who reopened it.

### How the transfer is calculated

Each line is split by its own rule, after any part paid from savings is taken off:

- **Equal:** half each.
- **By income:** in proportion to your incomes on the first day of the month.

The partner's parts are added up and rounded up once, to the step set for the household.

## Costs

When an amount or split changes, add a new version that applies from a given month. Earlier months keep the version they had. Open months are planned again, but closed months stay as they are.

A cost can be in another currency. It is converted at the day's rate.

## Utilities

The amount of a utility comes from a monthly reading:

- **Electricity:** spot price, variable cost and markup in öre per kWh, the usage in kWh and the grid fee. The table also shows what the electricity cost before the grid fee, and what you really paid per kWh: the total divided by the usage.
- **Other metered supplies**, such as water: a unit price and a quantity.

Until a month has a reading, the forecast uses the average of the last three.

## Ledger

The ledger is for money outside the monthly costs. It covers the two of you, and contacts you add yourself. An entry is one of:

- **Expense:** one person paid, and the cost is split equally, by amount or by percentage.
- **Debt:** one person owes another an amount.
- **Payment:** someone paid back what they owed.

Each pair has one balance, with debts in both directions set off against each other.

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

Choose Swedish or English under **Settings → Household**. Each member has their own setting. The names of groups and costs are shown as they were written.
