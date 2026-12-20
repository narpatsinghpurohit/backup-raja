<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backup_pairs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->foreignId('source_connection_id')->constrained('connections')->cascadeOnDelete();
            $table->foreignId('destination_connection_id')->constrained('connections')->cascadeOnDelete();
            $table->string('folder'); // where every run of this pair is stored, below the destination
            $table->string('scope')->default('all'); // all, selected
            $table->json('databases')->nullable();
            $table->boolean('include_users')->default(false);
            $table->boolean('is_scheduled')->default(false);
            $table->string('frequency')->nullable(); // hourly, daily, weekly, monthly, custom
            $table->string('cron_expression')->nullable();
            $table->timestamp('next_run_at')->nullable();
            $table->unsignedInteger('retention_count')->nullable();
            $table->unsignedInteger('retention_days')->nullable();
            $table->timestamps();

            $table->index(['is_scheduled', 'next_run_at']);
        });

        Schema::create('backup_pair_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_pair_id')->constrained()->cascadeOnDelete();
            // The pair can be edited later, so a run remembers where its own files came from and went to
            $table->foreignId('source_connection_id')->constrained('connections')->cascadeOnDelete();
            $table->foreignId('destination_connection_id')->constrained('connections')->cascadeOnDelete();
            $table->string('status'); // pending, running, completed, partial, failed, stopped
            $table->string('folder', 500);
            $table->string('folder_ref', 500)->nullable(); // how the destination itself identifies the folder
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['backup_pair_id', 'status']);
            $table->index('folder');
        });

        Schema::create('backup_pair_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_pair_run_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('file_name');
            $table->string('status'); // waiting, copying, uploading, saved, failed, stopped
            $table->unsignedBigInteger('size')->nullable();
            $table->string('storage_ref', 1000)->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();

            $table->index(['backup_pair_run_id', 'status']);
        });

        Schema::create('backup_pair_restores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('backup_pair_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('destination_connection_id')->constrained('connections')->cascadeOnDelete();
            $table->json('items'); // file_id, name, target, status, error
            $table->boolean('replace_existing')->default(true);
            $table->string('status'); // pending, running, completed, partial, failed
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['backup_pair_run_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_pair_restores');
        Schema::dropIfExists('backup_pair_files');
        Schema::dropIfExists('backup_pair_runs');
        Schema::dropIfExists('backup_pairs');
    }
};
