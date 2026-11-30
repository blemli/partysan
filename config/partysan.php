<?php

return [

    /*
    |--------------------------------------------------------------------------
    | kamal
    |--------------------------------------------------------------------------
    |
    | Shared by every command that reads the kamal deploy config (audit, rename).
    |
    */
    'kamal' => [
        // Path of the kamal deploy config, relative to the project root.
        'config' => env('PARTYSAN_KAMAL_CONFIG', 'config/deploy.yml'),
    ],

    /*
    |--------------------------------------------------------------------------
    | audit
    |--------------------------------------------------------------------------
    |
    | `php artisan audit` checks composer packages, node packages and docker
    | images for known vulnerabilities, and runtimes for their end of life. Add your own classes implementing
    | Blemli\Partysan\Audit\AuditScanner here, or register them from a
    | service provider with app(Partysan::class)->auditScanner(...).
    |
    */
    'audit' => [
        'scanners' => [
            // App\Partysan\MyAuditScanner::class,
        ],

        // Lowest severity to report and fail on when --severity is not given:
        // low, medium, high or critical. null reports everything, including
        // advisories that carry no severity at all.
        'severity' => env('PARTYSAN_AUDIT_SEVERITY'),

        // Seconds a single tool may run; pulling and scanning an image is slow.
        'timeout' => (int) env('PARTYSAN_AUDIT_TIMEOUT', 600),

        'docker' => [
            // trivy, grype or scout. null picks the first one installed, in that order.
            'scanner' => env('PARTYSAN_AUDIT_IMAGE_SCANNER'),

            // How many images are scanned at the same time.
            'concurrency' => (int) env('PARTYSAN_AUDIT_CONCURRENCY', 4),

            // Images to scan on top of those found in Dockerfiles, compose
            // files and the kamal deploy config, e.g. the image you ship.
            'images' => [
                // 'registry.example.com/vendor/image:latest',
            ],
        ],

        'ignore' => [
            // Where `audit --ignore=<id>` keeps accepted findings, relative to
            // the project root. Commit it so the team and CI share it.
            'file' => '.audit-ignore.json',

            // How long an ignored finding stays quiet before it is reported again.
            'days' => 7,
        ],

        'eol' => [
            // Source of the release dates; one GET per product, nothing about the app is sent.
            'url' => env('PARTYSAN_AUDIT_EOL_URL', 'https://endoflife.date/api'),

            // Report a release as low severity this many days before its end of life.
            'warn_days' => 90,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | rename
    |--------------------------------------------------------------------------
    |
    | `php artisan rename` runs a list of plugins. The built-in ones (env,
    | composer, namespace, kamal, 1password, github, scan, caches, directory)
    | are always present; add your own classes implementing
    | Blemli\Partysan\Rename\RenamePlugin here, or register them from a
    | service provider with app(Partysan::class)->renamePlugin(...).
    |
    */
    'rename' => [
        'plugins' => [
            // App\Partysan\MyRenamePlugin::class,
        ],

        'forge' => [
            // Laravel Forge API token; the forge plugin is skipped when empty.
            'token' => env('FORGE_API_TOKEN'),
            'url' => env('FORGE_API_URL', 'https://forge.laravel.com/api/v1'),
        ],

        'onepassword' => [
            // Restrict the 1Password item search to one vault (null = all vaults).
            'vault' => env('PARTYSAN_ONEPASSWORD_VAULT'),
        ],
    ],

];
