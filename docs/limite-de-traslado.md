# Límite de traslado a 05 por OF

Los recibos de producción ya no tienen límite: se puede recibir en 04 toda la cantidad de la OF.

El límite está en el traslado de 04 a 05, que sale del Conteo a ciegas. Cuando lo trasladado a 05 llega a un porcentaje de la cantidad planificada y la OF sigue abierta en SAP, sus estibas no se pueden contar y por lo tanto no se trasladan. Por defecto ese porcentaje es 90 %. Para trasladar el resto hay que cerrar primero la OF en SAP.

## Cómo se mide

- Cuenta lo trasladado a 05 y lo que está en trámite: las líneas de traslado al CEDI confirmadas en SAP o todavía por confirmar (`hold_status` ACTIVA o CONFIRMADA). No cuentan los traslados fallidos ni los traslados a no conforme (11C).
- Como el traslado se pide en la misma transacción que aprueba el conteo, la suma de las estibas con conteo aprobado es lo mismo que lo trasladado o en trámite.
- Se compara contra la cantidad planificada de la OF que viene de SAP. Si la OF no tiene cantidad planificada, no hay límite.
- El traslado que cruza el límite sí pasa: por ejemplo, si va en 85 % y la estiba la lleva a 96 %, se traslada. Desde ahí no se cuenta otra estiba de esa OF.
- Solo bloquea mientras la OF esté abierta. Apenas la sincronización con SAP la trae cerrada, el resto se puede contar y trasladar.
- Dos conteos al mismo tiempo de la misma OF se revisan uno después del otro, porque la fila de la OF se bloquea.

## Qué ve cada quien

- **Conteo a ciegas:** al leer la estiba sale el mensaje "Ya se trasladó el 90 % de las cantidades de la OF X a la bodega 05. Para trasladar el 10 % restante hay que cerrar primero la OF en SAP." El conteo no empieza. Si alguien ya estaba contando una estiba cuando otra llevó la OF al límite, al enviar el número sale el mismo mensaje y el conteo queda abierto; cuando la OF se cierre puede terminarlo.
- **Reintento manual del traslado** (detalle de la estiba): se rechaza con el mismo mensaje.
- **Tablero de OF:** la OF bloqueada muestra "Traslados bloqueados" y "90 % ya en 05: cerrar la OF en SAP".
- **Recibos de producción:** ya no muestra ni aplica ningún límite.
- La alerta "Lista para cerrar en SAP" sigue saliendo al 100 %, como antes.

## Habilitar de nuevo

Si producción debe seguir con esa OF sin cerrarla, el Supervisor de producción, que tiene el permiso `orders.unlock_transfers`, pulsa **Habilitar traslados** en el Tablero de OF y escribe el motivo. El Administrador también puede.

Desde ese momento la OF se cuenta y traslada sin límite. Quedan registrados quién la habilitó, cuándo y el motivo, en la OF (`transfers_unlocked_*`) y en su historial (`production_order.transfers_unlocked`).

## Trazabilidad

- `production_order.transfer_limit_reached`: el traslado que llevó la OF al límite.
- `production_order.transfers_unlocked`: la habilitación, con el motivo y en cuánto iba la OF.
- Los eventos anteriores del límite de recibos (`production_order.receipt_limit_reached`, `production_order.receipts_unlocked`) se siguen viendo en el historial.

## Parámetro

**Administración → Parámetros**, "Límite de traslado a 05 por OF". Va de 1 a 100 y lo cambia el Administrador (permiso `settings.manage`). Se guarda en `app_settings` con la clave `transfers.order_limit_percent`. Cada cambio queda en Auditoría con el valor anterior y el nuevo. Al migrar toma el valor que tenía el límite de recibos, si el Administrador lo había cambiado.

## Despliegue

1. `php artisan migrate`
2. `php artisan db:seed --class=RolesAndPermissionsSeeder`, que crea `orders.unlock_transfers` y quita `orders.unlock_receipts`.
3. `npm run build`

Las OF abiertas que ya tengan el 90 % o más en 05 quedan bloqueadas desde el despliegue, hasta que se cierren en SAP o el supervisor las habilite. Las habilitaciones de recibos que se hicieron antes no cuentan para el traslado: se guardan aparte como historial.
