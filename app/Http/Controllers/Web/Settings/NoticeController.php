<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Settings;

use App\Households\MemberNotice;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Dismisses the notices of what others did to one's account, which `HandleInertiaRequests` puts on every page.
 */
final class NoticeController extends Controller
{
    /**
     * Marks those that the page showed, of the signed-in person's own: one that came since has not been seen.
     */
    public function seen(Request $request): RedirectResponse
    {
        /** @var list<int|string> $ids */
        $ids = $request->validate([
            'ids' => ['required', 'array', 'list', 'max:1000'],
            'ids.*' => ['integer', 'min:1', 'max:'.PHP_INT_MAX],
        ])['ids'];

        MemberNotice::query()
            ->where('user_id', $request->user()?->id)
            ->whereKey($ids)
            ->whereNull('seen_at')
            ->update(['seen_at' => now()]);

        return back();
    }
}
