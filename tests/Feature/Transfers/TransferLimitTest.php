<?php

namespace Tests\Feature\Transfers;

use App\Domain\Audits\Actions\StartBlindCount;
use App\Domain\Audits\Actions\SubmitBlindCount;
use App\Domain\Audits\Data\BlindCountOutcome;
use App\Domain\Audits\Enums\AuditStatus;
use App\Domain\Audits\Enums\CountStatus;
use App\Domain\Audits\Exceptions\AuditRuleViolation;
use App\Domain\Orders\Actions\UnlockOrderTransfers;
use App\Domain\Pallets\PalletQr;
use App\Domain\Settings\AppSettings;
use App\Domain\Settings\Setting;
use App\Domain\Transfers\Enums\TransferStatus;
use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\InventoryTransferPallet;
use App\Models\Pallet;
use App\Models\PalletAudit;
use App\Models\ProductionOrder;
use App\Models\TraceEvent;
use App\Models\User;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsTransfers;
use Tests\Concerns\CreatesUsers;
use Tests\TestCase;

/**
 * Production receipts take the whole planned quantity. What stops at the
 * limit percentage is the transfer to 05: once what is in 05 (or on its way)
 * reaches it and the order is still open in SAP, its pallets cannot be
 * counted, so nothing more is transferred until the order is closed in SAP,
 * unless the production supervisor lets it go on.
 *
 * Each pallet here is 40 boxes x 12 = 480 units; the order plans 2000, so
 * the 90 % limit is 1800.
 */
class TransferLimitTest extends TestCase
{
    use BuildsTransfers, CreatesUsers, RefreshDatabase;

