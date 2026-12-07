<?php

namespace App\Domain\Integration;

use App\Domain\Integration\Enums\AttemptOutcome;
use App\Domain\Integration\Enums\DocumentPhase;
use App\Domain\Integration\Enums\PalletHold;
use App\Domain\Integration\Enums\SapDocumentStatus;
use App\Domain\Quality\Enums\QualityStatus;
use App\Domain\Receipts\Enums\ReceiptStatus;
use App\Domain\Shared\Origin;
use App\Domain\Shared\TraceContext;
use App\Domain\Shared\TraceEventType;
use App\Domain\Shared\TraceResult;
use App\Domain\Transfers\Enums\TransferStatus;
use App\Integrations\Sap\Contracts\SapGateway;
use App\Integrations\Sap\Dto\SapDocument;
use App\Integrations\Sap\Dto\SapWriteResult;
use App\Integrations\Sap\Dto\WriteOutcome;
use App\Integrations\Sap\Exceptions\SapLookupFailed;
use App\Models\IntegrationAttempt;
use App\Models\InventoryTransfer;
use App\Models\InventoryTransferPallet;
use App\Models\Pallet;
use App\Models\ProductionReceipt;
use App\Models\ProductionReceiptPallet;
use App\Services\TraceLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Moves a SAP document request (production receipt or inventory transfer)
 * through SAP. The rules are the same for both kinds:
 *
 *  - send(): SOLICITADO → ENVIANDO is committed before the call, so a
 *    worker that dies mid-call leaves ENVIANDO behind, never a silent retry.
 *  - Before the call: while the document's order has another open novelty
 *    with SAP (SapNovelties), nothing is sent; the document stays pending,
 *    with that reason. Only the retry of a corrected novelty goes.
 *  - Created answer: the document SAP answered (or, if that answer could not
 *    be read, the one read back by its DocEntry) is compared line by line;
 *    only a match confirms. Rejected: PENDIENTE_CONCILIACION with SAP's
 *    error, pallets still held, nothing created. Anything else:
 *    PENDIENTE_CONCILIACION.
 *  - reconcile(): when SAP already said it created the document, reads it
 *    by that DocEntry; otherwise looks it up by correlation. Found and
 *    matching: confirm. Found and different: stays pending for a person.
 *    Proved absent: stays pending. Lookup failed: nothing changes. It never
 *    sends again on its own.
 *  - A pending document goes to SAP again only through a person's retry
 *    (Actions\RetrySapDocument), after the novelty was corrected and only
 *    when SAP proved nothing was created: the old document is closed with
 *    the note and a new one is built and validated from the current data.
 *
 * Subclasses only say which tables, SAP calls and pallet dimension apply.
 */
abstract class SapDocumentLifecycle
{
    public function __construct(
        protected readonly SapGateway $sap,
        protected readonly AttemptRecorder $attempts,
        protected readonly TraceLogger $trace,
        protected readonly SapNovelties $novelties,
    ) {}

    /**
     * @return Builder<ProductionReceipt>|Builder<InventoryTransfer>
     */
    abstract protected function documents(): Builder;

    /**
     * @return Builder<ProductionReceiptPallet>|Builder<InventoryTransferPallet>
     */
    abstract protected function linesOf(ProductionReceipt|InventoryTransfer $document): Builder;

    abstract protected function create(ProductionReceipt|InventoryTransfer $document): SapWriteResult;

    /**
     * @throws SapLookupFailed
     */
    abstract protected function find(string $requestUuid): ?SapDocument;

    /**
     * @throws SapLookupFailed
     */
    abstract protected function findByDocEntry(int $docEntry): ?SapDocument;

    /**
     * Header checks beyond the lines (order, warehouses).
     *
     * @return list<string>
     */
    abstract protected function headerDifferences(ProductionReceipt|InventoryTransfer $document, SapDocument $found): array;

    /** Pallet column this document kind moves: receipt_status or transfer_status. */
    abstract protected function palletColumn(): string;

    abstract protected function palletStatus(DocumentPhase $phase): ReceiptStatus|TransferStatus|QualityStatus;

    abstract protected function traceEvent(DocumentPhase $phase): TraceEventType;

