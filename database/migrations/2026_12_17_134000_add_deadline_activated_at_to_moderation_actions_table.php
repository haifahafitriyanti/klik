<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moderation_actions', function (Blueprint $table): void {
            $table->timestamp('deadline_activated_at')->nullable()->after('response_deadline');
        });
    }

    public function down(): void
    {
        Schema::table('moderation_actions', function (Blueprint $table): void {
            $table->dropColumn('deadline_activated_at');
        });
    }
};
