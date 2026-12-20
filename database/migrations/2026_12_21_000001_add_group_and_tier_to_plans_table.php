<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subkit_plans', function (Blueprint $table): void {
            // A billable holds at most one live subscription per group; `tier` orders plans inside it.
            $table->string('group', 50)->default('default')->after('code');
            $table->unsignedSmallInteger('tier')->default(0)->after('group');
        });
    }

    public function down(): void
    {
        Schema::table('subkit_plans', function (Blueprint $table): void {
            $table->dropColumn(['group', 'tier']);
        });
    }
};
