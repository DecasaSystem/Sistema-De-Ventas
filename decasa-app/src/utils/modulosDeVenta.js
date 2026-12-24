/**
 * Los módulos que se le dan a un trabajador: una sola lista para crear y para
 * editar, sea cual sea su rol (usuario, 2026-12-18). Antes cada pantalla
 * escondía unos según el rol, y a un Operario solo se le podían dar algunos.
 *
 * Cualquiera puede venir con el rol, con su configuración: la lista es la misma
 * de App\Support\ModulosDeVenta en el servidor. Solo "Cambia las reglas" se da
 * siempre persona por persona.
 */
export const MODULOS_DE_VENTA = [
  { campo: 'acceso_nueva_orden',     nombre: 'Nueva orden',     ayuda: 'Crear órdenes de venta.' },
  { campo: 'acceso_ordenes',         nombre: 'Órdenes',         ayuda: 'Ver la lista de órdenes y seguirlas.' },
  { campo: 'acceso_clientes',        nombre: 'Clientes',        ayuda: 'El módulo de clientes. Quien vende o cotiza igual escoge y crea el cliente ahí mismo.' },
  { campo: 'acceso_cotizaciones',    nombre: 'Cotizaciones',    ayuda: 'Hacer y mandar cotizaciones.' },
  { campo: 'acceso_caja',            nombre: 'Caja',            ayuda: 'La plata de la tienda (o su caja propia).' },
  { campo: 'acceso_consultas_costo', nombre: 'Consultar costo', ayuda: 'Pedir el precio de algo personalizado.' },
  { campo: 'acceso_estadisticas',    nombre: 'Estadísticas',    ayuda: 'Sus ventas y metas.' },
]

/** Los del día a día que también puede traer un rol (ModulosDeVenta::DEL_DIA). */
export const MODULOS_DEL_DIA = [
  { campo: 'acceso_produccion',  nombre: 'Producción',       ayuda: 'Ver el tablero del taller y en qué va cada pieza. Solo mirar.' },
  { campo: 'recarga_telas',      nombre: 'Telas: recargar',  ayuda: 'Sumar metros cuando llega tela.' },
  { campo: 'acceso_telas',       nombre: 'Telas: descontar', ayuda: 'Restar los metros que se usan en producción.' },
  { campo: 'acceso_inventario',  nombre: 'Inventario',       ayuda: 'Ver los productos y el stock de las tiendas, y aceptar los traslados y surtidos que le mandan.' },
  { campo: 'acceso_reserva',     nombre: 'Reserva',          ayuda: 'Ver y mover el inventario de la fábrica.' },
  { campo: 'acceso_surtir',      nombre: 'Surtir',           ayuda: 'Mandar mercancía de la fábrica a las tiendas.' },
  { campo: 'acceso_traslado',    nombre: 'Traslado',         ayuda: 'Mover mercancía de una tienda a otra (la recibe otra persona).' },
  { campo: 'acceso_compras',     nombre: 'Compras',          ayuda: 'Pedir lo que haga falta y marcarlo comprado.' },
  { campo: 'acceso_proveedores', nombre: 'Proveedores',      ayuda: 'Crear y editar. Ver la lista ya es de todos.' },
  { campo: 'acceso_encargos',    nombre: 'Encargos',         ayuda: 'Ver quién responde por qué herramienta. Solo mirar.' },
]

/**
 * La lista completa de la ficha, por grupos. Cada módulo se da solo, sin
 * depender de otro; lo de adentro (`dentro`) es configuración de ese módulo y
 * sale al prenderlo. `vaEn` es un permiso que se pregunta debajo del
 * primero de esos módulos que esté prendido; sin ninguno no se pregunta. `nota(ctx)` avisa lo que cambia según quién es la
 * persona, y `si(ctx)` dice a quién le aplica.
 * ctx = { arquetipo, sinTienda, editando, paraRol }.
 */
const conExtras = (lista, extras) => lista.map(m => ({ ...m, ...(extras[m.campo] ?? {}) }))
const noEsSupervisor = (c) => c.arquetipo !== 'supervisor'

