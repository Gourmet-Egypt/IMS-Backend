<?php

namespace App\Services\Commit;

use App\Models\PurchaseOrder;
use App\Models\TransferRequest;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Builds the perspective-specific PO PDF for the rebuilt commit flow (emails and
 * the stored/printed document both go through here). Renders the new commit
 * blades. Item transform shows Diff only on the last batch row of an item.
 */
class CommitTransferPdfBuilder
{
    /**
     * @param array<int, float>|null $receivedNow quantity received by this commit per
     *        entry ID; null when unknown (e.g. a PDF rebuilt later), shown blank.
     */
    public function __construct(private CommitReceiptLog $receipts) {}

    public function build(PurchaseOrder $order, string $perspective, ?array $receivedNow = null)
    {
        // Fall back to the configured store when the PO has none.
        if (empty($order->StoreID) || $order->StoreID == 0) {
            $order->StoreID = DB::table('Configuration')->value('StoreID');
        }

        $order->load([
            'condition.goodsType',
            'originCondition.goodsType',
            'entries.infos',
            'entries.itemById',
            'entries.transferRequest' => fn ($q) => $q->with('items'),
            'currentStore',
            'otherStore',
            'supplier',
            'processStart',
        ]);

        // Closed (status 2): every item, plus each partial receipt's qty and time.
        // Still open: only the items this commit received.
        $closed = (int) $order->Status === 2;
        $history = $closed && $this->tracksReceipts($perspective) ? $this->history($order) : null;
        $onlyReceivedNow = !$closed && $receivedNow !== null;

        $items = $this->transformItems($order, $perspective, $receivedNow, $history, $onlyReceivedNow);

        // Closing a receipt: short lines get their own table, and lines with
        // nothing received are listed only there.
        $missingItems = null;
        if ($closed && $this->tracksReceipts($perspective)) {
            $missingItems = $this->missingItems($order);
            $items = $items->reject(fn ($item) => $item->not_received)->values();
        } elseif ($perspective === 'from_store') {
            // Ordered items with nothing issued are listed only in the missing table.
            $missingItems = $this->notIssuedItems($order);
            $items = $items->reject(fn ($item) => $item->not_issued)->values();
        }

        // Partial supplier receipt: one summary row per item.
        $partialSupplier = !$closed && $perspective === 'supplier';
        if ($partialSupplier) {
            $items = $this->summaryRows($order, $receivedNow);
        }

        $paperSize = strtoupper(config('app.pdf_paper_size', 'A4'));
        $styleView = $paperSize === 'A5' ? 'commit.pdfs.styles.a5' : 'commit.pdfs.styles.a4';

        // One blade per perspective — no perspective conditionals in the templates.
        $view = match ($perspective) {
            'from_store' => 'commit.pdfs.from_store',
            'to_store'   => 'commit.pdfs.to_store',
            'supplier'   => 'commit.pdfs.supplier',
            'return_to_supplier' => 'commit.pdfs.return_to_supplier',
            default      => 'commit.pdfs.default',
        };

        $pdf = Pdf::loadView($view, [
            'purchaseOrder' => $order,
            'items' => $items,
            'condition' => $order->transfer_condition,
            // What the receiver leaves empty is taken from the sender's details.
            'permitNumber' => $order->condition?->delivery_permit_number ?: $order->originCondition?->delivery_permit_number,
            'itemTemp' => $order->condition?->item_temp ?: $order->originCondition?->item_temp,
            'receiverName' => $perspective === 'to_store' ? $this->receiverName($order) : null,
            'perspective' => $perspective,
            'styleView' => $styleView,
            'showReceivedNow' => $receivedNow !== null,
            'showReceipts' => $history !== null,
            'missingItems' => $missingItems,
            'partialSupplier' => $partialSupplier,
            // A partial note lists only this receipt, but counts every short item.
            'missingCount' => $partialSupplier ? $this->missingItems($order)->count() : null,
        ]);

        // Always A4 for printer compatibility (the A5 template is A4 with content
        // in the top half, cut after printing).
        $pdf->setPaper('a4', 'portrait');

        return $pdf;
    }

