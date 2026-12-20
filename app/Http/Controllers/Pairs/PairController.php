<?php

namespace App\Http\Controllers\Pairs;

use App\Http\Controllers\Controller;
use App\Http\Requests\BackupPairRequest;
use App\Models\BackupPair;
use App\Models\BackupPairRun;
use App\Services\Pairs\PairBackupService;
use App\Services\Pairs\PairBusyException;
use App\Services\Pairs\PairConnections;
use App\Services\Pairs\PairPresenter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PairController extends Controller
{
    private const RUNS_PER_PAGE = 20;

    public function __construct(
        private PairBackupService $backups,
        private PairConnections $connections,
        private PairPresenter $presenter
    ) {}

    public function index(Request $request): Response
    {
        $sources = $this->connections->sources($request->user());

        return Inertia::render('Pairs/Index', [
            'pairs' => $request->user()->backupPairs()
                ->with(['sourceConnection', 'destinationConnection', 'latestRun.files'])
                ->latest('id')
                ->get()
                ->map(fn (BackupPair $pair) => [
                    ...$this->presenter->pair($pair, $sources),
                    'latest_run' => $pair->latestRun ? $this->presenter->run($pair->latestRun) : null,
                ]),
            ...$this->shared(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request);
    }

    public function store(BackupPairRequest $request): RedirectResponse
    {
        $attributes = $request->pairAttributes();

        $pair = $request->user()->backupPairs()->make($attributes);
        $pair->folder = $this->connections->sourceOf($request->user(), $attributes['source_connection_id'])['folder'];
        $pair->next_run_at = $pair->nextRunDate();
        $pair->save();

        if ($request->boolean('run_now')) {
            $this->backups->start($pair);
        }

        return redirect()->route('pairs.show', $pair)->with('success', 'Pair created');
    }

    public function show(Request $request, BackupPair $pair): Response
    {
        $this->ensureOwner($request, $pair);

        return Inertia::render('Pairs/Show', [
            'pair' => fn () => $this->presenter->pair(
                $pair->load(['sourceConnection', 'destinationConnection', 'latestRun.files']),
                $this->connections->sources($request->user())
            ),
            'runs' => fn () => $pair->runs()->with('files')->latest('id')->simplePaginate(self::RUNS_PER_PAGE)
                ->through(fn (BackupPairRun $run) => $this->presenter->run($run)),
            'restoreTargets' => fn () => $this->connections->restoreTargets($request->user(), $pair->sourceConnection->type),
            ...$this->shared(),
        ]);
    }

    public function edit(Request $request, BackupPair $pair): Response
    {
        $this->ensureOwner($request, $pair);

        return $this->form($request, $pair);
    }

    public function update(BackupPairRequest $request, BackupPair $pair): RedirectResponse
    {
        $attributes = $request->pairAttributes();
        $source = $this->connections->sourceOf($request->user(), $attributes['source_connection_id']);

        // Another connection to the same cluster is not another source
        if (! in_array($pair->source_connection_id, $source['ids'], true)) {
            $pair->folder = $source['folder'];
        }

        $pair->fill($attributes);
        $pair->next_run_at = $pair->nextRunDate();
        $pair->save();

        return redirect()->route('pairs.show', $pair)->with('success', 'Changes saved');
    }

    public function destroy(Request $request, BackupPair $pair): RedirectResponse
    {
        $this->ensureOwner($request, $pair);

        if ($pair->runs()->active()->exists()) {
            return back()->withErrors(['error' => 'A backup of this pair is running. Stop it before deleting the pair.']);
        }

        if ($pair->runs()->whereHas('restores', fn ($query) => $query->active())->exists()) {
            return back()->withErrors(['error' => 'A restore from this pair is running. Wait for it to finish before deleting the pair.']);
        }

        $pair->delete();

        return redirect()->route('pairs.index')->with('success', 'Pair deleted');
    }

    public function run(Request $request, BackupPair $pair): RedirectResponse
    {
        $this->ensureOwner($request, $pair);

        return $this->attempt(fn () => $this->backups->start($pair), $pair);
    }

    public function toggle(Request $request, BackupPair $pair): RedirectResponse
    {
        $this->ensureOwner($request, $pair);

        if (! $pair->cron_expression) {
            return redirect()->route('pairs.edit', $pair);
        }

        $pair->is_scheduled = ! $pair->is_scheduled;
        $pair->next_run_at = $pair->nextRunDate();
        $pair->save();

        return back()->with('success', $pair->is_scheduled ? 'Schedule is on' : 'Schedule paused');
    }

    public function retry(Request $request, BackupPair $pair, BackupPairRun $run): RedirectResponse
    {
        $this->ensureOwner($request, $pair);

        return $this->attempt(fn () => $this->backups->retry($run), $pair);
    }

    public function stop(Request $request, BackupPair $pair, BackupPairRun $run): RedirectResponse
    {
        $this->ensureOwner($request, $pair);
        $this->backups->stop($run);

        return back()->with('success', 'Backup stopped');
    }

    private function attempt(callable $start, BackupPair $pair): RedirectResponse
    {
        try {
            $start();
        } catch (PairBusyException $e) {
            return back()->withErrors(['error' => $e->getMessage()]);
        }

        return redirect()->route('pairs.show', $pair);
    }

    private function form(Request $request, ?BackupPair $pair = null): Response
    {
        $sources = $this->connections->sources($request->user());

        return Inertia::render('Pairs/Form', [
            'pair' => $pair ? $this->presenter->pair($pair, $sources) : null,
            'sources' => $sources,
            'destinations' => fn () => $this->connections->destinations($request->user()),
            ...$this->shared(),
        ]);
    }

    private function shared(): array
    {
        return [
            'timezone' => config('app.timezone'),
            'now' => fn () => now()->toIso8601String(),
            'notice' => fn () => session('success'),
        ];
    }

    private function ensureOwner(Request $request, BackupPair $pair): void
    {
        abort_if($pair->user_id !== $request->user()->id, 403);
    }
}
