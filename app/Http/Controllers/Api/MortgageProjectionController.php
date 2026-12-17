<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CompareMortgageProjectionRequest;
use App\Http\Requests\Api\ShowMortgageProjectionRequest;
use App\Http\Resources\MortgageComparisonResource;
use App\Http\Resources\MortgageProjectionResource;
use App\Mortgage\ComparisonView;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageProjector;
use App\Mortgage\MortgageScenario;
use App\Mortgage\ProjectionView;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;

#[Group('Mortgage Projection', 'The mortgage month by month until it is paid off, under the baseline or a scenario, and scenarios compared. Calculated on request, nothing about the future is stored.')]
final class MortgageProjectionController extends Controller
{
    /**
     * Show Mortgage Projection
     *
     * Projects the caller's mortgage month by month from the opening month of each loan part until every balance is zero (at most 100 years), under the scenario `scenario` (the baseline when left out) or up to the month `until` (`YYYY-MM`). Each part's month is: the balance at its start, a lump sum, the interest on the balance that is left (balance x rate / 100 / 12, rounded half up to a whole minor unit once per part and month), the amortisation (the planned amount, or what is left) and the balance at its end. A month the bank reported figures for uses them. `months` adds the parts up; with `parts` set to true each month also lists the rows of its parts. A response lists at most 600 months (120 with `parts`): `from` (`YYYY-MM`) picks the first one listed, and `next_from` tells where the rest starts. `payoff_month` and `total_interest` cover the whole projection.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The household has no mortgage, or the scenario is not one of its mortgage.', type: 'array{message: string}')]
    public function show(ShowMortgageProjectionRequest $request): MortgageProjectionResource
    {
        $mortgage = $this->mortgage($request);
        $projector = MortgageProjector::for($mortgage);
        $scenario = $request->has('scenario') ? $this->scenario($mortgage, $request->integer('scenario')) : $projector->baseline();
        $withParts = $request->boolean('parts');

        return MortgageProjectionResource::make(ProjectionView::of(
            $scenario,
            $projector->project($scenario, $request->untilMonth()),
            $request->fromMonth(),
            $withParts,
        ));
    }

    /**
     * Compare Mortgage Scenarios
     *
     * Projects 2 to 6 different scenarios of the caller's mortgage (`scenarios[]`, ids) and compares them with the first: for each its total balance and payment per month, its payoff month, its total interest, and the difference in total interest and in months to payoff against the first. The months follow the same rules as the projection (`from`, `until`, at most 600 listed, `next_from`).
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The household has no mortgage, or a scenario is not one of its mortgage.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'Fewer than 2 or more than 6 scenarios, or the same one twice.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function compare(CompareMortgageProjectionRequest $request): MortgageComparisonResource
    {
        $mortgage = $this->mortgage($request);
        $projector = MortgageProjector::for($mortgage);
        $until = $request->untilMonth();
        $projections = [];

        foreach ($request->scenarioIds() as $id) {
            $scenario = $this->scenario($mortgage, $id);
            $projections[] = [$scenario, $projector->project($scenario, $until)];
        }

        return MortgageComparisonResource::make(ComparisonView::of($projections, $request->fromMonth()));
    }

    /**
     * The caller's mortgage, or a 404 when the household has none.
     */
    private function mortgage(Request $request): Mortgage
    {
        $mortgage = $request->user()->householdOrFail()->mortgage()->first();

        abort_unless($mortgage instanceof Mortgage, 404, __('The household has no mortgage yet.'));

        return $mortgage;
    }

    /**
     * A scenario of the mortgage by id, or a 404: another household's scenario is never found.
     */
    private function scenario(Mortgage $mortgage, int $id): MortgageScenario
    {
        return $mortgage->scenarios()->findOrFail($id);
    }
}
