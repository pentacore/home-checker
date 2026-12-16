<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\UpdateMeRequest;
use App\Http\Resources\MeResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\Request;

#[Group('Me', 'The signed-in person and their own settings.')]
final class MeController extends Controller
{
    /**
     * Get Me
     *
     * Returns the person the token or session belongs to, including the household they are a member of.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function show(Request $request): MeResource
    {
        return MeResource::make($request->user());
    }

    /**
     * Update Me
     *
     * Changes the signed-in person's settings. Only the app language (`locale`) can be changed.
     */
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    public function update(UpdateMeRequest $request): MeResource
    {
        $user = $request->user();
        $user->update($request->validated());

        return MeResource::make($user);
    }
}
