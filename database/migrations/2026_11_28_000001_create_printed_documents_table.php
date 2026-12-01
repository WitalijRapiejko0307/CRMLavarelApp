<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Журнал печати ТН-2 / ТТН-1 на бланках строгой отчётности.
        // Номера бланков не пишем: они проставлены типографией до печати.
        Schema::create('printed_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->index();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('doc_type', 8);               // tn | ttn
            $table->unsignedTinyInteger('copies');       // экземпляров на заказ
            $table->unsignedTinyInteger('appendix_sheets')->default(0); // листов приложения на экземпляр
            $table->string('batch_id', 36)->index();     // одна печать = один пакет
            $table->json('snapshot')->nullable();        // ставка НДС, отправитель, транспорт, итоги
            $table->timestamp('printed_at')->nullable();

            $table->index(['tenant_id', 'order_id', 'doc_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('printed_documents');
    }
};
