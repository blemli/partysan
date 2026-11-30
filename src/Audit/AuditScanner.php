<?php

namespace Blemli\Partysan\Audit;

interface AuditScanner
{
    /**
     * Short identifier used with --only and --without.
     */
    public function key(): string;

    /**
     * Whether the project uses the technology this scanner audits.
     */
    public function applies(AuditContext $context): bool;

    /**
     * Report every known vulnerability, whatever its severity; the command filters.
     * Throw an AuditException (or call $context->fail()) when the audit cannot be
     * done, and $context->note() for things that were deliberately skipped.
     *
     * @return list<Finding>
     */
    public function scan(AuditContext $context): array;
}