export const GRUPOS_DE_MODULOS = [
  {
    titulo: 'Ventas',
    modulos: [
      ...conExtras(MODULOS_DE_VENTA, {
        acceso_nueva_orden: {
          dentro: [{ campo: 'puede_fv2_sin_iva', nombre: 'FV2 sin restar el IVA', ayuda: 'Al crear una FV2 le sale "No se resta el IVA": su bonificación sale sobre el valor completo.' }],
        },
        acceso_ordenes: {
          nota: (c) => (c.arquetipo === 'vendedor' || c.arquetipo === 'supervisor') ? ''
            : 'Con precios, pagos y datos del cliente. Solo para mirar: no cobra ni edita las que no vendió.',
          dentro: [{
            campo: 've_todas_ordenes', nombre: 'Ve todas las órdenes', si: (c) => c.arquetipo === 'vendedor',
            ayuda: 'Las de otras tiendas, solo para mirar: cobra y edita las suyas y las de su tienda.',
          }, {
            campo: 'ordenes_solo_suyas', nombre: 'Solo las suyas', si: (c) => !['vendedor', 'supervisor'].includes(c.arquetipo),
            ayuda: 'Las que vendió o le compartieron, las que entrega o visita y las que trabajó en el taller. Sin esto las ve todas.',
          }],
        },
        acceso_caja: {
          nota: (c) => c.sinTienda && !c.paraRol ? 'No tiene tienda: la caja le sale en $0 y no deja registrar movimientos.' : '',
        },
      }),
      { campo: 'acceso_entregas', nombre: 'Entrega directa', ayuda: 'Entregar sin conductor una orden: pide foto, comprobante y acta.',
        nota: (c) => c.arquetipo === 'supervisor' ? '' : c.sinTienda && !c.paraRol ? 'No tiene tienda: no va a poder entregar ninguna.' : 'Solo las que vendió en su tienda.' },
      { campo: 'acceso_redes', nombre: 'Redes', ayuda: 'Las conversaciones de WhatsApp e Instagram. Incluye Métricas para el supervisor.' },
    ],
  },
  {
    titulo: 'Fábrica e inventario',
    modulos: [
      ...conExtras(MODULOS_DEL_DIA, {
        acceso_produccion: {
          dentro: [{ campo: 'gestiona_produccion', nombre: 'También la maneja', ayuda: 'Arranca procesos, arma los pasos y cambia el estado de una pieza.' }],
        },
        acceso_inventario: {
          dentro: [
            { campo: 'edita_catalogo', nombre: 'Puede editar los productos', ayuda: 'Cambia precio, nombre, fotos y datos. Es lo que se vende en todas las tiendas y lo que se le dice al cliente.' },
            { campo: 'crea_productos', nombre: 'Puede crear productos nuevos', ayuda: 'Desde Inventario, y también desde Nueva orden si vende.' },
          ],
        },
        acceso_reserva: {
          dentro: [{ campo: 'edita_reserva', nombre: 'Puede editar los productos de la Reserva', ayuda: 'Cambia precio, nombre, fotos y datos desde la Reserva. Son los mismos productos de Inventario: el cambio se ve en todas partes.' }],
        },
        acceso_encargos: {
          dentro: [{ campo: 'revisa_encargos', nombre: 'Hace las revisiones', ayuda: 'Entrega herramientas, marca lo dañado o perdido y qué se descuenta. A esta persona le llega el aviso del día.' }],
        },
      }),
      // Va dentro de Reserva; a quien solo tiene Producción (también ve
      // Prefabricados) se le pregunta debajo de Producción.
      { campo: 'edita_prefabricados', vaEn: ['acceso_reserva', 'acceso_produccion'], nombre: 'Puede editar los Prefabricados', ayuda: 'Crea, cambia y elimina los que todavía no se venden. Sin esto solo los ve y mueve cantidades.' },
      { campo: 'asigna_fechas', nombre: 'Asignar fechas de entrega', ayuda: 'Pone o corrige la fecha de cada producto de una orden que puede ver.' },
    ],
  },
  {
    titulo: 'Delicados',
    ayuda: 'Plata y datos de la empresa. Dalos solo a quien de verdad los necesite.',
    modulos: [
      { campo: 'acceso_despacho', nombre: 'Despacho', ayuda: 'Asignar conductores, armar rutas y ver el historial de entregas.' },
      { campo: 'facturacion', nombre: 'Facturación electrónica', ayuda: 'Factura en Alegra lo entregado y cambia los ajustes del módulo.' },
      { campo: 'acceso_costos', nombre: 'Costos', ayuda: 'Lo que cuesta fabricar: recetas, materiales y tarifas.' },
      {
        campo: 'acceso_comisiones', nombre: 'Bonificaciones', ayuda: 'Ver las bonificaciones de todos los vendedores.',
        nota: (c) => noEsSupervisor(c) ? '' : 'También paga, pone metas y registra anticipos.',
        dentro: [{
          campo: 'paga_comisiones', nombre: 'También las paga', si: noEsSupervisor,
          ayuda: 'Marca pagos (también los suyos, si tiene), registra abonos y anticipos, y cambia metas y equipos. Sin esto, solo mira.',
        }, {
          campo: 'acceso_reglas_comision', nombre: 'Cambia las reglas', si: (c) => c.editando && !noEsSupervisor(c),
          ayuda: 'Porcentajes, día de pago y demás. Solo lo da o lo quita quien ya lo tiene.',
        }],
      },
      { campo: 'acceso_nomina', nombre: 'Nómina', ayuda: 'Sueldos, pagos, préstamos y prestaciones de todos los trabajadores.' },
      { campo: 'acceso_reportes', nombre: 'Reportes', si: noEsSupervisor, ayuda: 'Ventas, tiendas, vendedores, cartera y conductores de toda la empresa.' },
      { campo: 'acceso_finanzas', nombre: 'Finanzas', ayuda: 'Cuánto gana o pierde la empresa. También registra gastos, cierra meses y cambia los ajustes.' },
    ],
  },
]

