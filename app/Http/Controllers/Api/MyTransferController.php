<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\OwnTransfers;
use App\Http\Controllers\Controller;
use App\Http\Resources\OwnTransferResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Me', 'The signed-in person and their own settings.')]
final class MyTransferController extends Controller
{
    /**
     * List My Transfers
     *
     * Returns what the caller transfers to the one who pays the bills, the latest month first, at most 24: the current month, `planned` when it is not opened yet, and the opened months the caller takes part in. Only the caller's own amount is given, not what it is made of. An `amount` of null means that the month is not ready to be worked out yet. A month in which the caller pays the bills, or does not contribute, is not listed. Contributors can use it too. The token needs the `read` ability.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return OwnTransferResource::collection(OwnTransfers::of($request->user()));
    }
}
