# Auditoría ERP del sistema Decasa (2026-12-21)

Pedido del usuario: "convertir este sistema en un ERP profesional: qué le falta a cada
módulo, qué fallos tiene, qué mejoras e integraciones se pueden hacer, más datos, más
gráficas, mejores configuraciones, mejor arquitectura… basado en los ERP profesionales".

**Cómo se hizo.** Lectura del código actual (rama tomada de `main` el 2026-12-21, v1.3.0),
de `docs/PROYECTO.md`, `MEMORY.md` y de las revisiones anteriores
(`analisis-sistema-2026-12-05.md`, `seguridad/revision-backend-2026-12-10.md`), con conteos
mecánicos sobre el código (no a ojo). Se compara contra cómo resuelven lo mismo los ERP
de referencia: **Odoo, SAP Business One, Microsoft Dynamics 365 Business Central y
NetSuite**, y en Colombia **Siigo y Alegra**. No se tocó producción ni se cambió código.

**Lo que no cubre.** No se midió nada contra la base real ni se abrieron las pantallas con
datos. Las cifras de velocidad vienen de análisis anteriores. Todo lo que toca plata
(comisiones, descuentos, IVA, pagos, numeración) aparece como **recomendación para
decidir**, no como un error: en este proyecto casi siempre es una decisión del negocio.

---

## Avance (se actualiza a medida que se hace)

| Fecha | Qué | Estado |
|---|---|---|
| 2026-12-21 | CI en GitHub: pruebas + build en cada subida (`.github/workflows/ci.yml`) | En `develop` (subido por el usuario con el permiso `workflow`) |
| 2026-12-21 | Tiempo real solo desde el dominio de la app (`REVERB_ALLOWED_ORIGINS`) | En `develop` |
| 2026-12-21 | Respaldo diario cifrado con AES-256 (`RESPALDO_CLAVE`) | En `develop`; falta poner la clave en Render |
| 2026-12-21 | Quitar la librería `xlsx` (todo con exceljs) | En `develop` |
| 2026-12-21 | Bitácora de auditoría general (Gestión → Auditoría) | En `develop`; trae migración (solo crea tabla) |
| 2026-12-21 | Kardex: libro único del stock con saldo, documento y quién; revisión cada noche; pestaña en Inventario (§3.1, pasos 1, 3 y 4) | En `develop`; trae migración (crea tabla y anota el saldo de hoy) |
| 2026-12-21 | Arreglo en la bitácora y el kardex: no perder lo pendiente si a mitad de la transacción se limpian las memorias o se deshace otra sub-transacción | En `develop` |
| 2026-12-22 | Estados de la orden en una sola tabla (`EstadosOrden`) con vigilante en el modelo: en las pruebas frena, en producción avisa en el log (§3.5, órdenes) | En `develop`; sin migración |
| 2026-12-22 | Estados del taller (`EstadosProduccion`) y de los surtidos (`EstadosSurtido`, `EstadosSurtidoTienda`) con el mismo vigilante (§3.5) | En `develop`; sin migración |
| 2026-12-22 | Arreglo: la tela de una pieza para la Reserva no se descontaba al entrar a la Reserva (hallado al armar `EstadosProduccion`) | En `develop`; sin migración |
| 2026-12-22 | Permisos en una tabla: `App\Support\Permisos` (acciones con su regla, registradas como Gates, `$u->puede()`, `auth.puede()` en la app); 39 sitios pasados, sin cambiar quién puede qué (§3.2) | En `develop`; sin migración |
| 2026-12-22 | Motor de precios en el servidor: `MotorDePrecios` + `POST /precios/cotizar`, la misma cuenta de Nueva orden en un solo sitio, y testigo en Nueva orden que anota `[precio-testigo]` si no cuadra (§4.1) | En `develop`; sin migración |
| 2026-12-22 | Inicio con números por permisos: el negocio y las metas (Reportes), lo de quien vende, taller y despacho; cada número con la cuenta de su módulo (§4.16) | En `develop`; sin migración |
| 2026-12-22 | **Fase 2, paso 1.** Existencias de materias primas: los materiales que se marquen llevan existencias con costo promedio y libro de movimientos; Compras las sube; Producción aparta la receta al mandar a fabricar y la descuenta al terminar (interruptor); entradas, salidas y conteos a mano (§4.6, §4.9) | En `develop`; **migración** `2026_12_22_000001_existencias_de_materiales` (solo agrega) |
| 2026-12-22 | **Fase 2, paso 2.** Ciclo de compras: solicitud (la lista de siempre) → orden de compra con aprobación sobre un tope → recepción parcial o total que entra a existencias con costo → factura del proveedor emparejada con la OC y lo recibido (avisa si no cuadra) → la cuenta por pagar de Finanzas (una sola); historial de precios por material y evaluación de proveedores (§4.8) | En `develop`; **migración** `2026_12_23_000001_ciclo_de_compras` (solo agrega) |
| 2026-12-22 | **Fase 2, paso 3.** Orden de producción (OP-N = cada pieza del taller) con hoja imprimible; al terminar se confirma lo que de verdad se gastó (eso es lo que se descuenta); costo real contra el estimado con aviso si pasa del 10 % (editable) e informe en Costos → Costo real | En `develop`; **migración** `2026_12_24_000001_orden_de_produccion_y_costo_real` (solo agrega) |
| 2026-12-22 | **Fase 2, paso 4.** Reabastecimiento sugerido: "Sugerido para comprar" en Compras (bajo el mínimo o no alcanza, según el gasto del mes) que pasa a una OC; "Qué fabricar" para la Reserva en Producción; surtido sugerido por tienda desde la Reserva en Surtir. Nada se mueve solo | En `develop`; sin migración |
| 2026-12-22 | **Fase 2, paso 5.** Capacidad del taller en piezas por semana por paso (ritmo real de 4 semanas, ajustable en Gestión → Ajustes); Nueva orden pide confirmar si se promete antes de lo que alcanza el taller y la orden lo anota | En `develop`; usa la misma migración del paso 3 (`ordenes.fecha_taller_sugerida`) |
| — | Mudanza a Virginia, separar procesos, Redis, Sentry, cerrar Aiven | Lo hace el usuario en los paneles (Render, Aiven) |

---

## 0. Resumen para el dueño

**Veredicto.** El sistema ya es un ERP vertical en lo funcional: cubre venta, taller,
inventario, despacho, posventa, comisiones, nómina, finanzas, facturación electrónica e IA,
y tiene reglas de negocio muy finas que un ERP de caja no trae (pool por tienda con el 50 %,
venta por juego, tela por definir, prefabricados, garantías con reactivación…). **Lo que lo
separa de un ERP profesional no son pantallas que falten, sino cinco cimientos:**

