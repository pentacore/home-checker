<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Audit\Audited;
use App\Costs\CostMonthLine;
use App\Households\Household;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\InvoiceImportFactory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * An invoice PDF that was uploaded, what the AI read from it, and, once a person has confirmed it, the month line it
 * went to. The AI only ever writes `extracted` and `error` here: nothing it read is a cost until a person confirms it.
 *
 * The PDF is on the private disk at `path`, a path made from a random id and never from the name the person gave, and
 * `path` is never shown or audited. `extracted` is `ExtractedInvoice::toArray()`; read it through `extractedInvoice()`.
 * `created_by` and `confirmed_by` are plain user ids: the import outlives the user.
 *
 * @property int $id
 * @property int $household_id
 * @property InvoiceImportStatus $status
 * @property string $original_name
 * @property string $path
 * @property string $sha256
 * @property int $size_bytes
 * @property array<string, mixed>|null $extracted
 * @property string|null $error
 * @property int|null $created_by
 * @property int|null $confirmed_by
 * @property CarbonImmutable|null $confirmed_at
 * @property int|null $cost_month_line_id
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read int|null $duplicate_of_id Only when loaded with `withDuplicateOf()`.
 */
#[Fillable(['status', 'original_name', 'path', 'sha256', 'size_bytes', 'extracted', 'error', 'created_by', 'confirmed_by', 'confirmed_at', 'cost_month_line_id'])]
#[Hidden(['path'])]
#[UseFactory(InvoiceImportFactory::class)]
class InvoiceImport extends Model
{
    use Audited;

    /** @use HasFactory<InvoiceImportFactory> */
    use HasFactory;

    /** The private disk the PDFs live on. */
    public const string DISK = 'local';

    /**
     * An import's changes belong to its household.
     */
    public function auditHouseholdId(): ?int
    {
        return $this->household_id;
    }

    /**
     * The path of the file is an implementation detail, and what the AI read stays on the row: the trail records the
     * status changes and the confirmation.
     *
     * @return list<string>
     */
    public function auditExcluded(): array
    {
        return ['path', 'extracted'];
    }

    /**
     * The private disk the PDFs are stored on.
     */
    public static function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }

    /**
     * The imports with `duplicate_of_id` set, in the same query: the oldest other import of the household with the same
     * bytes that is not discarded, and only one that came earlier, so the first upload is the original and the later ones
     * are the duplicates.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function withDuplicateOf(Builder $query): void
    {
        $query->addSelect([
            $query->qualifyColumn('*'),
            'duplicate_of_id' => DB::table('invoice_imports as earlier')
                ->selectRaw('min(earlier.id)')
                ->whereColumn('earlier.household_id', 'invoice_imports.household_id')
                ->whereColumn('earlier.sha256', 'invoice_imports.sha256')
                ->whereColumn('earlier.id', '<', 'invoice_imports.id')
                ->where('earlier.status', '!=', InvoiceImportStatus::Discarded->value),
        ]);
    }

    /**
     * The id of the import this one repeats, or null.
     */
    public function duplicateOfId(): ?int
    {
        $loaded = array_key_exists('duplicate_of_id', $this->attributes);
        $id = $loaded
            ? $this->attributes['duplicate_of_id']
            : self::query()
                ->where('household_id', $this->household_id)
                ->where('sha256', $this->sha256)
                ->where('id', '<', $this->id)
                ->where('status', '!=', InvoiceImportStatus::Discarded->value)
                ->min('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * What the AI read, or null before it has read anything.
     */
    public function extractedInvoice(): ?ExtractedInvoice
    {
        return is_array($this->extracted) ? ExtractedInvoice::fromArray($this->extracted) : null;
    }

    /**
     * The absolute path of the PDF on disk, for the extractor.
     */
    public function absolutePath(): string
    {
        return Storage::disk(self::DISK)->path($this->path);
    }

    /**
     * @return BelongsTo<Household, $this>
     */
    public function household(): BelongsTo
    {
        return $this->belongsTo(Household::class);
    }

    /**
     * The member who uploaded it; null if they are gone.
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * The line of a month the amount went to, once confirmed.
     *
     * @return BelongsTo<CostMonthLine, $this>
     */
    public function costMonthLine(): BelongsTo
    {
        return $this->belongsTo(CostMonthLine::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvoiceImportStatus::class,
            'size_bytes' => 'integer',
            'extracted' => 'array',
            'created_by' => 'integer',
            'confirmed_by' => 'integer',
            'confirmed_at' => 'immutable_datetime',
            'cost_month_line_id' => 'integer',
        ];
    }
}
