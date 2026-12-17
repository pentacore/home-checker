<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Costs\Events\CostRulesChanged;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreMortgageScenarioRequest;
use App\Http\Requests\Api\UpdateMortgageScenarioRequest;
use App\Http\Resources\MortgageScenarioResource;
use App\Http\Rules\AssumptionRules;
use App\Mortgage\Assumption;
use App\Mortgage\AssumptionType;
use App\Mortgage\Mortgage;
use App\Mortgage\MortgageScenario;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Mortgage Scenarios', 'Named what-ifs over the mortgage: a new rate, a new amortisation, a lump sum, a value of the home. The baseline scenario has no what-ifs of its own to start with, is made with the mortgage and is never deleted.')]
final class MortgageScenarioController extends Controller
{
    /**
     * List Mortgage Scenarios
     *
     * Returns the scenarios of the caller's mortgage, the baseline first and then by name, each with its assumptions; an empty list when the household has no mortgage yet.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        $mortgage = $request->user()->householdOrFail()->mortgage()->first();

        return MortgageScenarioResource::collection($mortgage instanceof Mortgage ? $mortgage->scenarios()->get() : []);
    }

    /**
     * Add Mortgage Scenario
     *
     * Adds a scenario to the caller's mortgage: a name (unique in the mortgage), a note and up to 100 assumptions, each of one of the types `rate_change`, `amortisation_change`, `lump_sum` and `valuation` with the fields of its type. Every part id must be a part of the mortgage and every month the first day of a month. A mortgage has at most 50 scenarios. A `rate_change` overrides every later bank term from its month on: a `rate` replaces the rate in force (also after a later real term), a `delta` is added to it, and the result is held to 0 to 100 percent.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'The household has no mortgage yet, or a scenario with this name was made at the same moment.', type: 'array{message: string}')]
    #[ResponseDoc(422, 'The body is not valid, or the mortgage already has 50 scenarios.', type: 'array{message: string, errors?: array<string, list<string>>}')]
    public function store(StoreMortgageScenarioRequest $request): JsonResponse
    {
        $mortgage = $request->user()->householdOrFail()->mortgage()->first();

        if (! $mortgage instanceof Mortgage) {
            return response()->json(['message' => __('Create the mortgage first.')], 409);
        }

        $scenario = DB::transaction(function () use ($mortgage, $request): ?MortgageScenario {
            // The mortgage is locked so that the count of scenarios cannot be passed by two requests at once.
            Mortgage::query()->whereKey($mortgage->id)->lockForUpdate()->firstOrFail();
            $mortgage->ensureBaseline();

            if ($mortgage->scenarios()->count() >= MortgageScenario::MAX_PER_MORTGAGE) {
                return null;
            }

            return $mortgage->scenarios()->create([
                'name' => $request->validated('name'),
                'note' => $request->validated('note'),
                'assumptions' => $this->assumptions($request->validated('assumptions')),
            ]);
        });

        if (! $scenario instanceof MortgageScenario) {
            return response()->json(['message' => __('A mortgage has at most :max scenarios.', ['max' => MortgageScenario::MAX_PER_MORTGAGE])], 422);
        }

        return MortgageScenarioResource::make($scenario)->response()->setStatusCode(201);
    }

    /**
     * Update Mortgage Scenario
     *
     * Changes the name, the note or the assumptions of a scenario of the caller's mortgage; a key left out stays as it is, and `assumptions` replaces the whole list. The baseline can be changed too: its assumptions are what the forecast then follows. A `rate_change` overrides every later bank term from its month on: a `rate` replaces the rate in force (also after a later real term), a `delta` is added to it, and the result is held to 0 to 100 percent.
     */
    #[PathParameter('scenario', "The id of a scenario of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The scenario does not exist in the caller's mortgage.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'A scenario with this name was made at the same moment.', type: 'array{message: string}')]
    public function update(UpdateMortgageScenarioRequest $request, MortgageScenario $scenario): MortgageScenarioResource
    {
        $attributes = $request->safe()->only(['name', 'note']);

        if ($request->has('assumptions')) {
            $attributes['assumptions'] = $this->assumptions($request->validated('assumptions'));
        }

        $from = DB::transaction(function () use ($scenario, $attributes): ?CarbonImmutable {
            $locked = MortgageScenario::query()->whereKey($scenario->id)->lockForUpdate()->firstOrFail();
            $before = $locked->assumptions;

            $scenario->update($attributes);

            // The forecast of the household follows the baseline alone: another scenario's change reaches no line.
            return $locked->is_baseline ? $this->firstChangedPaymentMonth($before, $scenario->assumptions) : null;
        });

        if ($from instanceof CarbonImmutable) {
            // The open months from the earliest changed assumption on plan again on the baseline as it is now.
            event(new CostRulesChanged($scenario->mortgage->household, $from));
        }

        return MortgageScenarioResource::make($scenario);
    }

    /**
     * Delete Mortgage Scenario
     *
     * Deletes a scenario of the caller's mortgage, which is kept in the audit trail. The baseline cannot be deleted.
     */
    #[PathParameter('scenario', "The id of a scenario of the caller's mortgage.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The scenario does not exist in the caller's mortgage.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The scenario is the baseline.', type: 'array{message: string}')]
    public function destroy(MortgageScenario $scenario): JsonResponse|Response
    {
        return DB::transaction(function () use ($scenario): JsonResponse|Response {
            $locked = MortgageScenario::query()->whereKey($scenario->id)->lockForUpdate()->firstOrFail();

            if ($locked->is_baseline) {
                return response()->json(['message' => __('The baseline scenario cannot be deleted.')], 409);
            }

            $locked->delete();

            return response()->noContent();
        });
    }

    /**
     * The earliest month of an assumption that was added, removed or changed. The old and the new list are compared as
     * multisets: each assumption counts as often as it occurs, so a second identical lump sum (which pays as much again) is a
     * change, and so is taking one of two away; the order of the list is not. Only the valid assumptions are compared
     * (`Assumption::listFrom`, as the projector reads them), so an entry stored before a rule changed is no 500. A valuation
     * moves no payment, so it is no reason for a month to plan again.
     *
     * @param  list<array<string, int|string|null>>  $before
     * @param  list<array<string, int|string|null>>  $after
     */
    private function firstChangedPaymentMonth(array $before, array $after): ?CarbonImmutable
    {
        // Each entry is read as an assumption and written back, so the same assumption compares equal however it was stored.
        $counted = function (array $list): array {
            $counted = [];

            foreach (Assumption::listFrom($list) as $assumption) {
                $key = json_encode($assumption->toArray(), JSON_THROW_ON_ERROR);
                $counted[$key] ??= ['assumption' => $assumption, 'count' => 0];
                $counted[$key]['count']++;
            }

            return $counted;
        };
        $old = $counted($before);
        $new = $counted($after);
        $months = [];

        foreach ([...$old, ...$new] as $key => ['assumption' => $assumption]) {
            if (($old[$key]['count'] ?? 0) !== ($new[$key]['count'] ?? 0) && $assumption->type !== AssumptionType::Valuation) {
                $months[] = $assumption->month;
            }
        }

        return $months === [] ? null : min($months);
    }

    /**
     * The validated assumptions as they are stored.
     *
     * @return list<array<string, int|string|null>>
     */
    private function assumptions(mixed $validated): array
    {
        /** @var list<array<array-key, mixed>> $list */
        $list = is_array($validated) ? array_values($validated) : [];

        return AssumptionRules::normalise($list);
    }
}