    private ProductionOrder $order;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedRoles();
        $this->order = ProductionOrder::factory()->create(['planned_quantity' => '2000', 'sap_status' => 'LIBERADO']);
    }

    private function refusedAtLimit(callable $attempt, string $limit = '90', string $rest = '10'): void
    {
        try {
            $attempt();
            $this->fail('La OF debía estar bloqueada por el límite de traslado.');
        } catch (AuditRuleViolation $e) {
            $this->assertStringContainsString("Ya se trasladó el {$limit} % de las cantidades de la OF {$this->order->ref} a la bodega 05", $e->getMessage());
            $this->assertStringContainsString("Para trasladar el {$rest} % restante hay que cerrar primero la OF en SAP", $e->getMessage());
        }
    }

    private function limitReachedEvents(): int
    {
        return TraceEvent::query()->where('event', 'production_order.transfer_limit_reached')->count();
    }

    private function closeInSap(): void
    {
        $this->order->forceFill(['sap_status' => 'CERRADO', 'is_open' => false, 'sap_closed_at' => now()])->save();
    }

    public function test_receipts_go_past_the_limit_up_to_the_whole_order(): void
    {
        // 5 x 480 = 2400 of 2000: every receipt is requested and confirmed.
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1', 'L1'], '12', $this->order);

        $this->assertSame(5, $pallets->filter(fn (Pallet $p) => $p->receipt_status->value === 'CONFIRMADO_04')->count());
        $this->assertSame(0, TraceEvent::query()->where('event', 'production_order.receipt_limit_reached')->count());
    }

    public function test_the_transfer_that_crosses_the_limit_goes_and_then_no_pallet_of_the_order_is_counted(): void
    {
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1', 'L1'], '12', $this->order);

        foreach ($pallets->take(3) as $pallet) {
            $this->assertSame(BlindCountOutcome::Approved, $this->countPallet($pallet));
        }
        $this->assertSame(0, $this->limitReachedEvents());

        // 1440 of 2000 (72 %): the fourth takes it to 1920 (96 %); it goes.
        $this->assertSame(BlindCountOutcome::Approved, $this->countPallet($pallets[3]));
        $this->assertSame(TransferStatus::Confirmed, $pallets[3]->refresh()->transfer_status);
        $reached = TraceEvent::query()->where('event', 'production_order.transfer_limit_reached')->sole();
        $this->assertStringContainsString('Hay que cerrarla en SAP', (string) $reached->reason);

        $this->refusedAtLimit(fn () => $this->countPallet($pallets[4]));
        $this->assertSame(AuditStatus::Pending, $pallets[4]->refresh()->audit_status);
        $this->assertSame(0, PalletAudit::query()->where('pallet_id', $pallets[4]->id)->count());
        $this->assertSame(0, InventoryTransferPallet::query()->where('pallet_id', $pallets[4]->id)->count());
        $this->assertSame(1, $this->limitReachedEvents());
    }

    public function test_once_the_order_is_closed_in_sap_the_rest_is_counted_and_transferred(): void
    {
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1', 'L1'], '12', $this->order);
        $pallets->take(4)->each(fn (Pallet $p) => $this->countPallet($p));
        $this->refusedAtLimit(fn () => $this->countPallet($pallets[4]));

        $this->closeInSap();

        $this->assertSame(BlindCountOutcome::Approved, $this->countPallet($pallets[4]));
        $this->assertSame(TransferStatus::Confirmed, $pallets[4]->refresh()->transfer_status);
    }

    public function test_a_count_started_before_the_limit_is_refused_when_another_pallet_took_the_order_to_it(): void
    {
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1', 'L1'], '12', $this->order);
        $pallets->take(3)->each(fn (Pallet $p) => $this->countPallet($p));

        $counter = $this->userWithRole(Role::LogisticsOperator);
        $view = app(StartBlindCount::class)->handle($counter, PalletQr::payload($pallets[4]->refresh()), $this->transferCtx($counter));

        // Meanwhile the fourth pallet crosses the limit.
        $this->countPallet($pallets[3]);

        $this->refusedAtLimit(fn () => app(SubmitBlindCount::class)->handle($counter, $view->auditId, 40, $this->transferCtx($counter)));
        $this->assertSame(CountStatus::Counting, PalletAudit::query()->findOrFail($view->auditId)->status);
        $this->assertSame(0, InventoryTransferPallet::query()->where('pallet_id', $pallets[4]->id)->count());

        // Closed in SAP, the same count finishes.
        $this->closeInSap();
        $this->assertSame(BlindCountOutcome::Approved, app(SubmitBlindCount::class)->handle($counter, $view->auditId, 40, $this->transferCtx($counter)));
    }

    public function test_the_limit_is_a_parameter_changed_by_the_admin_and_audited(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        app(AppSettings::class)->set($admin, Setting::TransferLimitPercent, 50);
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1'], '12', $this->order);

        // 960 of 2000 is 48 %; the third pallet crosses 50 % and goes; the fourth does not.
        $pallets->take(3)->each(fn (Pallet $p) => $this->countPallet($p));
        $this->refusedAtLimit(fn () => $this->countPallet($pallets[3]), '50', '50');

        $log = AuditLog::query()->where('action', 'setting.updated')->sole();
        $this->assertSame(['transfers.order_limit_percent' => 90], $log->old_values);
        $this->assertSame(['transfers.order_limit_percent' => 50], $log->new_values);
        $this->assertSame($admin->id, $log->user_id);

        $this->expectException(AuthorizationException::class);
        app(AppSettings::class)->set($this->userWithRole(Role::ProductionSupervisor), Setting::TransferLimitPercent, 80);
    }

    public function test_the_supervisor_unlocks_the_order_and_its_pallets_are_counted_without_closing_it(): void
    {
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1', 'L1', 'L1'], '12', $this->order);
        $pallets->take(4)->each(fn (Pallet $p) => $this->countPallet($p));
        $supervisor = $this->userWithRole(Role::ProductionSupervisor);

        app(UnlockOrderTransfers::class)->handle($supervisor, $this->order->id, 'Se siguen produciendo cajas del pedido', $this->transferCtx($supervisor));

        $this->order->refresh();
        $this->assertSame($supervisor->id, $this->order->transfers_unlocked_by);
        $this->assertNotNull($this->order->transfers_unlocked_at);
        $trace = TraceEvent::query()->where('event', 'production_order.transfers_unlocked')->sole();
        $this->assertSame('Se siguen produciendo cajas del pedido', $trace->reason);
        $this->assertSame($supervisor->id, $trace->user_id);

        // Past the plan and still going: no new limit for this order.
        $this->assertSame(BlindCountOutcome::Approved, $this->countPallet($pallets[4]));
        $this->assertSame(BlindCountOutcome::Approved, $this->countPallet($pallets[5]));
    }

    public function test_only_a_blocked_order_is_unlocked_with_a_reason_by_whoever_has_the_permission(): void
    {
        $supervisor = $this->userWithRole(Role::ProductionSupervisor);
        $unlock = fn (User $user, string $reason) => app(UnlockOrderTransfers::class)->handle($user, $this->order->id, $reason, $this->transferCtx($user));

        try {
            $unlock($supervisor, 'x');
            $this->fail('No hay nada que habilitar.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no tiene los traslados bloqueados', $e->getMessage());
        }

        $this->receivedPallets(['L1', 'L1', 'L1', 'L1'], '12', $this->order)->each(fn (Pallet $p) => $this->countPallet($p));

        try {
            $unlock($supervisor, '  ');
            $this->fail('El motivo es obligatorio.');
        } catch (DomainException $e) {
            $this->assertStringContainsString('por qué', $e->getMessage());
        }

        foreach ([Role::TraceabilityAdmin, Role::LogisticsCoordinator, Role::LogisticsOperator, Role::Viewer] as $role) {
            try {
                $unlock($this->userWithRole($role), 'x');
                $this->fail("{$role->value} no debe poder habilitar traslados.");
            } catch (AuthorizationException) {
            }
        }

        $this->assertNull($this->order->refresh()->transfers_unlocked_at);

        // Closed in SAP it is no longer blocked: nothing to unlock.
        $this->closeInSap();
        $this->expectException(DomainException::class);
        $unlock($supervisor, 'x');
    }

    public function test_an_order_without_planned_quantity_has_no_limit(): void
    {
        $order = ProductionOrder::factory()->create(['planned_quantity' => null]);
        $pallets = $this->receivedPallets(['L1', 'L1'], '12', $order);

        $pallets->each(fn (Pallet $p) => $this->assertSame(BlindCountOutcome::Approved, $this->countPallet($p)));
        $this->assertSame(0, $this->limitReachedEvents());
    }

    public function test_the_pages_warn_block_and_let_the_supervisor_unlock(): void
    {
        $pallets = $this->receivedPallets(['L1', 'L1', 'L1', 'L1', 'L1'], '12', $this->order);
        $pallets->take(4)->each(fn (Pallet $p) => $this->countPallet($p));

        Livewire::actingAs($this->userWithRole(Role::LogisticsOperator))->test('pages::cedi.count')
            ->set('scanned', PalletQr::payload($pallets[4]->refresh()))
            ->call('scan')
            ->assertSee('Ya se trasladó el 90 % de las cantidades de la OF')
            ->assertSee('cerrar primero la OF en SAP');
        $this->assertSame(AuditStatus::Pending, $pallets[4]->refresh()->audit_status);

        // The receipts page no longer talks about a limit.
        Livewire::actingAs($this->userWithRole(Role::TraceabilityAdmin))->test('pages::receipts.index')
            ->set('orderId', $this->order->id)
            ->assertDontSee('de lo planificado');

        Livewire::actingAs($this->userWithRole(Role::TraceabilityAdmin))->test('pages::orders.index')
            ->assertSee('Traslados bloqueados')->assertSee('cerrar la OF en SAP')
            ->assertDontSee('Habilitar traslados');

        Livewire::actingAs($this->userWithRole(Role::ProductionSupervisor))->test('pages::orders.index')
            ->assertSee('Traslados bloqueados')
            ->call('askUnlock', $this->order->id)
            ->call('unlock')
            ->assertHasErrors(['unlockReason' => 'required'])
            ->set('unlockReason', 'Pedido adicional del cliente')
            ->call('unlock')
            ->assertHasNoErrors()
            ->assertSee('Traslados habilitados después del 90 %');

        $this->assertNotNull($this->order->refresh()->transfers_unlocked_at);
    }

    public function test_the_admin_changes_the_limit_from_the_parameters_page(): void
    {
        $admin = $this->userWithRole(Role::Admin);
        $this->actingAs($this->userWithRole(Role::ProductionSupervisor))->get(route('admin.settings'))->assertForbidden();

        Livewire::actingAs($admin)->test('pages::admin.settings')
            ->assertSet('values.TransferLimitPercent', 90)
            ->set('values.TransferLimitPercent', 0)
            ->call('save')
            ->assertHasErrors()
            ->set('values.TransferLimitPercent', 85)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(85, app(AppSettings::class)->int(Setting::TransferLimitPercent));
        $this->actingAs($admin)->get(route('admin.settings'))->assertOk()->assertSee('Límite de traslado a 05 por OF');
    }
}
