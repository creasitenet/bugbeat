<?php

declare(strict_types=1);

namespace App\Message\Maintenance;

/** Worker tick: delete events/issues older than BUGBEAT_RETENTION_DAYS. */
final class PruneErrorRetentionMessage
{
}
