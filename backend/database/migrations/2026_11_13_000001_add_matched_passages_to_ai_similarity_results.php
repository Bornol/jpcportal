<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('ai_similarity_results', 'matched_passages')) {
            return;
        }

        Schema::table('ai_similarity_results', function (Blueprint $table) {
            $table->json('matched_passages')->nullable()->after('explanation');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('ai_similarity_results', 'matched_passages')) {
            return;
        }

        Schema::table('ai_similarity_results', function (Blueprint $table) {
            $table->dropColumn('matched_passages');
        });
    }
};