1. **Un libro de inventario único (kardex) con costo.** Hoy el stock se cambia desde
   16 archivos distintos (96 sitios que suman o restan) y solo 50 de esos cambios dejan
   rastro en `inventario_movimientos`. El inventario se valora a precio de venta, no a costo.
   Las materias primas (madera, herrajes, espuma) no tienen existencias.
2. **Contabilidad.** No hay plan de cuentas ni asientos: Finanzas arma el estado de
   resultados sumando fuentes, y los recibos se digitan a mano en Alegra. Un ERP genera el
   asiento contable de cada documento solo.
3. **Compras de verdad.** "Compras" es una lista de mandados (cantidad como texto libre).
   Falta la cadena orden de compra → recepción → factura del proveedor → cuenta por pagar
   → pago, conectada al inventario de materiales y a Producción.
4. **Permisos y auditoría como plataforma.** 25 columnas `acceso_*` sueltas en `usuarios`,
   155 comparaciones `rol === '…'` en el servidor y 36 en la app. No hay una bitácora
   general de "quién cambió qué, antes y después". Cada módulo tiene su historial parcial.
5. **Arquitectura que aguante crecer.** Controladores de 5.000 a 7.000 líneas
   (`ComisionController` tiene 165 métodos), cero `FormRequest`, cero `Policy`, cero `Enum`,
   estados como texto libre y 10 migraciones que corrigen órdenes puntuales. Todo un solo
   contenedor con base a ~200 ms por consulta.

**Las 10 cosas que más valor dan, en orden** (detalle en la §6, hoja de ruta):

| # | Qué | Por qué primero |
|---|-----|-----------------|
| 1 | Terminar la mudanza a Virginia y separar web / cola / tiempo real | Todo el sistema va varias veces más rápido sin tocar código |
| 2 | Respaldo cifrado fuera del correo + restauración probada + CI con pruebas | Hoy un respaldo con cédulas y teléfonos viaja en un .zip sin clave por correo |
| 3 | Servicio único de inventario con kardex obligatorio | Es la base de costo, compras, MRP y contabilidad |
| 4 | Bitácora de auditoría general | Lo pide cualquier contador o revisor; cierra discusiones de "¿quién cambió esto?" |
| 5 | Permisos en tabla (rol ↔ permiso ↔ persona) + Policies | Quita las 191 comparaciones de rol y deja vender el sistema a otras empresas |
| 6 | Inicio con indicadores por rol | Hoy el Inicio es solo una lista de accesos; un ERP abre con "cómo vamos" |
| 7 | Recibos de caja y facturas a Alegra automáticos | Quita la digitación manual del contador |
| 8 | Compras con orden de compra e inventario de materiales | Cierra el costo real de fabricación (hoy estimado) |
| 9 | Producción con orden de producción y consumo real de materiales | Pasa de "tablero del taller" a MRP |
| 10 | Analítica: tablero de dirección, embudo, rotación, márgenes | Más datos y gráficas con números en los que se puede confiar (por el 3 y el 4) |

---

## 1. Contra qué se compara: cómo trabaja un ERP profesional

Lo que tienen en común Odoo, SAP B1, Business Central y NetSuite, y que sirve de vara:

| Principio | Qué significa | Cómo está Decasa |
|---|---|---|
| **Flujo de documentos** | Cotización → pedido → orden de producción → remisión/entrega → factura → recaudo. Cada documento nace del anterior, con número, estado y vínculo. | Muy bien en venta → entrega; débil en compras y producción (no hay OC ni OP como documento) |
| **Un libro por cosa** | Inventario = kardex (cada entrada/salida con costo); plata = libro contable. El saldo se deriva del libro, nunca se edita. | El stock es un número que se suma y resta; el libro es parcial |
| **Costeo** | Cada unidad tiene costo (promedio ponderado o estándar); el margen real sale solo. | Costo estimado por fichas; inventario valorado a precio de venta |
| **Contabilidad integrada** | Cada documento genera su asiento (venta, recaudo, compra, nómina, ajuste). | No existe; Finanzas es una vista de gestión, no contabilidad |
| **Permisos por rol y por registro** | Grupos con permisos (leer/crear/editar/aprobar/borrar) por objeto + reglas por registro (solo mi tienda). | Reglas finas existen (`Orden::laPuede*`), pero los permisos están regados en columnas y comparaciones de texto |
| **Auditoría** | Toda modificación de un documento queda con usuario, fecha, antes/después. Documentos contabilizados no se borran: se anulan con contra-documento. | Parcial: historial de orden, bitácora de caja, de permisos y de finanzas |
| **Aprobaciones configurables** | Flujos de aprobación por monto, descuento, tipo de documento. | Existe uno, fijo: `SolicitudCambio` (vendedor pide, supervisor aprueba) |
| **Configuración sin código** | Secuencias, impuestos, listas de precios, unidades, almacenes, plantillas, campos extra. | Muy avanzado en lo propio (Gestión → Ajustes, reglas de comisión con fecha); faltan listas de precios, impuestos, unidades, secuencias editables |
| **Multi-empresa / multi-almacén** | Varias empresas o sedes con contabilidad e inventario separados. | Multi-tienda sí; multi-empresa no |
| **API e integraciones** | API documentada, webhooks salientes, conectores. | API interna sin documentar; integraciones uno a uno |
| **Reportes y BI** | Tableros por rol, reportes pivote, exportar, programar envío. | Buenos reportes puntuales; 6 pantallas con gráficas; sin tablero de dirección ni pivote |

---

## 2. Lo que ya está a nivel profesional (no tocar sin motivo)

- **Reglas de negocio expresas y probadas.** 173 clases de prueba (~1.580 pruebas, todas
  pasan según la revisión del 5-dic), muchas escritas a partir de casos reales.
- **Dinero bien guardado:** todas las columnas de plata son `decimal`, ninguna `float`.
  159 transacciones en el servidor; consecutivos con bloqueo.
- **Fechas del negocio en hora de Bogotá** con una sola puerta (`RangoFechas`,
  `utils/fechas.js`).
- **Seguridad corregida:** de la revisión del 10-dic, los canales de tiempo real ya son
  privados (14 eventos con `PrivateChannel`, ninguno público), cambiar estados exige
  supervisor, editar productos exige `edita_catalogo`, "ver no es tocar" en órdenes. Esa
  revisión quedó desactualizada en esos puntos: conviene marcarla.
