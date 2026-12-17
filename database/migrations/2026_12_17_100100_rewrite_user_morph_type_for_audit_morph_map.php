<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Polymorphic columns that held `App\Models\User` before the morph map gave the user the alias `user`. A row still
     * typed with the class name is no longer found through `$user->tokens()`, so it would drop out of the token list and
     * could not be revoked.
     *
     * @var array<string, string>
     */
    private const array COLUMNS = [
        'personal_access_tokens' => 'tokenable_type',
        'notifications' => 'notifiable_type',
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->rewrite(User::class, 'user');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->rewrite('user', User::class);
    }

    private function rewrite(string $from, string $to): void
    {
        foreach (self::COLUMNS as $table => $column) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where($column, $from)->update([$column => $to]);
            }
        }
    }
};
