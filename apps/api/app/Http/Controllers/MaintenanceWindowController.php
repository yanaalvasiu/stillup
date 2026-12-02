<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ChecksWorkspaceAccess;
use App\Models\MaintenanceWindow;
use App\Models\Monitor;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Time inside a window is excluded from availability and rollups like paused time. Rollups are final once written, so a window can
 * never be created in the past or removed once it has started: the public numbers would disagree with the stored ones.
 */
class MaintenanceWindowController extends Controller
{
    use ChecksWorkspaceAccess;

    public const MAX_DAYS = 7;

    /** Upcoming and running windows, soonest first. */
    public function index(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        $this->actor($request, $workspace);
        $windows = $monitor->maintenanceWindows()->where('ends_at', '>', CarbonImmutable::now())->orderBy('starts_at')->orderBy('id')->get();

        return response()->json(['data' => $windows->map(fn ($w) => $this->present($w))->all()]);
    }

    public function store(Request $request, Workspace $workspace, Monitor $monitor): JsonResponse
    {
        abort_unless($this->actor($request, $workspace)->role->canEditMonitors(), 403);
        $v = $request->validate([
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $start = CarbonImmutable::parse($v['starts_at'])->utc();
        $end = CarbonImmutable::parse($v['ends_at'])->utc();
        $now = CarbonImmutable::now();

        // A minute of grace for a form that says "now"; rollups only recompute the last few hours, so that is safe.
        if ($start < $now->subMinute()) {
            throw ValidationException::withMessages(['starts_at' => ['A maintenance window cannot start in the past.']]);
        }
        $start = max($start, $now); // never stored as already begun
        if ($end > $start->addDays(self::MAX_DAYS)) {
            throw ValidationException::withMessages(['ends_at' => ['A maintenance window can last at most '.self::MAX_DAYS.' days.']]);
        }

        $window = $monitor->maintenanceWindows()->create(['starts_at' => $start, 'ends_at' => $end, 'note' => $v['note'] ?? null]);

        return response()->json(['data' => $this->present($window)], 201);
    }

    public function destroy(Request $request, Workspace $workspace, Monitor $monitor, MaintenanceWindow $maintenanceWindow): JsonResponse
    {
        abort_unless($this->actor($request, $workspace)->role->canEditMonitors(), 403);
        abort_if($maintenanceWindow->starts_at <= CarbonImmutable::now(), 409, 'A window that has started cannot be removed.');
        $maintenanceWindow->delete();

        return response()->json(null, 204);
    }

    /** Ends a running window now. Only the future part stops being excluded, so recorded rollups stay right. */
    public function end(Request $request, Workspace $workspace, Monitor $monitor, MaintenanceWindow $maintenanceWindow): JsonResponse
    {
        abort_unless($this->actor($request, $workspace)->role->canEditMonitors(), 403);
        $now = CarbonImmutable::now();
        abort_unless($maintenanceWindow->starts_at <= $now && $maintenanceWindow->ends_at > $now, 409, 'Only a running window can be ended.');
        $maintenanceWindow->update(['ends_at' => $now]);

        return response()->json(['data' => $this->present($maintenanceWindow)]);
    }

    private function present(MaintenanceWindow $w): array
    {
        return [
            'id' => $w->id, 'starts_at' => $w->starts_at->utc()->toIso8601ZuluString(), 'ends_at' => $w->ends_at->utc()->toIso8601ZuluString(), 'note' => $w->note,
        ];
    }
}
