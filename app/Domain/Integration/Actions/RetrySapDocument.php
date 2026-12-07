<?php

namespace App\Domain\Integration\Actions;

use App\Domain\Integration\SapDocumentLifecycle;
use App\Domain\Quality\Actions\HoldPallet;
use App\Domain\Receipts\Actions\RequestProductionReceipts;
use App\Domain\Receipts\ProductionReceiptLifecycle;
use App\Domain\Shared\TraceContext;
use App\Domain\Transfers\Actions\RequestInventoryTransfers;
use App\Domain\Transfers\Enums\TransferPurpose;
use App\Domain\Transfers\InventoryTransferLifecycle;
use App\Enums\Permission;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferPallet;
use App\Models\ProductionReceipt;
use App\Models\ProductionReceiptPallet;
use App\Models\QualityHold;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The controlled retry of a SAP document left pending by a novelty (SAP
 * refused it, it was never sent, or SAP proved it does not exist).
 *
 * A person says what was corrected. Only when SAP proved nothing was created,
 * in one transaction: the pending document is closed with that note (its
 * error stays on it) and a new document is built from the current data with
 * every validation of a first request, pointing to the one it retries. If a
 * validation fails, nothing changes: the novelty stays open with its error.
 */
class RetrySapDocument
{
    public function __construct(
        private readonly ProductionReceiptLifecycle $receipts,
        private readonly RequestProductionReceipts $requestReceipts,
        private readonly RequestInventoryTransfers $requestTransfers,
        private readonly HoldPallet $hold,
    ) {}

    /**
     * @return list<ProductionReceipt>
     */
    public function receipt(User $user, int $receiptId, string $correction, TraceContext $ctx): array
    {
        Gate::forUser($user)->authorize(Permission::ReceiptsReconcile->value);
        $correction = $this->correction($correction);
        $this->assertRetryable($this->receipts, $receiptId);

        return DB::transaction(function () use ($user, $receiptId, $correction, $ctx): array {
            $old = $this->receipts->closeForRetry($receiptId, $ctx, $correction);
            $palletIds = array_values(array_map(intval(...), ProductionReceiptPallet::query()->where('production_receipt_id', $old->id)->orderBy('pallet_id')->pluck('pallet_id')->all()));

            return $this->requestReceipts->handle($user, $palletIds, false, $ctx, retryOf: $old->id);
        });
    }

    public function transfer(User $user, int $transferId, string $correction, TraceContext $ctx): InventoryTransfer
    {
        Gate::forUser($user)->authorize(Permission::TransfersReconcile->value);
        $correction = $this->correction($correction);
        $lifecycle = InventoryTransferLifecycle::for($transferId);
        $this->assertRetryable($lifecycle, $transferId);

        return DB::transaction(function () use ($user, $transferId, $correction, $ctx, $lifecycle): InventoryTransfer {
            $old = $lifecycle->closeForRetry($transferId, $ctx, $correction);
            $palletId = (int) InventoryTransferPallet::query()->where('inventory_transfer_id', $old->id)->value('pallet_id');

            if ($old instanceof InventoryTransfer && $old->purpose === TransferPurpose::NonConforming) {
                $reason = (string) QualityHold::query()->where('inventory_transfer_id', $old->id)->value('reason');

                return $this->hold->resend($user, $palletId, $reason, $old->id, $ctx);
            }

            return $this->requestTransfers->handle($user, [$palletId], $ctx, retryOf: $old->id)[0];
        });
    }

    private function correction(string $correction): string
    {
        $correction = trim($correction);

        if ($correction === '') {
            throw new DomainException('Escribe qué se corrigió antes de reintentar.');
        }

        return mb_substr($correction, 0, 300);
    }

    private function assertRetryable(SapDocumentLifecycle $lifecycle, int $documentId): void
    {
        $refusal = $lifecycle->retryRefusal($documentId);

        if ($refusal !== null) {
            throw new DomainException($refusal);
        }
    }
}
