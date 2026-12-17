<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * What the pages that are driven by their query string share: the query is validated by the API's own rules, so the
 * page cannot ask for what the API refuses. A parameter that fails is dropped by a redirect to the same page with the
 * ones that passed, so a stale or edited link lands on a page that works instead of an error.
 */
trait ValidatesPageQuery
{
    /**
     * The validated query parameters of the request, by the given rules.
     *
     * @param  array<string, ValidationRule|array<mixed>|string>  $rules
     * @param  list<callable(\Illuminate\Validation\Validator): void>  $after  checks that need the whole query, such as a range that runs backwards
     * @return array<string, mixed>
     *
     * @throws HttpResponseException a redirect to `$route` without the parameters that failed
     */
    private function validatedQuery(Request $request, array $rules, string $route, array $after = []): array
    {
        $validator = Validator::make($request->query(), $rules)->after($after);

        if ($validator->fails()) {
            $kept = array_diff_key($request->query(), $validator->errors()->messages());

            throw new HttpResponseException(to_route($route, $kept));
        }

        return $validator->validated();
    }

    /**
     * What `$resolve` returns. A validation error it throws (a check only the lookup can make, such as the longest range) is
     * answered like a failed rule: by a redirect to `$route` without the parameters it names.
     *
     * @template T
     *
     * @param  Closure(): T  $resolve
     * @return T
     *
     * @throws HttpResponseException a redirect to `$route` without the parameters that failed
     */
    private function resolvedQuery(Request $request, string $route, Closure $resolve): mixed
    {
        try {
            return $resolve();
        } catch (ValidationException $validationException) {
            throw new HttpResponseException(to_route($route, array_diff_key($request->query(), $validationException->errors())));
        }
    }
}
