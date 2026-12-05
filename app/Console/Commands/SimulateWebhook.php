<?php

namespace App\Console\Commands;

use App\Models\CustomDomain;
use App\Services\Cnamio;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Sends a signed Cnamio webhook to the running app, to try the endpoint locally (the sandbox sends none). */
class SimulateWebhook extends Command
{
    protected $signature = 'cnamio:simulate-webhook {domain} {--type=domain.added} {--url=http://127.0.0.1:8000}';

    protected $description = 'Send a locally signed Cnamio webhook to the running app';

    public function handle(Cnamio $cnamio): int
    {
        $secret = $cnamio->webhookSecret();
        if (! $secret) {
            $this->error('Set CNAMIO_WEBHOOK_SECRET.');

            return self::FAILURE;
        }
        $domain = $this->argument('domain');
        $type = $this->option('type');
        $row = CustomDomain::where('domain', $domain)->first();
        $body = json_encode([
            'id' => (string) Str::uuid(), 'type' => $type, 'job_id' => $row?->job_id, 'user_id' => $row?->customer_id ?? 'cust_demo',
            'domain' => $domain, 'provider' => 'sandbox', 'setup_type' => 'manual',
            'propagation_status' => $type === 'domain.added' ? 'success' : 'timeout',
            'data' => ['records_propagated' => [], 'records_non_propagated' => []],
        ]);
        $timestamp = (string) time();
        $response = Http::withHeaders([
            'Cnamio-Timestamp' => $timestamp,
            'Cnamio-Signature' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, $secret),
            'Cnamio-Event-Id' => (string) Str::uuid(),
        ])->withBody($body, 'application/json')->post(rtrim($this->option('url'), '/').'/webhooks/cnamio');
        $this->line($response->status().' '.$response->body());

        return self::SUCCESS;
    }
}
