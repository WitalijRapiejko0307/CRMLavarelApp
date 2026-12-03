<?php

namespace App\Services;

use App\Models\BelpostLabelLog;
use App\Models\MailBatch;
use App\Models\Order;
use App\Models\OrderStatusHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes a batch on Belpost first, then hides it in CRM (soft delete) and
 * returns its orders to the «Отправить» queue so they can be put into another batch.
 * Nothing is changed in CRM unless Belpost deleted the batch (or reports it as not found).
 */
class BelpostBatchDeletionService
{
    public const RESET_STATUS = 'Отправить';
    public const NOTE         = 'Партия Белпочты удалена: заказ возвращён на оформление';

    /**
     * @return array{success: bool, already_deleted: bool, orders_released: int, message: string}
     */
    public function delete(MailBatch $batch, int $userId): array
    {
        $startedAt = microtime(true);

        try {
            $deletedNow = (new BelpostService((int) $batch->tenant_id))->deleteList($batch);
        } catch (Throwable $e) {
            $this->log($batch, $userId, BelpostLabelLog::RESULT_ERROR, null, $e->getMessage(), $startedAt);

            return [
                'success'         => false,
                'already_deleted' => false,
                'orders_released' => 0,
                'message'         => 'Белпочта не удалила партию: ' . $e->getMessage(),
            ];
        }

        try {
            $released = DB::transaction(function () use ($batch, $userId) {
                $count = $this->releaseOrders($batch);
                $batch->deleted_by = $userId ?: null;
                $batch->save();
                $batch->delete();

                return $count;
            });
        } catch (Throwable $e) {
            // Deleted on Belpost, but CRM cleanup failed: safe to retry (404 is treated as success).
            Log::error('BelpostBatchDeletionService: CRM cleanup failed after Belpost delete', [
                'batch_id' => $batch->id,
                'error'    => $e->getMessage(),
            ]);
            $this->log($batch, $userId, BelpostLabelLog::RESULT_ERROR, null, 'CRM cleanup: ' . $e->getMessage(), $startedAt);

            return [
                'success'         => false,
                'already_deleted' => false,
                'orders_released' => 0,
                'message'         => 'Партия удалена на Белпочте, но не в CRM. Повторите удаление.',
            ];
        }

        $this->log($batch, $userId, BelpostLabelLog::RESULT_SUCCESS, $released, $deletedNow ? null : 'not_found_on_belpost', $startedAt);

        return [
            'success'         => true,
            'already_deleted' => !$deletedNow,
            'orders_released' => $released,
            'message'         => $deletedNow ? 'Партия удалена' : 'Партия не найдена на Белпочте, удалена в CRM',
        ];
    }

    private function releaseOrders(MailBatch $batch): int
    {
        $count = 0;

        $batch->orders()->get()->each(function (Order $order) use (&$count) {
            $order->statusChangeNote = self::NOTE;
            $statusUnchanged         = $order->status === self::RESET_STATUS;

            $order->update([
                'status'                           => self::RESET_STATUS,
                'track_number'                     => null,
                'mail_batch_id'                    => null,
                'belpost_mailing_item_id'          => null,
                'belpost_partial_receipt_complete' => false,
            ]);

            // The observer writes history only on a status change; keep a record anyway.
            if ($statusUnchanged) {
                OrderStatusHistory::create([
                    'order_id'    => $order->id,
                    'from_status' => self::RESET_STATUS,
                    'to_status'   => self::RESET_STATUS,
                    'user_id'     => auth()->id(),
                    'created_at'  => now(),
                    'note'        => self::NOTE,
                ]);
            }

            $order->statusChangeNote = null;
            $count++;
        });

        return $count;
    }

    private function log(MailBatch $batch, int $userId, string $result, ?int $orders, ?string $message, float $startedAt): void
    {
        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        try {
            Log::channel('belpost_labels')->{$result === BelpostLabelLog::RESULT_ERROR ? 'error' : 'info'}('belpost.batch_delete', [
                'tenant_id' => $batch->tenant_id,
                'user_id'   => $userId,
                'batch_id'  => $batch->id,
                'orders'    => $orders,
                'result'    => $result,
                'message'   => $message,
            ]);
        } catch (Throwable) {
            // ignore
        }

        try {
            BelpostLabelLog::create([
                'tenant_id'     => $batch->tenant_id,
                'mail_batch_id' => $batch->id,
                'user_id'       => $userId ?: null,
                'kind'          => BelpostLabelLog::KIND_DELETE,
                'orders_count'  => $orders,
                'result'        => $result,
                'error_message' => $message !== null ? mb_substr($message, 0, 500) : null,
                'duration_ms'   => $durationMs,
            ]);
        } catch (Throwable $e) {
            Log::warning('BelpostBatchDeletionService: DB log failed', ['error' => $e->getMessage()]);
        }
    }
}
