# MEMORY.md — Memoria compartida del proyecto

Lo que un agente necesita saber y **no** se deduce leyendo el código o el
`git log`: decisiones del negocio, preferencias del usuario, trampas y estado
del trabajo. Reglas para mantenerlo en [`AGENT.md` §8](AGENT.md#8-cómo-mantener-la-memoria-del-proyecto).

Última revisión completa: **2026-10-07** (análisis módulo por módulo del repo).

---

## 1. Preferencias del usuario (cómo quiere que se trabaje)

- **No commit / push / deploy sin permiso explícito en ese momento.** El push a
  `main` redespliega Render y corta órdenes en curso (503). Cada "súbelo"
  autoriza solo esa subida. *(confirmado 2026-09-24)*
- **Notificaciones siempre al PWA** (push al celular), con
  `NotificacionService::crear`. Ninguna se borra ni se esconde sola; la campana
  pagina con `antes_de` / `siguiente`. *(pedido 2026-09-30)*
- **Diseño:** actuar como diseñador profesional siguiendo el patrón del programa,
  no inventar estética nueva. Revisar en 390 px y en modo oscuro. *(2026-10-06)*
- **Preguntar antes de cambiar una regla de plata.** Confirmar con datos reales
  (BD de producción en Aiven, **solo lectura**) cuando se pueda.
- Todo en español, con comentarios que explican el porqué con casos reales.

## 2. Reglas de negocio confirmadas (no "arreglarlas")

### Visibilidad de órdenes — "las ventas de la tienda son de la tienda"
Las ventas de una tienda son de la tienda **y** de quien las vendió: los
compañeros de la misma tienda las ven, cobran/abonan y editan. Si alguien se
cambia de tienda, lo vendido en la anterior sigue siendo de esa tienda y suyo;
lo nuevo ya no le sale a los de la vieja. No aplica a cotizaciones, borradores
ni independientes (lo de ellos es solo suyo). Implementado 2026-10-03 en
`Orden::laDeSuTienda()` + `scopeVisiblesPara` / `laPuedeCobrar` / `laPuedeEditar`;
tests en `VerOrdenesCompartidasTest`. El usuario lo ha pedido "siempre": nunca
limitar a un vendedor a solo lo suyo.

### Comisiones de tiendas con meta (pool)
- Pool = (ventas − meta) ÷ 1,19 × 5 %. Sin meta cumplida → $0.
- **Las 3 condiciones para cobrar no cambian nunca:** (1) el cliente pagó el
  50 % de la orden, (2) llegó el día 20 (o el cierre de trimestre en las tiendas
  trimestrales: Unicentro Pereira y Circunvalar), (3) la tienda llegó a la meta.
- El 50 % se mira **a nivel de TIENDA**, no por persona: una venta entra a la
  cuenta de la tienda cuando su cliente pagó la mitad; con esas ventas se mide
  la meta y se saca el pool. Todos los del equipo cobran igual (partido por días).
  Nunca dos compañeros con montos "listos" distintos por el pool.
- La META también se mide solo con ventas que tienen el 50 % pagado
  (ej. El Edén ago-2026: vendió $49,5 M, con 50 % pagado $39,6 M < $40 M → $0).
  Implementado como "libro del pool" (`ComisionController::libroDelPool`, commit
  c8eb083). Las tiendas trimestrales **todavía no** usan el libro.
- Se pagan todas de una por persona, no orden por orden.
- *Historia:* el 2026-09-23 se intentó quitar el requisito del 50 % (ca838c2) y el
  usuario lo rechazó con fuerza (revertido en 177f7f9).
- Explicación larga para negocio: `explicacion_modulo_comisiones.txt` (raíz).

### Comisiones de independientes (`ComisionIndependientes`)
Porcentaje fijo, sin meta. Venta → 5 % de lo suyo (÷1,19) para quien vendió.
Restauración → bolsón común de todas las restauraciones del mes; cada
independiente cobra el 5 % del bolsón completo. Si se comparte con un almacén
(`tienda_abonada_id`), a la meta del almacén le suma la mitad de la venta y el
almacén cobra su propio 5 %.

### Entregas por producto (plan `docs/plan-entregas-parciales.md`, fases A–D hechas)
Se entregan **productos, no órdenes** (`entrega_lineas`). Decisiones 2026-09-11:
en entrega parcial el pago es opcional, el saldo se exige en la última; la
comisión no cambia por la entrega (≥50 % pagado + fecha); en daños, el vendedor
anota las opciones que dio al cliente y **decide el supervisor**; cambiar producto
puede ser por el mismo o por otro de distinto valor (se recalcula el saldo).

### Cotizador IA de costos (`docs/plan-cotizador-ia.md`, fases 1–7 hechas)
"La IA arma la receta, el código calcula el precio." El sistema da **costo de
fabricación real**; la ganancia la pone el supervisor. Precio de venta sugerido =
costo × `factor_venta_sugerido` (default 2.0, editable en Costos → Tarifas).
Duplicados de `materiales` se marcan (`activo`, `equivalente_a_id`), nunca se
borran. **Fase 1b hecha el 2026-12-11 (sin subir):** la restauración también va por receta
(`BomBuilder::construirRestauracion` + `CostoCalculator`), venta sugerida = costo × 1,8
(`FACTOR_VENTA_RESTAURACION`, el factor de siempre; cambiarlo es regla de plata). Las telas de
`catalogo_telas` aún no son candidatas: la IA las manda a "consultar".

### Otras
- Descuento condicionado: solo vale si pagan en efectivo/transferencia; tarjeta,
  Addi u "otro" lo hacen perder. Tarjeta y Addi cobran franquicia (5,5 %) y no
  se comisiona sobre eso.
- Numeración: consecutivo por grupo (Armenia vs Pereira). FV2 y R (restauración
  pura) llevan serie propia. Borradores y "esperando precio" no gastan número.
- Un vendedor no cambia plata solo: lo pide (`SolicitudCambio`) y un supervisor
  aprueba.

## 3. Trabajo abierto / a medias

- **Venta de independiente abonada a una tienda** (`docs/plan-venta-abonada-a-tienda.md`):
  el documento dice "sin implementar", pero **ya está hecho**: migración
  `2026_08_06_000004_agregar_tienda_abonada_a_ordenes`, selector en
  `NuevaOrdenView` / `EditarOrdenModal`, y comisiones en
  `ComisionIndependientes` + `ComisionController::sincronizarAbonoAlmacen`.
  El plan quedó como histórico; la regla vigente es la de §2 "independientes".
- **Revisión de seguridad del backend** (2026-12-10): informe en
  `docs/seguridad/revision-backend-2026-12-10.md` (19 hallazgos). Arreglados **sin subir**:
  H5 (cerrar sesiones al desactivar/cambiar clave), H3 (solo supervisor cambia estados),
  H4 (fichas de costo del chat de IA con `acceso_costos`), H1 (canales de Reverb privados,
  back **y** front: subirlos juntos o el tiempo real queda caído hasta que estén los dos).
  H2 también arreglado. **Decisión del dueño (2026-12-10):** conductores, taller, despacho y
  roles creados en Gestión van **como un vendedor** con las órdenes (lo suyo y lo de su
  tienda; "ve todas las órdenes" abre todo) y con la plata (todo cambio de plata de quien no
  es supervisor va por `SolicitudCambio`, con el plazo de 5 días). Taller y despacho solo
  LEEN la orden desde sus pantallas. Regla para código nuevo: para "ve todo" usar
  `Usuario::veTodasLasOrdenes()`, nunca `rol === 'vendedor'` (falla abierta para los demás
  roles; los roles de Gestión tienen claves propias).
  **2026-12-11, sin subir:** segundo grupo arreglado (H8, H9, H10, H11, H12, H17; detalle en el
  informe, §5). Exportar clientes queda solo para el supervisor. Pendientes: H7 y H16 esperan
  decisión del dueño; H15 y H19 se revisan en el panel de producción; H6, H13, H14 y H18 son
  técnicos.
  Luego, también sin subir: H6 (fotos de PDF solo de Cloudinary/S3), H18 (sin datos de Aiven
  en el código) y freno de login por cuenta (10 fallos = 15 min, H19).
  Cuarto grupo, sin subir: H7 (**decisión del dueño 2026-12-11: el precio base lo cambia solo
  el supervisor**), H16 (**decisión: solo se usa lo nuevo**; se quitó `POST /restauraciones`),
  H13 (Laravel 13.46 y demás; queda 1 aviso bajo de `openai-php/client`) y H14. Solo faltan
  H15 y `FRONTEND_URL` (revisar en producción).
- Ramas remotas sin cerrar: `develop`, `feat/entregas-parciales`,
  `fix/comisiones-reemplazos`, `seguridad/hardening-auditoria`. Confirmar con el
  usuario si siguen vivas antes de basarse en ellas.
- Cotizador: constantes `ESCALA` y `× 0.70`
  en `AgentService` quedaron sin efecto y se pueden limpiar.

- **Rendimiento** (`docs/plan-rendimiento.md`): la causa n.º 1 de la lentitud
  era el limitador de peticiones guardando su contador en Aiven (8 consultas,
  ~1,7 s por llamada) y cada consulta cuesta ~200 ms (base lejos del servidor).
  **Fases 1, 3, 4 y 5 hechas el 2026-10-07** (1: d72eea0+57dfcdb, 3: d804596,
  4: 3dd6fef; 5 pendiente de subir al cierre de ese día). vapid-key 2,1 → 0,39 s,
  login 3,2 → 0,33 s, /api/c 6 → 1,2 s, comisiones y estadísticas con la mitad o
  menos de consultas. **Queda solo mudar Aiven a DigitalOcean San Francisco**
  (`do-sfo`, en vivo, la URI no cambia). Lo evaluado y descartado (cachear
  token, conexiones persistentes antes de mudar, índice de notificaciones…)
  está en el plan, Fase 5: no repetir ese análisis.
  Regiones confirmadas por
  el usuario (2026-10-07): **Aiven = DigitalOcean NYC, Render = Oregon** →
  recomendado mudar Render a Virginia (pasos en el plan, Fase 2). Aiven tiene
  la allowlist de IPs **abierta a todo internet**: cerrarla tras la mudanza.
  Falta saber el valor de `CACHE_STORE` en el panel de Render.

## 4. Entorno y pruebas

- Windows (LENOVO). PHP 8.4.25 en `C:\php\php.exe` (en Git Bash `/c/php/php.exe`
  o `export PATH="/c/php:$PATH"`), Composer `C:\php\composer.phar`, Node 24. Sin Python.
- `composer install` desde el sandbox falla con "Permission denied" al escribir
  zips; funciona sin sandbox.
- Tests: `/c/php/php.exe artisan test --filter Clase` (SQLite en memoria). La
  suite entera se queda sin memoria con `artisan test`: usar
  `/c/php/php.exe -d memory_limit=1G vendor/bin/phpunit`.
- **Fallos preexistentes** (recontado 2026-10-06: 690 tests, 10 fallos) en
  `AnularOrdenTest`, `CambioDeSedeTest`, `ConsumoTelasTest`, `ExampleTest`,
  `RegistrarAnticipoTest`, `SupervisorIndependienteTest`. Son esquemas SQLite
  montados a mano desactualizados. No atribuírselos a cambios nuevos; comparar
  por clase.
- Front: `cd decasa-app && npx vite build`.
- **Recontado 2026-10-07: 713 tests, 10 fallos preexistentes** (las mismas 6 clases).
- **Recontado 2026-10-08: 734 tests, 10 fallos preexistentes** (las mismas 6 clases).
- Herramientas instaladas el 2026-10-08 (skills, graphify, claude-security): ver `AGENT.md` §9.
- 2026-12-10: el usuario pidió skills de seguridad "para hacer pruebas y reforzar el
  sistema"; se instalaron 11 (Sentry, OpenAI, Trail of Bits, OWASP), lista en `AGENT.md` §9.
  `npx skills add` las copia a `.claude/skills/` (ignorado por git): hay que copiarlas
  también a `.agents/skills/` para que queden versionadas.
  Los agentes de chat tienen su propio `AGENT.md` en `Desktop/Agentes/`.
- **Trampa en worktrees:** no enlazar (junction) el `vendor` del repo principal.
  Laravel deduce la ruta base de la ubicación del `vendor` y el classmap apunta
  al `app/` del principal: los tests corren el código VIEJO sin avisar. Copiar
  el `vendor` y correr `composer dump-autoload` dentro del worktree.
- **Prueba diferencial antes de optimizar algo de plata:** `GUARDAR=dir` en
  `medir.sh` guarda cada respuesta; capturar con el código viejo (`git stash
  push -m <tag> -- app`), restaurar, capturar con el nuevo y `cmp`. Tiene que
  dar idéntico byte a byte. Así se hizo la fase 4 de rendimiento (comisiones).
- **Cachés estáticos** (por petición): registrar cada uno nuevo en
  `App\Support\CachesDePeticion::olvidarTodo()` — se limpia antes de cada
  trabajo de la cola y de cada prueba.
- **Medir rendimiento sin producción:** `bash decasa-api/scripts/perf/medir.sh`
  (esquema real en SQLite + datos sintéticos; cuenta consultas por endpoint y
  detecta N+1). Emula las funciones de MySQL que usa la app (FIELD,
  DATE_FORMAT, CONVERT_TZ, DATEDIFF…) y la vista `v_saldo_ordenes`, así que
  `/stats/*` y `/comisiones*` ya se pueden medir. En producción: cabecera
  `Server-Timing` y log `[lenta]` en Render.

### Ver pantallas sin backend (lo que funcionó 2026-10-06)
Servidor falso en Node (`http.createServer`, puerto 8787) que responde los
`/api/...` de la pantalla; Vite con config aparte (en scratchpad) con `root` =
decasa-app, alias `@`, proxy `/api` → 8787, plugins importados por ruta absoluta
y export de objeto plano; Chrome headless por CDP con el `WebSocket` de Node 24
(390×844, sesión falsa en localStorage: `token`, `usuario`, `perfiles`,
`perfilActivo`). Modo oscuro = clase `dark` en `<html>` (clave `app-dark`).

## 5. Infra y despliegue

- Front: Vercel, proyecto `sistema-de-ventas`, rootDirectory `decasa-app`.
  `npx -y vercel@latest deploy --prod --yes` desde la raíz (`.vercel/project.json`).
  Sin `.vercelignore` falla por `decasa-api/storage/logs/laravel.log` (>100 MB).
  Verificar con `vercel inspect <url>` = Ready.
- Back: Render (Docker, `render.yaml`). El contenedor corre Apache + `queue:work`
  + `reverb:start` + `schedule:run` cada 60 s, relanzándose si caen. Logs a
  stderr (pestaña Logs de Render). Caché en archivos (un solo contenedor).
- Regiones (2026-10-07): Render **Oregon (US West)**; Aiven **DigitalOcean NYC**.
  Si se mudan, actualizar esto.
- Variable `PROGRAMADOR_ACTIVO` (default 1) en `entrypoint.sh`: con dos
  servidores vivos, solo uno puede tenerla en 1 o las tareas diarias se duplican.
- BD: MySQL en Aiven (`defaultdb`). Respaldo diario 03:00 por correo
  (`respaldo:base`). **Los correos salen por Brevo (API), que rechaza adjuntos
  `.gz`**: el respaldo estuvo fallando ("Unsupported file format: gz", visto
  el 2026-10-07). Desde entonces va en `.zip` (permitido por Brevo). Antes de
  cualquier operación grande en la base (mudanza, cambio de plan), confirmar
  que llegó el correo del respaldo de ese día.
- Variables del front en Vercel: `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`,
  `VITE_REVERB_PORT`, `VITE_REVERB_SCHEME` (sin key → sin tiempo real, polling).

## 5b. Agentes de chat (repo aparte `C:\Users\LENOVO\Desktop\Agentes`)

Revisado 2026-10-07. `Agente-ws` (WhatsApp/Twilio) y `Agente-ig` (Instagram/Meta),
Node + OpenAI, cada uno con su repo en GitHub (DecasaSystem/Agente-ws, Agente-ig);
`core/` se copia a los dos con `npm run sync`. Se conectan con este sistema por
**dos vías**:
1. **HTTP:** `POST /api/redes/webhook` con `X-Agent-Token` (= `AGENT_TOKEN` aquí,
   `DECASA_AGENT_TOKEN` allá) → tarjeta en `conversaciones_wa` + aviso `redes`.
2. **La misma BD de Aiven:** leen `productos`, `inventario`, `tiendas`,
   variantes, `configuracion` y `conversaciones_wa`; escriben sus propias tablas
   (`clientes_wa`, `estado_usuario`, `pedidos`, `citas_agentes`, `wa_*`, `ig_*`,
   creadas por ellos, no por migraciones). `RedesController::silenciarBot`
   escribe en `estado_usuario` del bot al Tomar/Terminar.
**Renombrar columnas de esas tablas rompe a los bots sin aviso** (no hay tests
cruzados). El contrato está en [`docs/contrato-agentes.md`](docs/contrato-agentes.md)
y en `core/contrato-bd.js` allá (los bots lo verifican al arrancar y alertan).
Plan y bitácora: `Desktop/Agentes/PLAN-INTEGRACION-SISTEMA-VENTAS.md`. Fase 1 hecha
el 2026-10-07, **sin subir**: catálogos desde `herramientas`, `idempotencia` por
aviso, cancelación de cita, métricas en hora de Bogotá. Fase 2 hecha el
2026-10-08, **sin subir** y con 2 migraciones (`citas.cita_agente_id`,
`conversaciones_wa.archivada_at`). El dueño delegó las decisiones al criterio "el
sistema es dueño de la plata; los bots se adaptan; donde hay plata decide una
persona": archivar en vez de borrar; citas cruzadas por id; el pedido del bot solo
**pre-llena** Nueva orden (nunca crea órdenes solo); el bot no cotiza combinaciones
de dos o más tipos de variante con precio (las pasa a un asesor); stock por variante
no se construye hasta que el bot lo necesite.

Decisiones del dueño del 2026-10-08:
- **No abren en festivos** (Colombia). Los agentes los calculan solos (`fechas.js`) y no
  agendan citas esos días.
- **El agente de WhatsApp puede consultar los pedidos del cliente por su número**
  (`GET /api/agentes/pedidos`), "sin dar información de más": nada de montos ni datos
  internos, y solo el número verificado desde el que escribe.
- **"Eléctrica" no es una categoría**: es una opción de variante (silla reclinable Manual
  con palanca / Eléctrica con botón) que cambia el precio, como las medidas de las camas.
- Circunvalar cerró el 2026-08-27; los agentes ya no la ofrecen.
- Trampa: Nueva orden cobra la suma de `precio_adicional` sin mirar `afecta_precio` (la
  marca solo esconde el campo en Inventario).
- Lección de la auditoría: antes de tocar un bot, contrastar **cada dato que le dice al
  cliente** con su dueño en el sistema (catálogos, sedes, categorías, precios, juegos).

## 6. Trampas conocidas

- Basura versionada por accidente (comandos de tinker mal escritos):
  `decasa-api/count())`, `decasa-api/get()`, `decasa-api/pluck('categoria')`,
  `decasa-api/pluck('tarifa'`, y en la raíz `C:UsersLenovoDesktopconfiguracion_export.sql`.
  No contienen nada útil; se pueden borrar **si el usuario lo aprueba**.
- `decasa-api/costos_seed.sql` (4,7 MB) es el export de costos
  (`db:exportar-costos`); no lo regeneres sin motivo.
- `usuarios.rol` (string) se sincroniza solo con `roles.clave` al guardar
  `rol_id`; ~40 sitios comparan `$usuario->rol === '...'`.
- La venta digital cuenta para la tienda **del vendedor cuando vendió**
  (`ordenes.tienda_vendedor_id`), no la de hoy.
- Fechas: guardar UTC, razonar en Bogotá (después de las 7 p. m. UTC ya es otro día).
- El modelo `Orden` tiene `$appends` (`referencia`, `contacto_display`…): no
  dispares relaciones dentro de esos accesores (N+1 en listados).
