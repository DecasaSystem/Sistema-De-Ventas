import { hoyBogota } from '@/utils/fechas'

/*
 * Excel sencillos (una tabla por hoja), con exceljs.
 *
 * Antes iban con la librería `xlsx` 0.18.5 (SheetJS): dejó de publicarse en npm
 * y esa versión trae avisos de seguridad conocidos (auditoría ERP 2026-12-21).
 * exceljs ya la usaban los Excel de Bonificaciones; ahora es la única. Se carga
 * al exportar (import dinámico), no en el paquete inicial de la app.
 *
 * Las funciones devuelven una promesa; quien las llama sin `await` sigue
 * funcionando igual (la descarga sale cuando el libro está listo).
 */

const MIME_XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'

/**
 * Genera y descarga un archivo .xlsx a partir de un arreglo de objetos.
 * Cada objeto es una fila; las claves del objeto son los encabezados de
 * columna. Añade automáticamente la fecha del día al nombre del archivo.
 *
 * @param {Array<Object>} filas             Filas a exportar.
 * @param {Object}   opts
 * @param {string}   opts.nombreArchivo     Nombre base del archivo (sin extensión ni fecha).
 * @param {string}  [opts.hoja='Datos']     Nombre de la hoja.
 * @param {number[]} [opts.anchos]          Anchos de columna ({ wch }). Si se omite, se autocalculan.
 */
export function exportarExcel(filas, { nombreArchivo, hoja = 'Datos', anchos } = {}) {
  return descargarLibro(
    [{ nombre: hoja, filas, anchos }],
    `${nombreArchivo}_${hoyBogota()}.xlsx`,
  )
}

/**
 * Igual que exportarExcel, pero reparte los datos en varias hojas.
 *
 * @param {Array<{nombre: string, filas: Array<Object>, anchos?: number[]}>} hojas
 * @param {Object} opts
 * @param {string} opts.nombreArchivo   Nombre base (sin extensión ni fecha).
 */
export function exportarExcelHojas(hojas, { nombreArchivo } = {}) {
  return descargarLibro(hojas, `${nombreArchivo}_${hoyBogota()}.xlsx`)
}

/**
 * Arma el libro y lo descarga con el nombre exacto que se le da.
 *
 * Cada hoja trae `filas` (objetos: las claves son los encabezados, en el
 * orden en que aparecen) o `celdas` (arreglo de arreglos, tal cual), y
 * `anchos` opcional en el formato de siempre ([{ wch: 20 }, …]).
 */
export async function descargarLibro(hojas, archivo) {
  const libro  = await armarLibroSimple(hojas)
  const buffer = await libro.xlsx.writeBuffer()
  const url    = URL.createObjectURL(new Blob([buffer], { type: MIME_XLSX }))
  const a      = document.createElement('a')
  a.href     = url
  a.download = archivo
  document.body.appendChild(a)
  a.click()
  document.body.removeChild(a)
  URL.revokeObjectURL(url)
}

/** El libro sin descargarlo (para probarlo o para agregarle algo). */
export async function armarLibroSimple(hojas) {
  const modulo  = await import('exceljs')
  const ExcelJS = modulo.default ?? modulo
  const libro   = new ExcelJS.Workbook()
  libro.creator = 'Decasa'
  libro.created = new Date()

  const usados = new Set()
  for (const { nombre, filas, celdas, anchos } of hojas) {
    const hoja = libro.addWorksheet(nombreHojaValido(nombre, usados))

    let matriz
    if (celdas) {
      matriz = celdas
    } else {
      const datos   = (filas && filas.length) ? filas : [{ '(sin datos)': '' }]
      const claves  = clavesEnOrden(datos)
      matriz = [claves, ...datos.map(f => claves.map(c => f[c]))]
      anchosDe(hoja, anchos ?? autoAnchos(datos, claves))
    }
    for (const fila of matriz) hoja.addRow((fila ?? []).map(celda))
    if (celdas && anchos) anchosDe(hoja, anchos)
  }
  return libro
}

/**
 * Lo que va en una celda: números y textos tal cual; null/undefined vacío.
 * Un objeto suelto (no fecha) se escribe como texto para no romper el libro.
 */
function celda(v) {
  if (v === null || v === undefined) return null
  if (typeof v === 'number' || typeof v === 'string' || typeof v === 'boolean' || v instanceof Date) return v
  return String(v)
}

/** Todas las claves de las filas, en el orden en que aparecen (como hacía xlsx). */
function clavesEnOrden(filas) {
  const vistas = new Set()
  for (const f of filas) for (const k of Object.keys(f ?? {})) vistas.add(k)
  return [...vistas]
}

function anchosDe(hoja, anchos) {
  anchos.forEach((a, i) => {
    const w = typeof a === 'number' ? a : a?.wch
    if (w) hoja.getColumn(i + 1).width = w
  })
}

/**
 * Excel no abre el archivo —falla entero, no la hoja— si un nombre de hoja
 * pasa de 31 caracteres, va vacío, se repite o trae : \ / ? * [ ]. Los nombres
 * salen de las categorías, que las escribe gente, así que se saneen aquí.
 */
function nombreHojaValido(nombre, usados) {
  const base = String(nombre ?? '')
    .replace(/[:\\/?*[\]]/g, ' ')
    .replace(/\s+/g, ' ')
    .trim()
    .slice(0, 31) || 'Hoja'

  let final = base
  let n = 2
  while (usados.has(final.toLowerCase())) {
    const sufijo = ` (${n++})`
    final = base.slice(0, 31 - sufijo.length) + sufijo
  }
  usados.add(final.toLowerCase())
  return final
}

/** Calcula el ancho de cada columna según el contenido más largo. */
function autoAnchos(filas, claves = clavesEnOrden(filas)) {
  return claves.map(clave => {
    const maxLen = filas.reduce((max, fila) => {
      const val = fila[clave] == null ? '' : String(fila[clave])
      return Math.max(max, val.length)
    }, clave.length)
    return { wch: Math.min(Math.max(maxLen + 2, 10), 50) }
  })
}
