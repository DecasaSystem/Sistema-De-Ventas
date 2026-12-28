# PLAN.md — Lo que falta por hacer

**Es el único plan del proyecto** (usuario, 2026-12-22). No se crean otros `plan-*.md` ni
análisis sueltos: un pedido nuevo grande se agrega aquí como sección, y lo que se termina **se
borra de aquí** y queda contado donde vive lo hecho:

- cómo funciona → `docs/PROYECTO.md` (sección del módulo);
- decisiones, trampas y estado → `MEMORY.md`;
- qué se cambió → el `git log`.

Los planes y análisis viejos se juntaron aquí el 2026-12-22 y se borraron; siguen en el historial
de git (`git log --all -- docs/plan-cotizador-ia.md`, `docs/auditoria-erp-2026-12-21.md`…).

**Cómo usarlo:**
1. Antes de empezar algo, buscarlo aquí; si toca plata (💰), preguntar al dueño.
2. Al terminar: quitar el renglón (o la sección), documentar en `PROYECTO.md` y `MEMORY.md`.
3. Lo que el dueño todavía no confirma va en §6; las decisiones que tomó un agente por defecto
   están en `MEMORY.md` marcadas "falta confirmar".

Última revisión completa: **2026-12-22**, contra el código de `develop`.

---

## 1. Lo que se hace en los paneles (no es código)

Lo hace el usuario o el contador.

- **Correos que rebotan (2026-12-28):** el sistema manda por Brevo con remitente `@gmail.com` y Gmail los rebota.
  `decasa.com.co` ya está autenticado en Brevo (DNS en Hostinger; no tiene buzones). Falta, **con el cambio de `MAIL_REPLY_TO` ya en
  `main`**, poner en Render las dos a la vez: `MAIL_REPLY_TO` = un buzón que alguien lea y `MAIL_FROM_ADDRESS=ventas@decasa.com.co`.
  Después, en el Shell, `php artisan respaldo:base` y ver que llegue.
- **Mudanza de Render a Virginia** (Aiven está en NYC y Render en Oregón: ~200 ms por consulta).
  Es lo que más acelera todo el programa sin tocar código. Después, cambiar `decasa-app/vercel.json`
  si cambia la URL del backend.
- **Reusar la conexión a la base** (después de la mudanza): `DB_PERSISTENTE=true` en Render ahorra abrirla en cada
  petición. Antes, mirar que el máximo de conexiones del plan de Aiven sea mayor que los procesos de Apache
  (`MaxRequestWorkers`) + cola + programador + los dos bots.
- **Cerrar la lista de IPs de Aiven** (hoy abierta a todo internet), después de la mudanza: solo las
  IPs de salida de Render y la de quien administra.
- **Seguridad:** los pasos de §7.2, en orden, **antes** de subir `develop` a `main`.
- Confirmar en Render: `CACHE_STORE=file` y `FRONTEND_URL`.
- Separar procesos (web, cola, Reverb) y Redis para cola y caché, si se crece.
- Si se quiere Metabase o Looker Studio: crear en Aiven un usuario de **solo lectura** con `SELECT`
  únicamente sobre las vistas `bi_*` (ver `PROYECTO.md` §6.18), y después de subir la Fase 4 mirar en
  el log de Render que no salga `[vistas-bi]`.
- **Alegra:** el JWT "Sodege" vence el **11 nov 2027** (crear otro y cambiarlo en Render antes).
  El contador tiene que pedir a la DIAN resoluciones nuevas para **FEU** y **FP Pereira** (vencidas).

---

## 2. Hoja de ruta ERP (lo que queda de la auditoría del 2026-12-21)

Lo hecho de las fases 0, 1 y 2 está en `PROYECTO.md` (§6.1, §6.5, §6.6, §6.8, §6.11, §6.17, §7, §11).

### Fase 0 — Estabilizar (lo que queda)
- Sentry (o similar) en servidor y app, con alertas.
- Sesiones más cortas: el token de Sanctum dura 60 días en `localStorage`.
- CI: agregar `pint --test` y análisis estático (Larastan nivel 5) al `ci.yml`.

### Fase 1 — Cimientos (lo que queda)
- **Kardex con costo:** cada movimiento con `costo_unitario`; valor del inventario a costo al lado
  del de venta. Hoy el kardex no lleva costo (no hay costo por unidad confiable de los muebles).
- **Conteo cíclico:** contar unas referencias por semana en vez de todo el inventario.
- **Estados:** pasar el vigilante a estricto en producción cuando el log `[estado-orden]` lleve
  semanas limpio. El cambio a mano de una pieza (`PATCH /produccion/{id}`) sigue dejando ir de
  cualquier estado a cualquiera (decidir qué se permite). Faltan rutas, garantías y cotizaciones.
- **Motor de precios:** cuando el log `[precio-testigo]` esté limpio, que Nueva orden, cotización,
  Editar orden y Elena le pidan el precio al motor en vez de calcularlo.