    private function tracksReceipts(string $perspective): bool
    {
        return in_array($perspective, ['to_store', 'default', 'supplier'], true);
    }

    /** Ordered quantity: the transfer request's, when there is one. */
    private function quantityRequested($entry)
    {
        $match = $entry->transferRequest?->items?->first(fn ($item) => $item->ID === $entry->ItemID);

        return $match->pivot->quantity ?? $entry->QuantityOrdered;
    }

    /**
     * Lines received short of what was ordered (or issued, if more was issued).
     */
    private function missingItems(PurchaseOrder $order)
    {
        return $order->entries->map(function ($entry) {
            $requested = (float) $this->quantityRequested($entry);
            $expected = max($requested, (float) $entry->infos->sum('quantity_issued'));
            $received = (float) $entry->QuantityReceivedToDate;

            return (object) [
                'lookupcode' => $entry->itemById->ItemLookupCode ?? '',
                'description' => $entry->ItemDescription,
                'quantity_requested' => $requested,
                'quantity_received_to_date' => $received,
                'remaining' => $expected - $received,
            ];
        })->filter(fn ($item) => $item->remaining > 0.0001)->values();
    }

    /** RMS sets QuantityReceivedToDate on commit, even for lines without batch records. */
    private function isIssued($entry): bool
    {
        return (float) $entry->infos->sum('quantity_issued') > 0
            || (float) $entry->QuantityReceivedToDate > 0;
    }

    /**
     * Transfer Out: ordered items with nothing issued. RMS deletes those lines
     * from the order when it commits, so they are read from the transfer request.
     * Null when there is no request to compare with and no unissued line is left:
     * the count is then unknown, not zero.
     */
    private function notIssuedItems(PurchaseOrder $order)
    {
        $issuedIds = $order->entries
            ->filter(fn ($entry) => $this->isIssued($entry))
            ->map(fn ($entry) => (int) $entry->ItemID)
            ->all();

        $request = TransferRequest::with('items')
            ->where('purchase_order_id', (string) $order->ID)
            ->first();

        $ordered = $order->entries->map(fn ($entry) => (object) [
            'item_id' => (int) $entry->ItemID,
            'lookupcode' => $entry->itemById->ItemLookupCode ?? '',
            'description' => $entry->ItemDescription,
            'quantity_requested' => (float) $this->quantityRequested($entry),
        ])->toBase()->concat(($request?->items ?? collect())->map(fn ($item) => (object) [
            'item_id' => (int) $item->ID,
            'lookupcode' => $item->ItemLookupCode,
            'description' => $item->Description,
            'quantity_requested' => (float) $item->pivot->quantity,
        ]));

        $missing = $ordered
            ->filter(fn ($item) => $item->quantity_requested > 0 && !in_array($item->item_id, $issuedIds, true))
            ->unique('item_id')
            ->values();

        return $request || $missing->isNotEmpty() ? $missing : null;
    }

    /**
     * One row per item received by this commit, with the dates of its latest
     * batch. When the receipt log is unknown, every ordered or received item is
     * listed and the last received quantity is left blank.
     */
    private function summaryRows(PurchaseOrder $order, ?array $receivedNow)
    {
        return $order->entries->filter(function ($entry) use ($receivedNow) {
            if ($receivedNow !== null) {
                return (float) ($receivedNow[$entry->ID] ?? 0) != 0;
            }

            return (float) $entry->QuantityOrdered != 0 || (float) $entry->QuantityReceivedToDate != 0;
        })->map(function ($entry) use ($receivedNow) {
            $requested = (float) $this->quantityRequested($entry);
            $received = (float) $entry->QuantityReceivedToDate;
            $latest = $entry->infos->sortBy('created_at')->last();

            return (object) [
                'lookupcode' => $entry->itemById->ItemLookupCode ?? '',
                'description' => $entry->ItemDescription,
                'quantity_requested' => $requested,
                'quantity_received_now' => $receivedNow === null ? null : (float) ($receivedNow[$entry->ID] ?? 0),
                'quantity_received_to_date' => $received,
                'remaining' => max(0, $requested - $received),
                'production_date' => $latest?->production_date,
                'expire_date' => $latest?->expire_date,
            ];
        })->values();
    }

