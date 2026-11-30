<?php

namespace Blemli\Partysan\Commands;

use Blemli\Partysan\Audit\AuditContext;
use Blemli\Partysan\Audit\AuditException;
use Blemli\Partysan\Audit\AuditFixer;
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
                            {--critical : Only critical findings (same as --severity=critical)}
                            {--high : High and critical findings}
                            {--medium : Medium, high and critical findings}
                            {--low : Everything with a known severity}
                            {--fix : Update the composer and node packages behind the reported findings, then audit again}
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

        $found = [];

        foreach ($scanners as $scanner) {
            if ($scanner->applies($context)) {
                $found[$scanner->key()] = $this->scan($scanner, $context, $json);
            }
        }

        $ran = array_keys($found);

        $counts = fn (Finding $finding): bool => $ignored->until($finding) === null
            && ($minimum === null || $finding->severity->atLeast($minimum));

        $fixed = [];

        if ($this->option('fix')) {
            foreach ($scanners as $scanner) {
                $targets = array_values(array_filter($found[$scanner->key()] ?? [], $counts));

                if (! $scanner instanceof AuditFixer || $targets === []) {
                    continue;
                }

                try {
                    $command = $scanner->fix($context, $targets);
                } catch (AuditException $e) {
                    $context->fail("{$scanner->key()}: could not fix: {$e->getMessage()}");

                    continue;
                }

                if (! $json) {
                    $this->components->twoColumnDetail("Fixing {$scanner->key()}", '<fg=gray>'.Str::limit(implode(' ', $command), 80).'</>');
                }

                $found[$scanner->key()] = $this->scan($scanner, $context, $json);

                $left = array_map(fn (Finding $finding) => "{$finding->package}|{$finding->id}", $found[$scanner->key()]);

                foreach ($targets as $target) {
                    if (! in_array("{$target->package}|{$target->id}", $left, true)) {
                        $fixed[] = $target;
                    }
                }
            }
        }

        $findings = array_merge(...array_values($found));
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
                'fixed' => array_map(fn (Finding $finding) => $finding->toArray(), $fixed),
                'ignored' => $skipped,
                'notes' => $context->notes(),
                'errors' => $context->failures(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $this->render($reported);

        if ($fixed !== []) {
            $this->components->info(sprintf('Fixed %d %s: %s.', count($fixed), Str::plural('issue', count($fixed)), implode(', ', array_unique(array_map(fn (Finding $finding) => "{$finding->package} ({$finding->id})", $fixed)))));
        }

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
     * Run one scanner, turning what goes wrong into a failure of the audit.
     *
     * @return list<Finding>
     */
    protected function scan(AuditScanner $scanner, AuditContext $context, bool $quiet): array
    {
        $failures = count($context->failures());
        $started = microtime(true);
        $findings = [];

        $context->onProgress = $quiet ? null : $this->progressReporter($scanner->key());

        try {
            $findings = $scanner->scan($context);
        } catch (AuditException $e) {
            $context->fail("{$scanner->key()}: {$e->getMessage()}");
        } catch (ProcessTimedOutException) {
            $context->fail("{$scanner->key()}: timed out after {$context->timeout} seconds (see partysan.audit.timeout).");
        }

        $context->progress(1, 1);
        $context->onProgress = null;

        if (! $quiet) {
            $this->components->twoColumnDetail(
                "Auditing {$scanner->key()}",
                sprintf('<fg=gray>%s</> %s', $this->duration(microtime(true) - $started), count($context->failures()) === $failures ? '<fg=green;options=bold>DONE</>' : '<fg=red;options=bold>FAIL</>'),
            );
        }

        return $findings;
    }

    /**
     * A progress bar for scanners that report how far they are: redrawn in
     * place on a terminal, one line per finished step everywhere else.
     *
     * @return \Closure(int, int, string): void
     */
    protected function progressReporter(string $scanner): \Closure
    {
        $bar = null;
        $reported = 0;
        $redrawn = 0.0;

        return function (int $done, int $total, string $detail = '') use ($scanner, &$bar, &$reported, &$redrawn): void {
            if ($done >= $total) {
                $bar?->clear();
                $bar = null;

                return;
            }

            if (! $this->output->isDecorated()) {
                if ($done > $reported) {
                    $this->line("  <fg=gray>{$scanner}: {$done}/{$total} done</>");
                    $reported = $done;
                }

                return;
            }

            if ($bar === null) {
                $bar = $this->output->createProgressBar($total);
                $bar->setFormat("  Auditing {$scanner} [%bar%] %current%/%max% <fg=gray>%elapsed% %message%</>");
                $bar->setMessage('');
                $bar->start();
            }

            // Redraw on progress, and once a second so the clock keeps moving.
            if ($done !== $bar->getProgress() || microtime(true) - $redrawn >= 1) {
                $bar->setMessage(Str::limit($detail, 70));
                $bar->setProgress($done);
                $bar->display();
                $redrawn = microtime(true);
            }
        };
    }

    protected function duration(float $seconds): string
    {
        return match (true) {
            $seconds < 1 => round($seconds * 1000).'ms',
            $seconds < 60 => round($seconds, 1).'s',
            default => sprintf('%dm %02ds', intdiv((int) $seconds, 60), (int) $seconds % 60),
        };
    }

    /**
     * null means "everything", false an invalid option.
     */
    protected function minimumSeverity(): Severity|false|null
    {
        // With several shortcuts the strictest one wins.
        foreach ([Severity::Critical, Severity::High, Severity::Medium, Severity::Low] as $severity) {
            if ($this->option($severity->value)) {
                return $severity;
            }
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
