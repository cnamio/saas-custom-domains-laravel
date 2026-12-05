<?php

namespace App\Http\Controllers;

use App\Models\CustomDomain;
use App\Models\ProcessedEvent;
use App\Services\Cnamio;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /webhooks/cnamio: verify the signature over the raw body, then apply the event. domain.added means every record
 * is live. Answer 2xx only after storing the result: anything else is retried by Cnamio.
 */
class CnamioWebhookController extends Controller
{
    public function __invoke(Request $request, Cnamio $cnamio): JsonResponse
    {
        $secret = $cnamio->webhookSecret();
        if (! $secret) {
            return response()->json(['error' => 'webhook_secret_missing'], 503);
        }
        $raw = $request->getContent(); // the raw body: the signature covers these exact bytes
        if (! Cnamio::verifyWebhook($raw, $request->header('Cnamio-Timestamp'), $request->header('Cnamio-Signature'), $secret)) {
            return response()->json(['error' => 'bad_signature'], 401);
        }
        $event = json_decode($raw, true);
        if (! is_array($event)) {
            return response()->json(['error' => 'invalid_json'], 400);
        }
        $eventId = isset($event['id']) && is_string($event['id']) && $event['id'] !== '' ? $event['id'] : null;
        if ($eventId !== null && ProcessedEvent::where('event_id', $eventId)->exists()) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        DB::transaction(function () use ($event, $eventId) {
            $this->apply($event);
            if ($eventId !== null) {
                ProcessedEvent::firstOrCreate(['event_id' => $eventId]);
            }
        });

        return response()->json(['received' => true]);
    }

    private function apply(array $event): void
    {
        // Match by job id first; otherwise the domain must belong to the customer the event names (user_id).
        $row = ! empty($event['job_id']) ? CustomDomain::where('job_id', $event['job_id'])->first() : null;
        if (! $row && ! empty($event['domain']) && ! empty($event['user_id'])) {
            $row = CustomDomain::where('domain', $event['domain'])->where('customer_id', $event['user_id'])->first();
        }
        if (! $row) {
            return; // an unknown domain still gets a 200, so it is not retried
        }
        match ($event['type'] ?? null) {
            'domain.added' => $row->fill(['status' => 'active', 'health' => 'healthy']),
            'domain.propagation.timeout' => $row->fill(['status' => 'failed']),
            'domain.records_missing', 'domain.records_restored' => $row->fill(['health' => $event['health'] ?? null]),
            default => null, // webhook.test, usage.* and future event types
        };
        $row->job_id = ! empty($event['job_id']) ? $event['job_id'] : $row->job_id;
        $row->save();
    }
}
