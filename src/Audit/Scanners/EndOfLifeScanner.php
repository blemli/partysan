<?php

namespace Blemli\Partysan\Audit\Scanners;

use Blemli\Partysan\Audit\AuditContext;
use Blemli\Partysan\Audit\AuditException;
use Blemli\Partysan\Audit\AuditScanner;
use Blemli\Partysan\Audit\Finding;
use Blemli\Partysan\Audit\Severity;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/**
 * Runtimes that no longer get security fixes: an end-of-life release keeps
 * every vulnerability found after that date, whatever the other scanners say.
 * Checks PHP, Laravel, Node, the database server and the release in every
 * docker image tag against endoflife.date.
 */
class EndOfLifeScanner implements AuditScanner
{
    /** @var array<string, string> docker image name => endoflife.date product */
    public const IMAGES = [
        'php' => 'php',
        'node' => 'nodejs',
        'mysql' => 'mysql',
        'mariadb' => 'mariadb',
        'postgres' => 'postgresql',
        'postgresql' => 'postgresql',
        'redis' => 'redis',
        'valkey' => 'valkey',
        'memcached' => 'memcached',
        'mongo' => 'mongodb',
        'mongodb' => 'mongodb',
        'elasticsearch' => 'elasticsearch',
        'opensearch' => 'opensearch',
        'rabbitmq' => 'rabbitmq',
        'nginx' => 'nginx',
        'httpd' => 'apache-http-server',
        'alpine' => 'alpine-linux',
        'debian' => 'debian',
        'ubuntu' => 'ubuntu',
        'python' => 'python',
        'ruby' => 'ruby',
        'golang' => 'go',
        'bun' => 'bun',
    ];

    /** @var array<string, list<array<string, mixed>>|null> */
    protected array $cycles = [];

    public function __construct(protected DockerScanner $docker) {}

    public function key(): string
    {
        return 'eol';
    }

    public function applies(AuditContext $context): bool
    {
        return true;
    }

