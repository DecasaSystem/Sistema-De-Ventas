# Sistema de Ventas Decasa — Documentación completa

Análisis del repositorio módulo por módulo y carpeta por carpeta (2026-10-07).
Reglas para agentes: [`../AGENT.md`](../AGENT.md). Contexto y decisiones:
[`../MEMORY.md`](../MEMORY.md).

**Índice**
1. [El negocio](#1-el-negocio)
2. [Arquitectura](#2-arquitectura)
3. [Estructura del repositorio](#3-estructura-del-repositorio)
4. [Backend `decasa-api`](#4-backend-decasa-api)
5. [Frontend `decasa-app`](#5-frontend-decasa-app)
6. [Módulos funcionales](#6-módulos-funcionales)
7. [Usuarios, roles y permisos](#7-usuarios-roles-y-permisos)
8. [Tiempo real, notificaciones y tareas programadas](#8-tiempo-real-notificaciones-y-tareas-programadas)
9. [Base de datos](#9-base-de-datos)
10. [Pruebas](#10-pruebas)
11. [Despliegue e infraestructura](#11-despliegue-e-infraestructura)
12. [Documentos existentes](#12-documentos-existentes)

---

## 1. El negocio

**Decasa** fabrica y vende muebles (salas, camas, comedores, escritorios…) y
hace **restauraciones** (retapizar o arreglar el mueble del cliente).

**Tiendas** (tabla `tiendas`):

| Tienda | Ciudad | Notas |
|---|---|---|
| Decasa Norte | Armenia | `es_fabrica = true` (junto al taller) |
| Decasa Vía El Edén | Armenia | |
| Decasa Vía Jardines | Armenia | |
| Decasa Unicentro Pereira | Pereira | comisión **trimestral** |
| Decasa Circunvalar | Pereira | comisión **trimestral** |
| Bodega Fábrica | Armenia | Reserva de Fábrica (stock terminado) |
| Tienda Virtual | — | ventas digitales |
| Independientes | — | `es_independientes = true`: "sede" de los vendedores independientes; no es punto de venta |

**Personas:** vendedores (asesores) de tienda, vendedores **independientes**
(venden por su cuenta, caja propia, comisión fija), supervisores, conductores,
gente del taller (ebanista, tapicero, costurera, lacador, despachador…), y
trabajadores de fábrica que **no usan el programa** (solo aparecen en Nómina).

**Ciclo de vida de una venta:**

```
cotización ─convertir─▶ borrador ─completar─▶ pendiente_anticipo ─▶ en_produccion ─▶ listo_entrega ─▶ en_camino ─▶ entregado
     (COT-N)           (sin número)          (gasta consecutivo)      (taller)          (producción lista)  (ruta)
                                    pendiente_cotizacion (esperando precio del taller, sin número)
                         cancelado · devuelto (volvió en el camión, espera decisión)
```

---

## 2. Arquitectura

```
 Celular / PC (PWA)                     Vercel                         Render (Docker)                    Aiven
 ┌──────────────────┐  /api/*   ┌──────────────────┐  rewrite  ┌──────────────────────────────┐   ┌─────────┐
 │ decasa-app (Vue) │──────────▶│ estáticos + SPA  │──────────▶│ Apache + Laravel (decasa-api) │──▶│  MySQL  │
 │ Pinia, Echo, SW  │◀── ws ────┼──────────────────┼───────────│ Reverb :8080 (proxy /app)     │   └─────────┘
 └──────────────────┘   push    └──────────────────┘           │ queue:work · schedule:run     │
                                                               └──────┬────────────┬──────────┘
                                                                Cloudinary     OpenAI · Gmail SMTP · Web Push (VAPID)
```

- **Autenticación:** tokens de Sanctum (Bearer, guardados en `localStorage`).
  Login con contraseña o Google (`GOOGLE_CLIENT_ID`). Varias personas pueden
  turnarse una misma sesión ("perfiles alternos", hasta 4).
- **Archivos:** fotos a Cloudinary (`/upload/foto`), PDFs generados al vuelo con DomPDF.
- **Videos cortos** (2026-12-02): en bocetos (Nueva orden, Editar orden) y garantías (reportar y
  visita) se puede adjuntar un video de máx. 30 s. `components/common/AgregarVideo.vue` lo recorta
  como en WhatsApp, el celular lo comprime a 720p (`utils/subirVideo.js`, librería Mediabunny, se
  baja solo al usarla) y lo sube **directo a Cloudinary** con la firma de `POST /upload/firma-video`
  (no pasa por Render). La firma lleva el tramo y una transformación de entrada (720p, MP4/H.264,
  `VideosCloudinary::transformacion`): si el celular no puede comprimir, sube el original y recorta
  Cloudinary. El enlace va en las mismas listas de fotos; `<img>` muestra un cuadro del video
  (`miniatura`, `cloudinaryOpt`), el visor lo reproduce, y el PDF y la IA reciben ese cuadro
  (`VideosCloudinary::comoFoto`). Carpetas con video: `VideosCloudinary::CARPETAS`.
  Desde el 2026-12-03 también en entregas (foto de cada producto y comprobante de cada pago),
  comprobantes (anticipo, Registrar pago, egreso de Caja) y el producto fuera de catálogo de
  Nueva orden. La entrega recibe el video como enlace (`videos_producto[id][]`, `videos_pago[]`,
  `videos_pago_por_pago[i][]`) y solo acepta los de nuestra cuenta (`VideosCloudinary::esVideoSubido`).
- **Tiempo real:** Laravel Reverb (protocolo Pusher) + `laravel-echo` en la app;
  si no hay Reverb, la app hace polling.
- **Push:** `minishlink/web-push` + service worker `public/sw.js`.
- **IA:** `openai-php/laravel` (`gpt-4o`, `text-embedding-3-small`).

---

## 3. Estructura del repositorio

```
/
├── AGENT.md                 Reglas para agentes (léelo primero)
├── MEMORY.md                Memoria compartida: decisiones, estado, trampas
├── docs/
│   ├── PROYECTO.md          Este documento: cómo funciona cada módulo
│   ├── PLAN.md              El único plan: lo que falta y lo que decide el dueño
│   ├── contrato-agentes.md  Lo que leen y llaman los agentes de chat
│   ├── comisiones-como-funciona.md  Comisiones explicadas para el negocio
│   └── flujo-de-ramas-git.md
├── explicacion_modulo_comisiones.txt   explicación de comisiones para negocio
├── render.yaml              Servicio de Render (Docker, variables)
├── .vercelignore            Vercel solo sube decasa-app
├── skills-lock.json, .agents/skills/   skills de agentes (vercel, ui-taste, etc.)
├── decasa-api/              Backend Laravel
└── decasa-app/              Frontend Vue
```

---

## 4. Backend `decasa-api`

Laravel 13 / PHP 8.4. Dependencias clave: `laravel/sanctum`, `laravel/reverb`,
`barryvdh/laravel-dompdf`, `maatwebsite/excel` + `phpoffice/phpspreadsheet`,
`minishlink/web-push`, `openai-php/laravel`, `symfony/brevo-mailer`.

| Carpeta | Contenido |
|---|---|
| `app/Http/Controllers/` | 62 controladores (~25.000 líneas). Los grandes: `OrdenController` (4.4k), `ComisionController` (4.2k), `DespachoController` (2k), `StatsController` (1.7k), `ProduccionController` (1.6k), `InventarioController` (1.4k) |
| `app/Http/Middleware/` | `CheckRole` (`role:`), `CheckPermiso` (`permiso:`), `SecurityHeaders`, `MedirPeticion` (cabecera `Server-Timing` + log `[lenta]` > 1,5 s) |
| `app/Models/` | 76 modelos Eloquent (ver §9) |
| `app/Services/` | Lógica de negocio compartida (ver abajo) |
| `app/Services/Costos/` | Motor del cotizador: `BomBuilder`, `CostoCalculator`, `FichaRetriever`, `SanityChecker`, `FewShotProvider` |
| `app/Support/` | Utilidades: `AnexoGarantiaTexto`, `ConvierteImagenesPdf`, `NoEncontrado`, `NombresParecidos` ("¿quisiste decir…?"), `PdfOrdenUnaHoja`, `StockVariantes`, `CachesDePeticion` (limpia los cachés estáticos antes de cada trabajo de la cola y de cada prueba) |
| `scripts/perf/` | Arnés de rendimiento: esquema real en SQLite + datos sintéticos; cuenta consultas por endpoint, detecta N+1 y consultas repetidas, y guarda respuestas para pruebas diferenciales (ver `MEMORY.md §4, rendimiento`) |
| `app/Events/` | 14 eventos de broadcast (OrdenActualizada, ProduccionActualizada, NuevaNotificacion, Surtido*, DespachoAsignado…) |
| `app/Jobs/` | `EnviarPush`, alertas diarias, traslados/surtidos programados |
| `app/Console/Commands/` | Comandos artisan de soporte (ver §8) |
| `app/Mail/` + `resources/views/emails/` | Cotización por correo, anexo para firmar |
| `resources/views/pdf/` | `orden`, `cotizacion`, `acta_entrega`, `orden_entrega`, `hoja_ruta`, `surtido`, `anexo_garantia` |
| `routes/api.php` | ~300 rutas (todas las de la app) |
| `routes/console.php` | Agenda de tareas (scheduler) |
| `routes/channels.php` | Canales de Reverb |
| `database/migrations/` | 262 migraciones (2026-05 → 2026-10) |
| `database/seeders/` | Tiendas, usuarios, productos, inventario, salarios/tarifas |
| `tests/` | 83 Feature + 6 Unit (ver §10) |
| `Dockerfile`, `entrypoint.sh` | Imagen de Render (Apache + OPcache + procesos de fondo) |

### Servicios (`app/Services`)

| Servicio | Responsabilidad |
|---|---|
| `AgentService` | Chat de IA con ~26 tools (ventas, qué fabricar, inventario, producción, garantías, promociones, comisiones, fichas…) y `calcularPrecioItem()` (cotizador determinístico). Permisos en `Asistente/PermisosAsistente`, análisis de fabricación en `Asistente/QueFabricar` |
| `EntregaService` | **Única puerta para entregar**: cierra una entrega (`DespachoItem` + `EntregaLinea`), baja stock por línea, cierra producción, deja la orden en su estado |
| `NumeracionOrdenes` | Corregir números: convertir a/de FV2 o R y correr consecutivos sin dejar huecos |
| `ComisionIndependientes` | Comisión de independientes (5 % fijo, bolsón de restauraciones, abono a almacén) |
| `AnticiposComision` | Libro de anticipos de comisión y su descuento al pagar |
| `CambiosDePlata` | Detecta qué cambios de una orden mueven plata (requieren aprobación) |
| `DescuentoCondicionadoService` | Descuento que se pierde si se paga con tarjeta/Addi/otro |
| `Cartera` | Órdenes que deben plata (misma regla para pantalla y Excel). Cada fila trae su `tipo` (venta, restauración, FV2, con `Orden::sqlTipo`); la pantalla filtra por tipo con gráficas (dona por tipo, antigüedad, por tienda/vendedor) y el Excel recibe `tipo_orden` para sacar lo mismo |
| `ConsumoTelas` | Apartar / descontar / soltar metros de tela según las ventas |
| `MovimientoTraslado` | Mover stock entre tiendas (con tela y apartados) |
| `ReservaDeposito` | Dejar piezas terminadas en la Reserva de Fábrica |
| `RetornoAlTaller` | Devolver una pieza al taller antes de entregarla (a qué paso, qué se rehace) |
| `NominaLiquidador`, `CicloNomina` | Liquidación de nómina calculada del calendario (hora Bogotá) |
| `RevisionEncargos` | Cuándo le toca revista a cada trabajador |
| `RangoFechas` | Filtros de periodo de reportes, en hora del negocio |
| `AvisoFacturacion`, `AvisoProduccion`, `AvisoTraslado` | Avisos a quien debe enterarse de un cambio |
| `NotificacionService`, `PushService` | Crear notificación + broadcast + push |
| `Cloudinary` | Subir firmas (sin archivo) a Cloudinary |

---

### Velocidad (2026-12-23)

Lo caro no es calcular sino ir a la base: cada consulta cuesta ~200 ms (está lejos del servidor). Todo apunta a ir menos veces.

| Pieza | Qué hace |
|---|---|
| `Support/Db/RecuerdaLecturas` + middleware `RecordarLecturas` | En un GET, el mismo SELECT con los mismos valores va una sola vez. Cualquier escritura, transacción o `FOR UPDATE` borra lo recordado; al terminar la petición también. En POST/PATCH, la cola y las tareas está apagado |
| `config/database.php` (`DB_EMULAR_PREPARES`, `DB_PERSISTENTE`) | Un viaje por consulta en vez de dos; reusar la conexión (apagado, ver `PLAN.md` §1) |
| `PersonalAccessToken::findToken` | El token y su dueño en una consulta. No guarda nada entre peticiones: desactivar a alguien lo saca de una |
| `Support/Esquema` | "¿Existe esta columna?" se pregunta una vez por versión de migraciones |
| `GET /inventario/detalle-tarjetas` | Telas y medidas de una página de Inventario o Reserva (antes, hasta 40 peticiones) |
| `GET /redes/conversaciones?conteo=1` | Solo el número del menú |
| App: `utils/memoriaCatalogos.js` | Recuerda 5 min las listas que piden todas las pantallas; guardar algo las borra |
| App: `utils/despuesDeLaPantalla.js` | Los contadores del menú y el push salen después de lo que pide la pantalla |

Para medir: `bash scripts/perf/medir.sh` (`rellenar.php` llena las tablas que `sembrar.php` deja vacías).

## 5. Frontend `decasa-app`

Vue 3.5 + Vite 8 + Pinia 3 + vue-router 5 + Tailwind 4. Chart.js para gráficas,
ExcelJS/xlsx para exportar, `qrcode`, `dompurify`. PWA (manifest + `public/sw.js`).

| Carpeta | Contenido |
|---|---|
| `src/main.js` | Monta la app, registra el service worker, `AppSpinner` global |
| `src/App.vue` | Layout: barra superior, navegación inferior (favoritos por usuario), campana, chat IA |
| `src/router/index.js` | ~50 rutas con guards por permiso (`meta.requiresX`) |
| `src/api/` | Un módulo por recurso (`ordenes.js`, `inventario.js`, `comisiones` vía `stats.js`…). `index.js` = axios con Bearer, barra de carga global, 401 → login |
| `src/stores/` | `auth` (sesión, perfiles alternos, todos los `puedeX`), `notificaciones`, `modulos` (nombres personalizados), `pasos`, `despacho`, `surtidos`, `consultas`, `appearance` (modo oscuro, tamaño de letra) |
| `src/composables/` | `useRealtime` (Echo), `useToast`, `usePushNotifications`, `usePwaInstall`, `useBorradorLocal` (borradores en el aparato), `useFiltrosRecordados`, `useTelas`, `useTiposProceso`, sockets de despacho/surtidos |
| `src/components/` | Por dominio: `ordenes/`, `despacho/`, `produccion/`, `inventario/`, `costos/`, `comisiones/`, `reportes/`, `gestion/`, `encargos/`, `anexo/`, `common/` (BadgeEstado, InputPesos, MoneyDisplay, ComboInput, IconoPicker…) + `AgentChat`, `BocetoCanvas`, `FirmaCanvas`, `DireccionColombia` |
| `src/utils/` | `pesos`, `descuentos`, `juegos` (venta por juego/pieza), `colaPeticiones`, `comprimirImagen`, `cloudinary`, `exportarExcel`, `excelComisiones`, `excelListas`, `excelComoVa`, `whatsapp`, `navegacion` |
| `src/utils/registroErrores.js` | Registro de errores (2026-11-30): errores de JS/Vue, pantallas que no cargan y peticiones fallidas (red, timeout, 5xx, 401/403/429; no 422/404/409) con versión, si está instalada, red y tiempo abierta. Cola en localStorage, se manda en tanda a `POST /api/errores-front` (pública, `ErrorFrontController`), que solo escribe al log: en Render, buscar `[front]` |
| `src/constants/` | `iconos.js`, `specsConfig.js` (especificaciones por categoría de mueble; las listas de sus selects se cambian en Gestión → Ajustes → Listas de fabricación, `configuracion.opciones_fabricacion`) |
| `src/data/` | `colombia.js` (departamentos/ciudades), `telasCatalogo.js` |
| `src/assets/main.css` | Tailwind + overrides de modo oscuro |

### Pantallas (`src/views`)

| Ruta | Vista | Para qué |
|---|---|---|
| `/` | `DashboardView` | Inicio: números de lo que hace cada uno (§6.18) y accesos según permisos |
| `/ordenes`, `/ordenes/:id`, `/ordenes/nueva`, `/ordenes/eliminadas` | `OrdenesView`, `OrdenDetalleView` (4.3k), `NuevaOrdenView` (6.2k), `OrdenesEliminadasView` | Ventas |
| `/cotizaciones`, `/cotizaciones/:id` | `CotizacionesView`, `CotizacionDetalleView` | Cotizaciones |
| `/clientes`, `/clientes/:id` | `ClientesView`, `ClienteDetalleView` | Clientes |
| `/inventario` | `InventarioView` (4.9k) | Stock por tienda, variantes, telas, descuadres |
| `/surtir` | `SurtirView` | Surtidos de fábrica a tiendas y traslados |
| `/reserva` | `ReservaView` | Reserva de Fábrica |
| `/telas`, `/m/:clave` | `TelasView`, `ModuloView` | Inventario de telas en metros y módulos clonados (Espumas…) |
| `/produccion`, `/mis-pasos` | `ProduccionView`, `EbanistaView` | Taller: tablero y "Mis pasos" |
| `/despacho`, `/mis-entregas` | `DespachoView`, `MisEntregasView` | Rutas, conductores, entregas |
| `/caja` | `CajaView` | Caja de tienda / propia |
| `/comisiones` | `ComisionesView` | Metas, pools, pagos, anticipos, reemplazos |
| `/comisiones/reglas` | `ReglasComisionView` | Reglas del cálculo con fecha y simulador (cambiarlas pide `acceso_reglas_comision`) |
| `/nomina` | `NominaView` | Sueldos, pagos, ausencias, préstamos, bonos |
| `/finanzas` | `FinanzasView` | Estado de resultados, gastos fijos y variables, flujo de caja, proyecciones, rentabilidad por tienda |
| `/costos`, `/consultas-costo` | `CostosView`, `ConsultasView`, `ConsultaDetalleView` | Fichas, materiales, tarifas, precisión IA; consultas al ebanista |
| `/reportes`, `/mis-stats`, `/stats/vendedor/:id`, `/mis-stats-conductor` | `ReportesView`, `StatsVendedor*`, `StatsConductorView` | Reportes y estadísticas |
| `/facturacion` | `FacturacionView` | Para vendedores con `facturacion` |
| `/redes`, `/redes/metricas` | `RedesView`, `MetricasRedesView` | Bandeja de WhatsApp |
| `/citas` | `CitasView` | Citas con clientes |
| `/proveedores`, `/compras` | `ProveedoresView`, `ComprasView` | Libreta de proveedores y lista de compras |
| `/encargos`, `/encargos/:id` | `EncargosView`, `EncargoTrabajadorView` | Herramientas a cargo y revistas |
| `/usuarios`, `/usuarios/crear`, `/usuarios/:id` | `Usuarios*` | Trabajadores y permisos |
| `/gestion` | `GestionView` | Módulos, herramientas, catálogos visuales, roles, tiendas |
| `/perfil` | `PerfilView` | Mis datos, avisos, firma, perfiles alternos, seguridad |
| `/catalogo/:seccion`, `/c`, `/c/:slug`, `/firmar/:token` | Públicas (sin sesión) | Catálogo para clientes, catálogos visuales, firma del anexo |

---

### 5b. Buscadores (2026-12-24)
`Buscador.vue` (pantallas) y `QuisisteDecir.vue` (dentro de una hoja) usan `utils/nombresBuscador.js`. Al tocar el
campo se piden **una vez** los nombres de esa lista a `GET /api/buscador/{fuente}` (`ordenes`, `clientes`,
`productos`, `reserva`, `prefabricados`, `produccion`, `usuarios`, `clientes-redes`, `eliminadas`; solo el nombre y a
lo sumo la categoría, máximo 8.000, con el permiso de su pantalla) y quedan 10 minutos en memoria. Con ellos se
recomienda a cada letra sin ir al servidor; la lista de la pantalla se pide solo al dejar de escribir (300 ms), con Enter o
al escoger. Si nada coincide, compara letra por letra (la misma idea de `NombresParecidos`) y ofrece "¿Quizás quisiste
decir?". Las listas que ya están en la pantalla pasan sus nombres con `:nombres` y no piden nada. Medido: escribir
"cliente 331" letra por letra = 1 consulta de la lista. `/productos/sugerencias` y `/ordenes/sugerencias` siguen para las
apps viejas abiertas.

**Buscar con filtros puestos** (usuario, 2026-12-30): Producción, Órdenes, Inventario, Reserva, Clientes, Cotizaciones,
Trabajadores y los historiales de Compras y Despacho recuerdan sus filtros, y la búsqueda miraba solo adentro de ellos. `composables/useBusquedaAmpliada.js` pide primero con los filtros y, si no
hay nada, sin ellos; `AvisoFiltrosBusqueda.vue` dice dónde se está buscando y trae "Buscar en todo" / "Quitar filtros". Las
páginas que siguen y el Excel salen de lo mismo que se ve; en Órdenes se conserva al volver de una orden. En Inventario la
tienda no se quita: en cualquiera salen todos los productos. En el servidor, Clientes, Inventario y Reserva buscan palabra
por palabra y en cualquier orden (`Support/BuscarPorPalabras`), como lo que se recomienda. Compras filtra en el aparato porque
recibe la lista completa (`useListaAmpliada`, mismo archivo). Cotizaciones busca y pagina en el servidor, y su pestaña
Convertidas trae las que ya son orden (`Orden::cotizacionesQueVe`, la misma regla de lo que se recomienda).

**La ficha de la orden** empieza con un resumen a todo el ancho: cliente, precio total, falta por pagar (o a favor; en una
cancelada, lo pagado), barra, Registrar pago, fecha de entrega y los descuentos y el flete. Debajo, productos y datos a la
izquierda; acciones, firma, pagos y lo demás a la derecha, con los papeles, el historial y Eliminar al final.

## 6. Módulos funcionales

### 6.1 Órdenes de venta
`OrdenController`, modelos `Orden`, `OrdenItem`, `OrdenEdicion`, `OrdenMensaje`, `OrdenFijada`.

- **Crear** (`store`, transacción atómica): valida cliente, tienda, canal
  (`fisica, whatsapp, instagram, facebook, pagina, red_social, otro`), ítems
  (de catálogo con variante/opción, personalizados, restauraciones, por juego o
  pieza), anticipo en uno o varios pagos (`efectivo, transferencia, tarjeta, addi, otro`),
  comprobantes (varias fotos), firma, anexo de garantía, descuento comercial y
  condicionado, venta compartida (`covendedor_id`), FV2, venta compartida con otra tienda
  (`tienda_abonada_id`, 50/50 en meta y bonificación desde 2026-11-12, la hace cualquiera; ver MEMORY.md), restauraciones con trabajos separados (lista en Gestión → Ajustes), entrega inmediata por ítem. Reserva stock, crea
  producción para lo que se fabrica, crea comisiones, aparta tela.
  Protegida contra doble envío (`clave_envio`).
- **Numeración:** consecutivo por grupo (`armenia` / `pereira`, tabla
  `orden_secuencias` con `lockForUpdate`). Series especiales: **FV2** (descuento
  especial) y **R** (solo restauración). Cotizaciones: `COT-N`. Corrección desde
  la app (`/numeracion`, `NumeracionOrdenes`). Anular puede "correr" las siguientes.
- **Borradores** (`guardar_borrador`): no reservan stock ni gastan número; se
  completan con `completarBorrador`. También hay borradores locales en el aparato.
- **Editar** (`update`): lo que mueve plata lo pide el vendedor como
  `SolicitudCambio` (con motivo y foto) y lo aprueba un supervisor. Avisa al
  taller (`AvisoProduccion`) y a facturación (`AvisoFacturacion`).
- **Firma, anexo y comprobantes** (`Services/PapelesDeLaOrden`, usuario 2026-12-26): en una orden lista para entregar, en
  camino o entregada, quien no es supervisor no los reemplaza ni los quita solo: va por la misma `SolicitudCambio` y quien
  aprueba ve el de antes y el nuevo. Agregar uno que falta es libre. Cualquier cambio, en cualquier estado, guarda en el
  historial el archivo anterior y el nuevo (`fotos_antes` / `fotos_despues`, `PapelAntesDespues.vue`); los de antes de ese
  día no los tienen ahí. La foto del anexo que se toma al entregar no pisa la que ya había. Pruebas al final de
  `SolicitudCambioTest`.
- **Agregar producto, pedido por el vendedor** (`Services/PedirProductosNuevos`, `PedirProductosModal.vue`): botón al
  final de los ítems en el detalle, **sin límite de días** (también cuando Editar ya venció). Se arma con
  `FormularioProducto` y sale como `SolicitudCambio` con solo `items_nuevos`; se escoge a qué supervisor, con motivo y
  soporte. Quien aprueba ve cada producto completo (tela, tienda, descuento, obsequio, fecha, fotos) y en cuánto queda
  la orden. Al aprobar entra por `OrdenController::update`, como cualquier edición; hasta entonces no se aparta nada.
  En espera, en producción o lista para entregar (sin ruta en curso). Una lista vuelve a "en producción" solo si lo
  nuevo pasa por el taller. En Editar orden, una lista sigue sin aceptar productos: la excepción es la marca interna
  `PedirProductosNuevos::MARCA`, que solo pone quien aprueba. El servidor manda `puede_pedir_productos`. Pruebas al
  final de `AgregarProductoAlEditarTest`.
- **Cambiar la cantidad de un producto que ya está** (`Services/CambiarCantidad`, `CantidadDelItem.vue`): en Editar orden,
  cada producto tiene − y + arriba en su tarjeta, también lo que se fabrica, los diseños y las restauraciones, y el total
  de abajo cambia al momento. El precio y el descuento por unidad no se tocan. La pantalla manda `cantidad` solo si cambió.
  - **Inventario:** se aparta o se suelta solo la diferencia, en el producto, su tela y su combinación tela × medida. Al
    subir se revisa que alcance en la tienda de donde sale (la medida con `StockMedida`) y el cupo de la promoción.
  - **No se baja** de lo entregado, lo que está en garantía ni lo que va en una entrega programada. Si con lo que queda el
    cliente ya tiene todo, la orden se cierra. Un juego completo va de a juegos (la cantidad se guarda en piezas).
  - **Taller sin empezar:** cambia el mismo renglón, y la tela y los materiales apartados lo siguen.
  - **Taller empezado o terminado y suben:** las que faltan entran como **otro renglón** igual, con su propia pieza desde el
    primer paso; una pieza lleva todas sus unidades juntas por los pasos y no puede ir por la mitad en unas y en cero en otras.
  - **Taller empezado y bajan:** se deja, y lo que sobra queda escrito en el chat y les llega a los supervisores (nada se
    mueve solo, como en las cancelaciones). Los prefabricados de más vuelven.
  - El vendedor lo pide como cualquier cambio de plata; si no alcanza el stock se le dice al pedirlo. Pruebas al final de
    `AgregarProductoAlEditarTest` y en `ConsumoTelasTest`.
- **Estados** (`updateEstado`), **cancelar/anular**, **eliminar** (supervisor,
  queda en `ordenes_eliminadas`), **cambiar producto** después de entregado,
  **revertir entrega**, **fechas de entrega** por ítem, **PDF** de una hoja,
  **chat** de la orden, **fijar** órdenes, búsqueda con "¿quisiste decir?".
- **Orden en imagen** (2026-10-15, botón *Imagen* junto a *PDF* en `OrdenDetalleView`):
  para los grupos de comprobantes de WhatsApp, que reciben fotos y no PDFs. Es el mismo
  PDF dibujado en el celular con pdf.js (`utils/pdfAImagen.js`, build *legacy*, se carga
  solo al usarlo), JPEG de 1600 px con el blanco de abajo recortado. Se muestra la vista
  previa con *Compartir* (menú del celular → WhatsApp) y *Descargar*: compartir va en su
  propio botón porque el navegador solo lo abre justo después de un toque. Sin backend.
- **Chat de la orden** (`OrdenMensajeController`, `ChatOrden.vue`): dudas entre vendedores,
  supervisores y Producción; varias fotos por mensaje (`orden_mensajes.imagenes`), cada
  una se sube al elegirla con reintento. Solo se cierra si la orden se cancela (desde
  2026-11-25; antes también al quedar lista para entrega y al entregarse). El autor edita o
  elimina su mensaje (`PATCH`/`DELETE /ordenes/{id}/mensajes/{mensajeId}`): queda marcado con
  fecha y hora y lo de antes en `ediciones`. `clave` por envío evita repetidos al reintentar.
  La lista de Órdenes marca los mensajes sin leer (`GET /mensajes-de-ordenes/sin-leer`).
  A quién se arroba (`destinatarios`): supervisores, quien gestiona Producción, vendedor y
  covendedor, y los vendedores de la tienda de la orden y de la tienda compartida
  (`tienda_abonada_id`), en grupos con "Toda la tienda"; siempre filtrado con
  `puedeParticipar` (también los avisos). La pantalla vuelve a pedir el hilo cada minuto y al
  volver a la app (respaldo del WebSocket); el aviso `orden_mensaje` abre la orden con
  `?chat=<mensaje>` y baja hasta el chat. Las notas automáticas (cancelar, garantías,
  devoluciones, firma…) entran solo por `OrdenMensaje::delSistema` (`es_sistema`): salen en
  vivo, se pintan aparte y no meten a quien hizo la acción en los avisos del hilo.
- **Burbuja de mensajes** (2026-12-24, `BurbujaMensajes.vue`, montada en `App.vue`): el atajo tipo
  Messenger al chat de la orden. A quien le escribieron le sale en cualquier pantalla, con quién y
  qué dijo; con varios chats abre una lista. Dentro va el mismo `ChatOrden` (`flotante`), así que
  todo queda en la orden. Se arrastra y recuerda el lado. "Por contestar" es la marca
  `datos.por_contestar` de sus avisos `orden_mensaje` (`stores/chatsOrdenes.js`, `GET /mensajes-de-ordenes/pendientes`):
  se pone al avisar y se quita al responder (lo anterior de esa orden), con "Marcar leído" (`mensajes/visto` con
  `contestado`) o "Marcar todos" (`POST /mensajes-de-ordenes/visto`, con `hasta`). **Leído no es contestado**: verlo en la
  orden o en la campana no la quita. Los avisos de antes no traen la marca y no salen. Tras contestar ofrece el siguiente chat.
  El canal en vivo lo comparten
  los dos chats por `utils/canalOrden.js`: nunca `Echo.leave('orden.…')` directo.
- **Fecha de entrega en la tarjeta** (usuario, 2026-12-23): en la lista, lo que está en espera o
  atrasado dice cuándo se entrega (`fecha_entrega`, `Orden::fechaEntregaDeLaTarjeta`): la del
  detalle, "Entrega por definir" si falta ponerla y, en las atrasadas, "Era para el…" con la más
  vieja de lo que se quedó debiendo. Un separado no muestra nada (ya lo dice su chip).
  El botón **Fecha de entrega** (antes "Por entregar") ordena por esa misma fecha, "Las más
  próximas" o "Las más lejanas" (`?orden=entrega&sentido=lejanas`, `scopePorFechaDeEntrega`); las
  sin fecha, al final. Muestra lo que está en espera y lo atrasado (`scopeEsperaOAtrasadas`); con un
  estado escogido o una búsqueda, ordena eso.
- **Visibilidad:** `Orden::scopeVisiblesPara` / `laPuedeVer` / `laPuedeCobrar` /
  `laPuedeEditar` (ver `MEMORY.md` §2). Ver no es tocar (2026-12-18): cobrar, editar y cambiar
  estado sin ser supervisor es solo en las suyas o, si es vendedor, las de su tienda
  (`Usuario::tocaCualquierOrden`); quién abre cualquiera, `Usuario::abreCualquierOrden`.
  Con "Solo las suyas" (`ordenes_solo_suyas`, para quien no es vendedor ni supervisor) el módulo Órdenes
  lista con `Orden::enSuModulo`: lo que vendió, le compartieron, entrega, visita o trabajó en el taller.
- **Flete (costo de envío)** (usuario, 2026-12-04): `ordenes.costo_envio`. Se pone en Nueva
  orden (también al cotizar y en borradores; va en el respaldo del aparato y en la cuenta) y
  se corrige en Editar orden (el vendedor lo pide como solicitud; el supervisor lo cambia
  directo, también en una orden entregada). Va **dentro** de `valor_total` (es lo que paga el
  cliente: saldo, cartera, pagos, entregas y el 50 % lo cuentan solos), al final y **sin
  descuentos** (`Orden::recalcularTotal`, `store`, `update`, `CotizacionController::store`).
  **No es venta:** la bonificación (`valorComisionable`, `ComisionIndependientes`), la meta y
  "lo vendido" de Estadísticas y Reportes usan `Orden::valorSinEnvio()` /
  `Orden::sqlValorSinEnvio()`; nunca `valor_total` a secas para eso. Sale en el detalle, el
  resumen, el PDF de orden y de cotización, el mensaje de WhatsApp de la cotización y la página
  de firma del cliente (entra en la huella del anexo como un descuento al revés). Facturación
  no lo reparte en el precio de los muebles: queda fuera de la factura con un aviso
  (`flete_fuera`). Finanzas y el asistente de IA lo siguen contando dentro de lo vendido.
- **Flete por viaje** (usuario, 2026-12-10): el flete de Nueva orden cubre el primer viaje.
  Si la orden sale por partes, desde el segundo viaje en camión Despacho escribe el flete de
  ese viaje al meterlo en la ruta o al asignar el camión (`despacho_items.flete`, prellenado
  con el de la orden: `flete_sugerido` en la cola; se corrige con
  `PATCH /despacho/entregas/{id}/flete` mientras no se entregue). Se le suma a la orden
  (`costo_envio` y `valor_total`) solo al registrar la entrega, y `flete_cobrado` dice cuánto
  quedó: deshacer la entrega lo quita exacto. Mientras tanto el conductor, la hoja de entrega
  y la hoja de ruta ya lo cobran en el saldo. Lo del mostrador o una entrega directa no
  cuenta como viaje. Todo en `AppServicesFleteDeViaje`.

**Estados de la orden: una sola tabla (2026-12-22).** `App\Support\EstadosOrden`:
`NOMBRES` (como en pantalla), `PASOS` (todo lo que el sistema puede hacer, por cualquier
camino: entregas, Despacho, Devoluciones, Garantías, taller, cambio de producto) y `A_MANO`
(lo que se pide desde el detalle con `PATCH /ordenes/{id}/estado`; antes estaba escrita
dentro de `updateEstado` y copiada en `OrdenDetalleView`). `PASOS` salió de anotar cada
cambio real mientras corría toda la suite y de leer lo que las pruebas no cubren (Despacho
pone "en camino"). De `cancelado` no se sale.

- **Vigilante:** `Orden` llama `EstadosOrden::vigilar` antes de guardar. Todo cambio de
  `ordenes.estado` pasa por el modelo (no hay `DB::table('ordenes')` que lo toque): no
  escribirlo de otra forma. Un paso que no está en `PASOS`: en las pruebas revienta
  (`ESTADOS_ORDEN_ESTRICTO=true` en `phpunit.xml`); en producción se guarda igual y queda
  en el log de Render como `[estado-orden]` con la línea del código que lo hizo
  (`config('app.estados_orden_estricto')`, de fábrica `false`). Cuando el log lleve semanas
  sin ese aviso, se pone `ESTADOS_ORDEN_ESTRICTO=true` en Render.
- **Un camino nuevo que cambie el estado** se agrega a `PASOS` con su porqué; si una persona
  lo pide a mano, también a `A_MANO` (`EstadosOrdenTest` exige que `A_MANO` esté dentro de
  `PASOS`). Quién y cuándo lo cambió ya lo guarda la bitácora (`Auditable`).
- El detalle (`GET /ordenes/{id}`) manda `estados_a_mano`; la pantalla lo usa para el menú
  de "Cambiar estado" y deja su copia solo para una respuesta de un servidor viejo.
- **Taller y surtidos, igual (2026-12-22):** `EstadosProduccion` (`produccion.estado`),
  `EstadosSurtido` y `EstadosSurtidoTienda`, con el mismo vigilante (base `TablaDeEstados`,
  un solo interruptor `ESTADOS_ORDEN_ESTRICTO`; en el log salen como `[estado-produccion]`,
  `[estado-surtido]`, `[estado-surtido_tienda]`). Las tablas salieron igual que la de órdenes:
  anotando cada cambio real con toda la suite. `EstadosTallerYSurtidosTest` revisa que tengan los
  mismos estados que los ENUM de la base: un estado nuevo en una migración va también en su tabla.
- **Lo que el vigilante no ve** (consultas `Modelo::where()->update()`, no pasan por el modelo):
  las cancelaciones de piezas en bloque (`CancelacionDeOrden`, Devoluciones, cancelar lo que
  falta en `OrdenController`), todas filtrando que no esté cancelada ni entregada, y
  `Produccion::moverFechaCompromiso` (retrasado → en proceso). Están dentro de la tabla. El
  cierre del surtido (`SurtidoController::recalcularEstadoSurtido`) ya pasa por el modelo.
- **El cambio a mano de una pieza** (`PATCH /produccion/{id}`) deja escoger cualquier estado
  desde cualquiera; no se cerró (es decisión del usuario). Lo que no está en la tabla sale en el log.

**Motor de precios** (2026-12-22, auditoría ERP §4.1). El precio de una venta lo calculaba solo
Nueva orden y mandaba el precio ya rebajado; eso ya causó el bucle de la firma. Ahora la misma
cuenta está en el servidor, en un solo sitio: `App\Services\Precios\MotorDePrecios`, que se pide
con `POST /api/precios/cotizar` (`PrecioController`; quien tiene Nueva orden, Cotizaciones u
Órdenes; solo calcula, no guarda ni aparta).
- **Qué recibe:** la tienda de la venta y cada línea (producto, cantidad, opciones o tela, juego o
  pieza, fabricar, personalizado, restauración, obsequio, esperando precio, tienda de donde sale, el
  precio si no es del catálogo y el descuento del producto en pesos o %), más el descuento al total,
  el 5 % por efectivo, el anticipo con sus medios, si es borrador y el flete.
- **Qué devuelve:** por línea, el precio de lista, la promoción que le toca y cuánto rebaja, el
  descuento, el precio final y `enviar` (cantidad y precio en piezas, `descuento_unitario`,
  `descuento_pct`, `promocion_id`, como los guarda `OrdenController::store`); y los totales.
- **Las reglas son las de la pantalla**, paso por paso (cada una dice de qué función salió):
  precio de la versión (completo, en 0 = el del producto; varias opciones suman), de la tela o del
  producto; pieza suelta con su precio propio o el juego repartido hacia abajo al centavo; la
  promoción de la versión gana a la del producto y entre iguales la que más rebaja; solo las de la
  tienda de la venta, con su alcance (existencia, fabricar, pieza puntual con cupo); el descuento
  del producto va sobre lo que deja la promoción; el descuento al total y el 5 % nunca pasan de la
  base; con anticipo en tarjeta, Addi u "otro" el 5 % no se da (salvo borrador o algo esperando
  precio); el flete va entero al final.
- **Lo ya pactado se respeta:** una línea de un borrador o una cotización guardados (`sin_promo` +
  `precio`) va con su precio y su promoción, sin volver a mirar el catálogo.
- **Testigo:** al abrir el resumen de Nueva orden, la pantalla manda por detrás el carrito y sus
  propias cifras (`utils/testigoPrecios.js`); si no cuadran, el servidor lo anota en el log como
  `[precio-testigo]` con todo el detalle. El vendedor no ve nada distinto. Cuando el log lleve
  semanas limpio, Nueva orden (y después cotizaciones, Editar orden y Elena) pueden pedir el precio
  al motor en vez de calcularlo.
- Pruebas en `MotorDePreciosTest` (cifras sacadas a mano de las funciones de la pantalla). **Si una
  cambia, cambió una regla de plata: preguntar antes.**

### 6.2 Cotizaciones
`CotizacionController`. Propuestas que **no** reservan stock, no crean
producción ni comisión, no gastan consecutivo (usan COT-N), cliente opcional.
Estados propios (`cotizacion_estado`: `abierta, enviada, convertida, perdida`), validez
(`esta_vencida` se calcula), envío por correo, PDF, conversión a orden.
Job diario avisa las que van a vencer y, al día siguiente de vencer, le pide al vendedor decir si se
perdió. **Motivo de pérdida** (embudo, 2026-12-23): al marcarla perdida se escoge uno de la lista de
Gestión → Ajustes (`ordenes.motivo_perdida_lista`, obligatorio; `perdida_at` dice cuándo) y el texto
libre de antes queda como detalle (`motivo_perdida`). Reportes → Tablero los junta.

### 6.3 Clientes
`ClienteController`: CRUD, verificación de duplicados, exportar a Excel,
órdenes del cliente. Borrar solo supervisor. **Cómo nos conoció** (`clientes.origen`, embudo,
2026-12-23): obligatorio al crear un cliente nuevo en Nueva orden y en Clientes (`OrigenCliente.vue`;
el servidor no lo exige, para no frenar una app vieja). La lista sale de Gestión → Ajustes
(`origenes_cliente`, `AjustesSistema::lista`); los clientes de antes quedan sin dato. El que se crea
desde Clientes → Redes trae el origen del canal, y Nueva orden abierta desde "Armar orden" de Redes lo
trae puesto y guarda de qué chat salió la venta (`ordenes.conversacion_wa_id`, solo si el chat existe).

**¿Ya existe?** (2026-12-15): `GET /clientes/verificar-duplicado` → `Services/ClientesRepetidos`
(única regla de qué cuenta como repetido: misma cédula/NIT, teléfono o correo aunque estén
escritos distinto; mismo nombre en cualquier orden; nombre parecido con dos palabras o más).
En Nueva orden avisa mientras se escribe y, al Guardar, `ClienteRepetidoHoja.vue` frena:
"Usar este" o "Es otra persona, crear"; con la misma cédula solo se puede usar el que existe o
corregir. Clientes → Nuevo usa la misma consulta, solo como aviso. Prueba: `ClienteRepetidoTest`.

**Dirección de envío** (`DireccionColombia.vue`): departamento y municipio de la lista, o "Vereda u
otro…" para escribir un corregimiento o vereda (`ciudad_envio` = "Barcelona, Calarcá").

**Clientes de redes** (2026-10-08, pestaña *Redes* en `ClientesView`,
`components/clientes/ClientesRedesPanel.vue` + `ClienteRedModal.vue`): las personas
que escribieron por WhatsApp o Instagram, con el nombre y el celular que le dieron a
Elena antes de pasar con un asesor. Tabla `clientes_redes` (una fila por `canal` +
`identificador`), la arma el webhook de Redes con `ClientesRedes::registrarDesdeAviso`
(nunca tumba la tarjeta) y, apenas el cliente da nombre o celular aunque no pida asesor,
`POST /api/agentes/clientes-redes` → `ClientesRedes::registrarDesdeAgente` (sin tarjeta).
Elena mantiene `interes` (lo que busca, en una frase) y `categorias_interes`. `ClienteRedController`: listado con filtros y conteos por
estado (`nuevo`, `contactado`, `compro`, `perdido`), ficha con sus tarjetas de Redes,
estado/notas/contacto y **Pasar a clientes** (crea un `Cliente` "interesado" o lo enlaza
con el que ya tiene ese celular). Permiso `acceso_redes` o supervisor; un vendedor con
tienda ve las de su tienda y las sin tienda. Prueba: `ClientesRedesTest`.

**Registro a mano** (2026-10-13, botón *Agregar*, `ClienteRedForm.vue` →
`POST /api/clientes-redes`): el apartado es la base de datos de interesados, no solo lo
de Elena. `canal` admite además `llamada`, `visita` (vino a la tienda), `referido` y
`otro` (`ClienteRed::CANALES`; filtro `canal=otros` = los que no son de los agentes).
Si es de WhatsApp, el identificador es el celular `+57…`, igual que el del agente: cuando
esa persona escribe, Elena actualiza esa misma ficha. Los demás llevan `manual_<ulid>`. No
se repite un celular (422 con `existente_id` para abrir la ficha). Un vendedor la registra
en su tienda; un supervisor escoge. Sin migración (la columna `canal` es texto).

### 6.4 Pagos, caja y facturación
- `PagoController`: abonos, anticipo de órdenes que quedaron en $0,
  `verificar-pago` (avisa si se pierde el descuento condicionado), editar pago
  (con solicitud si es vendedor), facturación de pagos (`tomar-facturacion`, `marcar-facturada`).
  Varias fotos de comprobante.
- Corregir un pago (anticipo **o abono**) desde el detalle de la orden → "corregir" en
  el historial de pagos (`PATCH /pagos/{id}`). El medio, en cualquier estado; el monto,
  hasta `en_camino` (no en `entregado`) y sin pasarse del total
  (`PagoController::problemaConElMonto`, la misma regla al pedir la solicitud y al
  aprobarla). Supervisor: directo. Vendedor: solicitud con motivo, foto y supervisor.
  El reembolso de una garantía no se corrige así. Pasar el pago a tarjeta/Addi/otro
  quita el descuento condicionado (aviso antes, como al cobrar); corregirlo de vuelta a
  efectivo/transferencia lo devuelve si no queda otro pago con tarjeta y no queda
  pagado de más. Queda en `orden_ediciones` y el pago
  muestra el sello "Monto corregido de… a… por…".
- `CajaController`: balance y movimientos por tienda; los independientes (y el
  ebanista) llevan **caja propia**. `pagos.tienda_id` = dónde entró el dinero
  (independiente de a quién se abona la venta). Pagos cobrados en una entrega se
  marcan aparte (`caja:cobros-de-entrega`).
  **El saldo no se guarda: se suma cada vez** con los pagos en efectivo de ese momento.
  Por eso, desde el 2026-11-23 (usuario: "se restó y no se sabe por qué"):
  - Las devoluciones de plata (pago negativo `tipo=reembolso`) salen como **"Devolución"**
    (antes "Venta efectivo" con "+$-200.000") y el saldo trae `devoluciones` aparte.
    Quedan a nombre de **quien entregó la plata** y en la caja que escoge
    (`caja_tienda_id`, de fábrica la de la orden): `Pago::salidaDeCaja`, en Devoluciones,
    Garantías y "Devolver plata". Pantalla: `components/common/CajaDeSalida.vue`.
  - Corregir un pago (monto, medio, tienda, quién) o borrarlo con su orden/borrador deja un
    renglón en `caja_bitacora` (`CajaBitacora`, lo anota `Pago` solo en `updated`/`deleted`).
    **No suma**: el saldo ya trae el cambio; explica cuánto subió o bajó, quién y por qué.
    Borrar pagos siempre con `Pago::borrarDeLaOrden` (un `->pagos()->delete()` de consulta
    no dispara los eventos y no deja rastro).
  - Un ingreso o egreso manual ya no se borra: se **anula** (`anulado_at`, `anulado_por_id`,
    `motivo_anulacion`), deja de sumar y se ve tachado.
  - **Cierre diario con arqueo** (usuario, 2026-12-22; tabla `caja_cierres`, `CajaCierre`, tarjeta
    `components/caja/SesionDeCaja.vue`). Se abre con una **base** (el efectivo del cajón) y al cerrar
    se **cuenta**: quedan `esperado`, `contado` y `diferencia`. Lo esperado = base + (saldo del sistema
    ahora − saldo del sistema al abrir) (`CajaController::saldoSistema`, la misma cuenta del balance):
    todo lo que cambió mientras estuvo abierta —una venta, un egreso, la corrección de un pago viejo—
    cuenta en esa sesión, y lo cerrado queda con sus cifras guardadas. Al abrir se sugiere lo contado la
    última vez más lo que se movió desde ese cierre; si la base es otra, se pide por qué. Con diferencia
    al cerrar se pide la explicación y se avisa a los supervisores (`caja_descuadre`, grupo "Cambios de
    plata"). Abrir o no abrir **no frena ninguna venta**. Rutas `/caja/sesion`, `/caja/abrir`,
    `/caja/cerrar`, `/caja/cierres`. Sin sesiones, la caja funciona como antes.
  - **Caja del conductor, apagada de fábrica** (Gestión → Ajustes → Caja, `caja_conductor`). Decisión del
    usuario: el efectivo que el conductor cobra al entregar **no entra a ninguna caja** (lo usa para
    gasolina y otras cosas). Prendida, lo que cada quien cobró en efectivo al entregar desde el día en que
    se prendió (`caja_conductor_desde`) queda a su cargo; la tienda lo recibe en Caja → "Efectivo de
    entregas" → Recibir (`POST /caja/recibir-efectivo`): entra como ingreso a su caja y queda una fila en
    `efectivo_entregas_recibido`. Ese ingreso no se anula. La persona ve lo que lleva en Mis entregas
    (`GET /mi-efectivo-de-entregas`).
  - **El efectivo de quien se vuelve independiente se queda en su tienda** (usuario, 2026-12-22).
    `usuarios.independiente_desde` se pone solo al marcarlo (`Usuario::booted`) y se borra al
    desmarcarlo: solo lo cobrado **desde ese momento** va a su caja propia. Null = "desde siempre" (los
    independientes de antes no cambian). Lo usan `CajaController::esDeCajaPropia` y `CajaBitacora::cajaDe`.
  - **Filtro de días** en la lista (`GET /caja/movimientos?desde=&hasta=`, hasta 1.000 renglones; sin
    días, los últimos 60 como antes) y **aviso de caja abierta**: `caja:avisar-abiertas` a las 8:00 (días
    que se abre) avisa a los supervisores y a quien la abrió si una sesión de otro día sigue abierta
    (`caja_abierta`, grupo "Cambios de plata").
- **Conciliación bancaria** (usuario, 2026-12-22; Finanzas → Conciliación y Facturación electrónica →
  Conciliación; la usa quien tiene Finanzas o facturación, `conciliacion.usar`). `ConciliacionController`,
  `Services/Conciliacion/LeerExtracto` y `CruzarExtracto`, tablas `cuentas_bancarias`,
  `extractos_bancarios`, `extracto_lineas` y `pagos.cuenta_bancaria_id`.
  - **Cuentas:** se crean en la pantalla (nombre, tipo banco/datáfono/billetera, últimos dígitos, si
    recibe transferencias y/o tarjeta). Se cambian cuando cambien.
  - **Registrar pago** pregunta a qué cuenta entró solo si hay más de una para ese medio
    (`CuentaDelPago.vue`); con una sola se pone sola (`Pago::creating`). El efectivo nunca lleva cuenta.
  - **Subir el extracto** (Excel o CSV de cualquier banco): se escogen las columnas (fecha, descripción,
    referencia, valor o crédito/débito) y quedan recordadas por cuenta. El CSV se lee a mano (el lector de
    PhpSpreadsheet tomaba "99.000" como 99). Solo se guardan las **entradas**; un renglón repetido de un
    extracto que se cruza con otro no se guarda dos veces (huella).
  - **Cruce:** cada entrada busca pagos del mismo valor (± $0,5) de 4 días antes a 2 después, sin
    traslados de saldo y sin cuenta o con esa misma cuenta. Uno solo → cruzado solo; varios → se sugiere
    el más cercano y se confirma; ninguno → "Buscar el pago" (por orden o cliente) o "No es de ventas"
    (con nota). Al cruzar, el pago queda con esa cuenta.
  - **"No aparecen en el banco":** pagos por transferencia/tarjeta de los días que ya cubre algún
    extracto de esa cuenta (menos los 2 últimos) que no se cruzaron con nada.
- **Usar el saldo a favor de un cliente en otra orden** (usuario, 2026-12-22 y 2026-12-30;
  `Services/TrasladoDeSaldo`, la única puerta). Dos formas:
  - **En el detalle de la orden**, junto a "Devolver el dinero" (solo supervisor): **"Abonar a otra orden"**, a una ya
    creada que deba (`GET /ordenes/{id}/saldo-a-favor/destinos`, con `?q=` busca la de otra persona;
    `POST /ordenes/{id}/aplicar-saldo`).
  - **En Nueva orden**, en el paso del pago (`SaldoAFavorAnticipo.vue`, `GET /saldos-a-favor/para-usar`): si el cliente
    tiene plata a favor sale sola y "Usar en esta orden" la cuenta como parte del anticipo. Lo que paga ahora baja en lo
    mismo; si no paga nada más, no se pide comprobante. La plata se mueve al crear la orden (`saldos_a_favor` de
    `POST /ordenes`), no antes: un borrador o un enlace de firma solo la recuerdan, y si mientras tanto se usó en otra
    orden, no se deja crear y dice por qué. No con precio por consultar.
  - **Quién:** el del mismo cliente, el vendedor (en el detalle, si puede cobrar esa orden); el de **otra persona**, solo
    un supervisor (`saldo_a_favor.aplicar`).
  - Son **dos pagos `tipo = traslado_saldo` sin medio de pago** (negativo allá, positivo aquí; la referencia dice de
    dónde y a dónde): no entran a ninguna caja, no hacen perder el descuento por efectivo, no pagan franquicia y no se
    facturan aparte (`QueSeFactura`). Cuentan para la mitad pagada. El tope es lo menor entre el saldo a favor y lo que
    debe. No se corrigen como un abono. Si se **elimina** la orden que lo recibió, la plata vuelve a quedar a favor en la
    de antes (`devolverLoRecibido`). Antes se usaba "Devolver plata" en efectivo y la caja bajaba una plata que nunca
    salió (#1275 → #1316).
- `FacturacionController`: lista para vendedores con `facturacion = true`.
- **Facturación electrónica con Alegra** (2026-11-09): `FacturacionElectronicaController`,
  `Services/Facturacion/*`, `Services/Alegra/ClienteAlegra`, reglas en `Support/ReglasFacturacion`
  (todo editable en Facturación electrónica → Ajustes, solo supervisor). La orden entregada le sale
  al facturador, la revisa con sus pruebas y toca Facturar. Tabla `facturas_electronicas` (clave
  única por orden o pago: nunca dos facturas de lo mismo). Pantallas `FacturacionElectronicaView`,
  `FacturaOrdenView`.
  - **Piezas:** reglas `Support/ReglasFacturacion` (`configuracion.facturacion_electronica`), qué
    está por facturar `QueSeFactura`, revisión `ArmarFactura` + `RevisarCliente`, envío
    `EmitirFactura`, HTTP `Services/Alegra/ClienteAlegra`, producto de cada mueble
    `ProductosEnAlegra` (`alegra_productos`), numeración `EstadoNumeracion`. Comandos
    `facturacion:emitir-pendientes` (cada 5 min, solo sin revisión) y
    `facturacion:avisar-sin-facturar`. Factura el facturador (`usuarios.facturacion`) o un supervisor.
  - **Cómo factura Decasa (contador, 2026-11-11 a 13):** numeración **FEN**; se factura **el mismo
    día de la entrega** (lo de otro día sale "Atrasada"); **las FV2 y las restauraciones no se
    facturan**; cada mueble es su propio producto en Alegra (diseño nuevo = producto "diseño
    especial") con nombre y variante; bodega y centro de costo de **la tienda que vendió** (regla de
    comisiones; Tienda Virtual → los de Fábrica); notas con el régimen ZESE y términos de la letra de
    cambio; Alegra ya le manda el correo al cliente. Sin consumidor final: nombre completo, cédula y
    correo; el régimen de IVA lo escoge el facturador (no se supone). Retención del cliente empresa
    (botón "Usar 2,5 %"). Las ventas de independientes son ingresos de Decasa.
  - **Pagos:** cada abono lo digita el contador en Alegra como anticipo; "Tomar → Marcar facturado"
    del detalle de la orden = **recibo digitado**, no factura. "Registrar pagos" en Alegra viene
    apagado: prendido, al facturar manda cada pago como recibo contra la factura (con su cuenta de
    Ajustes). Mandar cada abono al entrar no se hizo: la API de Alegra no documenta cómo cruzar después un
    anticipo con la factura. El cruce de anticipos sigue a mano en Alegra.
  - **Notas crédito desde el sistema** (usuario, 2026-12-22: "el facturador, desde Diferencias";
    `Services/Facturacion/HacerNotaCredito`, tabla `notas_credito_electronicas`, `NotaCreditoFactura.vue`).
    La factura de una orden que se canceló o bajó de valor ofrece "Hacer nota crédito": cancelada → **anular**
    con las mismas líneas de la factura; bajó → **devolución** por la diferencia, en una línea con el motivo
    (IVA como en la factura). El facturador puede cambiar el tipo (rebaja, otro) y el valor (hasta lo que
    falta de la factura). Sigue el modo de las facturas (borrador o DIAN) y la numeración de notas de Ajustes.
    Hecha, la diferencia queda resuelta por lo que cubre. Sin respuesta de Alegra queda "incierta" y no deja
    hacer otra (marca `[DECASA-NC-id]` para buscarla allá). Una diferencia hecha a mano en Alegra se sigue
    anotando como antes.
  - **Nunca dos facturas de lo mismo** (Alegra no tiene idempotencia): `facturas_electronicas.clave`
    única tomada con `lockForUpdate`; la marca `[DECASA-ORDEN-ID]` en las observaciones permite
    adoptar una factura "incierta" si Alegra no respondió; un rechazo de la DIAN deja un borrador que
    el reintento rehace. Nunca reintentar un `POST /invoices` por fuera de `EmitirFactura`.
  - **Para ponerlo a andar:** JWT de Alegra (Facturas, Numeraciones, Contactos, Transacciones,
    Bancos, Ítems, Impuestos, Almacenes y Centros de costos) en `ALEGRA_TOKEN` de Render (el clásico
    va con `ALEGRA_EMAIL`); en Ajustes escoger numeración, IVA, productos, cajas, bodegas; arrancar en
    "Solo borrador" y pasar a "Mandar a la DIAN" cuando cuadre con lo hecho a mano.

**Un pago a la vez** (auditoría de seguridad, 2026-12-26). Registrar pago, el anticipo, corregir un pago y el cobro de la
entrega bloquean la orden (`lockForUpdate`) y **dentro** revisan estado, saldo y descuento: antes dos personas cobrando a la
vez leían el mismo saldo y entre las dos se pasaban del total. El descuento por efectivo se quita solo si el pago sí entra.
- *El mismo envío no se guarda dos veces:* la pantalla manda una `clave_envio` por formulario (`utils/claveEnvio.js`,
  `pagos.clave_envio`, única). Si se cayó la señal y se toca otra vez, contesta el pago que ya quedó; con otra cifra, 422.
  En la entrega va `{clave}:{renglón}` y cubre también cuando falló el paso de "entregado". Sin clave (app vieja) sigue igual.
- *A qué caja entra* (`Orden::cajasDondeCobra`): la de la tienda de la orden, la compartida o la de donde trabaja hoy; el
  supervisor, cualquiera. La orden trae `cajas_para_cobrar` y la pantalla solo ofrece esas.
- Completar un borrador, confirmar y convertir una cotización revisan otra vez con la orden bloqueada
  (`Orden::bloquearSiSigue`): con dos toques quedaban dos anticipos.

### 6.5 Inventario y variantes
`InventarioController`, `VarianteController`, `ProductoVarianteConfigController`,
`TipoVarianteController`, `ProductoController`.

- `inventario`: por producto y tienda — `cantidad_disponible`, `cantidad_reservada`,
  `stock_minimo`. Movimientos en `inventario_movimientos` (nombran la orden).
- Variantes en tres niveles:
  - **Tela/color** (`producto_variantes` + `inventario_variantes`).
  - **Tipos configurables** (`tipos_variante` + `tipo_variante_opciones`: medida,
    alerones, tipo de madera…) asignados a productos con precio
    (`producto_variante_configs` + `inventario_variante_configs`).
  - **Combinaciones** de opciones (`inventario_variante_combinaciones`).
  - El desglose nunca supera el total (`Support/StockVariantes`).
- **Medidas de camas y colchones: una sola variante** (usuario, 2026-12-30, migración
  `2026_12_31_000006_medidas_de_camas_y_colchones_unificadas`, solo datos). Cada cama tenía su propio
  tipo ("Cama Miami medidas"…) con las mismas medidas escritas distinto. Ahora todas usan **Medidas
  camas** y **Medidas colchones** (también el Protector de colchón): 1.00, 1.20, 1.40 y 1.60 x 1.90 y
  2.00 x 2.00. Es la misma fila de `producto_variante_configs` (cambian tipo y opción), así que precio,
  stock, telas, recetas y órdenes siguen con ella. Sophia, Montecarlo y Atenas llevaban la medida en
  `producto_variantes.medida` y pasaron a opciones con su precio, su stock y sus órdenes. Cada producto
  tiene solo sus medidas; las que falten se agregan en Gestionar → "Agregar a este producto", y al poner
  el tipo a una cama que no tenía se quitan con la ✕ las que no aplican (antes entraban todas, a la
  venta al precio general). Lo que la migración no entiende completo lo deja igual y lo anota en el log
  (`[medidas]`): dos tipos de medida en un producto sumarían sus precios. Tests en
  `MedidasDeCamasUnificadasTest`.
- **Eliminar una opción o un tipo** (Configuración de variantes, usuario 2026-12-07, copia de
  "Archivar material" de Costos; `components/inventario/VarianteEliminar.vue`). Antes se borraba
  de una. Ahora abre una hoja que dice en qué productos está (`GET /tipos-variante/opciones/{id}/usos`
  y `GET /tipos-variante/{id}/usos`: precio, stock de todas las tiendas, órdenes, receta) y pide
  marcar "Sí, estoy seguro". Una opción se puede **reemplazar por otra del mismo tipo**
  (`DELETE /tipos-variante/opciones/{id}` con `reemplazar_con_id`): a la misma fila de
  `producto_variante_configs` se le cambia `opcion_id`, así precio, stock, telas, apartado,
  recetas, promociones y órdenes siguen con ella sin mover nada (las órdenes hechas guardan su
  texto). El producto que ya tenía la opción nueva **no se junta**: se queda con las dos y la
  respuesta lo nombra (`se_quedan`). Un **tipo** también se reemplaza por otro tipo activo
  (`DELETE /tipos-variante/{id}` con `reemplazar_con_id`; la hoja ofrece `otros_tipos`): sus
  productos pasan al otro tipo en la misma fila; cada opción se junta con la del otro que se llama
  igual (sin importar mayúsculas ni espacios a los lados) y, si no existe, la opción
  se pasa con su nombre. Un producto que ya tenía esa opción en el tipo nuevo se queda como estaba
  (`se_quedan`). **Si lo que queda cambia el precio** (la misma Medida, o el tipo escogido con
  `afecta_precio`), la hoja pide el precio nuevo de cada producto, porque cada uno vale distinto en
  esa medida: se escribe, se toma el de antes ("Usar los de antes") o se deja **pendiente**
  (`precios: {config_id: precio|null}`; null = 0 = se vende al precio general del producto, como
  cualquier versión sin precio). Sin `precios` (app vieja) o con un tipo que no cambia el precio,
  el precio sigue como estaba. Sin reemplazo, la opción o el tipo se desactiva y los productos que lo tienen lo
  siguen usando (como siempre); solo deja de ofrecerse.
  Tests en `VarianteEliminarConReemplazoTest`.
- **Quitar un tipo de UN producto** (papelera del tipo en Gestionar, usuario 2026-12-09). Antes era el
  `confirm()` del navegador y se borraban las versiones con su stock por medida, sus promociones y el
  enlace de las recetas. Ahora abre `TipoQuitarDelProducto` (`GET /productos/{id}/variante-configs/tipo/{tipoId}/usos`):
  dice cada opción con precio, stock, órdenes por entregar y recetas, y deja **reemplazarlo por otro
  tipo solo en ese producto** (`DELETE` con `reemplazar_con_id`): cada versión pasa a la opción del otro
  tipo que se llama igual; si no la tiene, se le **crea** (la vieja sigue en su tipo, la usan otros
  productos). Misma fila: stock, apartado, recetas, promociones y órdenes siguen. Si el producto ya
  tenía esa opción en el otro tipo, esa versión se queda (`se_quedan`). Si el otro tipo cambia el
  precio, pide el de cada versión o lo deja pendiente (igual que arriba). **Quitar sin reemplazar**
  borra como antes, pero **no se deja con órdenes por entregar** de esas versiones (422: lo apartado
  quedaría sin medida); las órdenes guardan el texto (`variante_detalle`). Tests en `QuitarTipoDeUnProductoTest`.
- **Eliminar la variante de tela/color de un producto** ("Eliminar esta variante" en la tarjeta,
  mismo día). Ya mostraba el uso; ahora deja **reemplazarla por otra variante del mismo producto**
  (`DELETE /productos/{id}/variantes/{varianteId}` con `reemplazar_con_id`, solo supervisor):
  disponible y apartado de cada tienda y de cada combinación tela × medida se suman a la otra;
  pasan a la otra los productos de órdenes no entregadas ni canceladas (lo apartado es de ellos),
  `surtido_items`, `traslado_items`, `produccion`, `promociones` y `promocion_productos`. Lo
  entregado, las órdenes cerradas y `inventario_movimientos` se quedan con la vieja (historial).
  Pide "estoy seguro". Tests en `VarianteTelaReemplazoTest`.
- **Total y valor del inventario** (2026-11-06, tarjeta arriba de la lista; `Support/ValorInventario`,
  `GET /inventario/resumen-categoria`, `GET /reserva/resumen`). Con una categoría da sus
  unidades (en tienda / apartado / disponible) y en "Todas las tiendas" cuánto hay en cada una;
  en "Todas" las categorías da el total de todo y el reparto por categoría (tocar una la abre).
  **Solo al supervisor** (dueño, 2026-11-06; también en Reserva y en el Excel) le dice además
  **cuánta plata es a precio de venta**: cada producto y tienda por su cuenta, cada unidad al precio de su variante
  (medida = `precio_adicional` como precio completo, 0 = el del producto; tela con
  `precio_variante` lo reemplaza). Los ejes (tela, cada tipo de opción) no se suman: se usa el que
  cambia el precio, con más unidades marcadas, y las opciones antes que la tela si empatan; lo sin
  marcar va al precio del producto (la tarjeta avisa cuántas). Un reparto que se pasa del stock se
  recorta. La cifra grande es lo **disponible para vender**; debajo, lo apartado (comprado, sin
  entregar) y el total. Las pastillas por tienda y la lista por categoría muestran lo disponible y
  van de más a menos disponible (dueño, 2026-11-06). Sin promociones (precio de lista), solo
  tiendas activas y productos activos. El Excel pide `con_valor=1` (la API lo ignora si no es
  supervisor) y su "Valor en tienda" sale de la misma cuenta (antes era precio base × unidades);
  a los demás les sale sin esa columna. Prueba: `ValorInventarioTest`.
- **Venta por juego** (comedor de 6 sillas = juego o piezas sueltas).
- **Productos únicos** (piezas irrepetibles ya vendidas).
- **Auditoría de descuadres** (supervisor): reservas fantasma y entregas que no
  descontaron, con corrección.
- **Categorías: renombrar y juntar** (2026-10-29, botón *Categorías* en Inventario,
  supervisor; `Services/CategoriasProducto`, `components/inventario/CategoriasModal.vue`,
  `GET /productos/categorias/gestion`, `POST /productos/categorias/renombrar`). No hay tabla
  de categorías: es el texto `productos.categoria`, y se "crea" escribiendo un nombre nuevo
  en un producto (vendedores también). Renombrar cambia el texto en todos sus productos
  (activos y apagados) en una transacción. Si el nombre nuevo ya existe (sin mirar tildes,
  mayúsculas ni separadores) responde 409 con `existe` y, confirmado con `juntar: true`, las
  dos quedan en una con el nombre escrito. Cada cambio queda en `categorias_renombradas`
  (migración `2026_11_06_000001`): `/catalogo/<nombre viejo>` sigue abriendo (sigue la
  cadena), el asistente interno busca también el nombre de hoy y los agentes de chat le
  enseñan a su `mapaCategoriasBD` que el nombre nuevo es la categoría de antes
  (`aplicarRenombres` en `core/contrato-bd.js`, al arrancar y cada hora). No se tocan
  `orden_items.categoria_custom` (historia de la orden) ni `fichas_tecnicas.categoria`
  (lista fija del cotizador). La pantalla muestra el nombre real: `CATEGORY_LABELS` de
  Inventario pone nombres bonitos a algunas ("Bases comedor" es `comedores`).
- **Copiar el producto** (2026-11-03, botón *Copiar* junto al precio de cada tarjeta, todos):
  deja en el portapapeles el texto para mandarle al cliente por WhatsApp
  (`utils/textoProducto.js`): nombre, precio o "desde", medidas, material, descripción,
  cada opción/talla con su precio completo (`precio_adicional` / `precio_variante`, 0 = el del
  producto), telas con stock y la promoción vigente de la tienda que se mira (`promoParaItem`)
  con su fecha final. En "Todas las tiendas" no lleva promoción. Nunca costos ni cantidades.
- **Promociones por tienda** (2026-10-15, botón *Promociones* en Inventario, supervisor;
  `PromocionController`, `Promocion`, `components/inventario/PromocionesModal.vue`,
  `utils/promociones.js`). Se programa una vez: qué se rebaja (el producto entero, una
  opción de `producto_variante_configs` como la medida 1.40, o una tela/medida de
  `producto_variantes`), en qué tiendas (`promocion_tienda`), cuánto (`porcentaje`,
  `monto` o `precio` final) y de qué fecha a qué fecha (días de Bogotá, los dos
  incluidos). **El precio de lista no se toca.** Nueva orden lee
  `GET /promociones/vigentes?tienda_id=` (la tienda de la venta, no de dónde sale el
  mueble) y rebaja la línea sola, antes del descuento manual del vendedor; el precio que
  se guarda ya va rebajado y `orden_items.promocion_id` dice con cuál (el servidor lo
  acepta solo si la promoción es de esa tienda y ese producto). Si al mismo producto le
  aplican dos, gana la de la versión sobre la del producto entero. No se cruzan dos para
  lo mismo en la misma tienda y fechas; precio final a "todo el producto" no se deja si
  sus versiones tienen precios distintos. Usada en una venta no se borra: se apaga.
  Lo personalizado, los regalos, lo que espera precio y lo que viene de un borrador o
  cotización guardados (`_sin_promo`) no la llevan. Editar una orden (agregar productos)
  y cotizaciones no la guardan aparte. Prueba: `PromocionesPorTiendaTest`.
  **Varios productos en una promoción** (2026-10-28, migración
  `2026_11_03_000001_promociones_varios_productos`): lo que se rebaja vive en
  `promocion_productos` (modelo `PromocionProducto`), una fila por producto o versión; la
  promoción guarda solo las reglas (cuánto, fechas, tiendas, encendida). Es opcional: se
  escoge un producto como siempre y "Agregar otro producto con esta misma promoción" suma
  más. Por cada producto con versiones se pregunta **a cuáles**: *Todas* (fila sin
  versión), *Solo algunas* (una fila por opción o tela marcada) o *Ninguna*
  (`sin_versiones`: solo cuando la línea se vende sin medida, tela ni opción). `vigentes`
  devuelve una fila por cada una, con el mismo `id` de promoción y una `clave` única, así
  Nueva orden escoge igual que antes ("sin opciones" cuenta como versión concreta). El
  cruce se revisa fila por fila y el mensaje dice qué producto choca. La API acepta
  todavía la forma de antes (`producto_id` + `config_id`/`variante_id`). Las columnas
  viejas `promociones.producto_id/config_id/variante_id` se quedan con el primer producto
  (solo por compatibilidad; nadie las lee) y ya no borran la promoción en cascada: borrar
  un producto quita solo sus filas.

**Kardex (libro único del stock, 2026-12-21).** Tabla `kardex` (migración
`2026_12_21_000005_crear_kardex`, que la arranca con el saldo de ese momento como
`saldo_inicial`). Cada cambio de saldo de `inventario`, `inventario_variantes`,
`inventario_variante_configs`, `inventario_variante_combinaciones` y los metros de
`catalogo_telas` es un renglón: nivel, llave (producto/variante/medida/tienda/tela), campo
(`disponible`/`reservada`), tipo (entrada, salida, apartado, soltado, saldo_inicial,
descuadre), cantidad con signo, saldo, documento (sale de la dirección: `ordenes/{id}` →
orden #id), motivo (el de `inventario_movimientos` de la misma transacción), quién y desde
dónde. `inventario_movimientos` sigue igual (lo usa el historial y las entregas sin
descontar).

- **Nadie tiene que acordarse de anotarlo.** Los modelos del stock llevan el trait
  `LlevaKardex`: lo que se hace sobre el registro (`$inv->increment`, `save`, `create`,
  `delete`) lo anotan sus eventos; lo que se hace por consulta
  (`Inventario::where(...)->increment/update/delete`) lo anota `Support\ConsultaConKardex`.
  Sumar o restar a una fila nombrada por su llave completa no lee nada de más; un `update`
  con el valor nuevo, un `delete` o un `where` por id leen antes las filas (una consulta).
- **Lo que NO ve:** `DB::table('inventario')->…`. Para escoger la tabla en una variable:
  `RegistroKardex::consulta($tabla)` (el modelo si es del stock, sin tocar `updated_at`).
  Un código nuevo que mueva stock va por el modelo, nunca por `DB::table`.
- **Revisión cada noche** (`kardex:conciliar`, 2:30 a. m.): la suma del libro tiene que dar
  el saldo guardado; lo que no da se anota como `descuadre` (y queda a la vista).
  `--solo-revisar` solo lo lista.
- **Pantalla:** Inventario → historial del producto → pestaña *Kardex*
  (`GET /inventario/{producto}/kardex?nivel=&campo=&tienda_id=`, `KardexController`):
  saldo corrido, documento, quién, y si el libro cuadra. Misma regla de tiendas que el
  historial (su tienda; el supervisor escoge).
- Igual que la bitácora: dentro de una transacción va en un solo INSERT al confirmar, lo
  deshecho se descarta, y `CachesDePeticion::olvidarTodo()` a mitad de una transacción no
  se lleva lo pendiente.
- **Probar que un cambio no deja huecos:** `KARDEX_VERIFICAR=<archivo>` al correr PHPUnit
  arranca el libro antes de la primera petición de cada prueba y al final escribe en el
  archivo lo que no cuadró (ver `tests/TestCase.php`). Lo que la prueba siembra a mano
  entre peticiones sale como falso descuadre; las clases con `Event::fake()` también.
  Prefabricados (`prefabricado_movimientos`) y los insumos de los módulos llevan su propio
  registro y no entran aquí.

### 6.6 Surtidos, traslados y Reserva de Fábrica
- **Surtido** (`SurtidoController`): fábrica → tiendas. Lo crea quien tenga
  `acceso_surtir`; lo validan vendedores de la tienda destino (aceptar/rechazar).
  Recomendaciones de surtido, remisión en PDF, surtidos programados (job).
  Desde 2026-12-22 (Fase 2 paso 4) las recomendaciones no listan la fábrica, cada producto dice
  cuánto hay libre en la Reserva, "+" agrega lo que falta (hasta lo que hay) y cada tienda tiene
  **Pasar al surtido desde la Reserva**: arma el surtido desde la fábrica con lo que le falta y esa
  tienda escogida. Una persona lo revisa y lo manda; nada se mueve solo.
- **Traslado** (`TrasladoController` + `MovimientoTraslado`): entre tiendas, con
  tela. Supervisor lo ejecuta en el acto; otros quedan pendientes de aceptar;
  pueden programarse (job `EjecutarTrasladoProgramado`).
- **Reserva de Fábrica** (`ReservaController`, `ReservaDeposito`): stock
  terminado en la Bodega Fábrica. Producción con `destino = 'reserva'` deposita
  ahí al terminar ("producir contra stock"). La lista ordena y filtra igual que
  Inventario (`App\Support\OrdenExistencias`: de más a menos stock por defecto,
  menú de orden, Con stock / Agotados; sin "bajo mínimo"), y las variantes de la
  tarjeta van por stock, colapsadas a 6 con "+N más" y agrupadas por tela al abrir.
- **Apartados de la Reserva** (2026-12-24): las salas o bodegas donde está lo de la Reserva, con el
  nombre que les ponga la fábrica (`reserva_secciones`; en el código son "secciones" porque
  "apartado" ya se usa para lo comprado sin entregar, que en la Reserva ahora dice "Reservado").
  Son una sola lista para Terminados y Prefabricados. **No tienen stock propio**: reparten el que ya
  hay (`reserva_seccion_existencias`, por producto en Terminados y por fila de medida en
  Prefabricados), así que totales, ventas, surtidos, valor y Elena no cambian. Lo que no se ubica
  sale como "Sin apartado". Regla (`Services/SeccionesReserva`): lo ubicado nunca pasa del total;
  lo que sale por cualquier camino se descuenta primero de "Sin apartado" y después del apartado
  que más tenga (el kardex avisa cada baja de stock de la fábrica, `RegistroKardex::mover`; los
  prefabricados, `MovimientoPrefabricado`). En "Agregar" se escoge dónde queda y en "Quitar" de
  dónde sale (422 si allí no hay tantas). La barra de arriba filtra por apartado y cada tarjeta
  lleva sus etiquetas y **Ubicar** (repartir o pasar de una sala a otra). Los crea, renombra y
  borra quien ve Prefabricados (`vePrefabricados`); ubica terminados quien maneja la Reserva.
  Borrar uno deja sus cosas "Sin apartado".
- **Prefabricados** (2026-12-11, pestaña de Reserva: Terminados · Prefabricados): el
  inventario interno de la fábrica, piezas a medio hacer (esqueleto de una silla,
  asiento sin tapizar). **No se venden ni se ven como plata**: viven en sus propias
  tablas (`prefabricados`, `prefabricado_producto`, `prefabricado_movimientos`), nunca
  en `productos` / `inventario`, para que Elena, el catálogo, Nueva orden, Surtir, el
  valor del inventario y Alegra no se enteren. Cada pieza: nombre, foto (sin foto se
  ve la del primer producto), "hasta qué paso llega" (`etapa` = clave de
  `tipos_proceso`), medida opcional, **varios productos para los que sirve** (o
  ninguno), mínimo para avisar "pocas". La cantidad solo cambia por
  `Services/MovimientoPrefabricado` (entrada, salida con motivo, conteo, y `taller`),
  que deja renglón con el saldo; nunca queda en negativo. Con unidades no se archiva;
  nunca se borra. La ven y la mueven quienes ven la Reserva o la Producción
  (`Usuario::vePrefabricados`; a quien solo tiene Producción la Reserva le abre solo
  esta pestaña, y Producción tiene el botón "Prefabricados"). **Entrada desde el
  taller:** al cerrar el último paso de una fabricación interna, además de "A la
  Reserva" y "A despacho" está "A Prefabricados" (`destino_final=prefabricado` +
  `prefabricado_id`): suma sus unidades, la producción queda `en_reserva` con
  `produccion.prefabricado_id` (el tablero dice "En prefabricados") y la tela
  apartada se suelta. **Usarlos al arrancar (fase 2):** en "Cambiar estado → En proceso"
  (pieza sin empezar, que no es restauración) y en "Producir" (catálogo) sale "¿Usar un
  prefabricado?" con los que tienen unidades y sirven para ese producto
  (`GET /prefabricados/para-producto`; misma medida primero, los de otra medida al final con
  aviso). Al escoger uno se quitan de la lista los pasos hasta su etapa
  (`salta_sugeridos`); la persona los vuelve a poner si hace falta. El servidor descuenta
  (movimiento `produccion`, con la fabricación y los pasos saltados en el motivo) antes de
  arrancar: si no alcanza, 422 y no se crea ni arranca nada. Una pieza usa un solo
  prefabricado. **Si la pieza se cancela o se borra, vuelve** (movimiento `devuelto`,
  `MovimientoPrefabricado::devolverDe`, llamado desde el modelo y desde cada cancelación por
  consulta directa: Devoluciones, cancelar lo que falta, `CancelacionDeOrden`). **La pantalla es la lista de productos** (usuario, 2026-12-11, tercera vuelta: "usa los mismos productos de
  inventario y de reserva, solo es agregarle el stock… como en reserva aparecen todos"): salen todos los
  productos activos (`GET /prefabricados/productos`, primero los que tienen), cada tarjeta con su stock
  prefabricado por medida, Agregar / Quitar / Contar (`POST /prefabricados/productos/{id}/stock`: la fila de
  esa medida se crea sola), Historial, "Mandar a producción" y **"Pasar a terminados"** (2026-12-12,
  atajo por si no se mandó a producción: `POST /prefabricados/productos/{id}/terminar` saca de la medida y
  suma al stock del producto en la fábrica con su movimiento de inventario; la tela/medida se reparte en la
  Reserva; solo supervisor o `acceso_reserva`).
  **"Nuevo" crea el producto** (2026-12-21): pide los datos de "Nuevo producto" de Inventario sin precio ni tiendas (categoría, medidas, material, foto con cámara o galería, descripción, personalizable, tapizado) más medida, paso y cuántos hay; `POST /prefabricados/producto-nuevo` lo crea apagado y por completar, solo en la fábrica, con su fila de stock prefabricado. El aviso para completarlo sale al pasar a Terminados o al entrar del taller. **Editar** en la tarjeta (`PATCH /prefabricados/productos/{id}/datos`) cambia nombre, categoría, foto y lo demás (uno por completar: `edita_prefabricados`, también para "Nuevo" y Eliminar; uno ya a la venta: supervisor, `edita_catalogo` o `edita_reserva`); ahí mismo **Eliminar** (`DELETE /prefabricados/productos/{id}`, solo por completar) lo borra si nunca se usó o lo archiva si ya se usó. Lo de abajo es como era antes y sigue valiendo para los sueltos viejos.
  **"¿Ya existe? Pasarlo a otro producto"** (2026-12-24, `PasarAProductoHoja.vue`): para uno creado aquí que en realidad ya
  estaba en el inventario. `POST /prefabricados/productos/{id}/pasar` (o `/prefabricados/{id}/pasar` en un suelto) con
  `destino_id`, `que_pasa` (`eliminar` | `dejar`) y `medidas` por fila: todo su stock pasa al producto escogido, en la misma
  medida o la que se escriba, con su apartado y dos renglones `pasado` en el historial. El paso y el mínimo del destino mandan;
  si no tenía, toma los del otro. No se deja eliminar con piezas en el taller o unidades en Terminados. Pide
  `edita_prefabricados`; no sale en los que ya están a la venta.
  **Lo que no está en el inventario** (2026-12-12): "Nuevo" crea un prefabricado suelto (`POST /prefabricados` sin
  `producto_ids`), que sale arriba (`sueltos` en `GET /prefabricados/productos`) con Agregar/Quitar/Contar,
  Historial, "Mandar a producción" (`POST /prefabricados/{id}/producto`) y "Pasar a terminados"
  (`POST /prefabricados/{id}/terminar`). Las dos crean el producto con ese nombre, apagado y
  `productos.por_completar` (`PrefabricadoController::productoPendiente`); queda en Terminados de la Reserva y
  se completa con `POST /prefabricados/productos/{id}/completar` (`CompletarProductoHoja.vue`), que lo prende. Lo de abajo ("Agregar stock" con buscador)
  quedó reemplazado. Antes: **Se escogen del
  inventario** (usuario, 2026-12-11: "es mejor elegir y recargar stock como en Reserva"): el botón
  es "Agregar stock": se busca el producto, y las unidades se suman al prefabricado que ya tiene ese
  producto (o a uno nuevo con su nombre, etapa y medida; si coincide en etapa y medida con uno que ya
  existe, se suma a ese). Lo que no está en el inventario se crea a mano. Cada tarjeta con producto
  tiene "A producción" (supervisor o quien maneja Producción): abre Producir con el producto y ese
  prefabricado ya escogidos. Tests en
  `PrefabricadosTest` y al final de `ProducirParaReservaTest`.
  **Automatizado (2026-12-14):**
  - *Del taller sin escoger:* "A Prefabricados" al cerrar el último paso ya no pide la fila. Entra
    a la del producto y su medida (`Produccion::medidaParaPrefabricado`, `Prefabricado::filaParaProducto`
    la crea si no hay) y guarda como etapa el paso que se acaba de terminar. `prefabricado_id` sigue
    aceptándose (app vieja).
  - *Mínimo y Reponer:* pestaña "Mínimo" en la hoja de Agregar/Quitar/Contar
    (`POST /prefabricados/productos/{id}/minimo`, por medida; 0 = sin mínimo). Al cruzar el mínimo
    hacia abajo, `MovimientoPrefabricado::mover` manda `prefabricado_bajo_minimo` (grupo Producción) a
    los supervisores y a quien tiene `gestiona_produccion`, una vez por cruce. La tarjeta muestra
    "Faltan N" + **Reponer**, que abre Producir con la cantidad que falta, los pasos hasta la etapa
    de la fila y `produccion.para_prefabricado_id` (migración `2026_12_14_000001`). Al terminar,
    "A Prefabricados" viene escogido y entra a esa fila. Filtro "Bajo el mínimo"
    (`existencia=bajo`), al que lleva el aviso.
  - *Fecha sugerida:* `GET /calendario/fecha-sugerida?muebles[]=` con producto, medida y cantidad.
    `PlantillasTaller::conPrefabricados` quita los pasos que el prefabricado ya trae y los días en
    proporción, si hay suficientes unidades.
  - *Qué fabricar y Carga de trabajo:* `QueFabricar` agrega `prefabricados` por producto (no
    suman a "hay": todavía no se venden). Carga de trabajo trae `prefabricados` (unidades por paso
    y cuántas filas están bajo el mínimo) y lo muestra en Resumen.
  - *Sin movimiento en 90 días:* filtro `existencia=quieto` (`DIAS_QUIETO`). Cada medida dice
    "💤 sin mover desde…".

### 6.7 Telas y módulos clonados
- `CatalogoTelaController` (marca → tipo → color), `InventarioTelaController`
  (metros disponibles/reservados, recargar, descontar), `ConsumoTelaController`
  (metros por producto; interruptor `telas_consumo_activo`).
- `ConsumoTelas`: al mandar al taller un producto tapizado con tela del
  catálogo, aparta metros (`tela_reservas`); al terminar descuenta; al cancelar suelta.
  "Terminar" es pasar a listo o entregado (gancho de `Produccion`) y, en una pieza para la
  Reserva, entrar a la Reserva (`depositarEnReserva` lo descuenta él: va de "en proceso" a "en la
  Reserva" sin pasar por listo; hasta el 2026-12-22 la tela se quedaba apartada). Lo que entra a
  Prefabricados suelta la tela en vez de descontarla.
- **Módulos clonados** (`PersonalizacionController`, `ModuloItemController`):
  la empresa crea "Espumas", "Hilos"… a partir de la plantilla Telas, con los
  mismos permisos (`modulo_items`).

### 6.8 Producción (taller)
`ProduccionController`, `TipoProcesoController`, modelos `Produccion`,
`ProduccionPaso`, `PasoTrabajador`, `ProduccionRetorno`, `TipoProceso`.

- Cada ítem que se fabrica crea una `produccion` con **pasos** según los
  `tipos_proceso` configurables (ebanistería, tapizado, laca, costura,
  despacho…). Estados de producción: `pendiente, en_proceso, listo, retrasado,
  entregado, cancelado, pendiente_despachador, en_reserva` (por dónde se pasa: `EstadosProduccion`, §6.1); pasos:
  `pendiente, en_proceso, completado`.
- Encargados por proceso (`proceso_trabajadores`), opcionalmente separados por
  **línea** (restauración vs mueble nuevo).
- **Categorías de pasos** (2026-12-21, Procesos → Categorías, supervisor):
  grupos con nombre libre (ej. Producción, Restauración) con sus pasos (un paso
  puede estar en varios); cada una dice si es de muebles nuevos, de restauraciones
  o solo para ordenar. En la pestaña Procesos cada paso trae sus categorías para
  marcarlas ahí y hay filtro por categoría (y "Sin categoría"). Al arrancar una
  pieza salen los pasos de su tipo; en Producir, los de muebles nuevos. Sin
  categoría de un tipo, salen todos. `configuracion.grupos_procesos` (JSON),
  `PATCH /tipos-proceso/grupos`, `TipoProceso::pasosPara($uso)`.
- **Pasos de Prefabricados** (pestaña Prefabricados, super admin; si nadie es
  super admin, supervisor): no es una categoría. Se escogen categorías completas
  (siguen a la categoría) y/o pasos sueltos para "hasta qué paso llega"; nada
  escogido = todos. `configuracion.pasos_prefabricados` (`{grupos, pasos}`),
  `PATCH /tipos-proceso/prefabricados`. Borrar una categoría la saca de ahí.
  Lo que una pieza ya tiene marcado se sigue viendo; el servidor solo filtra lo
  que se ofrece.
- "**Mis pasos**" (`EbanistaView`): cada trabajador ve y completa sus pasos,
  apunta participantes con horas y calificación (hoja de vida del taller).
  La calificación (tiempo, estrellas, opinión) se puede apagar en Gestión → Ajustes
  (§6.19): apagada, al terminar solo se dice quién lo hizo.
  Devolver un paso; **regresar al taller** desde despacho (`RetornoAlTaller`).
- Cuando todas las producciones de una orden quedan `listo` → `listo_entrega`.
- Permisos: `acceso_produccion` (ver tablero), `gestiona_produccion` (mover),
  o tener pasos asignados. Job diario marca retrasos.
- **Orden de producción, consumo real y costo real** (auditoría ERP, Fase 2 paso 3; usuario
  2026-12-22; migración `2026_12_24_000001_orden_de_produccion_y_costo_real`, solo agrega).
  Cada pieza del taller es una **OP** (`OP-{id}`, sin tabla nueva): chip en la tarjeta de
  Producción que abre la hoja (datos, especificaciones, materiales de la receta × cantidad,
  pasos) y **Imprimir** (`GET /produccion/{id}/orden-produccion/pdf`, sin plata). Cuando el
  taller termina, "Mis pasos" pregunta **¿Qué se gastó?** (`ConsumoRealHoja`): la receta viene
  llena, se corrige y se agregan materiales que no estaban; eso se guarda en
  `produccion_consumos` y es lo que se descuenta (`ConsumoMateriales::ajustarAlConsumoReal`:
  si ya se había descontado, mueve solo la diferencia con `consumo`/`devolucion`). Costo real =
  materiales reales (promedio de existencias o precio del catálogo) + mano de obra de la receta
  + indirectos (`AjustesCostos`, sin desperdicio); el estimado es el costo congelado del renglón
  de la orden o el de la ficha. Si el real pasa al estimado en más del % de
  `produccion_alerta_costo_pct` (10 de fábrica) llega `costo_real_alto` (grupo Costo real) a los
  supervisores y a quien tiene Costos; Costos → **Costo real** compara por producto y pieza por
  pieza. Regla en `Services/Produccion/OrdenDeProduccion`; permisos `produccion.consumo` y
  `produccion.ver_costo`. No pide consumo: restauración/retapizado sin receta, piezas canceladas
  o que entraron a Prefabricados. Con el descuento automático apagado, lo gastado solo cuenta
  para el costo.
- **Qué fabricar para la Reserva** (Fase 2 paso 4, 2026-12-22, sin migración): botón en
  Producción (`GET /produccion/sugerido`, `Services/Reabastecimiento::fabricar`): lo que se vende
  y no alcanza para 4 semanas (`QueFabricar`) más lo que está bajo el mínimo de la fábrica;
  "Mandar a producir" abre Producir con el producto y la cantidad. Nada se fabrica solo.
- **Capacidad del taller** (Fase 2 paso 5, 2026-12-22): Gestión → Ajustes → Capacidad del taller
  (`GET/PUT /taller/capacidad`, supervisor) pone las piezas por semana de cada paso; sin cifra va
  el ritmo real de 4 semanas (`PlantillasTaller::capacidad`/`esperaPorPaso`,
  `configuracion.capacidad_taller`). De ahí sale "El taller alcanza para el…" de Nueva orden.
  Si el vendedor promete antes, al crear la orden se le pide confirmar y la orden guarda
  `ordenes.fecha_taller_sugerida` con una nota del sistema en su chat; el detalle lo dice debajo
  de la fecha prometida. Solo avisa: no frena la venta.
- **Filtro por paso** (usuario, 2026-12-23, sin migración): debajo del buscador de Producción,
  un botón por paso del taller con cuántas piezas están ahí ahora (más "Todos" y "Sin
  arrancar"). Al escoger uno: **Están ahí ahora** (su paso en proceso es ese) o **Le llegan
  después** (todavía lo tienen pendiente). Los pasos, sus nombres, colores y orden salen de
  Procesos (se buscan por la clave, que no cambia al renombrar); uno apagado solo sale si
  tiene piezas. Cuenta solo lo que sigue en el taller, con la misma regla de Carga de trabajo
  (`Produccion::scopeEnElTaller` / `scopeEnElPaso`), así los números coinciden; Carga de
  trabajo lleva a Producción con el paso puesto ("Ver en Producción", "Le llegan").
  `GET /produccion?paso=clave&paso_modo=ahora|despues` (o `paso=sin_arrancar`) y
  `GET /produccion/por-paso?tienda_id=` (los conteos). De paso, el buscador ya encuentra
  las piezas para la Reserva por el nombre del producto (antes solo buscaba en la orden).
- **Buscar en Producción** (usuario, 2026-12-29, sin migración): por cliente, producto o número de orden
  (`Produccion::scopeBuscar`), palabra por palabra y repartidas entre los dos ("sofá pérez"); también diseños
  especiales y el nombre del contacto. Con filtros puestos la pantalla dice dónde está buscando ("Buscando solo en
  Ebanistería", con "Buscar en todo"); si ahí no hay nada, muestra lo que haya en todo Producción y lo avisa. El Excel
  "con los filtros" saca lo mismo que se ve.
- **Programación de producción** (usuario, 2026-12-23; migración
  `2026_12_26_000001_programacion_de_produccion`, solo agrega: tabla `programaciones_produccion`
  y en `produccion` las columnas `programacion_id`, `programada_para` y `plan` JSON). Producir
  tiene dos modos: **Producir ya** (lo de siempre) y **Programar**: el mismo formulario
  (catálogo o producto nuevo, cantidad, tela, pasos) dentro de una programación de **un día o
  una semana** (lunes a sábado), con nombre y notas opcionales y el día en que arranca cada
  producto. "Programar y agregar otro producto" deja la programación escogida para seguir
  llenándola. En los dos modos se puede decir **quién hace cada paso** (`AsignarPorPaso.vue`,
  `asignados = {paso: [ids]}`, opcional): al arrancar quedan apuntados como participantes y a
  cada uno le llega `produccion_programada` (grupo Producción).
  - La pieza se crea de una vez (`pendiente`, sin pasos), así la **tela y los materiales se
    apartan desde que se programa**; los pasos y la gente esperan en `produccion.plan`.
    `Produccion::esperaSuDia()` la distingue de una pendiente normal.
  - **Arranca sola** el día que le toca: tarea `produccion:arrancar-programadas` cada hora de
    6 a. m. a 6 p. m. (Bogotá), que hace lo mismo que mandarla al taller a mano (pasos,
    gente, aviso a los trabajadores) y manda a los supervisores un solo aviso por programación.
    "Arrancar ya" (una pieza o toda la programación) la adelanta. Un día que no se abre
    (`CalendarioNegocio`) pide "¿Programarlo igual?".
  - Producción → **Programación** (`ProgramacionTaller.vue`): semana a semana, cada
    programación con sus productos por día, en qué va cada uno (programada / en el taller /
    terminada), pasos y quién; **aviso si no alcanza el taller** (lo programado por paso
    contra `PlantillasTaller::capacidad` en los días abiertos; solo avisa); cambiar el día o
    la gente de lo que espera, cambiar nombre y fechas (lo que espera se corre igual),
    "Quitar lo que espera" (lo cancela y suelta la tela) e **Imprimir hoja** para el taller
    (`GET /produccion/programaciones/{id}/pdf`, sin plata).
  - En el tablero la pieza dice "Programada: arranca el …"; Carga de trabajo la cuenta en
    "Sin arrancar" con su día y sin días de espera.
  - Rutas: `GET/PATCH/DELETE /produccion/programaciones[/{id}]`, `POST …/{id}/arrancar`,
    `POST /produccion/{id}/arrancar-programada`, `PATCH /produccion/{id}/programa`. Programa y
    cambia quien maneja Producción (`gestiona_produccion`, lo mismo que Producir); la mira quien
    ve Producción. Regla en `Services/Produccion/ProgramacionDelTaller`; pruebas en
    `ProgramacionProduccionTest`.

### 6.8b Carga de trabajo (órdenes + taller)
`CargaTrabajoController` (`GET /api/carga-trabajo?tienda_id=`), `Services/CargaDeTrabajo`,
`CargaTrabajoView` (`/carga-trabajo`, acceso desde el Home y el botón "Carga" de
Producción). Lo ven el supervisor y quien ve producción. **Solo lee** y no trae plata.
Pedido del dueño (2026-10-28): "saber cuánto trabajo tenemos y vamos a tener".

- **Órdenes abiertas** (`pendiente_cotizacion, pendiente_anticipo, en_produccion,
  listo_entrega, en_camino, devuelto`, filtradas con `visiblesPara`): por estado;
  cuáles se pueden entregar hoy (algún producto `estaListoParaEntregar`, completas o
  parciales); cuáles tienen algo que pasa por el taller (`pasaPorElTaller`), por tipo
  (a fabricar, personalizado, diseño nuevo, cambio de tela, restauración) y cuáles
  tienen piezas **sin arrancar**; atrasadas (la misma regla que "Retrasadas" de la
  lista); por tienda; calendario por la fecha más lejana que falta.
- **Taller** (piezas `pendiente, en_proceso, retrasado, pendiente_despachador` de
  órdenes abiertas + Reserva): sin arrancar (`pendiente`, con días esperando),
  empezadas, en despacho; lista de cada pieza con su paso actual, días en el paso,
  responsables y barra de pasos. Unidades: en una venta manda `orden_items.cantidad`
  (`produccion.cantidad` solo es real en lo de la Reserva).
- **Pasos**: por proceso, piezas **en proceso** (paso `en_proceso`) y las que **le
  llegan** (pasos `pendiente` ya puestos en el flujo), ritmo (cerrados en 28 días),
  duración normal (mediana de 90 días), personas asignadas, sin responsable y días
  para ponerse al día. Se marca "el más cargado" si pasa de 7 días.
- Entradas (`fecha_inicio`) vs salidas (`fecha_real`) del taller por semana (8 semanas).
- Los números llevan a Órdenes / Producción con el filtro puesto (`?estado=`,
  `?retrasadas=1`, `?tienda_id=`; las listas lo leen una vez y limpian la dirección).
- **Ayuda** (`AyudaCargaTrabajoView`, `/carga-trabajo/ayuda?tema=`): qué es cada cifra
  y de dónde sale, con ejemplos. Se abre con el botón "?" o con el enlace al pie de cada
  pestaña (abre su tema). Si cambia una regla de `CargaDeTrabajo` (28 días, 90 días,
  8 semanas, 7 días del "más cargado"), cambiar también la ayuda.

### 6.9 Despacho y entregas
`DespachoController`, `EntregaService`, modelos `Despacho`, `DespachoItem`,
`EntregaLinea`, `Camion`, `Devolucion`.

- **Rutas**: el supervisor (o quien tenga `acceso_despacho`) arma rutas
  (borrador → enviada), asigna conductor y camión, reordena paradas, imprime hoja de ruta.
- **Nota por parada** (`despacho_items.nota`, hasta 500 caracteres): "llega después de las 11",
  "timbrar en la portería". Se escribe al marcar la orden en la cola, al agregarla a una ruta, en la
  parada (borrador) o con la ruta ya enviada (`PATCH /despacho/entregas/{id}/nota`, solo quien tiene
  Despacho y mientras no se haya entregado); si la ruta ya salió del borrador, al conductor le llega
  aviso al cambiarla o quitarla. Es de ese viaje: la siguiente entrega de la orden empieza en blanco,
  y quitar la parada o borrar la ruta la pierde (la pantalla lo pregunta o lo advierte). El conductor
  la ve en la tarjeta (aun sin iniciar la ruta) y en el detalle, y sale en la **hoja de ruta**; no en
  la orden de entrega ni en el acta, que son del cliente. No confundir con `instrucciones` (toda la
  ruta) ni con `ordenes.notas` (de la venta, sale en los papeles del cliente).
- **Lo que se cobra en la parada**: el servidor manda `es_parcial` (`DespachoItem::lineasCubren`;
  contar productos no sirve en el segundo viaje) y los totales de la ruta no suman las parciales. Si no
  debe nada, el conductor ve "✓ Pagada · tarjeta" (`formas_pago`), sin que nadie lo anote.
- **Conductor** (`MisEntregasView`): inicia la ruta, registra pago, fotos, acta
  firmada, devoluciones, y entrega.
- **Entrega directa** (`acceso_entregas`): el vendedor entrega sin ruta
  (despacho sintético `tipo='directa'`), mismo formulario.
- **Por producto**: cada entrega lleva `entrega_lineas`; la orden muestra
  "Entrega parcial 1/2"; se puede deshacer una entrega (supervisor o quien la
  hizo en 24 h).
- **Devoluciones** (`DevolucionController`): lo que vuelve dañado queda
  `pendiente`; producción decide `a_produccion`, `reembolsada`, `cambio`,
  `cambio_mismo`. La orden queda `devuelto` mientras tanto.
  **Devolver la plata** (`reembolsada`, desde 2026-11-17) funciona como el reembolso de
  garantía: lo devuelto deja de cobrarse (`devuelto_en` o baja la cantidad), el total
  y la comisión se recalculan, la plata queda como pago negativo `tipo=reembolso` con
  su medio (efectivo baja la caja; transferencia no; antes era un egreso de caja sin
  tocar la orden), no se devuelve más de lo pagado y se avisa a facturación. Si no le
  queda nada vivo, la orden se cancela por `Services/CancelacionDeOrden`.
- **Cancelar una orden** por cualquier camino (botón Cancelar, último reembolso de
  Devoluciones o de Garantía) pasa por `Services/CancelacionDeOrden`: taller, tela,
  numeración, comisiones sin pagar y avisos. El inventario lo suelta cada camino. Y
  `ComisionController::enriquecer` da $0 (sin "lista") a toda comisión sin pagar de una
  orden cancelada. Si la orden ya entregó algo, Cancelar **cancela lo que falta**
  (`OrdenController::cancelarLoQueFalta`): sale de la orden y la orden queda entregada.
  Lo que ya estaba hecho en el taller (pieza lista, sofá en retapizado) queda escrito en la
  orden y se avisa a los supervisores.
- **Devoluciones** (`POST /devoluciones`) solo de lo no entregado; lo que el cliente ya
  tiene va por Garantías o Cambiar producto. "Devolver la plata" pregunta inventario o merma.
- **Saldo a favor** (`SaldoAFavorController`): `POST /ordenes/{id}/devolver-plata`
  (supervisor, hasta `Orden::saldoAFavor()`; en una cancelada, todo lo pagado) deja un pago
  negativo `tipo=reembolso`; `GET /saldos-a-favor` (supervisor o facturación) alimenta la
  lista de Reportes → Cartera.
- PDFs: acta de entrega, orden de entrega, hoja de ruta.
- **Orden de entrega** (`GET /ordenes/{id}/orden-entrega`, `DespachoController::datosHojaEntrega`;
  cuerpo en `pdf/partials/hoja_entrega`). Lista solo lo que va en ESA entrega: con `?entrega=`
  lo cargado en ese viaje (si sigue abierta, recortado a lo que todavía se puede entregar,
  igual que `leerLineas`); con `?lineas=` lo marcado en la cola (revisado con
  `EntregaService::validarLineas`: lo del taller da 422); sin nada, lo listo
  (`entregablesDe`). Lo del taller o con la tela por definir sale en "Queda pendiente", con
  el motivo. Si nada está listo, lista lo que falta con un aviso rojo. `?formato=json` es la
  vista previa (`OrdenEntregaVistaPrevia.vue`), que se abre desde cada orden en Despacho (cola,
  rutas, activos) y desde el detalle de la orden, y descarga el PDF. `GET /despacho/{id}/ordenes-entrega`
  junta las de todas las paradas de una ruta, una por hoja. La fecha es la del viaje (o hoy, en
  Bogotá); trae el descuento de la orden y el flete para que la suma cuadre con el total.

### 6.9b Garantías (posventa)
`GarantiaController`, `GarantiaService`, modelo `Garantia`. Decisiones del dueño en `MEMORY.md` §2
(Garantías); lo que falta, en `docs/PLAN.md` §3.

- Lo que se daña **después de entregado** (las devoluciones son para lo que vuelve
  en el camión o se daña antes de salir). Se reporta por producto desde la orden
  (botón "Garantía"); el sistema calcula la vigencia del anexo y el plazo legal
  (15 días hábiles, con festivos: `Support/FestivosColombia`).
- Dictamen (gestiona producción o supervisor): **taller** (el producto se
  reactiva en la orden, su producción se reabre con pasos de arreglo marcados
  `garantia_id` y se vuelve a entregar con acta, sin descontar stock otra vez:
  `orden_items.cantidad_en_garantia`), **domicilio** (quién va y la visita),
  **otro igual** / **otro producto** (renglón nuevo apartado en la tienda que
  tenga libres o para fabricar; el de otro producto solo supervisor, con precio)
  o **devolver la plata** (supervisor; sale al recibir el producto como pago
  negativo `tipo=reembolso`, y lo devuelto deja de ser venta) o **no procede**
  (causal del anexo).
- Se cierra sola al entregar el arreglo o el reemplazo (`EntregaService`).
  Bandeja en Producción; las visitas propias en "Mis pasos".

### 6.9c Cambio de producto (no le sirvió)
`POST /ordenes/{id}/cambiar-producto` → `Services/CambioDeProducto`; pantalla
`components/ordenes/CambioProductoModal.vue` (Detalle de la orden → "Después de
entregada"). Solo supervisor.

- Para lo que el cliente **ya recibió** y no le sirvió (no se dañó: eso es
  garantía; lo que vuelve en el camión es devolución del conductor). Se devuelve
  lo que tiene en la casa (`cantidad_entregada`; en una orden `entregado`, todo;
  menos lo que esté en una garantía sin resolver), puede ser parte del renglón.
- En el mismo paso entra lo que se lleva, **uno o varios** (`items_nuevos`), montado
  como en Nueva orden: del catálogo (de cualquier tienda), para fabricar,
  personalizado, llevar a fábrica, diseño especial o mueble único. Lo que se
  fabrica nace con producción y avisa al taller. No acepta restauración en una
  venta, ni precio $0 en lo del taller (salvo obsequio), ni fecha pasada. Sin
  reemplazo ("lo decide después", solo con la orden `entregado`) la orden se reabre
  a `pendiente_anticipo` y el producto se agrega en Editar. El `reemplazo` viejo
  (uno solo) se sigue aceptando para apps abiertas sin recargar.
- **Cobrar la diferencia:** si la orden queda debiendo, la misma hoja pregunta "Paga ahora" o
  "Queda debiendo" (`components/ordenes/PagoDiferencia.vue`, también en el botón "Cambiar" de
  una orden en espera). Paga todo o una parte, hasta 4 medios, cada uno con comprobante, y la
  tienda que recibe. No hay otra forma de cobrar: después de guardar el cambio cada pago entra
  por `POST /ordenes/{id}/pagos`. Si el pago falla, el cambio queda y se abre "Registrar pago".
- **"Ya se lo lleva"** (`entregar_ahora`): lo nuevo que ya está hecho sale del inventario como
  entrega de mostrador; lo del taller queda pendiente. Sin marcarlo, queda por entregar.
- `Orden::recalcularTotal` no revive el descuento por efectivo ya perdido (misma regla de Editar).
- **Un solo formulario y una sola puerta:** `components/ordenes/FormularioProducto.vue`
  (+ `utils/itemNuevo.js`) lo usan este cambio, Editar orden y el botón "Cambiar" de
  cada producto; en el servidor todo pasa por `Services/AgregarItemsALaOrden`
  (`OrdenController::update` y `CambioDeProducto`). Un campo nuevo de producto se
  agrega ahí, no en una de las pantallas. Nueva orden tiene su propio formulario.
- **Qué pasa con lo devuelto** (`devuelto`): va a una tienda o a la fábrica/bodega
  (`GET /devoluciones/destinos`) o sale como merma; y llega **ya** (entra de una),
  **programado** (fecha) o **con la entrega del nuevo**. La orden cambia en el
  momento; lo programado queda en Despacho → *Por recoger*
  (`GET /devoluciones/por-recoger`, aviso a `acceso_despacho`) y entra al
  inventario solo al marcar "Ya llegó" (`POST /devoluciones/{id}/recibir`, se
  puede cambiar el destino ahí), o se reprograma (`PATCH /devoluciones/{id}/recogida`).
  Un diseño especial o personalizado no entra al inventario: queda anotado dónde
  está. Columnas en `devoluciones` (migración `2026_10_27_000001_recogida_de_devoluciones`).
- Lo devuelto deja de cobrarse (entero queda con `devuelto_en`; si es parte, se
  rebaja el renglón). El total se
  recalcula y lo pagado se queda: si lo nuevo vale más, la venta sube y debe la
  diferencia; si vale menos, queda a favor. La comisión sigue al valor
  (`sincronizarValorOrden`). Queda una `Devolucion` en estado `cambio` y el
  rastro en el hilo de la orden.

### 6.9d Agregar lo que se olvidó a una orden entregada (super admin)
`POST /ordenes/{id}/agregar-entregado` → `Services/AgregarProductoEntregado`; pantalla
`components/ordenes/AgregarEntregadoModal.vue` (Detalle de la orden → "Después de
entregada"). **Solo super admin** y solo con la orden en `entregado`. Editar orden
sigue sin dejar agregar productos a una orden que ya salió (para nadie).

- Para lo que el cliente **ya se llevó** y el vendedor no puso en la orden: el
  renglón nace con `cantidad_entregada = cantidad` y queda como una entrega directa
  más (`EntregaService::entregarEnMostrador`, motivo en `firma_omitida_motivo`), con
  el `entregado_at` de la última entrega de la orden (no mueve la fecha que mira
  Facturación). La orden sigue `entregado`.
- **Del catálogo, salió de una tienda**: se aparta y se entrega (`GarantiaService::apartar`
  + la entrega): baja `cantidad_disponible` de esa tienda (y variante/medida), con
  movimiento `salida`. Exige libres de verdad (`stockLibre`).
- **No salió del inventario** (del catálogo) u **Otro** (texto libre): `producto_unico`,
  no toca stock, no va al taller y no pide declaración. En una orden de restauración
  solo entra "Otro" (como restauración): ventas y restauraciones van separadas.
- Total con `Orden::recalcularTotal`, bonificación con `sincronizarValorOrden` (ya
  pagada: la diferencia se paga aparte). Historial (`item_nuevo_*`, `valor_total`),
  aviso de cambio de dinero a facturación y supervisores (`AvisoFacturacion`) y a
  quien vendió. Facturación: sin facturar, la factura sale con el renglón nuevo; ya
  facturada, la orden sale en "Con diferencias". Tests en `AgregarProductoEntregadoTest`.

### 6.10 Comisiones
`ComisionController` (el más complejo), `ComisionIndependientes`,
`AnticiposComision`, modelos `Comision`, `MetaTienda`, `TiendaAsesor`,
`TiendaReemplazo`, `Support/ReglasComision` (todas las cifras y opciones, con fecha), `ReglaComisionController`.
Explicación de negocio al día: [`docs/comisiones-como-funciona.md`](comisiones-como-funciona.md) (el
`explicacion_modulo_comisiones.txt` de la raíz quedó como histórico). Para los usuarios: Comisiones → Ayuda.

**Formato de los jefes en todos los Excel** (2026-11-25): `utils/excelFormatoJefes.js` pone primero una hoja por
tienda (órdenes + escalera como la plantilla de junio), RESTAURACIONES, FREELANCE y CUADRO; cada libro lo llama antes
de sus hojas (`hojasDeLosJefes`) con sus tarjetas (persona + tienda + mes). En los Excel no se dice "pool".

**FV2 sin quitar el IVA** (2026-11-25, regla `iva_en_fv2`, migración `2026_11_26_000002` desde 2026-10): `ReglasComision::fv2SinIva`.
En `enriquecer` la FV2 va entera para todos (`$fv2Entera`); en `libroDelPool` se juntan las FV2 que cuentan
(`ventas_fv2`) y `poolDe`/`desglosePool` agregan la línea `fv2` (la meta se mide con lo que vale);
`ComisionIndependientes::ivaDe` y el almacén igual. Listas lo explica con `cuenta.ventas_fv2`.

**Venta cancelada después de pagar** (2026-11-19): `Services/BonificacionCobradaDeMas`, llamado desde
`CancelacionDeOrden::alCancelar`. Saca la cuenta del mes (`resumenDelMes`) antes y después de cancelar
y a cada persona le anota lo que cobró de más como un anticipo (clave `demas:` en
`comision_anticipos`) que se descuenta solo en su próximo pago. En pool, a todo el equipo según sus
días; en 5 % directo, lo pagado por esa orden; en el bolsón de independientes, su parte. No aplica a
trimestrales. Finanzas no lo cuenta como salida de caja. Lo mismo cuando la orden **baja** de valor
después de pagarse: `sincronizarValorOrden` le baja el `valor_orden` también al renglón pagado (la meta
cuenta lo que vale hoy; `monto_comision` queda) y llama `alBajarElValor`; en 5 % directo se cobra la
proporción. Si sube, el pagado se queda y se abre un renglón pendiente con la diferencia (en pool, el
equipo cobra su parte del pool que creció; a un independiente, `ComisionIndependientes` saca la
`diferencia` por orden y `pagarIndependiente` la paga en un renglón propio). Listas trae
`cobros_de_mas` (cada descuento con su nota) y la pantalla y los Excel lo explican
(`cobrosDeMasTexto`).

**Cómo funciona hoy, en corto:** cada orden confirmada crea su comisión; la tienda con meta reparte un
pool por días entre su equipo, medido solo con ventas que tienen la mitad pagada; las demás cobran un %
fijo; las restauraciones van aparte; todo se cobra el día de pago si se cumplen las 3 condiciones.
Listas junta lo listo por persona y explica cada peso (`utils/explicarListas.js`); todo es personalizable
en Reglas. **Lo que sigue es el historial**: cada cambio con su fecha, su porqué y dónde quedó en el código.


- Al confirmar una orden se crean filas en `comisiones` (venta compartida = mitad
  para cada uno).
- **Tiendas con meta**: pool = (ventas con 50 % pagado − meta) ÷ 1,19 × 5 %,
  repartido entre el equipo de la tienda (`tienda_asesores_comision`) por días
  trabajados; reemplazos entre tiendas (`tienda_reemplazos`); periodicidad
  mensual o trimestral por tienda; cada tienda decide si comparte o es individual.
  Disponible el día 20 (o cierre de trimestre).
- **El avance de la meta es uno solo en toda la app**: lo que tiene el 50 % pagado
  (`ComisionController::avanceDeMetas()` → `cuenta` y `vendido`). Comisiones, Reportes
  (tarjeta de tienda), Estadísticas del vendedor y el asistente muestran la misma cifra,
  y aparte "+ $X vendido sin el 50 % pagado (todavía no cuenta)". No volver a sumar
  ventas para la meta por otro lado.
- **Independientes**: 5 % fijo (ver `MEMORY.md`).
- Pagos por persona (`pagar-listas`), deshacer pago, anticipos mensuales que se
  descuentan, bitácora de cambios, recalcular, y `comisiones:poner-al-dia` diario 06:30.
- **Cómo se pinta una orden** (2027-01-02, solo front): siempre con `components/comisiones/FilaOrden.vue` (antes eran 8
  copias distintas). En tarjeta angosta van número, valor y monto en un renglón y el cliente debajo, a todo el ancho; con
  espacio, el cliente va al lado del número. Mira el ancho de la tarjeta, no el de la pantalla. El cliente ocupa máximo dos
  renglones y las marcas bajan solas. La cuenta del trimestre va un mes por renglón, no en tabla.
- **Comprobante para firmar** (2026-12-24, sin migración): botón en cada tarjeta de Listas, en el recibo al
  pagar y en cada bonificación de Pagadas (`components/comisiones/ComprobantePago.vue`). Hoja carta con los
  meses que se pagan (bonificación, anticipos y abonos, a entregar), total en número y letras, lo que se le
  debía y lo que queda pendiente y las dos firmas con cédula (cabe en media hoja carta); opcional, las órdenes de cada
  mes. `GET /comisiones/comprobante` devuelve el HTML (vista previa en un iframe, que es lo que se imprime) o
  el PDF con `pdf=1`: una sola plantilla, `pdf/comprobante_bonificacion`. `Services/ComprobanteBonificacion`
  no calcula plata: sin `fecha` sale de `loQueHayPorPagar` (la `foto` que deja Listas al
  cargar, una hora en caché, evita repetir esa cuenta; deja de servir si a la persona se le paga o se le mueve un anticipo); con `fecha`, de los renglones pagados ese
  día y sus descuentos, así que sirve también para pagos viejos. Se puede hacer de cualquier mes, pero registrar
  el pago sigue siendo del más viejo al más nuevo. Tests al final de `ComisionesAtrasadasTest`.
- **Meses que se juntan por pagar tarde** (2026-10-15): la pestaña Listas trae todo lo
  que hay por pagar (`GET /comisiones/por-pagar`, `loQueHayPorPagar`): una tarjeta por
  persona con un bloque por mes, la fecha en que se debía pagar y la marca "atrasada"
  si su 20 ya pasó. "Pagar los N meses" (`POST /comisiones/pagar-meses`) paga del mes
  más viejo al más nuevo y devuelve un recibo por mes. Pagar un mes (o una comisión
  suelta) con un mes más viejo listo sin pagar se frena con 409 (`frenarSiHayMesesAnteriores`):
  los anticipos se descuentan "hasta el mes que se paga" y en desorden cambiaba lo que
  se entregaba. El aviso del 20 dice además lo que quedó sin pagar de meses anteriores.
- **Listas explica cada pago** (2026-11-04, sin migración): Listas pide
  `por-pagar?detalle=1` (lo mismo que el Excel) y, al abrir un mes de una persona, muestra
  "De dónde sale" (pool, su parte por días —"es poco porque estuvo pocos días"—,
  restauraciones, pendientes, anticipos) y la cuenta de la tienda (`CuentaDeLaTienda.vue`:
  el trimestre mes por mes o la meta y el reparto por días). Abajo, **Tiendas sin comisión
  en este pago** (`tiendas_sin_pago`: tiendas con pool del mes que toca o de su trimestre
  donde nadie cobra) con el porqué: no llegó a la meta y por cuánto, lo vendido sin la mitad,
  trimestre en curso o con deuda. Los textos salen de `utils/explicarListas.js`, que usa
  también el Excel de Listas. Si la persona vendió además en una de esas tiendas (Génesis en
  Circunvalar jul–ago antes de pasarse a Unicentro), su tarjeta lo dice con el porqué
  (`personas[].en_tiendas_sin_pago`). Cada bloque trae sus traslados y reemplazos del mes
  (`movimientos`: "estuvo por traslado del 27/08 al 31/08…") y la tienda sin pago, si cerró,
  `cerrada_en`. Solo entran tiendas sin pool del mes que toca (o del trimestre que toca, en
  las trimestrales). El Excel de Listas tiene la hoja **Sin comisión** con lo mismo.
  También dice (2026-11-04, pedido del dueño de no tener que pedir cada caso): por qué cobra
  individual (`motivo_individual`: la tienda no reparte, no tiene meta o no es del equipo), cada
  orden pendiente con cuánto le falta para la mitad (`ordenes_pendientes`), las sacadas del pool
  con su motivo (`ordenes_fuera_del_pool`), "no tiene ventas propias que cuenten" (parte del
  equipo), "no hubo pool, solo cobra lo de abajo", y quién vendió en cada tienda sin comisión
  (`tiendas_sin_pago[].vendieron`, también los que no tienen tarjeta). Cada orden marca
  "Compartida" y "Tarjeta −$X". **Una forma de pago nueva** va en
  `ComisionController::FORMAS_DE_PAGO` y en `FORMAS_EXPLICADAS` de `explicarListas.js` con su
  texto; `ExplicarListasCubreTodoTest` falla si no.
- **Excel de Listas para el día de pago** (2026-11-04, sin migración): hoja **Comprobantes** (una
  persona por página, vertical: lo que se le paga por mes, de dónde sale, cada anticipo y abono que
  se le descuenta —`personas[].anticipos_detalle`, `AnticiposComision::pendientesDeDescontar`, del
  más viejo al más nuevo— y espacio para firmar), hoja **Por cobrar** (las órdenes de todas las
  personas que no entran porque el cliente no ha pagado lo necesario, con lo que falta) y los tres
  libros listos para imprimir (`paraImprimir`: ajustados al ancho, títulos repetidos, pie con
  libro, página y fecha).
- **Los tres Excel** (2026-10-30, sin migración): el botón Excel abre una hoja para escoger
  (1) **Lo que se va a pagar** (el libro de Listas, todo o un mes), (2) **Un mes completo**
  (cualquier mes, entero, sin los filtros de la pantalla; opcional una persona;
  `utils/excelComisiones.js` con `vista: 'mes'`) o (3) **Cómo va el mes** (el mes en curso,
  ESTIMADO, `utils/excelComoVa.js`: tiendas contra la meta con lo que falta y cuánto sumar
  por día, órdenes que no cuentan con cuánto falta cobrar, lo estimado por persona). Antes
  era un solo botón que bajaba uno u otro según la pestaña. "Cómo va" usa
  `GET /comisiones/metas?avance=1` (vendido y lo que cuenta: `avanceDeMetas`, solo cuando se
  pide) y los campos `pagado_orden` / `valor_orden_entera` de cada renglón; no calcula plata.
- **Pagos pendientes de una tienda, un independiente o una persona** (2026-11-25, sin migración;
  usuario: "desde ahí la opción de enviarlo por persona o por tienda"): en las opciones "Una tienda o
  un independiente" y "Una persona" del botón Excel se escoge Bonificación del mes o Pagos
  pendientes. Es el mismo libro de abajo recortado en el navegador (`soloDe` en
  `utils/excelPendientes.js`; los totales y los meses atrasados se vuelven a sumar con lo que
  queda, nada se recalcula aparte): por tienda, solo sus meses (quien cubrió en otra sale con lo de
  esa tienda; un independiente nunca sale en una tienda); por persona o independiente, todo lo
  suyo. La lista de a quién mandárselo sale de los mismos datos (`opcionesDePendientes`); se piden
  una vez por hoja abierta. El archivo lleva el nombre (`..._decasa_el_eden_2026-11-25.xlsx`).
- **Excel "Pagos pendientes"** (2026-11-23, sin migración; usuario: "¿y si lo tengo con meses
  atrasados, o con algunos abonos y falta?"): segunda opción del botón Excel
  (`utils/excelPendientes.js`). Un estado de cuenta por persona: cada mes que toca pagar con la
  bonificación del mes, lo ya pagado de ese mes, lo que toca, lo que ya se le dio (anticipos y
  abonos, cada uno con su fecha) y lo que falta entregar, con los días de atraso; abajo lo que
  todavía no se puede pagar con el porqué (la mitad sin pagar, el día de pago, la meta, el mes en
  curso) y lo que ya no se va a pagar. Hojas: Resumen, Por persona, Todavía no (con las órdenes
  que el cliente tiene que terminar de pagar) y Anticipos y abonos. Sale de
  `GET /comisiones/pagos-pendientes` (`datosPagosPendientes`): `por_pagar` es
  `loQueHayPorPagar(null, true)` (lo de Listas, ahora con `pagado_mes` y `pendiente_mes` por
  bloque) y `todavia_no` las tarjetas del mismo `resumenDelMes` de cada mes con algo pendiente
  (12 meses hacia atrás) y de los que no llegan a su día de pago. Cada mes se calcula una sola vez
  (`loQueHayPorPagar` acepta el resumen ya calculado). No calcula plata. Tests en
  `ComisionesAtrasadasTest` (sección pagos pendientes).
- **Excel de una tienda** (2026-11-05, sin migración): cuarta opción del botón Excel, "Una
  tienda, para los vendedores" (`utils/excelTienda.js`). Pedido del dueño: escoger tienda y mes
  y mandárselo al equipo ("agosto de El Edén para Sebastián y Gladys"). Hojas: **La tienda**
  (lo vendido, tarjeta y franquicia, meta, pool, reparto por días con los reemplazos, tabla por
  persona: comisión del mes = ya pagado + listo + todavía no + no se paga, anticipos y lo que se
  entrega), **una hoja por persona** (en qué va y por qué, sus órdenes con tarjeta, base, IVA,
  comisión y estado de cada una), **Órdenes de la tienda**, **Por cobrar** y **Cómo se
  calcula**. Sale de `GET /comisiones/libro-tienda?mes=&tienda_id=` (`libroTienda`; sin
  `tienda_id` lista las tiendas con comisiones ese mes, sin la sede de independientes): las
  tarjetas de `resumenDelMes($mes, true)` de esa tienda + lo que se descuenta sacado de los
  bloques de `loQueHayPorPagar(null, true)` (los anticipos van del mes más viejo al más nuevo:
  mirado solo, el mes descontaría lo de otro). No calcula plata. Los textos están en
  `utils/explicarListas.js` (`explicacionDelMes`, `partesDelMes`, `estadoDeOrden`), junto a
  los de Listas y compartiendo `otrosCaminos` / `fueraDelPoolTexto`. "No se paga" = lo que
  espera solo la meta en un mes ya cerrado que no llegó (o un trimestre cerrado sin pool).
  Tests en `ComisionesAtrasadasTest` (sección libro de la tienda).
  **Independientes** (mismo día, pedido del dueño: "no pertenecen a tiendas"): la lista trae
  también a cada independiente con algo ese mes (`tipo: 'independiente'`) y
  `?independiente_id=N` devuelve su libro (`libroIndependiente`): su tarjeta del resumen, sus
  cifras de `ComisionIndependientes::delMes` (de sus ventas, del bolsón, listo, pagado) y el
  bolsón entero del mes con cada restauración y si ya entra. Hojas: la persona, Bolsón y Cómo se
  calcula (`explicacionDelIndependiente`). Test en `ReglasDeComisionTest`.
  **Una persona** (mismo día, pedido del dueño: quien cubrió media mes en otra tienda recibía
  dos archivos): opción aparte del botón Excel, `?persona_id=N` (`libroPersona`). Junta las
  tiendas donde tuvo algo ese mes, cada una con `datosLibroTienda` (la misma cuenta del Excel de
  la tienda, filtrada a esa persona; Listas se calcula una sola vez para todas), más un Resumen
  con el total. **En el Excel de cada tienda la persona sigue saliendo igual** (dueño: "si se le
  saca se confunde todo"). Un independiente va a su libro. Test en `ComisionesAtrasadasTest`.
- **Excel de Listas** (2026-10-28, sin migración): en la pestaña Listas el botón Excel baja
  "Comisiones por pagar" (`utils/excelListas.js`) en vez del libro del mes. Sale de
  `GET /comisiones/por-pagar?detalle=1`: la misma cuenta (`loQueHayPorPagar` →
  `resumenDelMes($mes, conDetalle: true)`), con más campos por orden (valor entero, pagado,
  medios de pago, tarjeta, franquicia; `ordenParaElExcel`), la cuenta del pool de cada
  tarjeta (`cuentaDeLaTarjeta`), lo que debía de anticipos al corte (`debe_al_corte`), el
  bolsón de los independientes y `tiendas` (la cuenta de cada tienda y mes, sin su lista de
  órdenes). Hojas: Resumen (por persona, por tienda, total general), Por persona (mes por
  mes, de dónde sale cada peso), Por tienda (meta, pool, reparto, trimestre, bolsón), Todas
  las órdenes (con filtro) y Cómo se calcula. El libro no calcula plata: los totales son los
  de la respuesta; la diferencia de redondeo del bolsón va en su propio renglón.
- **Abonos** (2026-10-19): dar una parte de una comisión ya lista y el resto después.
  Listas → "Registrar abono" (`POST /comisiones/abonos`, supervisor). Es un renglón
  `anticipo` de `comision_anticipos` con el mes de esa comisión y clave `abono:…`
  (`AnticiposComision::PREFIJO_ABONO`), así que la cuenta de anticipos lo descuenta sola
  al pagar. Tope: lo que falta por entregar de ese mes. Se quita (`DELETE
  /comisiones/abonos/{id}`) solo si no se ha descontado. En Finanzas cuenta en la caja
  del día en que se dio (`created_at`), no en el mes de la comisión. Sin migración.
- **Restauraciones esperan el 50 % pagado** (dueño, 2026-10-23): en tiendas (5 % aparte y
  reparto del equipo) y en el bolsón de independientes, igual que una venta. Antes se
  cobraban con solo llegar la fecha. Siguen sin IVA, sin meta y sin pool. `enriquecer`
  ($req50) y `ComisionIndependientes::delMes` ($estaLista, también las de almacenes).
- **Restauración de un independiente compartida con otra persona** (usuario, 2026-11-24):
  regla `restauracion_compartida_persona` (`mitad` = lo de antes, por defecto; `cinco_cada_uno`
  desde 2026-08: la migración `2026_11_25_000001_restauracion_compartida_con_persona` la puso desde noviembre y `2026_11_25_000002_restauracion_compartida_desde_agosto` la corrió a agosto y puso al día esas órdenes) y
  `pct_restauracion_compartida_persona` (5 %, por persona). Con `cinco_cada_uno` la orden no se
  parte: el bolsón la recibe entera (`ComisionIndependientes::mitadDelIndependiente`) y el
  covendedor tiene un renglón `origen = rest_compartida` con la restauración entera (sin el
  datáfono), en su tienda o, si no tiene, en la de la orden
  (`ComisionController::sincronizarRestauracionCompartida`, corre en `crearParaOrden` y al
  empezar `sincronizarValorOrden`). Ese renglón paga su % sin IVA, espera el 50 % y el día de
  pago, nunca la meta, y no entra a totales, pool ni repartos (está en `ORIGENES_REPARTIDOS`).
  Si el covendedor ya cobra del bolsón (otro independiente), no se le abre. Antes un
  covendedor sin tienda no cobraba nada y el bolsón recibía la mitad. Lo pagado no se toca; si
  la regla se prende en un mes en que el covendedor ya cobró su mitad, lo que falta sale como
  diferencia. No cambia: la restauración que sube alguien de tienda y comparte con un
  independiente (entra entera al bolsón; la tienda cobra sobre su mitad).
- **Quien ayuda en ventas sin ser de ventas** (usuario, 2026-11-25; migración
  `2026_11_26_000001_apto_para_compartir_ventas`, solo agrega `usuarios.apto_compartir_ventas`).
  En Trabajadores → ficha, a quien no es vendedor ni supervisor (conductor, taller): **Apto para
  ventas** (la columna vieja `apto_comisiones`, que antes no hacía nada; al prenderla la pantalla le
  abre Nueva orden y Órdenes) lo deja ser el vendedor de una orden, y **Apto para compartir
  ventas** lo pone en la lista de co-vendedor. `GET /asesores?con_ayudantes=1` (Nueva orden,
  Editar orden) los trae con `puede_vender` / `puede_compartir` / `ayuda_en_ventas`; sin el
  parámetro la lista es la de siempre (equipos de Bonificaciones). El servidor ahora revisa a
  quién se le pone una venta (`Usuario::puedeVender`) y con quién se comparte
  (`puedeCompartirVentas`, `OrdenController::porQueNoSeComparteCon`); antes aceptaba a cualquiera.
  En bonificaciones (`ComisionController::esAyudanteDeVentas`: rol que no es vendedor ni
  supervisor y no independiente, ventas desde `CORTE_AYUDANTES` = 2026-11-26): **no tiene tienda**.
  Su renglón se abre siempre (antes, sin tienda, no se le abría y su mitad no la cobraba nadie) con
  la tienda a la que cuenta la venta, solo para que salga ahí en Listas; cobra `sin_meta_5`
  (÷ 1,19 × 5 %, `pct_individual`, la mitad pagada y el día de pago); una restauración, su 5 % sin
  esperar la meta. **Lo suyo no suma a la meta ni al pool** (`sinAyudantes` en los totales, el
  libro del pool y las restauraciones que ayudan), para no pagar dos veces. Se mira el rol de hoy,
  no la marca: apagarla no cambia lo vendido. Listas lo explica (`motivo_individual =
  ayuda_en_ventas`). Tests en `AyudanteDeVentasTest`.
- **Órdenes fuera del pool** (2026-10-23, dueño, por la conciliación de Norte): un
  supervisor con acceso a comisiones marca una orden con motivo (detalle de la orden →
  Comisión; `PATCH /comisiones/ordenes/{id}/fuera-del-pool`). No suma a la meta ni al pool
  y no paga comisión a nadie; sigue siendo venta para lo demás. Columnas
  `ordenes.fuera_del_pool(_motivo/_por/_at)` (migración `2026_10_31_000001`, solo agrega).
  Toda consulta que suma ventas para comisiones pasa por `Orden::sinLasFueraDelPool`
  (totales de `cargarTotales`, `totalesQueCuentan`, `libroDelPool`, independientes);
  `enriquecer` la deja en $0 con forma `fuera_del_pool`. Con una comisión pagada no se puede.
  Al marcar se pide un recálculo. Tests en `OrdenFueraDelPoolTest`.
- **Ayuda** (`/comisiones/ayuda`, `AyudaComisionesView`, 2026-10-15): explica el módulo
  en todos los casos (pool, individual, compartida, restauraciones, independientes,
  almacén, tarjeta, FV2, trimestrales, reemplazos, cuándo queda lista, pago, atrasados,
  anticipos, preguntas). Solo reglas y ejemplos, sin datos ni nombres
  (2026-12-28; de las reglas distintas, solo las propias o de su tienda): la abre cualquiera con
  sesión (botón Ayuda en Comisiones y enlace en las estadísticas del vendedor).
  **Si cambia una regla de comisiones, cambiar también la ayuda.**
- Datáfono: lo pagado con tarjeta/Addi descuenta la franquicia del comisionable.
- **Reglas en un solo sitio** (2026-10-27, Fase 0 de las reglas personalizables):
  el cálculo ya no tiene cifras propias (5 %, ÷ 1,19, 5,5 %, 50 %, día 20, la mitad de una
  compartida, el bolsón…); las pide a `App\Support\ReglasComision::valor($clave, $mes, $tienda,
  $persona)`, que hoy devuelve el valor de siempre. **Una cifra nueva de comisiones va al
  catálogo, no suelta en el código**, y se pide con el mes de la venta (no el de hoy). Dentro
  de SQL, con `ReglasComision::sql()` (literal, nunca `?`). La lista de medios con franquicia
  de comisiones es la regla `franquicia_metodos`; `Orden::METODOS_CON_FRANQUICIA` sigue siendo
  la de descuentos y Finanzas.
- **Reglas con fecha** (2026-10-27, Fase 1, migración `2026_11_02_000001_reglas_de_comision`):
  `comision_reglas` guarda cambios "desde tal mes" para todos, una tienda o una persona (gana
  la más específica; nulo en tienda/persona = vuelve a la de arriba). Cada comisión se calcula
  con lo que regía en su mes de venta; al pagar se guarda `comisiones.reglas_usadas`. Las ve
  quien tiene Comisiones; las cambia solo quien tiene `usuarios.acceso_reglas_comision`
  (permiso que solo da quien ya lo tiene). Hacia un mes pasado solo sin pagos y con
  confirmación. `ReglaComisionController` (`GET/POST /comisiones/reglas`,
  `DELETE /comisiones/reglas/{id}`, `POST /comisiones/reglas/simular`); cada cambio va a la
  bitácora y pide un recálculo. Pantalla: Comisiones → Reglas (`ReglasComisionView`), con
  simulador (corre el resumen del mes en una transacción que se deshace: no guarda nada).
  El permiso se da en la ficha del trabajador, bajo "Acceso a comisiones".
- **Repartos escogibles** (2026-10-27, Fase 4, sin migración): además de cifras, hay reglas de
  tipo opción con lo de siempre por defecto: cómo se cobra el bolsón (cada uno completo / se
  reparte) y quién entra, el pool por días o en partes iguales, la restauración en partes
  iguales o "quien la hizo primero" (con su parte), restauraciones que cuentan como ventas en
  una tienda (suman a meta y pool, ya no se pagan aparte), no arrastrar la deuda trimestral, y
  la parte de la compartida por tienda o persona. Decisiones del dueño en `MEMORY.md` §2 y §3
  (Comisiones personalizables); las que faltan, en `docs/PLAN.md` §6.
- **Cómo cobra quien reemplaza** (2026-10-29, sin migración, apagado por defecto): regla
  `reparto_reemplazo` (por tienda) con "Entra al pool por días" (lo de siempre) o "Un porcentaje
  de lo que vendió" (`pct_reemplazo`, por tienda o persona). Con la segunda, decidido por el
  dueño: solo los reemplazos (no los traslados ni el equipo); lo que vendió entre el desde y el
  hasta del reemplazo se paga con ese porcentaje (forma `reemplazo_ventas`, con el 50 % pagado y
  el día de pago de siempre) y **no suma a la meta ni al pool**; quien faltó pierde esos días y su
  parte se reparte entre los que estaban. Quien cubre tampoco entra ese día al reparto de las
  restauraciones ni de lo que deja un independiente. Dónde: `TiendaReemplazo::cobraPorSusVentas`
  (`pesosDelMes`, `equipoElDia`) y `ComisionController::idsDeReemplazoPorVentas` (sale de
  `cargarTotales`, `totalesQueCuentan` y `libroDelPool`; `enriquecer` la paga). Sin esa regla
  puesta en ninguna parte no se hace ni una consulta más.
- **Textos que leen las reglas** (2026-10-27, Fase 3, sin migración): la Ayuda, el desglose,
  los totales de la tienda, el detalle de cada comisión, el Excel y el asistente dicen el
  porcentaje, el divisor del IVA, el día de pago y el reparto que rigen, no "5 %" fijo. Salen de
  `GET /comisiones/reglas/vigentes` (general + excepciones del mes; sin Comisiones, solo la
  general) y `utils/reglasComision.js` en la app. Un texto nuevo de comisiones con una cifra
  de regla se escribe con esas funciones, no a mano.
- **Pool por tramos y bono** (2026-10-27, pieza 8, sin migración, apagado por defecto): en una
  tienda **mensual** el pool puede ir por tramos que suman (cada tramo paga su % sobre lo que cae
  en él; el primero empieza en la meta) y llevar un bono fijo para el equipo encima, el mes que
  llega a la meta. Reglas `formula_pool`, `tramos_pool`, `bono_meta`; cálculo en
  `ComisionController::poolDe` / `desglosePool`. Las trimestrales no: su deuda se guarda en
  pesos de pool.
- **Lo del equipo que todavía no cuenta** (2026-12-26, sin migración): cada tarjeta muestra solo
  las ventas de esa persona, así que `ComisionController::conLoQueFaltaPorEntrar` le agrega a
  quien reparte pool `ordenes_equipo` (ventas de los compañeros sin la mitad pagada, y las que
  alguien compartió con la tienda, `ComisionIndependientes::abonadoPorEntrar`), `le_suma` en cada
  una y en las propias, y `falta_por_entrar` (cuánto sube si entran todas: se calcula junto,
  porque sin meta una sola puede no alcanzar). Lo pintan Listas y Resumen con
  `components/comisiones/PorEntrarDelEquipo.vue`. Solo informa: no cambia ningún monto. En una
  trimestral van sin cifra.
- **En Listas cada uno ve las órdenes de toda la tienda** (2026-12-30, sin migración): el pago del pool se
  cuelga solo de las ventas propias de cada uno (los `portadores` de `libroDelPool`), así que `monto_comision` de un
  renglón **no** es lo que esa orden da. `ComisionController::conLasOrdenesDeLaTienda` (solo con `detalle=1`) arma
  aparte `cuenta_tienda`: todas las ventas que cuentan (`libro['cuentan']` más las compartidas con la tienda), con
  `es_suya`, `de` (los compañeros), `valor` (suman las ventas que cuentan) y `aporte` (a prorrata del valor; suman
  exactamente su `parte`). `parte − ya_pagado − espera = por_pagar`. En el bloque va como `cuentas_tienda`, una por mes:
  lo de un mes ya pagado trae la lista de ese mes y marca lo que `entro_despues` de pagarle. Lo pinta
  `components/comisiones/OrdenesDeLaTienda.vue`; restauraciones y lo demás que no va por el pool sale debajo,
  "Aparte", con quién la vendió (`vendio`). El Resumen, los Excel y el comprobante siguen con las órdenes de cada uno.

### 6.11 Costos de fabricación y cotizador IA
`FichaTecnicaController`, `MaterialController`, `ConfiguracionCostosController`,
`ConsultaCostoController`, `PrecisionCotizadorController`, `PrecioItemController`,
`AgentController` + `AgentService` + `Services/Costos/*`.

- **Fichas técnicas** (~306): receta real de cada mueble por secciones
  (esqueletería, tapicería, corte y costura, carpintería), con materiales y mano
  de obra (horas × tarifa de `salarios_cargo`, `tarifas_proceso`).
- **Conectado con Inventario** (2026-11-06, `Services/Costos/RecetasDeProductos`,
  `GET /fichas-tecnicas/productos`): el producto se crea una vez, en Inventario, y sale en
  Costos → Productos con su foto, categoría y precio. Sin receta queda **"en espera"**
  (no se crean fichas vacías: el cotizador, Márgenes y Finanzas no deben ver fichas en $0).
  La ficha que se crea desde el producto nace enlazada (`producto_id`) con su nombre y la
  categoría del cotizador que corresponda (`categoriaParaFicha`: "Sofás" → SOFAS); la foto
  no se copia, se muestra la del producto. **Medidas (versiones)**: cada opción de un tipo de
  variante que cambia el precio (la cama de 1.40, la de 1.60) lleva **su propia receta**
  (`fichas_tecnicas.variante_config_id`, migración `2026_11_09_000001`), porque no todas
  cuestan lo mismo (usuario, 2026-11-06). La que no la tiene está en espera: el producto sale
  `incompleta` ("faltan N") hasta completarlas. Se arma rápido copiando la de otra medida
  (`duplicar` con `producto_id` + `variante_config_id`). La receta general (sin versión) de un
  producto con medidas es opcional: plantilla y referencia del cotizador; no es el costo de
  ninguna medida y no lleva margen (`producto_con_medidas`, `producto_precio` null en la lista). **Una sola receta por producto y versión**
  (`validarLugar`, 422). Márgenes compara la receta de una versión con el precio de esa
  versión. Las fichas sin producto (o de un producto apagado) salen en "Fichas sin
  producto" con sugerencia del producto y la medida a los que se parecen (palabras del
  nombre + categoría + medida "1,40"). El cotizador, con `producto_id`, usa la receta
  enlazada antes que buscarla por nombre (`AgentService::recetaDelProducto`). "Ficha
  suelta" sigue existiendo para muebles de referencia que no son productos.
  **Cualquier variante se puede enlazar** (2026-11-10, pedido del usuario: "si me sale el producto,
  que también me salgan sus variantes para elegir"): el buscador "Vincular producto" y el panel del
  producto muestran todas las opciones de sus tipos de variante, no solo las de tipos marcados
  "cambia el precio" en Inventario (esa marca casi nunca está puesta). Solo las de tipos que cambian
  el precio son **medidas requeridas** (cuentan en "faltan N" y dejan el producto en espera); las
  demás salen "opcional" y no cambian su estado (`versiones[].requerida`).
  Al guardar una ficha, el precio de lo enlazado lo pone el servidor (`Support/PreciosVigentes`).
  **Importados y comprados** (2026-11-10, pedido del usuario: "omitir productos importados que no
  sabemos sus costos"): en el panel del producto, "¿No se fabrica aquí?" → *Es importado* / *Se
  compra hecho* con nota opcional (`PUT /fichas-tecnicas/productos/{id}/origen`, `origen` null lo
  devuelve). Se guarda en `productos_no_fabricados` (migración `2026_11_10_000002`, tabla aparte
  para no tocar `productos`, que leen los agentes). Estado `no_fabricado`: no cuenta en "En
  espera", no sale en "Todas" sino en su filtro "Importados y comprados", y no se le sugieren
  fichas sueltas. Sus recetas, si tenía, no se borran.
  **Al vincular una ficha con un producto** (pedido del usuario, 2026-11-06;
  `RecetasDeProductos::camposAlVincular`): la ficha toma el nombre del producto en mayúscula
  (con la medida si es de una versión: "CAMA BALI 1.40"), el nombre que tenía queda en
  `fichas_tecnicas.descripcion` (migración `2026_11_09_000002`; solo la primera vez, para guardar
  el del Excel) y se le quita la foto propia para que se vea la del producto (si el producto no
  tiene foto, se queda con la suya). Al desvincular conserva el nombre y, si no tenía foto, se
  queda con la del producto. Mientras esté vinculada el nombre no se edita en Costos: renombrar
  el producto en Inventario renombra sus recetas (`Producto::booted`). El cotizador indexa
  también la descripción; el buscador de fichas busca en ella.
- **Mano de obra por trabajo** (2026-11-11, pedido del usuario: "esqueletería… no tienen un costo
  fijo ni calculable"): en Tarifas → "Mano de obra por trabajo" se crean los tipos (Esqueletería,
  Carpintería, Tapicería, Corte y costura, Pintura y lacado vienen de arranque; tabla
  `tipos_mano_obra`, migración `2026_11_11_000002_tipos_de_mano_de_obra`, `TipoManoObraController`,
  `/costos/tipos-mano-obra`). Al agregar mano de obra a una ficha, el panel muestra arriba "Por
  trabajo": se escoge uno y se escribe el costo en ese mueble (renglón `es_mano_obra`, `cantidad` 1,
  unidad "trabajo", `ficha_tecnica_items.tipo_mano_obra_id`). Ese costo es el escrito: ni Tarifas ni
  `PreciosVigentes` lo cambian (solo tocan lo enlazado a un trabajo de Tarifas o a un material).
  Renombrar el tipo cambia el nombre de sus renglones, no el costo; uno usado no se borra, se
  archiva (deja de ofrecerse). Abajo sigue "De Tarifas" (oficio × horas, se recalcula solo).
- **Materiales** (~314) con unidad normalizada, historial de precios, duplicados marcados.
  **Reemplazar en fichas** (2026-11-10, pedido del usuario: "creo un material nuevo para
  reemplazar otro en algunos productos, sin ir producto por producto"): en Materiales, el botón
  ⇄ de un material en uso (o "Reemplazar por otro material en fichas…" al editarlo) muestra las
  fichas donde se usa; se marcan las que se quieren, se escoge el nuevo y
  `POST /materiales/{id}/reemplazar` (`reemplazar_con_id`, `fichas`) les pasa ese material con la
  misma cantidad (nombre, unidad y precio del nuevo) y recalcula su costo. Las no marcadas y el
  material viejo quedan como estaban. La cantidad no se convierte: la pantalla avisa si la unidad
  es otra. Mismo permiso que editar materiales (`acceso_costos` o ebanista).
  Al abrir un material sale **"Dónde se usa"** (`GET /materiales/{id}/usos`): cada ficha con la
  cantidad, la sección y lo que cuesta ese material en ella; tocarla abre la ficha. Antes solo
  se veía entrando a Eliminar (pedido del usuario, 2026-11-10).
  **Colores** (2026-11-10, pedido del usuario: "un color que represente cosas, por ejemplo falta
  actualizar el precio"): cada material puede llevar una marca de color (`materiales.color`,
  migración `2026_11_11_000001_color_en_materiales`; 6 colores fijos en `Support/ColoresMaterial`).
  Lo que significa cada color se escribe en Materiales → "Editar colores"
  (`GET/PUT /materiales/colores`, `configuracion.materiales_colores`; de fábrica rojo = "Falta
  actualizar el precio", ámbar = "Por revisar", verde = "Precio al día"). La lista filtra por color,
  el Excel trae la columna, y en la ficha cada ítem de un material marcado muestra su color y su
  significado (`items.material:id,color`).
- **Cotizador** (`POST /calcular-precio-item` y tool `cotizar_fabricacion` del chat):
  `FichaRetriever` (embeddings) → `BomBuilder` (LLM arma receta con IDs y
  cantidades, ve la foto en `detail:high`) → `CostoCalculator` (precios de la BD)
  → `SanityChecker` (marca `requiere_revision`) → `FewShotProvider` (aprende de
  correcciones del ebanista en `estimados_ia`).
- **Consultas de costo**: el vendedor pregunta el precio de un personalizado al
  ebanista/supervisor (chat + desglose + margen); la respuesta alimenta el aprendizaje.
  Quien preguntó recibe el precio; el desglose y la ganancia, solo quien ve costos (§7).
  **Bajar ese precio** (usuario, 2026-12-26), en `Services/RebajaDeConsulta`: mientras el cliente no acepta, quien preguntó lo
  baja solo hasta un tope (Gestión → Ajustes → Ventas, `tope_rebaja_consulta`, 5 % de fábrica; 0 = siempre con aprobación).
  Se cuenta sobre lo que respondió fábrica: varias rebajas no se suman. Más que eso va por `SolicitudCambio`
  (`cambios_orden.precio_consulta`) y al aprobarla se aplica con `ajustarPrecio`, no con Editar orden, que confirmaría la
  venta sin firma ni anticipo. Aceptado el precio, quien no es supervisor lo pide desde Editar orden. Antes se podía bajar
  hasta 99 %, o a $0 con el precio exacto, sin que nadie supiera. Pruebas al final de `SolicitudCambioTest`.
- **Precisión IA** (pestaña en Costos): error medio, sesgo y % dentro de ±10 %.
- Benchmark: `php artisan cotizador:benchmark`.
- **Las 13 mejoras** (usuario, 2026-12-04; migración `2026_12_05_000001_mejoras_del_modulo_de_costos`,
  solo agrega). Con los valores de fábrica no cambia ninguna cifra.
  1. **Costo por medida** (`Services/Costos/CostoDeItem`): Finanzas (`CostoProduccion`,
     `RentabilidadTiendas`) y "Qué fabricar" toman la receta de la medida vendida
     (`orden_items.combo_config_id` = `fichas_tecnicas.variante_config_id`), si no la general y
     por último el promedio. Antes, el promedio de todas.
  2. **Costo congelado por venta**: `OrdenItem` (hook `creating`) guarda `costo_unitario`,
     `costo_materiales_unitario` y `costo_ficha_id`. Una cotización o un borrador que pasa a venta
     se vuelve a congelar con el costo de ese día (`Orden::updated`). Una consulta de costo
     respondida congela lo del ebanista. Son campos `$hidden`: no viajan con la orden. Se ven en
     Márgenes → **Lo vendido** (`GET /costos/margen-ventas`); lo vendido antes sale "estimado".
  3. **Historial del costo** de cada receta (`ficha_costo_historial`): todo pasa por
     `FichaTecnica::recalcularVarias` (motivo y quién). Se ve en la ficha (`GET /fichas-tecnicas/{id}/historial`).
  4. **Historial de tarifas** (`tarifa_hora_historial`): guardar Tarifas dice cuántas recetas
     movió y cuánto.
  5. **Compras → Materiales**: al marcar comprado, quien tiene Costos (o el ebanista) puede
     enlazar el material y poner su precio = precio ÷ unidades (`PrecioDeMaterial::aplicar`, la
     misma puerta que editar el material). Sin Costos da 403.
  6. **Desperdicio e indirectos** (`Support/AjustesCostos`, Tarifas → Ajustes generales):
     desperdicio % sobre materiales (cada receta puede tener el suyo,
     `fichas_tecnicas.pct_desperdicio`) e indirectos % sobre todo. De fábrica 0 %. Cambiarlos
     recalcula todas las recetas (`PUT /configuracion/costos/extras`).
     costo_total = materiales + desperdicio + mano de obra + indirectos.
  7. **Unidades distintas**: un renglón cuya unidad no es la del material sale marcado (chip
     "unidad"). Solo avisa, no cambia el estado.
  8. El **cotizador conoce la mano de obra por trabajo** (`tipos_mano_obra`). La IA dice qué
     trabajo y cuántos; el precio es el promedio de ese trabajo en las recetas reales. También
     suma desperdicio e indirectos.
  9. **Consulta → receta**: el desglose del ebanista puede usar materiales del catálogo
     (`consulta_costo_desglose.material_id`). "Guardar como receta en Costos"
     (`POST /consultas-costo/{id}/items/{itemId}/receta`) crea la ficha, opcionalmente del producto.
  10. **Restauración, Fase 1b**: la IA arma la receta de UNA pieza y el código la cobra. La venta
      sugerida es costo × `factor_venta_restauracion` (Tarifas, de fábrica 1,8).
  11. **Excel** de productos con costo y margen (Productos) y Excel/imprimir de una receta.
  12. **Simulador** (pestaña): "si la espuma sube 10 %…" (`POST /costos/simular`, solo lee).
      Dice cuánto sube cada receta y cuáles quedan con margen bajo o a pérdida.
  13. **Archivar en vez de borrar**, recetas y materiales (`archivada_at` / `archivado_at`; un
      material archivado queda `activo = false` y sigue en sus recetas). Se devuelven desde
      "Archivadas" / "Archivados". Toda lectura de costos usa `FichaTecnica::vigentes`.
- **Copiar la receta a otra medida ajustando cantidades** (usuario, 2026-12-04: "se usan los mismos
  materiales pero más grande o más pequeño"; migración `2026_12_06_000001_copia_ajustada_de_recetas`,
  solo agrega `fichas_tecnicas.copia_de_id` y `copia_pct`).
  - **Dónde:** en el producto (Costos → Productos), "Copiar de…" abre la hoja `CopiarReceta.vue`.
  - **Origen y %:** se escoge de qué receta copiar (otra medida o la general) y un %. Si los
    nombres de las medidas traen números, el % se sugiere solo: por el área si las dos traen las
    mismas medidas, si no por la primera (1.40 → 1.60 = +14,3 %).
  - **Qué cambia:** cada renglón dice si cambia con la medida. De entrada los materiales sí y la
    mano de obra no, y se cambia por renglón (las patas no crecen).
  - **Redondeo:** lo que se cuenta por unidades (und, par, juego, lámina, hoja…) se redondea hacia
    arriba.
  - **A mano:** cualquier cantidad se puede escribir a mano.
  - **Antes de crear:** se ve el costo y el margen contra el precio de esa medida.
  - **"Hacer también":** crea las demás medidas en espera con los mismos renglones marcados, cada
    una con su %.
  - **Servidor:** `POST /fichas-tecnicas/{id}/duplicar` recibe `pct` y `cantidades` (id del renglón
    de origen ⇒ cantidad). El precio lo pone el servidor desde el catálogo, nunca la pantalla.
  - **"Volver a copiar de X":** sale en la medida que se copió. Usa `reemplazar` y cambia los
    renglones de la MISMA receta, así siguen su historial, lo vendido congelado y el enlace. Marca
    como "no cambia" lo que la vez pasada quedó con la cantidad de la principal. Lo corregido a
    mano en esa medida se pierde, y la hoja lo advierte.
- **Pasar a Inventario** (usuario, 2026-12-04: "si yo creo una ficha, que tenga la opción de exportarla
  para inventario con su precio de venta"; sin migración). Es el camino al revés de vincular.
  - **Dónde:** botón en una ficha sin producto (detalle de la ficha y lista "Fichas sin producto").
    Abre la hoja `PasarAInventario.vue`. Lo ve quien tiene Costos **y** `edita_catalogo`; el
    servidor revisa lo mismo (403 sin el permiso de catálogo).
  - **Producto:** nombre (el de la ficha sin mayúscula sostenida; con medidas, sin la medida),
    categoría escogida de las que hay o una nueva (el servidor la escribe como ya existe:
    "sofas" → "Sofás"), foto (la de la ficha o una nueva), descripción, medidas y material.
    Nace **activo** (decisión del usuario): Elena ya lo puede ofrecer.
  - **Precio de venta:** ganancia en % sobre el costo o precio directo; uno sigue al otro y se ve
    el factor con el color del margen. De entrada, el factor de Tarifas, redondeado a miles hacia
    arriba. El costo nunca se usa como precio.
  - **Tiendas:** las escogidas, con stock en 0 (también por cada medida).
  - **Medidas (opcional):** un tipo que cambie el precio (uno que ya existe o uno nuevo) y sus
    opciones (las que falten se crean, las apagadas se prenden). Cada una con su precio y su
    receta: esta ficha (solo una), una copia de esta con % (materiales sí, mano de obra no, con las
    cuentas de `copiaAjustada.js`, las mismas de "Copiar a otra medida"), otra ficha suelta o
    ninguna (queda en espera). Si ninguna usa esta ficha, queda de receta general. El precio del
    producto es el de la medida más barata.
  - **Servidor:** `POST /fichas-tecnicas/{id}/a-inventario` (`FichaTecnicaController::aInventario`),
    todo en una transacción; las fichas se enlazan con `camposAlVincular` (toman nombre y foto del
    producto). Solo productos nuevos: cambiar el precio de uno que ya existe sigue en Inventario.

**Existencias de materias primas** (2026-12-22, auditoría ERP Fase 2; Costos → Materiales →
Existencias). Decisiones del usuario: solo llevan existencias los materiales que se marquen
(`materiales.lleva_existencias`); el costo es el **promedio ponderado** de lo comprado
(`costo_promedio`; las recetas siguen con `precio_unitario`, el de la última factura); Telas y los
módulos clonados de Telas siguen aparte; y el taller descuenta solo, con interruptor.
- **Una sola puerta:** `Services/Materiales/MovimientoMaterial` (entrada, salida, conteo, consumo).
  Cada movimiento queda en `material_movimientos` con su costo, el saldo y el promedio que dejó.
  Las existencias pueden quedar en negativo (falta comprar o contar); nunca frenan una venta.
- **Compras:** marcar comprada una compra enlazada a un material que lleva existencias le entra la
  cantidad con costo = precio ÷ cantidad (`CompraController::marcarComprado`).
- **Producción** (`Services/Materiales/ConsumoMateriales`, la misma idea que `ConsumoTelas`, con
  sus mismos ganchos): al mandar al taller (orden confirmada o editada, "Producir" para la Reserva) se
  **aparta** (`materiales.apartado`, `material_reservas`) lo que dice la receta × cantidad; al
  terminar (listo, entregado o entra a la Reserva) se **descuenta**; si se cancela o entra a
  Prefabricados, se **suelta**. La receta es la de `CostoDeItem` (congelada en el renglón o la de la
  medida vendida o la general; el promedio de varias no cuenta). Solo renglones enlazados a un
  material que lleva existencias; la mano de obra no. Un cambio de tela (retapizar) no aparta.
- **Interruptor** `configuracion.materiales_consumo_auto` (de fábrica apagado; lo cambia un
  supervisor). Apagarlo suelta lo apartado; prenderlo no aparta lo que ya estaba en el taller.
  Entradas, salidas y conteos a mano funcionan siempre (salida y conteo piden motivo).
- **API:** `GET /materiales/existencias`, `PATCH /materiales/{id}/existencias` (llevarlas o no y el
  mínimo; no se dejan de llevar con material apartado), `GET|POST /materiales/{id}/movimientos`,
  `PUT /materiales/consumo-automatico`. Quien maneja Materiales (`acceso_costos` o ebanista).
- Tests en `ExistenciasDeMaterialesTest`.

### 6.12 Chat de IA (asistente)
`AgentChat.vue` → `POST /agent/chat`. GPT-4o con tools sobre los datos reales:
fichas, comisiones, inventario, variantes, telas, promociones, órdenes, producción,
garantías, ventas (`analisis_ventas`), qué fabricar (`recomendar_fabricacion`),
clientes, trabajadores, reportes, caja, interesados y finanzas.
Las cifras de costo salen del motor determinístico, nunca del modelo.

**Permisos (actualizado 2026-10-26)** — una sola regla en
`Services/Asistente/PermisosAsistente`, con los mismos permisos de las pantallas:
- El chat es solo de supervisores y vendedores (la API ahora también lo exige).
- A cada persona solo se le mandan al modelo las herramientas que puede usar, y
  `ejecutarTool` lo vuelve a revisar. Comisiones: `acceso_comisiones` (sin él, nada:
  ni lo suyo ni las reglas). Finanzas: `acceso_finanzas`. Fichas
  técnicas: `acceso_costos`. Interesados: Reportes o `acceso_redes`. Reporte de
  ventas/vendedores de la empresa: Reportes (`Usuario::veReportes`).
- El prompt se arma por partes: las reglas de un tema solo van si tiene el permiso, y
  le dice qué módulos no tiene para que no improvise.
- Las órdenes salen con `Orden::visiblesPara` (antes: solo `vendedor_id`).
- Negar es solo para los módulos de esa lista. Lo demás (p. ej. "¿dónde están los
  catálogos?") se responde: el prompt trae el mapa del menú, y `consultar_catalogos`
  da los enlaces (`/c/{slug}` y `/catalogo/{categoria}`). Antes, sin herramienta, el
  modelo le decía a un supervisor que no tenía acceso (2026-10-26).
- El chat (`AgentChat.vue`): temas del inicio según los permisos de la persona,
  enlaces que se tocan, copiar/compartir, reintentar, y la conversación se guarda en
  `sessionStorage` por usuario. La IA termina cada respuesta con una línea
  `>> pregunta | pregunta` que la pantalla quita y muestra como botones (si se cambia
  ese formato en el prompt, cambiar `separarSugerencias`).
- **Una herramienta nueva hay que agregarla en `PermisosAsistente`** (falla
  `AsistenteIaTest::test_cada_herramienta_definida_tiene_su_permiso` si no).

**Guiar en el programa (2026-12-03)** — pedido del usuario: a "necesito subir una venta" el
asistente daba pasos genéricos ("verifica la conexión a la base de datos"). Ahora:
- `Services/Asistente/GuiaDeLaApp`: lista cerrada de pantallas (clave = nombre de la ruta de
  la app, o `perfil-<sección>`), cada una con para qué sirve, sus **pasos reales** y su regla
  de permiso, la misma de `puedeAbrir` del router (Bonificaciones y su Ayuda van con
  `acceso_comisiones`, aunque la ruta de la Ayuda la abra cualquiera).
- Herramienta `guiar_en_la_app` (`pantalla` = enum solo con lo que la persona puede abrir;
  al ejecutar se vuelve a revisar). Devuelve los pasos y deja una acción `{tipo:'ir',
  pantalla, titulo, pasos}`. `AgentService::responder()` devuelve `respuesta` + `acciones`
  (`chat()` sigue dando solo el texto). El prompt ya no trae el menú fijo: trae solo las
  pantallas de esa persona (`GUIAR EN EL PROGRAMA`) y, si la app manda `pantalla_actual`,
  dónde está ahora para seguir guiándola ("¿y ahora qué?").
- `AgentChat.vue`: `PANTALLAS_DEL_ASISTENTE` traduce la clave a la ruta (el modelo nunca da
  direcciones) y el botón "Ir a …" solo sale si `puedeAbrir` lo deja. Al tocarlo navega,
  cierra el chat y deja una **guía** abajo (paso N de M, anterior/siguiente, Preguntar,
  Volver ahí), guardada en `sessionStorage` por persona. Si ya está en esa pantalla: "Ya
  estás aquí · ver la guía". Cada petición manda la pantalla actual.
- **Una pantalla nueva** para el asistente: agregarla en `GuiaDeLaApp::PANTALLAS` (con su
  regla en `puedeAbrir`) **y** en `PANTALLAS_DEL_ASISTENTE`. Si cambian los pasos de una
  pantalla, cambiar su texto ahí. Tests al final de `AsistenteIaTest`.

**Análisis** — `analisis_ventas` llama a los mismos métodos de `StatsController` /
`ReporteController::canalVentas` que las pantallas (mismas cifras; un vendedor ve lo
suyo). `recomendar_fabricacion` usa `Services/Asistente/QueFabricar`: lo vendido sin
cotizaciones/borradores/canceladas ni restauraciones, en días de Colombia; lo que hay =
libre en tiendas (físico − apartado) + libre en fábrica + lo que el taller hace para la
Reserva; fabricar = venta de 4 semanas − lo que hay; tendencia contra el período
anterior; a qué tiendas mandar; diseños especiales repetidos; demanda de interesados
(Clientes + Clientes → Redes). Con `acceso_costos` agrega costo de ficha y precio÷costo.
Reemplazó a `analizar_rotacion_inventario`, `productos_mas_vendidos` y
`ventas_por_categoria`, que contaban cotizaciones y borradores como venta.

### 6.13 Nómina
`Nomina*Controller` (sueldos, empleados, pagos, ausencias, préstamos, ajustes,
producciones, bonificaciones), `NominaLiquidador`, `CicloNomina`. Bajo `acceso_nomina`.

- Los trabajadores se crean una vez en **Trabajadores** (`usuarios`) y aparecen
  solos en Nómina (sueldo, frecuencia, auxilio de transporte, seguridad social).
- Ciclos calculados del calendario (semanal, quincenal…), en hora de Bogotá; nada
  se guarda hasta marcar "Pagado" (`nomina_pagos`).
- Ausencias/incapacidades, préstamos por cuotas, ajustes, bonos con escalera de
  metas según producción. Encargos perdidos pueden descontarse en nómina.
- **Costo del empleador, por detrás** (2026-10-09, `Services/CostoEmpleador`):
  aportes (pensión, ARL por clase de riesgo, caja; salud/ICBF/SENA si no está
  exonerada) y prestaciones (prima, cesantías, intereses, vacaciones). No cambia
  lo que cobra el trabajador; se congela en `nomina_pagos.costo_empleador` y lo
  lee Finanzas. Todo configurable porque la ley cambia: conceptos
  (`nomina_conceptos_empleador`), porcentaje con fecha de vigencia
  (`nomina_concepto_tarifas`) y excepciones por persona
  (`nomina_concepto_trabajador`). Se maneja en Sueldos y en la ficha del
  trabajador (`/nomina/conceptos-empleador`, `NominaConceptoEmpleadorController`).
- **Prestaciones y liquidaciones** (2026-10-10, pestaña Prestaciones,
  `NominaPrestacionController`, `Services/Prestaciones`, `Services/LiquidacionContrato`):
  lo que se debe de prima, cesantías, intereses y vacaciones = lo provisionado en
  los pagos − lo pagado (`nomina_prestaciones_pagos`), con sus fechas límite. La
  liquidación al retiro paga los ciclos pendientes hasta el último día, las
  prestaciones del periodo, las vacaciones pendientes, la indemnización (art. 64,
  configurable) y descuenta préstamos; queda en `nomina_liquidaciones`, con PDF, y
  se puede anular (deshace todo). Valores (SMMLV, fechas, días) en
  `configuracion.nomina_prestaciones_config`. Finanzas lee lo pagado.
- **Cambio de frecuencia de pago** (2026-11-18): el primer ciclo con la frecuencia
  nueva arranca el día siguiente al último pago, no en su inicio de calendario
  (`NominaLiquidador::rangoSinLoPagado`): semanal pagado del 2 al 8 y pasado a
  quincenal → "9 al 15" con 7 días; quincenal pagado del 1 al 15 y pasado a mensual
  → "16 al 30" con 15. El tope de días baja en los ya pagados (un mes de 31 sigue
  sumando 30). `registrar` acepta ese inicio y frena cualquier ciclo que se cruce
  con un pago ya hecho. Lo usan pendientes, el ciclo en curso, adelantos, la
  liquidación y la proyección de Finanzas.
- **Intereses de cesantías** (2026-11-18): lo que se debe y la liquidación usan la fórmula
  de ley, cesantías × días (máx. 360) × % ÷ 360 (`Prestaciones::interesesDeLey`), no la suma
  del 12 % de cada pago (que en medio año daba el doble). Finanzas igual: cada mes suma lo que
  creció esa deuda (`FuenteNomina::sumarInteresesDeLey`); la proyección sigue con la provisión.
- **Dónde está cada cosa en la pantalla** (2026-11-18): botón **Ajustes** en el encabezado
  (horas extra y recargos, lo que paga la empresa, acceso a Prestaciones); en Gente, cada
  trabajador tiene "Faltas y novedades", "Horas extra", "Adelanto" y "Préstamos" con nombre.
- **Días de quincenas y meses** (2026-11-18): se cuentan con meses de 30
  (`CicloNomina::diasEntre`): la segunda quincena de febrero paga 15 y febrero 30; el 31
  no suma (quien entra el 20 de un mes de 31 cobra 11 días de esa quincena). Diario,
  semanal y cada 20 días van con días corridos.
- **Cuotas de préstamo** (2026-11-18): se descuenta como máximo lo que el ciclo deja
  (el pago nunca queda negativo; lo que falta sigue en el saldo) y, con varios ciclos
  pendientes, cada uno sobre el saldo que deja el anterior (`liquidar(..., &$cuotasPrevias)`,
  también en la liquidación al retiro). Al pagar se guarda la cuota calculada, no la fija.
- **Horas extra y recargos** (2026-11-18, migración `2026_11_19_000001_horas_extra_en_nomina`,
  `NominaHoraExtraController`, rutas `/nomina/horas-extra*`). Se anotan en Novedades →
  Horas extra (fecha, tipo, horas, nota). El valor = horas × valor hora del sueldo ×
  factor del tipo el día trabajado: **extra** = 1 + % (hora completa más el recargo),
  **recargo** = solo el % (la hora ya va en el sueldo). Se calcula al liquidar el ciclo,
  se suma al total y se congela en `nomina_pagos.horas_extra(_detalle)`; las filas quedan
  enganchadas al pago (`nomina_horas_extra.nomina_pago_id`), como las faltas. Cuentan
  como **salario** para el costo del empleador (interruptor en "Lo que paga la empresa",
  clave `nomina_horas_extra_es_salario`, de fábrica sí) y Finanzas las suma al bruto.
  Tipos y porcentajes con fecha "desde" en Sueldos → Horas extra y recargos
  (`nomina_tipos_hora_extra`, `nomina_tipo_hora_extra_tarifas`); vienen los de ley con el
  dominical subiendo por etapas (Ley 2466). Topes de ley (2 al día, 12 a la semana): se
  avisan, no frenan. En Ajustes, escribir "hora extra" o "recargo" como bono manda a la
  pestaña nueva. Tests en `NominaHorasExtraTest`.
  Desde la misma pestaña (2026-11-18): el panel de tipos y porcentajes está ahí abajo
  (el mismo de Sueldos) y en cada tipo se cambia también **cómo se calcula** (extra ↔
  recargo; mueve las horas sin pagar de ese tipo, lo pagado no). Las horas sin pagar se
  corrigen con el lápiz del historial (`PATCH /nomina/horas-extra/{id}`: tipo, fecha,
  horas, nota; nunca el valor, que lo saca la liquidación).
- **Deshacer un pago**: solo el último de la persona (del más nuevo al más viejo) y
  nunca uno que hizo una liquidación al retiro (se anula la liquidación). Los
  pendientes arrancan después del último pago: uno del medio quedaba sin pagar y
  sin aparecer. Lo que queda del análisis de Nómina (2026-11-18): `docs/PLAN.md` §3 y §6.
- **Taller: la hoja de trabajo de cada uno** (2026-11-27, pestaña Taller,
  `NominaTrabajoTallerController`, `Services/TrabajoDelTaller`, PDF
  `pdf/trabajo_taller`). Antes cada trabajador llenaba a mano lo que hizo en el mes.
  Ahora sale de `paso_trabajadores`: cada paso **terminado** en el periodo (hora de
  Bogotá), completo para cada persona que figura; uno devuelto y rehecho cuenta una
  vez, para quien lo cerró; garantías y restauraciones también (con su marca);
  Despacho no; no dice para quién era. Se juntan los iguales (paso + producto +
  versión) con la cantidad sumada, para que quepa en carta. Periodo: quincena (por
  defecto), mes, cada 20 días, semana (`periodicidad` + `fecha`, con
  `CicloNomina::rango`) o personalizado (`desde`/`hasta`, máximo un año). PDF de una
  persona o de todas (una página por persona), con renglones para escribir a mano y
  firmas. Solo lee: no toca pagos ni la bonificación por producción. Poner quién hizo
  el paso al cerrarlo es **opcional** por ahora (usuario, 2026-11-27): un paso cerrado
  sin nadie no sale en la hoja de nadie. Lo que queda: `docs/PLAN.md` §3.

- **Nómina profesional, primer paso** (usuario, 2026-12-22: "como los ERP profesionales"):
  - **Desprendible** de cada pago (Historial → "Desprendible", `GET /nomina/pagos/{id}/desprendible`,
    `Services/Nomina/Desprendible`, PDF `pdf/desprendible_nomina`): devengado y deducciones leídos de lo
    congelado en el pago, neto, adelantos y lo entregado, con firmas. Si un pago viejo no cuadra, la
    diferencia sale como "Ajuste de redondeo": el papel nunca dice otra cifra que el pago. En el celular se
    comparte (WhatsApp, correo) o se descarga (`utils/compartirPdf.js`).
  - **Certificado laboral** (Gente → "Certificado", `GET /nomina/empleados/{id}/certificado`): con o sin
    salario (en número y en letras, `NumeroEnLetras`), dirigido a quien se escriba; "labora" o "laboró"
    según el retiro. El salario mensual = valor del día × 30.
  - **Ficha completa** (editar en Gente): hasta cuándo va el contrato (si no es indefinido), EPS, fondo de
    pensión, caja de compensación, ARL, banco, tipo y número de cuenta (columnas `usuarios.nomina_*`). El
    desprendible muestra la cuenta cortada (··últimos 4).
  - Falta (`docs/PLAN.md`): nómina electrónica DIAN y archivo PILA (dependen del proveedor y del operador
    que diga el contador), aviso de contratos por vencer.

### 6.14 Encargos (herramientas a cargo)
`EncargoController`, `RevisionEncargos`. Qué herramientas/equipos tiene cada
trabajador, revistas periódicas (no se editan), lo dañado/perdido y su descuento.
Niveles: propio (`/encargos/mios`), `acceso_encargos` (ver), `revisa_encargos` (operar).

### 6.15 Redes (WhatsApp), citas y catálogos
- `RedesController`: webhook público con token para el agente de WhatsApp;
  bandeja de conversaciones (tomar/terminar), métricas (`acceso_redes`).
  Los agentes de WhatsApp/Instagram leen tablas de este sistema directo de la
  BD: **antes de migrar `productos`, `inventario`, variantes, `tiendas` o
  `herramientas`, lee [`contrato-agentes.md`](contrato-agentes.md)**.
- `CitaController`: citas presenciales o por mensaje; recordatorios diarios.
- **Visitas asignadas** (Citas → pestaña Visitas, 2026-11-30): `VisitaController`, modelo
  `Visita`, tabla `visitas` (migración `2026_11_30_000001_crear_visitas`, solo crea). Una
  visita o tarea que alguien le asigna a otra persona (caso real: quien va a las casas a
  cotizar restauraciones). Tabla aparte de `citas` a propósito: esa la llenan los agentes vía
  Redes y no se tocó. Cualquiera asigna a cualquiera activo que use el programa
  (`GET /visitas/personas`); fecha y hora opcionales (sin fecha = "cuando pueda", no sale en
  el calendario); cliente, teléfono, dirección (abre Maps) y orden opcional por número
  ("R-1098", "4301"; si no existe, 422). La marca **Realizada** o **No realizada** quien la
  hace o un supervisor (`POST /visitas/{id}/cerrar`, la razón es obligatoria si no se hizo;
  al marcarla realizada se puede anotar la orden que salió); edita/reasigna quien la asignó,
  quien la hace o un supervisor (`PATCH`), cancela quien la asignó o un supervisor. Lista:
  las que me asignaron + las que asigné; el supervisor puede "Ver las de todos" (`?ver=todas`).
  Avisos (grupo "Visitas asignadas" de `TiposNotificacion`): `visita_asignada` a quien la
  hace, `visita_cambio` al reasignar o cancelar, `visita_cerrada` a quien la asignó y
  `visita_recordatorio` el día de la visita (en `RecordatoriosCitas`, 8:00). En el calendario
  van con punto ámbar (citas en azul); con un día escogido salen las dos. El botón Citas del
  Inicio lleva el número de visitas pendientes de la persona (`stores/visitas`). El aviso
  abre `/citas?visita=ID` y la señala. Tests en `VisitasAsignadasTest`.
- **Catálogo público** (`/catalogo/:seccion`) y **catálogos visuales** tipo
  revista (`/c`, `/c/:slug`, gestionados en Gestión → Catálogos, con QR).
  Cada hoja tiene **nombre** (interno, 2026-10-30: lo usa Elena para saber qué hoja
  manda y mandar solo esa) y **nota** (la ve el cliente encima de la hoja); se guardan
  por separado (`PATCH …/paginas/{pid}` solo toca lo que llega). `/c/:slug?hoja=<id>`
  abre el visor en esa hoja (por id, no por posición); el botón de enlace de cada hoja
  en Gestión copia ese enlace. Migración `2026_11_06_000002_nombre_de_hojas_del_catalogo`.
- **Dos fotos por producto** (Inventario → Gestionar: foto y "foto adicional",
  `productos.foto_url_2`). Elena manda las dos al pedir la foto y reconoce la foto
  del cliente con cualquiera de las dos. La adicional se puede quitar.

### 6.16 Anexo de garantías
`AnexoGarantiaController`, `Support/AnexoGarantiaTexto` (texto de fábrica versionado;
desde 2026-10-15 se edita en Gestión → Documentos, ver §6.19).
Firma presencial (en el aparato del vendedor) o remota (enlace `/firmar/:token`
por WhatsApp/correo). Se pega a la orden al crearla; PDF y envío por correo.

**Mandarle al cliente la orden, el anexo o los dos (2026-12-04):** en el detalle de la
orden, tarjeta "Compartir cotización", si la orden tiene el anexo firmado en el sistema
(`orden.anexo_garantia`) sale "Qué mandar por correo": Orden · Anexo · Los dos (de entrada,
Los dos). `POST /ordenes/{id}/reenviar-cotizacion` con `documentos` = `orden` | `anexo` |
`ambos` (sin el campo, solo la orden, como antes: Nueva orden lo llama así al crearla). Un
solo correo (`CotizacionMail($ordenId, $conOrden, $anexoId)`) con asunto y texto según lo que
lleva; con el anexo va también la declaración de diseños especiales si se firmó con él. Los
PDF del anexo y de la declaración salen de `Support/PdfDelAnexo`, la misma puerta que la
descarga: el del correo es el mismo que se descarga. Si el PDF del anexo no se puede armar,
el envío falla (502) en vez de mandar un correo sin adjunto. La foto del anexo en papel
(`anexo_foto_url`) no entra: sin anexo firmado en el sistema, `anexo`/`ambos` dan 422.
**Por WhatsApp también (mismo día):** la opción vale para el botón de WhatsApp. Un enlace `wa.me`
no lleva archivos, así que el anexo (y la declaración) van como enlace de descarga en el mensaje:
`GET /ordenes/{id}` trae `anexo_enlaces` (`AnexoGarantiaController::enlacePdf`, la ruta pública
`/api/public/anexos/{token}/pdf/{doc}` en la dirección de la app) solo a quien puede editar la
orden. Con "Anexo" no se abre el PDF de la orden ni van productos y plata en el mensaje.

**Anexo de restauraciones (2026-11-17):** una orden que es solo restauración
(`Orden::esSoloRestauracion`) firma otro texto, el del papel "Anexo informativo orden de
pedido — Refacciones" (`Support/AnexoRestauracionTexto`, clave `anexo_restauracion`,
editable en Gestión → Documentos igual que el de ventas; sin check list de fábrica). La
espuma va a **6 meses** (el papel decía 1 año; pedido del usuario). Cuál firmó queda en
`anexos_garantia.plantilla` (null = ventas; migración `2026_11_17_000001_anexo_de_restauraciones`):
las versiones son fechas y las de los dos textos pueden coincidir. En la tienda lo dice la
pantalla (`restauracion: true` en `POST /anexos`); con el enlace, los ítems de la orden que
viaja (o la orden guardada, en `firma-remota`). Si la orden después lleva un producto, ese
anexo ya no sirve para crearla (422 `anexo_desactualizado`) y completar un borrador de venta
solo cuenta anexos de ventas (`AnexoGarantia::scopeDeVentas`). El anexo sigue siendo
opcional en restauración.

**"No se hacen devoluciones de dinero" (2026-11-30):** la orden de papel lo traía junto a
la firma. Ahora el PDF de la orden (y la imagen, que sale de ese PDF) lo dice en un recuadro
encima de las firmas, y los dos anexos lo traen como **sección aparte**
(`Support/NoDevolucionesDeDinero`; en ventas al final, en restauraciones antes de
"Aceptación"), que el cliente marca como leída antes de firmar. Fábrica pasó a `2026-12` /
`restauracion-2026-12`; los anexos firmados con `2026-10` / `restauracion-2026-11` se leen
sin la sección (`PlantillasDocumento::fabricaAnterior`). A las versiones guardadas en Gestión
→ Documentos se la agrega la migración `2026_12_01_000001_no_se_hacen_devoluciones_en_los_anexos`
como versión nueva. Se puede editar o quitar en Gestión → Documentos.

**Firma remota de la orden (2026-10-09):** el enlace es "revisa tu pedido y fírmalo":
el cliente ve la orden completa (sus datos, productos con tela/medida, foto del
catálogo —la pone el servidor—, especificaciones y bocetos de lo personalizado,
subtotal/descuentos/total/anticipo/saldo, fecha y dirección de entrega), lee el anexo
y firma **una vez**: esa firma es la de la orden y la del anexo. Se manda desde Nueva
orden (antes de crearla; sin firma no se crea) o desde una orden ya creada que quedó
sin firma (`POST/GET /ordenes/{id}/firma-remota`, `components/ordenes/FirmaRemotaOrden.vue`;
al firmar queda en `ordenes.firma_url` y "Confirmar" ya no pide firma ni foto del
anexo). La huella (`AnexoGarantia::huella`/`coincideCon`) cubre productos, tela,
opción, cantidades, precios y descuentos (redondeados); si la orden cambia, la firma
no vale (al crear) o el enlace no deja firmar (orden existente, 409). Un enlace vivo
por cliente/orden: los anteriores se anulan; "Cancelar envío" lo anula
(`POST /anexos/{id}/anular`). El vendedor ve las respuestas "No" del check list.

**La orden viaja con el enlace (2026-10-28):** al mandar el enlace desde Nueva orden, la
pantalla valida la orden como al crearla (menos la firma), sube comprobantes y bocetos y
guarda la orden completa en el anexo (`anexos_garantia.orden_pendiente`, el mismo cuerpo
de `POST /ordenes`, con su `clave_envio`). El vendedor escoge antes de mandarlo:
- **Crear la orden sola** (`crear_al_firmar`): al firmar, `firmar` encola
  `Jobs\CrearOrdenFirmada` → `Services\OrdenDelAnexo` llama a `OrdenController::store`
  a nombre de quien mandó el enlace, con `anexo_id`. Avisa al vendedor la orden creada o
  el motivo (`orden_auto_estado` = creada | fallo, `orden_auto_error`). No con precio por
  consultar (la consulta de costo la pide la pantalla).
- **Esperar y crearla yo**: "Crear la orden" en Nueva orden (`POST /anexos/{id}/crear-orden`).
Nueva orden muestra arriba "Pedidos enviados a firmar" (`GET /anexos/sin-orden`: esperando
o firmados ≤30 días sin orden), aunque el formulario (48 h) ya no esté. Mientras espera se
puede cambiar la opción (`PATCH /anexos/{id}/crear-al-firmar`). Mandar otra versión al mismo
cliente descarta la firmada sin orden (`descartada`); "Quitar" también (la firma queda).
El enlace dura **30 días** (antes 7) y lo firmado se retoma 30 días (antes 3). La huella de la
orden guardada tiene que cuadrar con el resumen; la misma `clave_envio` evita dos órdenes si
el vendedor también le da "Crear orden". El cliente tiene que marcar **"Revisé mi pedido,
todo está bien"** antes de firmar (`orden_revisada`, se guarda en `respuestas`); ve también
las notas y cómo paga el anticipo. Migración `2026_11_04_000001_crear_orden_al_firmar`
(solo agrega). Tests en `AnexoGarantiaTest`.

**Declaración de diseños y medidas especiales (2026-10-21):** el papel que el cliente
firmaba para lo que no está en el catálogo, ahora en el sistema. `Support/DeclaracionEspeciales`
(reglas), migración `2026_10_26_000001_declaracion_disenos_especiales` (solo agrega:
`orden_items.ficha_especial`, `ordenes.declaracion_foto_url`, `anexos_garantia.declaracion_version
/ especiales / especiales_hash / cambio_pedido(_at)`).
- **Qué productos:** Gestión → Ajustes (`AjustesSistema`): diseños especiales (prendido) y
  personalizados (apagado; el dueño no estaba seguro).
- **Ficha** por producto (`FichaEspecialEditor`): tipo de mueble, madera, tela, relleno, pintura,
  ancho/largo/alto/profundidad y detalles + los bocetos de siempre. Completa = tipo + una
  descripción + dos medidas. En Nueva orden (también en cotización) y en el detalle de una orden
  ya creada (`DeclaracionOrden`, `PATCH /orden-items/{id}/ficha-especial`).
- **Una firma, dos documentos:** va con el anexo (presencial o remoto). El cliente aprueba
  producto por producto (`DeclaracionAprobar`) y firma una vez. El anexo congela lo que vio
  (`especiales`) y su huella (`especiales_hash`: producto + ficha; sin cantidad, precio ni bocetos).
  Si la ficha cambia después, `store` responde `anexo_desactualizado` y el enlace de una orden
  existente no deja firmar (409). Una orden ya firmada sin declaración se puede mandar solo por eso.
- **Dónde se exige:** donde se exige el anexo (venta presencial no restauración): `store`,
  `confirmarCotizacion`, `completarBorrador`, `convertir`. Vale firmada en el sistema o la foto
  del papel (`declaracion_foto_url`). Con precio por consultar se pide al confirmar.
- **El cliente puede pedir un cambio** desde el enlace en vez de firmar
  (`POST /public/anexos/{token}/cambio`): aviso `anexo_cambio` al vendedor, chat de la orden.
- **Documentos:** PDF `pdf/declaracion_especiales` (`GET /anexos/{id}/declaracion/pdf`); el cliente
  descarga anexo y declaración desde su enlace ya firmado (`/public/anexos/{token}/pdf/{doc}`), en
  PDF o imagen (`utils/pdfAImagen`). Texto editable en Gestión → Documentos
  (`EsquemasPlantillas::DECLARACION`, versionado como el anexo). Producción ve "Aprobado por el
  cliente" con la ficha. Tests: `DeclaracionEspecialesTest`.

### 6.17 Proveedores y compras
`ProveedorController` (libreta; crear/editar con `acceso_proveedores`, borrar
supervisor; desde el 2026-12-22 cada proveedor lleva `dias_credito`, "días para pagarle").
`CompraController`: lista de "hay que comprar", marcar comprado con
costo y factura (`acceso_compras`, sin excepción para supervisor).

**Ciclo de compras** (2026-12-22, auditoría ERP Fase 2 paso 2; migración
`2026_12_23_000001_ciclo_de_compras`, solo agrega). Pantalla Compras con tres pestañas:
Por comprar · Órdenes · Historial. Toda la regla vive en `Services/Compras/CicloDeCompras`
(una sola puerta); `OrdenCompraController` solo valida y responde.

- **Solicitud = la lista de siempre** (`compras`). Se marcan varias y "Pasar N a orden de
  compra" arma una OC con ellas (`compras.orden_compra_id`). Lo chico de contado se sigue
  marcando "Ya lo compré" como antes. Una solicitud que ya está en una OC no se marca
  comprada ni se borra a mano (422): la cierra la OC.
- **Orden de compra** (`ordenes_compra`, `orden_compra_items`; número OC-N con
  `lockForUpdate`): proveedor de la libreta o escrito, fecha de entrega, días para pagar
  (del proveedor por defecto), renglones con material de Costos o texto libre, cantidad y
  precio pactado. "+ N bajo el mínimo" sugiere los materiales con existencias por debajo del
  mínimo (pide `ceil(mínimo × 2 − libre)`).
- **Aprobación:** si el total pasa del tope (`configuracion.compras_tope_aprobacion`, de
  fábrica $2.000.000, se cambia en la misma pantalla) queda `por_aprobar` y aprueba un
  supervisor (`Permisos` → `compras.aprobar`). "No aprobar" la anula con motivo y las
  solicitudes vuelven a la lista. Estados: por_aprobar → aprobada → parcial → recibida, o
  cerrada (con lo que llegó, motivo obligatorio) / anulada (solo si no llegó nada ni hay factura).
- **Mandar al proveedor:** texto armado para WhatsApp (`wa.me`) y marca `enviada_at`.
- **Recepción** (`recepciones_compra`, parcial o total): cada renglón con material que lleva
  existencias entra con `MovimientoMaterial::entrada` (`recepcion_compra_id`). Costo de
  entrada: el de la factura si llegó con la mercancía; si no, el ya facturado o el pactado.
  Se puede recibir de más (queda como aviso). Al llegar todo (o cerrarla) las solicitudes
  quedan "comprado" **sin precio**: la plata va por la factura, así Finanzas no cuenta doble
  (`FuenteGastos` no cuenta compras con `orden_compra_id`).
- **Factura del proveedor** = una `cuentas_por_pagar` (la misma de Finanzas, con
  `orden_compra_id`, concepto "OC-N · proveedor", categoría "Insumos de taller") + sus
  renglones (`factura_proveedor_items`). Vence en fecha de factura + días de crédito; de
  contado queda pagada ahí mismo (`CuentaPorPagar::registrarAbono`, el mismo de Finanzas). Se
  paga desde Finanzas → Por pagar. Exige el mes abierto en Finanzas.
- **Cuadre de tres vías:** si la factura no cuadra con la OC o con lo recibido (precio fuera de
  max($0,5; 0,5 %), cantidad facturada distinta de la recibida) responde 409 con la lista
  (`DiferenciasEnFactura`) y la pantalla pregunta "Corregir / Guardar igual"
  (`confirmar_diferencias`). El detalle de la OC muestra los avisos vivos (`cuadre`).
- **Factura después de la mercancía con otro precio:** corrige el costo promedio con un
  movimiento `ajuste_costo` (cantidad 0, `costo_unitario` = diferencia por unidad) solo sobre
  lo que sigue en existencias (`MovimientoMaterial::ajusteDeCosto`). Anular la factura en
  Finanzas devuelve lo facturado en la OC y deshace el ajuste (`deshacerAjusteDeCosto`).
- **Precio en las recetas:** casilla en cada factura, solo con `compras.precio_en_recetas`
  (Costos o ebanista; `PrecioDeMaterial::aplicar`). Las existencias siempre toman el costo.
- **Historial de precios** por material (`GET /compras/materiales/{id}/precios`, factura por
  factura) y **evaluación de proveedores** de 12 meses (`GET /compras/proveedores/evaluacion`):
  % a tiempo (las abiertas vencidas cuentan como tarde), cuánto se alejó la factura del precio
  pactado, y cuánto subió su precio de cada material (primera vs última factura).
- **Avisos** (grupo `compras` de `TiposNotificacion`): `compra_por_aprobar` a los
  supervisores (urgente), `compra_aprobada` y `compra_recibida` a quien la creó; abren
  `/compras?oc=N`.
- Rutas en `routes/api.php` dentro de `permiso:acceso_compras` (`/compras/ordenes…`,
  `/compras/ajustes`, `/compras/materiales`). Tests en `CicloDeComprasTest`.
- **Sugerido para comprar** (Fase 2 paso 4, 2026-12-22, sin migración): tarjeta arriba de "Por
  comprar" (`GET /compras/sugerido`, `Services/Reabastecimiento::materiales`). Sale lo que lleva
  existencias y está bajo el mínimo o no alcanza para lo apartado, contando lo que ya viene en
  OC abiertas. Cuánto pedir = gasto de los últimos 30 días + mínimo (sin gasto, 2 × mínimo) −
  libre − en camino. Con las casillas se pasa a una OC: los renglones llegan llenos con el
  último precio y, si todos tienen el mismo último proveedor, se escoge solo.

### 6.18 Reportes y estadísticas
`ReporteController` (ventas, vendedores, productos top, pendientes, interesados,
canales, resumen mensual + Excel, retrasos) y `StatsController` (panel, tendencia,
categorías, cartera, tiendas, vendedores, conductores, "mis estadísticas").
Desglose por tipo (venta / FV2 / restauración) con `Orden::sqlTipo()`.
Periodos con `RangoFechas`. **Lo cancelado no es venta**: filtro
`Orden::ESTADOS_FUERA_DE_REPORTES` en lo vendido, las órdenes, el ticket y todo
lo de cada persona; las canceladas solo salen en su conteo. **La plata sí
cuenta** (desde 2026-11-19): en lo cobrado por fecha de pago de la empresa o la
tienda (Reportes → Ventas y su Excel, cobranza del panel y su gráfico, cobros de
Tiendas, cobrado y flujo de caja de Finanzas, asistente) va
`Orden::ESTADOS_FUERA_DE_LO_COBRADO`: el anticipo de una cancelada cuenta el día
que entró y la devolución (pago negativo `reembolso`) resta el día que sale.

**Reportes → Tablero** (2026-12-23). Los números del negocio en una pantalla, primera pestaña de
Reportes. Nacieron en el Inicio (2026-12-22) y el usuario los pasó aquí: "eso va en reportes", y "los
vendedores no pueden ver el total de la tienda". `GET /api/reportes/tablero` (`permiso:acceso_reportes`,
`InicioController::tablero` → `Services/TableroDireccion`) y `components/reportes/TableroReportes.vue`.
Solo lee, y cada número sale de la cuenta de su módulo: vendido como Estadísticas (sin canceladas ni
flete), cobrado como Reportes → Ventas (por fecha del pago, con las canceladas), por cobrar con
`Cartera::de`, atrasadas con `Orden::atrasadas` + `visiblesPara`, la meta con
`ComisionController::avanceDeMetas` (lo del 50 % pagado; 5 minutos en caché). Secciones:
- **El negocio**: vendido y cobrado del mes (y de hoy), por cobrar, órdenes atrasadas.
- **Metas del mes** de todas las tiendas.
- **Cotizaciones y clientes** (embudo): lo cotizado en el mes y qué pasó (ganadas, perdidas, abiertas);
  "se cierran" = ganadas ÷ (ganadas + perdidas + vencidas sin respuesta); por qué se pierden (90 días,
  `motivo_perdida_lista`); clientes nuevos del mes por origen; lo vendido desde un chat de Elena.
- **Taller**: piezas atrasadas, sin arrancar y el paso con más piezas ahora (cuello de botella).
- **Entregas**: listas para entregar, rutas de hoy, devoluciones sin decidir y "entregado a tiempo"
  (lo entregado en 30 días, `entrega_lineas`, contra la fecha prometida de cada producto, en hora de Bogotá).
- **Inventario y garantías**: cuántos productos hacen el 80 % de lo vendido en 90 días (ABC), productos
  con unidades en tiendas abiertas sin venderse en 90 días (y cuántos en 180), garantías de 90 días y el
  producto que más tuvo.
Cada tarjeta trae `ayuda` (cómo se calcula) del diccionario `TableroDireccion::AYUDA`; la pantalla la
abre con "?". **Un número nuevo lleva su ayuda** (`TableroDireccionTest` lo revisa) y sale de la cuenta
que ya tiene su módulo. `GET /api/inicio/indicadores` responde sin secciones (para la app vieja).

**Entradas: lo que entra por cada medio** (2027-01-02, en Reportes y en Finanzas). Caja solo lleva el
efectivo; aquí queda también lo que entra por transferencia, tarjeta, Addi u otro: el total, lo que no es
efectivo, cada medio, en qué tienda entró y el **registro** de cada entrada por día (cliente, orden, cuenta,
referencia, quién la registró, comprobante), con filtro por medio y Excel. `Services/EntradasDePlata`,
`EntradasController`, `components/common/EntradasDePlata.vue`: una sola cuenta y una sola pantalla para
`GET /reportes/entradas` (`acceso_reportes`, con los filtros de arriba) y `GET /finanzas/entradas?mes=`
(`acceso_finanzas`, con su selector de tienda). Solo lee. Mismo criterio de "cobrado" que Reportes (fecha del
pago en Bogotá, tienda que recibió, con canceladas; las devoluciones restan). El saldo a favor pasado entre
órdenes (`traslado_saldo`) no es entrada y va aparte (`saldo_pasado`): por eso, mirando una sola tienda, puede
diferir de "Cobranza del período". El efectivo cobrado al entregar se dice aparte porque no pasa por Caja.
Tests en `EntradasDePlataTest`.

**Mis estadísticas y la tienda** (2026-12-23, cambiado el 2026-12-28). `GET /stats/vendedores/me` trae
`pendientes` (`TableroDireccion::pendientesDe`: sus cotizaciones por vencer y vencidas, sus órdenes
atrasadas y lo suyo para entregar esta semana; lo que vendió o le compartieron). Todos reciben cuánto
lleva **su** tienda para la meta, en pesos (`meta_mes`; el independiente no, no es de ninguna).
`GET /stats/mis-tiendas` le da al vendedor la tarjeta de Reportes → Tiendas de **su** tienda (donde está
hoy y la de su ficha): vendido, cobrado y por cobrar, de qué es (ventas, restauraciones, FV2), caja, meta
y cuánto es suyo. Quien ve Reportes además ve las otras tiendas por donde entraron sus ventas; quien no es
vendedor ni supervisor y no ve Reportes recibe vacío; el independiente ve su propia tarjeta. En la
pantalla, con la tarjeta a la vista no se repite la meta suelta. Tests en `MisEstadisticasVendedorTest`.

**Resumen por correo** (2026-12-23). `reportes:resumen-correo semana` los lunes 7:00 (lunes a domingo de
la semana pasada) y `reportes:resumen-correo mes` el día 1 a las 7:05 (mes anterior), con lo vendido y
cobrado contra el periodo anterior y el Tablero de ese día (`ResumenNegocioMail`,
`emails/resumen_negocio`). Lo reciben los escogidos en Reportes → Tablero → "Resumen por correo"
(`configuracion.reporte_correo_destinatarios`; lo cambia un supervisor) que sigan viendo Reportes y
tengan correo. Con Reportes apagado en Gestión → Módulos no sale.

**Vistas para BI** (2026-12-23, migración `2026_12_26_000002_vistas_para_bi`, solo MySQL): `bi_ventas`,
`bi_items`, `bi_pagos`, `bi_cotizaciones`, `bi_inventario`, `bi_produccion`, con la fecha en hora de
Bogotá, los nombres ya cruzados y sin datos personales del cliente. Para conectar Metabase o Looker
Studio: crear en Aiven un usuario con `SELECT` solo sobre esas vistas (`GRANT SELECT ON defaultdb.bi_ventas
TO 'bi'@'%'`, una por vista). En "vendido" se filtra `cancelada = 0`; en lo cobrado, no (como Reportes).
`bi_produccion` la rehace `2026_12_28_000002_vista_bi_produccion`: la tabla `produccion` no tiene `created_at`,
así que va con `fecha_inicio` (día que entró al taller), y el producto sale del renglón de la orden o de
`nombre_custom` (diseños especiales y restauraciones), con su categoría.

### 6.18b Finanzas
`FinanzasController`, `GastoController`, `GastoRecurrenteController`,
`CategoriaGastoController`, servicios `app/Services/Finanzas/*`. Decisiones pendientes del
dueño: `docs/PLAN.md` §6. Solo quien tiene
`acceso_finanzas`, sea cual sea su rol (2026-12-18; antes además supervisor).

- **No recalcula nada por su cuenta:** ventas y cobros con el criterio de Reportes
  (`FuenteVentas`, prueba "cuadra con Reportes"), nómina de `nomina_pagos` +
  `NominaLiquidador` + `CostoEmpleador` (`FuenteNomina`), comisiones leyendo
  `comisiones.monto_comision` sin escribir (`FuenteComisiones`).
- **Entradas** (2027-01-02): lo que entró en el mes por cada medio y el registro de cada pago, igual que
  Reportes → Entradas (§6.18).
- **Dos lentes:** estado de resultados devengado (`EstadoResultados`: cada peso a su
  mes; materiales estimados con fichas, con cobertura) y flujo de caja (`FlujoDeCaja`:
  el mes en que entró o salió; saldo si hay saldo de partida).
- **Gastos:** sueltos y plantillas recurrentes (`gastos_recurrentes`) cuyas
  obligaciones se **calculan** del calendario (`ObligacionesRecurrentes`) y solo se
  guardan al pagar u omitir; prorrateo de licencias anuales; anular con motivo (nunca
  borrar); bitácora; presupuesto por categoría. La caja de tienda no entra.
- **Proyección** (`Proyeccion`): lo determinístico (nómina por ciclos, plantillas,
  comisiones del 20) más ventas por promedio ponderado (<6 meses) o tendencia lineal,
  con banda de error; flujo de 13 semanas; punto de equilibrio e indicadores con
  semáforo (`Indicadores`); calendario (`CalendarioPagos`); rentabilidad por tienda.
- Ajustes del negocio (IVA, franquicia, reparto, umbrales, saldo) en
  `configuracion.finanzas_config` (`ConfigFinanzas`). Aviso diario 08:15 de gastos por
  vencer. Prueba: `FinanzasTest`.

### 6.19 Gestión y personalización
`GestionView`: tiendas (`TiendaController`), roles configurables
(`RolController`), módulos renombrables con icono y orden, herramientas del
asesor (textos para copiar), catálogos visuales. `PersonalizacionController`.

**Ajustes (2026-10-16)** — pestaña *Ajustes* (`components/gestion/AjustesPanel.vue`,
`AjustesSistemaController`, `Support/AjustesSistema`; filas `'1'`/`'0'` en
`configuracion`, sin fila = valor de fábrica). `GET /ajustes-sistema` cualquiera con
sesión, `PATCH` solo supervisor. Interruptores:
- **Calificar a los trabajadores al terminar un paso** (`produccion_calificar_trabajadores`,
  de fábrica encendido). Apagado, `PasoTrabajadoresModal` no pide tiempo, estrellas ni
  opinión (solo quién lo hizo) y `ProduccionController::completarPaso` no los guarda
  aunque una app vieja los mande. Lo ya calificado se conserva y se sigue viendo
  (Usuarios, detalle de la orden, Mis pasos). No toca plata: Nómina y bonificaciones
  (`nomina_producciones`, a mano) no leen las calificaciones.
- **Aviso de entrega próxima** (2026-11-03, `avisar_entrega_dias_antes`, guarda `'1,2'`;
  de fábrica solo `1`). Con cuántos días de anticipación `AlertarRetrasoProduccion` manda
  `por_vencer` por cada pieza `en_proceso` (antes 3, 2 y 1 fijos). Casillas 1/2/3; sin
  ninguna, solo sale "Entrega hoy". Vale para todos; por persona se apaga el grupo
  "Próximos a entregar".
Para agregar otro: entrada en `AjustesSistema::DEFINICION` y en `todos()`, validación en
el controlador, y que el backend lo respete.

**Sedes y horario de atención, una sola fuente (2026-12-10)** — `Support/SedesYHorario`,
migración `2026_12_10_000001_sedes_y_horario_fuente_unica`. Antes estaban escritos tres
veces (tiendas, filas de Herramientas y `negocio.json` de los agentes) y ya no coincidían.
- **Tiendas**: `visible_publico` (el cliente la puede visitar), `nombre_publico`, `maps_url`
  (https) y `horario` propio opcional. Se editan en Gestión → Tiendas. El teléfono es interno.
- **Horario general**: Gestión → Ajustes (`HorarioAtencionPanel`, `EditorHorario`), clave
  `configuracion.horario_atencion` (JSON). Un solo horario (usuario, 2026-12-09).
  `SedesYHorario::normalizarHorario` valida: las tres llaves de días, `cierra > abre`,
  última cita entre la apertura y el cierre; la usan también `TiendaController` (horario
  propio). `utils/horario.js` repite la regla en la pantalla.
- **Listas de fabricación** (usuario, 2026-12-12: "un select de maderas que ni siquiera manejamos"): Gestión →
  Ajustes, una pastilla por mueble y cada lista (material, patas, estructura, tamaño…) con sus opciones. Son los
  selects de `specsConfig.js` que salen en Nueva orden, Editar orden y Producir para lo personalizado y lo nuevo.
  Se guarda solo lo cambiado en `configuracion.opciones_fabricacion` (JSON, clave `plantilla:campo`,
  `AjustesSistema::opcionesFabricacion`); sin la clave, la lista de fábrica. `SPECS_TEMPLATES` es reactivo y
  `utils/ajustesSistema.js` le aplica lo de Gestión al cargar. Lo guardado en órdenes viejas no cambia (Editar
  orden muestra el valor viejo aunque ya no esté en la lista). Sin migración.
  En **comedor y mesa** el material va en dos: **Material base** y **Material cubierta** (usuario, 2026-12-12: base
  metal con cubierta de madera, base madera con cubierta de piedra…; `material_base` / `material_cubierta`). Las
  órdenes viejas con `material` lo siguen mostrando (detalle, firma, PDF y ahora también Producción); una lista de
  Gestión guardada como `…:material` vale para las dos (campo `antes` en specsConfig) hasta que se cambie una.
  En la pantalla esas listas son pastillas + **"Otro…"** para escribir la que sea (`components/common/CampoOpciones.vue`,
  usuario 2026-12-12: "te obliga a seleccionar"), en Nueva orden, Editar orden y Producir; las medidas llevan la unidad
  dentro de la casilla. Un valor guardado que no está en la lista abre solo en "Otro…".
  **"De Costos"** (2026-12-14): en las listas de material (clave con `material`) quien tiene `acceso_costos` busca
  en los materiales de Costos (`GET /materiales?search=`) y agrega el nombre tal cual (sin repetir), para que la
  orden y la receta hablen del mismo material. No crea ningún enlace en la base: es el texto.
- **Calendario del negocio** (usuario, 2026-12-14, sin migración): `Support/CalendarioNegocio` es la regla única de
  qué día se abre. Orden: día especial de la tienda → día especial general → festivo (`FestivosColombia`, si el
  horario dice `cerrado_en_festivos`) → horario de la tienda o el general; sin horario en ningún lado, se cierra
  domingo y festivo. `GET /calendario?desde&hasta&tienda_id` (cualquiera con sesión) da los días cerrados; la app
  los cachea (`utils/calendario.js`, se olvida al guardar horario o días especiales) y `AvisoDiaCerrado.vue`
  avisa bajo la fecha prometida (Nueva orden, Editar orden, asignar fechas), citas, visitas y rutas de Despacho,
  con "Usar el …" (siguiente día abierto). El servidor frena con 422 + `errors.dia_cerrado` (`frenarSiCerrado`,
  `frenarHoraFuera` en citas) al crear cita/visita/ruta en día cerrado; `api/index.js` pregunta "Programar igual" y
  reintenta con `aunque_este_cerrado`. Fecha prometida de la orden: solo aviso, no frena. Tareas: los avisos de
  las 7–8:30 (atrasados/entregas, rutas, cotizaciones, gastos) no corren un día cerrado (`->when(abiertoHoy)`) y
  "Entrega próxima" cuenta días abiertos (`AlertarRetrasoProduccion::distanciasDeAviso`: el sábado con [1] avisa
  también lo del lunes). Tests en `CalendarioNegocioTest`.
- **Taller: pasos y días por mueble** (usuario, 2026-12-14, sin migración): Gestión → Ajustes, una pastilla por tipo
  de `SPECS_TEMPLATES`, los pasos en orden (de `tipos_proceso`) y los días de trabajo. `configuracion.plantillas_taller`
  (`Support/PlantillasTaller`, `{tipo: {pasos, dias}}`; un paso que no existe se descarta). Producción (arrancar la
  pieza) y Producir los traen marcados si la pieza no tiene pasos (no en restauraciones; sin despacho si va a la
  Reserva); se pueden cambiar. Nueva orden muestra `FechaSugeridaTaller` bajo la fecha prometida para lo
  personalizado: `GET /calendario/fecha-sugerida?tipos[]=` = días del mueble + espera del paso más cargado de su
  receta (piezas en cola ÷ pasos terminados por día en las últimas 4 semanas), en días abiertos; el mueble que más
  tarda manda. Ámbar si la prometida queda antes. Tests en `PlantillasTallerTest`.
- **Módulo apagado de verdad** (usuario, 2026-12-14, sin migración): `modulos.visible = false` ya no solo esconde el
  botón. La pantalla no abre ni por enlace (`moduloDeLaRuta` en el guard; Inicio, Gestión, Perfil y el detalle de
  la orden nunca se apagan), sus avisos no salen (`TiposNotificacion::MODULO_DEL_GRUPO` + `moduloDe`, revisado en
  `NotificacionService::crear`; ventas, pagos, órdenes y producción salen siempre) y sus tareas no corren
  (`->skip(Modulo::estaApagado(...))` en citas, cotizaciones, encargos, finanzas, despacho y facturación). Un módulo
  sin fila cuenta como encendido. Bonificaciones sigue calculando de noche aunque se apague (es plata). Tests en
  `ModuloApagadoTest`.
- **Cerrar una tienda** (usuario, 2026-12-14, sin migración): botón "Cerrar" en Gestión → Tiendas
  (`CerrarTiendaModal`). `GET /tiendas/{id}/cierre` muestra gente, stock libre/apartado y órdenes abiertas;
  `POST /tiendas/{id}/cerrar` (supervisor) pasa a cada persona a la tienda escogida por el mismo camino de
  Trabajadores (`ComisionController::trasladarPorCambioDeSede`: traslado en Bonificaciones desde hoy, equipo del mes
  siguiente) y deja la tienda inactiva con `cerrada_en`. El stock se manda antes con el Traslado de siempre (el
  botón abre `/surtir?tab=traslado&origen=ID`); las órdenes abiertas siguen siendo de la tienda. No cierra la
  fábrica ni la sede de independientes. Tests en `CerrarTiendaTest`.
- **Horario de cada tienda** (usuario, 2026-12-12: "no todos los almacenes tienen las mismas horas" y "1 solo
  apartado, no 2"): en la misma tarjeta del horario (`HorarioAtencionPanel`), pastillas General + una por tienda.
  Una tienda escoge "Igual al general" o "Su propio horario" (`PATCH /tiendas/{id}` con solo `horario`; null = el
  general). Es la columna `tiendas.horario` que ya se editaba en Tiendas; sin migración.
- **Días especiales**: tabla `dias_especiales` (`DiaEspecialController`, `/dias-especiales`,
  solo supervisor). Uno por fecha y sede, o uno por fecha para todas (null).
- **Herramientas**: `GET /herramientas` (sin `todas`) le suma al asesor una tarjeta por sede
  pública y el texto del horario, con los días especiales de los próximos 15 días
  (`herramientasAutomaticas`, `automatica: true`, id de texto `sede-N` / `horario`).
  Gestión → Herramientas (`?todas=1`) sigue viendo solo las filas editables.
- Lo que leen los agentes y la forma exacta del JSON: `docs/contrato-agentes.md`.

**Documentos (2026-10-15)** — pestaña *Docs.* (`components/gestion/DocumentosPanel.vue`,
`EditorAnexoGarantia.vue`, `EditorOrdenEntrega.vue`; `PlantillaDocumentoController`,
`Support/PlantillasDocumento`, tabla `plantillas_documento`, solo supervisores):
- **Anexo de garantías**: título, secciones (cada renglón un párrafo; se ordenan,
  agregan y quitan) y check list. Vista "Ver como el cliente" con `AnexoFirma`.
- **Orden de entrega** (la hoja del conductor, `pdf/orden_entrega`): título, rótulo del
  saldo, condiciones (con `{referencia}`, `{cliente}`, `{tienda}`, `{asesor}`), rótulos
  de las firmas, pie y renglones en blanco. Los datos del cliente, los productos, el
  total, los abonos, el saldo y lo pendiente salen de la orden; el rótulo del saldo en
  una entrega parcial ("se cobra en la última entrega") es fijo porque describe la regla.
- Guardar **crea una versión** (`Y-m-d`, `Y-m-d.2`…) con autor y nota; nunca se pisa ni
  se borra. Vigente = la última; sin filas vale el texto de fábrica del código
  (`AnexoGarantiaTexto`, `PlantillasDocumento::deFabrica`). "Usar este texto" en el
  historial carga una versión vieja al editor (al guardar queda como versión nueva).
- Cada anexo guarda su `version`: `publico`, `firmar` (ids de secciones/preguntas), el
  PDF y `respuestas_no` usan **la versión del anexo**, no la vigente. Un enlace enviado
  antes de un cambio se firma e imprime con el texto con que se envió.
- Los plazos de garantía **no** se leen del texto del anexo: tienen su propia plantilla.

**Plantillas de campos (2026-10-15)** — `Support/EsquemasPlantillas` describe cada una
(campos, tipo `texto|multilinea|parrafos|numero`, fábrica, datos entre llaves) y el
mismo editor (`EditorCampos.vue`) sirve para todas:
- **Datos de la empresa** (`empresa`): nombre corto y completo, NIT, dirección,
  teléfono, correo, web. Salen en los PDF (orden, cotización, acta, orden de entrega,
  anexo, hoja de ruta, liquidación — `PlantillasDocumento::empresa()` /
  `renglonEmpresa()`), en los asuntos y cuerpos de los correos y en los mensajes de
  WhatsApp. Reemplazó los "SODEGE" que salían al cliente (acta, cotización, resumen por
  WhatsApp). El logo sigue siendo `public/img/logo.avif`.
- **Plazos de garantía** (`plazos_garantia`): `Garantia::meses()` /
  `mesesDeGarantia()`; `Garantia::MESES` quedó como fábrica. Vale para lo que se
  reporte desde el cambio (cada garantía guarda su `vence_el`).
- **Cotización** (`cotizacion`): condiciones del PDF (`{valida_hasta}`; el renglón que lo
  lleva no sale si no hay fecha) y días de validez por defecto (backend y selector de
  Nueva orden, que agrega la opción si no es 8/15/30/60).
- **Acta de satisfacción** (`acta_entrega`): título, declaración (`{referencia}`),
  agregados para parcial/conforme/novedad y rótulo de la firma. El PDF usa la versión
  vigente **el día de la entrega** (`PlantillasDocumento::vigenteEn`); la pantalla de
  entrega (`EntregaDetalleModal`) muestra la declaración arriba de la firma.
- **Mensajes de WhatsApp** (`mensajes_whatsapp`): enlace de firma (Nueva orden y orden
  ya creada; deben llevar `{enlace}`), comienzo y final del resumen del pedido
  (`OrdenDetalleView`; productos y plata los arma el sistema) y saludo de Redes/Citas.
  Datos: `{cliente} {asesor} {empresa} {empresa_completo} {referencia} {enlace}`; un dato
  vacío se lleva el espacio de antes.
- La app los lee de `GET /textos-del-negocio` (cualquiera con sesión, sin plata) con
  `utils/textosNegocio.js` (`useTextosNegocio`, `rellenar`; fábrica de respaldo copiada
  de `EsquemasPlantillas`: si cambia allá, cambiarla aquí).

### 6.20 Empresas: SODEGE para varias empresas (Fase 5)

**SODEGE es el programa; Decasa es la empresa 1** (usuario, 2026-12-23: "quiero que usen SODEGE y
venderlo o alquilarlo a varias empresas… no tiene que haber datos predeterminados en el código de una
empresa en particular"). El camino es **una sola instalación y una sola base** para todas (como Trello),
con `empresa_id` en cada dato. Se hace por pasos chicos; lo que falta está en `docs/PLAN.md`, Fase 5.

**Paso 1, la empresa como dato (2026-12-23)** — migración `2026_12_27_000001_empresas`, solo agrega:
- Tabla `empresas` (`Models\Empresa`): `nombre`, `nombre_completo`, `slug`, `descripcion` (a qué se
  dedica: lo lee el asistente de IA), `logo` (ruta dentro de `public/` o enlace https) y `activa`. La
  migración deja a Decasa como la 1 con lo que el código traía escrito (o con lo guardado en
  Gestión → Documentos → Datos de la empresa), logo `img/logo.avif`.
- `usuarios.empresa_id` y `tiendas.empresa_id`, todos en la 1. Lo nuevo la recibe solo
  (`Models\Concerns\DeLaEmpresa`: la de quien lo crea o, sin sesión, la primera). `empresa_id` no
  está en `$fillable`: no se escoge desde afuera. **Todavía no filtra consultas** (ver PLAN).
- `Support\EmpresaActual`: con sesión, la empresa de la persona; sin sesión (catálogo público, firma,
  tareas de la noche) la primera activa. `nombre()`, `nombreCompleto()`, `descripcion()`,
  `sinNombreDeEmpresa('Decasa Norte')` → "Norte", `logoParaPdf()` (data URI para DomPDF, recordado
  por petición), `paraLaApp(?empresaId)`. Sin la tabla, un nombre neutro (`SIN_NOMBRE` = "Mi empresa").
  Se olvida en `CachesDePeticion`.
- **Lo que salía con "Decasa" escrito en el código ahora sale de la empresa:** la fábrica de "Datos
  de la empresa" (`EsquemasPlantillas`), el pie de la orden de entrega, el título y la pregunta del
  anexo de garantías (`AnexoGarantiaTexto::titulo()`, ya no la constante `TITULO`), el logo de los 11
  PDF y correos que lo pintan, el nombre en la hoja de ruta y el surtido, el asistente de IA ("Eres el
  asistente de negocios de {empresa} ({a qué se dedica})"; los ejemplos de tiendas con y sin meta
  quedaron sin nombres) y el cotizador de costos (`BomBuilder`). Para Decasa todo dice lo mismo.
- Guardar "Datos de la empresa" en Gestión → Documentos pone al día también `empresas.nombre` y
  `nombre_completo` (`PlantillasDocumento::guardar`): un solo nombre.
- `/auth/me` y el login mandan `empresa` (`id`, `nombre`, `nombre_completo`, `logo_url`). Las páginas
  públicas también: el catálogo (`/catalogo/:seccion`, `/c`, `/c/:slug`) y la firma del cliente (la
  empresa de quien mandó el enlace).
- En la app: `utils/textosNegocio.js` toma el nombre de la sesión guardada mientras cargan los textos
  y trae `nombreEmpresa()` y `sinNombreEmpresa(tienda)` (las etiquetas cortas de tienda de Inventario,
  Promociones, Finanzas y los Excel de Bonificaciones ya no quitan "Decasa " a mano). Asistente,
  mensaje de la orden de compra y de la cotización, catálogo público (encabezado "Decasa · Muebles y
  Decoración": antes decía solo "Muebles"), portada de catálogos y firma del anexo usan la empresa.
  Lo que es del programa dice SODEGE: el creador de los Excel, el respaldo de la base ("todas las
  empresas") y "usuario que ya tenga cuenta en SODEGE" de Perfil.
- **No se tocó a propósito:** las marcas de Alegra (`[DECASA-ORDEN-…]`, `DECASA-PAGO`, `DECASA-NC`:
  `EmitirFactura` busca por ellas antes de crear otra factura; cambiarlas crearía facturas dobles), la
  etiqueta `[DECASA]` de los logs (la usan para buscar en Render) y las zonas de numeración (paso 2).
- Pruebas en `EmpresaComoDatoTest`.

**Paso 2, el consecutivo de cada tienda en la base (2026-12-23)** — migración
`2026_12_27_000002_zona_de_numeracion_en_tiendas`, solo agrega:
- Antes `OrdenController::GRUPOS_SECUENCIA` buscaba la tienda por su nombre escrito en el código
  ("Decasa Norte" → Armenia, "Decasa Unicentro Pereira" → Pereira). Renombrar una tienda la sacaba de
  su consecutivo sin avisar. Ahora es `tiendas.grupo_secuencia` y se escoge en **Gestión → Tiendas →
  Número de las órdenes** (pastillas con los consecutivos que ya existen, o "Uno nuevo…").
- La migración lo llena con esa misma lista y la misma comparación (nombre exacto): Norte, Vía El Edén,
  Vía Jardines, Bodega Fábrica, Tienda Virtual e Independientes en `armenia`; Unicentro Pereira y
  Circunvalar en `pereira`; las demás (Feria…) sin consecutivo. **Ningún número cambia.**
- `Support\ZonasDeNumeracion`: `deTienda()` (lo que llama `OrdenController::grupoDeTienda`, que
  usan órdenes, cotizaciones —`cot_<zona>`— y `NumeracionOrdenes`), `porDefecto()` y
  `normalizar()` ("Eje Cafetero" → `eje_cafetero`; no deja `fv2`, `r`, `fb2` ni `cot_…`).
- Una tienda sin consecutivo numera con el **por defecto** (`configuracion.numeracion_zona_por_defecto`;
  la migración pone `armenia` solo si ese contador ya existe, que es lo que se hacía antes) y deja el
  aviso de siempre en el log. Una base nueva sin nada usa `general`.
- Un consecutivo nuevo crea su contador y empieza en 1 (antes, sin la fila, todas sus órdenes habrían
  salido con el 1).
- Cambiar el consecutivo de una tienda solo afecta las órdenes nuevas; la pantalla lo avisa. Las que ya
  tienen número no se mueven (pasar **una orden** a otra zona sigue siendo `NumeracionOrdenes::alCambiarDeZona`).
- Las pruebas que montan `tiendas` a mano sin la columna dicen las zonas de Decasa por configuración
  (`numeracion.zonas_por_nombre` en `TestCase`); en producción esa lista no existe. Pruebas en
  `ZonaDeNumeracionEnTiendasTest`.

**Paso 3, el logo desde Gestión (2026-12-23)** — sin migración (`empresas.logo` ya existía):
- **Gestión → Documentos → Datos de la empresa** tiene el campo **Logo** (tipo `imagen` en
  `EsquemasPlantillas`): Subir / Cambiar, Quitar y Deshacer. Se sube a Cloudinary, carpeta `empresa`, sin
  comprimir (pasarlo a JPG le pondría fondo negro a un PNG transparente). Al guardar, la versión nueva lo
  pasa a `empresas.logo`, igual que el nombre.
- Solo vale vacío (sin logo), el que ya tenía (el de Decasa es el archivo `img/logo.avif` del servidor) o
  una foto subida a nuestra cuenta (`UrlDeArchivo::esNuestro`): el servidor la descarga para los PDF.
- Lo leen todos los PDF (`EmpresaActual::logoParaPdf`, que pide el de Cloudinary en PNG y a 600 px con
  `comoPng`, porque DomPDF no pinta WEBP ni HEIC), el catálogo público (`logo_url`) y la sesión. El logo
  de la barra de la app y de la entrada es el de SODEGE (es del programa) y no cambia.
- `urlDelLogo` arma el enlace de un archivo del servidor con `APP_URL`: con `url()` salía `http://` en
  Render (la petición llega sin el https del proxy) y el navegador lo bloqueaba en el catálogo público.
- Pruebas al final de `EmpresaComoDatoTest`.

**Paso 4, los textos de muebles de la fábrica a la base de Decasa (2026-12-23)** — migración
`2026_12_28_000001_textos_de_decasa_en_la_base`, solo agrega:
- Lo que el código traía escrito y era de Decasa (anexo de garantías, anexo de restauraciones,
  declaración de diseños especiales con "Armenia, Quindío", mensajes de WhatsApp con 🛋️, reglas del
  cotizador de costos y listas de fabricación) **queda en la base como suyo** y la fábrica de SODEGE queda
  **neutra y corta** (decisiones del usuario: muestra sin nombre de empresa ni muebles; reglas del
  cotizador editables y vacías de fábrica; listas de hoy guardadas para Decasa). **Para Decasa no cambia
  ni una letra.**
- Columna nueva `plantillas_documento.origen`: vacía = guardado en Gestión; `inicial` = el texto con el
  que arrancó la empresa. La migración inserta como `inicial` **todas** las versiones de fábrica que pudo
  firmar Decasa (`2026-10` y `2026-12` del anexo, `restauracion-2026-11` y `restauracion-2026-12`,
  declaración y mensajes `fabrica`), sacadas del código de antes al JSON
  `database/migrations/datos/2026_12_28_textos_de_decasa.json` (el nombre de la empresa va como marca y se
  pone al migrar). Solo si existe la empresa con slug `decasa`; no inserta lo que ya está.
- `PlantillasDocumento`: la vigente es lo último guardado en Gestión y, si no hay, lo último `inicial`, y
  si tampoco, la fábrica del código. `vigenteEn(fecha)` igual (lo inicial vale para cualquier fecha). Un
  anexo firmado se lee con **su** versión (`deVersion`); si no la encuentra, con la vigente. El historial
  de Gestión → Documentos muestra lo inicial como "texto de fábrica", como antes.
- Fábrica neutra: `AnexoGarantiaTexto` versión `sodege-1` (garantía, exclusiones, cómo pedirla, entregas;
  preguntas de cobertura y entregas), `AnexoRestauracionTexto` versión `restauracion-sodege-1` (estado del
  producto, cotización, garantía, aceptación; sin check list), declaración versión `sodege-1` (sin ciudad
  ni muebles; `EsquemasPlantillas::version()`). Los nombres nuevos no chocan con ninguna versión de Decasa.
- Mensajes de WhatsApp: el rótulo del resumen del pedido ("🛋️ *Productos:*") ya no está escrito en
  `OrdenDetalleView`: es el campo `resumen_productos` de los mensajes (fábrica "📦 *Productos:*"). La
  migración se lo pone a Decasa con el 🛋️, también en las versiones que ya guardó en Gestión.
- **Costos → Tarifas → Reglas del negocio para el cotizador**: un renglón por regla
  (`configuracion.costos_reglas_cotizador`, máx. 3.000 letras, `PUT /configuracion/costos/reglas-cotizador`,
  quien tiene Costos o el ebanista). `BomBuilder::reglasDelNegocio` las pone en el prompt como "REGLAS DE
  NEGOCIO DE {empresa}"; sin reglas no va el bloque. A Decasa se le guardan las dos de siempre (comedores
  y sillas por separado; todo a pedido). Cómo se arma una receta (cambios de tela o medida, retapizado,
  ajuste de altura) sigue en el código: es del programa.
- **Listas de fabricación**: la migración guarda en `configuracion.opciones_fabricacion` las 29 listas de
  `specsConfig.js` de hoy (`datos/2026_12_28_listas_de_fabricacion_de_decasa.json`), sin pisar ninguna que
  Decasa ya haya cambiado en Gestión (tampoco la de antes de partirse, `antes`). Qué campos lleva cada
  mueble sigue en `specsConfig.js` hasta el paso de las palabras de muebles.
- Pruebas en `TextosDeDecasaEnLaBaseTest`; las de anexos, declaración y "no devoluciones" corren con la
  base de Decasa (`TestCase::conLosTextosDeDecasa`).

---

## 7. Usuarios, roles y permisos

- **Reemplazos y apoyos: la tienda con la que trabaja hoy (2026-12-22).** Trabajadores →
  ficha → "Va a otra tienda": **cubre a alguien** (`tienda_reemplazos.tipo = reemplazo`, el
  mismo renglón de Bonificaciones → Reemplazos, que ya no hay que poner a mano) o **va a
  apoyar** (`apoyo`, tipo nuevo, sin columna nueva: solo cambia la tienda, nunca la
  bonificación; `TiendaReemplazo::queSolapan` y `scopeQueCuentan` lo dejan fuera). Fecha de
  regreso obligatoria; "Cambiar fechas", "Ya volvió" (cierra ayer) y "Quitar". Lo registra
  quien puede administrar a esa persona (`RangoDeUsuarios`); no a supervisores ni
  independientes. Rutas `GET|POST /usuarios/{id}/reemplazos`, `PATCH|DELETE …/{rid}`,
  `POST …/{rid}/ya-volvio`, `GET /usuarios/reemplazos/equipo` (`UsuarioReemplazoController`,
  que llama `ComisionController::registrarMovimiento` / `editarMovimiento` / `quitarMovimiento`).
  Aviso `reemplazo_asignado` (grupo "Reemplazos") a quien va, a quien cubre y a la tienda.
  - **`tienda_default_id` (la ficha) no se toca.** `Usuario::tiendaDeTrabajo()` = la tienda de
    un movimiento vigente hoy en Bogotá (reemplazo, traslado o apoyo), si no, la ficha. Al día
    siguiente del regreso vuelve sola. Para consultas: `Usuario::trabajanHoyEn($tienda)`.
  - **Usan la tienda de hoy:** visibilidad, cobrar, editar y entregar órdenes (`Orden`), venta
    digital (`tienda_vendedor_id` al crear), inventario y stock por variante (`QuienMueveStock`,
    Kardex, Productos), Traslado, Surtir (lista de receptores con `trabaja_aqui` /
    `tienda_hoy_nombre`), Caja, Cartera, Citas, Visitas, Clientes, Redes, chat de la orden,
    facturadores de la tienda y `/auth/me` (`tienda_default_id` = la de hoy; `tienda_ficha_id`
    y `reemplazo` aparte; la app pinta la franja "Estás cubriendo a…" con `AvisoReemplazo`).
  - **Siguen con la ficha:** reportes y estadísticas por tienda (historial), Usuarios, Tiendas,
    rentabilidad y el asistente de IA (`AgentService`).
  - Lo que se le mandó a quien está cubierto (surtidos y traslados por aceptar) también lo
    acepta quien lo cubre hoy en esa tienda (`TiendaReemplazo::puedeValidar` / `dondeValida`);
    no se reasignan filas.
  - Reasignar una orden a quien está cubriendo: cuenta para la tienda donde estaba **el día de
    la venta** (`Orden::tiendaDelVendedorEnLaFecha`), no la de hoy.
  - Registrar un pago estando de reemplazo: la caja que viene escogida es la de donde está.

- **Tabla de acciones (2026-12-22): `App\Support\Permisos`.** Cada acción tiene clave
  (`produccion.manejar`, `cambios_plata.aprobar`, `orden.cobrar`…), lo que ve la gente, quién
  la hace en palabras y, si aplica, sobre qué registro (`Orden`). Cada módulo por persona es
  además la acción `modulo.<columna>` (lee `tienePermiso`). Se pregunta con
  `$usuario->puede('produccion.manejar')` / `puede('orden.cobrar', $orden)`; cada acción está
  registrada como Gate (`$u->can(...)`, `Gate::allows(...)`). Una clave que no existe revienta.
  La sesión (`/auth/me`, login) manda `permisos` = las acciones sin registro que tiene la
  persona, y la app pregunta `auth.puede('telas.recargar', respaldo)` (el respaldo es la regla
  de antes para una sesión guardada sin la lista).
  - **No cambió quién puede qué:** cada regla es la que estaba copiada en su sitio;
    `PermisosTest` las compara con las expresiones de antes en ~1.200 combinaciones de rol y
    marcas. 39 sitios ya preguntan a la tabla (Producción, Carga de trabajo, Procesos, Roles,
    Auditoría, Devoluciones, Garantías, Facturación, Telas, Prefabricados, valor del
    inventario, saldo a favor, reasignar vendedor, cambios de plata).
  - **Los módulos por persona no se movieron:** qué trae cada rol y lo que se agrega o quita
    sigue en `ModulosDeVenta` / `roles.modulos_venta` / `usuarios.modulos_ajustados`.
  - **Una regla de "quién puede" nueva va en la tabla**, nunca otra comparación de rol suelta.
    Quedan ~110 comparaciones de rol por pasar; muchas no son permisos sino alcance de datos
    ("el vendedor ve su tienda"), que se quedan donde están.

- `usuarios.rol` (string) — sincronizado vía `rol_id` con `Rol::rolEnElCodigo()`: en
  los roles de fábrica (`Rol::CLAVES_DE_FABRICA`: vendedor, supervisor, conductor,
  ebanista, despachador, costurero) es su clave; en los que crea la empresa
  ("Gerente", "Asesor"…) es la palabra de su **arquetipo** (`vendedor`,
  `supervisor`, `conductor`, `despachador`). Así un rol nuevo se comporta como su base
  en todo el código que pregunta `rol === 'supervisor'`. Los de **taller** se quedan
  con su clave (Tapicero, Lijador, Pintor… de fábrica ya funcionan así; `ebanista`
  les abriría costos en Consultas).
  El nombre que ve la gente sale de `rol_nombre` (`rol_id`), nunca de `rol`.
  Antes del 2026-11-19 un rol nuevo guardaba su clave y no era nada (un "Gerente" no
  aprobaba ni entraba a Gestión); la migración
  `2026_11_20_000001_roles_nuevos_se_comportan_como_su_base` puso al día a los que ya
  lo tenían. Decisiones del usuario sobre roles y módulos: `MEMORY.md` §2.
- **Banderas por usuario** (`usuarios.*`): `facturacion`, `independiente`,
  `acceso_redes`, `acceso_comisiones`, `acceso_reglas_comision`, `recarga_telas`, `acceso_telas`,
  `acceso_surtir`, `acceso_costos`, `acceso_proveedores`, `acceso_despacho`,
  `acceso_entregas`, `acceso_produccion`, `gestiona_produccion`, `acceso_reserva`,
  `acceso_nomina`, `acceso_finanzas`, `acceso_reportes`, `paga_comisiones` (estos dos el supervisor los tiene siempre), `acceso_compras`, `lleva_encargos`, `acceso_encargos`,
  `revisa_encargos`, `ve_todas_ordenes`, `ordenes_solo_suyas`, `puede_fv2_sin_iva`, `apto_comisiones`,
  `apto_produccion`, `no_usa_programa`, `notif_*`.
- **Vender como módulos** (2026-11-19, `App\Support\ModulosDeVenta`, front
  `utils/modulosDeVenta.js`): `acceso_nueva_orden`, `acceso_ordenes`, `acceso_clientes`,
  `acceso_cotizaciones`, `acceso_caja`, `acceso_consultas_costo`, `acceso_estadisticas`. Se
  prenden por persona en Trabajadores → ficha → Ventas, sea cual sea su rol (un conductor
  puede vender). El servidor los frena: lista de órdenes, crear orden / completar borrador /
  crear desde el anexo, cotizaciones, caja, pedir una consulta de costo, `stats/vendedores/me`
  y `stats/mis-tiendas`. Buscar, crear y abrir clientes pasa con Clientes **o** Nueva orden
  **o** Cotizaciones (`permiso:a|b|c`); exportar y el historial del cliente, solo Clientes.
  Abrir una orden por id sigue con `laPuedeVer` (producción, despacho y facturación la abren).
  Responder consultas sigue en el controlador (Costos). `Usuario::tienePermiso`: si la fila no
  trae la columna (esquemas de prueba), vale lo de antes (todos menos conductor/despachador).
  La migración `2026_11_20_000002_modulos_de_venta_en_usuarios` los prendió a todos los que no
  son conductor ni despachador. Un trabajador nuevo arranca con los 7 si es vendedor o
  supervisor (los predeterminados del Vendedor por rol vienen en la fase 3).
- **La cuenta de otro** (2026-12-26): el correo, la contraseña y "no usa el programa" llevan el mismo rango que
  los permisos (antes un supervisor le cambiaba el correo al super admin y entraba como él con Google). Los
  demás datos de un supervisor los sigue editando otro supervisor. Cambiar correo o contraseña pasa por
  `Usuario::cortarAccesos`: cierra las sesiones (menos la propia, si es ella misma), retira el permiso a los
  perfiles alternos y, con correo nuevo, suelta la cuenta de Google. A la persona le llega el aviso urgente
  `cuenta_cambiada`. Un super admin no se marca "no usa el programa" sin quitarle antes la marca.
  `UsuariosSeeder` no corre en producción ni trae contraseña (`SEED_PASSWORD` o una al azar). Tests en
  `CuentasSegurasTest`.
- **Entrar y sesiones abiertas** (auditoría de seguridad, 2026-12-26). Test `EntradaYSesionesTest`.
  - *Freno por cuenta* (`App\Support\FrenoDeEntrada`): a los 5 fallos seguidos hay que esperar 1 minuto, y cada fallo más
    alarga la espera (5, 15 y 30). Ni con la contraseña buena se entra mientras tanto. Se olvida al acertar, a las 24 h o
    si le cambian la contraseña. Al quinto fallo le llega a la persona el aviso urgente `intentos_de_entrada` (uno cada
    12 h). Lo mismo al escribir la contraseña actual en Configuración. Un correo sin cuenta se comporta igual. Google no
    tiene este freno.
  - *Pase del aparato* (`PaseDeAparato`, cabecera `X-Aparato`, `utils/paseAparato.js`): el aparato donde la persona ya
    entró lleva su propia cuenta de fallos y su propio cupo (10 por minuto); los demás comparten 30 por minuto (`throttle:entrar`).
    Así nadie la deja por fuera fallando a propósito. No abre nada sin la contraseña.
  - *Falta de uso* (`SesionesAbiertas`): se cierra a los **14 días** sin uso, o **7** si es supervisor, super admin o tiene
    Nómina, Finanzas, facturación o "También las paga". Máximo 60 días aunque se use a diario. Se cambian con
    `SESION_DIAS_SIN_USO` y `SESION_DIAS_SIN_USO_DELICADA`. `sesiones:limpiar` (4:10 a. m.) borra las que ya no sirven.
  - *Mis sesiones* (Configuración → Seguridad, `MisSesiones.vue`, `SesionesController`): los aparatos propios, cerrar uno o
    las demás, y quitarle el permiso a una cuenta que abre la sesión sola. Cerrar una sesión también le quita los avisos a
    ese aparato (`push_subscriptions.sesion_id`).
  - *Perfiles alternos*: al abrir la app, la principal mantiene al día la sesión de quien autorizó; la de quien no, vencida,
    sale del aparato y se le pide la contraseña.
- **Código para entrar** (segundo paso; auditoría S7, 2026-12-26). Reglas en `App\Services\SegundoPaso`, test `SegundoPasoTest`.
  - *Qué es:* además de la contraseña (o de Google), 6 números de una app como Google Authenticator (`CodigoDeApp`, TOTP
    estándar, sin librería ni servicio externo; el QR se dibuja en el aparato). **Obligatorio solo para los
    super admin** (usuario, 2026-12-28; antes también supervisores y quien maneja plata). A los demás se les ofrece en
    Configuración → Seguridad.
  - *Aviso de aparato nuevo* (a cambio de no obligar a los demás): si una cuenta de `SesionesAbiertas::esDelicada`
    (supervisores, Nómina, Finanzas, facturación, "También las paga", super admin) entra donde nunca había entrado, le llega
    un aviso urgente a la persona y otro a cada super admin (`AvisarAparatoNuevo`, por la cola). Avisa, no frena. Un aparato
    es conocido si trae un pase de esa persona (`PaseDeAparato::conocido`, cabecera `X-Aparatos`); borrar los datos del
    navegador o entrar en privado lo vuelve nuevo. Cuenta también la sesión que abre sola otra cuenta; al aceptar una
    invitación no.
  - *Plazo:* 7 días desde la primera vez que el servidor ve a la persona cuando ya le toca (`usuarios.dos_pasos_plazo`); la
    app lo recuerda una vez al día con "Después". Vencido, el middleware `segundo.paso` contesta 403 `falta_segundo_paso` a
    todo menos activarlo, ver quién es, sus sesiones y salir, y la app muestra solo eso (`PlazoSegundoPaso.vue`).
  - *"¿Cómo lo hago?"* (usuario, 2026-12-28, para quien nunca ha usado una app de códigos): botón junto a Activar, en el
    recordatorio y al lado del QR; abre los pasos encima, sin borrar lo que se lleva (`ComoSeActiva.vue`), distintos en el celular
    y en el computador, y qué hacer si algo no sale. Si cambia un botón de la activación, cambiar también ese texto.
  - *Entrar:* si toca, `/auth/login` y `/auth/google` contestan 409 con un `reto` cifrado (10 minutos, se cae al cambiar la
    contraseña) y sin sesión; `POST /auth/segundo-paso` recibe el código. Cada código sirve una vez, y tiene el freno de 5
    fallos con su aviso.
  - *Confiar en este aparato:* 30 días sin pedir el código ahí (la contraseña, siempre). Tabla `aparatos_confiables`, que
    guarda solo la huella; cabecera `X-Confianza`. Se olvida al cambiar la contraseña o el correo, o con "Pedirlo en todos".
  - *Perdió el celular:* 8 códigos de respaldo de un solo uso (se ven una vez; entrar con uno avisa). Sin ellos, quien le
    puede cambiar la contraseña se lo quita en Trabajadores → ficha: se le cierran las sesiones y al entrar lo activa de
    nuevo, sin plazo. Al único super admin, en el Shell de Render: `php artisan usuarios:quitar-segundo-paso correo`.
  - *Perfiles alternos:* una cuenta sin código no abre sola la de quien sí lo tiene: queda "por activar" y se entra con código.
  - Activarlo pide la contraseña (salvo recién entrado, 15 minutos) y cambiar de celular pide un código del de ahora. El
    secreto va cifrado con `APP_KEY`: **cambiarla obliga a todos a activarlo otra vez** (antes hay que quitárselo a cada uno).
  - `SEGUNDO_PASO=false` en Render lo apaga entero, por si un día nadie puede entrar.
- **Contraseña otra vez para lo grave** (S7, 2026-12-26). `App\Support\ClaveReciente`, test `ClaveParaLoGraveTest`. Con un
  celular ajeno abierto en la mano se mira, pero no se saca plata ni se queda uno con una cuenta.
  - *Qué la pide:* crear, cambiar o borrar un rol; en la ficha de alguien, el rol, los permisos, el correo, la contraseña o si
    usa el programa (el nombre, la tienda y lo demás no); crear a alguien que entra; quitarle a otro el código para entrar;
    y en Nómina, pagar (uno o todos), prestaciones, vacaciones, liquidaciones, adelantos y préstamos nuevos. Deshacer un
    pago no la pide.
  - *Cuánto vale:* 15 minutos en esa sesión. Recién entrado no se pide, salvo si la sesión la abrió sola otra cuenta. Se cae
    al cambiar la contraseña. Los fallos cuentan en el mismo freno de Configuración (5 y a esperar).
  - *Cómo va:* el servidor contesta 409 `pide_clave` **antes de guardar nada**; `api/index.js` abre `HojaClave.vue` y repite la
    petición. Ninguna pantalla hace nada. Una ruta nueva grave: `->middleware('clave')`; si depende de qué se cambia,
    `ClaveReciente::exigir($request)` en el controlador, antes de escribir.
- **Invitar con el correo real** (usuario, 2026-12-26: había cuentas con correos inventados y contraseñas que puso otro).
  Reglas en `App\Services\InvitarCuenta`, test `InvitarCuentaTest`.
  - *Quien ya existe:* Trabajadores → ficha → "Invitar con su correo real". Le llega un enlace a ese correo; al aceptarlo es la
    **misma persona** (mismo renglón de `usuarios`): solo cambia con qué entra. Hasta que acepte sigue entrando como hoy. Al
    aceptar mueren el correo y la contraseña viejos y se cierran sus sesiones; a quien invitó le llega un aviso.
  - *Por WhatsApp* (2026-12-28, en la misma hoja, es lo primero que se ofrece): no sale correo, el programa hace el enlace y
    abre WhatsApp con el mensaje, o se copia. Se ve una sola vez. Con Google el correo queda confirmado; con contraseña no,
    porque nadie probó que el buzón sea suyo (la llave empieza por `wa-`).
  - *Uno nuevo:* Crear usuario → "Invitar por correo" (viene escogido; "Ponerle contraseña" sigue estando). También al darle
    cuenta a quien no usaba el programa. Si el correo no sale, la persona queda creada y se reenvía desde su ficha.
  - *Aceptar:* `/invitacion/:llave` (pública, `InvitacionView`). Con Google basta un toque, y tiene que ser la cuenta invitada
    (en Gmail no importan los puntos ni lo que va después de "+"). Sin Google crea su contraseña. Quien maneja plata o
    permisos crea contraseña **aunque entre con Google**, porque se le vuelve a pedir para lo grave. Si tiene el código
    para entrar, se le pide igual.
  - *El enlace:* vence en 7 días, sirve una vez y solo hay uno vivo por persona. Se guarda su huella, no el enlace; solo
    sale por la API al hacerlo para WhatsApp, y no queda en el log (`RutaParaElLog`). Cambiarle el correo o la contraseña por otro lado lo anula.
  - *Quién invita:* quien le puede cambiar el correo (`RangoDeUsuarios`), con la contraseña otra vez.
  - *"Sin confirmar"* en la lista y la ficha: `usuarios.correo_confirmado_at` vacío. Se llena al aceptar o al entrar con Google.
  - Google solo aparece con `GOOGLE_CLIENT_ID` en Render y `VITE_GOOGLE_CLIENT_ID` en Vercel (el mismo valor). El botón es uno
    solo, `utils/botonGoogle.js`. Quien solo usa Google y quiera una contraseña: se la ponen en su ficha o lo invitan otra vez.
- **Páginas públicas que pide Google** (2026-12-28): `/sodege` (qué es el programa, `QueEsSodegeView`) y `/privacidad`
  (`PrivacidadView`, `GET /public/privacidad`), enlazadas desde la entrada. La política es el documento `politica_privacidad` de
  Gestión → Documentos: se edita ahí, con razón social y correo para datos personales; NIT, dirección y teléfono salen de
  Datos de la empresa. "Vigente desde" es el día en que se guardó (el texto de fábrica no trae fecha). Si el programa empieza
  a usar algo más de la cuenta de Google, o un dato personal nuevo, hay que decirlo ahí.
- **Solo archivos nuestros** (auditoría de seguridad, 2026-12-26). Test `SoloArchivosNuestrosTest`.
  - Todo lo que llega a la API en un campo de foto o archivo (`*_url`, `*fotos`, `*bocetos`, `soportes`, `imagenes`…, a
    cualquier profundidad) tiene que ser https y estar subido a **nuestra** cuenta de Cloudinary; si no, 422 diciendo cuál
    fue. Lo mira `SoloArchivosNuestros` por el **nombre del campo**, no ruta por ruta: un campo nuevo queda cubierto solo.
    Un enlace de verdad a otro sitio (mapa, chat) va en `SON_ENLACES`. La regla está en `App\Support\UrlDeArchivo`.
  - Un enlace de otro sitio que **ya estaba guardado** en algún registro se deja volver a mandar (editar una orden vieja).
  - No pasan por ahí el respaldo de la orden a medio hacer, el chat del asistente ni lo que mandan los agentes con su token.
  - Lo rechazado queda en el log de Render como `[archivo-ajeno]`. `ARCHIVOS_SOLO_NUESTROS=false` lo suelta sin tocar código
    (sigue frenando `javascript:` y `data:`).
  - Para los PDF, el servidor solo descarga de Cloudinary (no por `/fetch/`) y, si hay `AWS_BUCKET`, de ese balde de S3.
  - En la app, `utils/enlaceSeguro.js` frena en un solo punto el toque en cualquier enlace que no sea http(s), blob, tel,
    correo o WhatsApp. Para abrir desde código un enlace que viene de datos: `abrirEnlace(url)`, no `window.open`.
- **Excel sin fórmulas ajenas** (misma auditoría): `ReporteExport` escribe como texto lo que empieza por `=` (el nombre de un
  cliente puede venir de WhatsApp). Los que arma la app con exceljs ya lo hacían: ahí una fórmula solo sale de `{ formula }`,
  y nunca se le mete un texto escrito por alguien.
- **Quién ve lo que cuesta fabricar** (auditoría de seguridad, S11, 2026-12-26), en `App\Support\CostosVisibles`. Lo ven el
  supervisor, quien tiene Costos y el ebanista (`costos.ver`), y quien respondió la consulta. Los demás reciben solo el
  precio de venta en los tres sitios por donde se escapaba: `POST /calcular-precio-item`, el cotizador del chat y
  `/consultas-costo` (lista, detalle y ajustar precio). La respuesta se arma con lo que **sí** se manda; las notas de la IA
  que traen un precio y los motivos de revisión con cifras tampoco van. El cotizador pide `cotizador.usar` (Nueva orden,
  Órdenes, Cotizaciones o ver costos). La app pinta el costo solo si llega. Una respuesta nueva con costos pasa por aquí.
  Pruebas en `CostosSoloQuienLosVeTest`.
- **Cabeceras del navegador** (auditoría de seguridad, 2026-12-26), en `decasa-app/vercel.json`.
  - *Política de contenido* (CSP): de dónde puede cargar cosas la app. Scripts, solo los propios, el corto de `index.html` (por
    su huella) y el de Google para entrar; fotos y videos, de Cloudinary y del servidor; conexiones, a esos y al tiempo
    real. **Está en modo aviso** (`Content-Security-Policy-Report-Only`): no bloquea nada.
  - Lo que bloquearía llega al log de Render como `[front] csp` (`registrarPolitica` en `utils/registroErrores.js`): una vez
    por sitio en cada apertura, sin la dirección completa y sin lo de las extensiones del navegador.
  - **Un sitio externo nuevo se agrega a esa política**, también en `connect-src`: el service worker vuelve a pedir cada foto y
    cada letra, y para él todo es una conexión. Nada de scripts sueltos en el HTML (por eso la hoja de imprimir recetas se
    manda a imprimir desde la app).
  - `vite build` falla si cambia el script de `index.html` sin actualizar su huella, o si el servidor de los `rewrites` (o
    `VITE_REVERB_HOST`) no está en la política: al mudar el backend hay que cambiar los dos.
  - *Permisos* (`Permissions-Policy`): micrófono, ubicación, pagos, USB, bluetooth y compartir pantalla, apagados; cámara, solo
    la app. *Siempre https* (HSTS): Vercel ya lo ponía; la API en Render no lo mandaba y ahora sí (`SecurityHeaders`).
  - Test `CabecerasDeSeguridadTest`.
- **Cada quien en lo suyo** (auditoría de seguridad, 2026-12-26):
  - *Stock:* meter y sacar (`/inventario/entrada` y `/salida`) pasan por `QuienMueveStock::exigir`, igual que las
    variantes. Antes un vendedor podía subirle unidades a otra tienda. Test `StockSoloEnSuTiendaTest`.
  - *Devoluciones:* `GET /devoluciones` las muestra todas a quien trabaja con ellas (`devoluciones.recoger`: supervisor,
    Despacho, quien maneja Producción); a los demás, las de las órdenes que pueden abrir (`Orden::visiblesPara`).
  - *Sueldo* (`App\Support\QuienCambiaElSueldo`): el sueldo, la bonificación, la frecuencia, desde cuándo, el auxilio y la
    seguridad social los cambia solo quien tiene Nómina (también si van en `/usuarios`), y **nadie los suyos**, tampoco
    desde Nómina ni metiéndose en un grupo. Excepciones para no quedar trabado: no hay otra persona con Nómina, o es el
    único super admin. Solo frena si algo cambia de verdad. Test `NadieSeCambiaElSueldoTest`.
  - *Pagos:* ver §6.4, "Un pago a la vez".
- **Super admin y rangos** (2026-11-19, `App\Support\RangoDeUsuarios`). `usuarios.es_super_admin`
  es una marca encima del rol (el super admin sigue siendo supervisor y vendiendo). El primero
  se pone **solo desde la consola**: `php artisan usuarios:super-admin <correo>`. Con al menos
  uno activo: el super admin le cambia todo a todos y maneja Gestión → Roles; un supervisor le
  pone y quita permisos solo a quien no es supervisor (le puede dar cualquier módulo), los crea,
  y nunca da un rol de tipo supervisor; nadie se cambia sus permisos salvo el único super admin;
  nunca queda la empresa sin super admin. Aplica a `PUT /usuarios/{id}` (solo si de verdad
  cambia un permiso: la pantalla manda la ficha entera), crear, desactivar, cambiar contraseña y
  los avisos de la persona. **Sin ningún super admin, todo sigue como antes.** Cada cambio de
  permisos queda en `permisos_bitacora` (quién, a quién, qué) y si un supervisor da algo delicado
  (Facturación, Costos, Bonificaciones, Reglas, Nómina, Finanzas, Compras, Despacho) le llega el
  aviso `permiso_delicado` al super admin.
- **Cualquier módulo a cualquier trabajador** (2026-12-18): crear y editar usan la misma lista,
  `components/usuarios/ListaDeModulos.vue` (qué hay: `GRUPOS_DE_MODULOS` en `utils/modulosDeVenta.js`),
  completa para todos los roles. Cada módulo se da solo; su configuración sale al prenderlo. Quien
  no usa el programa no lleva módulos ni ajustes.
- **Los permisos van dentro de cada módulo** (2026-12-24). Salen al prender el módulo y, sin él, no valen
  (`ModulosDeVenta::DENTRO_DE`, aplicado en `quedan()`):
  - **Inventario** (`acceso_inventario`; antes lo veía todo el mundo): `edita_catalogo` (precio, nombre, fotos y datos;
    Gestionar sale en cualquier tienda, pero el stock, las variantes y el juego siguen con la regla de la tienda) y
    `crea_productos` (`POST /productos`, también desde Nueva orden; quien no tiene tienda escoge en cuáles queda).
  - **Reserva**: `edita_reserva` (botón Editar en cada tarjeta, `CompletarProductoHoja` con `editar`; mismo
    `PATCH /productos/{id}`, son los mismos productos) y `edita_prefabricados` (crear, cambiar, archivar y eliminar lo
    que todavía no se vende; ver y mover cantidades no lo pide). Este último se pregunta debajo de Producción si la
    persona no tiene Reserva (`vaEn` en `GRUPOS_DE_MODULOS`), porque Producción también ve Prefabricados.
  - Eliminar un producto a la venta sigue siendo solo de supervisor.
- **Un rol guarda cualquier módulo con su configuración** (2026-12-18, Gestión → Roles, la misma lista de la
  ficha con `para-rol`): `ModulosDeVenta::TODOS` = venta + día a día + delicados + configuración, en
  `roles.modulos_venta`. Fuera de los roles solo quedan `acceso_reglas_comision` (la da quien la tiene) y la
  marca de super admin. Al crear a alguien con ese rol sale tal cual; lo que se le cambie a la persona queda en
  `modulos_ajustados`. Cambiar el rol les cambia de una a todos los que lo tienen menos lo ajustado (la
  pantalla dice a cuántos y qué), y queda en `permisos_bitacora`. Lo ajustado se calcula contra las columnas de
  la persona (`ajustesDe`), no contra lo anotado: Encargos escribe las suyas directo.
- **Reportes, Finanzas y pagar Bonificaciones a quien no es supervisor** (2026-12-18): `permiso:acceso_reportes`
  (reportes, estadísticas de la empresa, cartera y saldos a favor; sin él, cada uno ve lo suyo),
  `permiso:acceso_finanzas` y `permiso:paga_comisiones` (pagar, deshacer, abonos, anticipos, metas, equipos,
  reemplazos, fuera del pool, recalcular; además de `acceso_comisiones`). Siguen siendo solo de supervisor:
  las reglas de bonificación, devolver plata, Trabajadores y Gestión.
- **Módulos de venta por rol**: `roles.modulos_venta` (null = los de su tipo: Vendedor sin Caja,
  Supervisor todos; `ModulosDeVenta::DEL_ARQUETIPO`) y `usuarios.modulos_ajustados` (solo lo que
  a esa persona se le agregó o quitó). Las columnas `acceso_*` de venta siguen siendo lo que lee
  todo el código y se recalculan con `ModulosDeVenta::aplicar` al cambiar el rol o sus módulos.
  La migración `2026_11_20_000003_super_admin_y_modulos_por_rol` guardó lo de cada uno como ajuste
  (los vendedores con Caja la conservan como "agregado"): nadie ganó ni perdió nada.
- Backend: middleware `role:` y `permiso:` + reglas en modelos/controladores.
  Frontend: computeds de `stores/auth.js` + guards del router.
- Independiente solo puede ser arquetipo vendedor o supervisor.
- Trabajador de fábrica: `no_usa_programa = true`, sin email/contraseña, no entra.

### Bitácora de auditoría (2026-12-21)

Tabla `auditoria` (migración `2026_12_21_000004_crear_auditoria`), pantalla Gestión → Auditoría
(`AuditoriaPanel.vue`, `GET /api/auditoria`, `AuditoriaController`). Cada creación, cambio y
borrado de los modelos con el trait `Models\Concerns\Auditable` queda con quién, cuándo, origen
(web / cola / consola), ruta, IP y `{campo: [antes, después]}`. Modelos: Orden, OrdenItem, Pago,
Cliente, Producto, ProductoVariante, ProductoVarianteConfig, Promocion, Material, Usuario, Rol,
Tienda, MetaTienda, Gasto, NominaSueldo, NominaPago, CajaMovimiento (lista y nombres en
`AuditoriaController::MODELOS`).

- **Una sola puerta:** `Support\RegistroAuditoria`. Fuera de una transacción escribe de una vez;
  dentro, junta los renglones y los escribe en un solo INSERT al confirmar (cada consulta cuesta
  ~200 ms). Lo de una transacción o punto intermedio que se deshace se descarta (escucha de
  `TransactionRolledBack` en `AppServiceProvider`). Si la bitácora falla, solo se anota en el log.
- Solo ve lo que pasa por Eloquent; lo que se cambia con `DB::table()->update` o `increment` no.
- Contraseñas y tokens: "(oculto) → (cambió)", nunca el valor. Textos de más de 1.000 caracteres
  se recortan. `updated_at` no se anota. Un modelo deja campos por fuera con `camposSinAuditar()`.
- Para algo masivo que no debe quedar (migración de datos): `RegistroAuditoria::sinAnotar(fn)`.
- La ve el super admin; mientras nadie lo sea, los supervisores. Solo lectura.
- Para auditar otro modelo: `use Auditable;` y su nombre en `AuditoriaController::MODELOS`.
  `Comision` quedó por fuera a propósito (se reescribe mucho al recalcular).

---

## 8. Tiempo real, notificaciones y tareas programadas

**Canales Reverb** (`routes/channels.php`): `ordenes`, `inventario`,
`produccion`, `despacho`, `notificaciones`, `notificaciones.{userId}`,
`supervisor`, `conductor.{id}`, `redes`.

**Notificaciones**: `NotificacionService::crear()` → fila en `notificaciones`
+ evento `NuevaNotificacion` + job `EnviarPush` (Web Push a todos los aparatos
suscritos). Sin `usuarioId` va a todos los supervisores activos.

**Avisos urgentes** (2026-11-17): un aviso `urgente` sale en rojo, fijado arriba
de la campana hasta que la persona lo abre o lo borra ("Leer todas" no los
toca), y en el celular se queda en la pantalla (`requireInteraction` en
`sw.js`). Son urgentes: (1) lo que el código ya manda así (cambios de plata,
garantías y devoluciones por decidir…), siempre; (2) cuando a alguien lo
arroban en el chat de una orden (clave `menciones`, de fábrica prendida); y
(3) los grupos de `TiposNotificacion` que cada uno escoja en Perfil → Avisos
urgentes, o un supervisor en Trabajadores → Notificaciones. Se guarda en
`usuarios.notificaciones_urgentes` (null = solo `menciones`). Solo se ofrece lo
que la persona tiene prendido y le puede llegar por su rol
(`TiposNotificacion::leLlegaPorRol`, más lo que ya le ha llegado alguna vez).
Ver el chat de la orden en pantalla (`POST /ordenes/{id}/mensajes/visto`) deja
leídos sus avisos de ese chat. Tests en `AvisosUrgentesTest`.

**Avisos que se repiten: uno por uno o un resumen al día** (2026-12-03). Las
tareas de la mañana mandan un aviso por cosa (cada producto atrasado, cada
entrega de hoy…). Cada persona escoge, por tipo, en Perfil → Avisos que se
repiten (o un supervisor en Trabajadores → Notificaciones): **Uno por uno** (lo
de siempre, de fábrica) o **Resumen del día**: UN aviso ("5 órdenes atrasadas")
que en la campana se despliega en la lista de órdenes; cada orden se abre con
sus productos, días, fecha prometida, vendedor y tienda, y botón "Ir a la
orden". Tipos (`TiposNotificacion::RESUMIBLES`): productos atrasados, entregas
de hoy, entregas próximas, rutas atrasadas (solo supervisores), cotizaciones por
vencer, citas y visitas del día. Se guarda en `usuarios.notificaciones_resumen`
(lista; null = todo uno por uno).
Cómo funciona: las tareas corren dentro de `NotificacionService::agrupando()`;
lo que iba para alguien con ese tipo en resumen se junta y al final se le manda
uno con `datos.resumen` + `datos.items` (máx. 200). Con una sola cosa, sale el
aviso normal. Apagado y urgente siguen igual (el resumen es urgente si algo de
la lista lo era). En resumen, atrasados y rutas traen **todo lo que sigue
atrasado**, no solo lo nuevo (`crear(..., soloEnResumen: true)`): uno por uno
eso se manda una vez (o los lunes) para no volverlo ruido. En vivo y en el push
el resumen va sin la lista (`datosLivianos`, el push no pasa de ~4 KB); la
campana la pide con `GET /notificaciones/{id}`. Al tocar el push se abre la
campana con la lista. Lo que pasa en el momento (marcar una pieza retrasada a
mano en Producción) sigue llegando suelto. Tests en `NotificacionesEnResumenTest`. En Trabajadores → Notificaciones la opción va **dentro del grupo** que la trae (Productos atrasados, Próximos a entregar, Despacho y entregas para las rutas, Cotizaciones, Redes o Visitas) y solo si está prendido; la respuesta trae `grupo` en cada resumible. **Productos atrasados ≠ rutas atrasadas**: lo primero es el producto de la orden que pasó la fecha prometida (le llega al vendedor de la orden y a todos los supervisores); lo segundo es la ruta de despacho que no salió el día programado (solo supervisores, grupo Despacho y entregas).

**Agenda** (`routes/console.php`, hora Bogotá; corre con el bucle
`schedule:run` del contenedor):

| Hora | Tarea |
|---|---|
| 03:00 | `respaldo:base` — volcado de la BD comprimido al correo |
| 06:30 | `comisiones:poner-al-dia` — marca listas y avisa |
| 07:00 | `AlertarRetrasoProduccion` |
| 07:30 | `AlertarRutasAtrasadas` |
| 08:00 | `RecordatoriosCitas` |
| 08:30 | `AvisarCotizacionesPorVencer` |
| 08:45 | `AvisarRevisionesEncargos` |

**Comandos artisan útiles**: `cotizador:benchmark`, `cotizador:test-aprendizaje`,
`fichas:reindex`, `fichas:importar`, `db:exportar-costos`, `excel:inspect`,
`ordenes:revisar-restauraciones`, `caja:cobros-de-entrega`, `decasa:surtir-tienda`,
`produccion:revisar-retrasos`. **Destructivos** (nunca en producción sin orden
expresa): `limpiar:ordenes`, `decasa:limpiar-datos`.

---

## 9. Base de datos

MySQL en producción (Aiven), SQLite en memoria en pruebas. 262 migraciones.
Tablas por dominio:

| Dominio | Tablas |
|---|---|
| Personas y acceso | `usuarios`, `roles`, `perfiles_alternos`, `personal_access_tokens`, `push_subscriptions`, `sessions` |
| Tiendas | `tiendas`, `tienda_trimestres` |
| Ventas | `ordenes`, `orden_items`, `orden_secuencias`, `orden_ediciones`, `orden_mensajes`, `orden_fijadas`, `ordenes_eliminadas`, `solicitudes_cambio`, `clientes`, `citas`, `anexos_garantia`, `garantias` |
| Plata | `pagos`, `caja_movimientos`, `comisiones`, `comisiones_bitacora`, `comision_anticipos`, `comision_anticipos_config`, `metas_tienda`, `tienda_asesores_comision`, `tienda_reemplazos` |
| Catálogo e inventario | `productos`, `producto_variantes`, `tipos_variante`, `tipo_variante_opciones`, `producto_variante_configs`, `inventario`, `inventario_variantes`, `inventario_variante_configs`, `inventario_variante_combinaciones`, `inventario_movimientos` |
| Telas y módulos | `catalogo_telas`, `inventario_telas`, `tela_reservas`, `producto_consumo_telas`, `modulos`, `modulo_items`, `herramientas` |
| Logística | `surtidos`, `surtido_tiendas`, `surtido_items`, `traslados`, `traslado_items`, `despachos`, `despacho_items`, `entrega_lineas`, `camiones`, `devoluciones` |
| Taller | `produccion`, `produccion_pasos`, `paso_trabajadores`, `produccion_retornos`, `tipos_proceso`, `proceso_trabajadores`, `perfiles_produccion` |
| Costos / IA | `fichas_tecnicas`, `ficha_tecnica_items`, `materiales`, `material_precio_historial`, `tarifas_proceso`, `salarios_cargo`, `configuracion`, `consultas_costo`, `consulta_costo_items`, `consulta_costo_desglose`, `consulta_costo_mensajes`, `estimados_ia` |
| Nómina | `nomina_sueldos`, `nomina_pagos`, `nomina_ausencias`, `nomina_prestamos`, `nomina_prestamo_cuotas`, `nomina_ajustes`, `nomina_producciones`, `nomina_bonificaciones`, `nomina_bonificacion_metas` (+ heredadas `empleados`, `nomina_items`, `nomina_periodos`) |
| Otros | `notificaciones`, `conversaciones_wa`, `proveedores`, `compras`, `encargos`, `encargo_revisiones`, `encargo_revision_items`, `catalogos`, `catalogo_paginas`, colas/caché de Laravel |

Estados importantes:
- `ordenes.estado`: `cotizacion, borrador, pendiente_cotizacion, pendiente_anticipo, en_produccion, listo_entrega, en_camino, devuelto, entregado, cancelado`.
- `devoluciones.estado`: `pendiente, a_produccion, reembolsada, cambio, cambio_mismo`.
- `garantias.estado`: `pendiente, por_recoger, en_taller, a_domicilio, cambio, resuelta, no_procede`.

---

## 10. Pruebas

- `tests/Feature` (83 clases) — nombradas por el caso de negocio que protegen
  (`ManuelaCubrioASebastianEnElEdenTest`, `PoolTrimestralSePagaUnaVezTest`,
  `NoSeDuplicaLaOrdenTest`, `EntregaPorProductoTest`…). Cada una arma su esquema
  SQLite a mano; `TestCase::completarEsquemaDeEntregas()` agrega lo que trajo
  "entregas por producto" y `prestarleASqliteLoQueEsDeMysql()` emula
  `CONVERT_TZ` / `DATE_FORMAT`.
- `tests/Unit` (6): nómina (auxilio, seguridad social, incapacidad), `RangoFechas`, tiempos de paso, variantes.
- Cómo correr y fallos preexistentes: `MEMORY.md` §4.
- No hay tests de frontend; la verificación es `npx vite build` + revisión visual.
- **CI** (`.github/workflows/ci.yml`, 2026-12-21): en cada push a `develop`, `main`,
  `release/*`, `hotfix/*`, `feature/*` y en cada PR corre la suite completa de PHPUnit y
  `vite build`, más `composer audit` y `npm audit` como aviso (no frenan). No despliega nada.

---

## 11. Despliegue e infraestructura

- **Backend → Render** (`render.yaml`, `decasa-api/Dockerfile`): `php:8.4-apache`
  con OPcache (`validate_timestamps=0`), límites de subida altos (fotos de entregas),
  proxy `/app` → Reverb `:8080`. `entrypoint.sh`: `migrate --force`, cachés de
  config/rutas/vistas/eventos, y en bucle con reinicio: `queue:work`,
  `reverb:start`, `schedule:run` cada 60 s. Variables secretas en el panel de Render.
- **Tiempo real solo desde la app** (2026-12-21): `config/reverb.php` acepta conexiones solo
  desde los hosts de `REVERB_ALLOWED_ORIGINS` o, sin ella, los de `CORS_ALLOWED_ORIGINS` +
  localhost (antes `*`). `REVERB_ALLOWED_ORIGINS=*` vuelve a lo de antes.
- **Conexión con la base** (2026-12-26, `config/database.php`): con la base en otro equipo va siempre
  cifrada. Antes no: `SSL_VERIFY_SERVER_CERT => false` a secas no pide TLS. Con `MYSQL_ATTR_SSL_CA` (el
  certificado de Aiven como Secret File) además comprueba que sea la base. `base:probar-certificado` dice
  si va cifrada o prueba un certificado sin cambiar nada; `DB_TLS=false` vuelve a lo de antes, aunque haya certificado. Si el archivo falta o no se
  puede leer, conecta cifrado sin comprobar y deja `[base-tls]` en el log (2026-12-28: la variable puesta dejó la API sin
  base). `entrypoint.sh` copia el certificado a donde lo lea Apache. Uno que no es el de la base sí la frena, a propósito.
- **Olvidé mi contraseña** (2026-12-28, `Services/RecuperarClave`, `Jobs/EnviarRecuperarClave`, sin tabla ni migración): en la entrada
  se pide un enlace al correo (`/nueva-clave#…`), vence en 60 minutos y sirve una vez. No se guarda: va firmado con la contraseña y el
  correo de ese momento, así que cambiar cualquiera de los dos lo anula. Al usarlo se cierran las demás sesiones; a quien tiene el
  código para entrar se le sigue pidiendo. Contesta lo mismo haya o no cuenta y todo se hace en la cola; máximo 3 correos por hora por
  persona. **Solo se manda a correos confirmados** (entró con Google o aceptó una invitación por correo): los inventados pueden ser de un extraño.
  A los demás no les llega nada y se avisa al super admin (`olvido_clave_equipo`) para que los invite por WhatsApp. La
  dirección del enlace sale de `FRONTEND_URL`, nunca de la petición.
- **Cada uno corrige sus datos** (2026-12-28, `MisDatosController`, `GET|PATCH /auth/mis-datos`, `MisDatos.vue`): en Configuración → Mi
  cuenta, su nombre, documento, teléfono y a quién llamar en una emergencia. Nada más: el correo y la contraseña van en Seguridad (piden la
  contraseña) y el puesto, los permisos, el sueldo y **la cuenta donde se le paga** los pone otra persona. El documento se guarda sin
  puntos y no se repite (no dice de quién es); el nombre tampoco se repite. Al cambiar nombre o documento les llega aviso a los super
  admin (`datos_cambiados_equipo`) y todo queda en la bitácora. El teléfono y la emergencia no viajan con el usuario
  (`$hidden`): solo salen ahí y en su ficha de Trabajadores, donde un supervisor cambia también documento y teléfono.
- **Pantallas de antes de entrar** (entrada, olvidé, contraseña nueva, invitación): todas van en `components/entrada/MarcoEntrada.vue`
  (la S de la marca en grande, `PlacasMarca.vue`) y la contraseña en `CampoClave.vue`. Los correos de la cuenta, en `emails/marco_cuenta`.
- **Correos** (2026-12-28, `config/mail.php`): el remitente (`MAIL_FROM_ADDRESS`) es del dominio propio, autenticado en Brevo, y
  puede no tener buzón. `MAIL_REPLY_TO` es el que alguien lee: ahí llegan las respuestas y el respaldo (o a `RESPALDO_CORREO`).
- **Respaldo diario cifrado** (2026-12-21): con `RESPALDO_CLAVE` en Render, el .zip del correo
  va con AES-256 (se abre con 7-Zip o WinRAR, no con el Explorador de Windows). **Sin la variable no
  sale** (2026-12-26): llega el correo de "FALLÓ la copia de seguridad". Si el servidor no pudiera cifrar, el respaldo falla y avisa (nunca sale en
  claro creyendo que va cifrado).
- **Frontend → Vercel** (`decasa-app/vercel.json`): reescribe `/api/*` y
  `/storage/*` al backend; el resto a `index.html` (SPA). Despliega por push a
  `main` o con el CLI desde la raíz.
- **Ramas** (Git Flow): `main` (producción, con tags) ← `release/*` ← `develop` (trabajo
  diario, directo); `feature/*` solo para algo grande; `hotfix/*` desde `main`. Ver `docs/flujo-de-ramas-git.md`.

---

## 12. Documentos existentes

| Documento | Para qué |
|---|---|
| `docs/PLAN.md` | **El único plan**: lo que falta y lo que tiene que decidir el dueño. Se actualiza cada vez que se hace algo |
| `docs/PROYECTO.md` | Cómo funciona cada módulo (este documento) |
| `docs/contrato-agentes.md` | Lo que leen y llaman los agentes de chat |
| `docs/comisiones-como-funciona.md` | Comisiones explicadas para el negocio |
| `docs/flujo-de-ramas-git.md` | Ramas y despliegue |
| `explicacion_modulo_comisiones.txt` | Histórico (tiene partes falsas); manda `comisiones-como-funciona.md` |

Los planes y análisis viejos (`plan-*.md`, `analisis-*.md`, la auditoría ERP, la revisión de
seguridad, la metodología por rol) se juntaron en `PLAN.md` el 2026-12-22 y se borraron; siguen en
el historial de git.