    public function send(int $documentId): void
    {
        $document = DB::transaction(function () use ($documentId): ProductionReceipt|InventoryTransfer|null {
            $document = $this->documents()->lockForUpdate()->find($documentId);

            if ($document === null || $document->status !== SapDocumentStatus::Requested) {
                return null;
            }

            // Another novelty of the same order is open: nothing goes to SAP until it is resolved.
            $orderId = $this->orderIdOf($document);
            $novelty = $document->retry_of_id === null && $orderId !== null ? $this->novelties->firstFor($orderId, $document) : null;
            if ($novelty !== null) {
                // The schema wants a date once it leaves SOLICITADO; attempts stays as is: SAP was never called.
                $document->forceFill(['status' => SapDocumentStatus::Sending, 'sent_at' => now()])->save();
                $this->toPending($document, "No se envió a SAP: la OF tiene una novedad sin resolver ({$novelty}).", 'BLOQUEADO_OF');
                $this->note($document, ['not_created' => true, 'last_result' => 'bloqueado_por_novedad', 'last_checked_at' => now()->toIso8601String()]);

                return null;
            }

            $this->markSending($document);

            return $document;
        });

        if ($document !== null) {
            $this->callSap($document);
        }
    }

    public function reconcile(int $documentId): void
    {
        $document = $this->documents()->find($documentId);

        if ($document === null || $document->status !== SapDocumentStatus::PendingReconciliation) {
            return;
        }

        // SAP refused it or it was never sent: nothing to look for, it waits for the retry.
        if ($this->notCreated($document)) {
            $this->note($document, ['last_checked_at' => now()->toIso8601String()]);

            return;
        }

        $startedAt = CarbonImmutable::now();
        $createdAs = $this->createdDocEntry($document);

        try {
            $found = $createdAs !== null ? $this->findByDocEntry($createdAs) : $this->find($document->request_uuid);
        } catch (SapLookupFailed $e) {
            $this->attempts->lookup($document, $startedAt, true, [], $e->getMessage());
            $this->note($document, ['last_checked_at' => now()->toIso8601String(), 'last_result' => 'consulta_fallida', 'last_error' => mb_substr($e->getMessage(), 0, 500)]);

            return;
        }

        if ($createdAs !== null && $found === null) {
            // SAP said it created this DocEntry and now has no such document: a person has to look.
            $this->attempts->lookup($document, $startedAt, false, ['found' => false, 'doc_entry' => $createdAs]);
            $this->note($document, ['last_checked_at' => now()->toIso8601String(), 'last_result' => 'consulta_fallida', 'last_error' => "SAP respondió creado con DocEntry {$createdAs}, pero ese documento no aparece."]);

            return;
        }

        $this->attempts->lookup($document, $startedAt, false, ['found' => $found !== null, 'doc_entry' => $found?->docEntry]);

        if ($found !== null) {
            $this->verifyAndConfirm($document, $found);

            return;
        }

        // Proved absent: it is never sent again on its own. A person corrects the novelty and retries.
        $this->note($document, ['last_checked_at' => now()->toIso8601String(), 'last_result' => 'no_existe']);
    }

    /**
     * Whether a pending document can go to SAP again: only when SAP proved
     * nothing was created. Asks SAP when the document's own history does not
     * prove it. Called before RetrySapDocument opens its transaction.
     *
     * @return string|null why it cannot be retried, or null when it can
     */
    public function retryRefusal(int $documentId): ?string
    {
        $document = $this->documents()->find($documentId);

        if ($document === null || $document->status !== SapDocumentStatus::PendingReconciliation) {
            return 'El documento no está pendiente por conciliar.';
        }

        if (($document->reconciliation['mismatch'] ?? false) === true) {
            return 'El documento ya existe en SAP y no coincide con lo pedido: se resuelve en SAP, no se reenvía.';
        }

        if ($this->notCreated($document)) {
            return null;
        }

        if ($this->createdDocEntry($document) !== null) {
            return 'SAP respondió que lo creó: no se reenvía. Usa Conciliar.';
        }

        $sentAt = $document->sent_at ?? $document->requested_at;
        $minutes = config()->integer('sap.reconciliation.resend_after_minutes');
        if ($sentAt->greaterThan(now()->subMinutes($minutes))) {
            return "Se envió hace menos de {$minutes} minutos: espera y vuelve a conciliar antes de reintentar.";
        }

        try {
            $found = $this->find($document->request_uuid);
        } catch (SapLookupFailed $e) {
            return 'No se pudo comprobar en SAP que el documento no exista: '.$e->getMessage();
        }

        return $found === null ? null : 'El documento ya existe en SAP: usa Conciliar.';
    }