    public function scan(AuditContext $context): array
    {
        $findings = [];

        foreach ($this->subjects($context) as [$label, $product, $version]) {
            $finding = $this->check($label, $product, $version);

            if ($finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * @return list<array{string, string, string}> label, endoflife.date product, version
     */
    protected function subjects(AuditContext $context): array
    {
        $subjects = [['php', 'php', PHP_VERSION]];

        // For another directory the Laravel it is locked to counts, not the
        // one running this command; without a lockfile there is none to judge.
        $laravel = $context->external ? $this->lockedLaravel($context) : app()->version();

        if ($laravel !== null) {
            $subjects[] = ['laravel', 'laravel', $laravel];
        }

        if (File::isFile($context->path('package.json'))) {
            $node = $context->run(['node', '--version']);

            if ($node->successful()) {
                $subjects[] = ['node', 'nodejs', ltrim(trim($node->output()), 'v')];
            }
        }

        // The database connection belongs to the app running the command.
        if (! $context->external && $database = $this->database($context)) {
            $subjects[] = $database;
        }

        foreach ($this->docker->images($context) as $image) {
            if ($subject = $this->image($image)) {
                $subjects[] = $subject;
            }
        }

        return $subjects;
    }

    protected function lockedLaravel(AuditContext $context): ?string
    {
        if (! File::isFile($context->path('composer.lock'))) {
            return null;
        }

        $lock = json_decode(File::get($context->path('composer.lock')), true);

        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $package) {
                if (in_array($package['name'] ?? null, ['laravel/framework', 'illuminate/support'], true) && isset($package['version'])) {
                    return ltrim((string) $package['version'], 'v');
                }
            }
        }

        return null;
    }

    /**
     * The server behind the default connection. This is the server the
     * command can reach from here, which is not necessarily production.
     *
     * @return array{string, string, string}|null
     */
    protected function database(AuditContext $context): ?array
    {
        $connection = config('database.default');
        $driver = is_string($connection) ? config("database.connections.{$connection}.driver") : null;

        $product = match ($driver) {
            'mysql' => 'mysql',
            'mariadb' => 'mariadb',
            'pgsql' => 'postgresql',
            'sqlsrv' => 'mssqlserver',
            default => null, // sqlite is a library without release cycles worth checking
        };

        if ($product === null) {
            return null;
        }

        try {
            $version = DB::connection($connection)->getServerVersion();
        } catch (\Throwable $e) {
            $context->note("eol: could not ask the [{$connection}] database for its version, so it was not checked: ".strtok($e->getMessage(), "\n"));

            return null;
        }

        // The mysql driver also talks to MariaDB, which reports e.g. 5.5.5-10.11.6-MariaDB.
        if (stripos($version, 'mariadb') !== false) {
            $product = 'mariadb';
            $version = (string) preg_replace('/^5\.5\.5-/', '', $version);
        }

        return [$product === 'postgresql' ? 'postgres' : $product, $product, $version];
    }

    /**
     * registry.example.com/vendor/php:8.3-fpm => [php:8.3-fpm, php, 8.3]
     *
     * @return array{string, string, string}|null
     */
    protected function image(string $image): ?array
    {
        $reference = (string) strtok($image, '@');
        $name = basename($reference);
        $tag = '';

        if (str_contains($name, ':')) {
            [$name, $tag] = explode(':', $name, 2);
        }

        $product = self::IMAGES[strtolower($name)] ?? null;

        // Tags like "latest" or "lts-alpine" name no release that could be looked up.
        if ($product === null || preg_match('/^v?(\d+(?:\.\d+)*)/', $tag, $match) !== 1) {
            return null;
        }

        return [$image, $product, $match[1]];
    }

    protected function check(string $label, string $product, string $version): ?Finding
    {
        $cycles = $this->cycles($product);

        if ($cycles === null) {
            return null;
        }

        $cycle = $this->cycle($cycles, $version);

        // "8" does not say which 8.x; an unknown release cannot be judged either.
        if ($cycle === null) {
            return null;
        }

        $eol = $cycle['eol'] ?? false;
        $today = Carbon::today();
        $warnDays = max(0, (int) config('partysan.audit.eol.warn_days', 90));

        if ($eol === true) {
            $title = 'End of life: no more security fixes';
            $severity = Severity::High;
        } elseif (is_string($eol) && ($date = rescue(fn () => Carbon::parse($eol)->startOfDay(), null, false))) {
            if ($date->lessThanOrEqualTo($today)) {
                $title = "End of life since {$date->toDateString()}: no more security fixes";
                $severity = Severity::High;
            } elseif ($today->diffInDays($date) <= $warnDays) {
                $title = sprintf('End of life on %s (in %d days)', $date->toDateString(), $today->diffInDays($date));
                $severity = Severity::Low;
            } else {
                return null;
            }
        } else {
            return null;
        }

        return new Finding(
            source: 'eol',
            package: $label,
            id: "EOL-{$product}-{$cycle['cycle']}",
            severity: $severity,
            title: $title,
            version: $version,
            fixedIn: $this->supportedCycle($cycles, $today),
            url: "https://endoflife.date/{$product}",
        );
    }

    /**
     * @return list<array<string, mixed>>|null null when endoflife.date does not track the product
     */
    protected function cycles(string $product): ?array
    {
        if (array_key_exists($product, $this->cycles)) {
            return $this->cycles[$product];
        }

        $url = rtrim((string) config('partysan.audit.eol.url', 'https://endoflife.date/api'), '/')."/{$product}.json";

        try {
            $response = Http::timeout(15)->acceptJson()->get($url);
        } catch (\Throwable $e) {
            throw new AuditException("could not reach [{$url}]: {$e->getMessage()}");
        }

        if ($response->notFound()) {
            return $this->cycles[$product] = null;
        }

        $cycles = $response->json();

        if (! $response->successful() || ! is_array($cycles)) {
            throw new AuditException("[{$url}] answered with status {$response->status()} instead of a list of releases.");
        }

        return $this->cycles[$product] = array_values(array_filter($cycles, fn ($cycle) => is_array($cycle) && isset($cycle['cycle'])));
    }

    /**
     * The release cycle a version belongs to: 8.3.14 is in "8.3", 22.11.0 in "22".
     *
     * @param  list<array<string, mixed>>  $cycles
     * @return array<string, mixed>|null
     */
    protected function cycle(array $cycles, string $version): ?array
    {
        $best = null;

        foreach ($cycles as $cycle) {
            $name = (string) $cycle['cycle'];

            if (($version === $name || str_starts_with($version, $name.'.') || str_starts_with($version, $name.'-'))
                && ($best === null || strlen($name) > strlen((string) $best['cycle']))) {
                $best = $cycle;
            }
        }

        return $best;
    }

    /**
     * The newest release that still gets fixes, preferring a long-term-support one.
     *
     * @param  list<array<string, mixed>>  $cycles  newest first
     */
    protected function supportedCycle(array $cycles, Carbon $today): ?string
    {
        $supported = array_values(array_filter($cycles, function (array $cycle) use ($today) {
            $eol = $cycle['eol'] ?? false;

            return $eol === false || (is_string($eol) && $eol > $today->toDateString());
        }));

        foreach ($supported as $cycle) {
            $lts = $cycle['lts'] ?? false;

            if ($lts === true || (is_string($lts) && $lts <= $today->toDateString())) {
                return (string) $cycle['cycle'];
            }
        }

        return isset($supported[0]) ? (string) $supported[0]['cycle'] : null;
    }
}