- Bitácora: `Comision` no se audita.

### Fase 2 — Cadena de suministro y producción (lo que queda)
- Unidad de compra distinta de la de uso (compro rollo de 50 m, gasto por metro).
- **Planificación (MRP):** de las órdenes abiertas + mínimos, qué fabricar y qué comprar, con fechas
  (hoy son sugerencias sueltas: Qué fabricar, Sugerido para comprar).
- Control de calidad al terminar (lista de chequeo por categoría) y registro de reprocesos.
- Costos: historial del costo de cada ficha; alerta cuando el costo sube y el precio de venta no;
  indirectos de fabricación reales (hoy un % en 0).
- Finanzas con el **costo real** de producción (hoy el margen sale de las fichas, estimado).

### Fase 3 — Plata y cumplimiento
Hecho el 2026-12-22 (ver `PROYECTO.md` §6.4, §6.13 y §6.18b): cierre diario con arqueo, caja del
conductor apagada de fábrica, pasar el saldo a favor, el efectivo viejo de quien se vuelve independiente
se queda en su tienda, filtro de fechas y aviso de caja abierta; conciliación bancaria con extractos;
notas crédito desde el sistema; desprendibles, certificado laboral y ficha completa en Nómina. Política
de descuentos por rol: el usuario dijo que no por ahora.
- **Conciliación, lo que queda:** escoger la cuenta en el anticipo de Nueva orden y en la entrega (hoy
  solo en Registrar pago; la conciliación se la pone al cruzar). Probar con un extracto real de cada banco.
- **Alegra:** los **recibos de caja** ya los manda solos el interruptor "Registrar pagos" de
  Facturación → Ajustes (al facturar, cada pago con su cuenta); falta que el contador diga si lo
  prende (hoy los digita a mano como anticipos). La API de Alegra no documenta cruzar un anticipo con
  la factura, por eso no se mandan los abonos uno por uno al entrar. Documento soporte de compras a
  quien no factura, webhooks. Probar con una cuenta real: CUFE y PDF de la factura y la nota crédito.
- **Nómina electrónica (DIAN) y archivo PILA:** listas para hacer cuando el contador diga qué
  proveedor de nómina electrónica y qué operador de PILA usan (la ficha del trabajador ya guarda EPS,
  pensión, caja y ARL).

### Fase 4 — Datos e inteligencia (lo que queda)
Hecho el 2026-12-23 (ver `PROYECTO.md` §6.2, §6.3 y §6.18): embudo con motivo de pérdida y origen del
cliente, Reportes → Tablero con su diccionario, resumen por correo, vistas `bi_*`, de qué chat salió la
venta, ABC, sin movimiento, entregado a tiempo, cuello de botella y garantías por producto.
- Seguimientos programados de cotizaciones (recordar llamar al cliente en N días).
- Reporte pivote (escoger filas y columnas).
- Garantías por proveedor y por paso del taller; rotación del inventario (necesita costo confiable).
- Avisos de estado al cliente por WhatsApp (el usuario dijo que no por ahora: cuesta en Twilio y
  necesita plantillas aprobadas por Meta).

### Fase 5 — SODEGE para varias empresas
Decidido por el usuario el 2026-12-23: se vende o alquila a varias empresas **en una sola instalación y
una sola base** (como Trello), "personalizable, que cada empresa vaya metiendo las funciones que necesite,
sin datos de una empresa en el código". No hay prisa, pero se va preparando el camino. Campos
personalizados, API pública y webhooks: no por ahora. La contabilidad se queda en Alegra.
Hecho: paso 1, la empresa como dato; paso 2, el consecutivo de cada tienda en la base; paso 3, el logo
desde Gestión, y paso 4, los textos de muebles de la fábrica a la base de Decasa (`PROYECTO.md` §6.20). Lo
que sigue, en este orden y de a uno:
- **`empresa_id` tabla por tabla**, empezando por las que no tienen dueño claro: `configuracion` (la llave
  pasa a ser empresa + clave), `plantillas_documento`, `modulos`, `roles`, `productos`, `clientes`; después
  órdenes y todo lo que cuelga de ellas. Cada tabla con su migración que llena la 1.
- **El filtro (scope global por empresa)** en `DeLaEmpresa`, cuando todas las tablas lo tengan, con una
  prueba que cree dos empresas y revise que ninguna pantalla ni reporte muestra datos de la otra. Las
  consultas con `DB::table(...)` (no pasan por el modelo) hay que revisarlas una por una.
- **Lo que corre sin sesión:** tareas programadas (una vuelta por empresa), la cola, el catálogo público y
  la firma (el enlace dice de qué empresa es), el respaldo, Reverb (canales por empresa), cachés con la
  empresa en la llave, carpetas de Cloudinary por empresa, numeraciones y Alegra (token por empresa).
