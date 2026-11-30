<?php

namespace Blemli\Partysan\Audit\Scanners;

use Blemli\Partysan\Audit\AuditContext;
use Blemli\Partysan\Audit\AuditException;
use Blemli\Partysan\Audit\AuditFixer;
use Blemli\Partysan\Audit\AuditScanner;
use Blemli\Partysan\Audit\Finding;
use Blemli\Partysan\Audit\Severity;
use Illuminate\Support\Facades\File;

/**
 * JavaScript dependencies, via the audit command of whichever package manager
 * owns the lockfile: npm, pnpm, yarn (classic and berry) or bun.
 */
class NodeScanner implements AuditFixer, AuditScanner
{
    /** @var array<string, string> lockfile => package manager */
    public const LOCKFILES = [
        'package-lock.json' => 'npm',
        'npm-shrinkwrap.json' => 'npm',
        'pnpm-lock.yaml' => 'pnpm',
        'yarn.lock' => 'yarn',
        'bun.lock' => 'bun',
        'bun.lockb' => 'bun',
    ];

    public function key(): string
    {
        return 'npm';
    }

    public function applies(AuditContext $context): bool
    {
        return File::isFile($context->path('package.json'));
    }

    public function scan(AuditContext $context): array
    {
        $lockfile = $this->lockfile($context);

        if ($lockfile === null) {
            $context->note('npm: package.json has no lockfile ('.implode(', ', array_keys(self::LOCKFILES)).'), so there are no resolved versions to audit. Install the dependencies first.');

            return [];
        }

        return match (self::LOCKFILES[$lockfile]) {
            'npm' => $this->npm($context, $lockfile),
            'pnpm' => $this->pnpm($context),
            'yarn' => $this->yarn($context),
            'bun' => $this->bun($context),
        };
    }

    /**
     * Update the affected packages within the ranges of package.json, with
     * the package manager that owns the lockfile.
     */
    public function fix(AuditContext $context, array $findings): array
    {
        $lockfile = $this->lockfile($context);

        if ($lockfile === null) {
            throw new AuditException('there is no lockfile to update.');
        }

        $packages = array_values(array_unique(array_map(fn (Finding $finding) => $finding->package, $findings)));
        $manager = self::LOCKFILES[$lockfile];

        if ($manager === 'yarn') {
            $version = $context->run(['yarn', '--version']);

            if (! $version->successful()) {
                throw new AuditException($context->describeFailure(['yarn', '--version'], $version));
            }

            $manager = str_starts_with(trim($version->output()), '1.') ? 'yarn' : 'yarn-berry';
        }

        // In someone else's directory, do not run its install scripts.
        $command = match ($manager) {
            'npm' => ['npm', 'update', ...$packages, ...($context->external ? ['--ignore-scripts'] : [])],
            'pnpm' => ['pnpm', 'update', ...$packages, ...($context->external ? ['--ignore-scripts'] : [])],
            'yarn' => ['yarn', 'upgrade', ...$packages, ...($context->external ? ['--ignore-scripts'] : [])],
            'yarn-berry' => ['yarn', 'up', '--recursive', ...$packages, ...($context->external ? ['--mode=skip-build'] : [])],
            'bun' => ['bun', 'update', ...$packages, ...($context->external ? ['--ignore-scripts'] : [])],
        };

        $result = $context->run($command);

        if (! $result->successful()) {
            throw new AuditException($context->describeFailure($command, $result));
        }

        return $command;
    }

    protected function lockfile(AuditContext $context): ?string
    {
        foreach (array_keys(self::LOCKFILES) as $file) {
            if (File::isFile($context->path($file))) {
                return $file;
            }
        }

        return null;
    }

    /** @return list<Finding> */
    protected function npm(AuditContext $context, string $lockfile): array
    {
        $report = $context->json(array_merge(['npm', 'audit', '--json'], $context->withoutDev ? ['--omit=dev'] : []));

        $this->throwOnError($report, 'npm audit');

        $lock = json_decode(File::get($context->path($lockfile)), true);
        $locked = is_array($lock) ? (array) ($lock['packages'] ?? []) : [];
        $findings = [];

        foreach ((array) ($report['vulnerabilities'] ?? []) as $name => $vulnerability) {
            if (! is_array($vulnerability)) {
                continue;
            }

            $versions = [];

            foreach ((array) ($vulnerability['nodes'] ?? []) as $node) {
                if (isset($locked[$node]['version'])) {
                    $versions[] = (string) $locked[$node]['version'];
                }
            }

            $fix = $vulnerability['fixAvailable'] ?? null;
            $fixedIn = is_array($fix) && isset($fix['version'])
                ? (($fix['name'] ?? $name) === $name ? (string) $fix['version'] : "via {$fix['name']}@{$fix['version']}")
                : null;

            // Strings in "via" only say which other package drags this one in;
            // the advisory itself is listed under that package.
            foreach ((array) ($vulnerability['via'] ?? []) as $advisory) {
                if (! is_array($advisory)) {
                    continue;
                }

                $url = is_string($advisory['url'] ?? null) ? $advisory['url'] : null;

                $findings[] = new Finding(
                    source: 'npm',
                    package: (string) ($advisory['name'] ?? $name),
                    id: $url ? basename($url) : (string) ($advisory['source'] ?? 'unknown'),
                    severity: Severity::parse($advisory['severity'] ?? null),
                    title: (string) ($advisory['title'] ?? ''),
                    version: $versions === [] ? null : implode(', ', array_unique($versions)),
                    fixedIn: $fixedIn,
                    url: $url,
                );
            }
        }

        return $findings;
    }

