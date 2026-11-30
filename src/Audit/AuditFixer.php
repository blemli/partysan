<?php

namespace Blemli\Partysan\Audit;

/**
 * A scanner that can also resolve what it found, for `audit --fix`.
 */
interface AuditFixer
{
    /**
     * Update what the given findings are about, and nothing else: the command
     * passes only the findings that survived the severity filter and the
     * ignore list, then scans again to see what is left. Throw an
     * AuditException when the update could not be done.
     *
     * @param  non-empty-list<Finding>  $findings
     * @return list<string> the command that was run, for the log
     */
    public function fix(AuditContext $context, array $findings): array;
}
