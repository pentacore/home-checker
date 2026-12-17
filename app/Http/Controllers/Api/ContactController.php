<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Households\Contact;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreContactRequest;
use App\Http\Requests\Api\UpdateContactRequest;
use App\Http\Resources\ContactResource;
use Dedoc\Scramble\Attributes\Group;
use Dedoc\Scramble\Attributes\PathParameter;
use Dedoc\Scramble\Attributes\Response as ResponseDoc;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

#[Group('Contacts', 'People without a login, such as a grandparent, who can pay for or share in a ledger entry.')]
final class ContactController extends Controller
{
    /**
     * List Contacts
     *
     * Returns the contacts of the caller's household, sorted by name.
     */
    #[ResponseDoc(403, 'The token does not have the `read` ability.', type: 'array{message: string}')]
    public function index(Request $request): AnonymousResourceCollection
    {
        return ContactResource::collection(
            $request->user()->householdOrFail()->contacts()->orderBy('name')->orderBy('id')->get(),
        );
    }

    /**
     * Create Contact
     *
     * Adds a contact to the caller's household. The name is unique in the household.
     */
    #[ResponseDoc(403, 'The token does not have the `create` ability.', type: 'array{message: string}')]
    #[ResponseDoc(409, 'A contact with this name was made at the same moment.', type: 'array{message: string}')]
    public function store(StoreContactRequest $request): JsonResponse
    {
        $contact = $request->user()->householdOrFail()->contacts()->create($request->validated());

        return ContactResource::make($contact)->response()->setStatusCode(201);
    }

    /**
     * Update Contact
     *
     * Renames a contact. The new name is unique in the household. Ledger entries that name the contact show the new name.
     */
    #[PathParameter('contact', "The id of a contact of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `update` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The contact does not exist in the caller's household.", type: 'array{message: string}')]
    public function update(UpdateContactRequest $request, Contact $contact): ContactResource
    {
        $contact->update($request->validated());

        return ContactResource::make($contact);
    }

    /**
     * Delete Contact
     *
     * Deletes a contact that no ledger entry names. A contact that paid for an entry or shares in one cannot be deleted, so the history of who owes whom stays whole.
     */
    #[PathParameter('contact', "The id of a contact of the caller's household.", example: 1)]
    #[ResponseDoc(403, 'The token does not have the `delete` ability.', type: 'array{message: string}')]
    #[ResponseDoc(404, "The contact does not exist in the caller's household.", type: 'array{message: string}')]
    #[ResponseDoc(409, 'The contact is named by a ledger entry.', type: 'array{message: string}')]
    public function destroy(Contact $contact): JsonResponse|Response
    {
        // The contact is locked while it is looked for in the ledger, and the recorder takes a shared lock on the contacts
        // of an entry before it writes it: of a delete and a new entry for the contact, one waits for the other, and the
        // delete then either sees the entry (409) or the entry sees no contact (422).
        return DB::transaction(function () use ($contact): JsonResponse|Response {
            $locked = Contact::query()->whereKey($contact->id)->where('household_id', $contact->household_id)->lockForUpdate()->firstOrFail();

            if ($locked->isInUse()) {
                return response()->json(['message' => __('A contact that is named by a ledger entry cannot be deleted.')], 409);
            }

            $locked->delete();

            return response()->noContent();
        });
    }
}