    /** @return list<Finding> */
    protected function pnpm(AuditContext $context): array
    {
        $report = $context->json(array_merge(['pnpm', 'audit', '--json'], $context->withoutDev ? ['--prod'] : []));

        $this->throwOnError($report, 'pnpm audit');

        return array_values(array_map(
            fn ($advisory) => $this->advisory('pnpm', (array) $advisory),
            (array) ($report['advisories'] ?? []),
        ));
    }

    /** @return list<Finding> */
    protected function yarn(AuditContext $context): array
    {
        $version = $context->run(['yarn', '--version']);

        if (! $version->successful()) {
            throw new AuditException($context->describeFailure(['yarn', '--version'], $version));
        }

        $classic = str_starts_with(trim($version->output()), '1.');

        $command = $classic
            ? array_merge(['yarn', 'audit', '--json'], $context->withoutDev ? ['--groups', 'dependencies'] : [])
            : array_merge(['yarn', 'npm', 'audit', '--all', '--recursive', '--json'], $context->withoutDev ? ['--environment', 'production'] : []);

        $result = $context->run($command);
        $findings = [];
        $parsed = 0;

        // Both yarn generations print one JSON document per line.
        foreach (preg_split('/\R/', trim($result->output())) ?: [] as $line) {
            $entry = json_decode($line, true);

            if (! is_array($entry)) {
                continue;
            }

            $parsed++;

            if ($classic && ($entry['type'] ?? null) === 'auditAdvisory') {
                $findings[] = $this->advisory('yarn', (array) ($entry['data']['advisory'] ?? []));
            }

            if ($classic && ($entry['type'] ?? null) === 'error') {
                throw new AuditException('`yarn audit` failed: '.(is_string($entry['data'] ?? null) ? $entry['data'] : 'unknown error'));
            }

            if (! $classic && isset($entry['value'], $entry['children']) && is_array($entry['children'])) {
                $children = $entry['children'];
                $url = is_string($children['URL'] ?? null) ? $children['URL'] : null;

                $findings[] = new Finding(
                    source: 'yarn',
                    package: (string) $entry['value'],
                    id: $url ? basename($url) : (string) ($children['ID'] ?? 'unknown'),
                    severity: Severity::parse($children['Severity'] ?? null),
                    title: (string) ($children['Issue'] ?? ''),
                    version: isset($children['Tree Versions']) ? implode(', ', (array) $children['Tree Versions']) : null,
                    url: $url,
                );
            }
        }

        // A clean berry project prints nothing at all and exits 0.
        if ($parsed === 0 && ! ($result->successful() && ! $classic)) {
            throw new AuditException($context->describeFailure($command, $result));
        }

        return $this->unique($findings);
    }

    /** @return list<Finding> */
    protected function bun(AuditContext $context): array
    {
        $report = $context->json(array_merge(['bun', 'audit', '--json'], $context->withoutDev ? ['--prod'] : []));
        $findings = [];

        foreach ($report as $package => $advisories) {
            foreach (is_array($advisories) ? $advisories : [] as $advisory) {
                if (is_array($advisory)) {
                    $findings[] = $this->advisory('bun', $advisory + ['module_name' => $package]);
                }
            }
        }

        return $findings;
    }

    /**
     * The advisory shape of the npm registry's audit endpoints, shared by
     * pnpm, yarn classic and bun.
     *
     * @param  array<array-key, mixed>  $advisory
     */
    protected function advisory(string $source, array $advisory): Finding
    {
        $url = is_string($advisory['url'] ?? null) ? $advisory['url'] : null;
        $cves = array_values(array_filter((array) ($advisory['cves'] ?? []), 'is_string'));
        $versions = array_filter(array_map(fn ($finding) => is_array($finding) ? ($finding['version'] ?? null) : null, (array) ($advisory['findings'] ?? [])));
        $patched = $advisory['patched_versions'] ?? null;

        return new Finding(
            source: $source,
            package: (string) ($advisory['module_name'] ?? $advisory['name'] ?? 'unknown'),
            id: $cves[0] ?? (string) (($advisory['github_advisory_id'] ?? null) ?: ($url ? basename($url) : ($advisory['id'] ?? 'unknown'))),
            severity: Severity::parse($advisory['severity'] ?? null),
            title: (string) ($advisory['title'] ?? ''),
            version: $versions === [] ? null : implode(', ', array_unique($versions)),
            fixedIn: is_string($patched) && $patched !== '' && $patched !== '<0.0.0' ? $patched : null,
            url: $url,
        );
    }

    /**
     * @param  array<array-key, mixed>  $report
     */
    protected function throwOnError(array $report, string $tool): void
    {
        if (! isset($report['error'])) {
            return;
        }

        $error = $report['error'];
        $message = is_array($error) ? ($error['summary'] ?? $error['message'] ?? $error['code'] ?? 'unknown error') : $error;

        throw new AuditException("`{$tool}` failed: ".trim((string) $message));
    }

    /**
     * @param  list<Finding>  $findings
     * @return list<Finding>
     */
    protected function unique(array $findings): array
    {
        $unique = [];

        foreach ($findings as $finding) {
            $unique[$finding->package.'|'.$finding->id] ??= $finding;
        }

        return array_values($unique);
    }
}
