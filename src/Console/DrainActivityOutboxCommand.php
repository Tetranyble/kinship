<?php

namespace Tetranyble\Kinship\Console;

use Illuminate\Console\Command;
use Tetranyble\Kinship\Audit\ActivityOutbox;

final class DrainActivityOutboxCommand extends Command
{
    protected $signature = 'kinship:outbox:drain {--limit=100} {--lease=300}';

    protected $description = 'Deliver pending Kinship activity events with recoverable leases';

    public function handle(ActivityOutbox $outbox): int
    {
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $lease = filter_var($this->option('lease'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($limit === false || $lease === false) {
            $this->error('Positive integer limit and lease required.');

            return self::FAILURE;
        }
        $counts = $outbox->drain($limit, $lease);
        $this->info(json_encode($counts, JSON_THROW_ON_ERROR));

        return $counts['failed'] || $counts['lost_lease'] ? self::FAILURE : self::SUCCESS;
    }
}
