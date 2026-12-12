import { reactive } from 'vue'

// Normaliza categoría a una clave de template. Acepta uno o varios textos
// (ej. nombre + categoría) y los combina, quitando tildes, para reconocer mejor.
// Ej: resolverCategoria('Silla de comedor tapizada', 'comedor') → 'sillas_comedor'
export function resolverCategoria(...textos) {
  const c = textos
    .filter(Boolean)
    .join(' ')
    .toLowerCase()
    .normalize('NFD').replace(/[̀-ͯ]/g, '')   // quita tildes
    .trim()
  if (!c) return null

  // ── Sillas primero: una silla es silla aunque diga "de comedor", "de barra"… ──
  if (/\bsilla|butaca|poltrona\b/.test(c) || c.includes('sillas')) {
    if (c.includes('barra') || c.includes('taburete') || c.includes('bar'))     return 'sillas_barra'
    if (c.includes('comedor') || c.includes('mesa'))                            return 'sillas_comedor'
    return 'sillas_aux'
  }
  if (c.includes('taburete'))                                                    return 'sillas_barra'

  if (c.includes('modular'))                                                     return 'sofas_modulares'
  if (c.includes('sofa cama') || c.includes('sofacama'))                         return 'sofa_camas'
  if (c.includes('sofa') || c.includes('sillon') || c.includes('seccional'))     return 'sofas'
  if (c.includes('colchon'))                                                     return 'colchones'
  if (c.includes('cama') || c.includes('cabecero') || c.includes('cabecera'))    return 'camas'
  if (c.includes('comedor'))                                                     return 'comedores'   // mesa de comedor (ya se descartaron sillas)
  if (c.includes('escritorio'))                                                  return 'escritorios'
  if (c.includes('noche') || c.includes('nochero') || c.includes('nochera'))     return 'mesas_noche'
  if (c.includes(' tv') || c.includes('televi') || c.includes('rack'))           return 'mesas_tv'
  if (c.includes('mesa') || c.includes('auxiliar') || c.includes('consola') || c.includes('centro')) return 'mesas'
  if (c.includes('cajon') || c.includes('zapatero') || c.includes('comoda') || c.includes('gavetero')) return 'cajoneros'
  return null
}

/**
 * Devuelve los campos a mostrar según si es producto del catálogo o nuevo.
 *  - isCatalogo = true  → solo campos que NO sean solo_nuevo (lo que cambia)
 *  - isCatalogo = false → todos los campos (producto completamente nuevo)
 */
export function camposParaModo(template, isCatalogo) {
  if (!template) return []
  return isCatalogo
    ? template.campos.filter(c => !c.solo_nuevo)
    : template.campos
}

// Construye descripción textual de specs para el cotizador IA
export function specsToDescripcion(specs, template) {
  if (!template || !specs || !Object.keys(specs).length) return ''
  return template.campos
    .filter(c => specs[c.key] !== null && specs[c.key] !== undefined && specs[c.key] !== '')
    .map(c => `${c.label}: ${specs[c.key]}${c.unit ? ' ' + c.unit : ''}`)
    .join('. ')
}

// Extrae dimensiones numéricas de un objeto de specs
export function extraerDimensiones(specs) {
  return {
    largo_cm:    parseFloat(specs?.largo_cm || specs?.largo_total_cm) || null,
    ancho_cm:    parseFloat(specs?.ancho_cm)    || null,
    alto_cm:     parseFloat(specs?.alto_cm)     || null,
    num_puestos: parseInt(specs?.num_puestos)   || null,
  }
}

// ─── Templates por categoría ──────────────────────────────────────────────────
// solo_nuevo: true → solo se muestra cuando el producto no tiene catálogo (campo estructural)
// sin flag       → se muestra siempre (es lo que el cliente quiere cambiar)

const SEL = (options) => ({ type: 'select', options })
const NUM = (placeholder, unit = 'cm') => ({ type: 'number', placeholder, unit })
const TXT = (placeholder) => ({ type: 'text', placeholder })
const N   = true   // alias: solo_nuevo

