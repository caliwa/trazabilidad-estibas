# Novedades con SAP

Regla de base: no se crea ningún documento en SAP B1 de una OF mientras esa OF tenga una novedad con SAP sin resolver. Aplica igual a recibos de producción, traslados 04 → 05 y traslados a no conforme (11C).

## Qué es una novedad

Cualquier recibo o traslado de la OF en **PENDIENTE_CONCILIACION**:

- **SAP lo rechazó.** Antes quedaba fallido y las estibas libres. Ahora queda pendiente con el error de SAP (`last_error_code`, `last_error_message` empieza por "SAP lo rechazó:") y las estibas siguen retenidas.
- **No se envió por una novedad previa.** Un documento que ya estaba en cola cuando apareció la novedad no se manda: queda pendiente con el código `BLOQUEADO_OF` y dice cuál es la novedad que lo frenó.
- **No se sabe si SAP lo creó** (timeout, 5xx, worker caído). Igual que antes, pero ya no se reenvía solo.
- **Existe en SAP pero no coincide** con lo pedido (`mismatch`).

En `reconciliation` queda `not_created = true` cuando consta que SAP no lo creó (rechazo o bloqueo), y `last_result` con `rechazado`, `bloqueado_por_novedad`, `no_existe` o `consulta_fallida`.

## Qué se bloquea

Mientras la OF tenga una novedad:

- Pedir recibos de producción de la OF.
- Contar a ciegas sus estibas (el conteo es lo que pide el traslado a 05), tanto al leer la estiba como al enviar el número.
- Pedir a mano el traslado de una estiba de la OF.
- Retener en calidad una estiba de la OF (el traslado a 11C).

El mensaje dice la OF y la novedad: "La OF X tiene una novedad con SAP sin resolver (recibo de producción #id: ...). No se crea ningún documento en SAP de esta OF hasta corregirla y reintentarla."

En el tablero de OF sale "Novedad SAP sin resolver" con "No genera documentos en SAP hasta corregirla".

## Nada se reenvía solo

La conciliación automática (`sap:sweep`) ya no reenvía. Solo consulta:

| SAP dice | Resultado |
|---|---|
| Existe y coincide | Se confirma con DocEntry y DocNum, y la novedad se cierra sola |
| No existe | Queda pendiente con `no_existe`. Espera el reintento manual |
| No se pudo consultar | No cambia nada (`consulta_fallida`) |
| Existe pero no coincide | `mismatch`. Se resuelve en SAP |

Un documento rechazado o bloqueado no se consulta: ya se sabe que no está en SAP.

## Reintentar envío

Botón **Reintentar envío**: en `/receipts` para recibos (permiso `receipts.reconcile`) y en el detalle de la estiba para traslados (permiso `transfers.reconcile`).

1. Primero se corrige la causa (en SAP o en los datos de la aplicación).
2. Se escribe qué se corrigió. Es obligatorio, hasta 300 caracteres.
3. El sistema revisa que se pueda reintentar:
   - Rechazado o bloqueado: siempre se puede.
   - Sin respuesta: solo si SAP prueba que no existe y ya pasó el tiempo de espera (`SAP_RESEND_AFTER_MINUTES`, 10 min).
   - SAP dijo que lo creó, o no coincide: no se reintenta. Se usa Conciliar o se resuelve en SAP.
4. En una sola transacción, el documento pendiente pasa a FALLIDO con el código `REINTENTO` y la nota, y se arma un documento nuevo con los datos actuales y todas las validaciones de una solicitud normal. El nuevo guarda `retry_of_id` apuntando al anterior. Si una validación falla, no cambia nada y la novedad sigue abierta.

El recibo nuevo lleva la fecha del día en que se envía. Un traslado a no conforme se reintenta con el mismo motivo de retención.

## Lo que no tiene salida automática

El traslado por Service Layer no lleva campo de correlación. Si quedó sin respuesta de SAP, la aplicación no puede probar que no existe: no se puede reintentar ni marcar fallido, y la OF queda bloqueada hasta que exista ese campo o alguien lo resuelva en SAP. Lo mismo un documento que no coincide. Se eligió así: las salidas son solo con prueba de SAP.

**Marcar fallido** sigue igual: cierra el documento solo si SAP confirma en ese momento que no existe (o si consta que no se creó).

## Validaciones previas contra SAP

No se agregaron validaciones previas contra SAP (existencia del lote, stock en 04, etc.) antes de crear el documento. Quedan por definir.
