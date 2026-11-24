<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requirements-based, AI-validated task progress.
 *
 * `tasks.required_output` stays the authored specification. This migration
 * adds the structured requirement rows derived from it, an immutable
 * assessment per validation run, and the per-requirement findings that back
 * every calculated percentage. `task_progress` remains the single progress
 * history table; the new columns only attribute each entry to its assessment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('task_requirements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete()->cascadeOnUpdate();
            $table->text('description');
            $table->decimal('weight', 6, 2)->default(0);
            $table->unsignedInteger('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['task_id', 'is_active']);
            $table->unique(['task_id', 'position']);
        });

        Schema::create('task_progress_assessments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained('tasks')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('task_assignment_id')->constrained('task_assignments')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('task_submission_id')->nullable()->constrained('task_submissions')->nullOnDelete()->cascadeOnUpdate();
            $table->foreignId('report_id')->nullable()->constrained('reports')->nullOnDelete()->cascadeOnUpdate();
            $table->string('trigger', 40)->default('submission');
            $table->string('status', 40)->default('unable_to_verify');
            $table->decimal('previous_progress', 5, 2)->default(0);
            $table->decimal('calculated_progress', 5, 2)->default(0);
            $table->decimal('confidence', 5, 4)->nullable();
            $table->string('assessment_source', 20)->default('ai');
            $table->string('model', 120)->nullable();
            $table->text('ai_explanation')->nullable();
            $table->json('unsupported_claims')->nullable();
            $table->json('recommendations')->nullable();
            $table->json('requirement_snapshot')->nullable();
            $table->json('evidence_summary')->nullable();
            $table->string('reviewer_confirmation', 20)->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete()->cascadeOnUpdate();
            $table->text('reviewer_notes')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['task_assignment_id', 'created_at']);
            $table->index(['task_id', 'status']);
            $table->index('report_id');
        });

        Schema::create('task_requirement_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_progress_assessment_id')->constrained('task_progress_assessments')->cascadeOnDelete()->cascadeOnUpdate();
            $table->foreignId('task_requirement_id')->constrained('task_requirements')->cascadeOnDelete()->cascadeOnUpdate();
            $table->string('status', 40)->default('unable_to_verify');
            $table->decimal('weight', 6, 2)->default(0);
            $table->decimal('completion_ratio', 5, 4)->default(0);
            $table->decimal('contribution', 6, 2)->default(0);
            $table->text('evidence_reference')->nullable();
            $table->text('ai_explanation')->nullable();
            $table->decimal('confidence', 5, 4)->nullable();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            $table->unique(['task_progress_assessment_id', 'task_requirement_id'], 'assessment_requirement_unique');
            $table->index('status');
        });

        Schema::table('task_progress', function (Blueprint $table) {
            $table->foreignId('task_progress_assessment_id')
                ->nullable()
                ->after('updated_by')
                ->constrained('task_progress_assessments')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->foreignId('related_report_id')
                ->nullable()
                ->after('task_progress_assessment_id')
                ->constrained('reports')
                ->nullOnDelete()
                ->cascadeOnUpdate();
            $table->string('assessment_source', 20)
                ->nullable()
                ->after('related_report_id');
            $table->json('details')
                ->nullable()
                ->after('assessment_source');
        });
    }

    public function down(): void
    {
        Schema::table('task_progress', function (Blueprint $table) {
            $table->dropConstrainedForeignId('task_progress_assessment_id');
            $table->dropConstrainedForeignId('related_report_id');
            $table->dropColumn(['assessment_source', 'details']);
        });

        Schema::dropIfExists('task_requirement_results');
        Schema::dropIfExists('task_progress_assessments');
        Schema::dropIfExists('task_requirements');
    }
};
