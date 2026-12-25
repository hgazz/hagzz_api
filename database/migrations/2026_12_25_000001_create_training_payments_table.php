<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Kept without foreign keys: a payment must outlive what it paid for.
        Schema::create('training_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('training_id');
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3);
            $table->string('status', 20)->default('pending');
            $table->string('order_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'training_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('training_payments');
    }
};