- **Servicios como "puerta única"** donde más duele: `EntregaService`, `MovimientoTraslado`,
  `ConsumoTelas`, `NumeracionOrdenes`, `CambiosDePlata`, `NotificacionService`.
- **Reglas de comisión con vigencia por fecha y simulador** (`ReglasComision`): esto es
  más avanzado que el módulo de comisiones de Odoo o Business Central.
- **Costo del empleador por conceptos con vigencia** (`CostoEmpleador`): mismo patrón.
- **Facturación electrónica** con Alegra, a prueba de dobles (`EmitirFactura` busca la marca
  antes de crear).
- **Documentación y memoria del proyecto** muy por encima del promedio.
- **PWA, push, tiempo real, modo oscuro, celular primero**: lo que un ERP de escritorio no tiene.

---

## 3. Hallazgos transversales (arquitectura, datos, plataforma)

### 3.1 Inventario sin libro único — **crítico para todo lo demás**

- **Qué se encontró.** 96 llamadas a `increment/decrement('cantidad…')` en 16 archivos
  (`OrdenController`, `InventarioController`, `EntregaService`, `DevolucionController`,
  `GarantiaService`, `PrefabricadoController`, `ReservaController`, `SurtidoController`,
  `VarianteController`, `CambioDeProducto`, `AgregarItemsALaOrden`…) y solo 50 lugares que
  escriben `InventarioMovimiento`. Además hay tres niveles de stock (producto, variante,
  tela × medida) que se cuadran con `StockVariantes::cuadrar`.
- **Riesgo.** No se puede responder con certeza "¿por qué esta tienda tiene 3 y no 4?"; el
  descuadre se descubre por conteo. El análisis de "Descuadres" existe porque el libro no
  manda.
- **Cómo lo hace un ERP.** Un solo servicio (`stock.move` en Odoo, `Item Ledger Entry` en
  Business Central): toda entrada, salida, reserva, traslado y ajuste es una fila con
  producto, variante, almacén, cantidad, **costo**, documento de origen y usuario. El saldo
  se recalcula del libro (o se guarda y se reconcilia cada noche).
- **Qué hacer.**
  1. Crear `Services/Inventario/Kardex` con `entrada / salida / apartar / soltar /
     trasladar / ajustar`, que **siempre** escribe el movimiento (con `documento_tipo`,
     `documento_id`, `costo_unitario`, variante, tela, medida) y actualiza los saldos.
  2. Pasar los 96 sitios a ese servicio, módulo por módulo, con prueba diferencial
     (el saldo final debe dar igual antes y después).
  3. Tarea nocturna de reconciliación: saldo guardado = suma del libro; avisa si no.
  4. Kardex visible por producto (entradas, salidas, saldo, documento) y "conteo
     cíclico" (contar unas referencias por semana en vez de todo el inventario).

### 3.2 Permisos regados

- 25 columnas `acceso_*` + `edita_catalogo`, `asigna_fechas`, `facturacion`, `es_super_admin`…
  en `usuarios`; 155 comparaciones `rol === / !== '…'` en el servidor y 36 en la app. Ya
  hubo un incidente de raíz por esto (la "falla abierta" de roles distintos de `vendedor`,
  corregida). Cada permiso nuevo es una migración y un cambio en varios archivos.
- **Cómo lo hace un ERP:** tabla de permisos (`ordenes.ver`, `ordenes.editar`,
  `ordenes.aprobar_descuento`, `pagos.corregir`…), roles que los agrupan, excepciones por
  persona y **reglas por registro** (mi tienda, lo mío). El código pregunta
  `$usuario->can('pagos.corregir', $orden)`.
- **Qué hacer:** tablas `permisos`, `rol_permiso`, `usuario_permiso` (agregar/quitar) +
  `Gate`/`Policy` por modelo que envuelven las reglas que ya existen (`Orden::laPuede*`,
  `QuienMueveStock`, `RangoDeUsuarios`). Migrar las columnas a filas sin borrarlas (regla 7
  de `AGENT.md`). En la app, `useAuthStore().puede('pagos.corregir')`. Esto es además la
  condición para que el sistema sirva a otras empresas (pedido del usuario, 2026-11-19).

### 3.3 Sin bitácora de auditoría general

- Hay historiales sueltos: de la orden, de caja (`caja_bitacora`), de permisos
  (`permisos_bitacora`), de finanzas, de anexos. No hay un registro común con valores
  antes/después de cada cambio de precio, cliente, producto, pago, regla o usuario.
- **Qué hacer:** tabla `auditoria` (modelo, id, acción, usuario, fecha, IP, `antes` JSON,
  `despues` JSON) llenada por un *trait* `Auditable` en los modelos que importan (Orden,
  OrdenItem, Pago, Producto, precios de variante, Cliente, Usuario, reglas, configuración).
  Pantalla "Historial" en cada ficha y una búsqueda general para el super admin.
  Retención y exportación para el contador.

### 3.4 Correcciones de datos por migración

- 10 migraciones arreglan órdenes puntuales (`orden_4423_es_de_octubre`,
  `devolucion_1275_no_salio_de_la_caja`, `deshacer_pago_octubre_r1132…`). Funciona, pero
  cada corrección necesita un programador y un despliegue.
- **Cómo lo hace un ERP:** documentos de ajuste dentro del sistema (nota crédito, ajuste de
  inventario, reversión de pago) con motivo, aprobación y auditoría. Ya se empezó bien con
  "Cambiar la fecha de una venta" y "Agregar lo que se olvidó".
