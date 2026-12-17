<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('belpost_item_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mail_batch_id')->constrained('mail_batches')->cascadeOnDelete();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('belpost_item_id', 50)->nullable();
            $table->string('s10code', 30)->nullable();
            // pending | linked | deleted | delete_failed | failed
            $table->string('status', 20)->default('pending');
            // Fingerprint of the request — only to recognise our own item after an unknown outcome (timeout)
            $table->string('phone', 20)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->unsignedInteger('weight')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestamps();

            $table->index(['mail_batch_id', 'status']);
            $table->index(['mail_batch_id', 'order_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('belpost_item_logs');
    }
};
