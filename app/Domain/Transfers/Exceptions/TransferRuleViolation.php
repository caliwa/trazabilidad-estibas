<?php

namespace App\Domain\Transfers\Exceptions;

use DomainException;

/**
 * A transfer operation the rules do not allow. Safe to show to the user.
 */
class TransferRuleViolation extends DomainException
{
    public static function orderHasNovelty(string $ref, string $novelty): self
    {
        return new self("La OF {$ref} tiene una novedad con SAP sin resolver ({$novelty}). No se crea ningún documento en SAP de esta OF hasta corregirla y reintentarla.");
    }

    public static function noPallets(): self
    {
        return new self('Selecciona al menos una estiba.');
    }

    public static function missing(): self
    {
        return new self('Alguna de las estibas seleccionadas no existe.');
    }

    public static function notApproved(string $code): self
    {
        return new self("La estiba {$code} no tiene la auditoría aprobada: no se puede trasladar.");
    }

    public static function notAvailable(string $code, string $status): self
    {
        return new self("La estiba {$code} no se puede trasladar: su traslado está en «{$status}».");
    }

    public static function noConfirmedReceipt(string $code): self
    {
        return new self("La estiba {$code} no tiene un recibo confirmado en SAP del cual partir.");
    }

    public static function notPending(): self
    {
        return new self('El traslado no está pendiente de conciliación.');
    }

    public static function documentMayExist(): self
    {
        return new self('No se puede marcar como fallido: SAP no ha demostrado que el documento no exista.');
    }

    public static function orderAtLimit(string $ref, int $limit): self
    {
        $rest = $limit < 100 ? 'Para trasladar el '.(100 - $limit).' % restante' : 'Para trasladar lo que falta';

        return new self("Ya se trasladó el {$limit} % de las cantidades de la OF {$ref} a la bodega 05. {$rest} hay que cerrar primero la OF en SAP. Si producción debe continuar, el supervisor de producción la habilita en el Tablero de OF.");
    }

    public static function heldByQuality(string $code, string $status): self
    {
        return new self("La estiba {$code} está «{$status}»: no se traslada a 05.");
    }
}