- **Qué hacer:** seguir ese camino: "Reversar pago", "Mover pago a otra orden" (hoy no
  existe y por eso se usó Devolver plata en la #1275), "Ajuste de inventario con motivo",
  "Reabrir mes de bonificación con aprobación".

### 3.5 Estados sin máquina de estados

- `ordenes.estado` es texto; las transiciones permitidas están repartidas en
  `updateEstado`, `EntregaService`, devoluciones, garantías. Hay constantes útiles
  (`ESTADOS_NO_COMERCIALES`, `ESTADOS_FUERA_DE_REPORTES`…) pero no una tabla de "de qué
  estado se puede pasar a cuál y quién".
- **Qué hacer:** `enum EstadoOrden` (PHP 8.1+) con `puedePasarA()` y una sola función
  `Orden::cambiarEstado($nuevo, $motivo)` que valide, audite y dispare el evento. Lo mismo
  para producción, surtidos, rutas, garantías, cotizaciones.

### 3.6 Controladores gigantes, sin capa de validación ni de permisos

| Archivo | Líneas | Nota |
|---|---|---|
| `ComisionController` | 7.110 | 165 métodos: cálculo, libro del pool, Listas, Excel, pagos |
| `OrdenController` | 5.453 | 49 métodos |
| `DespachoController` | 2.540 | |
| `ProduccionController` | 1.893 | |
| `StatsController` | 1.817 | |
| `NuevaOrdenView.vue` | 7.736 | |
| `OrdenDetalleView.vue` | 5.433 | |
| `InventarioView.vue` | 5.251 | |

- 0 `FormRequest` (297 validaciones dentro de los métodos), 0 `Policy`, 0 `Enum`.
- 59 `Schema::hasColumn/hasTable` en código de la aplicación (17 en controladores): el código
  pregunta en cada petición si una columna existe porque las pruebas montan esquemas a mano.
- **Qué hacer, sin reescribir en bloque (regla 8):**
  - Cada vez que se toque un método grande, sacarlo a una **Acción** (`App\Acciones\Ordenes\
    CrearOrden`, `RegistrarPago`, `PagarBonificaciones`…) y su validación a un `FormRequest`.
  - Partir `ComisionController` por responsabilidad: `CalculoDelPool`, `ListasDePago`,
    `ExcelBonificaciones`, `PagosDeBonificacion` (ya existe `ReglasComision`, seguir así).
    Siempre con prueba diferencial byte a byte (ya está el arnés en `scripts/perf`).
  - Pasar las pruebas a migraciones reales (`RefreshDatabase`) y retirar los
    `Schema::hasColumn` de la aplicación uno por uno.
  - En la app, partir las vistas de +3.000 líneas en componentes por paso/pestaña y mover la
    lógica a *composables* (`useNuevaOrden`, `useCarrito`, `usePagoAnticipo`).

### 3.7 Efectos secundarios llamados a mano

- Cambiar una orden obliga a acordarse de `recalcularTotal()`, `sincronizarValorOrden`,
  `BonificacionCobradaDeMas`, avisos, taller… y varios bugs reales vinieron de un camino que
  olvidó uno (MEMORY: comisiones que no se movían de mes, reserva que no se soltaba).
- **Qué hacer:** eventos de dominio (`OrdenCambioDeValor`, `PagoRegistrado`,
  `ItemQuitado`, `OrdenCancelada`) con *listeners* (comisiones, inventario, avisos,
  facturación). El que cambia la orden solo emite el evento.

### 3.8 Plataforma e infraestructura

| Punto | Hoy | Profesional |
|---|---|---|
| Latencia a la base | ~200 ms por consulta (Oregón ↔ Nueva York); Listas de bonificaciones 227 consultas ≈ 48 s | Servidor y base en la misma región (mudanza a Virginia, a medias) |
| Procesos | Un contenedor: Apache + cola + Reverb + cron | Web, *worker* y tiempo real separados; cola en Redis |
| Caché | En archivo | Redis (también para sesiones, límites y bloqueos) |
| Respaldo | Diario por correo, .zip **sin cifrar** con cédulas y teléfonos | Respaldo automático del proveedor (Aiven PITR) + copia cifrada en almacenamiento externo + **restauración probada cada mes** |
| Red de la base | Allowlist de Aiven abierta a todo internet | Solo la IP del servidor |
| Errores | Logs en Render; `[front]` en el log | Sentry (o similar) en servidor y app con alertas |
| Monitoreo | `Server-Timing`, log `[lenta]` | APM + *uptime* + alerta si la cola se atrasa |
| CI | No hay (no existe `.github/`) | Pruebas, `pint`, análisis estático y `vite build` en cada push a `develop` |
| Análisis estático | No | Larastan/PHPStan nivel 5 para empezar |
| Sesiones | Token Sanctum de 60 días en `localStorage` | Tokens más cortos con renovación; considerar cookie `httpOnly` |
| Tiempo real | Reverb con `allowed_origins: ['*']` | Solo el dominio de la app |
| Dependencias de la app | `xlsx` 0.18.5 (SheetJS ya no publica en npm; versiones < 0.19.3 tienen avisos de seguridad) | Pasar todo a `exceljs` (ya instalada) |
| Front | Sin TypeScript, sin pruebas, sin lint | ESLint + Vitest en lo que calcula (pesos, descuentos, juegos, Excel de jefes) |

---

## 4. Módulo por módulo

Escala de madurez frente a un ERP profesional: **1** básico · **2** funcional · **3** sólido ·
**4** profesional · **5** referente.

| Módulo | Madurez | Lo que más le falta |
|---|---|---|
| Ventas / Órdenes | 4 | Listas de precios, máquina de estados, partir la vista |
| Cotizaciones / CRM | 2,5 | Embudo de oportunidades, seguimiento, motivo de pérdida |
| Clientes | 2,5 | Ficha 360, segmentos, crédito, fusión de repetidos |
| Pagos, caja y cartera | 3 | Arqueo y cierre diario, conciliación bancaria, mover saldo a favor |
| Facturación electrónica | 3 | Notas crédito desde el sistema, recibos automáticos, documento soporte |
| Inventario | 2,5 | Kardex único, costo, conteo cíclico, reabastecimiento |
| Surtidos / traslados / Reserva | 3,5 | Sugerencia de surtido por rotación |
| Compras / proveedores | 1 | Todo el ciclo de compra |
| Producción (taller) | 3 | Orden de producción, consumo real, capacidad |
| Costos | 3,5 | Costo real vs estimado, actualizar costos con compras |
| Despacho / logística | 3,5 | Optimización de rutas, prueba de entrega con mapa, seguimiento al cliente |
| Garantías / posventa | 3,5 | Indicadores de calidad por producto y proveedor |
| Bonificaciones | 4,5 | Velocidad (Listas), partir el controlador |
| Nómina / RRHH | 3 | Nómina electrónica DIAN, hoja de vida, vacaciones en calendario |
| Finanzas / contabilidad | 2 | Plan de cuentas, asientos, conciliación, presupuestos vs real |
| Reportes / BI | 2,5 | Tablero de dirección, pivote, reportes programados |
| Gestión / configuración | 4 | Impuestos, secuencias, unidades, campos extra |
| Usuarios / permisos | 2,5 | Permisos en tabla, auditoría, 2FA |
| Redes, Elena, citas | 3,5 | Embudo desde la conversación hasta la venta |
| Notificaciones | 4 | Plantillas, canal WhatsApp/correo al cliente |

### 4.1 Ventas / Órdenes

**Tiene:** ciclo completo cotización → borrador → venta → taller → entrega, consecutivos por
zona y series FV2/R, venta por juego/pieza, variantes, tela por definir, descuentos por
producto y global, promociones por tienda, flete, separados, recoge en tienda, firma remota
con anexo, chat por orden, cambios de plata con aprobación, ventas compartidas.

**Fallos / riesgos:**
- Lógica de precio repartida entre la app (Nueva orden calcula y manda el precio ya
  rebajado) y el servidor. Ya causó el bucle de firma ("la orden cambió"). Un ERP calcula el
  precio **solo en el servidor** y la pantalla lo pide.
- `NuevaOrdenView` (7.736 líneas) y `OrdenDetalleView` (5.433) concentran demasiado: cada
  cambio arriesga otra cosa.
- Estados sin transiciones declaradas (§3.5).

**Mejoras (como en un ERP):**
- **Motor de precios en el servidor** (`POST /precios/cotizar` con productos, variantes,
  tienda, promociones, descuentos, medio de pago) que devuelva línea por línea; Nueva orden,
  cotización, Editar orden y Elena lo usan. **No cambia ninguna regla**: es la misma cuenta en
  un solo sitio.
- **Listas de precios** (por tienda, por canal, mayorista, temporada) con vigencia, en vez de
  cambiar el precio del producto.
- **Política de descuentos configurable:** tope por rol y por producto; por encima pide
  aprobación (hoy hay una sola regla fija). *Decisión de plata: preguntar.*
- **Reservar stock con vencimiento** en cotizaciones aceptadas.

**Datos y gráficas:** ticket promedio, conversión cotización → venta, ventas por canal /
tienda / categoría / vendedor por semana, mezcla de medios de pago, tiempo promesa vs
entrega real, % órdenes con descuento y cuánto, órdenes por estado (embudo).

### 4.2 Cotizaciones y CRM

**Tiene:** cotizaciones con vigencia, aviso por vencer, conversión en Nueva orden; Clientes
de redes (Elena guarda nombre, celular e interés); citas y visitas.

**Le falta:**
- **Embudo de oportunidades** (prospecto → contactado → cotizado → negociación → ganado /
  perdido) que junte Redes, citas, visitas y cotizaciones de una persona.
- **Motivo de pérdida** obligatorio al vencer o perder una cotización (precio, tiempo, se fue
  a la competencia…): es el dato que más ayuda a vender.
- **Seguimientos programados** ("llamar el jueves") con aviso al vendedor.
- Origen del cliente (Instagram, WhatsApp, referido, pasó por la tienda) en la venta, para
  medir qué canal vende.

**Gráficas:** embudo con conversión por etapa, tasa de cierre por vendedor, motivos de
pérdida, tiempo medio de cierre, ventas por origen.

### 4.3 Clientes

**Le falta:** ficha 360 (compras, saldos, garantías, conversaciones de Redes, citas, firmas),
**fusionar repetidos** (hoy solo se avisa al crear), segmentos (RFM: qué tan reciente, qué tan
seguido, cuánto compra), consentimiento de datos (Ley 1581 de habeas data: guardar cuándo y
cómo autorizó), cupo de crédito para clientes empresa, retenciones del cliente en la ficha.

**Gráficas:** clientes nuevos vs recurrentes, valor de vida del cliente, recompra a 12 meses.

### 4.4 Pagos, caja y cartera

**Tiene:** pagos con varios medios, descuento condicionado, reembolsos como pago negativo,
caja por tienda con bitácora y anulación, cartera por antigüedad con gráficas, saldos a favor.

**Fallos abiertos (de `MEMORY.md`, siguen sin decidir):**
- El efectivo cobrado por el conductor al entregar no entra a ninguna caja.
- Marcar a alguien independiente saca de la caja de su tienda todo su efectivo viejo (se mira
  quién es independiente hoy, no cuando cobró).
- El saldo de caja se suma en cada consulta con los pagos de ese momento: cambiar un pago viejo
  mueve el saldo de días cerrados.
- No hay "pasar el saldo a favor a otra orden".

**Cómo lo hace un ERP:** **sesión de caja** (apertura con base, movimientos, arqueo con conteo
de billetes, diferencia, cierre firmado). Una vez cerrada, lo de ese día no se mueve: una
corrección entra como movimiento del día en que se hace. **Caja del conductor** que se
liquida al volver. **Conciliación bancaria**: importar el extracto (CSV de Davivienda /
Bancolombia) y emparejar transferencias y datáfono (Bold) con los pagos.

**Qué hacer:** cierre diario de caja con arqueo; caja del conductor; "Aplicar saldo a favor a
otra orden" (dos movimientos enlazados); conciliación bancaria semiautomática.
*Las tres primeras tocan plata: decidirlas con el dueño.*

**Gráficas:** recaudo diario por medio, cartera por antigüedad (ya está), días promedio de
cobro, diferencias de arqueo por tienda.

### 4.5 Facturación electrónica (Alegra)

**Tiene:** emisión a prueba de dobles, numeraciones con aviso de vencimiento, producto de
Alegra por mueble, bodega y centro de costo por tienda, factura el día de la entrega.

**Le falta:**
- **Recibos de caja automáticos** en Alegra (hoy el contador digita cada abono como anticipo).
  Es la integración que más horas ahorra.
- **Notas crédito desde el sistema** (devoluciones, cambios por menor valor, reembolsos).
- **Documento soporte** para compras a quien no factura (carpinteros, transporte): obligación
  DIAN; encaja con Compras (§4.8).
- Conciliación "vendido vs facturado" por mes (ya hay "Diferencias"; llevarla a un reporte).

### 4.6 Inventario

**Tiene:** stock por tienda, variantes (tela, medida), combinación tela × medida, apartados,
mínimos, valor en pesos (a precio de venta), descuadres, Excel, promociones.

**Fallos:** sin libro único (§3.1); el valor es a precio de venta, no a costo; no hay costo
por unidad; materias primas sin existencias (madera, herrajes, espuma, pegantes); `cantidad`
de compras como texto.

**Cómo lo hace un ERP:** kardex con costo promedio, ubicaciones dentro de la bodega, conteo
cíclico, reglas de reabastecimiento (mínimo/máximo, punto de pedido con demanda), unidades de
medida con conversión (compro rollo de 50 m, gasto por metro), trazabilidad por lote o serie
cuando aplica.

**Qué hacer:** kardex (§3.1); **costo unitario** en cada entrada (de compra o de producción) y
valor del inventario a costo y a venta lado a lado; inventario de materias primas con unidad
de compra y unidad de uso; sugerencia de reabastecimiento por rotación; ABC (qué 20 % de
referencias mueve el 80 % de la plata).

**Gráficas:** rotación y días de inventario por categoría, referencias sin movimiento (90/180
días), valor a costo por tienda, quiebres de stock (ventas perdidas por no tener), ABC.

### 4.7 Surtidos, traslados y Reserva de Fábrica

Sólido: programados, cancelables, apartan variante, recepción por persona. **Mejora:** surtido
sugerido (qué mandar a cada tienda según lo que vende y su mínimo), traslado en tránsito con
fecha de llegada, y que cada uno escriba en el kardex con su documento.

### 4.8 Compras y proveedores — el hueco más grande

**Tiene:** libreta de proveedores y una lista de cosas por comprar (`compras`: ítem de texto,
cantidad de texto, precio, foto de factura). Finanzas lleva cuentas por pagar a proveedores
aparte.

**Cómo lo hace un ERP (ciclo de compra):**
1. **Solicitud de compra** (la pide el taller o Producción; puede salir sola del MRP o del
   mínimo).
2. **Orden de compra** al proveedor con productos/materiales del catálogo, cantidades,
   precio pactado, fecha de entrega, aprobación por monto.
3. **Recepción** (total o parcial) que **entra al inventario con costo**.
4. **Factura del proveedor** emparejada con la OC y la recepción (*three-way match*): si el
   precio o la cantidad no cuadran, avisa.
5. **Cuenta por pagar** con vencimiento → **pago** → asiento.
6. Evaluación del proveedor: cumplimiento de fechas, calidad (garantías por material),
   variación de precios.

**Qué hacer:** construir ese ciclo usando `materiales` (de Costos) y `productos` comprados
(importados) como catálogo; unir las cuentas por pagar de Finanzas a la factura del proveedor;
documento soporte DIAN; historial de precio por material que **actualice el costo de las
fichas** (hoy el precio de un material se escribe a mano).

**Gráficas:** compras por proveedor y categoría, variación de precio de los 20 materiales más
usados, cumplimiento de entrega por proveedor, cuentas por pagar por vencer.

### 4.9 Producción (taller)

**Tiene:** piezas por ítem de orden, pasos configurables con categorías, quién hizo cada paso,
calificación (apagable), carga de trabajo, plantillas de pasos y días por mueble, prefabricados,
retorno al taller, hoja de trabajo para nómina.

**Le falta para ser MRP:**
- **Orden de producción** como documento: qué se fabrica, con qué receta (ficha técnica),
  para qué orden o para stock, fechas, responsable.
- **Consumo real de materiales** contra la receta (hoy solo telas se descuentan): madera,
  espuma, herrajes. Así nace el **costo real** y la variación contra el estimado.
- **Capacidad:** horas disponibles por oficio/semana vs horas que pide la carga → fecha
  prometida realista (ya hay una semilla en "Nueva orden dice para cuándo alcanza el taller").
- **Planificación (MRP):** de las órdenes abiertas + mínimos sale qué fabricar y qué
  materiales comprar, con fechas.
- Control de calidad al terminar (lista de chequeo por categoría) y registro de reprocesos.

**Gráficas:** tiempo de ciclo por categoría y paso, cuello de botella (paso con más espera),
cumplimiento de fecha, reprocesos por paso y trabajador, costo real vs estimado por mueble.

### 4.10 Costos y cotizador IA

Muy bien encaminado (fichas por versión, copia con %, mano de obra por trabajo, IA arma la
receta y el código calcula). **Falta:** cerrar el círculo con Compras (precio de material que
se actualiza con la última compra o el promedio) y con Producción (costo real); historial del
costo de cada ficha; márgenes por producto con alerta cuando el costo sube y el precio de
venta no; indirectos de fabricación reales (hoy un % en 0).

### 4.11 Despacho y entregas

**Tiene:** rutas, conductores, entregas por producto, cobro al entregar con varios medios,
acta, fotos/videos, flete por viaje, devoluciones en el camión.

**Mejoras:** orden de paradas optimizado (Google Maps / Routes API), ubicación del conductor y
hora real de cada parada, **aviso automático al cliente** ("tu pedido sale hoy entre 2 y 4",
"llegamos en 20 min") por WhatsApp, firma con geolocalización, liquidación de la caja del
conductor (§4.4), costo de cada ruta (combustible, ayudante) para la rentabilidad.

**Gráficas:** entregas a tiempo (OTIF: completas y a tiempo), entregas por conductor/día,
devoluciones en el camión por motivo, costo de entrega por orden.

### 4.12 Garantías y posventa

Proceso completo y bien pensado. **Falta el dato:** tasa de garantía por producto, categoría,
proveedor de material y paso del taller; costo de garantías como % de la venta; tiempo de
resolución; encuesta de satisfacción (NPS) después de entregar.

### 4.13 Bonificaciones (comisiones)

Es el módulo más maduro y el más frágil por tamaño. **Fallos abiertos conocidos:** corregir o
quitar un pago de un mes ya pagado que deja la orden bajo el 50 % no descuenta lo cobrado de
más; independientes en "mes ya pagado no se reabre" sin cubrir; velocidad de Listas (~48 s
estimados con la latencia actual).
**Mejoras técnicas (sin cambiar ninguna regla):** guardar el resultado de cada mes ya cerrado
(no cambia) y recalcular solo lo abierto; partir el controlador (§3.6); vista para que cada
vendedor vea **su propio** avance en tiempo real (meta de la tienda, lo que le falta, lo que
cobraría), que es lo que más motiva en los ERP con comisiones.

### 4.14 Nómina y RRHH

**Tiene:** ciclos por frecuencia, horas extra con vigencia, préstamos, adelantos, vacaciones,
prestaciones y liquidación, costo del empleador, hoja de trabajo del taller.

**Le falta:**
- **Nómina electrónica (documento soporte de nómina ante la DIAN)**: si la empresa deduce la
  nómina en renta, la tiene que transmitir cada mes. Alegra la ofrece; integrarla. *Confirmar
  con el contador.*
- PILA (planilla de seguridad social): exportar el archivo plano.
- Hoja de vida del trabajador (contrato, fechas, documentos, EPS/AFP/ARL, dotación, llamados
  de atención), vencimiento de contratos a término fijo con aviso.
- Asistencia (entrada/salida desde el celular) para alimentar horas extra y faltas.
- Calendario de vacaciones del equipo.

### 4.15 Finanzas y contabilidad

**Tiene:** P&G devengado, flujo de caja, gastos fijos y variables, cierre de mes con foto,
presupuesto por categoría, proyección, punto de equilibrio, rentabilidad por tienda y canal.

**Lo que lo separa de un ERP:** no hay **contabilidad de doble partida**. Hay dos caminos:
- **A (recomendado): Alegra es la contabilidad**, el sistema es la operación. Se integra para
  que cada venta, recibo, compra, nómina y ajuste viaje como documento a Alegra y genere su
  asiento allá. Menos trabajo y es lo que el contador ya usa.
- **B: contabilidad propia** (plan de cuentas PUC, asientos automáticos por documento,
  libro mayor, balance). Solo si se quiere vender el sistema como ERP completo a otras
  empresas. Es un proyecto grande.

**Mejoras de Finanzas en cualquier camino:** presupuesto vs real por mes con desviación,
flujo de caja con bancos reales (de la conciliación), indicadores con semáforo en el Inicio de
la dirección, margen bruto **real** cuando existan costo de inventario y de producción.

### 4.16 Reportes, estadísticas y BI

**Tiene:** Reportes (ventas, cartera, atrasos, pendientes, desglose por tipo, productos
especiales), estadísticas por vendedor y conductor, métricas de Redes, gráficas en 6
pantallas, muchos Excel bien hechos.

**Le falta:**
- **Inicio con indicadores por rol.** Hoy `DashboardView` es solo accesos. Propuesta:
  - *Dirección:* ventas del día/mes vs meta, recaudo, cartera vencida, caja de hoy, órdenes
    atrasadas, carga del taller, entregas de hoy, margen.
  - *Vendedor:* mi avance a la meta de la tienda, mis cotizaciones por vencer, mis cobros
    pendientes, mis entregas de la semana.
  - *Taller:* piezas atrasadas, lo que entra hoy, cuello de botella.
  - *Despacho:* lo listo para entregar, rutas de hoy, devoluciones pendientes.
- **Reporte pivote** (escoger filas, columnas y medida) sobre ventas, inventario y taller.
- **Reportes programados** por correo/WhatsApp (el resumen del día 1 ya existe: extenderlo).
- **Base de lectura para BI:** una réplica o vistas (`v_ventas`, `v_inventario`, `v_taller`)
  para conectar Metabase o Looker Studio sin cargar la base de producción.
- **Definición única de cada indicador** (qué es "vendido", "cobrado", "atrasado"): ya se
  hizo para varios (`Orden::estaAtrasada`, `ESTADOS_FUERA_DE_REPORTES`); escribir el
  diccionario en un documento y usarlo en todo reporte nuevo.

### 4.17 Gestión y configuración

Muy avanzado en lo propio (módulos, roles, tiendas, documentos con versiones, horarios,
calendario del negocio, listas de fabricación, ajustes). **Falta lo que todo ERP trae:**
impuestos configurables (IVA por producto, retenciones), **secuencias editables** (prefijos y
consecutivos por tienda desde la pantalla), unidades de medida, **campos personalizados** por
módulo (agregar "Referencia del cliente" sin migración), plantillas de correo/WhatsApp, y
datos de la empresa para multi-empresa.

### 4.18 Usuarios, roles y permisos

Ver §3.2 y §3.3. Además: **verificación en dos pasos** para supervisores y super admin,
cierre de sesión por inactividad en equipos de tienda, lista de sesiones abiertas con
"cerrar", política de contraseñas.

### 4.19 Redes, Elena y citas

Buena base (tarjetas, tomar/terminar, archivar, métricas, clientes de redes, contrato con los
agentes). **Falta:** unir la conversación con la venta (de qué chat salió cada orden y cuánto
vendió cada canal), tiempo de primera respuesta humana, y que la orden avise sola al cliente
por WhatsApp en cada estado (los agentes ya consultan el pedido).

### 4.20 Notificaciones

Avanzado (grupos apagables, urgentes, resumen diario, push que vence). **Falta:** canal
correo/WhatsApp hacia el **cliente** con plantillas editables; preferencias de horario
("no molestar de 9 p. m. a 7 a. m."); escalamiento (si nadie lo atiende en X horas, sube al
supervisor).

---

## 5. Integraciones recomendadas

| Integración | Para qué | Prioridad |
|---|---|---|
| **Alegra (contabilidad, recibos, notas crédito, documento soporte, nómina electrónica)** | Quitar digitación manual y cumplir DIAN | Alta |
| **Extractos bancarios** (CSV Davivienda / Bancolombia) y **Bold** (datáfono) | Conciliar transferencias y pagos con tarjeta | Alta |
| **Pasarela de pago** (Wompi / Bold links / PSE) | Enlace de pago en la cotización y en la firma remota; el pago entra solo | Media-alta |
| **Addi** | Saber cuándo Addi aprueba y desembolsa | Media |
| **WhatsApp Business (plantillas)** | Avisos de estado al cliente desde el sistema | Media-alta |
| **Google Maps Routes** | Orden de paradas y tiempos de llegada | Media |
| **Sentry** | Errores de servidor y app con alertas | Alta (barato) |
| **Metabase / Looker Studio** sobre vistas de lectura | BI sin programar cada reporte | Media |
| **API pública documentada (OpenAPI) + webhooks salientes** | Que otros sistemas (o un e-commerce) se conecten | Media (necesaria para vender a otras empresas) |
| **Tienda en línea** (Shopify / WooCommerce o propia sobre el catálogo público) | Venta directa con inventario real | Baja-media |

---

## 6. Hoja de ruta por fases

Cada fase deja el sistema funcionando; nada se reescribe en bloque. Lo marcado 💰 toca plata y
necesita decisión del dueño antes de programar.

### Fase 0 — Estabilizar y proteger (2–4 semanas)
1. Terminar la mudanza a Virginia; cerrar la allowlist de Aiven.
2. Separar procesos: web, *worker* de cola, Reverb; Redis para cola y caché.
3. Respaldo: activar el respaldo del proveedor, copia cifrada en almacenamiento externo,
   **probar una restauración** y dejar de mandar la base sin cifrar por correo.
4. CI en GitHub Actions: suite de pruebas, `pint --test`, `vite build`.
5. Sentry en servidor y app.
6. Reverb solo con el dominio de la app; tokens más cortos.
7. Cambiar `xlsx` por `exceljs`; `composer audit` y `npm audit` en CI.

### Fase 1 — Cimientos del núcleo (1–3 meses)
1. **Kardex único** (§3.1), módulo por módulo con prueba diferencial.
2. **Bitácora de auditoría** (§3.3).
3. **Máquina de estados** de orden, producción y surtidos (§3.5).
4. **Permisos en tabla + Policies** (§3.2), conviviendo con las columnas actuales.
5. **Motor de precios en el servidor** (§4.1), sin cambiar reglas.
6. Inicio con indicadores por rol (§4.16).

### Fase 2 — Cadena de suministro y producción (2–4 meses)
1. Inventario de materias primas con unidades de compra/uso.
2. Ciclo de compras completo con recepción a inventario y costo (§4.8).
3. Orden de producción + consumo real + costo real vs estimado (§4.9, §4.10).
4. Reabastecimiento sugerido (mínimos, rotación) y surtido sugerido.
5. Capacidad del taller para la fecha prometida.

### Fase 3 — Plata y cumplimiento (2–3 meses)
1. 💰 Sesión de caja con arqueo; caja del conductor; aplicar saldo a favor a otra orden.
2. Conciliación bancaria.
3. Integración contable con Alegra (recibos, notas crédito, documento soporte, compras).
4. Nómina electrónica y PILA.
5. 💰 Política de descuentos por rol con aprobación.

### Fase 4 — Datos e inteligencia (continuo)
1. Embudo comercial y motivo de pérdida.
2. Tablero de dirección, pivote, reportes programados, vistas para BI.
3. Indicadores de calidad (garantías), logística (OTIF), taller (cuello de botella), inventario
   (rotación, ABC, sin movimiento).
4. Elena: atribución de ventas por canal; avisos de estado al cliente.

### Fase 5 — Producto para otras empresas (si se decide)
1. Multi-empresa (empresa_id en las tablas, datos de la empresa, numeraciones por empresa).
2. Quitar palabras de muebles fijas en pantalla (`specsConfig`, textos), plantillas por
   industria.
3. Campos personalizados, API pública con OpenAPI, webhooks.
4. Contabilidad propia (camino B de §4.15) solo si el mercado lo pide.

---

## 7. Mejoras de arquitectura concretas (cómo se ve el código "profesional")

```
app/
├── Acciones/            Un caso de uso por clase: CrearOrden, RegistrarPago, PagarBonificaciones…
├── Dominio/
│   ├── Ordenes/         Orden, OrdenItem, EstadoOrden (enum), MotorDePrecios
│   ├── Inventario/      Kardex, Movimiento, CostoPromedio
│   ├── Compras/         OrdenDeCompra, Recepcion, FacturaProveedor
│   ├── Produccion/      OrdenDeProduccion, Consumo
│   └── Bonificaciones/  CalculoDelPool, ListasDePago, ReglasComision
├── Eventos/ + Listeners/ OrdenCambioDeValor → comisiones, inventario, avisos, facturación
├── Http/
│   ├── Controllers/     Delgados: validan (FormRequest), autorizan (Policy), llaman la Acción
│   ├── Requests/
│   └── Resources/       Forma de cada respuesta (solo los campos que pinta la pantalla)
├── Policies/
└── Support/             Lo de hoy
```

Reglas para llegar ahí sin romper nada:
- **Regla del boy scout:** el método que se toca sale a una Acción con su `FormRequest`; el
  resto se queda donde está.
- **Prueba diferencial** (`scripts/perf`, `GUARDAR=dir`) antes de mover cualquier cuenta de
  plata o de stock: la respuesta debe dar idéntica byte a byte.
- **API Resources** para que cada pantalla reciba solo lo que pinta (la cola de Despacho manda
  ~4,5 KB por orden).
- Pruebas con las migraciones reales en vez de esquemas a mano.

---

## 8. Preguntas para el dueño (decisiones que este análisis no puede tomar)

1. ¿La contabilidad oficial se queda en Alegra (camino A) o el sistema debe tener la suya
   (camino B)?
2. ¿Se quiere vender el sistema a otras empresas? Cambia el orden de la Fase 5 y de los
   permisos.
3. Caja: ¿cierre diario con arqueo obligatorio? ¿el efectivo del conductor entra a qué caja?
   ¿qué pasa con el efectivo viejo de quien se vuelve independiente?
4. Inventario: ¿con qué costo se valoran los muebles fabricados (estimado de la ficha o real
   del taller)? ¿y los importados (última compra o promedio)?
5. ¿Qué materias primas vale la pena controlar en existencias (todas o solo las caras:
   madera, espuma, tela)?
6. Descuentos: ¿tope por rol y aprobación por encima?
7. Nómina electrónica y PILA: ¿hoy las hace el contador por fuera? ¿se integran?
8. ¿Quién debe ver el tablero de dirección y con qué indicadores?

---

## 9. Lo que NO se recomienda

- **Reescribir el sistema** o cambiar de lenguaje/framework: Laravel + Vue es una base
  correcta; el valor está en las reglas de negocio ya probadas.
- **Cambiar un ERP comercial por este** (Odoo, SAP B1): perdería venta por juego, pool por
  tienda, prefabricados, firma remota, Elena… Lo correcto es copiar sus **cimientos** (libro,
  documentos, permisos, auditoría) y conservar lo propio.
- **Arreglar reglas de plata "porque parecen raras"** sin el dueño (regla 3 de `AGENT.md`).
- Hacer todo a la vez: cada fase se sube por separado a `develop`, se prueba y luego a `main`.

---

## Anexo — Cifras del código usadas en este informe (2026-12-21)

| Medida | Valor |
|---|---|
| Commits desde mayo 2026 | 1.339 |
| Controladores / modelos / servicios / support | 90 / 104 / 80 / 38 |
| Rutas en `routes/api.php` | 632 |
| Migraciones / tablas | 348 / 138 |
| Clases de prueba (servidor) / pruebas en la app | 173 / 0 |
| Vistas / componentes Vue | 53 / 164 (~97.600 líneas) |
| `FormRequest` / `Policy` / `Enum` | 0 / 0 / 0 |
| Validaciones dentro de controladores | 297 |
| `DB::transaction` | 159 |
| `Schema::hasColumn/hasTable` en `app/` | 59 |
| Comparaciones `rol === '…'` servidor / app | 155 / 36 |
| Columnas `acceso_*` | 25 |
| Sitios que suman/restan stock / que escriben el kardex | 96 / 50 |
| Migraciones que corrigen órdenes puntuales | 10 |
| Pantallas con gráficas | 6 |
| Columnas de plata en `float` | 0 |