- **Agentes de chat (Elena):** hoy son de Decasa (otro repo, leen la base directo). Para otra empresa:
  cada agente con su `empresa_id` y el contrato (`docs/contrato-agentes.md`) filtrando por ella.
- **Alta de una empresa nueva** (super admin de la plataforma, distinto del super admin de una empresa) y
  cómo entra cada una (ver §6, preguntas de la Fase 5).
- **Palabras de muebles en pantalla** (Telas, Restauración, Taller, Ebanista, Mueble: cientos de textos):
  nombres por empresa, empezando por lo que se ve en el menú (ya se puede con Gestión → Módulos). Con eso,
  qué campos lleva cada mueble (`specsConfig.js`: las listas ya están en la base, los campos no).
- **Lo de muebles que quedó en el código después del paso 4:** la leyenda "no se hacen devoluciones de
  dinero" del PDF de la orden (`NoDevolucionesDeDinero`), los oficios de base del cotizador (carpintero,
  tapicero… en `ConfiguracionCostosController::eliminarCargo`), el mapa de categorías de `FichaRetriever`
  ('comedor' → 'BASES COMEDOR'), las categorías de muebles de `AgentService` y los plazos de garantía de
  fábrica (`Garantia::MESES`: 60/24/6). Al dar de alta una empresa: plantillas por industria (anexo,
  declaración, mensajes, reglas del cotizador, listas) que se copian a su base.
- Contabilidad propia: solo si el mercado la pide (decisión del usuario: se queda en Alegra).

### Arquitectura (cada vez que se toque el código, sin reescribir en bloque)
- Sacar a una Acción + `FormRequest` el método grande que se toque; `Policy` por modelo.
- Partir `ComisionController` (~7.000 líneas) por responsabilidad, con prueba diferencial byte a byte.
- Eventos de dominio (`OrdenCambioDeValor`, `PagoRegistrado`, `OrdenCancelada`) para no tener que
  acordarse de `recalcularTotal`, `sincronizarValorOrden`, avisos…
- Pruebas con las migraciones reales y retirar los `Schema::hasColumn` de la aplicación.
- Partir `NuevaOrdenView`, `OrdenDetalleView` e `InventarioView` en componentes y composables.
- ESLint + Vitest en lo que calcula en la app (pesos, descuentos, juegos, Excel de los jefes).

**Lo que no se recomienda:** reescribir el sistema o cambiar de framework; cambiarlo por un ERP
comercial; "arreglar" reglas de plata sin el dueño; hacer todo a la vez.

---

## 3. Pendiente por módulo

### Órdenes y permisos
- Módulos por trabajador, lo que falta del paso 3: en **Caja y Nueva orden**, de qué tienda; en
  **Inventario**, ver o cambiar y en qué tienda; Producción ver o mandar y Encargos ver o revisar
  (hoy son casillas sueltas).
- Listas de precios (por tienda, canal, temporada) con vigencia; reservar stock con vencimiento en
  cotizaciones aceptadas.
- El asistente de IA (`AgentService`) sigue con la tienda de la ficha, no con la del reemplazo.

### Bonificaciones
- **Listas es lo más lento del programa** (~227 consultas): guardar el resultado de cada mes ya
  cerrado y recalcular solo lo abierto. Toca plata: prueba diferencial byte a byte.
- Corregir o quitar un pago de un mes ya pagado que deja la orden bajo el 50 % no descuenta lo
  cobrado de más.
- "Un mes ya pagado no se vuelve a abrir": los independientes no están cubiertos
  (`pagarIndependiente` no omite órdenes que esperan).
- Un pago con tarjeta que llega después de pagada la bonificación baja la base, pero no se descuenta
  lo cobrado (sin decidir).
- Vista para que cada vendedor vea su propio avance (meta de la tienda, lo que le falta, lo que
  cobraría).
- Rendimiento: `/stats/vendedor/{id}` 45 consultas, `/stats/tiendas` 22, `ComisionIndependientes`
  5 por mes.

### Nómina (del análisis del 2026-11-18)
Las de plata se preguntan al dueño o al contador antes de tocarlas (§6).
- **A7.** El préstamo se descuenta de ciclos anteriores a su fecha; un trabajador diario paga una
  cuota por día.
- **C1.** Vacaciones `adelantado` y `con_nomina` se restan del costo con montos distintos (neto vs
  bruto) y en el mes de `fecha_pago`.
- **C2.** El área (producción, ventas…) sale del rol de hoy: cambia los meses cerrados. Congelarla
  en el pago.
- **C3/C4.** Préstamos fuera del flujo de caja; ajustes negativos que no son costo ("Herramienta")
  bajan el costo de la nómina.
- **D1.** Quitar a alguien de nómina esconde lo que se le debe: avisar o mandar a Liquidación.
- **D3.** Faltas anotadas antes de que entre a nómina se descuentan.
- **D4.** Dos pagos de la misma persona a la vez pueden pasarse del saldo del préstamo
  (`lockForUpdate` sobre el trabajador); lo mismo `prestaciones/pagar` con doble clic.
