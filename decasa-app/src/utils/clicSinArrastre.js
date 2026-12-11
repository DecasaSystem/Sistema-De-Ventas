/**
 * Seleccionar texto ya no cuenta como clic: ni cierra un modal ni abre una
 * tarjeta.
 *
 * Quejas del usuario (2026-11-30):
 * 1. En Editar y en muchos sitios, al seleccionar una palabra o un texto
 *    entero con el mouse para copiarlo, el modal se cerraba "como si le diera
 *    clic afuera".
 * 2. En Órdenes, al copiar algo de una tarjeta de la lista, se metía de una a
 *    la orden.
 *
 * Por qué: el navegador manda un `click` al soltar el mouse aunque uno haya
 * arrastrado para seleccionar.
 * - Modales: se cierran con `@click.self` en el fondo oscuro, que envuelve al
 *   panel. El clic le llega al ancestro común de donde se apretó y donde se
 *   soltó: si se aprieta dentro del panel y se suelta un poco por fuera, le
 *   llega al fondo y `.self` lo toma como un clic afuera.
 * - Tarjetas: casi todas las listas (Órdenes, Clientes, Producción…) abren el
 *   detalle con un `@click` en la tarjeta entera, así que terminar de
 *   seleccionar es "abrir".
 *
 * Arreglo para toda la app, sin tocar cada modal ni cada lista: antes de que
 * el clic llegue a nadie, se descarta si
 * - cae en un elemento grande (un fondo que tapa la pantalla) y no se apretó y
 *   soltó en ese mismo elemento, o
 * - el mouse se movió o fue doble/triple clic, quedó texto seleccionado dentro
 *   de lo que se tocó, y lo tocado no es un botón, enlace o campo.
 * Un clic normal (apretar y soltar sin moverse) pasa siempre igual.
 *
 * Lo que no se puede evitar: en un doble clic sobre una tarjeta, el PRIMER
 * clic ya es un clic normal y abre la orden antes del segundo. Para copiar de
 * una tarjeta, arrastrar (o abrir la orden y copiar ahí).
 */

const MOVIMIENTO_PX = 4
const INTERACTIVOS = 'button, a[href], input, textarea, select, label, summary, [role="button"], [contenteditable=""], [contenteditable="true"]'

let apretadoEn = null
let soltadoEn = null
let desde = null
let movido = false

/** ¿Tapa casi toda la pantalla? Así son los fondos de los modales. */
function esFondo(el) {
  if (!(el instanceof Element)) return false
  const r = el.getBoundingClientRect()
  return r.width >= window.innerWidth * 0.9 && r.height >= window.innerHeight * 0.6
}

/** ¿Hay texto seleccionado que empieza o termina dentro de `el`? */
function seleccionoTextoEn(el) {
  const sel = window.getSelection?.()
  if (!sel || sel.isCollapsed || !sel.toString().trim()) return false
  return el.contains(sel.anchorNode) || el.contains(sel.focusNode)
}

export function instalarClicSinArrastre() {
  window.addEventListener('pointerdown', (e) => {
    apretadoEn = e.target; soltadoEn = null; desde = { x: e.clientX, y: e.clientY }; movido = false
  }, true)
  window.addEventListener('pointermove', (e) => {
    if (!desde || movido || !e.buttons) return
    movido = Math.abs(e.clientX - desde.x) > MOVIMIENTO_PX || Math.abs(e.clientY - desde.y) > MOVIMIENTO_PX
  }, true)
  window.addEventListener('pointerup', (e) => { soltadoEn = e.target }, true)
  window.addEventListener('click', (e) => {
    // Un clic por teclado (Enter) o hecho por código no tiene arrastre.
    if (!e.isTrusted || e.detail === 0 || !apretadoEn) return
    const objetivo = e.target
    const fueArrastre = apretadoEn !== objetivo || (soltadoEn && soltadoEn !== objetivo)
    const cerrariaModal = fueArrastre && esFondo(objetivo)
    const fueSeleccion = (movido || e.detail >= 2)
      && objetivo instanceof Element
      && !objetivo.closest(INTERACTIVOS)
      && seleccionoTextoEn(objetivo)
    if (cerrariaModal || fueSeleccion) {
      e.stopImmediatePropagation()
      e.preventDefault()
    }
  }, true)
}
