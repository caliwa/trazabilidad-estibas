<?php

namespace App\Domain\Transfers\Actions;

use App\Domain\Audits\Enums\AuditStatus;
use App\Domain\Audits\Enums\CountStatus;
use App\Domain\Integration\Enums\PalletHold;
use App\Domain\Integration\Enums\SapDocumentStatus;
use App\Domain\Integration\SapNovelties;
use App\Domain\Quality\Enums\QualityStatus;
use App\Domain\Receipts\Enums\ReceiptStatus;
use App\Domain\Shared\TraceContext;
use App\Domain\Shared\TraceEventType;
use App\Domain\Transfers\Enums\TransferMode;
use App\Domain\Transfers\Enums\TransferPurpose;
use App\Domain\Transfers\Enums\TransferStatus;
use App\Domain\Transfers\Exceptions\TransferRuleViolation;
use App\Domain\Transfers\TransferLimit;
use App\Enums\Permission;
use App\Integrations\Sap\Dto\Quantity;
use App\Jobs\SendInventoryTransfer;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferPallet;
use App\Models\Pallet;
use App\Models\PalletAudit;
use App\Models\ProductionOrder;
use App\Models\ProductionReceiptPallet;
use App\Models\User;
use App\Services\TraceLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Creates the stock transfer to 05 of audited pallets, one document per
 * pallet: from 04, or from the non-conforming warehouse (11C) for a pallet
 * quality held there and released.
 *
 * The normal path is automatic: SubmitBlindCount calls this inside the
 * same transaction that approves the count, so an approved count without
 * its transfer request cannot exist. The manual path is only a retry, for
 * a pallet whose transfer SAP rejected or that was counted before this
 * became automatic.
 *
 * An open order whose transfers reached the limit (TransferLimit) takes no
 * more: the transfer that crosses it goes, the next ones wait until the
 * order is closed in SAP or a supervisor lets it go on.
 *
 * What is transferred is exactly what SAP received: each line takes the
 * quantity and conversion factor of the pallet's confirmed receipt line,
 * and links the approved audit that made it eligible.
 */
class RequestInventoryTransfers
{
    public function __construct(private readonly TraceLogger $trace, private readonly TransferLimit $limit, private readonly SapNovelties $novelties) {}

    /**
     * @param  list<int>  $palletIds
     * @param  bool  $automatic  part of an approved blind count; a manual retry needs transfers.reconcile
     * @param  int|null  $retryOf  the pending transfer this one retries (RetrySapDocument already closed it)
     * @return list<InventoryTransfer>
     */
    public function handle(User $user, array $palletIds, TraceContext $ctx, bool $automatic = false, ?int $retryOf = null): array
    {
        if (! $automatic) {
            Gate::forUser($user)->authorize(Permission::TransfersReconcile->value);
        }

        $palletIds = array_values(array_unique(array_map('intval', $palletIds)));

        if ($palletIds === []) {
            throw TransferRuleViolation::noPallets();
        }

        $transfers = DB::transaction(function () use ($user, $palletIds, $ctx, $retryOf): array {
            // Fixed order so overlapping requests never deadlock.
            $pallets = Pallet::query()->whereKey($palletIds)->orderBy('id')->lockForUpdate()->get();

            if ($pallets->count() !== count($palletIds)) {
                throw TransferRuleViolation::missing();
            }

            $sources = [];
            foreach ($pallets as $pallet) {
                if ($pallet->audit_status !== AuditStatus::Approved) {
                    throw TransferRuleViolation::notApproved($pallet->pallet_code);
                }

                if ($pallet->quality_status->blocksFlow()) {
                    throw TransferRuleViolation::heldByQuality($pallet->pallet_code, $pallet->quality_status->label());
                }

                if (! in_array($pallet->transfer_status, [TransferStatus::Ready, TransferStatus::Failed], true)) {
                    throw TransferRuleViolation::notAvailable($pallet->pallet_code, $pallet->transfer_status->label());
                }

                $receiptLine = ProductionReceiptPallet::query()->where('pallet_id', $pallet->id)->where('hold_status', PalletHold::Confirmed)->first();

                if ($pallet->receipt_status !== ReceiptStatus::Confirmed || $receiptLine === null) {
                    throw TransferRuleViolation::noConfirmedReceipt($pallet->pallet_code);
                }

                $audit = PalletAudit::query()->where('pallet_id', $pallet->id)->where('status', CountStatus::Approved)->latest('id')->firstOrFail();
                $sources[$pallet->id] = [$receiptLine, $audit];
            }

            // Pallets first, then their orders, both in a fixed order: the same as the blind count.
            $orderIds = $pallets->pluck('production_order_id')->unique()->sort()->values()->all();
            $orders = ProductionOrder::query()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $created = [];
            foreach ($pallets as $pallet) {
                $order = $orders[$pallet->production_order_id];
                // An open novelty with SAP stops every new document of the order; only its corrected retry goes.
                $novelty = $retryOf === null ? $this->novelties->firstFor($order->id) : null;
                if ($novelty !== null) {
                    throw TransferRuleViolation::orderHasNovelty($order->ref, $novelty);
                }

                $before = $this->limit->status($order);

                // The transfer that crosses the limit goes; after it, none until the order is closed in SAP.
                if ($before['blocked']) {
                    throw TransferRuleViolation::orderAtLimit($order->ref, $before['limit']);
                }

                $created[] = $this->create($user, $pallet, $sources[$pallet->id], $ctx, $retryOf);

                $after = $this->limit->status($order);
                if ($after['blocked'] && ! $before['reached']) {
                    $this->trace->record($ctx, TraceEventType::ProductionOrderTransferLimitReached, $order,
                        reason: "La OF {$order->ref} llegó al {$after['percent']} % de lo planificado en 05 (límite {$after['limit']} %). Hay que cerrarla en SAP para trasladar el resto.",
                        context: ['limit_percent' => $after['limit'], 'committed_micro' => $after['committed_micro'], 'planned_micro' => $after['planned_micro']],
                    );
                }
            }

            return $created;
        });

        // After the outermost commit: when called from the blind count, that is the count's.
        foreach ($transfers as $transfer) {
            SendInventoryTransfer::dispatch($transfer->id)->afterCommit();
        }

        return $transfers;
    }

