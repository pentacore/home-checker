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
| Their own [personal page](#personal-page), and what others share with them | Yes | Yes |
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

## Personal page

Everyone, contributors included, has a page of their own for what they pay themselves, such as a phone or a gym, and what is left each month. Only you see it, until you [share it](#share-your-page). Nothing you do there changes a figure of the household or shows in its history, except an expense you choose to [share in the ledger](#shared-expenses).

You find it in the menu under **Personal**:

- **My month:** what comes in, what goes out and what is left.
- **My expenses:** what you buy, and where your money goes.
- **My payments:** your payments, extra incomes and pay, and who may see them.
- **My debts:** your loans, credit cards and instalments, and when they are paid off.
- **Shared with me:** what others share with you. It is only there while someone does.

Choose **Get started** on My month to open your first month. Until then nothing is stored.

### What is left

Say that Sam's pay is 30 000 kr, and that Sam's part of the household is 10 958.30 kr. A phone costs 299 kr and a gym 300 kr a month, and a car insurance 2 400 kr every March:

| December | |
|---|---|
| Pay | 30 000.00 kr |
| The household | −10 958.30 kr |
| Phone | −299.00 kr |
| Gym | −300.00 kr |
| **Left in December** | **18 442.70 kr** |
| **With yearly payments spread out** | **18 242.70 kr** |

- **Left** counts what falls due that month. In March it is 2 400 kr less.
- **With yearly payments spread out** counts a part of each payment every month instead: 2 400 / 12 = 200 kr for the insurance. Payments every quarter and half-year are spread the same way, and so are debts paid every quarter. When a debt changes between monthly and quarterly payments, this figure can be a little off in the months around the change. **Left** is right all the time.

Both are after the [expenses](#expenses) you have entered for the month. As long as there are none, they are before food and other daily spending, and the page says so. If more goes out than comes in, the page shows a shortfall.

- **Pay** is **My pay after tax** on My payments. Until you enter it, your income under **Settings → Household** is used, which may be before tax. Your own pay never changes how the costs are split.
- **The household** is what you transfer. For the payer it is what remains of the costs when the others have transferred theirs. Someone who doesn't contribute has no such line.
- **A dash** means that something isn't known, such as your pay, an exchange rate or the household's month. The page says what is missing and doesn't guess.
- **Incomplete** by the household's line means that a utility has no reading yet, and counts as zero.

Below the current month are the 12 coming ones, so that you see the expensive months in time.

### Expenses

**My expenses** is for what you buy, day by day. Choose **Add expense**, there or on My month, and enter the amount, what it was, the day and a category. If you have bought the same thing before, its category is suggested. **Save and add another** keeps the form open for the next one.

- **Upcoming:** the day can be up to a year ahead. The expense counts in the month of its day already now.
- **Paid with:** choose one of your credit cards if you paid with it. See [Paid by card](#paid-by-card).
- **What comes back** every month, such as a phone, belongs on [My payments](#payments) instead.
- **In a closed month** only the category can be changed. Reopen the month to change the rest.
- **If the answer is lost**, because the connection broke, the page says that the expense may have been saved. Look in the list before you enter it again.

The page shows the total of the month, how it is divided by category, and twelve months side by side. Your payments, debts and part of the household's costs are there too, not only what you have entered.

#### Shared expenses

A manager can choose **Shared expense** for something that is split with others. It is then written in the [ledger](#ledger), and the form says who sees it there. An expense that was only yours can be made shared later, but not the other way round.

A contributor can't add to the ledger, but sees the shared expenses they paid or have a share of.

If you have entered the same purchase both as your own and in the ledger, it counts twice. When the amounts are the same and the days close, the page asks **Is it the same purchase?** Nobody else is told.

#### What counts where

**Left** is about money that comes and goes. The **categories** are about what was your own to pay. That is why the total on My expenses is seldom the same as what went out of Left:

| | Takes from Left | Counts in a category |
|---|---|---|
| Your own expense | The amount | The amount |
| A shared expense you paid | All of it | Your share |
| A shared expense someone else paid | Nothing, until you pay them back | Your share |
| Either of the first two, paid by card | Nothing: the card's bill does | The same as without the card |
| You are paid back | Adds to Left | Nothing |
| You pay someone back | What you pay | Nothing |
| You lend money, or borrow it | Out when you lend, in when you borrow | Nothing |
| Payments, debts and the household | The same as before | The same, each in its category |

Say that Sam's pay is 25 000 kr, the household 6 000 kr, subscriptions 640 kr and a loan 1 000 kr. Sam buys food for 3 200 kr and has fun for 850 kr. Sam also pays 600 kr for a dinner and shares it equally with Alex:

| | Left | Categories |
|---|---|---|
| The household | −6 000 kr | Boende 6 000 kr |
| Food, and the dinner | −3 200 kr and −600 kr | Mat 3 500 kr |
| Loan | −1 000 kr | Skulder 1 000 kr |
| Fun | −850 kr | Nöjen 850 kr |
| Subscriptions | −640 kr | Abonnemang 640 kr |
| **Together** | **−12 290 kr**, so 12 710 kr is left | **11 990 kr** |

The difference of 300 kr is Alex's half, which Sam has laid out. When Alex pays it back, Left rises by 300 kr that month and the categories don't change. For Alex the dinner is 300 kr in Mat at once, and nothing in Left until Sam is paid back.

**Why is it not the same as Left?** on the page shows the sum for your month.

#### Paid by card

A purchase by card counts in its category in the month you buy it. It leaves your money when the bill is paid, so Left goes down then and not before.

The bill is not counted again. What you pay to the card first covers the purchases you have entered in earlier months, and only the rest counts, in the category of the card. Say that you enter purchases of 2 000 kr in December:

| | You pay | In the card's category |
|---|---|---|
| January | 1 500 kr | Nothing. 500 kr of the purchases waits |
| February | 1 500 kr | 1 000 kr, as 500 kr covers the rest |

So you don't have to enter everything you buy by card: what you leave out counts with the bill. Don't add what is on the bill to My payments as well. What you paid to a card before your first month here isn't known, so the first bill can be taken for purchases it had nothing to do with.

An expense never changes what you owe on the card. A card you have paid expenses with can be ended, but not deleted.

#### When a figure is missing

- **A dash** instead of the total means that something isn't known, such as the household's month or an exchange rate. The page says what.
- **No figure yet:** a cost of the household that has no reading counts as zero. The total is shown with the names of those costs, and the month is not compared with another.
- **Before your first month** only your expenses and your shares of the shared ones are shown, without a total.

#### Months from before the upgrade

The ledger counts only in months opened after the version with expenses was installed. In a month that was open by then, your own expenses count, but not shared expenses, loans or repayments, since you may have added those as lines by hand. My expenses lists the shared ones all the same, marked as not counted, and My month and My expenses say why. That doesn't change if you reopen the month. Such a month is not compared with one where the ledger counts. The balance between you in the ledger is not affected.

### Categories

Everyone in the household has the same list of categories. It starts with Boende (housing), Mat (food), Transport, Hälsa (health), Kläder (clothes), Nöjen (fun), Abonnemang (subscriptions), Skulder (debts) and Övrigt (other). Managers change it under **Settings → Categories**, up to 50.

- **New category…**, last in the list wherever you choose a category, adds one without leaving the form. Type the name and press Enter or **Add**. It is chosen at once, and what you have filled in stays. If the name is in use, that category is chosen. The new one stays in the household's list even if you don't save the form. Only managers have this choice.
- **Remove** a category and it can't be chosen any more, but what has it keeps it. **Bring back** undoes that, and so does adding one with the same name.
- **Choose categories**, on My expenses, lists your payments, debts and one-off lines, so that you can give each a category. A debt starts in Skulder. A manager can do the same for the household's costs there.
- A choice counts for earlier months too, closed ones included. No amount changes.
- Which category you choose for your own things is private. What a manager chooses for the household's costs is seen by all managers, and is in the history.

### Payments

A payment or an extra income is made every month, quarter, half-year or year, or once. It has a first month, which may have passed, and can have a final month and a comment.

- **New price:** applies from a month you choose, and can also change how often you pay. Later payments are counted from that month, and earlier prices stay.
- **Final month:** for a payment that ends. The page then shows when the last payment is.
- **Delete:** for a payment added by mistake. Once it is in a closed month, or you have entered something on it, give it a final month instead.

**Sort the list** by the order added, next payment, amount per month or name, and turn it round with the arrow. By amount, a yearly payment counts as a twelfth, one made once counts in full, and each currency is kept together. The lines on My month can be sorted by the order added, amount or name; the pay and the household stay on top. By amount, a credit card without its bill comes last, until you enter the bill or what you actually paid, or close the month. In a coming month it stands by the amount that is expected. Each browser remembers its own choice.

### Debts

**My debts** is for your own loans, credit cards, student loans, things paid by instalments and [several loans with one payment](#collected-loans). It shows what is left, when each is paid off, and what happens if you pay another amount. The mortgage has [its own page](#mortgage), and what you owe each other is in the [ledger](#ledger).

Say that in December 2026, before that month's payments, Sam has these:

| | Left | Pays | Paid off |
|---|---|---|---|
| Personal loan, 12 % | 20 000 kr | 1 000 kr a month | October 2028 |
| Credit card, 18 % | 10 000 kr | 500 kr a month | November 2028 |
| Sofa, no interest, 5 kr fee | 3 000 kr | 505 kr a month | May 2027 |
| **Together** | **33 000 kr** | **2 005 kr this month** | **Debt-free November 2028** |

A card that is used on and on has no last payment, so **Debt-free** leaves it out and names it. If a debt is never paid off with the present payment there is no month at all, only a warning. On a loan of 20 000 kr at 12 %, 200 kr a month only covers the interest. The page then says what the lowest payment is that does pay it off within 100 years.

Debts in other currencies are added up at today's rate.

#### Add a debt

Choose **Add a debt** and what kind it is. The kind decides what the form asks for, and can't be changed later, nor can the currency.

- **What you owe now** is what the lender shows as the debt, *without interest you have not paid yet*. For a card it is the whole bill, with interest and fees. If you have already made this month's payment, say so, and the balance counts from next month.
- For an instalment plan without interest you can enter how many payments are left instead.
- **Already among My payments:** choose the payment if it is there, and the debt takes its place, so that nothing is counted twice. If you later delete the debt, the payment doesn't come back; add it again.

You choose how it is paid:

| | For | You pay |
|---|---|---|
| **The same sum** | All | A fixed amount, with interest and fee in it |
| **Straight amortisation** | All but cards | A fixed amortisation, with interest and fee on top |
| **The whole bill** | Cards | All that is owed |
| **The lowest amount** | Cards | A percent of the bill, but never less than an amount |

A card and [collected loans](#collected-loans) are paid every month, anything else every month or every quarter. The last payment is never more than what is owed.

#### How it is calculated

The forecast uses the interest and fee you have entered. It isn't a promise, and the lender may calculate in another way. A new balance puts it right.

- **Loans, student loans and instalments:** each month's interest is what is left × the yearly interest / 12. A payment covers the fee first, then the interest, and the rest goes to the debt.
- **Every quarter:** interest is owed for each month since the last payment. Of a loan of 20 000 kr at 12 % with 3 000 kr a quarter, 17 200 kr is left after the first payment if it is due in the month of the balance, and 17 600 kr if it is due two months later.
- **Cards:** the bill already has its interest in it, so the payment comes first. What is left gets a month's interest, the fee and the new purchases you expect, and that is the next bill. If you pay 3 000 kr of a bill of 10 000 kr at 18 %, the next one is 7 105 kr. A bill paid in full has no interest.

What the debts of the example come to:

| | A month | Payments | Interest in all |
|---|---|---|---|
| Loan, 20 000 kr at 12 % | 1 000 kr | 23 | 2 426.96 kr |
| | 1 500 kr | 15 | 1 574.03 kr |
| Card, 10 000 kr at 18 % | 500 kr | 24 | 1 767.02 kr |
| | 750 kr | 15 | 1 055.95 kr |
| Sofa, 3 000 kr with a fee of 5 kr | 505 kr | 6 | 0 kr, and 30 kr in fees |

#### Try another payment

On the page of a debt, enter another amount under **Try it**. Nothing is changed yet. For the loan above, 1 500 kr instead of 1 000 kr from December 2026 means that it is paid off in February 2028, 8 months sooner, with 852.93 kr less in interest. **Use** makes it your payment from the month you chose. Payments you had entered for later months are replaced, and the page says so first.

For a card used on and on, the page compares the bill in 12 months and the interest until then.

#### Keep it up to date

- **New balance:** when the lender's figure differs, or a new bill comes. The forecast goes on from the latest one.
- **New interest** and **New payment** apply from a month you choose. Neither changes the other, and earlier months stay.
- **What was paid in** a month is a button on each debt in My debts and on the page of the debt. The debt's line in My month opens the same choices. See [Say what you paid](#say-what-you-paid).
- **Extra payment** in My month is for a month when no payment is due. All of it goes to the debt. In a month with a payment due, choose another amount for that payment instead.
- **Credit cards:** say what you expect to buy each month. With 0 the forecast and the coming months are *counted without new purchases*, so what is left each month looks better than it is if you use the card. When a new bill comes, enter it from the card's line in My month.
- **End the card** when you no longer use it, from a month when nothing is owed. If you have entered purchases on it, enter the last bill first: a purchase that no bill covers is never taken from what is left. If something is still owed after all, because you paid less than planned, the page warns you. Enter a new balance, or take the card up again.
- Other debts move to **Paid off** by themselves. You can delete a debt added by mistake, as long as it isn't in a closed month and you haven't entered an amount or a comment on a line of it.

#### Say what you paid

Choose how much you paid. What is left after the payment is shown before you save, and nothing is stored until then.

- **As planned** stores the planned amount as really paid, so the debt goes on to the next month.
- **The lowest amounts** is for [collected loans](#collected-loans): what the loans' lowest amounts come to that month. It isn't there while a loan that owes something has no lowest amount.
- **The whole debt** is what is owed with the month's interest and fee. On a card it is **The whole bill**.
- **No payment** means that nothing was paid.
- **Another amount** is one you type, in the currency of the debt.

Two choices with the same amount are shown once. For the loan of 20 000 kr at 12 % above, the whole debt is 20 200 kr in December 2026: 200 kr is the interest of the month.

In a month when no payment is due, what you pay is an extra payment, and there is no **As planned**. The interest so far isn't in **The whole debt** then. It is paid with the next payment, so that one can be interest and fee alone.

You can choose any open month that the debt is in, and the present one comes first. If the present month isn't opened or is closed, and there is no other to choose, the page of the debt says so with a link to My month. **Take away the amount entered** goes back to the plan. An extra payment without a comment then goes away.

#### History

**History** is last on My debts, for all debts together, and on the page of each debt. Choose **12 months** or **All of it**; the browser remembers which. On a collected debt you can choose one of its loans too.

At the top is what you owe after this month's payment, and how much that differs from the start of the period. **Left to pay** at the top of the page is *before* the payment until you have entered it. So the two differ by the payment, by the month's interest and fees, and for a card by new purchases. If nothing is entered the history goes by the plan and says so.

- **The line** is what was owed after each month, and the dashed part is the forecast. It is dotted where debts have no figure yet, with their names: "Without Credit card and Sofa", and from the month the card has one "Without Sofa". If that changes more than three times, one name tells all of them, and the numbers under the line tell which are missing each month.
- **The bars** are what you paid, below the line, and new debt and interest, above it.
- **The table** has the latest month first. Open a month to see the debts in it.

| | What it is |
|---|---|
| **Owed after** | What is left after the month's payment. For a card it is the next bill |
| **Amount paid** | What you entered as paid, otherwise the plan. What you paid beyond the debt is named apart, as paid too much, with the debt |
| **Interest** | Interest and fees |
| **New debt** | A debt you have marked as new, purchases on a card, and what you say that you have borrowed more. On a card without its next bill it is what you expect to buy |
| **Correction** | Any other difference between a balance you entered and the forecast |
| **Began to be followed** | What was owed on a debt you already had when you added it. It is never called new debt |
| **Moved** | What left with a debt that became part of collected loans, and what came to them. For all debts together it evens out |
| **Net change** | How much more or less was owed. What began to be followed or moved is not in it |

- **Is it a new debt?** is a question in the form for a debt, and for each loan of a collected debt. It is no unless you say otherwise. You can change it later with **Edit**.
- **Have you borrowed more?** is asked when a new balance is higher than the forecast. Enter how much of the difference is new. The rest is a correction. It isn't asked for a card.
- **Paid beyond the plan** and **Less than planned** only count months where you entered an amount, or that you closed with the debt in them. They are not set off against each other. A loan of a collected debt has neither, as the plan is for all of them.
- Everything is in the household's currency at today's rate, also for earlier months. The page of one debt uses its own currency. If a rate is missing there is a dash, and the page says for which currency.

**Add older balances** on the page of a debt is for what you owed before you began to follow it here, up to 10 years back from now. You can enter several months at once. Only the history uses them. Enter what was owed *before* that month's payment. The table shows it in the column **Owed after**, though it is from before the payment, and says so in the row. Such a month has no payment, interest or new debt, and the line between two of them is only a guess. Among all debts they are in the line and not in the table.

- A debt marked as new takes none, and a debt that has some can't be marked as new.
- On a collected debt they are the sum of the loans it began with, without those that came with a move or are new. If you add or remove loans, or change whether one was new, look over the older balances.

#### Collected loans

If you pay several loans with one payment, choose **Collected loans** when you add a debt. Each loan has its own balance, interest and lowest amount, but there is one payment and one line in My month. Enter at least one loan and at most 20, all in the same currency.

You choose how it is paid, every month:

- **Fixed amount:** the same sum all the time, also when one of the loans is paid off. A loan's lowest amount can then be left out. If the sum is less than the lowest amounts together, the page warns you, but you can still use it.
- **The lowest amount:** the lowest amounts of the loans that are left, so the payment falls when one is paid off. Every loan then needs a lowest amount.

If the lender doesn't show a loan's lowest amount, choose **Work out** beside the field, when you add the loan or change its interest or lowest amount. Enter the original amount, the nominal interest (not the effective one) and the repayment time in months, all of it from the start. For 10 000 kr at 12 % and 24 months it is 470.73 kr a month. When you add a loan you can also enter how many payments are made: after 6 of them, 7 719.27 kr is left. **Use** fills in the fields, and you can change them before you save. The original amount, the time and the number of payments are not stored. The amount is rounded to the nearest öre, so a little can be left when the time is over. The lender may round in another way or add fees.

The payment is divided in this order, each step with the highest interest first:

1. The month's interest of every loan.
2. The rest of each loan's lowest amount. The interest is part of that amount.
3. What is left goes to the loan with the highest interest, and when that is paid off to the next.

Say that you pay 1 800 kr a month from January 2027 for these two:

| | Interest | Left | At least | Gets in January | Left after it | Paid off |
|---|---|---|---|---|---|---|
| Loan A | 14 % | 40 000 kr | 900 kr | 1 400 kr | 39 066.67 kr | November 2029 |
| Loan B | 9 % | 15 000 kr | 400 kr | 400 kr | 14 712.50 kr | January 2030 |

That is 37 payments with 11 520.39 kr in interest. With 2 500 kr a month it is 26 payments and 7 566.84 kr, and with the lowest amounts, 1 300 kr to begin with, 64 payments and 19 390.10 kr. **Try it** compares them for each loan too, and a month on the page of the debt opens to show what each loan gets.

> [!NOTE]
> The division is calculated. Lenders don't always say how they divide a payment, and yours may do it in another way. New balances put it right.

- **New balance** has all the loans in one form, each beside its forecast. Enter what is owed *before* the payment of the month you choose. If you have already paid this month, choose the next. A loan you leave empty goes on as it was.
- **Paid off:** a loan moves to **Paid off** on the page of the debt when the month of its last payment is over, or when you enter 0. A balance above 0 brings it back. When all of them are paid off, so is the debt.
- **New interest or lowest amount** of a loan applies from a month you choose.
- **Add a loan** at any time. A fixed amount stays as it is, so change it by itself if the lender does. A loan added by mistake can be deleted, as long as it isn't the only one and no month from its first is closed or has an actual amount. If it is the only loan that came with a move, undo the move instead. **My debts** counts a loan that starts in a later month at once, but the debt's line in My month doesn't until the loan starts.
- **Move a debt here** is for a debt you have already entered, in the same currency, that is one of the loans or several of them. You find it when you add collected loans or one more loan. Choose the debt, enter what is owed on the new loans, and say which of them come from it. From that month the old debt has no payments and is counted only here. It is under **Paid off** as moved, with all that was entered. It can't move from a month in which it has a balance, an actual amount, a closed line or a purchase, or from an earlier one. If it is a card, purchases on it that wait to be paid are [covered](#paid-by-card) by what you pay on the collected debt.
- **Undo the move** brings the old debt back as it was and deletes the loans that came with it. If there are no other loans, the collected debt goes too, and a payment it replaced does not come back. It can't be undone:
  - while a month from the move on is closed or has an actual amount on the debt's line: take away the amount or reopen the month first,
  - when the collected debt would go, and you have written a comment on a line of it,
  - when another loan would lack a lowest amount that it needs.

### From month to month

A new month opens by itself during the night, once you have started. If one was missed you can open it by hand.

**In an open month** you can enter what you really paid or were paid, write a comment, add an [expense](#expenses), and add money that comes in that month only. What you really paid in another currency can be entered in the household's currency, as on the bank statement, except on the line of a debt. There you [choose what you paid](#say-what-you-paid), or only write a comment: nothing is chosen for you until an amount is stored, and a comment alone stores none.

A [debt](#debts) has a line in each month a payment is due, with what is left after it. The line follows the debt until you enter an actual amount or close the month. A card that isn't ended has a line in every month you open, also when nothing is owed.

If you change a payment so that it is no longer due that month, its line goes away. If you have written a comment on the line it stays, but it doesn't count unless you have also entered an actual amount.

**Close the month** if you want to freeze it. You never have to. A closed month keeps its figures whatever changes later, and you can reopen it. If the ledger has changed since, the page says by how much. If the household's month isn't closed yet, your part can still change, so the page asks you first. If your part has changed since, the closed month says so. The month can't be closed while your part, or an exchange rate, isn't known.

### Share your page

Under **Sharing** on My payments you choose what each of the others may see:

| | They see |
|---|---|
| **Nothing** | Nothing. This is how it starts |
| **Picked payments** | The payments with **Show to others** turned on: name, planned amount, how often, next and last payment and comment, and what they add up to this month. A debt can be one of them, without its last payment |
| **The whole page** | My month, with earlier and coming months, all your payments and comments, and My debts with balances, interest, forecasts and history. That includes your pay and your part of the household's costs, and your expenses unless you leave them out |

- With picked payments nothing tells that there are others. What you really paid, comments on a month and extra incomes are never included.
- A debt that is picked is shown as a payment: the next one planned, without the balance, the interest, the fee or when it is paid off. Usually that does not tell what you owe, but the last payment is whatever is left, and after it the debt is gone from the list. With straight amortisation the amounts get smaller as the interest does, so someone who follows them can work out roughly what you owe. Collected loans are shown as one payment, and the page doesn't say that there are several loans. But when you pay the lowest amounts, the payment falls each time a loan is paid off, so someone who follows it can work out that there are. A card can't be picked, because what is paid often tells what is owed.
- **Show to others** is the same for everyone you share picked payments with.
- **Expenses too, and which card you paid with** goes with the whole page, and can be turned off for each person. They then see what you have bought, where your money goes and which card you used, also for the expenses you share. Without it they see what is left *before* expenses, and the page tells them that it is before.
- **Until you have answered**, that person sees nothing of your expenses. That is so if you shared your whole page before there were expenses, or if it was shared through the API without an answer. My expenses and Sharing ask you, by name. You can change the answer at any time.
- **A contributor** you share the expenses with doesn't see the household's costs or ledger, so those are one sum each: the household, and the shared expenses that person has no part in. They are told no text, category or number of those, but someone who compares your figures can work out what they come to, and how much of it was paid by card. If there was only one, that is its amount.
- Those you share with can look, but not change anything or try another payment.
- Nobody gets a notice when you start or stop. You can stop at any time and it works at once, though a browser where that person is still signed in may show a page it has already loaded.
- An API token that covers your personal page also reaches your debts; see [Create a token](api-and-mcp.md#create-a-token).
- On a shared computer, sign out when you are done: after that the browser asks for a new sign-in instead of showing your pages when someone goes back.
- If either of you is deactivated the sharing ends, and it doesn't come back when the person is reactivated.

> [!IMPORTANT]
> Managers can't open your page, but there are limits to how private it is. A manager can create a password link and sign in as that person, which does not go unnoticed; see [Manage members](#manage-members). Whoever runs the server can read the database and its backups.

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

**Debt** is for money that was handed over. If you bought something for someone, use **Expense** with the whole share on them, so that it lands in the right [category](#what-counts-where).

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
- **Statistics → Categories** shows where the household's money goes, in open months too. It holds the costs in full, and the expenses in the ledger that at least two members share. Nobody's own expenses are in it, nor which card paid. A month where a cost lacks its figure is marked, and not compared with another.
- **History** lists every change to the household's data: who made it, when, and whether it came from the web app, the API, an AI agent or the server. Entries can't be edited or removed.

## Language

Choose Swedish or English under **Settings → Profile**. Each member has their own setting, and a manager can also set it under **Settings → Members**. The names of groups and costs are shown as they were written.
