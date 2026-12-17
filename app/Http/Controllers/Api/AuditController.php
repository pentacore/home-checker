<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Audit\Audit;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListAuditRequest;
use App\Http\Resources\AuditResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Audit', 'The trail of who changed what in the household, through which channel, and when.')]
final class AuditController extends Controller
{
    /**
     * List Audit Trail
     *
     * Returns the changes made to the caller's household data, newest first, 50 to a page; the token needs the `read` ability. Each entry says what happened to which record, who did it, through which channel and, for an MCP call, with which tool, and the changed columns before and after. Filter by record, channel and day; follow `meta.next_cursor` for the next page. Entries are never edited or removed.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, 'The signed-in person belongs to no household.', type: 'array{message: string}')]
    public function index(ListAuditRequest $request): AnonymousResourceCollection
    {
        $household = $request->user()->householdOrFail();

        $audits = Audit::query()
            ->where('household_id', $household->id)
            ->latest()
            ->orderByDesc('id')
            ->when($request->filled('auditable_type'), fn ($query) => $query->where('auditable_type', $request->string('auditable_type')->toString()))
            ->when($request->filled('auditable_id'), fn ($query) => $query->where('auditable_id', $request->integer('auditable_id')))
            ->when($request->filled('channel'), fn ($query) => $query->where('channel', $request->string('channel')->toString()))
            ->when($request->filled('from'), fn ($query) => $query->where('created_at', '>=', $request->date('from', 'Y-m-d')?->startOfDay()))
            ->when($request->filled('to'), fn ($query) => $query->where('created_at', '<=', $request->date('to', 'Y-m-d')?->endOfDay()))
            ->cursorPaginate(50)
            ->withQueryString();

        return AuditResource::collection($audits);
    }
}