    /**
     * Where the pallet is in SAP before the CEDI: 04 once received, or the
     * non-conforming warehouse if quality held it there and then released
     * it (it stays there until this transfer takes it to 05).
     */
    private function currentWarehouse(Pallet $pallet): string
    {
        $inNonConforming = $pallet->quality_status === QualityStatus::Released
            && InventoryTransferPallet::query()
                ->where('pallet_id', $pallet->id)
                ->whereHas('inventoryTransfer', fn ($q) => $q->where('purpose', TransferPurpose::NonConforming)->where('status', SapDocumentStatus::Confirmed))
                ->exists();

        return config()->string($inNonConforming ? 'sap.warehouses.non_conforming' : 'sap.warehouses.transfer_from');
    }

    /**
     * @param  array{ProductionReceiptPallet, PalletAudit}  $source
     */
    private function create(User $user, Pallet $pallet, array $source, TraceContext $ctx, ?int $retryOf): InventoryTransfer
    {
        [$receiptLine, $audit] = $source;
        $uuid = (string) Str::uuid();
        $from = $this->currentWarehouse($pallet);
        $to = config()->string('sap.warehouses.transfer_to');
        $quantity = Quantity::ofBoxes($pallet->boxes_count, $receiptLine->units_per_box)->value;

        $payload = [
            'request_uuid' => $uuid,
            'from_warehouse' => $from,
            'to_warehouse' => $to,
            'lines' => [[
                'item_code' => $pallet->item_code,
                'lot_code' => $pallet->lot_code,
                'quantity' => $quantity,
                'warehouse' => $to,
            ]],
        ];

        $transfer = new InventoryTransfer;
        $transfer->forceFill([
            'request_uuid' => $uuid,
            'mode' => TransferMode::Individual,
            'retry_of_id' => $retryOf,
            'from_warehouse' => $from,
            'to_warehouse' => $to,
            'status' => SapDocumentStatus::Requested,
            'payload' => $payload,
            'payload_hash' => hash('sha256', (string) json_encode($payload)),
            'requested_by' => $user->id,
            'requested_at' => now(),
        ])->save();

        (new InventoryTransferPallet)->forceFill([
            'inventory_transfer_id' => $transfer->id,
            'purpose' => TransferPurpose::Cedi,
            'pallet_id' => $pallet->id,
            'pallet_audit_id' => $audit->id,
            'hold_status' => PalletHold::Active,
            'boxes' => $pallet->boxes_count,
            'box_conversion_factor_id' => $receiptLine->box_conversion_factor_id,
            'units_per_box' => $receiptLine->units_per_box,
            'sap_quantity' => $quantity,
            'item_code' => $pallet->item_code,
            'lot_code' => $pallet->lot_code,
        ])->save();

        $fromStatus = $pallet->transfer_status;
        $pallet->forceFill(['transfer_status' => TransferStatus::Requested])->save();

        $this->trace->record($ctx, TraceEventType::TransferRequested, $pallet,
            from: ['transfer_status' => $fromStatus->value],
            to: ['transfer_status' => TransferStatus::Requested->value],
            context: ['request_uuid' => $uuid, 'pallet_audit_id' => $audit->id]);

        return $transfer;
    }
}
