<?php

namespace App\Services\Commit;

use App\Models\Cashier;
use App\Models\InventoryTransferLog;

/**
 * Works out what a single commit received, per order line.
 *
 * RMS keeps QuantityReceivedToDate as a running total and the saved batches
 * are not reliable per receipt, but it writes one InventoryTransferLog row per
 * line for every receipt. Take the newest log ID before calling RMS; the
 * rows added after it are this receipt.
 */
class CommitReceiptLog
{
    public function marker(CommitContext $ctx): int
    {
        return (int) $this->query($ctx)->max('ID');
    }

    /**
     * @return array<int, float> quantity received now, keyed by PurchaseOrderEntry ID
     */
    public function receivedSince(CommitContext $ctx, int $marker): array
    {
        return $this->query($ctx)
            ->where('ID', '>', $marker)
            ->groupBy('ReferenceEntryID')
            ->selectRaw('ReferenceEntryID, SUM(Quantity) AS qty')
            ->pluck('qty', 'ReferenceEntryID')
            ->map(fn ($qty) => (float) $qty)
            ->all();
    }

    /**
     * Every receipt of the order, per line: quantity and time, oldest first.
     * Used on the closing PDF so it lists what each partial commit received.
     *
     * @return array<int, list<array{qty: float, at: string}>> keyed by PurchaseOrderEntry ID
     */
    public function history(int $orderId, int $storeId): array
    {
        return $this->baseQuery($orderId, $storeId)
            ->groupBy('ReferenceEntryID', 'DateTransferred')
            ->selectRaw('ReferenceEntryID, DateTransferred, SUM(Quantity) AS qty')
            ->orderBy('DateTransferred')
            ->get()
            ->groupBy('ReferenceEntryID')
            ->map(fn ($rows) => $rows->map(fn ($row) => [
                'qty' => (float) $row->qty,
                'at'  => (string) $row->DateTransferred,
            ])->values()->all())
            ->all();
    }

    public function receiverName(int $orderId, int $storeId): ?string
    {
        $cashierId = $this->baseQuery($orderId, $storeId)->orderByDesc('ID')->value('CashierID');

        return $cashierId ? Cashier::find($cashierId)?->Name : null;
    }

    /**
     * Read the store database RMS commits into: its log rows reach HQ
     * (sqlsrv_rms) only later through replication, so HQ can miss them.
     */
    private function query(CommitContext $ctx)
    {
        return $this->baseQuery($ctx->order->ID, $ctx->storeId);
    }

    private function baseQuery(int $orderId, int $storeId)
    {
        return InventoryTransferLog::on(config('database.default'))
            ->where('Type', InventoryTransferLog::TYPE_PURCHASE_ORDER)
            ->where('ReferenceID', $orderId)
            ->where('StoreID', $storeId);
    }
}
