<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- Whose page this is, for resources/js/lib/signedOutPages.ts --}}
        <meta name="sign-in-mark" content="{{ $page['props']['signInMark'] ?? '' }}">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />

        {{-- Shown by resources/js/lib/signedOutPages.ts when a page that is asked for again does not come --}}
        <template id="load-again">
            <div role="alert" class="fixed inset-0 flex flex-col items-center justify-center gap-4 p-6 text-center text-foreground">
                <p>{{ __('The page has not loaded yet.') }}</p>
                <button type="button" data-testid="load-again" class="cursor-pointer rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground">{{ __('Load again') }}</button>
            </div>
        </template>
    </body>
</html>
