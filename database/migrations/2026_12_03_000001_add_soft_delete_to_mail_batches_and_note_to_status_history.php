<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_batches', function (Blueprint $table) {
            $table->timestamp('deleted_at')->nullable()->index();
            $table->unsignedBigInteger('deleted_by')->nullable();
        });

        Schema::table('order_status_history', function (Blueprint $table) {
            $table->string('note', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('order_status_history', function (Blueprint $table) {
            $table->dropColumn('note');
        });

        Schema::table('mail_batches', function (Blueprint $table) {
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['deleted_at', 'deleted_by']);
        });
    }
};
