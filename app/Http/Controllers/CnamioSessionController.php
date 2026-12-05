<?php

namespace App\Http\Controllers;

use App\Models\CustomDomain;
use App\Services\Cnamio;
use App\Services\CnamioException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * POST /api/cnamio/session { domain }: the customer typed a domain. Save it as pending and create a Cnamio session for
 * the connect window, on the server, with the secret that never reaches the browser.
 */
class CnamioSessionController extends Controller
{
    public function store(Request $request, Cnamio $cnamio): JsonResponse
    {
        $customer = $this->currentCustomer();
        $domain = CustomDomain::normalize($request->input('domain'));
        if ($domain === null) {
            return response()->json(['error' => 'invalid_domain', 'message' => 'Type a domain such as shop.example.com.'], 400);
        }
        $existing = CustomDomain::where('domain', $domain)->first();
        if ($existing && $existing->customer_id !== $customer['id']) {
            return response()->json(['error' => 'domain_taken', 'message' => 'Another customer already uses this domain.'], 409);
        }

        try {
            $records = $cnamio->recordsFor($customer['id']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'not_configured', 'message' => $e->getMessage()], 500);
        }

        try {
            // With credentials the session is bound to this customer, this domain and these records.
            $session = $cnamio->isSandbox() ? $cnamio->createSession() : $cnamio->createSession($customer['id'], $domain, $records);
        } catch (CnamioException $e) {
            return response()->json([
                'error' => $e->status === 401 ? 'cnamio_credentials' : 'cnamio_unavailable',
                'message' => 'Custom domains are unavailable right now.',
            ], 502);
        }

        if (! $existing || $existing->status === 'failed') {
            CustomDomain::updateOrCreate(['domain' => $domain], ['customer_id' => $customer['id'], 'status' => 'pending', 'job_id' => null, 'health' => null]);
        }
        $userId = $cnamio->isSandbox() ? $cnamio->sandboxUserId() : $customer['id'];
        $body = ['mode' => $cnamio->mode(), 'token' => $session['token'], 'applicationId' => $session['applicationId'],
            'dnsRecords' => $records, 'prefilledDomain' => $domain];
        if ($userId !== null) {
            $body['userId'] = $userId;
        }

        return response()->json($body);
    }
}
