<?php

declare(strict_types=1);

use App\Http\Rules\MortgageRules;
use Illuminate\Support\Facades\Validator;

it('says a whole-number lookalike once, by the fields display name, next to the built-in integer rule', function (): void {
    // 5.5 is refused by `integer` and by `wholeNumber()`; both must name the field the same way, so there is one message.
    $both = Validator::make(['part_id' => 5.5], ['part_id' => ['integer', MortgageRules::wholeNumber()]], [], ['part_id' => 'loan part']);
    $only = Validator::make(['part_id' => '+5'], ['part_id' => ['integer', MortgageRules::wholeNumber()]], [], ['part_id' => 'loan part']);

    expect($both->errors()->get('part_id'))->toBe(['The loan part field must be an integer.'])
        ->and($only->errors()->get('part_id'))->toBe(['The loan part field must be an integer.']);
});

it('words the year-month refusal by the fields display name', function (): void {
    $validator = Validator::make(['since' => '1850-01'], ['since' => MortgageRules::monthKey()], [], ['since' => 'start month']);

    expect($validator->errors()->get('since'))->toHaveCount(1)
        ->and($validator->errors()->first('since'))->toContain('start month');
});
