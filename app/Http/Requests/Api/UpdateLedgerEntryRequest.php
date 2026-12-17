<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

/**
 * An update replaces the whole entry, so it takes the body of a new one.
 */
final class UpdateLedgerEntryRequest extends StoreLedgerEntryRequest {}
