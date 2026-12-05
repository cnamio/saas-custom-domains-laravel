<?php

namespace App\Http\Controllers;

use App\Models\CustomDomain;
use App\Services\Cnamio;
use App\Services\CnamioException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainController extends Controller
{
    /**
     * GET /api/domains: the customer's domains. Pending ones with a job are reconciled with GET /connect/{jobId}/status,
     * which also covers a webhook that never arrived (and sandbox mode, which sends none).
     */
    public function index(Cnamio $cnamio): JsonResponse
    {
        $rows = CustomDomain::where('customer_id', $this->currentCustomer()['id'])->orderBy('domain')->get();
        foreach ($rows as $row) {
            if ($row->status !== 'pending' || ! $row->job_id) {
                continue;
            }
            try {
                $status = $cnamio->status($row->job_id);
            } catch (CnamioException) {
                continue; // not now (rate limit, network, or an expired sandbox session): keep it pending
            }
            if (($status['status'] ?? null) === 'completed') {
                $row->update(['status' => 'active', 'health' => $status['health'] ?? null]);
            } elseif (($status['status'] ?? null) === 'failed') {
                $row->update(['status' => 'failed']);
            }
        }

        return response()->json(['mode' => $cnamio->mode(), 'domains' => $rows->map->toPageArray()->values()]);
    }

    /** POST /api/domains/job { domain, jobId }: the connect window finished (onCnamioSuccess); keep its job id. */
    public function job(Request $request): JsonResponse
    {
        $domain = CustomDomain::normalize($request->input('domain'));
        $row = $domain ? CustomDomain::where('domain', $domain)->where('customer_id', $this->currentCustomer()['id'])->first() : null;
        if (! $row) {
            return response()->json(['error' => 'unknown_domain'], 404);
        }
        $jobId = $request->input('jobId');
        if (! is_string($jobId) || ! preg_match('/^job_[0-9a-f-]{36}$/', $jobId)) {
            return response()->json(['error' => 'invalid_job'], 400);
        }
        if ($row->status !== 'active') {
            $row->update(['job_id' => $jobId, 'status' => 'pending']);
        }

        return response()->json(['domain' => $row->domain, 'jobId' => $jobId]);
    }
}
