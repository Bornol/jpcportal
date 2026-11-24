<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * KPI target removal requests.
 *
 * An employee asks the Department Head to retire an assigned target. The target
 * stays active until the request is approved, and approval only soft-deletes
 * the target so task, submission, progress and review history remain intact.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_target_removal_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_target_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('department_id')->constrained()->restrictOnDelete()->cascadeOnUpdate();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete()->cascadeOnUpdate();

            $table->text('removal_reason');
            $table->string('status', 30)->default('pending');

            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete()->cascadeOnUpdate();
            $table->text('review_remarks')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();

            // Point-in-time copy of the target captured when removal is
            // approved, so history survives even if the target row is purged.
            $table->json('target_snapshot')->nullable();

            $table->timestamps();

            $table->index(['employee_target_id', 'status']);
            $table->index(['employee_id', 'status']);
            $table->index(['department_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_target_removal_requests');
    }
};
