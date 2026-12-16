import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import typefinder from '@pentacore/vite-plugin-laravel-typefinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

// Set in containerized/CI builds where wayfinder + typefinder types are produced ahead of time
// and PHP/artisan aren't available to the Vite build itself. Locally unset, so dev/build keep
// regenerating types automatically.
const skipTypeGeneration = process.env.SKIP_TYPE_GENERATION === '1';

// Under CI=true the build regenerates resources/js/typefinder with `--strict`, which turns generator warnings
// into a failed build. Today that fails on every build, because the `passkeys` relation of User points at a vendor
// model that gets no generated type and Typefinder has no way to map or ignore it:
// https://github.com/pentacore/Laravel-Typefinder/issues/274
// Until that is fixed, a CI build that runs this branch fails; build with SKIP_TYPE_GENERATION=1 instead.
const typefinderOptions = skipTypeGeneration
    ? { buildCommand: false as const }
    : process.env.CI === 'true'
      ? { buildCommand: 'php artisan typefinder:generate --json --strict' }
      : {};

// Vitest sets VITEST. Unit tests need no Wayfinder run (they read the routes already on disk),
// so its plugin stays out; the Typefinder plugin skips itself under Vitest since 8.7.0.
const underVitest = Boolean(process.env.VITEST);

// Blank line before and after every control statement.
const paddingAroundControl = [
    'if',
    'return',
    'for',
    'while',
    'do',
    'switch',
    'try',
    'throw',
].flatMap((statement) => [
    { blankLine: 'always', prev: '*', next: statement },
    { blankLine: 'always', prev: statement, next: '*' },
]);

export default defineConfig({
    // lazyPlugins keeps `vp lint` / `vp fmt` / `vp check` from loading the build plugins (and
    // wayfinder/typefinder from shelling out to artisan) when they only read this file's config.
    plugins: lazyPlugins(() => [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.ts'],
            refresh: true,
            fonts: [
                bunny('Instrument Sans', {
                    weights: [400, 500, 600],
                }),
            ],
        }),
        inertia(),
        tailwindcss(),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        ...(underVitest
            ? []
            : [
                  wayfinder({
                      formVariants: true,
                      // No skip flag in the wayfinder plugin — point its command at the shell no-op when
                      // types are already on disk. Args still get appended; `:` ignores them.
                      ...(skipTypeGeneration ? { command: ':' } : {}),
                  }),
              ]),
        typefinder(typefinderOptions),
    ]),
    test: {
        environment: 'jsdom',
        include: ['resources/js/**/*.test.ts'],
        // The app has almost no JS tests yet; `composer test` must stay green.
        passWithNoTests: true,
        restoreMocks: true,
        unstubGlobals: true,
    },
    server: {
        watch: {
            ignored: ['**/.claude/**', '**/.worktrees/**', '**/vendor/**'],
        },
    },
    lint: {
        plugins: ['eslint', 'typescript', 'unicorn', 'oxc', 'import', 'vue'],
        // Oxlint has no Vue template rules; @stylistic runs through Oxlint's JS plugin support.
        jsPlugins: ['@stylistic/eslint-plugin'],
        ignorePatterns: [
            '.claude/**',
            '.worktrees/**',
            'vendor/**',
            'node_modules/**',
            'public/**',
            'bootstrap/ssr/**',
            'resources/js/actions/**',
            'resources/js/components/ui/*',
            'resources/js/routes/**',
            'resources/js/typefinder/**',
            'resources/js/wayfinder/**',
        ],
        // Oxlint reports correctness rules, the type-aware ones among them, as warnings by default.
        categories: {
            correctness: 'error',
        },
        options: {
            denyWarnings: true,
            // Type-aware rules get type info from tsrs and cover .ts files only, not .vue script
            // blocks. vue-tsc stays the type checker, so typeCheck stays off.
            typeAware: true,
        },
        rules: {
            'typescript/no-explicit-any': 'off',
            'typescript/consistent-type-imports': [
                'error',
                {
                    prefer: 'type-imports',
                    fixStyle: 'separate-type-imports',
                },
            ],
            'import/consistent-type-specifier-style': [
                'error',
                'prefer-top-level',
            ],
            curly: ['error', 'all'],
            '@stylistic/brace-style': [
                'error',
                '1tbs',
                { allowSingleLine: false },
            ],
            '@stylistic/padding-line-between-statements': [
                'error',
                ...paddingAroundControl,
            ],
        },
    },
    fmt: {
        printWidth: 80,
        tabWidth: 4,
        singleQuote: true,
        semi: true,
        singleAttributePerLine: false,
        htmlWhitespaceSensitivity: 'css',
        // Format only resources/, as Prettier did. Oxfmt ignores negated file patterns at the
        // root, so the root config files stay out rather than being listed one by one.
        ignorePatterns: [
            '/*',
            '!/resources/',
            'resources/js/components/ui/*',
            'resources/js/typefinder/*',
            'resources/views/mail/*',
        ],
        sortImports: {
            groups: [
                'builtin',
                'external',
                'internal',
                'parent',
                'sibling',
                'index',
            ],
            ignoreCase: true,
            newlinesBetween: false,
        },
        sortTailwindcss: {
            functions: ['clsx', 'cn', 'cva'],
            stylesheet: 'resources/css/app.css',
        },
    },
});