// Reactivo: las listas de los selects se cambian en Gestión → Ajustes (ver
// aplicarOpcionesFabricacion abajo) y las pantallas abiertas se repintan solas.
export const SPECS_TEMPLATES = reactive({
  sofas: {
    titulo: 'Sofá',
    campos: [
      { key: 'num_puestos', label: 'Puestos',          ...SEL(['2', '3', '4', 'L / esquinero']), solo_nuevo: N },
      { key: 'tela',        label: 'Material / tela',  ...TXT('ej: cuero negro, microfibra beige'), useVariantes: true },
      { key: 'tipo_brazos', label: 'Brazos',           ...SEL(['Con brazos', 'Sin brazos']),       solo_nuevo: N },
      { key: 'tipo_patas',  label: 'Patas',            ...SEL(['Madera', 'Metálicas', 'Sin patas']), solo_nuevo: N },
      { key: 'largo_cm',    label: 'Largo',            ...NUM('200'),                              solo_nuevo: N },
      { key: 'ancho_cm',    label: 'Ancho (prof.)',    ...NUM('90'),                               solo_nuevo: N },
      { key: 'alto_cm',     label: 'Alto',             ...NUM('85'),                               solo_nuevo: N },
    ],
  },

  sofas_modulares: {
    titulo: 'Sofá modular',
    campos: [
      { key: 'num_puestos',    label: 'Módulos / puestos', type: 'number', placeholder: '4',          solo_nuevo: N },
      { key: 'tela',           label: 'Material / tela',   ...TXT('ej: tela chenille, cuero'), useVariantes: true },
      { key: 'tipo_patas',     label: 'Patas',             ...SEL(['Madera', 'Metálicas', 'Sin patas']), solo_nuevo: N },
      { key: 'largo_total_cm', label: 'Largo total',       ...NUM('300'),                             solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho (prof.)',     ...NUM('90'),                              solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',              ...NUM('85'),                              solo_nuevo: N },
    ],
  },

  sofa_camas: {
    titulo: 'Sofá cama',
    campos: [
      { key: 'num_puestos', label: 'Puestos',         ...SEL(['2', '3']),    solo_nuevo: N },
      { key: 'tela',        label: 'Material / tela', ...TXT('ej: tela, cuero'), useVariantes: true },
      { key: 'largo_cm',    label: 'Largo',           ...NUM('190'),         solo_nuevo: N },
      { key: 'ancho_cm',    label: 'Ancho',           ...NUM('90'),          solo_nuevo: N },
      { key: 'alto_cm',     label: 'Alto',            ...NUM('85'),          solo_nuevo: N },
    ],
  },

  camas: {
    titulo: 'Cama / base',
    campos: [
      { key: 'tamano',           label: 'Tamaño',          ...SEL(['Sencilla (100 cm)', 'Doble (120 cm)', 'Semi-doble (140 cm)', 'Queen (160 cm)', 'King (200 cm)']), solo_nuevo: N },
      { key: 'tipo_cabecero',    label: 'Tipo de cabecero', ...SEL(['Tapizado', 'Madera', 'Metálico', 'Sin cabecero']) },
      { key: 'tela_cabecero',    label: 'Tela / material cabecero', ...TXT('ej: paño gris, madera roble'), useVariantes: true },
      { key: 'alto_cabecero_cm', label: 'Alto cabecero',   ...NUM('120'),    solo_nuevo: N },
    ],
  },

  colchones: {
    titulo: 'Colchón',
    campos: [
      { key: 'tamano',     label: 'Tamaño',  ...SEL(['Sencillo (100 cm)', 'Doble (120 cm)', 'Semi-doble (140 cm)', 'Queen (160 cm)', 'King (200 cm)']), solo_nuevo: N },
      { key: 'tipo',       label: 'Tipo',    ...SEL(['Espuma', 'Resortes', 'Látex', 'Viscoelástica']) },
      { key: 'espesor_cm', label: 'Espesor', ...NUM('25'),                   solo_nuevo: N },
    ],
  },

  comedores: {
    titulo: 'Comedor (solo mesa)',
    campos: [
      { key: 'num_puestos',    label: 'Puestos',       ...SEL(['4', '6', '8', '10', '12']),                    solo_nuevo: N },
      // Base y cubierta van aparte (usuario, 2026-12-12): base metal con cubierta de
      // madera, base madera con cubierta de piedra, o las dos de madera. Antes era un
      // solo "Material mesa" (key material): las órdenes viejas lo siguen mostrando.
      { key: 'material_base',     label: 'Material base',     ...SEL(['Madera', 'Metal', 'Piedra']),                       antes: 'material', solo_nuevo: N },
      { key: 'material_cubierta', label: 'Material cubierta', ...SEL(['Madera', 'Melanina', 'Vidrio', 'Mármol', 'Piedra']), antes: 'material', solo_nuevo: N },
      { key: 'forma',          label: 'Forma',         ...SEL(['Rectangular', 'Redonda', 'Cuadrada']),          solo_nuevo: N },
      { key: 'largo_cm',       label: 'Largo',         ...NUM('180'),                                          solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho',         ...NUM('90'),                                           solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',          ...NUM('75'),                                           solo_nuevo: N },
    ],
  },

  sillas_comedor: {
    titulo: 'Silla comedor',
    campos: [
      { key: 'tela',                label: 'Tapizado / tela',  ...TXT('ej: cuero negro, tela chenille'), useVariantes: true },
      { key: 'material_estructura', label: 'Estructura',       ...SEL(['Madera', 'Metálica', 'Plástico']),  solo_nuevo: N },
      { key: 'con_brazos',          label: 'Con brazos',       ...SEL(['No', 'Sí']),                        solo_nuevo: N },
      { key: 'alto_asiento_cm',     label: 'Alto asiento',     ...NUM('45'),                                solo_nuevo: N },
    ],
  },

  sillas_aux: {
    titulo: 'Silla auxiliar / sala',
    campos: [
      { key: 'tela',       label: 'Tapizado / tela', ...TXT('ej: tela jaspe, cuero café'), useVariantes: true },
      { key: 'tipo_patas', label: 'Patas',           ...SEL(['Madera', 'Metálicas']),      solo_nuevo: N },
      { key: 'con_brazos', label: 'Con brazos',      ...SEL(['No', 'Sí']),                 solo_nuevo: N },
      { key: 'ancho_cm',   label: 'Ancho',           ...NUM('70'),                         solo_nuevo: N },
      { key: 'alto_cm',    label: 'Alto total',      ...NUM('90'),                         solo_nuevo: N },
    ],
  },

  sillas_barra: {
    titulo: 'Silla de barra',
    campos: [
      { key: 'tela',           label: 'Tapizado / tela', ...TXT('ej: cuero blanco, tela gris'), useVariantes: true },
      { key: 'altura',         label: 'Altura',          ...SEL(['Alta – bar (~75 cm)', 'Media – counter (~65 cm)']), solo_nuevo: N },
      { key: 'con_respaldo',   label: 'Con respaldo',    ...SEL(['Sí', 'No']),                                        solo_nuevo: N },
      { key: 'con_reposapiés', label: 'Con reposapiés',  ...SEL(['Sí', 'No']),                                        solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto total',      ...NUM('110'),                                               solo_nuevo: N },
    ],
  },

  escritorios: {
    titulo: 'Escritorio',
    campos: [
      { key: 'tipo',           label: 'Tipo',           ...SEL(['Recto', 'En L', 'Esquinero']),           solo_nuevo: N },
      { key: 'material',       label: 'Material',       ...SEL(['Melanina', 'Madera sólida', 'Vidrio']) },
      { key: 'color_material', label: 'Color / acabado', ...TXT('ej: roble, blanco, negro') },
      { key: 'num_cajones',    label: 'Cajones',        type: 'number', placeholder: '3',                 solo_nuevo: N },
      { key: 'largo_cm',       label: 'Largo',          ...NUM('140'),                                    solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho',          ...NUM('60'),                                     solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',           ...NUM('75'),                                     solo_nuevo: N },
    ],
  },

  mesas: {
    titulo: 'Mesa',
    campos: [
      { key: 'tipo',           label: 'Tipo',            ...SEL(['Centro', 'Auxiliar', 'Consola', 'TV', 'Noche']),       solo_nuevo: N },
      { key: 'forma',          label: 'Forma',           ...SEL(['Redonda', 'Rectangular', 'Cuadrada', 'Irregular']),    solo_nuevo: N },
      { key: 'material_base',     label: 'Material base',     ...SEL(['Madera', 'Metal', 'Piedra']),                       antes: 'material' },
      { key: 'material_cubierta', label: 'Material cubierta', ...SEL(['Madera', 'Melanina', 'Vidrio', 'Mármol', 'Piedra']), antes: 'material' },
      { key: 'color_material', label: 'Color / acabado', ...TXT('ej: nogal, blanco mate') },
      { key: 'largo_cm',       label: 'Largo / diámetro', ...NUM('100'),                                                 solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho',           ...NUM('60'),                                                   solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',            ...NUM('45'),                                                   solo_nuevo: N },
    ],
  },

  mesas_noche: {
    titulo: 'Mesa de noche',
    campos: [
      { key: 'material',       label: 'Material',        ...SEL(['Madera sólida', 'Melanina', 'Metal']) },
      { key: 'color_material', label: 'Color / acabado', ...TXT('ej: roble, blanco') },
      { key: 'num_cajones',    label: 'Cajones',         type: 'number', placeholder: '2',  solo_nuevo: N },
      { key: 'largo_cm',       label: 'Largo',           ...NUM('50'),                       solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho',           ...NUM('40'),                       solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',            ...NUM('55'),                       solo_nuevo: N },
    ],
  },

  mesas_tv: {
    titulo: 'Mesa para TV',
    campos: [
      { key: 'material',       label: 'Material',        ...SEL(['Madera sólida', 'Melanina', 'Vidrio']) },
      { key: 'color_material', label: 'Color / acabado', ...TXT('ej: roble, negro') },
      { key: 'num_cajones',    label: 'Cajones',         type: 'number', placeholder: '2',  solo_nuevo: N },
      { key: 'largo_cm',       label: 'Largo',           ...NUM('150'),                      solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho',           ...NUM('40'),                       solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',            ...NUM('50'),                       solo_nuevo: N },
    ],
  },

  cajoneros: {
    titulo: 'Cajonero / zapatero',
    campos: [
      { key: 'material',       label: 'Material',        ...SEL(['Madera sólida', 'Melanina']) },
      { key: 'color_material', label: 'Color / acabado', ...TXT('ej: cedro natural, blanco') },
      { key: 'num_cajones',    label: 'Cajones',         type: 'number', placeholder: '5',  solo_nuevo: N },
      { key: 'largo_cm',       label: 'Largo',           ...NUM('90'),                       solo_nuevo: N },
      { key: 'ancho_cm',       label: 'Ancho',           ...NUM('45'),                       solo_nuevo: N },
      { key: 'alto_cm',        label: 'Alto',            ...NUM('120'),                      solo_nuevo: N },
    ],
  },

  // Fallback para muebles híbridos o categorías no reconocidas
  generico: {
    titulo: 'Mueble personalizado',
    campos: [
      { key: 'material',       label: 'Material principal',  ...TXT('ej: madera sólida, melanina, tapizado') },
      { key: 'color_material', label: 'Color / acabado',     ...TXT('ej: roble natural, blanco, negro mate') },
      { key: 'tela',           label: 'Tapizado / tela',     ...TXT('ej: cuero café, tela gris'), useVariantes: true },
      { key: 'num_cajones',    label: 'Cajones',             type: 'number', placeholder: '0' },
      { key: 'largo_cm',       label: 'Largo',               ...NUM('120') },
      { key: 'ancho_cm',       label: 'Ancho',               ...NUM('60') },
      { key: 'alto_cm',        label: 'Alto',                ...NUM('80') },
    ],
  },
})

// ─── Listas que se cambian en Gestión → Ajustes ───────────────────────────────
// (usuario, 2026-12-12: "un select predeterminado de maderas que ni siquiera
// manejamos; desde Gestión se pone lo que se puede elegir"). Gestión guarda
// solo las cambiadas, con la clave "plantilla:campo"; las demás siguen con lo
// de fábrica de arriba. Lo guardado en órdenes viejas no cambia: es texto.

/** Las listas como vienen de fábrica (copia, antes de aplicar lo de Gestión). */
export const LISTAS_FABRICACION = Object.entries(SPECS_TEMPLATES).flatMap(([plantilla, t]) =>
  t.campos
    .filter(c => c.type === 'select')
    .map(c => ({
      clave:     `${plantilla}:${c.key}`,
      // La lista que tenía antes en Gestión, si el campo se partió (material → base y cubierta).
      antes:     c.antes ? `${plantilla}:${c.antes}` : null,
      plantilla, mueble: t.titulo, campo: c.label,
      fabrica:   [...c.options],
    })))

/** Pone en cada select la lista de Gestión, o la de fábrica si no la cambiaron. */
export function aplicarOpcionesFabricacion(mapa) {
  const m = mapa && typeof mapa === 'object' ? mapa : {}
  for (const l of LISTAS_FABRICACION) {
    const campo = SPECS_TEMPLATES[l.plantilla].campos.find(c => `${l.plantilla}:${c.key}` === l.clave)
    const propia = listaDe(m, l)
    campo.options = propia ? [...propia] : [...l.fabrica]
  }
}

/** La lista de Gestión para esa lista (o la que tenía antes de partirse), o null si no la cambiaron. */
export function listaDe(mapa, l) {
  for (const k of [l.clave, l.antes]) {
    if (k && Array.isArray(mapa?.[k]) && mapa[k].length) return mapa[k]
  }
  return null
}

/** Las opciones de un select más lo que ya tiene escogido (una orden vieja con algo que ya no se ofrece). */
export const opcionesConActual = (opciones, actual) =>
  actual && !(opciones ?? []).includes(actual) ? [...(opciones ?? []), actual] : (opciones ?? [])
