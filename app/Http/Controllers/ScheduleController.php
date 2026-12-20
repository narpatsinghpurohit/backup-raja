<?php

namespace App\Http\Controllers;

use App\Models\BackupSchedule;
use App\Models\Connection;
use App\Services\ScheduleService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ScheduleController extends Controller
{
    public function __construct(
        private ScheduleService $scheduleService
    ) {}

    public function index(Request $request)
    {
        $query = $request->user()->backupSchedules()->with(['sourceConnection', 'destinationConnection']);

        // Apply filters
        if ($request->filled('status')) {
            if ($request->status === 'active') {
                $query->where('is_active', true);
            } elseif ($request->status === 'paused') {
                $query->where('is_active', false);
            }
        }

        if ($request->filled('source_connection_id')) {
            $query->where('source_connection_id', $request->source_connection_id);
        }

        if ($request->filled('destination_connection_id')) {
            $query->where('destination_connection_id', $request->destination_connection_id);
        }

        if ($request->filled('last_run_status')) {
            $query->where('last_run_status', $request->last_run_status);
        }

        $schedules = $query->orderBy('name')->paginate(10)->withQueryString();

        // Get user's connections for filter dropdowns
        $sources = $request->user()->connections()->whereIn('type', Connection::SOURCE_TYPES)->get(['id', 'name', 'type']);
        $destinations = $request->user()->connections()->whereIn('type', ['s3_destination', 'google_drive', 'local_storage'])->get(['id', 'name', 'type']);

        $filters = $request->only(['status', 'source_connection_id', 'destination_connection_id', 'last_run_status']);

        return Inertia::render('Schedules/Index', [
            'schedules' => $schedules,
            'sources' => $sources,
            'destinations' => $destinations,
            'filters' => $filters,
        ]);
    }

    public function create(Request $request)
    {
        $sources = $request->user()->connections()->whereIn('type', Connection::SOURCE_TYPES)->get();
        $destinations = $request->user()->connections()->whereIn('type', ['s3_destination', 'google_drive', 'local_storage'])->get();

        return Inertia::render('Schedules/Create', [
            'sources' => $sources,
            'destinations' => $destinations,
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueName($request)],
            'source_connection_id' => ['required', $this->ownConnection($request)],
            'destination_connection_id' => ['required', $this->ownConnection($request)],
            'frequency_preset' => 'required|in:hourly,daily,weekly,monthly,custom',
            'cron_expression' => 'required_if:frequency_preset,custom|nullable|string',
            'is_active' => 'boolean',
            'retention_count' => 'nullable|integer|min:1',
            'retention_days' => 'nullable|integer|min:1',
        ]);

        $this->scheduleService->createSchedule($validated);

        return redirect()->route('schedules.index')
            ->with('success', 'Schedule created successfully');
    }

    public function show(BackupSchedule $schedule)
    {
        // Ensure user owns this schedule
        if ($schedule->user_id !== auth()->id()) {
            abort(403);
        }

        $schedule->load(['sourceConnection', 'destinationConnection']);

        $recentRuns = $schedule->backupOperations()
            ->with(['sourceConnection', 'destinationConnection'])
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        return Inertia::render('Schedules/Show', [
            'schedule' => $schedule,
            'recentRuns' => $recentRuns,
        ]);
    }

    public function edit(Request $request, BackupSchedule $schedule)
    {
        // Ensure user owns this schedule
        if ($schedule->user_id !== auth()->id()) {
            abort(403);
        }

        $sources = $request->user()->connections()->whereIn('type', Connection::SOURCE_TYPES)->get();
        $destinations = $request->user()->connections()->whereIn('type', ['s3_destination', 'google_drive', 'local_storage'])->get();

        return Inertia::render('Schedules/Edit', [
            'schedule' => $schedule,
            'sources' => $sources,
            'destinations' => $destinations,
        ]);
    }

    public function update(Request $request, BackupSchedule $schedule)
    {
        // Ensure user owns this schedule
        if ($schedule->user_id !== auth()->id()) {
            abort(403);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', $this->uniqueName($request)->ignore($schedule)],
            'source_connection_id' => ['required', $this->ownConnection($request)],
            'destination_connection_id' => ['required', $this->ownConnection($request)],
            'frequency_preset' => 'required|in:hourly,daily,weekly,monthly,custom',
            'cron_expression' => 'required_if:frequency_preset,custom|nullable|string',
            'is_active' => 'boolean',
            'retention_count' => 'nullable|integer|min:1',
            'retention_days' => 'nullable|integer|min:1',
        ]);

        $this->scheduleService->updateSchedule($schedule, $validated);

        return redirect()->route('schedules.index')
            ->with('success', 'Schedule updated successfully');
    }

    public function destroy(BackupSchedule $schedule)
    {
        // Ensure user owns this schedule
        if ($schedule->user_id !== auth()->id()) {
            abort(403);
        }

        $schedule->delete();

        return redirect()->route('schedules.index')
            ->with('success', 'Schedule deleted successfully');
    }

    public function toggle(BackupSchedule $schedule)
    {
        // Ensure user owns this schedule
        if ($schedule->user_id !== auth()->id()) {
            abort(403);
        }

        $schedule->update(['is_active' => ! $schedule->is_active]);

        return back()->with('success',
            $schedule->is_active ? 'Schedule activated' : 'Schedule paused'
        );
    }

    public function runNow(BackupSchedule $schedule)
    {
        // Ensure user owns this schedule
        if ($schedule->user_id !== auth()->id()) {
            abort(403);
        }

        $this->scheduleService->runSchedule($schedule);

        return redirect()->route('schedules.show', $schedule)
            ->with('success', 'Backup initiated');
    }

    /** Unique among the user's own schedules, so the answer says nothing about those of others. */
    private function uniqueName(Request $request): \Illuminate\Validation\Rules\Unique
    {
        return Rule::unique('backup_schedules', 'name')->where('user_id', $request->user()->id);
    }

    private function ownConnection(Request $request): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('connections', 'id')->where('user_id', $request->user()->id);
    }
}
