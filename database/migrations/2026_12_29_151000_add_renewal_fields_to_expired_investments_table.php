<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('expired_investments', function (Blueprint $table) {
            if (!Schema::hasColumn('expired_investments', 'is_renewed')) {
                $table->boolean('is_renewed')->default(false)->index()->after('status');
            }
            if (!Schema::hasColumn('expired_investments', 'renewed_investment_id')) {
                $table->foreignId('renewed_investment_id')
                    ->nullable()
                    ->after('is_renewed')
                    ->constrained('investments')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('expired_investments', 'renewed_at')) {
                $table->timestamp('renewed_at')->nullable()->after('renewed_investment_id');
            }
            if (!Schema::hasColumn('expired_investments', 'renewed_by')) {
                $table->foreignId('renewed_by')
                    ->nullable()
                    ->after('renewed_at')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expired_investments', function (Blueprint $table) {
            if (Schema::hasColumn('expired_investments', 'renewed_by')) {
                $table->dropForeign(['renewed_by']);
                $table->dropColumn('renewed_by');
            }
            if (Schema::hasColumn('expired_investments', 'renewed_at')) {
                $table->dropColumn('renewed_at');
            }
            if (Schema::hasColumn('expired_investments', 'renewed_investment_id')) {
                $table->dropForeign(['renewed_investment_id']);
                $table->dropColumn('renewed_investment_id');
            }
            if (Schema::hasColumn('expired_investments', 'is_renewed')) {
                $table->dropColumn('is_renewed');
            }
        });
    }
};
