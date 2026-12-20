<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A downgrade waiting for the end of the paid period. Kept locally so widgets can say
        // "From Jan 20 — Starter" without asking the payment provider on every render.
        Schema::create('subkit_scheduled_plan_changes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('subscription_id')->unique(); // Cashier subscriptions.id
            $table->foreignId('plan_id')->constrained('subkit_plans')->cascadeOnDelete();
            $table->timestamp('effective_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subkit_scheduled_plan_changes');
    }
};
