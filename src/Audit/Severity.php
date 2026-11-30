<?php

namespace Blemli\Partysan\Audit;

enum Severity: string
{
    case Unknown = 'unknown';
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
    case Critical = 'critical';

    /**
     * Normalise the spellings of the different tools (npm says "moderate",
     * trivy shouts, grype knows "negligible", composer often says nothing).
     */
    public static function parse(mixed $value): self
    {
        return match (is_string($value) ? strtolower(trim($value)) : '') {
            'critical' => self::Critical,
            'high', 'important' => self::High,
            'medium', 'moderate' => self::Medium,
            'low', 'info', 'negligible', 'note' => self::Low,
            default => self::Unknown,
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Unknown => 0,
            self::Low => 1,
            self::Medium => 2,
            self::High => 3,
            self::Critical => 4,
        };
    }

    public function atLeast(self $minimum): bool
    {
        return $this->rank() >= $minimum->rank();
    }

    public function color(): string
    {
        return match ($this) {
            self::Critical => 'red;options=bold',
            self::High => 'red',
            self::Medium => 'yellow',
            self::Low => 'blue',
            self::Unknown => 'gray',
        };
    }
}
