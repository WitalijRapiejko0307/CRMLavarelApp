<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->index(['tenant_id', 'date'], 'expenses_tenant_date_index');
        });

        Schema::table('income', function (Blueprint $table) {
            $table->index(['tenant_id', 'date'], 'income_tenant_date_index');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table) {
            $table->dropIndex('expenses_tenant_date_index');
        });

        Schema::table('income', function (Blueprint $table) {
            $table->dropIndex('income_tenant_date_index');
        });
    }
};
