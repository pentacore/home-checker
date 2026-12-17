<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Households\Household;
use App\Invoices\Exceptions\DailyLimitReached;
use App\Invoices\Jobs\ExtractInvoiceJob;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Takes an invoice PDF into the household: checks it, keeps it on the private disk under a random name and queues the
 * extraction. The file is a PDF if it starts with `%PDF-`, whatever its name or the type the client claims; it is
 * refused when it is empty, larger than `invoices.max_file_kb`, not a PDF, or base64 that is not strictly base64.
 *
 * The name the person gave is kept for display only, cleaned of anything that is not plain text, and never reaches the
 * path.
 */
final readonly class InvoiceUploader
{
    /** What every PDF starts with. */
    public const string PDF_HEADER = '%PDF-';

    /** The name a file gets when what was sent holds nothing usable. */
    public const string FALLBACK_NAME = 'invoice.pdf';

    private const string BASE64_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';

    /**
     * Stores one file and queues its extraction (see `storeAll()`).
     *
     * @param  UploadedFile|array{filename?: mixed, content_base64?: mixed}  $file  an upload, or a name and the content as base64 without line breaks
     *
     * @throws ValidationException when the file is refused (an error on `files`, naming the file)
     * @throws DailyLimitReached when the household has taken in its files of the last 24 hours
     */
    public function store(Household $household, User $by, UploadedFile|array $file): InvoiceImport
    {
        return $this->storeAll($household, $by, [$file])[0];
    }

    /**
     * Stores the files of one upload and queues an extraction for each.
     *
     * Each file is one paid call to the provider, so a household takes in at most `invoices.max_files_per_day` files in any
     * 24 hours, counted from the imports it made (discarded and failed ones too). The whole upload fits or none of it is
     * taken: the count is checked before anything is written, and again under the household's row lock (`for no key
     * update`, as other capped writes take it) while the rows are made, so two uploads at once cannot both pass. A refusal
     * stores no file and queues nothing. The extractions are queued after the rows are committed.
     *
     * @param  list<UploadedFile|array{filename?: mixed, content_base64?: mixed}>  $files
     * @return list<InvoiceImport>
     *
     * @throws ValidationException when a file is refused (an error on `files`, naming the file); nothing is stored then
     * @throws DailyLimitReached when the upload would go past the household's files of the last 24 hours
     */
    public function storeAll(Household $household, User $by, array $files): array
    {
        $this->ensureWithinDailyLimit($household, count($files));

        foreach ($files as $file) {
            $problem = $this->problem($file);

            if ($problem !== null) {
                throw ValidationException::withMessages(['files' => [$problem]]);
            }
        }

        $disk = InvoiceImport::disk();
        $directory = 'invoices/'.$household->id;
        $written = [];

        try {
            foreach ($files as $file) {
                $name = Str::uuid().'.pdf';
                $path = $directory.'/'.$name;

                if ($file instanceof UploadedFile) {
                    $hash = (string) hash_file('sha256', (string) $file->getRealPath());
                    $size = (int) $file->getSize();
                    $stored = $disk->putFileAs($directory, $file, $name, 'private') !== false;
                } else {
                    $content = $this->decode($file['content_base64'] ?? null);
                    $hash = hash('sha256', (string) $content);
                    $size = strlen((string) $content);
                    $stored = $content !== null && $disk->put($path, $content, 'private');
                }

                throw_unless($stored, RuntimeException::class, 'The invoice could not be stored.');

                $written[] = ['path' => $path, 'sha256' => $hash, 'size_bytes' => $size, 'original_name' => self::cleanName($this->nameOf($file))];
            }

            $imports = DB::transaction(function () use ($household, $by, $written): array {
                Household::lockForWrites($household->id);
                $this->ensureWithinDailyLimit($household, count($written));

                return array_map(fn (array $file): InvoiceImport => $household->invoiceImports()->create([
                    'status' => InvoiceImportStatus::Queued,
                    'created_by' => $by->id,
                    ...$file,
                ]), $written);
            });
        } catch (Throwable $throwable) {
            $disk->delete(array_column($written, 'path'));

            throw $throwable;
        }

        foreach ($imports as $import) {
            $this->queue($import);
        }

        return $imports;
    }

    /**
     * Queues the extraction of a stored import.
     *
     * A queue that is down must not turn an upload that is stored into a 500 and an import nobody will read. The import
     * is marked failed with a fixed message (the exception's own text stays out of the row) and its file is kept, so the
     * person sees it and can discard it and upload again.
     */
    private function queue(InvoiceImport $import): void
    {
        try {
            dispatch(new ExtractInvoiceJob($import->id))->afterCommit();
        } catch (Throwable $throwable) {
            Log::warning('An invoice could not be queued for extraction.', ['import' => $import->id, 'exception' => $throwable::class]);

            $import->refresh();

            if ($import->status === InvoiceImportStatus::Queued) {
                $import->update(['status' => InvoiceImportStatus::Failed, 'error' => (string) __('The invoice was stored but could not be queued for reading. Discard it and upload it again.')]);
            }
        }
    }

    /**
     * Refuses `$adding` more files when the household's imports of the last 24 hours and these would be more than
     * `invoices.max_files_per_day`; `Retry-After` is when enough of the window's oldest imports have aged out.
     *
     * @throws DailyLimitReached
     */
    private function ensureWithinDailyLimit(Household $household, int $adding): void
    {
        $max = config()->integer('invoices.max_files_per_day');
        $now = CarbonImmutable::now();
        $since = $now->subDay();

        /** @var list<CarbonImmutable> $made */
        $made = $household->invoiceImports()
            ->where('created_at', '>', $since)
            ->oldest()
            ->pluck('created_at')
            ->all();

        $excess = count($made) + $adding - $max;

        if ($excess <= 0) {
            return;
        }

        // The import whose ageing out makes room; an upload larger than the whole cap waits a full day.
        $freedBy = $made[$excess - 1] ?? $now;

        throw new DailyLimitReached(max(1, (int) $now->diffInSeconds($freedBy->addDay(), true)), $max);
    }

    /**
     * Why the file is refused, in words naming it (in the language of the request), or null when it is acceptable.
     *
     * Base64 is measured before it is decoded, so an oversized file is never decoded, and only one file is in memory at a
     * time. Something that is neither an upload nor a name with its content is not judged here: the request's own rules say so.
     *
     * @param  UploadedFile|array{filename?: mixed, content_base64?: mixed}  $file
     */
    public function problem(UploadedFile|array $file): ?string
    {
        $name = self::cleanName($this->nameOf($file));
        $maxBytes = $this->maxBytes();

        if ($file instanceof UploadedFile) {
            $size = $file->isValid() ? $file->getSize() : false;

            return match (true) {
                $size === false => $this->message('":file" could not be uploaded.', $name),
                $size === 0 => $this->message('":file" is empty.', $name),
                $size > $maxBytes => $this->tooLarge($name),
                ! str_starts_with($this->head((string) $file->getRealPath()), self::PDF_HEADER) => $this->notAPdf($name),
                default => null,
            };
        }

        $encoded = $file['content_base64'] ?? null;

        if ($encoded === null || $encoded === '') {
            return $this->message('":file" is empty.', $name);
        }

        if (! is_string($encoded)) {
            return $this->message('":file" is not valid base64.', $name);
        }

        // 4 characters per 3 bytes: more than that is too large whatever it decodes to, and nothing is decoded for it.
        if (strlen($encoded) > intdiv($maxBytes + 2, 3) * 4) {
            return $this->tooLarge($name);
        }

        $content = $this->decode($encoded);

        return match (true) {
            $content === null => $this->message('":file" is not valid base64.', $name),
            $content === '' => $this->message('":file" is empty.', $name),
            strlen($content) > $maxBytes => $this->tooLarge($name),
            ! str_starts_with($content, self::PDF_HEADER) => $this->notAPdf($name),
            default => null,
        };
    }

    /**
     * A file name that is safe to show and to put in a header: the last part of a path, without control, format and
     * unassigned characters (line breaks, null bytes, direction overrides), at most 255 characters, or a fixed name when
     * nothing is left.
     */
    public static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/\p{C}/u', '', mb_scrub($name, 'UTF-8'));
        $parts = preg_split('#[\\\\/]#', $name) ?: [''];
        $name = mb_trim(mb_substr(end($parts), 0, 255));

        return in_array($name, ['', '.', '..'], true) ? self::FALLBACK_NAME : $name;
    }

    /**
     * Strict base64 (the standard alphabet, padded, no line breaks), decoded; null when it is anything else.
     */
    private function decode(mixed $encoded): ?string
    {
        if (! is_string($encoded) || $encoded === '' || strlen($encoded) % 4 !== 0) {
            return null;
        }

        $length = strlen($encoded);
        $valid = strspn($encoded, self::BASE64_ALPHABET);
        $padding = $length - $valid;

        if ($padding > 2 || substr($encoded, $valid) !== str_repeat('=', $padding)) {
            return null;
        }

        $decoded = base64_decode($encoded, true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * @param  UploadedFile|array{filename?: mixed, content_base64?: mixed}  $file
     */
    private function nameOf(UploadedFile|array $file): string
    {
        $name = $file instanceof UploadedFile ? $file->getClientOriginalName() : ($file['filename'] ?? '');

        return is_string($name) ? $name : '';
    }

    private function maxBytes(): int
    {
        return config()->integer('invoices.max_file_kb') * 1024;
    }

    private function head(string $path): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return '';
        }

        $head = (string) fread($handle, strlen(self::PDF_HEADER));
        fclose($handle);

        return $head;
    }

    /**
     * A translated message that names the file.
     *
     * @param  array<string, string>  $replace
     */
    private function message(string $key, string $name, array $replace = []): string
    {
        return (string) __($key, ['file' => $name, ...$replace]);
    }

    private function notAPdf(string $name): string
    {
        return $this->message('":file" is not a PDF.', $name);
    }

    private function tooLarge(string $name): string
    {
        $kb = config()->integer('invoices.max_file_kb');

        return $this->message('":file" is larger than :size.', $name, ['size' => $kb % 1024 === 0 ? ($kb / 1024).' MB' : $kb.' KB']);
    }
}
