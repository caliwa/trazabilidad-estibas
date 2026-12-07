<?php

namespace App\Domain\Integration;

use App\Domain\Integration\Enums\SapDocumentStatus;
use App\Domain\Transfers\Enums\TransferPurpose;
use App\Models\InventoryTransfer;
use App\Models\ProductionReceipt;

/**
 * Open novelties with SAP: receipts and transfers left pending
 * reconciliation (SAP refused them, did not answer, or holds a document
 * that does not match). While an order has one, no new SAP document of that
 * order is created: not a receipt, a transfer to 05 or a transfer to the
 * non-conforming warehouse. Only the retry of a corrected novelty goes.
 */
class SapNovelties
{
    /**
     * The first open novelty of the order, described for a person, or null.
     */
    public function firstFor(int $orderId, ProductionReceipt|InventoryTransfer|null $except = null): ?string
    {
        $receipt = ProductionReceipt::query()
            ->where('production_order_id', $orderId)
            ->where('status', SapDocumentStatus::PendingReconciliation)
            ->when($except instanceof ProductionReceipt, fn ($q) => $q->whereKeyNot($except?->id))
            ->orderBy('id')
            ->first(['id', 'last_error_message']);

        if ($receipt !== null) {
            return 'recibo de producción #'.$receipt->id.$this->why($receipt->last_error_message);
        }

        $transfer = InventoryTransfer::query()
            ->where('status', SapDocumentStatus::PendingReconciliation)
            ->whereHas('lines', fn ($q) => $q->whereIn('pallet_id', fn ($p) => $p->select('id')->from('pallets')->where('production_order_id', $orderId)))
            ->when($except instanceof InventoryTransfer, fn ($q) => $q->whereKeyNot($except?->id))
            ->orderBy('id')
            ->first(['id', 'purpose', 'last_error_message']);

        if ($transfer !== null) {
            $kind = $transfer->purpose === TransferPurpose::NonConforming ? 'traslado a no conforme' : 'traslado a 05';

            return "{$kind} #{$transfer->id}".$this->why($transfer->last_error_message);
        }

        return null;
    }

    /**
     * Orders with an open novelty, among these.
     *
     * @param  list<int>  $orderIds
     * @return list<int>
     */
    public function ordersWithNovelty(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $fromReceipts = ProductionReceipt::query()
            ->whereIn('production_order_id', $orderIds)
            ->where('status', SapDocumentStatus::PendingReconciliation)
            ->distinct()
            ->pluck('production_order_id');

        $fromTransfers = InventoryTransfer::query()
            ->join('inventory_transfer_pallets as l', 'l.inventory_transfer_id', '=', 'inventory_transfers.id')
            ->join('pallets as p', 'p.id', '=', 'l.pallet_id')
            ->whereIn('p.production_order_id', $orderIds)
            ->where('inventory_transfers.status', SapDocumentStatus::PendingReconciliation)
            ->distinct()
            ->pluck('p.production_order_id');

        return array_values(array_unique(array_map(intval(...), $fromReceipts->merge($fromTransfers)->all())));
    }

    private function why(?string $message): string
    {
        return $message === null || $message === '' ? '' : ': '.mb_substr($message, 0, 160);
    }
}
