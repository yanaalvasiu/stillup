<?php

namespace App\Console\Commands;

use App\Models\Probe;
use Illuminate\Console\Command;

class CreateProbe extends Command
{
    protected $signature = 'probes:create {name} {--region=local}';

    protected $description = 'Create a probe and print its token once';

    public function handle(): int
    {
        [, $token] = Probe::issue($this->argument('name'), $this->option('region'));
        $this->info('Probe created. Token (shown once, store it as PROBE_TOKEN):');
        $this->line($token);

        return self::SUCCESS;
    }
}
