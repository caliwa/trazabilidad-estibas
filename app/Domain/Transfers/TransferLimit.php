<?php

namespace App\Domain\Transfers;

use App\Domain\Integration\Enums\PalletHold;
use App\Domain\Settings\AppSettings;
use App\Domain\Settings\Setting;
use App\Domain\Transfers\Enums\TransferPurpose;
use App\Models\ProductionOrder;
use App\Support\Quantities;
use Illuminate\Support\Facades\DB;

/**
 * How far an order is from its transfer limit: the parameter percentage of
 * the planned quantity (90 by default). What counts is what is in 05 or on
 * its way: the lines of CEDI transfers confirmed or still in SAP's hands
 * (hold ACTIVA or CONFIRMADA), so two counts in a row cannot both slip past
 * it.
 *
 * Below the limit the order's pallets can be counted and transferred; the
 * transfer that crosses it still goes. From then on, while the order is
 * open in SAP, no pallet of it can be counted or transferred: the order has
 * to be closed in SAP first, and then the rest goes. A supervisor can let
 * it go on without closing (transfers_unlocked_at), which holds for the
 * rest of the order's life.
 */
class TransferLimit
{
    public function __construct(private readonly AppSettings $settings) {}

    public function percent(): int
    {
        return $this->settings->int(Setting::TransferLimitPercent);
    }

    /**
     * @return array{limit: int, planned_micro: int|null, committed_micro: int, percent: int|null, reached: bool, unlocked: bool, blocked: bool}
     */
    public function status(ProductionOrder $order, ?int $limit = null, ?int $committed = null): array
    {
        $limit ??= $this->percent();
        $planned = $order->planned_quantity === null ? null : Quantities::toMicro($order->planned_quantity);
        $committed ??= $this->committedMicro($order->id);
        $percent = $planned === null || $planned === 0 ? null : intdiv($committed * 100, $planned);
        // Without a planned quantity there is nothing to measure against: no limit.
        $reached = $planned !== null && $planned > 0 && $committed * 100 >= $planned * $limit;
        $unlocked = $order->transfers_unlocked_at !== null;

        return [
            'limit' => $limit,
            'planned_micro' => $planned,
            'committed_micro' => $committed,
            'percent' => $percent,
            'reached' => $reached,
            'unlocked' => $unlocked,
            // Once the order is closed in SAP the rest can go to 05.
            'blocked' => $reached && ! $unlocked && $order->is_open,
        ];
    }

    /**
     * The order locked, so two counts of the same order check the limit one
     * after the other. Callers lock the pallet first (pallet, then order).
     *
     * @return array{ProductionOrder, array{limit: int, planned_micro: int|null, committed_micro: int, percent: int|null, reached: bool, unlocked: bool, blocked: bool}}
     */
    public function lockedStatus(int $orderId): array
    {
        $order = ProductionOrder::query()->lockForUpdate()->findOrFail($orderId);

        return [$order, $this->status($order)];
    }

    public function committedMicro(int $orderId): int
    {
        return $this->committedFor([$orderId])[$orderId] ?? 0;
    }

    /**
     * In 05 or on its way, for several orders in one query.
     *
     * @param  list<int>  $orderIds
     * @return array<int, int>
     */
    public function committedFor(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        return DB::table('inventory_transfer_pallets as l')
            ->join('pallets as p', 'p.id', '=', 'l.pallet_id')
            ->whereIn('p.production_order_id', $orderIds)
            ->where('l.purpose', TransferPurpose::Cedi->value)
            ->whereIn('l.hold_status', [PalletHold::Active->value, PalletHold::Confirmed->value])
            ->groupBy('p.production_order_id')
            ->selectRaw('p.production_order_id AS id, sum(l.sap_quantity) AS total')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => Quantities::toMicro((string) $row->total)])
            ->all();
    }
}
