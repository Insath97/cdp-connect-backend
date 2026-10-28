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
        Schema::create('investment_nocs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('investment_id')->constrained('investments')->cascadeOnDelete();
            $table->foreignId('expired_investment_id')->nullable()->constrained('expired_investments')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();

            // Certificate Identifier
            $table->string('noc_number')->unique();

            // Witness 1
            $table->string('witness_one_name');
            $table->string('witness_one_nic');

            // Witness 2
            $table->string('witness_two_name');
            $table->string('witness_two_nic');

            // Financial & Timeline Details
            $table->decimal('investment_amount', 15, 2);
            $table->text('investment_amount_in_words');
            $table->date('reservation_date');
            $table->date('expired_date');
            $table->decimal('maturity_amount', 15, 2)->default(0.00);
            $table->decimal('total_amount', 15, 2)->default(0.00);

            // Verification Details
            $table->enum('verification_status', ['pending', 'verified', 'rejected'])->default('verified');
            $table->dateTime('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('remarks')->nullable();

            $table->timestamps();
            $table->softDeletes();

            $table->index(['investment_id', 'verification_status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('investment_nocs');
    }
};
