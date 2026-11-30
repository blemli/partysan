<?php

namespace Blemli\Partysan\Audit;

/**
 * Something that should have been audited could not be. The audit command
 * reports the message and fails, so a broken check never looks like a clean one.
 */
class AuditException extends \RuntimeException {}
