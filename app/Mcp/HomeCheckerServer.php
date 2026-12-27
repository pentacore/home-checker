<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Mcp\Resources\ToolBodySchema;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use Override;

/**
 * The MCP server at `/mcp`: one tool per `/api/v1` operation, so an agent can do everything the UI and the API can. It
 * needs the same personal access token as the API, and every call is made with it, so the token's abilities decide
 * what a tool may do.
 */
#[Name('HomeChecker')]
#[Version('1.0.0')]
final class HomeCheckerServer extends Server
{
    /**
     * What every agent is told in `initialize`.
     */
    #[Override]
    protected string $instructions = <<<'MARKDOWN'
        HomeChecker is the shared household finance app of one household of one or more people. Money is an integer in minor units (öre, cent) plus an ISO currency code, never a decimal.

        Every tool is one API operation and is named `homechecker_<group>_<verb>`. You act with your personal access token, which carries any of the abilities `read`, `create`, `update` and `delete`, none implying another: a tool the token has no ability for answers with a tool error whose `status` is 403. So does every tool but `homechecker_me_*`, `homechecker_my_*` and `homechecker_personal_*` when the token's owner is a contributor and not a manager; `homechecker_personal_expenses_share` does too, since it writes in the ledger. Everything is scoped to the token owner's household.

        The `homechecker_personal_*` tools need the ability `personal` as well. They are about the token owner's own payments, pay and months, and what others share with them of theirs. It is private: the rest of the household does not see it unless the owner shares it, so never put it in the household's costs, notes or ledger unless the owner asks for it. A figure of null there is not known yet; say so, and never count it as zero.

        A personal debt (`homechecker_personal_debts_*`) goes by the balances, rates and plans entered on it. A balance is what is owed before that month's payment, without interest not yet paid; for a card it is the bill. Its payments are lines in the owner's months by themselves, so never add them as payments too. What is to come is a forecast at the rates entered: say so, name a debt that is never paid off, and say when a card is counted without new purchases. `homechecker_personal_debts_try` shows what another payment would do and stores nothing; only storing the plan changes it, so ask the owner first.

        A debt of the kind `collected` is several loans with one payment for all (`homechecker_personal_collected_debts_create`, `homechecker_personal_debt_loans_*`). Its balances, interest and minimums are on the loans, and it is one line in a month. How a payment is divided among the loans is calculated, and the lender may do it in another way: say so, and correct it with new balances. Say when a fixed payment is below the `minimums`. A debt that has `moved` is part of a collected one and counted there: never add the two.

        Why what is owed has changed is in the history (`homechecker_personal_debts_history`, `homechecker_personal_debt_history_show`). Only `new` is new debt: `started` and `joins` are what began to be followed, and `moved` went from one debt to another. Take what is above or below the plan from `above_plan` and `below_plan`, never from the sums of a month. What was owed before a debt was followed is entered as older balances (`homechecker_personal_debt_older_balances_create`), never as balances. Ask the owner before you mark a debt or loan as new (`is_new`) or tell that something was borrowed (`borrowed_minor`).

        A tool's schema lists the fields nested inside a `body` field by name only, and long field descriptions only up to their first part: read the resource `homechecker://schema/tools/{tool}` for the full schema of a tool's body.
        MARKDOWN;

    /**
     * `tools/list` answers every tool in one page: a client that does not follow `nextCursor` would otherwise never see
     * the tools after the 15th. One tool per API route keeps the list well under this.
     */
    #[Override]
    public int $defaultPaginationLength = 200;

    #[Override]
    public int $maxPaginationLength = 200;

    #[Override]
    protected array $resources = [
        ToolBodySchema::class,
    ];

    /**
     * Registers one tool per entry of the committed manifest. The manifest is read from disk: the OpenAPI generator is never loaded by a request.
     */
    #[Override]
    protected function boot(): void
    {
        $this->tools = array_map(static fn (array $tool): ApiTool => new ApiTool($tool), resolve(ToolManifest::class)->load());
    }
}