- **D5.** `Prestaciones::vacaciones($id)` liquida a todos para quedarse con uno (lento).
- **D6.** Bonificaciones por producción: revisar que el cuadro no deje huecos entre tramos.
- **E.** El historial trae solo los últimos 100 pagos, sin paginar; "El ciclo vuelve a quedar
  pendiente" muestra `total` y no lo entregado.
- RRHH: documentos y dotación en la ficha, aviso de vencimiento de los contratos a término fijo (la
  fecha ya se guarda), asistencia desde el celular, calendario de vacaciones.

### Finanzas
- Estacionalidad real (Holt-Winters, contra el mismo mes del año anterior) cuando haya 13 meses de
  datos (mediados de 2027).
- Ideas: rentabilidad por vendedor (ventas − comisión − sueldo),
  metas financieras ("hay que vender $X por día hábil"), préstamos a empleados como cartera.

### Producción y taller
- "Trabajo suelto" anotado en el sistema para la hoja del taller (lo que no pasa por el tablero;
  necesita tabla nueva).
- Pasar la hoja del taller a la bonificación por producción de Nómina: solo si el dueño lo decide.
- Recoger un mueble para garantía no es parada de ruta (se marca a mano "Ya llegó al taller").

### Garantías
- Reporte de garantías (cuántas, por producto, por causal, tiempos); costo como % de la venta; NPS
  después de entregar.
- La línea del producto (élite/promocional/económica) como campo, para que la vigencia salga sola.
- Reparaciones a domicilio fuera de Armenia: el transporte no se cobra desde el sistema.

### Despacho
- Orden de paradas con Google Maps, ubicación del conductor, aviso automático al cliente por
  WhatsApp, costo de cada ruta.
- `/despacho/cola` manda la orden completa (~4,5 KB por orden): mandar solo lo que pinta. Hoy la cola
  es corta, así que no urge.

### Clientes, Redes y Elena
- Ficha 360, **fusionar clientes repetidos** (hoy solo se avisa al crear), segmentos, consentimiento
  de datos (Ley 1581), cupo de crédito para empresas.
- Elena: no sabe de promociones (cotiza a precio de lista); los `npm run eval` de ventas no se han
  corrido (cuestan); en el repo `Desktop/Agentes`, los recordatorios de cita parecen calcularse en
  UTC (el de "2 h antes" saldría 7 h antes); conectar a los agentes el horario de la base
  (Gestión → Ajustes).

### Cotizador IA
- `AgentService::ESCALA` y el `× 0.70` siguen en un camino viejo (línea ~725): revisar si ese camino
  aún se usa y, si no, quitarlo.

### Gestión, usuarios y notificaciones
- Impuestos configurables, secuencias editables (prefijos y consecutivos por tienda), unidades de
  medida, plantillas de correo/WhatsApp.
- Avisos al cliente con plantillas; horario de "no molestar"; escalamiento si nadie atiende.

### App (front)
- Un 401 de una petición de fondo cierra todos los perfiles del aparato, no solo el que falló.
- Errores que salen solo en el PWA del celular: mirar los `[front]` del log de Render antes de
  arreglar nada (versión vieja abierta días, mensajes genéricos, `window.open` después de un
  `await`…).
- Cartera (`/stats/cartera`) y Pendientes (`/reportes/pendientes`) mandan la lista entera: paginar o
  pedir el detalle al tocar.
- Menor: al soltar el recorte de un video queda pegada una escucha de `pointercancel`
  (`AgregarVideo.vue`).

### Seguridad
- Todo lo de seguridad está en **§7** (auditoría del 2026-12-24). La fase A ya está en el código.

---

## 4. Integraciones que valdría la pena

| Integración | Para qué | Prioridad |
|---|---|---|
| Alegra (documento soporte, nómina electrónica) | Quitar digitación y cumplir DIAN | Alta |
| Bancos por API (en vez de subir el extracto) | Conciliar sin descargar archivos | Media |
| Sentry | Errores con alertas | Alta |
| Pasarela de pago (Wompi / Bold / PSE) | Enlace de pago en la cotización y la firma remota | Media-alta |
| WhatsApp Business (plantillas) | Avisos de estado al cliente | Media-alta |
| Addi | Saber cuándo aprueba y desembolsa | Media |
| Google Maps Routes | Orden de paradas y tiempos | Media |
| Metabase / Looker Studio | BI sin programar cada reporte (las vistas `bi_*` ya están; falta el usuario de solo lectura en Aiven) | Media |
| API pública + webhooks | Que otros sistemas se conecten | Media (si se vende a otras empresas) |

---

## 5. Lo que hay que probar en producción con el primer uso

