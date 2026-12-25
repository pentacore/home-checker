<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Audit\Audit;
use App\Audit\AuditChannel;
use App\Audit\AuditSubjects;
use App\Audit\AuditTrail;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ListAuditRequest;
use App\Http\Resources\AuditResource;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;
use Pentacore\Typefinder\Attributes\TypefinderPage;

/**
 * The history page: the household's audit trail, newest first. It only reads; an entry is never edited or removed.
 * The props are the API's own resources, read through the same `AuditTrail` lookup the API uses.
 */
final class AuditController extends Controller
{
    use ExplainsMonthProblems;
    use ValidatesPageQuery;

    /**
     * One page of entries as `GET /api/v1/audit` returns it (50, newest first, with the cursors of the page before and
     * after). The filters are the API's own query, validated by its rules: a parameter that fails is dropped by a
     * redirect to the page without it. `filters` echoes the ones in force; `types` are the kinds of record the trail has
     * entries for; `subjects` say whose transfer or contribution an entry is about and for which month, and what a category is called; `members` and `tokens` name the people and tokens the entries on this page refer to (a token that was
     * revoked is no longer there, and its entries keep only its id).
     */
    #[TypefinderPage(
        component: 'history/Index',
        props: [
            'audits' => 'CursorPaginatedResourceCollection<'.AuditResource::class.'>',
            'filters' => 'array{auditable_type: ?string, auditable_id: ?int, channel: ?string, from: ?string, to: ?string}',
            'types' => 'list<string>',
            'channels' => 'list<string>',
            'subjects' => 'list<array{type: string, id: int, member_id: int, month: string}|array{type: string, id: int, name: string}>',
            'members' => 'list<array{id: int, name: string}>',
            'tokens' => 'list<array{id: int, name: string}>',
            'baseCurrency' => 'string',
        ],
    )]
    public function index(Request $request): Response
    {
        $household = $request->user()->householdOrFail();
        $query = $this->validatedQuery($request, new ListAuditRequest()->rules(), 'history-pages.index');

        $audits = AuditTrail::page($household, $query);
        $tokenIds = collect($audits->items())
            ->map(fn (Audit $audit): ?int => $audit->token_id)
            ->filter()
            ->unique()
            ->values();

        return Inertia::render('history/Index', [
            'audits' => AuditResource::collection($audits)->response($request)->getData(true),
            'filters' => [
                'auditable_type' => is_string($query['auditable_type'] ?? null) ? $query['auditable_type'] : null,
                'auditable_id' => is_numeric($query['auditable_id'] ?? null) ? (int) $query['auditable_id'] : null,
                'channel' => is_string($query['channel'] ?? null) ? $query['channel'] : null,
                'from' => is_string($query['from'] ?? null) ? $query['from'] : null,
                'to' => is_string($query['to'] ?? null) ? $query['to'] : null,
            ],
            'types' => AuditTrail::typesOf($household),
            'channels' => array_map(fn (AuditChannel $channel): string => $channel->value, AuditChannel::cases()),
            'subjects' => AuditSubjects::of($household, $audits->items()),
            'members' => $this->membersOf($household),
            'tokens' => PersonalAccessToken::query()
                ->whereIn('id', $tokenIds->all())
                ->where('tokenable_type', new User()->getMorphClass())
                ->whereIn('tokenable_id', $household->members()->select('id'))
                ->orderBy('id')
                ->get()
                ->map(fn (PersonalAccessToken $token): array => ['id' => $token->id, 'name' => $token->name])
                ->all(),
            'baseCurrency' => $household->base_currency,
        ]);
    }
}
