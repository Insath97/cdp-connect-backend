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
            if (! Schema::hasColumn('expired_investments', 'verification_status')) {
                $table->enum('verification_status', ['pending', 'verified', 'rejected'])
                    ->default('pending')
                    ->after('investment_amount');
            }
            if (! Schema::hasColumn('expired_investments', 'verified_at')) {
                $table->dateTime('verified_at')->nullable()->after('verification_status');
            }
            if (! Schema::hasColumn('expired_investments', 'verified_by')) {
                $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('expired_investments', 'is_account_changed')) {
                $table->boolean('is_account_changed')->default(false)->after('verified_by');
            }
            if (! Schema::hasColumn('expired_investments', 'old_account_number')) {
                $table->string('old_account_number')->nullable()->after('is_account_changed');
            }
            if (! Schema::hasColumn('expired_investments', 'new_account_number')) {
                $table->string('new_account_number')->nullable()->after('old_account_number');
            }
            if (! Schema::hasColumn('expired_investments', 'bank_name')) {
                $table->string('bank_name')->nullable()->after('new_account_number');
            }
            if (! Schema::hasColumn('expired_investments', 'branch_name')) {
                $table->string('branch_name')->nullable()->after('bank_name');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('expired_investments', function (Blueprint $table) {
            if (Schema::hasColumn('expired_investments', 'verified_by')) {
                $table->dropForeign(['verified_by']);
                $table->dropColumn('verified_by');
            }

            $columnsToDrop = [];
            foreach (['verification_status', 'verified_at', 'is_account_changed', 'old_account_number', 'new_account_number', 'bank_name', 'branch_name'] as $col) {
                if (Schema::hasColumn('expired_investments', $col)) {
                    $columnsToDrop[] = $col;
                }
            }

            if (! empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