- Subida real a Cloudinary de un **video** (la firma con `transformation` + `format=mp4`) y de un
  **PDF** como `raw`.
- El asistente de IA con el modelo real: que llame `guiar_en_la_app`.
- La orden que se crea sola al firmar desde la cola: que el usuario de la sesión no salga `null`.
- Alegra con la cuenta real (campos del CUFE y del PDF en la respuesta).
- El primer resumen por correo del lunes (que llegue y se vea bien en el celular).
- Las vistas `bi_*` en MySQL (no hay MySQL aquí para probarlas).

---

## 6. Decisiones que tiene que tomar el dueño (o el contador)

Hasta que contesten, el sistema sigue con el valor de hoy. Al contestar: quitar de aquí y anotar en
`MEMORY.md` §2.

**Negocio en general**
1. Fase 5: ¿cómo entra cada empresa? ¿Todas por la misma dirección y el correo dice de qué empresa es
   (recomendado), o cada una con la suya (decasa.sodege.com)?
2. Fase 5: ¿quién da de alta una empresa nueva: solo el dueño de SODEGE, o se puede registrar sola (con
   prueba gratis)? ¿Se vende (pago único) o se alquila (pago mensual)?
3. ¿Con qué costo se valoran los muebles fabricados (estimado de la ficha o real del taller) y los
   importados (última compra o promedio)?

**Bonificaciones**
4. Quien reemplaza y cobra "un % de lo que vendió" (regla apagada): ¿espera el 50 % y el día de
   pago? (hoy sí). ¿Entra ese día al reparto de restauraciones y de almacén? (hoy no).
5. ¿Los Excel los sacan todos los que tienen Bonificaciones? (hoy sí).
6. "Cada cuánto se liquida" con fecha solo puede empezar el primer mes de un trimestre: ¿de acuerdo?
7. Jessica Rincón sale con $241.596 como independiente en septiembre: ¿se le debe o ya se le pagó?

**Finanzas** (hoy con un valor por defecto en Finanzas → Ajustes)
8. IVA: ¿bimestral o cuatrimestral? ¿Se descuenta el de las compras? ¿Retenciones, ICA?
9. ¿El costo de producción por fichas sirve como estimado del margen?
10. ¿El 5,5 % de franquicia (tarjeta y Addi) va como gasto financiero?
11. ¿Se registra el saldo de caja y bancos (al menos una vez al mes)?
12. ¿Cómo se reparten los gastos generales entre tiendas? (hoy por ventas)
13. ¿Quién registra gastos sin ver la utilidad?
14. ¿Desde qué mes se quiere el histórico?
15. Revisar con el contador los porcentajes de nómina y prestaciones (SMMLV, fechas, vacaciones,
    indemnización).

**Nómina** (dueño o contador)
16. B1: subir un sueldo también mueve ciclos cerrados sin pagar. ¿Sueldo con fecha "desde"?
17. B2: la falta de un día completo no quita el auxilio de transporte ni la seguridad social de ese día.
18. B3: la incapacidad la paga entera la empresa (desde el día 3 la EPS paga el 66,67 %).
19. B4: ¿el bono por producción es salario? (cambia aportes, prestaciones e indemnización).
20. B6: la seguridad social del trabajador es un valor fijo, no el 8 % de lo devengado.
21. B7: vacaciones antes del año: ¿se dejan?
22. B8: la indemnización cuenta años de 365 días ÷ 360 (~1,4 % de más).

**Facturación**
23. Con el contador: el modo "por cada pago" (factura de anticipo) y el trato de Addi.
24. Ventas de independientes se facturan; sin cédula se pide; los pagos se registran en Alegra.

---

## 7. Plan de seguridad (auditoría del 2026-12-24)

Auditoría de `develop` (`c7f8b31a`). **Fase A hecha en el código el 2026-12-26** (S1 a S5) **y, de la fase B, S6 a S14 y S16** (ver `PROYECTO.md` §7); faltan
los pasos de los paneles (7.2) y las fases B a D. Al arreglar un punto se borra de aquí y se
cuenta en `PROYECTO.md` y `MEMORY.md`. Esta sección dice por dónde se puede entrar: que el repositorio sea privado.

Cómo se comprobó cada punto:
- **Probado**: se corrió contra el código y pasó.
- **Leído**: sale del código, no se ejecutó.
- **Aviso**: lo reporta la revisión de librerías; no se intentó explotar aquí.

Ningún sistema queda "sin ninguna vulnerabilidad". La meta es cerrar lo conocido, que lo que falle haga poco daño y
enterarse rápido.

### 7.1 Resumen

