<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('events', fn (Blueprint $table) => $table->timestamp('draws_published_at')->nullable());
        DB::table('events')->whereIn('status', ['closed', 'ongoing', 'finished'])
            ->whereIn('id', DB::table('draws')->select('event_id'))->update(['draws_published_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('events', fn (Blueprint $table) => $table->dropColumn('draws_published_at'));
    }
};
