<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('match_events', function (Blueprint $table) {
            $table->integer('minute')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('match_events')->whereNull('minute')->update(['minute' => 0]);

        Schema::table('match_events', function (Blueprint $table) {
            $table->integer('minute')->nullable(false)->change();
        });
    }
};
