<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RetentionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AssignDataToUser extends Command
{
    protected $signature = 'data:assign
        {email : The account that should own everything}
        {--dry-run : Only show what would be moved}
        {--force : Do not ask for confirmation}';

    protected $description = 'Move the connections, schedules, backups, restores and pairs of all users to one account';

    private const TABLES = [
        'connections' => 'Connections',
        'backup_schedules' => 'Schedules',
        'backup_operations' => 'Backups',
        'restore_operations' => 'Restores',
        'backup_pairs' => 'Pairs',
    ];

    public function handle(RetentionService $retention): int
    {
        $owner = User::whereRaw('lower(email) = ?', [mb_strtolower($this->argument('email'))])->first();

        if (! $owner) {
            $this->error("There is no account with the email {$this->argument('email')}. Nothing was moved.");

            return Command::FAILURE;
        }

        $others = User::whereKeyNot($owner->id)->orderBy('id')->get()
            ->map(fn (User $user) => [$user->email, ...$this->counts($user)])
            ->filter(fn (array $row) => array_sum(array_slice($row, 1)) > 0);

        if ($others->isEmpty()) {
            $this->info("{$owner->email} already owns everything.");
            $this->warnAboutDefaultAccount();

            return Command::SUCCESS;
        }

        $this->line("These move to {$owner->email}:");
        $this->table(['Now owned by', ...array_values(self::TABLES)], $others->all());
        $this->explainCleanup($owner, $retention);

        if ($this->option('dry-run')) {
            $this->info('Dry run. Nothing was moved.');

            return Command::SUCCESS;
        }

        if (! $this->option('force') && ! $this->confirm('Move them? This cannot be undone, because who owned what is not kept.')) {
            $this->info('Nothing was moved.');

            return Command::SUCCESS;
        }

        DB::transaction(fn () => $this->move($owner));
        $this->info("Done. {$owner->email} now owns everything.");
        $this->warnAboutDefaultAccount();

        return Command::SUCCESS;
    }

    /**
     * @return list<int>
     */
    private function counts(User $user): array
    {
        return array_map(fn ($table) => DB::table($table)->where('user_id', $user->id)->count(), array_keys(self::TABLES));
    }

    private function move(User $owner): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            DB::table($table)->where('user_id', '!=', $owner->id)->update(['user_id' => $owner->id]);
        }
    }

    /**
     * Cleanup settings stay behind, so from now on the new owner's apply. That can make old backups expire at once.
     */
    private function explainCleanup(User $owner, RetentionService $retention): void
    {
        $before = $retention->getExpiredBackups()->modelKeys();

        DB::beginTransaction();
        $this->move($owner);
        $after = $retention->getExpiredBackups()->modelKeys();
        DB::rollBack();

        if ($count = count(array_diff($after, $before))) {
            $this->warn("{$count} of these backups would be deleted by the next nightly cleanup, because the Retention settings of {$owner->email} then apply to them.");
            $this->warn('To keep them, sign in as that user and change Retention first.');
        }
    }

    private function warnAboutDefaultAccount(): void
    {
        $default = User::where('email', 'admin@example.com')->first();

        if ($default && Hash::check('password', $default->password)) {
            $this->newLine();
            $this->warn('The account admin@example.com still has the password from the public documentation, so anyone can sign in with it.');
            $this->warn('Change that password or delete the account. Delete it only after its data was moved, because deleting an account deletes its data too.');
        }
    }
}
