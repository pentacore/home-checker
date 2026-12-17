<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Households\Household;
use App\Invoices\InvoiceImport;
use App\Models\User;

/**
 * Synthetic invoice PDFs and the small helpers the invoice tests share. A few bytes with a `%PDF-` header are all the
 * code under test looks at; no test holds a real invoice.
 */
final class InvoiceFixtures
{
    /**
     * A synthetic PDF; a different marker makes a different file.
     */
    public static function pdf(string $marker = 'a'): string
    {
        return "%PDF-1.4\n%synthetic invoice {$marker}\n%%EOF\n";
    }

    /**
     * A personal access token header with exactly the given abilities. The test app is reused between requests, so
     * the user the last token resolved to is forgotten first.
     *
     * @return array<string, string>
     */
    public static function bearer(User $user, string ...$abilities): array
    {
        resolve('auth')->forgetGuards();

        return ['Authorization' => 'Bearer '.$user->createToken('t', array_values($abilities))->plainTextToken];
    }

    /**
     * An import of the household with its PDF on the (faked) private disk.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function import(Household $household, array $attributes = [], ?string $pdf = null): InvoiceImport
    {
        return InvoiceImport::factory()->for($household)->withPdf($pdf ?? self::pdf((string) fake()->unique()->numberBetween(1, 1_000_000)))->create($attributes);
    }
}
