/**
 * Cantidad y precio como los guarda el servidor: siempre en piezas. Un juego
 * de $900.000 sale como 2 piezas de $450.000 (hacia abajo al centavo, para
 * que las piezas nunca sumen más que el juego). Igual que Nueva orden.
 */
export function lineaNuevaParaEnviar(i) {
  const k = i._piezas_por_juego
  const cant = parseInt(i.cantidad) || 1
  const precio = parseFloat(i.precio_unitario)
  if (!k) return { cantidad: cant, precio_unitario: precio }
  if (i._por_juego) {
    return { cantidad: cant * k, precio_unitario: Math.floor(precio / k * 100) / 100, venta_juego: 'juego' }
  }
  return { cantidad: cant, precio_unitario: precio, venta_juego: 'pieza' }
}

/**
 * Un producto de la lista de FormularioProducto como lo recibe el servidor en
 * `items_nuevos`. Lo usan Editar orden y el cambio de algo ya entregado.
 */
export function itemNuevoParaEnviar(i) {
  return {
    producto_id:      i.producto_id ?? undefined,
    variante_id:      i.variante_id ?? undefined,
    // La variante elegida, igual que al crear la orden: agregando un
    // ítem desde aquí se perdía qué medida o qué tela era.
    combo_config_id:  i.combo_config_id ?? undefined,
    variante_detalle: i.variante_label || undefined,
    nombre_custom:    i.nombre_custom ?? undefined,
    categoria_custom: i.categoria_custom ?? undefined,
    tienda_origen_id: i.tienda_origen_id ?? undefined,
    // En piezas si va en juego (cantidad, precio y venta_juego).
    ...lineaNuevaParaEnviar(i),
    // En la misma unidad que el precio (piezas si va en juego).
    descuento_unitario: i._descuento > 0
      ? (i._piezas_por_juego && i._por_juego ? Math.round(i._descuento / i._piezas_por_juego * 100) / 100 : i._descuento)
      : undefined,
    descuento_pct:    i._descuento > 0 && i._descuento_pct ? i._descuento_pct : undefined,
    es_personalizado: i.es_personalizado || undefined,
    fabricar_pedido:  i.fabricar_pedido || undefined,
    es_restauracion:  i.es_restauracion || undefined,
    producto_unico:   i.producto_unico || undefined,
    retapizar:        i.retapizar || undefined,
    tela_por_definir: i.tela_por_definir || undefined,
    es_regalo:        i._regalo || undefined,
    // Con qué promoción salió el precio (ya va rebajado arriba).
    promocion_id:     i.promocion_id || undefined,
    fecha_entrega_prom: i.fecha_entrega_prom || undefined,
    specs_personalizacion: i.specs_personalizacion ?? undefined,
    ficha_especial:   i.ficha_especial || undefined,
    boceto_urls:      i.boceto_urls?.length ? i.boceto_urls : undefined,
  }
}
