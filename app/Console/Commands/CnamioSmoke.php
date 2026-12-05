<?php

namespace App\Console\Commands;

use App\Services\Cnamio;
use Illuminate\Console\Command;

/** Live check against api.cnamio.com: check a domain, connect it and follow its status (sandbox without credentials). */
class CnamioSmoke extends Command
{
    protected $signature = 'cnamio:smoke {domain?}';

    protected $description = 'Check, connect and follow one domain against Cnamio (sandbox without credentials)';

    public function handle(Cnamio $cnamio): int
    {
        $domain = $this->argument('domain') ?: 'smoke-'.time().'.example.com';
        $records = $cnamio->recordsFor('cust_smoke');
        $this->line("mode: {$cnamio->mode()}, domain: {$domain}");

        $check = $cnamio->checkDomain($domain, $records);
        $this->line('check_domain: provider='.$check['provider'].' setupType='.$check['setupType']
            .' connectMethods='.json_encode($check['connectMethods']).' conflicts='.json_encode($check['recordConflicts'] ?? []));

        $job = $cnamio->connect($domain, $records, $cnamio->isSandbox() ? null : 'cust_smoke');
        $this->line("connect: job_id={$job['job_id']} status={$job['status']}");
        foreach ($job['records'] as $record) {
            $this->line("  {$record['type']} {$record['host']} -> {$record['value']}");
        }

        // Cnamio checks propagation by itself (every 10 s at first); follow it for up to a minute.
        for ($i = 0; $i < 7; $i++) {
            $status = $cnamio->status($job['job_id']);
            $this->line("status: {$status['status']} connected=".json_encode($status['connected'])." propagation={$status['propagation_status']}");
            if (in_array($status['status'], ['completed', 'failed'], true)) {
                break;
            }
            sleep(10);
        }

        return self::SUCCESS;
    }
}
