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
        if (! Schema::hasTable('expired_investments')) {
            Schema::create('expired_investments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('investment_id')->constrained('investments')->cascadeOnDelete()->unique();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
                $table->decimal('investment_amount', 15, 2);
                $table->enum('status', ['unpaid', 'paid'])->default('unpaid');
                $table->string('payment_method')->nullable();
                $table->string('transaction_number')->nullable();
                $table->text('remarks')->nullable();
                $table->string('image')->nullable();
                $table->dateTime('paid_at')->nullable();
                $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('expired_investments');
    }
};