    /**
     * Closes a pending document so its corrected retry can be created, inside
     * the caller's transaction. The closed document keeps its error and the
     * note of what was corrected; its pallets are released for the new one.
     */
    public function closeForRetry(int $documentId, TraceContext $ctx, string $note): ProductionReceipt|InventoryTransfer
    {
        $document = $this->documents()->lockForUpdate()->findOrFail($documentId);

        if ($document->status !== SapDocumentStatus::PendingReconciliation) {
            throw new \DomainException('El documento ya no está pendiente por conciliar.');
        }

        $this->toFailed($document, 'REINTENTO', "Se reintenta tras corregir la novedad: {$note}", $ctx);

        return $document;
    }

    /** SAP refused the document or it was never sent: SAP has nothing of it. */
    private function notCreated(ProductionReceipt|InventoryTransfer $document): bool
    {
        return ($document->reconciliation['not_created'] ?? false) === true;
    }

    /** The order the document's pallets belong to. */
    private function orderIdOf(ProductionReceipt|InventoryTransfer $document): ?int
    {
        if ($document instanceof ProductionReceipt) {
            return $document->production_order_id;
        }

        $orderId = Pallet::query()->whereKey($this->linesOf($document)->pluck('pallet_id'))->value('production_order_id');

        return $orderId === null ? null : (int) $orderId;
    }

    /**
     * A worker died while sending: the outcome is unknown, so it goes to
     * reconciliation, never back to SOLICITADO.
     */
    public function abandonStaleSend(int $documentId): void
    {
        DB::transaction(function () use ($documentId): void {
            $document = $this->documents()->lockForUpdate()->find($documentId);

            if ($document !== null && $document->status === SapDocumentStatus::Sending) {
                $this->toPending($document, 'El envío quedó sin respuesta registrada.');
            }
        });
    }

    /**
     * A person closes a pending request as failed. Only after SAP proved
     * there is no document and the grace period is over.
     *
     * @return bool false when the request is not pending or SAP has not proved the document does not exist
     */
    protected function failIfProvedAbsent(int $documentId, TraceContext $ctx, string $reason): bool
    {
        $document = $this->documents()->findOrFail($documentId);

        if ($document->status !== SapDocumentStatus::PendingReconciliation) {
            return false;
        }

        // SAP refused it or it was never sent: that is the proof.
        if (! $this->notCreated($document)) {
            try {
                $absent = $this->find($document->request_uuid) === null;
            } catch (SapLookupFailed) {
                $absent = false;
            }

            $sentAt = $document->sent_at ?? $document->requested_at;

            if (! $absent || $sentAt->greaterThan(now()->subMinutes(config()->integer('sap.reconciliation.resend_after_minutes')))) {
                return false;
            }
        }

        DB::transaction(function () use ($documentId, $ctx, $reason): void {
            $document = $this->documents()->lockForUpdate()->findOrFail($documentId);

            if ($document->status === SapDocumentStatus::PendingReconciliation) {
                $this->toFailed($document, 'MANUAL', $reason, $ctx);
            }
        });

        return true;
    }

    private function callSap(ProductionReceipt|InventoryTransfer $document): void
    {
        $startedAt = CarbonImmutable::now();

        try {
            $result = $this->create($document);
        } catch (Throwable $e) {
            // The contract says writes do not throw; if one does, the outcome is unknown.
            $result = SapWriteResult::uncertain('EXCEPCION', class_basename($e).': '.$e->getMessage(), (int) $startedAt->diffInMilliseconds(now()));
        }

        $this->attempts->write($document, $startedAt, $result);

        match ($result->outcome) {
            WriteOutcome::Created => $this->afterCreated($document, $result),
            // SAP refused it: nothing was created. It stays pending, pallets held, until the novelty is corrected and retried.
            WriteOutcome::Rejected => DB::transaction(function () use ($document, $result): void {
                $locked = $this->lock($document);
                $this->toPending($locked, 'SAP lo rechazó: '.$result->errorMessage, (string) $result->errorCode);
                $this->note($locked, ['not_created' => true, 'last_result' => 'rechazado', 'last_checked_at' => now()->toIso8601String()]);
            }),
            WriteOutcome::Uncertain => DB::transaction(fn () => $this->toPending($this->lock($document), (string) $result->errorMessage)),
        };
    }

