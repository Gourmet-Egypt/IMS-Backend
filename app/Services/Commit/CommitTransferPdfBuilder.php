<?php

namespace App\Services\Commit;

use App\Models\PurchaseOrder;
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
            'perspective' => $perspective,
            'styleView' => $styleView,
            'showReceivedNow' => $receivedNow !== null,
            'showReceipts' => $history !== null,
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

    /**
     * One row per batch. Diff is a reconciliation total, so it is shown only on
     * the last batch row of an item (null on the others), like quantity_requested
     * is shown only on the first row.
     *   from_store (OUT) / supplier / return_to_supplier: Diff = issued - ordered
     *   to_store   (IN) : Diff = total received (QuantityReceivedToDate) - issued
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

            $quantityRequested = $entry->QuantityOrdered;

            if ($entry->transferRequest && $entry->transferRequest->items) {
                $matchingItem = $entry->transferRequest->items->first(
                    fn ($item) => $item->ID === $entry->ItemID
                );

                if ($matchingItem && isset($matchingItem->pivot->quantity)) {
                    $quantityRequested = $matchingItem->pivot->quantity;
                }
            }

            if ($perspective === 'from_store'
                && (float) $quantityRequested == 0
                && (float) $entry->infos->sum('quantity_issued') == 0) {
                continue;
            }

            $firstRow = count($items);
            $cumulativeIssued = 0;
            $isFirstRow = true;
            $lastIndex = $entry->infos->count() - 1;
            $issuedVsOrdered = $perspective !== 'to_store' && $perspective !== 'default';

            foreach ($entry->infos as $index => $info) {
                $cumulativeIssued += $info->quantity_issued ?? 0;

                $diff = $index === $lastIndex
                    ? ($issuedVsOrdered
                        ? $cumulativeIssued - $quantityRequested
                        : $receivedToDate - $totalIssued)
                    : null;

                $items[] = [
                    'lookupcode' => $entry->itemById->ItemLookupCode ?? '',
                    'description' => $entry->ItemDescription,
                    'quantity_requested' => $isFirstRow ? $quantityRequested : null,
                    'quantity_received' => $entry->QuantityReceived,
                    'quantity_received_to_date' => $isFirstRow ? $entry->QuantityReceivedToDate : null,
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
        }

        return collect($items)->map(fn ($item) => (object) $item);
    }
}
