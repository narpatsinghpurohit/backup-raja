<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Step 1: Add nullable user_id column
        Schema::table('retention_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->after('id');
        });

        // Step 2: Assign all existing records to the first user
        $firstUserId = DB::table('users')->orderBy('id')->value('id');
        if ($firstUserId) {
            DB::table('retention_settings')->whereNull('user_id')->update(['user_id' => $firstUserId]);
        }

        // Step 3: Make NOT NULL and add foreign key constraint
        Schema::table('retention_settings', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable(false)->change();
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->index('user_id');

            // Also drop the unique key on 'key' and make it unique per user
            $table->dropUnique(['key']);
            $table->unique(['user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::table('retention_settings', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'key']);
            $table->unique('key');
            $table->dropForeign(['user_id']);
            $table->dropIndex(['user_id']);
            $table->dropColumn('user_id');
        });
    }
};
