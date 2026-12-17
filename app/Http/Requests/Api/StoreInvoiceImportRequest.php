<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Invoices\InvoiceUploader;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

final class StoreInvoiceImportRequest extends FormRequest
{
    /**
     * The files to take in, as the uploader takes them: uploads (`files[]` of a multipart request) or objects with a
     * name and base64 content (JSON).
     *
     * @return list<UploadedFile|array{filename: string, content_base64: string}>
     */
    public function uploads(): array
    {
        /** @var list<UploadedFile|array{filename: string, content_base64?: string|null}> $files */
        $files = $this->validated('files');
        $uploads = [];

        foreach ($files as $file) {
            $uploads[] = $file instanceof UploadedFile ? $file : ['filename' => $file['filename'], 'content_base64' => $file['content_base64'] ?? ''];
        }

        return $uploads;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxFiles = config()->integer('invoices.max_files');
        $maxKb = config()->integer('invoices.max_file_kb');

        return [
            /**
             * The PDF invoices to import, 1 to `max_files` (10) in one request. Send them as `files[]` of a multipart request, or in JSON as objects with a `filename` and the file as `content_base64`.
             */
            'files' => ['required', 'array', 'min:1', 'max:'.$maxFiles, fn (string $attribute, mixed $value, Closure $fail) => is_array($value) && ! array_is_list($value) ? $fail(__('The files must be a list.')) : null],
            /** One file: an upload, or an object with `filename` and `content_base64`. It must be a PDF (it starts with `%PDF-`), not empty and at most `max_file_kb` (10 240 KB) large; the answer names a file that is refused, and no file of the request is kept then. */
            'files.*' => ['required', $this->fileIsAcceptable(...)],
            /** The name of the file, at most 255 characters. It is shown to the household and is never used to build a path. */
            'files.*.filename' => ['required', 'string', 'max:255'],
            /** The file as base64 in the standard alphabet, padded and without line breaks (`base64 -w 0`); no more than the size limit once decoded. */
            'files.*.content_base64' => ['present', 'nullable', 'string', 'max:'.(intdiv($maxKb * 1024 + 2, 3) * 4)],
        ];
    }

    /**
     * One file of the list: an upload or a `{filename, content_base64}` object with nothing else in it, checked as the
     * uploader checks it, so a refused file is named in the answer.
     *
     * @param  Closure(string, string|null=): mixed  $fail
     */
    private function fileIsAcceptable(string $attribute, mixed $value, Closure $fail): void
    {
        $files = $this->all()['files'] ?? null;

        // Too many files is the list's error; none of them is read for it.
        if (is_array($files) && count($files) > config()->integer('invoices.max_files')) {
            return;
        }

        if ($value instanceof UploadedFile) {
            $this->report(resolve(InvoiceUploader::class)->problem($value), $fail);

            return;
        }

        if (! is_array($value) || array_diff(array_keys($value), ['filename', 'content_base64']) !== []) {
            $fail(__('Each file must be an upload or an object with only a filename and content_base64.'));

            return;
        }

        $this->report(resolve(InvoiceUploader::class)->problem($value), $fail);
    }

    /**
     * @param  Closure(string, string|null=): mixed  $fail
     */
    private function report(?string $problem, Closure $fail): void
    {
        if ($problem !== null) {
            $fail($problem);
        }
    }
}