| # | Gravedad | Qué | Quién puede | Comprobado |
|---|---|---|---|---|
| S2 | **Alta** | Contraseñas de 8 usuarios que estuvieron en el repo: falta cambiarlas | Quien lea el historial | Probado |
| S5 | **Alta** | Base de datos abierta a todo internet; falta poner su certificado | Internet, con la clave | Leído |
| S15 | Media | La política de contenido del navegador solo avisa: falta que bloquee | — | Probado |
| S17 | Baja | Listas abiertas a cualquier sesión | Cualquier usuario | Leído |
| S18 | Baja | Envíos y subidas sin límite propio; registro de errores público | Internet / con sesión | Leído |
| S19 | Baja | Mensajes de error con detalles internos | Con sesión | Leído |
| S20 | Baja | Despliegue: versiones sin fijar, tiempo real como root, archivos basura | — | Leído |

### 7.2 Pasar todo esto a producción (v1.2.0)

Revisado el 2026-12-26 sobre `3335c38a` (sin las invitaciones por correo, que vinieron después): 10 commits, se une a `main` sin choques, la app compila y pasaron las 2.072
pruebas. Trae **3 migraciones** que solo agregan (`2026_12_31_000001` a `000003`; con las invitaciones son 4): probadas sobre el esquema de `main`,
corren, no quitan columnas ni cambian lo que hay y repetirlas no hace nada. No se probaron contra MySQL de verdad; el SQL
que se le manda se revisó. No cambia nada de lo que leen los agentes. **Lo hace el usuario, en este orden:**

**Antes** (nada de esto cambia el programa, si en Render se guarda con **"Save only"**: guardar y desplegar lo reinicia).
1. **`RESPALDO_CLAVE` en Render**: 20 caracteres o más, guardada fuera del correo. Sin ella no vuelve a salir el respaldo.
2. **Certificado de Aiven**: descargarlo (Aiven → CA certificate) y dejarlo en Render como Secret File `aiven-ca.pem`.
   **Todavía no** poner `MYSQL_ATTR_SSL_CA`.
3. **¿La base acepta la conexión cifrada?** Es lo único que podría dejar el programa sin base. En el Shell de Render, con la
   versión de hoy (solo mira, no muestra la clave). Tiene que decir "BIEN" y un cifrado; si no, poner `DB_TLS=false` antes de subir:
   ```
   php -r '$v=fn($k)=>getenv($k)?:""; $u=$v("DB_URL")?parse_url($v("DB_URL")):[]; $d=fn($a,$b)=>isset($u[$a])?urldecode($u[$a]):$v($b); try{$p=new PDO("mysql:host=".$d("host","DB_HOST").";port=".$d("port","DB_PORT"),$d("user","DB_USERNAME"),$d("pass","DB_PASSWORD"),[PDO::MYSQL_ATTR_SSL_CIPHER=>"DEFAULT",PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT=>false,PDO::ATTR_TIMEOUT=>15]);echo "BIEN: ".($p->query("SHOW STATUS LIKE ".$p->quote("Ssl_cipher"))->fetch()[1]?:"conecta SIN cifrar"),"\n";}catch(Throwable $e){echo "NO CONECTA: ".$e->getMessage(),"\n";}'
   ```
4. **Dos super admin**, en el Shell: `php artisan usuarios:super-admin correo` (si ya lo es, lo dice). Si uno pierde el celular,
   el otro le quita el código. Sin ninguno, los rangos no frenan nada.
5. **Contraseñas que estuvieron en el repo:** cambiar las de las 8 cuentas (después de subir también sirve invitarlas con su
   correo real: al aceptar, la vieja muere) y desactivar `admin@`, `vendedor@` y
   `conductor@decasa.com` si existen. Siguen en el historial de git: lo que protege es cambiarlas. Si el usuario de base
   `decasa_app` se creó con la clave del script, cambiarla también.
6. **Avisar a la gente:** solo los super admin tienen que activar el código (con Google Authenticator u otra, 7 días); a los
   demás supervisores no se les pide nada nuevo. A quien lleve 14 días sin entrar (7 si maneja plata) se le pide la contraseña; quien entra con Google y paga nómina o
   cambia permisos necesita saber la suya.
7. En Vercel, que el último despliegue de `develop` diga **Ready**: la compilación se frena a propósito si
   `VITE_REVERB_HOST` no es el servidor que está en la política de `vercel.json`. En GitHub, que el CI esté en verde.
8. Que haya llegado el respaldo de ese día.
9. **Entrar con Google** (hoy no está configurado; sin esto la invitación pide crear contraseña). En Google Cloud → APIs y
   servicios: configurar la pantalla de consentimiento (externa, "en prueba", con los correos de la gente en Usuarios de prueba) y crear un ID de cliente de
   OAuth tipo *Aplicación web* con origen autorizado `https://sistema-de-ventas-olive.vercel.app`. El ID va igual en Render
   (`GOOGLE_CLIENT_ID`) y en Vercel (`VITE_GOOGLE_CLIENT_ID`, que toma efecto en el siguiente despliegue). El secreto no se usa.

