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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'join_date')) {
                $table->date('join_date')->nullable()->after('employee_code');
            }
            if (!Schema::hasColumn('users', 'end_date')) {
                $table->date('end_date')->nullable()->after('join_date');
            }
            if (!Schema::hasColumn('users', 'deactivation_type')) {
                $table->enum('deactivation_type', ['temporary', 'permanent'])->nullable()->after('end_date');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $columns = ['deactivation_type', 'end_date', 'join_date'];
            foreach ($columns as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
