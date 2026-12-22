/**
 * Testigo del motor de precios (2026-12-22).
 *
 * Nueva orden todavía hace su propia cuenta del precio (precioEfectivo,
 * valorTotal). El servidor ya tiene la misma cuenta en un solo sitio
 * (`POST /precios/cotizar`, MotorDePrecios). Mientras se pasa de una a la
 * otra, al abrir el resumen se le manda al servidor el carrito y lo que dio
 * la pantalla; si no cuadra, el servidor lo anota en su log
 * (`[precio-testigo]`). Al vendedor no le cambia nada: no espera la
 * respuesta, no ve avisos y, si falla, no pasa nada.
 */
import api from '@/api'

/** Una línea del carrito como la pide el motor. */
function lineaParaElMotor(i) {
  const configIds = [...new Set([...(i._config_ids ?? []), i._config_id].filter(Boolean).map(Number))]
  const linea = {
    producto_id:      i.producto_id ?? null,
    cantidad:         Number(i.cantidad) || 0,
    config_ids:       configIds,
    variante_id:      i.variante_id ?? null,
    fabricar:         Boolean(i._fabricar_pedido),
    personalizado:    Boolean(i.es_personalizado),
    restauracion:     Boolean(i._es_restauracion),
    regalo:           Boolean(i._regalo),
    cotizar_precio:   Boolean(i._cotizarPrecio),
    sin_promo:        Boolean(i._sin_promo),
    tienda_origen_id: i.tienda_origen_id ?? null,
    precio:           Number(i.precio_unitario) || 0,
    promocion_id:     i._promocion_id ?? null,
  }
  if (i._piezas_por_juego) linea.por_juego = i._por_juego !== false
  const valor = Number(i._descuento_valor) || 0
  if (valor && !i._regalo) linea.descuento = { modo: i._descuento_modo ?? 'monto', valor }
  return linea
}

/**
 * `datos`: { tiendaId, items, precioDe(item), descuento:{modo,valor},
 * condicionado:{modo,valor}, anticipo:{monto, medios[]}, borrador, costoEnvio,
 * total, donde }.
 */
export function avisarAlTestigo(datos) {
  try {
    if (!datos.tiendaId || !datos.items?.length) return
    const items = datos.items.map(lineaParaElMotor)
    api.post('/precios/cotizar', {
      tienda_id:              Number(datos.tiendaId),
      items,
      descuento:              datos.descuento,
      descuento_condicionado: datos.condicionado,
      anticipo:               datos.anticipo,
      borrador:               Boolean(datos.borrador),
      costo_envio:            Number(datos.costoEnvio) || 0,
      pantalla: {
        total:   Number(datos.total) || 0,
        precios: datos.items.map(i => (i._cotizarPrecio ? null : Number(datos.precioDe(i)) || 0)),
        donde:   datos.donde ?? 'nueva-orden',
      },
    }, { silencioso: true }).catch(() => {})
  } catch { /* el testigo nunca estorba la venta */ }
}
