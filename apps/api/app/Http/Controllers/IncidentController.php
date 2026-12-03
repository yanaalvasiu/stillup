<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksWorkspaceAccess;
use App\Models\Incident;
use App\Models\IncidentEvent;
use App\Models\Monitor;
use App\Models\Workspace;
use App\Monitoring\AlertOutbox;
use App\Monitoring\StatusNotifier;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class IncidentController extends Controller
{
    use ChecksWorkspaceAccess;

    /** Newest first. `next_cursor` fetches older incidents, `prev_cursor` newer ones; both are opaque and null at the ends. */
    public function index(Request $request, Workspace $workspace): JsonResponse
    {
        $this->actor($request, $workspace);
        $v = $request->validate([
            'limit' => 'integer|min:1|max:100', 'cursor' => 'string|max:512',
            'status' => [Rule::in(['open', 'acknowledged', 'resolved'])], 'monitor_id' => 'string|size:26',
        ]);
        $page = $workspace->incidents()
            ->when($v['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($v['monitor_id'] ?? null, fn ($q, $id) => $q->where('monitor_id', $id))
            ->orderByDesc('started_at')->orderByDesc('id')->cursorPaginate($v['limit'] ?? 50);

        return response()->json([
            'data' => collect($page->items())->map(fn (Incident $i) => $this->present($i))->all(),
            'meta' => ['next_cursor' => $page->nextCursor()?->encode(), 'prev_cursor' => $page->previousCursor()?->encode()],
        ]);
    }

    /** Any member may read. The timeline is every event in the order it happened; `actor` is null for automatic transitions. */
    public function show(Request $request, Workspace $workspace, Incident $incident): JsonResponse
    {
        $this->actor($request, $workspace);
        $incident->load(['events' => fn ($q) => $q->orderBy('occurred_at')->orderBy('id'), 'events.actor:id,name']);

        return response()->json(['data' => $this->present($incident) + [
            'events' => $incident->events->map(fn (IncidentEvent $e) => [
                'transition' => $e->transition,
                'comment' => $e->comment,
                'occurred_at' => $e->occurred_at,
                'actor' => $e->actor ? ['id' => $e->actor->id, 'name' => $e->actor->name] : null,
            ])->all(),
        ]]);
    }

    public function acknowledge(Request $request, Workspace $workspace, Incident $incident): JsonResponse
    {
        return $this->transition($request, $workspace, $incident, 'acknowledged');
    }

    public function resolve(Request $request, Workspace $workspace, Incident $incident): JsonResponse
    {
        return $this->transition($request, $workspace, $incident, 'resolved');
    }

    /**
     * Touches only the incident row. No state event and no monitor change, so the downtime already
     * recorded (and availability) stays as it was. Lock order matches ingest: monitor, then incident.
     */
    private function transition(Request $request, Workspace $workspace, Incident $incident, string $to): JsonResponse
    {
        abort_unless($this->actor($request, $workspace)->role->canEditMonitors(), 403);
        $comment = $request->validate(['comment' => 'nullable|string|max:1000'])['comment'] ?? null;

        $i = DB::transaction(function () use ($incident, $request, $to, $comment) {
            Monitor::whereKey($incident->monitor_id)->lock('for update')->first();
            $i = Incident::whereKey($incident->id)->lock('for update')->firstOrFail();
            // Same rule for both endpoints: a repeat, or anything after resolve, is a 409.
            abort_if($i->status === 'resolved' || $i->status === $to, 409, "Incident is already {$i->status}.");
            $now = CarbonImmutable::now();
            $i->update($to === 'resolved'
                ? ['status' => 'resolved', 'resolved_at' => $now]
                : ['status' => 'acknowledged', 'acknowledged_at' => $now, 'acknowledged_by' => $request->user()->id]);
            IncidentEvent::create(['incident_id' => $i->id, 'actor_id' => $request->user()->id, 'transition' => $to, 'comment' => $comment, 'occurred_at' => $now]);
            AlertOutbox::enqueue($i, $to, Monitor::findOrFail($i->monitor_id), $now);

            return $i;
        });

        if ($to === 'resolved') {
            StatusNotifier::incident($i, true);
        }

        return response()->json(['data' => $this->present($i)]);
    }

    private function present(Incident $i): array
    {
        return $i->only(['id', 'monitor_id', 'condition', 'status', 'severity', 'started_at', 'acknowledged_at', 'acknowledged_by', 'resolved_at']);
    }
}
