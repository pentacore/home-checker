<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AmortisationStatusResource;
use App\Mortgage\AmortisationAdvisor;
use App\Mortgage\Mortgage;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;

#[Group('Amortisation Status', "What the amortisation requirement asks of the household today, worked out from its own data. Guidance, not a lender's decision.")]
final class AmortisationStatusController extends Controller
{
    /**
     * Show Amortisation Status
     *
     * Shows what the amortisation requirement asks of the caller's household today, worked out from its own valuations, mortgage and rules: guidance from the household's own data, not a lender's decision. A bank decides, from its own valuation, and applies the rules to the loan it granted. The loan to value is the credit now over the latest purchase or revaluation (an estimate never counts); the required amount is the percent of its band applied to the highest credit since that valuation (a fixed yearly amount, not a share of the falling balance); it is set against what the baseline scenario plans to amortise over the next twelve months. The months ahead in which a band is passed are listed too: a crossing is the baseline's credit falling through a band's edge against the unchanged valuation (never an assumed or grown value; a revaluation changes the picture and the application does not predict one). The warning `no_band` says the rules in force are incomplete (no band covers the loan to value, or there is no band from zero), in which case nothing is required, flagged and not a real zero. A mortgage flagged as exempt (for example a loan granted before the rules began) shows no requirement. Nothing is written.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The household has no mortgage yet.', type: 'array{message: string}')]
    public function show(Request $request, AmortisationAdvisor $advisor): AmortisationStatusResource
    {
        $mortgage = $request->user()->householdOrFail()->mortgage()->first();

        abort_unless($mortgage instanceof Mortgage, 404, __('The household has no mortgage yet.'));

        return AmortisationStatusResource::make($advisor->status($mortgage, CarbonImmutable::today()));
    }
}
