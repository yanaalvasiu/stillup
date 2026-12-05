<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksWorkspaceAccess;
use App\Models\CheckRun;
use App\Models\Incident;
use App\Models\Monitor;
use App\Models\MonitorCheck;
use App\Models\Workspace;
use App\Monitoring\Availability;
use App\Monitoring\Evaluator;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MonitorController extends Controller
{
    use ChecksWorkspaceAccess;

    /** Changing any of these invalidates in-flight results and failure counts. */
    private const CHECK_FIELDS = ['url', 'method', 'timeout_ms', 'status_min', 'status_max'];

    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->actor($request, $workspace);
        $now = CarbonImmutable::now();
        $monitors = $workspace->monitors()->with('latestCheck')->orderBy('name')->orderBy('id')->get();

        return response()->json(['data' => $monitors->map(fn ($m) => $this->present($m, $now) + [
            'availability_24h' => Availability::forMonitor($m, $now->subDay(), $now),
        ])->all()]);
    }

    public function show(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->actor($request, $workspace);
        $now = CarbonImmutable::now();

        return response()->json(['data' => $this->present($monitor->load('latestCheck'), $now) + [
            'availability_24h' => Availability::forMonitor($monitor, $now->subDay(), $now),
        ]]);
    }

    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        $this->editor($request, $workspace);
        $v = $this->validated($request);
        $this->crossCheck($v + ['interval_seconds' => 60, 'timeout_ms' => 10000, 'status_min' => 200, 'status_max' => 299]);

        // First check is queued right away; state, counters and revision are never client input.
        $monitor = $workspace->monitors()->create($v + ['next_check_at' => now()])->refresh();

        return response()->json(['data' => $this->present($monitor, CarbonImmutable::now())], 201);
    }

    public function update(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->editor($request, $workspace);
        $v = $this->validated($request, partial: true);

        $monitor = DB::transaction(function () use ($monitor, $v) {
            $m = $this->locked($monitor);
            $this->crossCheck($v + $m->only(['interval_seconds', 'timeout_ms', 'status_min', 'status_max']));
            $checkChanged = collect(self::CHECK_FIELDS)->contains(fn ($f) => array_key_exists($f, $v) && $v[$f] != $m->{$f});
            $intervalChanged = array_key_exists('interval_seconds', $v) && $v['interval_seconds'] != $m->interval_seconds;

            $m->fill($v);
            if ($checkChanged) {
                // Old-config failures must not carry into the new revision; the stored state is kept so an open incident can still recover.
                $m->revision++;
                $this->resetCounters($m);
            }
            if ($intervalChanged && $m->enabled) {
                $m->next_check_at = now();
            }
            $m->save();

            return $m;
        });

        return response()->json(['data' => $this->present($monitor->load('latestCheck'), CarbonImmutable::now())]);
    }

    public function destroy(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->editor($request, $workspace);
        DB::transaction(function () use ($monitor) {
            // Lock order is run, then monitor (as ingest does); the cascade needs the runs, so take them first.
            CheckRun::where('monitor_id', $monitor->id)->whereIn('status', ['queued', 'leased'])->lock('for update')->get();
            $monitor->delete(); // checks, runs, state events and incidents go with it
        });

        return response()->json(null, 204);
    }

    public function pause(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->editor($request, $workspace);
        $monitor = DB::transaction(function () use ($monitor) {
            $m = $this->locked($monitor);
            if ($m->enabled) {
                $now = CarbonImmutable::now();
                $m->enabled = false;
                app(Evaluator::class)->move($m, 'paused', $now, 'paused by user');
                $m->save();
                // Queued runs (incl. confirmation retries) would otherwise still be leased.
                CheckRun::where('monitor_id', $m->id)->where('status', 'queued')->update(['status' => 'expired', 'updated_at' => $now]);
            }

            return $m;
        });

        return response()->json(['data' => $this->present($monitor->load('latestCheck'), CarbonImmutable::now())]);
    }

    public function resume(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->editor($request, $workspace);
        $monitor = DB::transaction(function () use ($monitor) {
            $m = $this->locked($monitor);
            if (! $m->enabled) {
                $now = CarbonImmutable::now();
                $m->enabled = true;
                $m->next_check_at = $now;
                $this->resetCounters($m);
                // An unresolved incident keeps the monitor `down` so it can recover or stay down; otherwise start fresh.
                $open = Incident::where('monitor_id', $m->id)->where('condition', 'down')->where('status', '<>', 'resolved')->exists();
                app(Evaluator::class)->move($m, $open ? 'down' : 'pending', $now, 'resumed by user');
                $m->save();
            }

            return $m;
        });

        return response()->json(['data' => $this->present($monitor->load('latestCheck'), CarbonImmutable::now())]);
    }

    /** Newest first. `next_cursor` fetches older checks, `prev_cursor` newer ones; both are opaque and null at the ends. */
    public function checks(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->actor($request, $workspace);
        $v = $request->validate(['limit' => 'integer|min:1|max:100', 'cursor' => 'string|max:512']);
        $page = $monitor->checks()->orderByDesc('observed_at')->orderByDesc('id')->cursorPaginate($v['limit'] ?? 50);

        return response()->json([
            'data' => collect($page->items())->map(fn (MonitorCheck $c) => $c->only([
                'id', 'outcome', 'error_class', 'status_code', 'observed_at', 'dns_ms', 'connect_ms', 'tls_ms', 'ttfb_ms', 'total_ms',
            ]))->all(),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode(), 'prev_cursor' => $page->previousCursor()?->encode()],
        ]);
    }

    /** UTC buckets in [from, to), oldest first. Range-bounded (744 hours or 366 days), not paginated. */
    public function rollups(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->actor($request, $workspace);
        $v = $request->validate(['period' => ['required', Rule::in(['hour', 'day'])], 'from' => 'date', 'to' => 'date']);
        $now = CarbonImmutable::now();
        $to = isset($v['to']) ? CarbonImmutable::parse($v['to']) : $now;
        $from = isset($v['from']) ? CarbonImmutable::parse($v['from']) : ($v['period'] === 'hour' ? $to->subDay() : $to->subDays(30));
        $max = $v['period'] === 'hour' ? 744 : 366;
        if ($from >= $to || ($to->getTimestamp() - $from->getTimestamp()) / ($v['period'] === 'hour' ? 3600 : 86400) > $max) {
            throw ValidationException::withMessages(['from' => ["The range must be positive and at most $max {$v['period']}s."]]);
        }
        $rows = DB::table('monitor_rollups')->where('monitor_id', $monitor->id)->where('period', $v['period'])
            ->where('bucket_start', '>=', $from)->where('bucket_start', '<', $to)->orderBy('bucket_start')->get();

        return response()->json(['data' => $rows->map(fn ($r) => [
            'bucket_start' => CarbonImmutable::parse($r->bucket_start)->utc()->toIso8601ZuluString(),
            'window_seconds' => $r->window_seconds, 'known_seconds' => $r->known_seconds, 'downtime_seconds' => $r->downtime_seconds,
            'uptime_pct' => $r->known_seconds ? round(($r->known_seconds - $r->downtime_seconds) / $r->known_seconds * 100, 3) : null,
            'checks_up' => $r->checks_up, 'checks_down' => $r->checks_down, 'checks_unknown' => $r->checks_unknown,
            'latency_avg_ms' => $r->checks_up ? (int) round($r->latency_sum_ms / $r->checks_up) : null, 'latency_max_ms' => $r->latency_max_ms,
        ])->all()]);
    }

    private function editor(Request $request, Workspace $workspace): void
    {
        abort_unless($this->actor($request, $workspace)->role->canEditMonitors(), 403);
    }

    /** Re-read under a row lock: the evaluator holds the same lock while it moves state. */
    private function locked(Monitor $monitor): Monitor
    {
        return Monitor::whereKey($monitor->id)->lock('for update')->firstOrFail();
    }

    private function resetCounters(Monitor $m): void
    {
        $m->consecutive_failures = $m->consecutive_successes = 0;
        $m->first_failure_at = $m->first_success_at = null;
        $m->consecutive_slow = $m->consecutive_fast = 0;
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'name' => [$req, 'string', 'max:120'],
            'url' => ['bail', $req, 'string', 'max:2048', $this->httpUrl()],
            'method' => ['sometimes', Rule::in(['GET', 'HEAD'])],
            'interval_seconds' => ['sometimes', 'integer', Rule::in([30, 60, 300])],
            'timeout_ms' => ['sometimes', 'integer', 'between:1000,30000'],
            'status_min' => ['sometimes', 'integer', 'between:100,599'],
            'status_max' => ['sometimes', 'integer', 'between:100,599'],
            'latency_threshold_ms' => ['sometimes', 'nullable', 'integer', 'between:1,600000'],
            'degraded_threshold' => ['sometimes', 'integer', 'between:1,100'],
            'published' => ['sometimes', 'boolean'],
            'show_latency' => ['sometimes', 'boolean'],
        ]);
    }

    /** http(s) only, with a host and no credentials in the URL. The probe re-checks destinations at connect time. */
    private function httpUrl(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $p = parse_url($value);
            if (! $p || ! in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
                $fail('The URL must be http or https with a host and no credentials.');
            }
        };
    }

    private function crossCheck(array $v): void
    {
        $errors = [];
        if ($v['timeout_ms'] >= $v['interval_seconds'] * 1000) {
            $errors['timeout_ms'] = ['The timeout must be shorter than the interval.'];
        }
        if ($v['status_min'] > $v['status_max']) {
            $errors['status_max'] = ['The maximum status must not be below the minimum.'];
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Public shape: the derived state, never counters or scheduling internals. */
    private function present(Monitor $m, CarbonImmutable $now): array
    {
        $c = $m->latestCheck;

        return [
            'id' => $m->id, 'name' => $m->name, 'url' => $m->url, 'method' => $m->method,
            'interval_seconds' => $m->interval_seconds, 'timeout_ms' => $m->timeout_ms,
            'status_min' => $m->status_min, 'status_max' => $m->status_max,
            'latency_threshold_ms' => $m->latency_threshold_ms, 'degraded_threshold' => $m->degraded_threshold, 'published' => $m->published, 'show_latency' => $m->show_latency,
            'enabled' => $m->enabled, 'state' => $m->effectiveState($now),
            'last_check' => $c ? $c->only(['outcome', 'error_class', 'status_code', 'total_ms', 'observed_at']) : null,
        ];
    }
}
