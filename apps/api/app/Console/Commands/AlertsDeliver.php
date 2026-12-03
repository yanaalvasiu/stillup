<?php

namespace App\Console\Commands;

use App\Monitoring\AlertDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Drains the alert outbox. Scheduled every second in the background; see routes/console.php. */
class AlertsDeliver extends Command
{
    protected $signature = 'alerts:deliver';

    protected $description = 'Send due alert deliveries from the outbox';

    public function handle(AlertDispatcher $dispatcher): int
    {
        $dispatcher->run(CarbonImmutable::now());

        return self::SUCCESS;
    }
}
