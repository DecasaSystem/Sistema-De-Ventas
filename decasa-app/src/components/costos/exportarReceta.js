/**
 * Sacar una receta de Costos para el taller o para el contador (mejora 11, usuario 2026-12-04):
 * en Excel (para hacer cuentas) o impresa (para pegarla en el taller). Todo sale de la ficha
 * ya cargada: no se vuelve a calcular nada, las cifras son las del servidor.
 */
import { descargarLibro } from '@/utils/exportarExcel'

const num = (v) => Math.round((Number(v) || 0) * 100) / 100
const pesos = (v) => '$' + Math.round(Number(v) || 0).toLocaleString('es-CO')

function nombreArchivo(ficha) {
  return String(ficha.nombre || 'receta').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 60) || 'receta'
}

/** Las filas de abajo de la receta: materiales, desperdicio, mano de obra, indirectos y total. */
function totales(ficha) {
  const filas = [
    ['Materiales', num(ficha.costo_materiales)],
  ]
  if (Number(ficha.costo_desperdicio) > 0) filas.push([`Desperdicio (${ficha.pct_desperdicio ?? ficha.pct_desperdicio_general ?? ''} %)`.replace(' ( %)', ''), num(ficha.costo_desperdicio)])
  filas.push(['Mano de obra', num(ficha.costo_mano_obra)])
  if (Number(ficha.costo_indirectos) > 0) filas.push([`Indirectos (${ficha.pct_indirectos ?? ''} %)`.replace(' ( %)', ''), num(ficha.costo_indirectos)])
  filas.push(['COSTO DE FABRICACIÓN', num(ficha.costo_total)])
  return filas
}

export function excelReceta(ficha, precioVenta = null) {
  const filas = [
    ['Receta', ficha.nombre],
    ['Categoría', ficha.categoria ?? ''],
    ...(ficha.producto ? [['Producto', ficha.producto.nombre + (ficha.variante_config?.opcion ? ' · ' + ficha.variante_config.opcion.nombre : '')]] : []),
    [],
    ['Sección', 'Tipo', 'Descripción', 'Cantidad', 'Unidad', 'Valor unitario', 'Subtotal', 'Del catálogo'],
    ...(ficha.items ?? []).map(i => [
      i.seccion || 'General',
      i.es_mano_obra ? 'Mano de obra' : 'Material',
      i.descripcion,
      num(i.cantidad),
      i.unidad || (i.es_mano_obra ? 'h' : 'und'),
      num(i.precio_unitario),
      num(i.subtotal),
      i.es_mano_obra ? (i.tarifa_proceso_id ? 'Tarifas' : '') : (i.material_id ? 'Sí' : 'No'),
    ]),
    [],
    ...totales(ficha).map(([t, v]) => ['', '', t, '', '', '', v]),
  ]
  if (precioVenta) {
    filas.push(['', '', 'Precio de venta', '', '', '', num(precioVenta)])
    filas.push(['', '', 'Factor (venta ÷ costo)', '', '', '', Number(ficha.costo_total) > 0 ? num(precioVenta / ficha.costo_total) : ''])
  }

  return descargarLibro([{
    nombre: 'Receta',
    celdas: filas,
    anchos: [{ wch: 16 }, { wch: 13 }, { wch: 40 }, { wch: 10 }, { wch: 9 }, { wch: 14 }, { wch: 14 }, { wch: 12 }],
  }], `receta_${nombreArchivo(ficha)}.xlsx`)
}

const esc = (s) => String(s ?? '').replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]))

/**
 * Hoja para imprimir. Se abre en una ventana nueva en el mismo toque (sin esperar nada:
 * en la app instalada una ventana abierta después de un await la bloquea el celular).
 */
export function imprimirReceta(ficha) {
  const w = window.open('', '_blank')
  if (!w) return false

  const porSeccion = new Map()
  for (const i of ficha.items ?? []) {
    const s = i.seccion || 'General'
    if (!porSeccion.has(s)) porSeccion.set(s, [])
    porSeccion.get(s).push(i)
  }
  const secciones = [...porSeccion.entries()].map(([s, items]) => `
    <h2>${esc(s)}</h2>
    <table>
      <thead><tr><th>Descripción</th><th class="n">Cantidad</th><th>Unidad</th><th class="n">Valor</th><th class="n">Subtotal</th></tr></thead>
      <tbody>${items.map(i => `<tr>
        <td>${esc(i.descripcion)}${i.es_mano_obra ? ' <small>(mano de obra)</small>' : ''}</td>
        <td class="n">${num(i.cantidad).toLocaleString('es-CO')}</td>
        <td>${esc(i.unidad || (i.es_mano_obra ? 'h' : 'und'))}</td>
        <td class="n">${pesos(i.precio_unitario)}</td>
        <td class="n">${pesos(i.subtotal)}</td></tr>`).join('')}
      </tbody>
    </table>`).join('')

  w.document.write(`<!DOCTYPE html><html lang="es"><head><meta charset="utf-8">
<title>Receta ${esc(ficha.nombre)}</title>
<style>
  body { font-family: system-ui, sans-serif; color: #111; margin: 24px; font-size: 12px; }
  h1 { font-size: 18px; margin: 0 0 2px; } p.sub { color: #555; margin: 0 0 16px; }
  h2 { font-size: 13px; margin: 16px 0 4px; text-transform: capitalize; }
  table { width: 100%; border-collapse: collapse; }
  th, td { border-bottom: 1px solid #ddd; padding: 4px 6px; text-align: left; }
  th { background: #f3f4f6; font-weight: 600; } .n { text-align: right; white-space: nowrap; }
  small { color: #777; } .tot { margin-top: 16px; width: 50%; margin-left: auto; }
  .tot td:last-child { text-align: right; } .tot tr:last-child td { font-weight: 700; border-top: 2px solid #111; }
  @media print { body { margin: 0; } }
</style></head><body>
<h1>${esc(ficha.nombre)}</h1>
<p class="sub">${esc(ficha.categoria ?? '')}${ficha.producto ? ' · ' + esc(ficha.producto.nombre) : ''} · ${new Date().toLocaleDateString('es-CO')}</p>
${secciones}
<table class="tot"><tbody>${totales(ficha).map(([t, v]) => `<tr><td>${esc(t)}</td><td>${pesos(v)}</td></tr>`).join('')}</tbody></table>
</body></html>`)
  w.document.close()
  // Se imprime desde aquí y no con un script adentro de la hoja: la política de
  // contenido (vercel.json) no deja correr scripts sueltos. La espera es para que
  // la hoja alcance a pintarse.
  setTimeout(() => { if (!w.closed) { w.focus(); w.print() } }, 300)
  return true
}
