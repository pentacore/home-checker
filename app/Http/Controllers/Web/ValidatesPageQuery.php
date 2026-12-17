<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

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
     * @return array<string, mixed>
     *
     * @throws HttpResponseException a redirect to `$route` without the parameters that failed
     */
    private function validatedQuery(Request $request, array $rules, string $route): array
    {
        $validator = Validator::make($request->query(), $rules);

        if ($validator->fails()) {
            $kept = array_diff_key($request->query(), $validator->errors()->messages());

            throw new HttpResponseException(to_route($route, $kept));
        }

        return $validator->validated();
    }
}