    /**
     * SAP said it created the document. What it answered is compared with the
     * request before confirming; if the answer could not be read, the
     * document is read back by its DocEntry.
     */
    private function afterCreated(ProductionReceipt|InventoryTransfer $document, SapWriteResult $result): void
    {
        if ($result->document !== null) {
            $this->verifyAndConfirm($document, $result->document);

            return;
        }

        $startedAt = CarbonImmutable::now();

        try {
            $found = $this->findByDocEntry((int) $result->docEntry);
        } catch (SapLookupFailed $e) {
            $this->attempts->lookup($document, $startedAt, true, [], $e->getMessage());
            // The reason goes on the document: without it nobody can tell why it is pending.
            DB::transaction(fn () => $this->toPending($this->lock($document), 'SAP respondió creado pero no se pudo verificar el documento: '.$e->getMessage()));

            return;
        }

        $this->attempts->lookup($document, $startedAt, false, ['found' => $found !== null, 'doc_entry' => $found?->docEntry]);

        if ($found === null) {
            DB::transaction(fn () => $this->toPending($this->lock($document), "SAP respondió creado con DocEntry {$result->docEntry}, pero ese documento no aparece."));

            return;
        }

        $this->verifyAndConfirm($document, $found);
    }

    private function verifyAndConfirm(ProductionReceipt|InventoryTransfer $document, SapDocument $found): void
    {
        $differences = [...DocumentMatch::differences($found, $document->payload['lines']), ...$this->headerDifferences($document, $found)];

        DB::transaction(function () use ($document, $found, $differences): void {
            $locked = $this->lock($document);

            if (! in_array($locked->status, [SapDocumentStatus::Sending, SapDocumentStatus::PendingReconciliation], true)) {
                return;
            }

            if ($differences !== []) {
                // A document exists with our correlation but is not what we asked for: never confirm, never resend.
                if ($locked->status === SapDocumentStatus::Sending) {
                    $this->toPending($locked, 'El documento en SAP no coincide con la solicitud.');
                }
                $this->note($locked, ['mismatch' => true, 'doc_entry' => $found->docEntry, 'doc_num' => $found->docNum, 'differences' => $differences, 'last_checked_at' => now()->toIso8601String()]);

                return;
            }

            $this->toConfirmed($locked, $found);
        });
    }

    /** DocEntry SAP gave when it answered "created" for this request, if it ever did. */
    private function createdDocEntry(ProductionReceipt|InventoryTransfer $document): ?int
    {
        $docEntry = IntegrationAttempt::query()
            ->where('document_type', $document->getMorphClass())
            ->where('document_id', $document->id)
            ->where('operation', 'CREAR')
            ->where('outcome', AttemptOutcome::Success)
            ->latest('attempt_number')
            ->value('response_summary')['doc_entry'] ?? null;

        return is_numeric($docEntry) ? (int) $docEntry : null;
    }

    private function markSending(ProductionReceipt|InventoryTransfer $document): void
    {
        $fromPending = $document->status === SapDocumentStatus::PendingReconciliation;

        $document->forceFill(['status' => SapDocumentStatus::Sending, 'sent_at' => now(), 'attempts' => $document->attempts + 1])->save();

        if ($fromPending) {
            $this->setPallets($document, DocumentPhase::Requested);
        }
    }

    private function toPending(ProductionReceipt|InventoryTransfer $document, string $why, string $code = 'INCIERTO'): void
    {
        $document->forceFill(['status' => SapDocumentStatus::PendingReconciliation, 'last_error_code' => mb_substr($code, 0, 60), 'last_error_message' => mb_substr($why, 0, 500)])->save();
        $this->setPallets($document, DocumentPhase::Pending);

        $this->trace->record($this->systemContext($document), $this->traceEvent(DocumentPhase::Pending), $document,
            to: ['status' => SapDocumentStatus::PendingReconciliation->value], result: TraceResult::Error, reason: $why);
    }

