<?php

namespace App\Http\Controllers;

use App\Monitoring\ProbeQueue;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProbeController extends Controller
{
    public function jobs(Request $request, ProbeQueue $queue): JsonResponse
    {
        $v = $request->validate(['max' => 'integer|min:1|max:100', 'wait' => 'integer|min:0|max:30']);
        $max = $v['max'] ?? 10;
        $stopAt = microtime(true) + ($v['wait'] ?? 20);

        // Each poll is its own short transaction; no lock is held while sleeping.
        while (! ($jobs = $queue->lease($request->attributes->get('probe'), $max, CarbonImmutable::now())) && microtime(true) < $stopAt) {
            usleep(500_000);
        }

        return response()->json(['data' => $jobs]);
    }

    public function results(Request $request, ProbeQueue $queue): JsonResponse
    {
        $ms = ['required', 'integer', 'min:0', 'max:600000'];
        $d = $request->validate([
            'run_id' => 'required|string|size:26',
            'attempt' => 'required|integer|min:1|max:65535',
            'outcome' => ['required', Rule::in(['up', 'down', 'unknown'])],
            'error_class' => ['nullable', Rule::in(['dns', 'connect', 'tls', 'timeout', 'status', 'redirect', 'blocked', 'invalid'])],
            'status_code' => 'nullable|integer|between:100,599',
            'observed_at' => 'required|date',
            'dns_ms' => $ms, 'connect_ms' => $ms, 'tls_ms' => $ms, 'ttfb_ms' => $ms, 'total_ms' => $ms,
        ]);

        return match ($queue->record($request->attributes->get('probe'), $d, CarbonImmutable::now())) {
            'recorded' => response()->json(null, 204),
            'conflict' => response()->json(['message' => 'Result not accepted: duplicate, stale attempt or expired lease.'], 409),
            'missing' => response()->json(['message' => 'Not Found.'], 404),
        };
    }
}
