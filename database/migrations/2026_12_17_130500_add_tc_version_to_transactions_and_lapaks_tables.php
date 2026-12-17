<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->string('tc_version', 32)->nullable()->after('tc_accepted_at');
        });

        Schema::table('lapaks', function (Blueprint $table): void {
            $table->string('tc_version', 32)->nullable()->after('tc_accepted_at');
        });
    }

    public function down(): void
    {
        Schema::table('lapaks', function (Blueprint $table): void {
            $table->dropColumn('tc_version');
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropColumn('tc_version');
        });
    }
};
