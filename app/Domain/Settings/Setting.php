<?php

namespace App\Domain\Settings;

/**
 * Parameters the administrator changes from the application
 * (Administración → Parámetros). Each one has its default and its rules.
 */
enum Setting: string
{
    /** Percentage of the planned quantity in 05 at which an open order stops counting and transferring pallets. */
    case TransferLimitPercent = 'transfers.order_limit_percent';

    public function default(): int
    {
        return match ($this) {
            self::TransferLimitPercent => 90,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::TransferLimitPercent => 'Límite de traslado a 05 por OF (% de lo planificado)',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::TransferLimitPercent => 'Cuando lo trasladado a 05 (confirmado o en trámite en SAP) llega a este porcentaje de la cantidad planificada y la OF sigue abierta, sus estibas no se pueden contar ni trasladar hasta cerrar la OF en SAP. El supervisor de producción puede habilitarla desde el Tablero de OF.',
        };
    }

    /**
     * @return list<string>
     */
    public function rules(): array
    {
        return match ($this) {
            self::TransferLimitPercent => ['required', 'integer', 'min:1', 'max:100'],
        };
    }
}
