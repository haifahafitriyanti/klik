<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambahkan kolom audit opsional resolved_by untuk mencatat identitas admin pemulih/pemutus
     * tanpa menimpa admin_id pelaku hide (PRD FR-57, FR-59, Opsi B).
     */
    public function up(): void
    {
        Schema::table('moderation_actions', function (Blueprint $table) {
            $table->foreignId('resolved_by')
                ->nullable()
                ->after('resolved_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('moderation_actions', function (Blueprint $table) {
            $table->dropForeign(['resolved_by']);
            $table->dropColumn('resolved_by');
        });
    }
};
