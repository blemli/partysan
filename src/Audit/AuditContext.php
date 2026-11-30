<?php

namespace Blemli\Partysan\Audit;

use Illuminate\Contracts\Process\InvokedProcess as InvokedProcessContract;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;

class AuditContext
{
    /** @var list<string> */
    protected array $notes = [];

    /** @var list<string> */
    protected array $failures = [];

    /** @var (\Closure(int, int, string): void)|null */
    public ?\Closure $onProgress = null;

    public function __construct(
        public readonly string $basePath,
        public readonly bool $withoutDev = false,
        public readonly int $timeout = 600,
        /** True when auditing another directory (--path) than the app running the command. */
        public readonly bool $external = false,
    ) {}

    public function path(string $relative = ''): string
    {
        return $relative === '' ? $this->basePath : $this->basePath.DIRECTORY_SEPARATOR.ltrim($relative, '/\\');
    }

    /**
     * Run a tool in the project root.
     *
     * @param  list<string>  $command
     */
    public function run(array $command): ProcessResult
    {
        return Process::path($this->basePath)->timeout($this->timeout)->run($command);
    }

    /**
     * Run several tools side by side, at most $limit at a time. A tool that
     * runs into the timeout yields an AuditException instead of a result, so
     * one stuck process does not cost the results of the others.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, list<string>>  $commands
     * @param  (callable(list<TKey> $finished, list<TKey> $running): void)|null  $tick  called on every change and about ten times a second in between
     * @return array<TKey, ProcessResult|AuditException>
     */
    public function concurrently(array $commands, int $limit = 4, ?callable $tick = null): array
    {
        $limit = max(1, $limit);
        $queue = $commands;
        $running = [];
        $results = [];

        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < $limit) {
                $key = array_key_first($queue);
                $running[$key] = $this->start($queue[$key]);
                unset($queue[$key]);
            }

            foreach ($running as $key => $process) {
                try {
                    if ($process->running()) {
                        if ($process instanceof InvokedProcess) {
                            $process->ensureNotTimedOut();
                        }

                        continue;
                    }

                    $results[$key] = $process->wait();
                } catch (ProcessTimedOutException) {
                    $results[$key] = new AuditException("timed out after {$this->timeout} seconds (see partysan.audit.timeout).");
                }

                unset($running[$key]);
            }

            if ($tick) {
                $tick(array_keys($results), array_keys($running));
            }

            if ($running !== [] && count($running) >= min($limit, count($running) + count($queue))) {
                usleep(100_000);
            }
        }

        return $results;
    }

    /**
     * @param  list<string>  $command
     */
    protected function start(array $command): InvokedProcessContract
    {
        return Process::path($this->basePath)->timeout($this->timeout)->start($command);
    }

    /**
     * Tell whoever is watching how far a slow scan is.
     */
    public function progress(int $done, int $total, string $detail = ''): void
    {
        if ($this->onProgress) {
            ($this->onProgress)($done, $total, $detail);
        }
    }

    /**
     * Run a tool and decode the JSON document it prints. Audit tools exit
     * non-zero when they find something, so the exit code says nothing; only
     * output that is not JSON counts as a failure.
     *
     * @param  list<string>  $command
     * @return array<array-key, mixed>
     */
    public function json(array $command): array
    {
        $result = $this->run($command);
        $decoded = self::decode($result->output());

        if ($decoded === null) {
            throw new AuditException($this->describeFailure($command, $result));
        }

        return $decoded;
    }

    /**
     * Whether a tool is installed, judged by a harmless invocation.
     *
     * @param  list<string>  $command
     */
    public function available(array $command): bool
    {
        try {
            return Process::timeout(30)->run($command)->successful();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Decode a JSON document, tolerating warnings printed around it.
     *
     * @return array<array-key, mixed>|null
     */
    public static function decode(string $output): ?array
    {
        $start = strcspn($output, '{[');
        $decoded = json_decode(substr($output, $start), true);

        if (! is_array($decoded)) {
            $end = max((int) strrpos($output, '}'), (int) strrpos($output, ']'));
            $decoded = json_decode(substr($output, $start, $end - $start + 1), true);
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  list<string>  $command
     */
    public function describeFailure(array $command, ProcessResult $result): string
    {
        $output = trim($result->errorOutput()) ?: trim($result->output());
        $output = (string) preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $output);

        if ($result->exitCode() === 127 || preg_match('/not found|not recognized|No such file/i', $output) === 1 && $result->exitCode() !== 0 && strlen($output) < 200) {
            return "[{$command[0]}] is not installed or not on the PATH.";
        }

        // Tools print their progress first and what went wrong last.
        $lines = array_values(array_filter(array_map('trim', explode("\n", $output))));

        return sprintf('`%s` failed%s', implode(' ', $command), $lines === [] ? " with exit code {$result->exitCode()}." : ': '.implode(' ', array_slice($lines, -2)));
    }

    /**
     * Something was skipped on purpose; shown as a warning, does not fail the audit.
     */
    public function note(string $message): void
    {
        $this->notes[] = $message;
    }

    /**
     * Something could not be audited; fails the audit without aborting the scanner.
     */
    public function fail(string $message): void
    {
        $this->failures[] = $message;
    }

    /** @return list<string> */
    public function notes(): array
    {
        return $this->notes;
    }

    /** @return list<string> */
    public function failures(): array
    {
        return $this->failures;
    }
}
