<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Invoice import
|--------------------------------------------------------------------------
|
| An invoice is personal data: the PDF is sent to the AI provider named here, and to no other. The provider is
| chosen by configuration only. With none configured an upload is still accepted, and the extraction fails with a
| clear message instead of guessing a provider. `provider` is one of the names under `providers` in `config/ai.php`
| of laravel/ai (anthropic, openai, gemini, ...); its API key is set through that provider's own environment variable.
|
*/

return [

    'provider' => env('INVOICE_AI_PROVIDER') ?: null,

    'model' => env('INVOICE_AI_MODEL') ?: null,

    /*
    | The largest PDF accepted, in kilobytes, and the most files in one upload.
    */
    'max_file_kb' => 10240,

    'max_files' => 10,

    /*
    | Every stored file is one paid call to the provider, so creating imports is limited twice: a member may send at
    | most `uploads_per_minute` upload requests a minute (whatever token or session they use), and a household may
    | take in at most `max_files_per_day` files in any 24 hours (counted from the imports it made, discarded and failed
    | ones included, decided under a lock on the household). Either refusal is a 429 with `Retry-After`, and nothing
    | of a refused request is stored or queued.
    */
    'uploads_per_minute' => (int) env('INVOICE_UPLOADS_PER_MINUTE', 20),

    'max_files_per_day' => (int) env('INVOICE_MAX_FILES_PER_DAY', 200),

    /*
    | Seconds to wait for the provider's answer; the extraction job's own timeout is longer.
    */
    'timeout' => 100,

];
