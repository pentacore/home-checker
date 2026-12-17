<?php

declare(strict_types=1);

use App\Invoices\InvoiceMatcher;
use App\Invoices\SupplierMatch;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * `InvoiceMatcher::supplierKey()` came to drop more legal forms (`publ`, `kb`, `oy`, `as`, `aktiebolag`, `ek för`), so a
     * supplier remembered under the older key ("vattenfall publ") would never be found again. A key is made of lower-case
     * ASCII words, so normalising the old key itself gives the new one. It goes through the model, so each change is audited
     * (channel `cli`). When the household already remembers the new key (a person confirmed once since), that one is newer
     * and wins, and the old row is deleted; a key that is nothing but legal forms is deleted too, since it can match nothing.
     */
    public function up(): void
    {
        SupplierMatch::query()->orderBy('id')->each(function (SupplierMatch $match): void {
            $key = InvoiceMatcher::supplierKey($match->supplier_key);

            if ($key === $match->supplier_key) {
                return;
            }

            $taken = $key !== '' && SupplierMatch::query()
                ->where('household_id', $match->household_id)
                ->where('supplier_key', $key)
                ->whereKeyNot($match->id)
                ->exists();

            if ($key === '' || $taken) {
                $match->delete();

                return;
            }

            $match->supplier_key = $key;
            $match->save();
        });
    }

    /**
     * Reverse the migrations. The old keys are not recoverable, and the new ones are valid as they are.
     */
    public function down(): void {}
};
