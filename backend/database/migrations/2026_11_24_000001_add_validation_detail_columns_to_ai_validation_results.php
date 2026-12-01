<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persist the grounded detail returned by the validation prompt.
 *
 * The scores and issue rows already had storage. These columns keep the AI's
 * explicit missing requirements, observations and recommendations alongside
 * them, so Report Monitoring never has to invent or derive a narrative from a
 * score.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_validation_results', function (Blueprint $table) {
            $table->json('missing_requirements')->nullable()->after('explanation');
            $table->json('observations')->nullable()->after('missing_requirements');
            $table->json('recommendations')->nullable()->after('observations');
        });
    }

    public function down(): void
    {
        Schema::table('ai_validation_results', function (Blueprint $table) {
            $table->dropColumn(['missing_requirements', 'observations', 'recommendations']);
        });
    }
};