**Al subir:** a una hora sin ventas (sábado por la tarde o domingo), con `release/1.2.0` y su tag. Servidor y app van en la
misma subida; el orden en que terminen no importa, pero con la app vieja abierta algunas cosas piden recargar.

**Después, el mismo día:**
1. Entrar, abrir una orden y Nueva orden. En los logs de Render, las 4 migraciones en DONE.
2. `php artisan base:probar-certificado`: tiene que decir que va cifrada.
3. `php artisan base:probar-certificado /etc/secrets/aiven-ca.pem`: si dice "Bien", poner
   `MYSQL_ATTR_SSL_CA=/etc/secrets/aiven-ca.pem` (reinicia el servidor: también a hora tranquila).
4. `php artisan respaldo:base`: que llegue y abra con la clave. Después, borrar del buzón los viejos sin cifrar y probar una
   restauración.
5. Activar el código con un celular de verdad en las dos cuentas de super admin y guardar los códigos de respaldo.
6. **Invitarse uno mismo primero** (Trabajadores → su ficha) o a una cuenta de prueba, y ver que el correo llega y abre. Después,
   invitar a los demás: los que tienen correo inventado salen con "Correo sin confirmar".
7. **Publicar la app de Google:** llenar razón social y correo en Gestión → Documentos → Política de privacidad y que la revise un
   abogado o el contador. Después, en Google Cloud → Marca: página principal `https://sistema-de-ventas-olive.vercel.app/sodege`,
   política `https://sistema-de-ventas-olive.vercel.app/privacidad`, dominio autorizado `sistema-de-ventas-olive.vercel.app`; y en
   Público, Publicar. Desde ahí ya no hay que anotar a nadie.
8. Subir una foto y registrar un pago de verdad. Buscar en los logs `[archivo-ajeno]` y `[front]`, ese día y los siguientes.

**Si algo sale mal** (variables de Render, sin tocar código):

| Qué pasa | Qué poner |
|---|---|
| El programa no conecta con la base | `DB_TLS=false` **y** quitar `MYSQL_ATTR_SSL_CA` si estaba (en `main` todavía hacen falta las dos) |
| Nadie puede entrar por el código | `SEGUNDO_PASO=false` |
| No deja guardar fotos o papeles | `ARCHIVOS_SOLO_NUESTROS=false` |
| Otra cosa grave | Volver a la versión anterior en Render y en Vercel: la base sirve para las dos |

**La semana siguiente:** IPs de Aiven (§1): solo Render, los bots y quien administra. Pasar la política a bloquear (S15).

Quedó pendiente de código:
- Revisar cómo se conectan los **agentes** a la base (repo aparte): pueden tener el mismo problema de ir sin cifrar.
- Un usuario de base para cada bot, con permiso solo sobre las tablas de `contrato-agentes.md`, y otro sin permisos de
  estructura para la aplicación (las migraciones sí los necesitan).
- Dos avisos sin arreglo disponible: `openai-php/client` (bajo; `openai-php/laravel` no deja subirlo) y `unzipper`/`uuid`,
  que trae `exceljs` (la app solo escribe Excel: no usa esa parte). Por eso los avisos del CI siguen sin frenar.

### 7.3 Fase B — Siguiente (dos o tres entregas chicas)

**S7. Por mirar de la entrada** (lo demás se hizo el 2026-12-26):
- Los fallos se cuentan en la caché de archivos: un despliegue los borra, y con dos contenedores habría que pasarla a Redis.
- Mirar en producción qué cabeceras llegan para saber la dirección real de quien entra (`X-Forwarded-For` se falsifica
  llamando directo a Render); hoy no se usa.

**S15. Cabeceras: pasar de aviso a bloquear.** Las cabeceras están (2026-12-26, `PROYECTO.md` §7). Una semana después de
estar en producción:
- Buscar `[front] csp` en los logs de Render. Cada renglón dice qué se bloquearía. Si es algo nuestro, se agrega a la
  política; si es una foto vieja de otro sitio, decidir si se vuelve a subir.
- Sin avisos nuestros: en `decasa-app/vercel.json`, cambiar `Content-Security-Policy-Report-Only` por
  `Content-Security-Policy`. Es lo que más limita el daño si algún día se cuela código en una página.

### 7.4 Fase C — Endurecer

- **S17. Mínimo necesario:** `/proveedores`, `/reserva/inventario`, `/reserva/resumen`, `/inventario/desglose-variantes`,
  `/garantias/opciones`, `/camiones` (correo del conductor) y `/produccion/trabajadores` (calificaciones) contestan a
  cualquier sesión. El asistente de IA le muestra la caja de su tienda, órdenes y clientes a un vendedor sin mirar si tiene
  esos módulos: que `PermisosAsistente` use los mismos permisos de las pantallas.
- **S18. Límites:** correos de cotización (`reenviar-cotizacion`, `/cotizaciones/{id}/enviar`), `/upload/foto`,
  `/upload/firma-video` y tope diario de gasto en IA. `/errores-front` es público: bajar el cupo sin sesión.
