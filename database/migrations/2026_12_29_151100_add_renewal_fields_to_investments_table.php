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
        Schema::table('investments', function (Blueprint $table) {
            if (!Schema::hasColumn('investments', 'is_renewal')) {
                $table->boolean('is_renewal')->default(false)->index()->after('investment_type');
            }
            if (!Schema::hasColumn('investments', 'renewed_from_investment_id')) {
                $table->foreignId('renewed_from_investment_id')
                    ->nullable()
                    ->after('is_renewal')
                    ->constrained('investments')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('investments', 'renewal_bonus_percentage')) {
                $table->decimal('renewal_bonus_percentage', 5, 2)->default(0.00)->after('renewed_from_investment_id');
            }
            if (!Schema::hasColumn('investments', 'renewal_bonus_amount')) {
                $table->decimal('renewal_bonus_amount', 15, 2)->default(0.00)->after('renewal_bonus_percentage');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('investments', function (Blueprint $table) {
            if (Schema::hasColumn('investments', 'renewal_bonus_amount')) {
                $table->dropColumn('renewal_bonus_amount');
            }
            if (Schema::hasColumn('investments', 'renewal_bonus_percentage')) {
                $table->dropColumn('renewal_bonus_percentage');
            }
            if (Schema::hasColumn('investments', 'renewed_from_investment_id')) {
                $table->dropForeign(['renewed_from_investment_id']);
                $table->dropColumn('renewed_from_investment_id');
            }
            if (Schema::hasColumn('investments', 'is_renewal')) {
                $table->dropColumn('is_renewal');
            }
        });
    }
};
