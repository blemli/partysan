<?php

namespace Blemli\Partysan\Audit;

final readonly class Finding
{
    /**
     * @param  string  $source  What was audited, e.g. "composer", "npm" or "docker nginx:1.27"
     * @param  string  $id  CVE when known, otherwise the advisory id of the reporting tool
     */
    public function __construct(
        public string $source,
        public string $package,
        public string $id,
        public Severity $severity,
        public string $title = '',
        public ?string $version = null,
        public ?string $fixedIn = null,
        public ?string $url = null,
    ) {}

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'source' => $this->source,
            'package' => $this->package,
            'version' => $this->version,
            'id' => $this->id,
            'severity' => $this->severity->value,
            'title' => $this->title,
            'fixed_in' => $this->fixedIn,
            'url' => $this->url,
        ];
    }
}