    /** Who received: the cashier RMS logged on the latest receipt. */
    private function receiverName(PurchaseOrder $order): ?string
    {
        try {
            $storeId = (int) DB::table('Configuration')->value('StoreID');
            return $this->receipts->receiverName((int) $order->ID, $storeId);
        } catch (\Throwable $e) {
            Log::warning("PO {$order->ID} receiver name read failed", ['error' => $e->getMessage()]);
            return null;
        }
    }

    /** The receipt history only labels the PDF; a failure leaves its columns out. */
    private function history(PurchaseOrder $order): ?array
    {
        try {
            $storeId = (int) DB::table('Configuration')->value('StoreID');
            return $this->receipts->history((int) $order->ID, $storeId);
        } catch (\Throwable $e) {
            Log::warning("PO {$order->ID} receipt history read failed", ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * One receipt per row: the item's batch rows take the receipts in order,
     * and extra receipts get rows of their own under the item.
     */
    private function spreadReceipts(array &$items, int $firstRow, array $receipts): void
    {
        $lastRow = count($items) - 1;

        foreach (array_values($receipts) as $i => $receipt) {
            $row = $firstRow + $i;

            if ($row > $lastRow) {
                $items[] = [
                    'lookupcode' => $items[$firstRow]['lookupcode'],
                    'description' => $items[$firstRow]['description'],
                    'quantity_requested' => null,
                    'quantity_received' => null,
                    'quantity_received_to_date' => null,
                    'quantity_received_now' => null,
                    'quantity_IN' => null,
                    'production_date' => null,
                    'expire_date' => null,
                    'quantity_issued' => null,
                    'diff' => null,
                    'sn' => null,
                ];
                $row = count($items) - 1;
            }

            $items[$row]['receipt'] = $receipt;
        }
    }

    /** Batches with the same expiry date become one, their quantities added. */
    private function mergeByExpiry($infos)
    {
        return $infos
            ->groupBy(fn ($info) => $info->expire_date ? date('Y-m-d', strtotime((string) $info->expire_date)) : '')
            ->map(fn ($batches) => (object) [
                'quantity_issued' => $batches->sum('quantity_issued'),
                'quantity_IN' => $batches->sum('quantity_IN'),
                'production_date' => $batches->first()->production_date,
                'expire_date' => $batches->first()->expire_date,
                'SN' => $batches->first()->SN,
            ])
            ->values();
    }

    /**
     * One row per batch. Diff is a reconciliation total, so it is shown only on
     * the last batch row of an item (null on the others), like quantity_requested
     * is shown only on the first row.
     *   from_store (OUT) / supplier / return_to_supplier: Diff = issued - ordered
     *   to_store   (IN) : Diff = arrived (recorded total, plus any typed beyond issued) - issued
     * Received now / total received sit on the first row, like quantity_requested.
     */
    private function transformItems(
        PurchaseOrder $order,
        string $perspective,
        ?array $receivedNow = null,
        ?array $history = null,
        bool $onlyReceivedNow = false,
    )
    {
        $items = [];

        foreach ($order->entries as $entry) {
            $receivedToDate = (float) $entry->QuantityReceivedToDate;
            $entryReceivedNow = $receivedNow === null ? null : (float) ($receivedNow[$entry->ID] ?? 0);
            $totalIssued = (float) $entry->infos->sum('quantity_issued');
            $entryReceipts = $history === null ? null : ($history[$entry->ID] ?? []);

            // Partial commit: list only the lines this commit received.
            if ($onlyReceivedNow && $entryReceivedNow == 0) {
                continue;
            }

            if ($perspective === 'supplier' && (float) $entry->QuantityOrdered == 0 && $receivedToDate == 0) {
                continue;
            }

            $quantityRequested = $this->quantityRequested($entry);

            if ($perspective === 'from_store'
                && (float) $quantityRequested == 0
                && (float) $entry->infos->sum('quantity_issued') == 0) {
                continue;
            }

            // Transfer notes list an item once per expiry date, with all its
            // receipts combined; other notes keep one row per batch.
            $infos = $entry->infos;
            if (in_array($perspective, ['to_store', 'from_store'], true)) {
                $infos = $this->mergeByExpiry($infos);
                if (!empty($entryReceipts)) {
                    $entryReceipts = [[
                        'qty' => array_sum(array_column($entryReceipts, 'qty')),
                        'at' => max(array_column($entryReceipts, 'at')),
                    ]];
                }
            }

            $firstRow = count($items);
            $cumulativeIssued = 0;
            $isFirstRow = true;
            $lastIndex = $infos->count() - 1;
            $issuedVsOrdered = $perspective !== 'to_store' && $perspective !== 'default';
            // RMS caps the recorded total at the issued quantity, so units beyond
            // it show only in what the receiver typed (quantity_IN).
            $typed = (float) $entry->infos->sum('quantity_IN');
            $extra = !$issuedVsOrdered && $typed > $totalIssued && $receivedToDate >= $totalIssued
                ? max(0, $typed - $receivedToDate)
                : 0;
            $arrived = $receivedToDate + $extra;
            if ($extra > 0) {
                if ($entryReceivedNow > 0) {
                    $entryReceivedNow += $extra;
                }
                if (!empty($entryReceipts)) {
                    $entryReceipts[array_key_last($entryReceipts)]['qty'] += $extra;
                }
            }

            foreach ($infos as $index => $info) {
                $cumulativeIssued += $info->quantity_issued ?? 0;

                $diff = $index === $lastIndex
                    ? ($issuedVsOrdered
                        ? $cumulativeIssued - $quantityRequested
                        : $arrived - $totalIssued)
                    : null;

                $items[] = [
                    'lookupcode' => $entry->itemById->ItemLookupCode ?? '',
                    'description' => $entry->ItemDescription,
                    'quantity_requested' => $isFirstRow ? $quantityRequested : null,
                    'quantity_received' => $entry->QuantityReceived,
                    'quantity_received_to_date' => $isFirstRow ? $arrived : null,
                    'quantity_received_now' => $isFirstRow ? $entryReceivedNow : null,
                    'quantity_IN' => $info->quantity_IN ?? 0,
                    'production_date' => $info->production_date,
                    'expire_date' => $info->expire_date,
                    'quantity_issued' => $info->quantity_issued ?? 0,
                    'diff' => $diff,
                    'sn' => $info->SN,
                ];

                $isFirstRow = false;
            }

            if ($entry->infos->isEmpty()) {
                $items[] = [
                    'lookupcode' => $entry->itemById->ItemLookupCode ?? '',
                    'description' => $entry->ItemDescription,
                    'quantity_requested' => $quantityRequested,
                    'quantity_received' => $entry->QuantityReceived,
                    'quantity_received_to_date' => $entry->QuantityReceivedToDate,
                    'quantity_received_now' => $entryReceivedNow,
                    'quantity_IN' => 0,
                    'production_date' => null,
                    'expire_date' => null,
                    'quantity_issued' => 0,
                    'diff' => $perspective !== 'to_store' && $perspective !== 'default' ? -$quantityRequested : $receivedToDate,
                    'sn' => null,
                ];
            }

            if ($entryReceipts !== null) {
                $this->spreadReceipts($items, $firstRow, $entryReceipts);
            }

            for ($row = $firstRow; $row < count($items); $row++) {
                $items[$row]['not_received'] = $receivedToDate <= 0;
                $items[$row]['not_issued'] = !$this->isIssued($entry);
            }
        }

        return collect($items)->map(fn ($item) => (object) $item);
    }
}
