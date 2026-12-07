<?php

namespace App\Domain\Orders\Actions;

use App\Domain\Shared\TraceContext;
use App\Domain\Shared\TraceEventType;
use App\Domain\Transfers\TransferLimit;
use App\Enums\Permission;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Services\TraceLogger;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * The production supervisor lets an open order that reached the transfer
 * limit count and transfer its pallets to 05 again, for the rest of its
 * life (it is not closed in SAP because production goes on). Who, when and
 * why stay on the order and in its trace.
 */
class UnlockOrderTransfers
{
    public function __construct(private readonly TransferLimit $limit, private readonly TraceLogger $trace) {}

    public function handle(User $user, int $orderId, string $reason, TraceContext $ctx): ProductionOrder
    {
        Gate::forUser($user)->authorize(Permission::OrdersUnlockTransfers->value);

        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Escribe por qué se habilitan de nuevo los traslados de esta OF.');
        }

        return DB::transaction(function () use ($user, $orderId, $reason, $ctx): ProductionOrder {
            [$order, $status] = $this->limit->lockedStatus($orderId);

            if (! $status['blocked']) {
                throw new DomainException($status['unlocked']
                    ? "La OF {$order->ref} ya tiene los traslados habilitados."
                    : "La OF {$order->ref} no tiene los traslados bloqueados: no hay nada que habilitar.");
            }

            $order->forceFill(['transfers_unlocked_at' => now(), 'transfers_unlocked_by' => $user->id, 'transfers_unlock_reason' => mb_substr($reason, 0, 300)])->save();

            $this->trace->record($ctx, TraceEventType::ProductionOrderTransfersUnlocked, $order,
                from: ['transfers' => 'bloqueados'],
                to: ['transfers' => 'habilitados'],
                reason: $reason,
                context: ['limit_percent' => $status['limit'], 'percent' => $status['percent'], 'committed_micro' => $status['committed_micro'], 'planned_micro' => $status['planned_micro']],
            );

            return $order;
        });
    }
}
