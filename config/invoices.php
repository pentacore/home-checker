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
    | Seconds to wait for the provider's answer; the extraction job's own timeout is longer.
    */
    'timeout' => 100,

];
