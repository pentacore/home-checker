<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds nothing. Registration is closed and a household is two real people, so members (and their household, payer,
 * passkeys and two-factor) are made by hand with `php artisan homechecker:add-member`; a default user with a known
 * password would be a way in. The cost groups and amortisation rules a household needs are seeded when it is made.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        //
    }
}
