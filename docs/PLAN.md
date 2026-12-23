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

- **Mudanza de Render a Virginia** (Aiven está en NYC y Render en Oregón: ~200 ms por consulta).
  Es lo que más acelera todo el programa sin tocar código. Después, cambiar `decasa-app/vercel.json`
  si cambia la URL del backend.
- **Reusar la conexión a la base** (después de la mudanza): `DB_PERSISTENTE=true` en Render ahorra abrirla en cada
  petición. Antes, mirar que el máximo de conexiones del plan de Aiven sea mayor que los procesos de Apache
  (`MaxRequestWorkers`) + cola + programador + los dos bots.
- **Cerrar la lista de IPs de Aiven** (hoy abierta a todo internet), después de la mudanza: solo las
  IPs de salida de Render y la de quien administra.
- Poner `RESPALDO_CLAVE` en Render (el respaldo cifrado ya está programado) y **probar una vez
  restaurar** un respaldo.
- Confirmar en Render: `CACHE_STORE=file`, `FRONTEND_URL` y que no existan en producción las
  cuentas del seeder (contraseña conocida).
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
- Verificación en dos pasos para supervisores y super admin; cerrar sesión por inactividad; lista
  de sesiones abiertas.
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
- Aviso bajo de `openai-php/client` (revisar al actualizar dependencias).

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
