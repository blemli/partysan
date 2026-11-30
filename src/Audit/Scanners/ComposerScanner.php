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
 * PHP dependencies, via `composer audit`.
 */
class ComposerScanner implements AuditFixer, AuditScanner
{
    public function key(): string
    {
        return 'composer';
    }

    public function applies(AuditContext $context): bool
    {
        return File::isFile($context->path('composer.json'));
    }

    public function scan(AuditContext $context): array
    {
        $locked = File::isFile($context->path('composer.lock'));

        // An audit needs neither plugins nor scripts, and both are code from
        // the audited directory, which with --path may be someone else's.
        $command = ['composer', 'audit', '--format=json', '--no-interaction', '--no-plugins', '--no-scripts'];

        if ($locked) {
            $command[] = '--locked';
        }

        if ($context->withoutDev) {
            $command[] = '--no-dev';
        }

        $report = $context->json($command);
        $versions = $locked ? $this->lockedVersions($context->path('composer.lock')) : [];
        $findings = [];

        foreach ((array) ($report['advisories'] ?? []) as $package => $advisories) {
            foreach ((array) $advisories as $advisory) {
                if (! is_array($advisory)) {
                    continue;
                }

                $name = (string) ($advisory['packageName'] ?? $package);
                $id = (string) (($advisory['cve'] ?? null) ?: ($advisory['advisoryId'] ?? 'unknown'));

                $findings[] = new Finding(
                    source: 'composer',
                    package: $name,
                    id: $id,
                    severity: Severity::parse($advisory['severity'] ?? null),
                    title: (string) preg_replace('/^'.preg_quote($id, '/').':\s*/', '', (string) ($advisory['title'] ?? '')),
                    version: $versions[$name] ?? null,
                    url: is_string($advisory['link'] ?? null) ? $advisory['link'] : null,
                );
            }
        }

        return $findings;
    }

    /**
     * Update the affected packages within the constraints of composer.json.
     */
    public function fix(AuditContext $context, array $findings): array
    {
        $packages = array_values(array_unique(array_map(fn (Finding $finding) => $finding->package, $findings)));

        $command = ['composer', 'update', ...$packages, '--with-dependencies', '--no-interaction'];

        // In someone else's directory, do not run its plugins and scripts.
        if ($context->external) {
            array_push($command, '--no-plugins', '--no-scripts');
        }

        $result = $context->run($command);

        if (! $result->successful()) {
            throw new AuditException($context->describeFailure($command, $result));
        }

        return $command;
    }

    /** @return array<string, string> */
    protected function lockedVersions(string $lockFile): array
    {
        $lock = json_decode(File::get($lockFile), true);
        $versions = [];

        foreach (['packages', 'packages-dev'] as $section) {
            foreach ((array) ($lock[$section] ?? []) as $package) {
                if (isset($package['name'], $package['version'])) {
                    $versions[(string) $package['name']] = ltrim((string) $package['version'], 'v');
                }
            }
        }

        return $versions;
    }
}
