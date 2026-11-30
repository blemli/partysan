<?php

namespace Blemli\Partysan\Audit;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;

/**
 * Finding ids that are accepted for now, each with the day the acceptance
 * runs out. Kept in a file in the project so the team and CI share it and
 * the decision shows up in version control.
 */
class IgnoreList
{
    /** @var array<string, string> id => first day (Y-m-d) the finding counts again */
    protected array $entries = [];

    public function __construct(protected string $file)
    {
        if (! File::isFile($file)) {
            return;
        }

        $entries = json_decode(File::get($file), true);

        if (! is_array($entries)) {
            throw new AuditException("The ignore list [{$file}] is not valid JSON.");
        }

        foreach ($entries as $id => $until) {
            if (is_string($id) && is_string($until) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until) === 1) {
                $this->entries[$id] = $until;
            }
        }
    }

    /**
     * Ignore the ids for the given number of days from today, drop what has
     * expired and write the file.
     *
     * @param  list<string>  $ids
     */
    public function add(array $ids, int $days): string
    {
        $until = Carbon::today()->addDays(max(1, $days))->toDateString();

        foreach ($ids as $id) {
            foreach (array_keys($this->entries) as $existing) {
                if (strcasecmp($existing, $id) === 0) {
                    unset($this->entries[$existing]);
                }
            }

            $this->entries[$id] = $until;
        }

        $this->entries = $this->active();
        ksort($this->entries);

        File::put($this->file, json_encode($this->entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $until;
    }

    /**
     * @return array<string, string>
     */
    public function active(): array
    {
        $today = Carbon::today()->toDateString();

        return array_filter($this->entries, fn (string $until) => $until > $today);
    }

    /**
     * The day the finding counts again, or null when it is not ignored.
     */
    public function until(Finding $finding): ?string
    {
        foreach ($this->active() as $id => $until) {
            if (strcasecmp($id, $finding->id) === 0) {
                return $until;
            }
        }

        return null;
    }
}