- **S19. Errores:** `reenviarCotizacion`, `CotizacionController::enviar`, `UploadController`, `DespachoController` (Cloudinary)
  y `SolicitudCambio` devuelven el mensaje interno. Contestar algo claro y dejar el detalle en el log.
- **S20. Despliegue:** fijar versiones de `php:8.4-apache` y `composer`; Reverb, cola y programador con un usuario sin
  privilegios; quitar `count())`, `get()`, `pluck(…` y `C:Users…configuracion_export.sql`; `.env.example` con
  `APP_DEBUG=false`.
- `Usuario::$hidden` solo esconde `password`: agregar `google_id` y lo de nómina, por si una consulta nueva carga a la
  persona completa. `guardarPerfilesAlternos` no debería contestar el correo de cualquiera.
- CORS deja entrar a cualquier vista previa de Vercel del proyecto: solo la dirección fija en producción.
- Cambiar una pieza del taller: un vendedor puede marcar "listo" una de sus órdenes sin pasar por los pasos. *Decisión (7.6).*

### 7.5 Fase D — Que siga seguro

- Prueba automática que recorra **todas** las rutas con cada rol y falle si una nueva contesta sin tener permiso declarado
  (es la clase de error de los ya cerrados S8, S9 y S11).
- Dependencias: revisión semanal; altas y críticas en menos de 7 días.
- Alertas: Sentry, y aviso al super admin por muchos fallos de entrada, correo cambiado, permisos delicados y descargas
  grandes de clientes.
- Guardar los secretos en un gestor y cambiarlos una vez al año o cuando alguien se va: Aiven, Cloudinary, OpenAI, Alegra,
  correo, `AGENT_TOKEN`, VAPID, Reverb, `APP_KEY` (ojo: cambiarla invalida lo cifrado con ella, también los códigos para entrar).
- Segundo paso en GitHub, Render, Vercel, Aiven, Cloudinary, OpenAI, Alegra, el correo y la cuenta de Google.
- Salida de un trabajador: desactivar el mismo día (ya cierra sus sesiones) y revisar perfiles alternos.
- Qué hacer si pasa algo (una hoja): a quién llamar, cómo cerrar todas las sesiones, qué claves cambiar, qué respaldo usar.
- **Datos personales (Ley 1581):** no se encontró en el código una política ni la autorización del cliente, y se guardan
  cédulas, direcciones y firmas; parte pasa por OpenAI. Consultarlo con un abogado.
- Antes de vender SODEGE a otra empresa (Fase 5): separación por `empresa_id` probada en cada tabla y una prueba de
  intrusión hecha por alguien de afuera.

### 7.6 Lo que decide el dueño

1. ¿Puede el vendedor marcar "listo" una pieza del taller?
2. Quien tiene Nómina ya no se cambia su sueldo, pero todavía puede anotarse a sí mismo una bonificación, horas extra o un
   adelanto, y subir el valor de un sueldo que también es el suyo: ¿lo hace otra persona, o basta un aviso?
3. Un vendedor ya no puede anotar un pago en la caja de una tienda que no es la de la orden, la compartida ni la suya:
   ¿hay algún caso real (ej. un independiente que recibe en otra tienda) que haya que dejar pasar?

### 7.7 Lo que se revisó y está bien

- Consultas a la base con parámetros: no se encontró inyección SQL. Ningún modelo acepta cualquier campo.
- Tiempo real por canales privados; cuentas desactivadas no entran aunque tengan sesión.
- Google: se revisa para qué aplicación es el token y que el correo esté verificado. Bots: token comparado sin fugas.
- Firma a distancia: enlace de 48 caracteres al azar, vence, no se firma dos veces y se frena si la orden cambió.
- Avisos, citas, visitas, chat de la orden, cotizaciones, conciliación, facturación, saldos a favor, reglas y pagos de
  bonificaciones revisan quién pregunta. Nómina y Finanzas completas tras su permiso.
- El servidor solo descarga fotos por https, sin seguir redirecciones. Lo que escribe la IA se limpia antes de mostrarlo y
  sus herramientas solo leen.
- No se encontraron llaves de Aiven, OpenAI, Brevo, Google ni Cloudinary en el código ni en el historial (se buscaron por
  su forma conocida).

### 7.8 Lo que esta auditoría NO cubrió

- Producción y los paneles (Render, Vercel, Aiven, Cloudinary, GitHub): no se entró. Si el repositorio es público, S2 pasa
  a crítica.
- El repo de los agentes (`Desktop/Agentes`), que lee la misma base: merece su propia revisión.
- Nómina, Finanzas y Costos: se revisó quién entra, no cada cálculo. `OrdenController` y `ComisionController` se leyeron
  por partes.
- Prueba de intrusión contra el sistema vivo. El XSS se probó solo en Chrome, no en Safari ni Firefox.