/** Todos los campos de la lista, también los de adentro. */
export const CAMPOS_DE_MODULOS = GRUPOS_DE_MODULOS.flatMap(g =>
  g.modulos.flatMap(m => [m.campo, ...(m.dentro ?? []).map(d => d.campo)]))

/** Todo lo que puede traer un rol (ModulosDeVenta::TODOS). */
export const CAMPOS_DEL_ROL = CAMPOS_DE_MODULOS.filter(c => c !== 'acceso_reglas_comision')

/** Cómo se llama cada uno, para escribirlos en una línea. */
export const NOMBRE_DE_CAMPO = Object.fromEntries(GRUPOS_DE_MODULOS.flatMap(g =>
  g.modulos.flatMap(m => [[m.campo, m.nombre], ...(m.dentro ?? []).map(d => [d.campo, `${m.nombre}: ${d.nombre.toLowerCase()}`])])))

/**
 * Lo que se manda al servidor: cada interruptor como está, menos lo que no
 * aplica (lo que no es de su rol, lo de adentro de un módulo apagado, y todo si la
 * persona no usa el programa).
 */
export function modulosParaGuardar(form, ctx) {
  const out = {}
  for (const m of GRUPOS_DE_MODULOS.flatMap(g => g.modulos)) {
    out[m.campo] = !form.no_usa_programa && !!form[m.campo] && (m.si?.(ctx) ?? true)
    for (const d of m.dentro ?? []) {
      out[d.campo] = out[m.campo] && !!form[d.campo] && (d.si?.(ctx) ?? true)
    }
  }
  return out
}

/**
 * Los que trae un rol cuando no se le han escogido (igual que
 * ModulosDeVenta::DEL_ARQUETIPO). Vendedor sin Caja: va aparte.
 */
const DEL_ARQUETIPO = {
  vendedor: [
    'acceso_nueva_orden', 'acceso_ordenes', 'acceso_clientes', 'acceso_cotizaciones', 'acceso_consultas_costo', 'acceso_estadisticas',
    'acceso_inventario', 'crea_productos',
    'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores',
  ],
  taller: ['acceso_inventario'],
  supervisor: [
    ...MODULOS_DE_VENTA.map(m => m.campo),
    'acceso_surtir', 'acceso_traslado', 'acceso_reserva', 'acceso_compras', 'acceso_proveedores',
    'acceso_inventario', 'asigna_fechas', 'edita_catalogo', 'crea_productos', 'edita_reserva', 'edita_prefabricados',
  ],
}

/** Los módulos que trae un rol (lista de campos). */
export const modulosDelRol = (rol) =>
  Array.isArray(rol?.modulos_venta) ? rol.modulos_venta : (DEL_ARQUETIPO[rol?.arquetipo] ?? [])

/**
 * Con qué queda alguien con ese rol: campo => bool. `ajustes` es lo que a esa
 * persona se le agregó o quitó encima (usuarios.modulos_ajustados).
 */
export const modulosDeArranque = (rol, ajustes = {}) => {
  const del = modulosDelRol(rol)
  return Object.fromEntries(CAMPOS_DEL_ROL.map(c => [c, c in ajustes ? !!ajustes[c] : del.includes(c)]))
}
