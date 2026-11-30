<?php

namespace Blemli\Partysan\Commands;

use Blemli\Partysan\Audit\AuditContext;
use Blemli\Partysan\Audit\AuditException;
use Blemli\Partysan\Audit\AuditScanner;
use Blemli\Partysan\Audit\Finding;
use Blemli\Partysan\Audit\IgnoreList;
use Blemli\Partysan\Audit\Severity;
use Blemli\Partysan\Partysan;
use Illuminate\Console\Command;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Str;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'audit')]
class AuditCommand extends Command
{
    protected $signature = 'audit
                            {--path= : Directory to audit instead of this app, e.g. a package checkout}
                            {--only= : Comma-separated scanners to run (composer, npm, docker, eol)}
                            {--without= : Comma-separated scanners to skip}
                            {--severity= : Lowest severity to report and fail on: low, medium, high or critical}
                            {--critical : Only report critical vulnerabilities (same as --severity=critical)}
                            {--no-dev : Leave out development dependencies}
                            {--ignore= : Comma-separated finding ids (e.g. a CVE) to ignore for a week, then audit}
                            {--json : Print the result as JSON}';

    protected $description = 'Audit composer packages, node packages and docker images for known vulnerabilities (CVEs), and runtimes for their end of life';

    public function handle(Partysan $partysan): int
    {
        $minimum = $this->minimumSeverity();
        $scanners = $this->selectScanners($partysan->auditScanners());

        if ($minimum === false || $scanners === null) {
            return self::FAILURE;
        }

        $json = (bool) $this->option('json');
        $path = $this->auditPath();

        if ($path === null) {
            return self::FAILURE;
        }

        try {
            $ignored = $this->ignoreList($path, $json);
        } catch (AuditException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $context = new AuditContext(
            basePath: $path,
            withoutDev: (bool) $this->option('no-dev'),
            timeout: max(1, (int) config('partysan.audit.timeout', 600)),
            external: $path !== (realpath(base_path()) ?: base_path()),
        );

        $findings = [];
        $ran = [];

        foreach ($scanners as $scanner) {
            if (! $scanner->applies($context)) {
                continue;
            }

            $ran[] = $scanner->key();

            $scan = function () use ($scanner, $context, &$findings): bool {
                $failures = count($context->failures());

                try {
                    $findings = array_merge($findings, $scanner->scan($context));
                } catch (AuditException $e) {
                    $context->fail("{$scanner->key()}: {$e->getMessage()}");
                } catch (ProcessTimedOutException) {
                    $context->fail("{$scanner->key()}: timed out after {$context->timeout} seconds (see partysan.audit.timeout).");
                }

                return count($context->failures()) === $failures;
            };

            $json ? $scan() : $this->components->task("Auditing {$scanner->key()}", $scan);
        }

        $skipped = [];

        foreach ($findings as $index => $finding) {
            if ($until = $ignored->until($finding)) {
                $skipped[$finding->id] = $until;
                unset($findings[$index]);
            }
        }

        $reported = array_values(array_filter($findings, fn (Finding $finding) => $minimum === null || $finding->severity->atLeast($minimum)));
        $hidden = count($findings) - count($reported);

        usort($reported, fn (Finding $a, Finding $b) => [$a->source, $b->severity->rank(), $a->package, $a->id] <=> [$b->source, $a->severity->rank(), $b->package, $b->id]);

        $failed = $reported !== [] || $context->failures() !== [];

        if ($json) {
            $this->line((string) json_encode([
                'scanners' => $ran,
                'findings' => array_map(fn (Finding $finding) => $finding->toArray(), $reported),
                'summary' => $this->counts($reported),
                'hidden' => $hidden,
                'ignored' => $skipped,
                'notes' => $context->notes(),
                'errors' => $context->failures(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->render($reported);

        if ($skipped !== []) {
            $this->components->warn('Ignored: '.implode(', ', array_map(fn (string $id, string $until) => "{$id} (until {$until})", array_keys($skipped), $skipped)).'.');
        }

        foreach ($context->notes() as $note) {
            $this->components->warn($note);
        }

        foreach ($context->failures() as $failure) {
            $this->components->error($failure);
        }

        if ($ran === []) {
            $this->components->warn('Nothing to audit: no selected scanner applies to this project.');

            return self::SUCCESS;
        }

        $below = $hidden > 0 ? " {$hidden} below [{$minimum?->value}] not shown." : '';

        if ($reported !== []) {
            $this->components->error(sprintf('Found %d %s (%s).%s', count($reported), Str::plural('issue', count($reported)), $this->describe($reported), $below));
        } elseif ($context->failures() === []) {
            $this->components->info(($minimum === null ? 'No known vulnerabilities or end-of-life runtimes found.' : "No issues of severity [{$minimum->value}] or higher found.").$below);
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * null means "everything", false an invalid option.
     */
    protected function minimumSeverity(): Severity|false|null
    {
        if ($this->option('critical')) {
            return Severity::Critical;
        }

        $value = $this->option('severity') ?: config('partysan.audit.severity');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $severity = Severity::parse($value);

        if ($severity === Severity::Unknown) {
            $this->components->error("Invalid severity [{$value}]. Use low, medium, high or critical.");

            return false;
        }

        return $severity;
    }

    /**
     * The directory to audit: this app, or what --path names (relative to
     * the current working directory, ~ allowed).
     */
    protected function auditPath(): ?string
    {
        $option = $this->option('path');

        if (! is_string($option) || trim($option) === '') {
            return realpath(base_path()) ?: base_path();
        }

        $home = getenv('HOME') ?: getenv('USERPROFILE');
        $expanded = $home && ($option === '~' || str_starts_with($option, '~/')) ? $home.substr($option, 1) : $option;
        $path = realpath($expanded);

        if ($path === false || ! is_dir($path)) {
            $this->components->error("The path [{$option}] is not a directory.");

            return null;
        }

        return $path;
    }

    /**
     * Load the ignore list, after adding what --ignore names.
     */
    protected function ignoreList(string $path, bool $quiet): IgnoreList
    {
        $file = (string) config('partysan.audit.ignore.file', '.audit-ignore.json');
        $list = new IgnoreList($path.DIRECTORY_SEPARATOR.$file);

        if ($ids = $this->keys('ignore')) {
            $until = $list->add($ids, (int) config('partysan.audit.ignore.days', 7));

            if (! $quiet) {
                $this->components->info('Ignoring '.implode(', ', $ids)." until {$until} (recorded in {$file}).");
            }
        }

        return $list;
    }

    /**
     * @param  list<AuditScanner>  $scanners
     * @return list<AuditScanner>|null
     */
    protected function selectScanners(array $scanners): ?array
    {
        $known = array_map(fn (AuditScanner $scanner) => $scanner->key(), $scanners);
        $only = $this->keys('only');
        $without = $this->keys('without');

        if ($unknown = array_diff([...$only, ...$without], $known)) {
            $this->components->error('Unknown scanner ['.implode(', ', $unknown).']. Available: '.implode(', ', $known).'.');

            return null;
        }

        return array_values(array_filter(
            $scanners,
            fn (AuditScanner $scanner) => ($only === [] || in_array($scanner->key(), $only, true)) && ! in_array($scanner->key(), $without, true),
        ));
    }

    /** @return list<string> */
    protected function keys(string $option): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $this->option($option)))));
    }

    /**
     * One table per audited thing, worst first.
     *
     * @param  list<Finding>  $findings
     */
    protected function render(array $findings): void
    {
        $groups = [];

        foreach ($findings as $finding) {
            $groups[$finding->source][] = $finding;
        }

        foreach ($groups as $source => $group) {
            $this->newLine();
            $this->line("  <options=bold>{$source}</> <fg=gray>(".$this->describe($group).')</>');

            $this->table(
                ['Severity', 'Package', 'Version', 'ID', 'Title', 'Fixed in'],
                array_map(fn (Finding $finding) => [
                    "<fg={$finding->severity->color()}>{$finding->severity->value}</>",
                    $finding->package,
                    $finding->version ?? '',
                    $finding->id,
                    Str::limit($finding->title, 60),
                    $finding->fixedIn ?? '',
                ], $group),
            );

            if ($this->output->isVerbose()) {
                foreach ($group as $finding) {
                    if ($finding->url) {
                        $this->line("  <fg=gray>{$finding->id}</> {$finding->url}");
                    }
                }
            }
        }

        if ($groups !== []) {
            $this->newLine();
        }
    }

    /**
     * @param  list<Finding>  $findings
     * @return array<string, int>
     */
    protected function counts(array $findings): array
    {
        $counts = ['critical' => 0, 'high' => 0, 'medium' => 0, 'low' => 0, 'unknown' => 0];

        foreach ($findings as $finding) {
            $counts[$finding->severity->value]++;
        }

        return $counts;
    }

    /**
     * @param  list<Finding>  $findings
     */
    protected function describe(array $findings): string
    {
        $parts = [];

        foreach (array_filter($this->counts($findings)) as $severity => $count) {
            $parts[] = "{$count} {$severity}";
        }

        return implode(', ', $parts);
    }
}
