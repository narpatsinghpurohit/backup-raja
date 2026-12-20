<?php

namespace App\Http\Controllers\Pairs;

use App\Http\Controllers\Controller;
use App\Http\Requests\BackupPairRequest;
use App\Models\BackupPair;
use App\Models\BackupPairRestore;
use App\Models\BackupPairRun;
use App\Services\Pairs\MongoPairSource;
use App\Services\Pairs\PairConnector;
use App\Services\Pairs\PairPresenter;
use App\Services\Pairs\PairRestoreService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PairRestoreController extends Controller
{
    public function store(Request $request, BackupPair $pair, BackupPairRun $run, PairRestoreService $restores): RedirectResponse
    {
        abort_if($pair->user_id !== $request->user()->id, 403);

        $isMongo = $run->sourceConnection->type === 'mongodb';

        $validated = $request->validate([
            'destination_connection_id' => ['required', 'integer'],
            'replace_existing' => ['required', 'boolean'],
            'files' => ['required', 'array', 'min:1'],
            'files.*.id' => ['required', 'integer', 'distinct'],
            'files.*.target' => $isMongo ? ['required', 'string', 'regex:'.BackupPairRequest::DATABASE_NAME] : ['nullable', 'string'],
        ], [
            'destination_connection_id.*' => 'Choose where to restore to.',
            'files.*.target.*' => 'A database name cannot be empty or contain spaces, dots, slashes or any of "$*<>:|?',
        ]);

        $destination = $request->user()->connections()
            ->whereIn('type', PairConnector::RESTORE_TYPES[$run->sourceConnection->type])
            ->find($validated['destination_connection_id']);

        if (! $destination) {
            throw ValidationException::withMessages(['destination_connection_id' => 'Choose where to restore to.']);
        }

        $names = $run->files()->where('status', 'saved')->pluck('name', 'id');
        $targets = [];

        foreach ($validated['files'] as $file) {
            $name = $names[$file['id']] ?? throw ValidationException::withMessages(['files' => 'One of these files is no longer available.']);
            $targets[$file['id']] = $isMongo && $name !== MongoPairSource::USERS ? $file['target'] : $name;
        }

        $this->ensureSafeTargets($targets, $names->all(), $isMongo);

        $restore = $restores->start($run, $destination, $targets, $validated['replace_existing']);

        return redirect()->route('pairs.restores.show', [$pair, $restore]);
    }

    public function show(Request $request, BackupPair $pair, BackupPairRestore $restore, PairPresenter $presenter): Response
    {
        abort_if($pair->user_id !== $request->user()->id, 403);
        abort_if($restore->run->backup_pair_id !== $pair->id, 404);

        return Inertia::render('Pairs/Restore', [
            'pair' => ['id' => $pair->id, 'name' => $pair->name],
            'restore' => fn () => $presenter->restore($restore->load(['destinationConnection', 'run', 'logs'])),
            'timezone' => config('app.timezone'),
            'now' => fn () => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<int, string>  $targets
     * @param  array<int, string>  $names
     */
    private function ensureSafeTargets(array $targets, array $names, bool $isMongo): void
    {
        if (! $isMongo) {
            return;
        }

        // MongoDB treats names that differ only in case as the same database
        if (count(array_unique(array_map('mb_strtolower', $targets))) !== count($targets)) {
            throw ValidationException::withMessages(['files' => 'Two databases cannot be restored under the same name.']);
        }

        foreach ($targets as $id => $target) {
            if ($names[$id] !== MongoPairSource::USERS && in_array(mb_strtolower($target), ['admin', 'config', 'local'], true)) {
                throw ValidationException::withMessages(['files' => "{$target} is used by MongoDB itself. Choose another name."]);
            }
        }
    }
}
