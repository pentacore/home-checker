# HomeChecker

[![ci](https://github.com/pentacore/home-checker/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/pentacore/home-checker/actions/workflows/ci.yml)

A self-hosted finance app for a household, whether that is one person or several. It keeps track of the monthly costs and who pays what, who owes whom, and the mortgage, and it shows how any total was made up, line by line.

It was built to replace a shared spreadsheet, and it assumes a Swedish household: the base currency is SEK, the mortgage page follows the Swedish amortisation requirement, and the interface is in Swedish and English.

## What it does

- **Months.** Each month gets a line for every recurring cost. Enter what was actually paid, add one-off costs, and close the month to freeze it. HomeChecker works out what each person transfers to the one who pays the bills.
- **Members.** Managers add and deactivate people in the app. Each person who contributes pays a share of the costs or a fixed amount, and someone who only contributes, such as an older child, sees only their own part.
- **Personal page.** Everyone has a private page with their own payments, loans and credit cards, what is left each month, and when each debt is paid off. Nobody else sees it unless they share it.
- **Expenses and categories.** Write down what you buy, for yourself or shared, and see where the money goes: your own on your private page, and the household's in the statistics.
- **Costs.** A cost is split equally or by income. A new amount or split applies from a month you choose, so history never changes.
- **Utilities.** Electricity is calculated from prices and usage, and other metered supplies from a unit price and quantity.
- **Ledger.** Shared expenses, debts and payments, between members or with other people, netted to one balance per pair.
- **Invoices.** Upload PDFs and let an AI read them. Nothing is booked until a person has confirmed it.
- **Mortgage.** Loan parts, rates, valuations, a projection to the last payment, what-if scenarios and the amortisation requirement.
- **Forecast, statistics and history.** What the coming months will cost, how costs have changed, and an audit trail of every change.
- **API and MCP server.** Everything the household data pages and the personal page can do is also available to scripts and AI agents; managing accounts works only in the browser.

The [user guide](docs/user-guide.md) explains each part.

## Quick start

To try it on your own machine you need Docker and Git. The app runs in [Laravel Sail](https://laravel.com/docs/sail) containers.

```bash
git clone https://github.com/pentacore/home-checker.git
cd home-checker
cp .env.example .env

# Install the PHP dependencies, which include Sail
docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$PWD:/app" \
    composer:2 install --ignore-platform-reqs --no-scripts

vendor/bin/sail up -d
vendor/bin/sail artisan key:generate
vendor/bin/sail artisan migrate
vendor/bin/sail pnpm install
vendor/bin/sail pnpm run build

# There is no sign-up page: create yourself, and choose a password when asked.
# Add the others in the app, under Settings > Members
vendor/bin/sail artisan homechecker:add-member "Your name" you@example.com
```

Open <http://localhost> and sign in. If a port is taken, change `APP_PORT`, `VITE_PORT`, `FORWARD_DB_PORT` or `FORWARD_VALKEY_PORT` in `.env` before `sail up`.

To run it for real, use the published Docker image and follow [Deployment](docs/deployment.md).

## Documentation

| Guide | For |
|---|---|
| [User guide](docs/user-guide.md) | Using the app from month to month |
| [Deployment](docs/deployment.md) | Installing, configuring, backing up and upgrading it |
| [API and MCP](docs/api-and-mcp.md) | Connecting scripts and AI agents |
| [Development](docs/development.md) | Changing the code, testing and releasing |

## Built with

PHP 8.5, Laravel 13, Inertia 3, Vue 3.5, TypeScript and Tailwind CSS 4, on PostgreSQL 18 and Valkey. The production image runs on FrankenPHP.

## Privacy

Your data stays in your own database, with two exceptions:

- **Invoice PDFs** are sent to the AI provider you configure. With no provider configured, none are sent.
- **Exchange rates** are fetched from [Frankfurter](https://frankfurter.dev). Only the date and the currencies are sent.