    private function toFailed(ProductionReceipt|InventoryTransfer $document, string $code, string $message, TraceContext $ctx): void
    {
        $document->forceFill(['status' => SapDocumentStatus::Failed, 'failed_at' => now(), 'last_error_code' => mb_substr($code, 0, 60), 'last_error_message' => mb_substr($message, 0, 500)])->save();

        $this->linesOf($document)->where('hold_status', PalletHold::Active)->update(['hold_status' => PalletHold::Released, 'updated_at' => now()]);
        $this->setPallets($document, DocumentPhase::Failed);

        $this->trace->record($ctx, $this->traceEvent(DocumentPhase::Failed), $document,
            to: ['status' => SapDocumentStatus::Failed->value], result: TraceResult::Error, reason: "{$code}: {$message}");

        $this->afterFailed($document, "{$code}: {$message}");
    }

    private function toConfirmed(ProductionReceipt|InventoryTransfer $document, SapDocument $found): void
    {
        $document->forceFill([
            'status' => SapDocumentStatus::Confirmed,
            'sap_doc_entry' => $found->docEntry,
            'sap_doc_num' => $found->docNum,
            'confirmed_at' => now(),
            'last_error_code' => null,
            'last_error_message' => null,
        ])->save();

        $numbers = DocumentMatch::lineNumbers($found);
        $warehouse = $document->payload['lines'][0]['warehouse'] ?? '';

        foreach ($this->linesOf($document)->get() as $line) {
            $line->forceFill(['hold_status' => PalletHold::Confirmed, 'sap_line_num' => $numbers["{$line->item_code}|{$line->lot_code}|{$warehouse}"] ?? null])->save();
        }

        $this->setPallets($document, DocumentPhase::Confirmed);

        $this->trace->record($this->systemContext($document), $this->traceEvent(DocumentPhase::Confirmed), $document,
            to: ['status' => SapDocumentStatus::Confirmed->value],
            sapRefs: ['doc_entry' => $found->docEntry, 'doc_num' => $found->docNum],
        );

        $this->afterConfirmed($document);
    }

    /** Runs inside the confirming transaction. Nothing by default. */
    protected function afterConfirmed(ProductionReceipt|InventoryTransfer $document): void {}

    /** Called inside the transaction that marks the document failed. */
    protected function afterFailed(ProductionReceipt|InventoryTransfer $document, string $why): void {}

    private function setPallets(ProductionReceipt|InventoryTransfer $document, DocumentPhase $phase): void
    {
        $column = $this->palletColumn();
        $status = $this->palletStatus($phase);

        foreach (Pallet::query()->whereKey($this->linesOf($document)->pluck('pallet_id'))->orderBy('id')->lockForUpdate()->get() as $pallet) {
            $from = $pallet->getAttribute($column);

            if ($from === $status) {
                continue;
            }

            $pallet->forceFill([$column => $status])->save();

            $this->trace->record($this->systemContext($document), $this->traceEvent($phase), $pallet,
                from: [$column => $from instanceof \BackedEnum ? $from->value : $from], to: [$column => $status->value],
                sapRefs: $document->sap_doc_num === null ? null : ['doc_entry' => $document->sap_doc_entry, 'doc_num' => $document->sap_doc_num],
                context: ['request_uuid' => $document->request_uuid]);
        }
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function note(ProductionReceipt|InventoryTransfer $document, array $values): void
    {
        $this->documents()->whereKey($document->id)->where('status', SapDocumentStatus::PendingReconciliation)
            ->update(['reconciliation' => json_encode([...($document->reconciliation ?? []), ...$values]), 'updated_at' => now()]);
    }

    private function lock(ProductionReceipt|InventoryTransfer $document): ProductionReceipt|InventoryTransfer
    {
        return $this->documents()->lockForUpdate()->findOrFail($document->id);
    }

    private function systemContext(ProductionReceipt|InventoryTransfer $document): TraceContext
    {
        return TraceContext::system(Origin::Job, $document->request_uuid);
    }
}
