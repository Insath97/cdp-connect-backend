<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('employee_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('employee_code')->index();
            $table->enum('action_type', [
                'joined',
                'temporary_inactive',
                'permanent_inactive',
                'reactivated',
                'rejoined',
            ]);
            $table->enum('deactivation_type', ['temporary', 'permanent'])->nullable();
            $table->date('join_date')->nullable();
            $table->date('end_date')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('action_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Backfill existing hierarchy users into employee_histories
        if (Schema::hasTable('users')) {
            $existingHierarchyUsers = DB::table('users')
                ->where('user_type', 'hierarchy')
                ->whereNotNull('employee_code')
                ->get();

            $now = now();
            foreach ($existingHierarchyUsers as $user) {
                $joinDate = $user->join_date
                    ?? ($user->created_at ? date('Y-m-d', strtotime($user->created_at)) : date('Y-m-d'));

                DB::table('users')
                    ->where('id', $user->id)
                    ->update([
                        'join_date' => $joinDate,
                        'deactivation_type' => $user->is_active ? null : 'temporary',
                    ]);

                DB::table('employee_histories')->insert([
                    'user_id' => $user->id,
                    'employee_code' => $user->employee_code,
                    'action_type' => 'joined',
                    'deactivation_type' => null,
                    'join_date' => $joinDate,
                    'end_date' => null,
                    'reason' => 'Initial record migrated from existing users table',
                    'action_by' => null,
                    'created_at' => $user->created_at ?? $now,
                    'updated_at' => $now,
                ]);

                if (!$user->is_active) {
                    DB::table('employee_histories')->insert([
                        'user_id' => $user->id,
                        'employee_code' => $user->employee_code,
                        'action_type' => 'temporary_inactive',
                        'deactivation_type' => 'temporary',
                        'join_date' => $joinDate,
                        'end_date' => null,
                        'reason' => 'Migrated inactive user status',
                        'action_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('employee_histories');
    }
};
