// Genera, a partir de scripts/paleta.mjs:
//   src/assets/tema.css         los colores del sistema (tokens de Tailwind)
//   src/assets/modo-oscuro.css  cómo se ven esos colores en modo oscuro
// Correr con `node scripts/generar-tema.mjs` después de cambiar algo aquí o en
// la paleta (los .css no se editan a mano).
//
// Por qué así (2026-12-03, el usuario: "se ve raro, el logo se pierde, para
// alguien con problemas de los ojos no se lee"): la app no usa variantes
// `dark:`; el modo oscuro vuelve a pintar las clases de siempre. Antes solo se
// cambiaban grises y blanco y quedaban tres problemas:
//   1. Los rellenos claros de color (bg-amber-50, bg-blue-100 de los chips y
//      avisos) seguían claros: parches que encandilan sobre el fondo oscuro.
//   2. Los textos de color pensados para fondo blanco (text-blue-700,
//      text-indigo-600, text-red-800…) quedaban oscuros sobre oscuro.
//   3. El gris 400/300 (fechas, tienda, vendedor) bajaba a menos de 2:1.
// Regla de diseño: en oscuro la escala de cada color se voltea. Lo que era un
// tinte claro (50–200) pasa a ser el mismo color transparente sobre lo que haya
// debajo (sirve igual sobre la tarjeta que sobre el fondo), y lo que era texto
// oscuro (600–900) pasa a ser el mismo color claro. Los rellenos sólidos de
// botón (500–700 con texto blanco) no se tocan: ya se leen.
import { writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { FAMILIAS, POR_USO, TINTE_OSCURO } from './paleta.mjs'

const COLORES = ['red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan',
  'sky', 'blue', 'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose']
const GRISES = ['gray', 'slate', 'zinc', 'neutral', 'stone']

// Neutros del modo oscuro: grafito casi neutro (un pelo frío), no azul marino.
// Con fondo azul marino el logo (azul marino) y el azul de la marca se perdían,
// y todo se veía teñido. Nada es negro puro ni blanco puro: el negro puro con
// texto blanco "vibra" (halación) para quien tiene astigmatismo.
// Contraste del texto sobre la tarjeta (#1c1d21), WCAG:
//   900 15:1 · 800 13,6:1 · 700 11,5:1 · 600 8,4:1 · 500 6,3:1 · 400 5,3:1 · 300 3,2:1
// (antes el gris 400 daba 1,9:1 y el 500, 3,1:1).
const N = {
  fondo: '#111214',     // la página
  tarjeta: '#1c1d21',   // bg-white
  hundido: '#16171a',   // bg-gray-50: panel dentro de una tarjeta / página
  control: '#27282d',   // bg-gray-100: pastillas, botones secundarios, chips
  control2: '#313238',  // bg-gray-200
  control3: '#3c3d44',  // bg-gray-300
  elevado: '#383940',   // bg-white dentro de una pastilla bg-gray-100 (pestaña activa)
  linea1: '#26272c',    // border-gray-100
  linea2: '#303137',    // border-gray-200
  linea3: '#45464e',    // border-gray-300 (cajas de texto)
}
const TEXTO = { 900: '#f3f3f5', 800: '#e7e7ea', 700: '#d5d5da', 600: '#b6b6be', 500: '#9e9ea8', 400: '#90909a', 300: '#6c6c75', 200: '#4a4b52', 100: '#3a3b41' }
const FONDO_GRIS = { 50: N.hundido, 100: N.control, 200: N.control2, 300: N.control3,
  // Los grises oscuros con texto blanco (globos, botones oscuros) se vuelven un
  // gris claro de superficie elevada; si quedaran como estaban serían invisibles.
  700: '#55565f', 800: '#4a4b53', 900: '#505159' }
const HOVER_GRIS = { 50: '#222327', 100: '#2d2e33', 200: '#383940', 300: '#43444b', 700: '#60616a', 800: '#55565f', 900: '#5b5c65' }
const BORDE_GRIS = { 50: N.linea1, 100: N.linea1, 200: N.linea2, 300: N.linea3, 400: '#5a5b63', 500: '#6c6c75', 600: '#55565f', 700: '#55565f', 800: '#4a4b53' }

// Tinte = el tono 400 del color, transparente. Cuánto según el paso de la escala.
const TINTE = { 50: 10, 100: 16, 200: 24, 300: 34 }
const TINTE_HOVER = { 50: 16, 100: 22, 200: 30, 300: 40 }
const BORDE = { 50: 16, 100: 22, 200: 32, 300: 45, 400: 60 }
// Texto de color: el paso de la escala al que se va en oscuro.
const TEXTO_COLOR = { 400: 300, 500: 400, 600: 300, 700: 300, 800: 200, 900: 200 }

const v = (c, n) => {
  if (!FAMILIAS[c]?.[n]) throw new Error(`No está ${c}-${n} en paleta.mjs`)
  return FAMILIAS[c][n]
}
// Relleno sólido: el que de verdad se usa de fondo (el ámbar de fondo es marino).
const relleno = (c, n) => POR_USO['background-color'][c]?.[n] ?? v(c, n)
const tinte = (c, pct) => `color-mix(in oklab, ${TINTE_OSCURO[c] ?? v(c, 400)} ${pct}%, transparent)`
const esc = (s) => s.replace(/[:/]/g, (m) => '\\' + m)
const sel = (cls, pseudo = '') => `html.dark .${esc(cls)}${pseudo}`
const grupoHover = (cls) => `html.dark .group:hover .${esc(cls)}`
// Las reglas con la misma declaración se juntan en una sola (pesa menos).
const porDecl = new Map()
const r = (selectores, decl) => {
  if (!porDecl.has(decl)) porDecl.set(decl, [])
  porDecl.get(decl).push(...[].concat(selectores))
}

// ── Blanco: las tarjetas, barras y hojas ───────────────────────────────────
r(sel('bg-white'), `background-color: ${N.tarjeta}`)
r([sel('hover:bg-white', ':hover'), sel('active:bg-white', ':active')], `background-color: ${N.control}`)
r(sel('border-white'), `border-color: ${N.tarjeta}`)
// bg-white/80, /90, /95 (encabezados fijos que dejan ver un poco detrás).
for (const o of [70, 80, 90, 95]) r(sel(`bg-white/${o}`), `background-color: color-mix(in srgb, ${N.tarjeta} ${o}%, transparent)`)

// ── Grises ─────────────────────────────────────────────────────────────────
for (const g of GRISES) {
  for (const [n, c] of Object.entries(FONDO_GRIS)) r(sel(`bg-${g}-${n}`), `background-color: ${c}`)
  for (const [n, c] of Object.entries(HOVER_GRIS)) {
    r([sel(`hover:bg-${g}-${n}`, ':hover'), sel(`active:bg-${g}-${n}`, ':active'), sel(`focus:bg-${g}-${n}`, ':focus')], `background-color: ${c}`)
  }
  for (const [n, t] of Object.entries(TEXTO)) {
    r([sel(`text-${g}-${n}`), sel(`hover:text-${g}-${n}`, ':hover'), grupoHover(`group-hover:text-${g}-${n}`)], `color: ${t}`)
    r(sel(`placeholder-${g}-${n}`, '::placeholder'), `color: ${TEXTO[400]}`)
  }
  r(sel(`disabled:bg-${g}-50`, ':disabled'), `background-color: ${N.hundido}`)
  r(sel(`disabled:bg-${g}-100`, ':disabled'), `background-color: ${N.control}`)
  r(sel(`disabled:text-${g}-400`, ':disabled'), `color: ${TEXTO[300]}`)
  r(sel(`disabled:text-${g}-500`, ':disabled'), `color: ${TEXTO[400]}`)
  for (const [n, c] of Object.entries(BORDE_GRIS)) {
    r([sel(`border-${g}-${n}`), sel(`hover:border-${g}-${n}`, ':hover'),
      `html.dark .${esc(`divide-${g}-${n}`)} > :not(:last-child)`], `border-color: ${c}`)
  }
}

// ── Colores ────────────────────────────────────────────────────────────────
for (const c of COLORES) {
  for (const [n, pct] of Object.entries(TINTE)) {
    r(sel(`bg-${c}-${n}`), `background-color: ${tinte(c, pct)}`)
    r([sel(`hover:bg-${c}-${n}`, ':hover'), sel(`active:bg-${c}-${n}`, ':active')], `background-color: ${tinte(c, TINTE_HOVER[n])}`)
  }
  // Con opacidad (bg-blue-50/40): el mismo tinte, más suave. Solo los que se usan (50 y 100).
  for (const n of [50, 100]) {
    for (const o of [30, 40, 50, 60, 70]) {
      r(sel(`bg-${c}-${n}/${o}`), `background-color: ${tinte(c, Math.round(TINTE[n] * o / 100))}`)
      r(sel(`hover:bg-${c}-${n}/${o}`, ':hover'), `background-color: ${tinte(c, Math.round(TINTE_HOVER[n] * o / 100))}`)
    }
  }
  for (const [n, pct] of Object.entries(BORDE)) {
    r([sel(`border-${c}-${n}`), sel(`hover:border-${c}-${n}`, ':hover'),
      `html.dark .${esc(`divide-${c}-${n}`)} > :not(:last-child)`], `border-color: ${tinte(c, pct)}`)
    r(sel(`ring-${c}-${n}`), `--tw-ring-color: ${tinte(c, pct + 15)}`)
  }
  for (const [n, a] of Object.entries(TEXTO_COLOR)) {
    r([sel(`text-${c}-${n}`), sel(`hover:text-${c}-${n}`, ':hover'), grupoHover(`group-hover:text-${c}-${n}`),
      sel(`placeholder-${c}-${n}`, '::placeholder')], `color: ${v(c, a)}`)
  }
  r(sel(`placeholder-${c}-300`, '::placeholder'), `color: ${tinte(c, 70)}`)
  // Rellenos sólidos 500 (botón "Cerrar sesión", "Pendiente" en ámbar…): sobre
  // fondo oscuro brillan de más y cansan la vista. Bajan al 600, que además
  // le da más contraste al texto blanco que llevan encima.
  r(sel(`bg-${c}-500`), `background-color: ${relleno(c, 600)}`)
  // …y su hover (casi siempre hover:bg-X-600) baja uno más, si no dejaría de cambiar.
  r(sel(`hover:bg-${c}-600`, ':hover'), `background-color: ${relleno(c, 700)}`)
}
const reglas = [...porDecl].map(([decl, s]) => `${s.join(',\n')} { ${decl} !important; }`)

const css = `/* GENERADO por scripts/generar-tema.mjs — no editar a mano.
   Cómo se ven los colores de Tailwind en modo oscuro (ver el porqué allá). */
html.dark {
  --oscuro-fondo: ${N.fondo};
  --oscuro-tarjeta: ${N.tarjeta};
  --oscuro-hundido: ${N.hundido};
  --oscuro-control: ${N.control};
  --oscuro-elevado: ${N.elevado};
  --oscuro-linea: ${N.linea2};
  --oscuro-linea-fuerte: ${N.linea3};
  --oscuro-texto: ${TEXTO[800]};
  --oscuro-texto-suave: ${TEXTO[600]};
  --oscuro-texto-tenue: ${TEXTO[400]};
}

${reglas.join('\n')}
`
const destino = fileURLToPath(new URL('../src/assets/modo-oscuro.css', import.meta.url))
writeFileSync(destino, css)
console.log(`modo-oscuro.css: ${reglas.length} reglas`)

// ── tema.css: los tokens de color ──────────────────────────────────────────
const tokens = []
for (const [f, tonos] of Object.entries(FAMILIAS)) {
  for (const [n, hex] of Object.entries(tonos)) tokens.push(`  --color-${f}-${n}: ${hex};`)
}
for (const [uso, familias] of Object.entries(POR_USO)) {
  for (const [f, tonos] of Object.entries(familias)) {
    for (const [n, hex] of Object.entries(tonos)) tokens.push(`  --${uso}-${f}-${n}: ${hex};`)
  }
}
writeFileSync(fileURLToPath(new URL('../src/assets/tema.css', import.meta.url)),
  `/* GENERADO por scripts/generar-tema.mjs desde scripts/paleta.mjs — no editar a mano. */
@theme {
${tokens.join('\n')}
}
`)
console.log(`tema.css: ${tokens.length} colores`)
