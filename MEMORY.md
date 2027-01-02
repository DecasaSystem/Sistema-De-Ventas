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
- **Se trabaja directo en `develop`, sin una rama por función; a `main` solo cuando él pida
  desplegar** (usuario, 2026-12-15: se habían juntado 120 ramas y había trabajo perdido en
  ellas). Reglas en `AGENT.md` §3.2.
- **Notificaciones siempre al PWA** (push al celular), con
  `NotificacionService::crear`. Ninguna se borra ni se esconde sola; la campana
  pagina con `antes_de` / `siguiente`. *(pedido 2026-09-30)*
- **Diseño:** actuar como diseñador profesional siguiendo el patrón del programa,
  no inventar estética nueva. Revisar en 390 px y en modo oscuro. *(2026-10-06)*
- **Preguntar antes de cambiar una regla de plata.** Confirmar con datos reales
  (BD de producción en Aiven, **solo lectura**) cuando se pueda.
- Todo en español, con comentarios que explican el porqué con casos reales.
- **Un solo plan: `docs/PLAN.md`** (usuario, 2026-12-22: "solo deja uno que se actualice cada que hagan
  algo y va a ser el único"). Se juntaron ahí los 17 planes y análisis de `docs/` (lo hecho se
  borró, lo pendiente quedó) y se borraron los archivos. No crear otros `plan-*.md`; al terminar algo,
  quitarlo de `PLAN.md` y contarlo en `PROYECTO.md` y aquí. Reglas en `AGENT.md` §8.
- **En pantalla se dice "Bonificaciones", no "Comisiones"** (dueño, 2026-11-05: "todo, incluso
  los nombres de los Excel"). Solo cambió lo que ve la gente: menú, pantallas, Ayuda, Excel
  (y sus archivos `bonificaciones_*.xlsx`), avisos, mensajes de error y el asistente. El código,
  la ruta `/comisiones`, la API, los permisos (`acceso_comisiones`) y las tablas siguen
  llamándose "comisiones" (cambiarlos rompería enlaces, avisos ya mandados y a los agentes).
  Un texto nuevo del módulo se escribe con "bonificación". Ojo: Nómina ya tenía sus propias
  "bonificaciones" (por producción del taller); son otra cosa. En este archivo y en los docs
  técnicos se sigue diciendo "comisiones".
- **En pantalla tampoco se dice "pool": se dice "bonificación de la tienda"** (usuario, 2026-12-21,
  **sin subir**, sin migración: "una palabra que entiendan todos"). Cambió en Bonificaciones, Ayuda, Reglas
  (nombres y explicaciones de `ReglasComision`), Listas, detalle de la orden ("No sumar a la bonificación de
  la tienda"), notas que manda `ComisionController` y el prompt del asistente. Donde no cabe o se repetiría:
  "Bonificación" a secas o "bonificación del trimestre". El código, las llaves (`pool`, `parte_pool`,
  `forma_pago`), las reglas (`pct_pool`, `reparto_pool`) y los comentarios siguen con "pool". Un texto nuevo
  del módulo se escribe con "bonificación de la tienda".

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

**Ver no es tocar** (usuario, 2026-12-18, **en `main` desde el 2026-12-18, v1.1.0**, sin migración). Las reglas decían "si no es
vendedor, puede todo": un Operario con Órdenes cobraba, editaba y cancelaba ventas de cualquier tienda.
Ahora todo lo toca solo el supervisor. Los demás: lo que vendieron; el vendedor, además, lo de su tienda.
"Ve todas las órdenes" es **solo mirar** (antes dejaba cobrar y editar las ajenas). Quien no es
supervisor pide aprobación para cambios de plata. **Una regla nueva se escribe "si no es supervisor",
nunca "si es vendedor".** Por defecto mío (**falta confirmar**): quien no es vendedor pero vendió la orden
(ebanista independiente, "apto para ventas") la sigue cobrando y editando.

**Módulos por trabajador, lo que sigue** (`docs/PROYECTO.md §7`, falta el resto del
paso 3: tienda en Caja y Nueva orden, Inventario ver o cambiar). Decidido por el usuario el 2026-12-18: el alcance en Órdenes se escoge al dar el módulo (sin
escoger: todas, solo mirar); quien las ve, ve **toda** la información (precios, pagos, cliente); quien no
es vendedor ni supervisor no cobra ni edita; el **Operario trae** Producción, Telas, Reserva, Surtir,
Compras, Proveedores, Encargos, Herramientas e Inventario, y el resto se le puede activar.

**Un rol guardado con lo que uno quiera** (usuario, 2026-12-18: "que yo cree otro rol, le ponga los módulos que yo
quiera y lo configure, y luego lo elija y se me cree tal cual", **en `main` desde el 2026-12-18, v1.1.0**, trae **migración**
`2026_12_18_000003_el_rol_puede_traer_todo`: agrega `usuarios.acceso_reportes` y `paga_comisiones`, y anota como ajuste
lo que cada uno ya tiene). **Cambia la decisión del 2026-11-19**: lo delicado ya puede venir con un rol. Finanzas,
Reportes y pagar Bonificaciones se le pueden dar a quien no es supervisor, a los que él escoja; un supervisor normal
sigue dando los delicados (con aviso al super admin). Por defecto mío (**falta confirmar**): cambiar las reglas de
bonificación no viene con ningún rol; "También las paga" cubre además metas, equipos, abonos y anticipos, y puede
pagarse lo suyo; Finanzas da todo el módulo, no solo mirar; editar un rol les cambia de una a todos los que lo tienen,
menos lo ajustado a mano; la migración apaga Finanzas a quien no es supervisor (esa marca no le servía) para que no se
le abra sola. **Un permiso nuevo por persona va en `ModulosDeVenta::TODOS`**, o no lo podrá traer un rol.

**Cualquier módulo a cualquier trabajador** (usuario, 2026-12-18, pasos 2 y 4, **en `main` desde el 2026-12-18, v1.1.0**, trae **migración**
`2026_12_18_000001_el_rol_trae_mas_modulos`, no crea columnas). Una sola lista en crear y editar
(`ListaDeModulos.vue` + `utils/modulosDeVenta.js`); el rol también trae Producción, Telas, Reserva, Surtir,
Traslado, Compras, Proveedores y Encargos (`ModulosDeVenta::DEL_DIA`); Gestión → Roles los deja escoger. **Un
módulo nuevo por persona va en `GRUPOS_DE_MODULOS`, no como casilla suelta.** De paso: "descontar telas" no se
guardaba al crear. La migración les da los suyos a los Operarios que ya usan el programa sin quitarles nada
(los de venta que tenían quedan "agregado"); a los demás no les cambia nada; a quien no usa el programa le
apaga los módulos (no entra; si se le da cuenta, arranca con los de su rol). Por defecto mío (**falta
confirmar**): el Operario ve Producción sin manejarla, recarga y descuenta telas, y ve Encargos sin hacer
revisiones; no trae Traslado; Compras puede venir con el rol aunque esté en la lista de delicados (el usuario
la pidió para el Operario); quien deja de ser supervisor pierde Bonificaciones, Despacho, Nómina y Finanzas
salvo que se le vuelvan a prender. Tests en `ElRolTraeSusModulosTest`.

**Órdenes: todas o "Solo las suyas"** (usuario, 2026-12-18, **en `main` desde el 2026-12-18, v1.1.0**, trae **migración**
`2026_12_18_000002_ordenes_solo_suyas_en_usuarios`, solo agrega la columna). Se escoge al dar Órdenes a quien no es
vendedor ni supervisor; sin escoger, todas para mirar. Al vendedor no se le ofrece: su mínimo es lo suyo y lo de su
tienda. La lista de Órdenes usa `Orden::enSuModulo()` (no `visiblesPara`): quien además tiene Producción, Despacho u
otro módulo que abre órdenes sigue abriendo las ajenas desde allá, pero en Órdenes le salen solo las de él. Por defecto
mío (**falta confirmar**): "las suyas" = las que vendió o le compartieron, entrega, visita o trabajó en el taller (un
paso cerrado sin decir quién lo hizo no cuenta). Test en `VerOrdenesCompartidasTest`.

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
  c8eb083). Las trimestrales no usan el libro, pero su pool sí mide solo lo que tiene
  el 50 % pagado (`totalesQueCuentan`).
- **Revisado a fondo el 2026-10-13 (dueño: "si no ha pagado el 50 % es venta pero no
  suma a la meta"):** comisiones ya lo cumplían; Reportes (tarjeta de tienda) y
  Estadísticas del vendedor mostraban el avance con **todo lo vendido** ("¡Meta
  alcanzada!" sin pool). Ahora todas las pantallas salen de
  `ComisionController::avanceDeMetas()` (cuenta + vendido) y muestran aparte lo vendido
  sin el 50 %. Las bonificaciones de Nómina son por **producción del taller**, no por
  ventas: esta regla no les aplica. Trampa vista: Laravel reusa el controlador entre
  peticiones del mismo proceso; un caché en una propiedad del controlador sirve datos
  viejos (Stats ahora guarda el avance en `request()->attributes`).
- Se pagan todas de una por persona, no orden por orden.
- *Historia:* el 2026-09-23 se intentó quitar el requisito del 50 % (ca838c2) y el
  usuario lo rechazó con fuerza (revertido en 177f7f9).
- Explicación para negocio al día: `docs/comisiones-como-funciona.md` (2026-11-04). El
  `explicacion_modulo_comisiones.txt` de la raíz quedó como histórico (tiene partes falsas). Decisiones
  que el dueño no ha confirmado: `docs/PLAN.md` §6.

### Trimestre de Pereira: hasta cuándo cuentan los abonos (dueño, 2026-10-24)
- El trimestre es de ventas del 1 de julio al 30 de septiembre (octubre ya es el siguiente).
- **Los abonos que completan la mitad cuentan hasta el día en que se paga el trimestre**,
  como en las mensuales. Antes el trimestre quedaba quieto el 20 aunque nadie hubiera
  cobrado (Unicentro Q3: Federico Márquez #1251 completó la mitad el 21 oct y no contaba).
  Ahora `cargarPoolsTrimestrales` lo sigue calculando si llegó a la meta y no se ha pagado
  nada de su pool; queda quieto al primer pago o si el 20 no llegó a la meta (la deuda pasa
  fija). Unicentro Q3 con esto: pool $1.340.100 (antes $1.230.856). Tests en
  `PoolTrimestralSePagaUnaVezTest`.

### Unicentro Pereira pasa a mensual desde julio 2026 (dueño, 2026-11-04)
- Ya no es trimestral: julio, agosto y septiembre se liquidan **cada mes por su cuenta** ("la
  plata de septiembre es de septiembre", "que no se pague nada dos veces"). Metas: jul y ago
  $40 M, **sep $50 M**, **oct en adelante $60 M**. Mismo cálculo; se parte por días entre el
  equipo (Juan Esteban y Génesis desde septiembre). Circunvalar no cambia (trimestral, cerrada).
- No hizo falta código: Unicentro no tiene comisiones antes de julio, así que basta con ponerla
  "Cada mes" en Comisiones → Metas y cargar las metas. Simulado en una copia de producción: solo
  cambia Unicentro. Juan Esteban $1.113.687 → $719.705 (jul $30.606, ago $3.750 de restauración,
  sep $685.349); Génesis $483.938 → $689.099 (ago $3.750, sep $685.349). Total del pago
  $14.154.505 → $13.965.684. Se hace con la migración `2026_11_08_000001_unicentro_mensual_desde_julio`
  (pedido del usuario; probada en la copia: da lo mismo que hacerlo en la app). No hace nada si ya
  hay algo pagado de Unicentro desde julio o si ya es mensual.
- **Desde el 2026-11-04 se puede hacer en la app:** regla "Cada cuánto se liquida" en Comisiones →
  Reglas, con fecha, solo desde el primer mes de un trimestre (ver §12 del plan de comisiones
  personalizables). El "Se liquida" de Metas sigue siendo lo de la tienda cuando no hay regla.

### Las restauraciones ayudan a llegar a la meta (dueño, 2026-11-04, todas las tiendas, desde siempre)
- Si las **ventas solas** llegan a la meta: pool de las ventas y las restauraciones **aparte**, 5 % sin quitarles el IVA.
- Si las ventas no llegan pero **con las restauraciones sí**: ese mes las restauraciones cuentan como ventas (entran al
  pool con el IVA quitado y **no se pagan aparte**: nada se paga dos veces).
- Si **ni con ellas** se llega: **no se paga nada**, tampoco las restauraciones.
- Regla `restauracion_ayuda_meta` (solo mensuales), encendida con la migración
  `2026_11_08_000002_restauraciones_ayudan_a_la_meta` desde el primer mes con comisiones. Lo pagado no se mueve.
  Simulado en la copia de producción: solo cambió Unicentro agosto (R-1100: .750 a Juan Esteban y a Génesis → /usr/bin/bash).
- Las restauraciones de independientes siguen en su bolsón como siempre.

### El bolsón de restauraciones es solo de Henry y Flabio (usuario, 2026-11-13, desde siempre)
- Trampa: quién entra al bolsón se decide con quién está marcado como independiente **hoy**, no
  con quién lo estaba ese mes. Marcar a Margarita, Juan Peláez y Nicolás los metió en el bolsón de
  ago–oct sin pagar (~$580.000 más a cada uno solo en noviembre); se desmarcaron el mismo día.
- La migración `2026_11_15_000001_bolson_de_restauraciones_solo_henry_y_flabio` pone la regla
  `entra_al_bolson`: general No + Henry Sí + Flabio Sí desde el primer mes. No hace nada si hay otro
  independiente marcado o si ya existe la regla general. Después de subirla se puede marcar
  independiente a quien sea sin tocar el bolsón. **Subido a `main`** el 2026-11-13 (86dde9ec). Ese día también se arregló que editar cualquier tienda en Gestión daba "validateSometimes|required" (437d7d34).
- La "sede de independientes" (`tiendas.es_independientes`, Gestión → Tiendas) estaba en **Feria**,
  no en la tienda "Independientes": quien se marca independiente cae en Feria, y Feria queda fuera
  de Caja y Estadísticas. Se cambia en la app (lo decide el usuario).

### Restauraciones (dueño, 2026-10-23, al conciliar Norte)
- **Esperan el 50 % pagado**, como las ventas (tiendas y bolsón de independientes). Antes se
  pagaban con solo llegar el 20; se cambió en `enriquecer` y `ComisionIndependientes::delMes`.
- **No se les quita el IVA** (5 % del valor completo: es mano de obra). El Excel de Norte las
  dividía por 1,19: el Excel estaba mal.
- **La tarjeta débito sí paga el 5,5 %** de franquicia, como la crédito (en el sistema se
  registra como "tarjeta").

### Comisiones de independientes (`ComisionIndependientes`)
Porcentaje fijo, sin meta. Venta → 5 % de lo suyo (÷1,19) para quien vendió.
Restauración → bolsón común de todas las restauraciones del mes; cada
independiente cobra el 5 % del bolsón completo. Si se comparte con un almacén
(`tienda_abonada_id`), a la meta del almacén le suma la mitad de la venta y el
almacén cobra su propio 5 %. **Eso cambió el 2026-11-12** (ver abajo); sigue así solo para lo
de independientes vendido antes de esa fecha.

### Compartir la venta con otra tienda: 50/50 (dueño, 2026-11-12, **subido a `main`** ese día, commit b90337f, sin migración)
- Ya no es solo de independientes: vendedores de tienda y supervisores también comparten con
  otra tienda desde Nueva orden y Editar orden (Reasignar). Con otro asesor o con una tienda,
  no las dos. Cuando un supervisor hace la orden, la otra mitad es suya (cobra su 5 %).
- **50/50 para meta y bonificación; "que no se pague dos veces y sea 2,5 para cada uno"**.
  Ejemplo del dueño: Juan (independiente) vende $4 M con El Edén → $2 M suman a meta y ventas de
  El Edén (su pool se calcula normal) y Juan cobra su 5 % sobre sus $2 M. Antes Juan cobraba el
  5 % de los $4 M **y** el equipo de El Edén otro 5 % de los $4 M, además de la mitad en la meta.
- En una tienda con meta, la mitad de una venta la paga el pool (sin filas `abono_almacen`). En
  una restauración (no suma a la meta) o en una tienda sin meta, la otra tienda cobra el 5 % sobre
  su mitad, partido entre su equipo. Regla en `ComisionController::fraccionAparteDelAlmacen`
  (filas) y `ComisionIndependientes::conLaBaseQueDeVerdadComisiona` (el independiente cobra su
  mitad). Corte `ComisionController::CORTE_ALMACEN_50_50` = 2026-11-12: lo de independientes
  vendido antes sigue con la regla vieja. Por defecto mío (**falta que el dueño confirme**): solo
  órdenes nuevas, no las viejas sin pagar (el dueño no contestó esa pregunta).
- **Excepción: las restauraciones de independientes NO van 50/50** (dueño, mismo día: "ESO ES UN
  CASO ESPECIAL QUE FUNCIONA ASÍ… eso se queda así"). Henry hace una restauración y la comparte
  con un almacén: entra entera al bolsón (5 % para Henry, 5 % para Flavio) y el almacén cobra su
  5 % de la restauración entera, partido entre su equipo. Igual que las que sube un almacén sin
  compartir (ya entraban al bolsón). La versión subida en b90337f las partía: corregido después.
- Cambiar el vendedor ya no quita el reparto; solo se quita si la orden pasa a esa misma tienda.
- Tests al final de `ReasignarVendedorTest`.

### Restauración de un independiente compartida con una PERSONA: 5 % para cada uno (usuario, 2026-11-24, **subido a `main`** el 2026-11-25, trae **migración** `2026_11_25_000001_restauracion_compartida_con_persona`, solo inserta una regla)
- "Restauración de 2 millones de Henry: 5 % Henry, 5 % Flavio, y si la comparte con un vendedor
  sin tienda, ese vendedor también se lleva el 5 %" (15 % en total), igual que con una tienda pero
  el 5 % es solo de esa persona. Antes se partía como venta: el bolsón recibía la mitad y un
  covendedor **sin tienda no cobraba nada** (no se le creaba renglón). Pidió que se pueda cambiar
  en Reglas: `restauracion_compartida_persona` + `pct_restauracion_compartida_persona`.
- **Desde agosto de 2026** (usuario, 2026-11-25: "todo se tiene que recalcular agosto, septiembre y
  octubre"): migración `2026_11_25_000002_restauracion_compartida_desde_agosto` (**subida a `main`** el 2026-11-25; en producción solo cambia la R-1122 de Henry con Mónica: +$40.000 a Henry, Flabio y Mónica) corre
  la regla a agosto y pone al día esas órdenes. Lo pagado no se mueve: al compañero se le abre lo que
  falta (renglón `rest_compartida`) y a Henry/Flabio Listas les muestra la diferencia del bolsón.
  Trampa: Listas abre un mes atrasado solo si hay algún renglón "lista" (`mesesConAlgoListo`); si
  Henry la compartió con Flabio en un mes ya pagado, no hay renglón nuevo y la diferencia del bolsón
  no aparece sola.
- Por defecto mío (**falta confirmar**): con alguien de tienda (Gladys) el 5 % es solo suyo, no
  del equipo, y no suma a la meta; con Flabio (ya está en el bolsón) no se le paga otro 5 %; la
  restauración que sube alguien de tienda y comparte con Henry no cambió (la tienda cobra sobre
  la mitad). Detalle en `docs/PROYECTO.md` §6.10. Tests al final de `ComoSeCalculaCadaComisionTest`.

### A ninguna FV2 se le quita el IVA (usuario, 2026-11-25, **subido a `main`** ese día, trae **migración** `2026_11_26_000002_fv2_sin_quitar_el_iva`, solo inserta una regla)
- "Todos, desde siempre, los FV2 no se les quita el IVA, a ningún FV2, ni de vendedores ni de nadie."
  Antes solo iban enteras las marcadas a mano (`ordenes.sin_descontar_iva`, las de Henry y Flabio) y
  solo en el 5 % de quien vendió; las de Norte y El Edén se dividían por 1,19 en el pool.
- Regla `iva_en_fv2` (Reglas → IVA, "Quitar el IVA a las FV2"), defecto Sí = lo de antes; la migración
  la pone en No **desde 2026-10**. Usuario: **lo ya pagado no se mueve** ("solo lo no pagado"): en
  producción (solo lectura, 2026-11-25) ago y sep de Norte y El Edén están pagados; oct no, salvo el
  renglón `parte_pool` de NN en Norte (empresa), al que el pool más grande le abre una diferencia chica.
- Con la regla en No: 5 % directo, covendedor, reemplazo por ventas y almacén van enteros; en el pool
  la FV2 **suma a la meta con lo que vale** y al sacar el pool no se le quita el IVA (usuario: "al fv2 no
  se le quita IVA y ya"): `desglosePool` agrega una línea `fv2` = FV2 que cuentan × (1 − 1 ÷ 1,19) × %,
  o sea (normales + FV2 × 1,19 − meta) ÷ 1,19 × 5 %. Solo mensuales (las trimestrales no tienen FV2).
  Facturación y Finanzas no cambiaron (siguen con `sin_descontar_iva`). El switch "no restar el IVA" de
  Nueva/Editar orden ya no cambia la bonificación (con la regla en No todas van enteras).
  Tests al final de la sección FV2 de `ComoSeCalculaCadaComisionTest`.

### Los Excel de Bonificaciones abren con el formato de los jefes (usuario, 2026-11-25, **sin subir**, sin migración)
- "Los jefes y la gente que ve esto entienden este formato, esta plantilla" (`Downloads/06 DE JUNIO 2026 (1).xlsx`):
  **todos** los Excel (mes completo, Listas, pagos pendientes, una tienda/independiente/persona, cómo va) abren
  con hojas como las de ellos y después van las nuestras. Una hoja por tienda (EL EDÉN, NORTE…): órdenes con
  ALMACÉN, FECHA, ORDEN, NOMBRE, CÉDULA, VALOR REAL VENTA T. CRÉDITO, TOTAL DE LA VENTA, IVA, ABONO, SALDO, FORMA
  DE PAGO, ASESOR, BONIFICACIÓN, separadas en ventas / RESTAURACIÓN / NO TIENE EL 50% / NO SUMAN, y abajo la
  escalera (TOTAL VENTAS QUE CUENTAN, MENOS META, IGUAL, MENOS IVA, MÁS IVA DE LAS FV2, POR EL 5 %, REPARTIDO
  POR DÍAS, A CADA UNO); RESTAURACIONES (bolsón), FREELANCE (independientes) y CUADRO (una fila por persona,
  una columna por tienda, anticipos y TOTAL). Todo en `utils/excelFormatoJefes.js` (`hojasDeLosJefes` +
  adaptadores `tarjetasDeRenglones` / `tarjetasDeListas` / `tarjetasDelLibro`); no calcula plata: las cifras
  son del servidor y las fórmulas solo repiten la escalera (si no dan lo mismo, por tramos/bono/restauraciones
  que ayudan, va la cifra del servidor sin fórmula). La cédula viaja como `cliente_cedula`.
- Mismo pedido: **en los Excel no se dice "pool"**, se dice "bonificación de la tienda" (también en
  `explicarListas.js` y `reglasComision.js`, así que las explicaciones de Listas en pantalla cambiaron igual;
  desde el 2026-12-21 el resto de la pantalla también, ver §1). Por defecto mío (**falta confirmar**): las hojas nuestras se
  dejaron todas, después de las de ellos; el orden es el de junio (tiendas, restauraciones, freelance, CUADRO).

### Venta sin la mitad pagada en un mes ya pagado (revisado 2026-11-25, sin cambios)
- Se queda en su mes. Cuando el cliente completa la mitad, el libro del pool la cuenta (mira todos los
  pagos, sin fecha de corte), el pool de ese mes crece y a cada uno se le abre la diferencia
  (`crearPartesDePool` / portadores); se paga en el siguiente pago (desde el 2026-12-21, dentro del mes que toca: ver abajo).
  También si sin ella no se había llegado a la meta. Trimestrales: el pool queda quieto al primer pago.
  Test `AuditoriaComisionesTest::test_si_el_pool_crece_despues_de_pagar_se_abre_otro_renglon_por_la_diferencia`.
- **Cuándo se paga lo que cumple tarde** (usuario, 2026-12-18, sin cambio de código: ya funcionaba así). Sale en
  Listas como mes atrasado apenas cumple y se paga en el **siguiente día de pago**: una de octubre que no se pudo
  pagar el 20 de noviembre y el cliente termina de pagar el 18 de noviembre se paga ese mismo 20 de noviembre; si
  termina el 25, el 20 de diciembre. Las normales siguen igual (vendida el 18 de diciembre → 20 de enero). Se
  propuso esperar siempre al 20 del mes siguiente a cuando cumple y el usuario dijo que no. Tests en
  `LoQueCumpleTardeSePagaDespuesTest`.
- **Un mes ya pagado no se vuelve a abrir** (usuario, 2026-12-21, **sin subir**, sin migración). Caso: la R-1132
  (octubre, El Edén) se completó el 12 dic; Listas la sacó como "octubre atrasado" y, como se paga del más viejo al
  más nuevo, obligó a pagarle "octubre" a Sebastián el 21 dic antes que noviembre ($82.000, renglón 1038). Ahora:
  si a la persona ya se le pagó ese mes en esa tienda, lo suyo que queda listo después va **dentro del bloque del mes
  que toca** (`de_antes`, cada orden con `de_mes`, chip "Viene de oct") y se paga con él (`pagar-meses` /
  `pagar-listas` lo agregan solos); ya no frena. Se decide **orden por orden** por el día en que el cliente completó
  la mitad: hasta el día de pago entra en ese pago; después, espera al siguiente aunque el mes que toca se pague
  tarde. Un mes que **nunca** se pagó sigue saliendo como atrasado. `ComisionController::mesesPagadosQueEntranEnElPago`.
  Pendiente: deshacer en la app el pago del renglón 1038 de Sebastián **después** de subir esto (si se deshace antes,
  vuelve a pedir octubre primero). Sin cubrir: los independientes (`pagarIndependiente` no omite órdenes que esperan).
- **El Resumen dice lo de antes que entra en el mismo pago** (usuario, 2026-12-18, caso R-1132 de Flabio: octubre,
  pagada el 12 dic, no salía en noviembre). Miran Resumen antes del 20 para saber cuánto pagar, y Resumen va por mes
  de venta. En el mes que toca y en el del próximo pago, un bloque rojo aparte "También se paga en este pago" por
  persona, más un aviso arriba con el total. Sale de Listas (no calcula nada) y **no suma a las cifras del mes**
  (decisión del usuario: aparte, no mezclado). El botón Pagar del mes que toca sí suma lo que viene de meses
  ya pagados (el servidor lo paga con él).
### Trabajadores que no son de ventas ayudan a vender (usuario, 2026-11-25, **subido a `main`** ese día, trae **migración** `2026_11_26_000001_apto_para_compartir_ventas`, solo agrega columna)
- "A veces los mismos trabajadores que no son vendedores ayudan a cerrar ventas o incluso las
  hacen." En la ficha: **Apto para ventas** (era "Apto para bonificaciones", `apto_comisiones`, que
  no hacía nada; ojo: la migración de ago-2026 la prendió a todo el que tenía comisiones, así que al
  subir pueden salir en las listas personas que no se esperaban) y **Apto para compartir ventas**.
- Decisiones del usuario: lo suyo **no suma a la meta** de ninguna tienda y cobra su **5 % directo**
  (÷ 1,19) sobre su parte, igual si vende solo; al prender "Apto para ventas" se le abren Nueva orden
  y Órdenes; **solo órdenes nuevas** (desde `ComisionController::CORTE_AYUDANTES` = 2026-11-26; si se
  sube más tarde, lo de esos días ya cae con la regla nueva).
- Por defecto mío (**falta confirmar**): "Apto para ventas" incluye compartir; "compartir" se puede
  marcar a quien no usa el programa; el independiente (Henry, ebanista) sigue con su cuenta de
  siempre y ahora sale en las listas; la mitad del vendedor de tienda es la misma regla 50/50 de
  siempre. Detalle en `docs/PROYECTO.md` §6.10.

### Trabajos de restauración separados (dueño, 2026-11-12, **subido a `main`** ese día, commit b90337f, sin migración)
- En Nueva orden, al agregar un mueble a restaurar se marcan los trabajos (lista de Gestión →
  Ajustes, clave `restauracion_trabajos` en `configuracion`, JSON) o uno escrito a mano, cada uno
  con cuántas unidades lo llevan, y sigue el espacio de notas. Todo se junta en el
  `descripcion_trabajo` de siempre ("Tapizado ×6 · Laca ×2. Notas…", `utils/trabajosRestauracion.js`),
  así taller, PDF, firma y cotizador lo ven sin cambios. No toca plata: un solo precio por mueble.
- No hecho: el "agregar restauración" de Editar orden sigue con un solo campo de texto;
  `RestauracionView.vue` no está en el router (pantalla sin uso).

### Entregas por producto (plan `docs/PROYECTO.md §6.9`, fases A–D hechas)
Se entregan **productos, no órdenes** (`entrega_lineas`). Decisiones 2026-09-11:
en entrega parcial el pago es opcional, el saldo se exige en la última; la
comisión no cambia por la entrega (≥50 % pagado + fecha); en daños, el vendedor
anota las opciones que dio al cliente y **decide el supervisor**; cambiar producto
puede ser por el mismo o por otro de distinto valor (se recalcula el saldo).

### Garantías (lo que se daña después de entregado) — dueño, 2026-10-09
Plan y flujo: `docs/PROYECTO.md §6.9b`. Decisiones del dueño:
- Cambio por **otro producto** de distinto precio: **lo decide quien aprueba**, que
  es un supervisor (mueve el valor y la comisión). Por defecto, el precio de lista.
- **No procede** (vencida o exclusión del anexo): se cierra con la causal; un
  arreglo pagado es una orden de restauración aparte.
- Se arregla **en el taller o a domicilio**.
- La vigencia sale del tipo de daño (y la línea, si es madera) que se escoge al
  reportar; el sistema avisa si está vencida, pero decide la persona.
- **Reembolso**: lo aprueba un supervisor (monto sugerido = lo que pagó por esas
  unidades, editable); la plata sale **cuando el cliente devuelve el producto**; lo
  devuelto **deja de contar como venta** (total, meta, comisión pendiente; la ya
  pagada no se toca); lo devuelto va a inventario o merma según se decida al
  recibirlo. Se guarda como **pago negativo `tipo=reembolso`** (así saldo, caja,
  cartera y el 50 % lo cuentan solos): no editarlo como un abono.
- **El anexo de garantías es obligatorio solo en ventas** (dueño, 2026-10-16): en venta
  presencial se pide firmado en el sistema o la foto del papel; en una **restauración**
  (serie R o todos los ítems `es_restauracion`) es opcional. Una orden que mezcla producto
  y restauración es venta y sí lo pide. Regla en `Orden::esSoloRestauracion()` (confirmar
  cotización, completar borrador, convertir cotización), en `OrdenController::store`
  (crear desde Nueva orden; antes no lo exigía) y repetida en Nueva orden / OrdenDetalle /
  CotizacionDetalle. No se pide al guardar borrador ni con precio por consultar (se pide
  al confirmar), ni en venta virtual. Las pruebas que crean ventas presenciales mandan
  `anexo_foto_url`.
La regla técnica que no hay que romper: al arreglar en el taller el producto se
**reactiva** en la misma orden y se vuelve a entregar por el camino normal, **sin
descontar stock otra vez** (`orden_items.cantidad_en_garantia`, `EntregaService`).

- **Mandar por correo la orden, el anexo firmado o los dos** (usuario, 2026-12-04, **subido a `main`** ese día, sin
  migración). En el detalle de la orden se escoge qué lleva el correo cuando hay anexo firmado en el
  sistema; detalle en `docs/PROYECTO.md` §6.16. Por defecto mío (**falta confirmar**): de entrada "Los dos";
  la foto del anexo en papel no se manda. **Por WhatsApp también** (usuario, mismo día): la misma opción
  vale para el botón de WhatsApp; como un `wa.me` no lleva archivos, el anexo va como enlace de descarga en
  el mensaje (`anexo_enlaces` del detalle, ruta pública `/api/public/anexos/{token}/pdf/anexo`, no vence).
- **"No se hacen devoluciones de dinero"** (usuario, 2026-11-30, **subido a `main`** ese día, trae **migración**
  `2026_12_01_000001_no_se_hacen_devoluciones_en_los_anexos`, solo inserta versiones de los anexos).
  La orden de papel lo traía y la del sistema no ("si no lo dice, nos toca devolverle el dinero").
  Va en el PDF/imagen de la orden encima de las firmas y como sección aparte en los anexos de ventas
  y restauraciones. Detalle en `docs/PROYECTO.md` §6.16. Ojo: el sistema sí tiene "Devolver plata" y
  el reembolso de garantía; la leyenda no los cambió. Por defecto mío (**falta confirmar**): texto
  "Los anticipos, abonos y pagos hechos a esta orden no se devuelven"; la declaración de diseños
  especiales no la repite (se firma junto con el anexo).
- **Las restauraciones firman su propio anexo** (usuario, 2026-11-17, **subido a `main`** ese día, trae
  **migración** `2026_11_17_000001_anexo_de_restauraciones`, solo agrega
  `anexos_garantia.plantilla`). Antes una restauración mostraba el anexo de ventas; ahora el
  del papel "FORMATO ANEXO REFACCIONES" (`AnexoRestauracionTexto`), editable en Gestión →
  Documentos. Cambio pedido: espuma **6 meses**, no 1 año. Por defecto mío (**falta
  confirmar**): sin check list (el papel no trae); las faltas de ortografía del papel se
  corrigieron y la frase "YO… ACEPTO" quedó como sección "Aceptación". Detalle en
  `docs/PROYECTO.md` §6.16.

### Cotizador IA de costos (`docs/PROYECTO.md §6.11`, fases 1–7 hechas)
"La IA arma la receta, el código calcula el precio." El sistema da **costo de
fabricación real**; la ganancia la pone el supervisor. Precio de venta sugerido =
costo × `factor_venta_sugerido` (default 2.0, editable en Costos → Tarifas).
Duplicados de `materiales` se marcan (`activo`, `equivalente_a_id`), nunca se
borran. Pendiente: la ruta de **restauración** del cotizador sigue con la IA
escribiendo precios (Fase 1b).

### Caja y saldo a favor (usuario, 2026-12-22, Fase 3)
- **Cierre diario de caja con arqueo**: se abre con una base, al cerrar se cuenta el efectivo y queda la
  diferencia; un día cerrado no se mueve (una corrección entra el día en que se hace).
- **El efectivo que cobra el conductor no entra a ninguna caja**: "ellos no se quedan con ella, la pueden
  dar por ahí para la gasolina u otras cosas y sería ponerles trabajo extra". La caja del conductor existe
  como opción **activable y apagada de fábrica**.
- **Aplicar saldo a favor a otra orden**: nació solo del mismo cliente y de supervisor (no toca la caja). **Cambiado el
  2026-12-30** (usuario: "si la esposa compró, podría abonar ese dinero a esa orden… y en Nueva orden, este cliente tiene
  este saldo a favor, usar en esta orden, y que se sume al anticipo", **subido a `develop`** ese día, no a `main`, sin migración): también en Nueva orden y
  también a la orden de otra persona. **Decidido por el usuario:** el del mismo cliente lo usa el vendedor de una; el de
  otra persona, solo un supervisor; devolver la plata sigue siendo de supervisor. Por defecto mío (**falta confirmar**): el
  saldo cuenta para el anticipo mínimo (lo que paga ahora baja en lo mismo, no se le pide encima); sirve el saldo de una
  orden de cualquier tienda; si el anticipo sale todo del saldo no se pide comprobante; aunque en la otra orden se haya
  pagado con tarjeta, aquí no hace perder el descuento por efectivo (ya era así). De paso: eliminar la orden que recibió el
  saldo hacía que el cliente lo perdiera, y el PDF decía "traslado_saldo". Detalle en `docs/PROYECTO.md` §6.4.
- **Política de descuentos por rol: no por ahora.** No volver a proponerla sin que la pida.
- **Hecho el 2026-12-22, subido a `develop`** ese día (e172ca02), trae **3 migraciones** que solo agregan (`2026_12_25_000001_traslado_de_saldo_en_pagos`:
  valor `traslado_saldo` en el enum de `pagos.tipo`; `000002_cierres_de_caja`; `000003_efectivo_de_entregas`). Detalle
  en `docs/PROYECTO.md` §6.4. Por defecto mío (**falta confirmar**): abrir y cerrar lo hace cualquiera con Caja en su
  tienda (el supervisor en la que escoja); con diferencia al cerrar o una base distinta a la esperada se pide nota, y
  el faltante/sobrante avisa a todos los supervisores; el traspaso de saldo solo a ventas vivas que deban (no
  cotizaciones, borradores ni canceladas) y como máximo lo que deben; con la caja del conductor prendida, también
  cuenta el efectivo de la entrega directa que registra un vendedor (queda a su cargo hasta pasarlo a la caja); el
  ingreso del efectivo recibido no se anula. **Trampa:** en un script de node, `s.replace(a, b)` con `b` que trae
  `$'` o `$&` mete texto de más (pasó con `'$' + …`): usar `s.replace(a, () => b)`.
- **Fase 3, segunda tanda** (usuario, 2026-12-22: "hazme las preguntas que necesites y sigue", **sin subir**, trae **4
  migraciones** que solo agregan: `2026_12_25_000004_independiente_desde_en_usuarios`, `000005_conciliacion_bancaria`,
  `000006_notas_credito_electronicas`, `000007_ficha_de_nomina_en_usuarios`). Detalle en `docs/PROYECTO.md` §6.4 y §6.13.
  Decisiones del usuario: el **efectivo viejo de quien se vuelve independiente se queda en la tienda donde entró** (solo lo
  cobrado desde que se marca va a su caja); **conciliación subiendo el extracto y cruzando**; **cuentas bancarias que se
  escogen en la pantalla** ("por si cambian"); concilia **quien tiene Finanzas o facturación**; en Registrar pago se pregunta
  la cuenta **solo si hay más de una**; **notas crédito desde el sistema, las hace el facturador desde Diferencias**; los
  recibos de caja son el interruptor "Registrar pagos" que ya existía (el usuario pensaba que solo registraba "cuando la
  orden ya está pagada completa"; en realidad manda los pagos al facturar, contra la factura). Nómina: "convertirlo en un
  apartado profesional como los ERP", escogió las 4 partes (desprendibles y certificados, PILA, nómina electrónica DIAN,
  ficha completa) y no sabe el proveedor ni el operador: hechos desprendible, certificado y ficha; DIAN y PILA esperan al
  contador. Por defecto mío (**falta confirmar**): el aviso de caja abierta sale a las 8:00 a supervisores y a quien la abrió;
  cruce con ventana de 4 días antes a 2 después y ± $0,5, solo entradas, automático si hay un solo pago; "no aparecen en el
  banco" mira los días que cubre algún extracto menos los 2 últimos; quien deja de ser independiente vuelve a tener todo en
  la tienda; la nota de una orden que bajó propone "devolución" por la diferencia y la de una cancelada "anular"; el
  certificado calcula el salario como valor del día × 30; el desprendible muestra la cuenta cortada. No probado contra Alegra
  real (respuesta de `POST /credit-notes`, CUDE y numeración de notas). El selector de cuenta no está en el anticipo de
  Nueva orden ni en la entrega. **Subido a `develop`** el 2026-12-23 (8effe65c).
- **Los números no van en el Inicio, van en Reportes** (usuario, 2026-12-23: "eso va en reportes… los vendedores no pueden
  ver el total de la tienda"; "los números de los vendedores van en sus estadísticas y los de la tienda y todos los datos que
  tenemos que saber van en reportes"). **Sin subir**, sin migración propia. El Inicio es solo de accesos; lo general va en
  **Reportes → Tablero** (`TableroDireccion`, `GET /reportes/tablero`, solo quien ve Reportes) y lo de cada vendedor en
  **Mis estadísticas** (`pendientes`). Quien no ve Reportes ve la meta de su tienda **solo en %** y ya no ve las tarjetas de
  "Mis tiendas" (lo vendido por toda la tienda). `/inicio/indicadores` responde vacío para la app vieja. **No volver a poner
  cifras de la tienda o de la empresa en el Inicio ni en Mis estadísticas.** Por defecto mío (**falta confirmar**): la lista
  de lo que le deben (cartera) sigue en Mis estadísticas del vendedor, porque son las órdenes que él cobra.
  **Cambiado en parte el 2026-12-28** (usuario: "no se les muestra cuánto lleva la tienda a la que perteneces", **subido a `develop`** ese día, no a `main`,
  sin migración): en Mis estadísticas la meta de **su** tienda vuelve a salir **en pesos** (cuenta, meta, falta y lo sin la
  mitad pagada). Las tarjetas de "Mis tiendas" (vendido, caja, cartera) siguen solo para quien ve Reportes y el Inicio sin
  cifras. Por defecto mío (**falta confirmar**): solo la meta, no toda la tarjeta (se le preguntó y pidió subirlo tal como quedó); una
  tienda sin meta no muestra nada; el independiente no ve la de ninguna.
  **Cambiado otra vez el 2026-12-28** (usuario, con las dos pantallas al lado: "tiene que mostrar el total vendido, cuánto de
  restauración, FV2, normales, cuánto falta por cobrar… lo importante son las ventas totales", **subido a `develop`** ese día, no a `main`, sin migración):
  el vendedor **sí ve la tarjeta completa de su tienda**, la misma de Reportes → Tiendas. Deja sin efecto, para su tienda, el
  "los vendedores no pueden ver el total de la tienda" del 23; el Inicio sigue sin cifras. Por defecto mío (**falta
  confirmar**): la tarjeta va completa (también caja del período y quién va primero); solo las tiendas a las que pertenece
  (donde está hoy y la de su ficha, no una por la que entró una venta suelta); solo rol vendedor o supervisor.
- **Ni Ayuda ni asistente nombran personas** (usuario, 2026-12-28: "no hay que dar nombre, solo cómo se calcula la suya y en
  general", **subido a `develop`** ese día, no a `main`). `/comisiones/ayuda` explica la regla general con ejemplos de letras (A, B, C) y, de las reglas
  distintas, solo las de quien lee o su tienda. **Un ejemplo nuevo no lleva nombres de personas ni de tiendas.** La lista de
  excepciones que recibe el asistente de IA (quien tiene Bonificaciones) sí sigue con nombres: no se tocó.
- **Fase 4: datos e inteligencia** (usuario, 2026-12-23: "sigue con la fase 4", **sin subir**, trae **2 migraciones**:
  `2026_12_26_000001_embudo_comercial` solo agrega `clientes.origen`, `ordenes.motivo_perdida_lista`, `perdida_at` y
  `conversacion_wa_id`; `000002_vistas_para_bi` solo crea vistas `bi_*` en MySQL y, si una falla, la anota en el log y no
  frena el arranque). **En `main` desde el 2026-12-23** (PR #12, sin tag). Revisado ese día en producción (solo lectura):
  corrieron las 11 migraciones y faltó solo `bi_produccion` (`produccion` no tiene `created_at`); la rehace
  `2026_12_28_000002_vista_bi_produccion` (**sin subir**, usuario: "sí, arréglala"), probada su consulta en producción: 406
  piezas, todas con nombre. Detalle en `docs/PROYECTO.md` §6.2, §6.3 y §6.18. Decisiones del usuario: el Tablero lo ve **quien
  tiene Reportes**; al vencer una cotización **se le pide al vendedor** marcarla ganada o perdida y el motivo (lista de
  Gestión); **cómo nos conoció es obligatorio con cliente nuevo** (lista de Gestión; los de antes quedan sin dato); además
  **reportes por correo**, **de qué chat de Elena salió la venta** y **vistas para Metabase/Looker**; **no** avisos al cliente
  por WhatsApp por ahora. Por defecto mío (**falta confirmar**): el correo sale los lunes 7:00 (semana de lunes a domingo) y
  el día 1 a las 7:05 (mes anterior), con lo vendido y cobrado contra el periodo anterior y el Tablero de ese día; quién lo
  recibe lo escoge un supervisor entre quienes ven Reportes; "se cierran" = ganadas ÷ (ganadas + perdidas + vencidas sin
  respuesta) de las cotizaciones del mes; "entregado a tiempo" mira lo entregado en 30 días contra la fecha prometida de cada
  producto (sin fecha no cuenta); ABC con lo vendido en 90 días; "sin venderse" = productos con unidades en tiendas abiertas
  sin ventas en 90 días; al abrir Nueva orden desde Redes el origen del cliente nuevo viene puesto (WhatsApp/Instagram); un
  borrador que se sigue conserva su chat; las vistas no traen datos personales del cliente. Las vistas **no se probaron en
  MySQL** (aquí no hay): revisar el log `[vistas-bi]` el día que se suba. El repo de los agentes no cambió.

### SODEGE para varias empresas (usuario, 2026-12-23, Fase 5)
- **SODEGE es el programa; Decasa es la empresa 1.** Se va a vender o alquilar a varias empresas **en una sola
  instalación y una sola base** ("no creo que Trello tenga un servidor por empresa"). No es para ya, pero se va
  preparando el camino. "Que sea personalizable y las empresas vayan metiendo las funciones que necesiten; **no tiene
  que haber datos predeterminados en el código de una empresa en particular**." Campos personalizados, API pública y
  webhooks: no por ahora. **La contabilidad se queda en Alegra** (contestó la pregunta 1 de `PLAN.md` §6).
- **Regla:** nada nuevo con "Decasa", sus tiendas, sus ciudades o sus muebles escrito en el código: va en la base
  (`empresas`, `configuracion`, plantillas) y el código lee la empresa con `EmpresaActual`. Un registro nuevo de una tabla
  con `empresa_id` la recibe solo (`DeLaEmpresa`). Lo que es del programa dice SODEGE.
- **Paso 1 hecho el 2026-12-23, subido a `develop`** ese día (51ee7e36), no a `main`, trae **migración** `2026_12_27_000001_empresas` (crea `empresas` con Decasa
  como la 1 y agrega `usuarios.empresa_id` y `tiendas.empresa_id`, todos en la 1; solo agrega). Detalle en
  `docs/PROYECTO.md` §6.20; lo que sigue en `docs/PLAN.md`, Fase 5. A Decasa no le cambia nada salvo el encabezado del
  catálogo público ("Muebles y Decoración" en vez de "Muebles") y el respaldo, que dice "de SODEGE". **Trampas:** las marcas
  `DECASA-…` de Alegra no se cambian (facturas dobles); `AnexoGarantiaTexto::TITULO` ya no existe (es `titulo()`);
  `empresa_id` no va en `$fillable`. Por defecto mío (**falta confirmar**): sin sesión vale la primera empresa activa;
  el creador de los Excel dice SODEGE.
- **Paso 2 hecho el 2026-12-23, subido a `develop`** ese día, no a `main`, trae **migración** `2026_12_27_000002_zona_de_numeracion_en_tiendas`
  (agrega `tiendas.grupo_secuencia`, llenada con la lista que estaba en `OrdenController`, y
  `configuracion.numeracion_zona_por_defecto` = armenia). No cambia ningún número; el consecutivo se escoge en
  Gestión → Tiendas. **Trampa:** una tienda nueva sin consecutivo numera con Armenia (lo de antes); renombrar una ya
  no la saca de su cuenta. Por defecto mío (**falta confirmar**): lo cambia cualquier supervisor (como el resto de
  Tiendas), con aviso en pantalla; la zona por defecto no se edita desde la app todavía.
- **Paso 3 hecho el 2026-12-23, subido a `develop`** ese día, no a `main`, sin migración: el logo se sube en Gestión → Documentos → Datos de la
  empresa y va a `empresas.logo`; lo usan los PDF y el catálogo público. El logo de la barra de la app y de la entrada
  es el de SODEGE y se queda. **Trampa:** `url()` en Render da `http://`; para enlaces del servidor usar `APP_URL`.
  Por defecto mío (**falta confirmar**): lo cambia quien edita Documentos (supervisor); se sube sin comprimir; no se
  probó con una subida real a Cloudinary.
- **Paso 4 hecho el 2026-12-23, sin subir**, trae **migración** `2026_12_28_000001_textos_de_decasa_en_la_base` (agrega
  `plantillas_documento.origen` e inserta los textos de Decasa; no borra ni pisa nada). Decisiones del usuario: fábrica de
  SODEGE **neutra y corta** (las plantillas por industria llegan con el alta de empresas); reglas del cotizador **editables**
  en Costos → Tarifas, vacías de fábrica y con las dos de siempre para Decasa; listas de fabricación de hoy **guardadas**
  para Decasa (los campos de cada mueble siguen en `specsConfig.js`). Para Decasa no cambia ni una letra. Detalle en
  `docs/PROYECTO.md` §6.20. **Trampas:** la vigente de un documento es lo guardado en Gestión (`origen` vacío) y, si no hay,
  lo `inicial`; nunca ordenar solo por id. Las versiones `2026-10`, `2026-12`, `restauracion-2026-11/12` y `fabrica`
  (declaración, mensajes) son de Decasa: la fábrica nueva se llama `sodege-1`. Cuando `plantillas_documento` lleve
  `empresa_id`, su única (clave, version) tiene que incluirlo. Una prueba que revisa texto de Decasa llama
  `conLosTextosDeDecasa()`. Por defecto mío (**falta confirmar**): el texto de muestra del anexo y la declaración; el
  rótulo de fábrica del resumen del pedido "📦 *Productos:*"; reglas del cotizador hasta 3.000 letras.

### Otras
- Descuento condicionado: solo vale si pagan en efectivo/transferencia; tarjeta,
  Addi u "otro" lo hacen perder. Tarjeta y Addi cobran franquicia (5,5 %) y no
  se comisiona sobre eso.
- **Elena puede ofrecer 5 % pagando en efectivo o transferencia** (dueño,
  2026-10-08). "Un poco más" lo decide un asesor humano: el bot nunca promete más.
  La cifra con descuento la calcula el código (`negocio.conDescuentoEfectivo`).
- Numeración: consecutivo por grupo (Armenia vs Pereira). FV2 y R (restauración
  pura) llevan serie propia. Borradores y "esperando precio" no gastan número.
- **Pasarse de zona cambia el número** (usuario, 2026-11-30, **subido a `main`** ese día, sin migración): si
  Editar orden pasa una venta normal a una tienda de la otra zona (Unicentro → Tienda Virtual),
  toma el siguiente número de la zona nueva y las de la zona vieja hechas después **bajan uno**
  (decisión del usuario: correr, no dejar hueco). `NumeracionOrdenes::alCambiarDeZona`, llamado
  desde `OrdenController::update`; queda en el historial de cada orden movida. FV2 y R no
  cambian (contador global). La **#1328** (pasada a Tienda Virtual el 28 nov con el número de
  Pereira) se dejó así a pedido del usuario; revisada en producción: no se cuenta dos veces.
  Tests al final de `ReasignarVendedorTest`.
- Un vendedor no cambia plata solo: lo pide (`SolicitudCambio`) y un supervisor
  aprueba. **Excepción: el precio que respondió fábrica en una consulta de costo** (usuario, 2026-12-26, **subido a `develop`** ese día, no a `main`, sin
  migración): lo baja solo hasta un **tope de 5 %**, que se cambia en Gestión → Ajustes; más que eso lo aprueba un supervisor
  (`PROYECTO.md` §6.11). Por defecto mío (**falta confirmar**): el tope lo cambia cualquier supervisor; subir el precio no pide
  permiso; el tope es solo para consultas: el descuento de una venta nueva o de una cotización que se arma en Nueva orden
  sigue libre, como siempre.
- **El vendedor agrega productos a su orden pidiéndolo, sin límite de días** (usuario, 2026-12-28, **subido a `develop`** ese día, no a `main`, sin
  migración): "el cliente quiere una silla más y eso no lo puedo estar haciendo yo". Lo que no puede hacer pasados los días
  sigue igual (editar); agregar va aparte, en el detalle de la orden, y lo aprueba quien escoja (`PROYECTO.md` §6.1). Por
  defecto mío (**falta confirmar**): motivo y foto de soporte obligatorios, como en los demás cambios; también con la orden
  lista para entregar; en una ya entregada no (va en una orden nueva); una petición a la vez por orden; al supervisor no le
  sale el botón (los agrega en Editar); una restauración no se agrega a una venta.
- **Cambiar la cantidad de un producto que ya está en la orden** (usuario, 2026-12-30, **subido a `develop`** ese día, no a `main`, sin migración): "hicieron la orden con
  3 sillas y en realidad eran 4 o 5". En lo que va al taller el servidor **botaba la cantidad sin decir nada** y la pantalla no
  la ofrecía; en lo de inventario sí se podía, pero no apartaba la tela ni la combinación y dejaba bajar de lo entregado
  (`PROYECTO.md` §6.1). **Decidido por el usuario ese día:** si el taller ya empezó o terminó las que había, las que faltan
  entran en **otro renglón** con su propia pieza, y las otras se pueden entregar sin esperarlas. Por defecto mío
  (**falta confirmar**): bajar algo que el taller ya empezó sí se deja, con aviso a los supervisores; en una restauración los
  "×N" de cada trabajo están escritos en el texto y se corrigen a mano (la pantalla lo recuerda).
- **La firma, el anexo y los comprobantes de una orden que ya salió no los cambia solo el vendedor** (usuario, 2026-12-26,
  **subido a `develop`** ese día, no a `main`, sin migración): lista para entregar, en camino o entregada, reemplazarlos o quitarlos lo aprueba un
  supervisor; agregar uno que falta sigue libre, y el papel anterior queda siempre en el historial (`PROYECTO.md` §6.1).
  Pasados los 5 u 8 días el vendedor sigue sin poder editar: desde la app no tiene cómo pedirlo y lo cambia un supervisor
  (**falta confirmar** si se le ofrece). Una entrega por partes que vuelve a "en producción" se edita como cualquier otra.
- **Reasignar el vendedor se lleva la tienda** (dueño, 2026-10-16, caso R-1093:
  la subió Flabio y era de Gladys, de El Edén). Si el vendedor nuevo tiene tienda,
  la orden pasa a esa tienda (también entregada) y la comisión se rehace ahí: en
  una tienda que reparte, la restauración se parte entre el equipo. Si el
  supervisor escoge otra tienda a mano, manda la suya. Lo apartado **no** se muda:
  a los ítems se les fija `tienda_origen_id` = tienda vieja (de ahí sigue saliendo
  el mueble). Tests en `ReasignarVendedorTest`.

## 3. Trabajo abierto / a medias

Estado y decisiones de cada trabajo. **Lo que falta hacer se lleva en `docs/PLAN.md`**, no aquí.

- **Profesionalizar el sistema como ERP** (usuario, 2026-12-21: "dale empieza, vamos a mejorar todo lo que
  se pueda… si tienen preguntas me las haces cuando lo necesites"). Plan y hallazgos en
  `docs/PLAN.md` §2 (lo que queda; lo hecho está en `docs/PROYECTO.md`). Se va por fases y sin reescribir
  en bloque; lo que toca plata se pregunta antes. **Hecho el 2026-12-21 y subido a `develop`** (no a `main`): tiempo real solo desde el
  dominio de la app, respaldo cifrado opcional (`RESPALDO_CLAVE`), sin la librería `xlsx`, y la **bitácora de
  auditoría** (trae **migración** `2026_12_21_000004_crear_auditoria`, solo crea tabla; ver `docs/PROYECTO.md`
  §7). **El CI (`.github/workflows/ci.yml`) quedó sin subir:** GitHub rechaza crear archivos de
  `.github/workflows` con la llave de este equipo (le falta el permiso `workflow`); el commit está en la rama
  `claude/erp-audit-professionalization-9a2d2e`. Por defecto mío (**falta confirmar**): la bitácora la ve solo el super admin (supervisores si no hay
  ninguno); `Comision` no se audita.
  **Kardex** (usuario, 2026-12-21: "sí, sigue con el kardex", **sin subir**, trae **migración**
  `2026_12_21_000005_crear_kardex`: crea la tabla y anota el saldo de ese momento). Se captura en los modelos del
  stock (trait `LlevaKardex` + `ConsultaConKardex`), no sitio por sitio; detalle en `docs/PROYECTO.md` §6.5.
  **Trampa:** `DB::table('inventario'…)` no queda en el libro; usar el modelo o `RegistroKardex::consulta($tabla)`
  (se pasaron así 5 sitios que lo usaban: metros de tela, recorte de variantes, juegos ↔ piezas, reemplazo de
  tela). La revisión de la noche anota lo que se escape como "descuadre". Al subir, lo que la versión vieja mueva
  entre la migración y el arranque de la nueva sale como descuadre esa noche (esperable). Por defecto mío (**falta
  confirmar**): el kardex no lleva costo todavía (no hay costo por unidad confiable); prefabricados no entran (tienen
  su propio registro). Arreglado de paso en la bitácora y el kardex: `olvidarTodo()` a mitad de una transacción
  (Bonificaciones lo hace) se llevaba lo pendiente. **Kardex y CI subidos a `develop`** el 2026-12-21 (el CI lo
  subió el usuario tras volver a entrar a GitHub con el navegador: el acceso guardado no tenía `workflow`).
  **Estados de la orden** (usuario, 2026-12-22: "Start state machine", **subido a `develop`** ese día, sin migración): tabla única
  `EstadosOrden` (PASOS del sistema y A_MANO de la persona) y vigilante en `Orden::updating`; detalle en
  `docs/PROYECTO.md` §6.1. No cambió ningún paso que el sistema ya hacía. Por defecto mío (**falta confirmar**): en
  producción un paso raro solo se anota en el log (`[estado-orden]`) y no frena; se vuelve estricto cuando el log
  lleve semanas limpio. **Producción y surtidos, igual** (usuario, 2026-12-22, sin migración):
  `EstadosProduccion`, `EstadosSurtido`, `EstadosSurtidoTienda` sobre la base `TablaDeEstados` (**subido a `develop`** ese día). Sin decidir: el
  cambio a mano de una pieza (`PATCH /produccion/{id}`) deja ir de cualquier estado a cualquiera (de Cancelado a
  Listo). **Arreglado** (usuario, mismo día: "Yes, fix it", **subido a `develop`** ese día, sin migración): una pieza para la Reserva que
  termina su último paso va de "en proceso" a "en la Reserva" y no descontaba la tela apartada (el gancho de
  `Produccion` solo descuenta en listo/entregado; la prueba lo tapaba pasando antes por "listo"). Ahora
  `depositarEnReserva` la descuenta. Las piezas ya depositadas antes siguen con su tela apartada (`tela_reservas`
  vivas con `produccion_id` de una pieza `en_reserva` sin `prefabricado_id`): no se revisó producción (falta
  permiso); si hay, se corrigen con una migración de datos.
  **Permisos en una tabla** (usuario, 2026-12-22: "sigue con los permisos en una tabla", **subido a `develop`** ese día, sin migración):
  `App\Support\Permisos`, acciones con su regla registradas como Gates; `$u->puede('accion')` y `auth.puede()` en la app.
  Detalle en `docs/PROYECTO.md` §7. No cambió quién puede qué (`PermisosTest`). Decidido por mí (**falta confirmar**):
  no se crearon tablas en la base, porque los módulos por rol y por persona ya se guardan (`roles.modulos_venta`,
  `usuarios.modulos_ajustados`) y las reglas de las acciones no se cambian desde la app (aprobar cambios de plata
  sigue siendo solo de supervisores). Si un día se quiere escoger por rol quién hace cada acción, sería el paso
  siguiente sobre esta tabla.
  **Motor de precios** (usuario, 2026-12-22: "sigue con el motor de precios en el servidor", **subido a `develop`** ese día, sin
  migración): `MotorDePrecios` + `POST /precios/cotizar`, la misma cuenta de Nueva orden; detalle en
  `docs/PROYECTO.md` §6.1. No cambió ninguna regla ni ninguna pantalla: Nueva orden sigue calculando y, al abrir el
  resumen, manda por detrás sus cifras al motor; si no cuadran queda `[precio-testigo]` en el log de Render. Por
  defecto mío (**falta confirmar**): primero testigo y después pasar las pantallas a pedirle el precio al motor (como
  con los estados). Trampa: lo de un borrador o una cotización va con su precio pactado (`sin_promo`), no con el del
  catálogo de hoy.
  **Números en el Inicio** (usuario, 2026-12-22: "sigue con el inicio con indicadores por rol", **sin subir**, sin
  migración): `IndicadoresInicio` + `GET /inicio/indicadores`; detalle en `docs/PROYECTO.md` §6.18. Por defecto mío
  (**falta confirmar**): van encima de los accesos con "Ocultar números" (recordado en el aparato); la plata de la
  empresa solo la ve quien ve Reportes; al vendedor, la meta, atrasadas y lo que deben de su tienda; "por vencer" = 3
  días; no se puso margen (no hay costo confiable) ni la caja de hoy (su saldo tiene reglas propias). Con esto queda
  hecha la Fase 1 de la auditoría. **Subido a `develop`** el 2026-12-22.
  **Fase 2, paso 1: existencias de materias primas** (usuario, 2026-12-22: "sigue con la fase 2", **subido a `develop`**, trae
  **migración** `2026_12_22_000001_existencias_de_materiales`, solo agrega). Decisiones del usuario: solo los materiales
  que se marquen; costo **promedio** de lo comprado; Telas y sus clones se quedan como están; y "conectarlo con producción
  y con costos": al mandar a fabricar (orden o para la Reserva) se aparta lo de la receta, al terminar se descuenta, con
  un interruptor para dejarlo **a mano** (las salidas a mano existen siempre). Detalle en `docs/PROYECTO.md` §6.11. Por
  defecto mío (**falta confirmar**): el interruptor nace apagado y prenderlo no aparta lo que ya está en el taller; lo que
  entra a Prefabricados suelta el material (se descuenta cuando se termina el mueble que lo usa, como la tela); un
  retapizado no aparta materiales; las existencias pueden quedar en negativo y nunca frenan una venta (las telas sí
  frenan); lo mueve quien maneja Materiales (Costos o ebanista), el interruptor solo un supervisor; las unidades son las
  de Costos (no hay todavía unidad de compra distinta de la de uso). **Ojo:** la receta tiene que estar bien enlazada a
  los materiales (renglones con `material_id`); los escritos a mano no descuentan nada.
  **Fase 2, paso 2: ciclo de compras** (2026-12-22, **subido a `develop`** ese día, trae **migración**
  `2026_12_23_000001_ciclo_de_compras`, solo agrega). Detalle en `docs/PROYECTO.md` §6.17. Decisiones del usuario:
  la OC la aprueba un supervisor si pasa de un tope (**$2.000.000**, editable); la lista de Compras de siempre ES la
  solicitud (se pasan varias a una OC, y lo chico de contado se sigue marcando "Ya lo compré"); la factura del
  proveedor **crea la cuenta por pagar de Finanzas** (una sola tabla, se paga desde Finanzas; de contado queda pagada);
  el precio en las recetas se pregunta en cada factura (las existencias siempre toman el costo); la OC queda abierta
  hasta recibir todo o cerrarla con motivo; la mercancía entra al precio de la factura si vino con ella, si no al de la
  OC, y si la factura llega después con otro precio se corrige el promedio con un ajuste (`ajuste_costo`). Por defecto
  mío (**falta confirmar**): la OC de un supervisor queda aprobada aunque pase del tope; "No aprobar" la anula con motivo
  y devuelve las solicitudes; anular solo sin nada recibido ni facturado; el ajuste de costo solo cubre lo que sigue en
  existencias; tolerancia de precio max($0,5; 0,5 %); se puede recibir de más (aviso); categoría "Insumos de taller";
  la factura la registra quien tiene Compras (Finanzas solo paga); `/compras/materiales` le muestra precios de
  materiales a quien tiene Compras sin Costos; al llegar todo, las solicitudes quedan "comprado" **sin precio** (la plata
  va por la factura: Finanzas no cuenta doble); anular la factura en Finanzas deshace lo facturado y el ajuste;
  evaluación de proveedores de 12 meses (abiertas vencidas = tarde); "bajo el mínimo" sugiere `ceil(mínimo×2 − libre)`;
  `proveedores.dias_credito` da el vencimiento. **Trampa:** una solicitud con `orden_compra_id` no se marca comprada
  ni se borra a mano (la cierra la OC); el costo de una factura tardía va por `MovimientoMaterial::ajusteDeCosto`,
  nunca escribiendo el promedio a mano.
  **Fase 2, pasos 3 a 5** (usuario, 2026-12-22: "sigue con la siguiente fase y sus pasos", **subido a `develop`** ese día, trae **migración**
  `2026_12_24_000001_orden_de_produccion_y_costo_real`, solo agrega). Detalle en `docs/PROYECTO.md` §6.8, §6.6 y §6.17.
  Decisiones del usuario (escogió todo lo recomendado): cada pieza del taller es una OP (OP-N = id) con hoja imprimible;
  el consumo real se confirma al terminar (la receta viene llena y se corrige) y **eso es lo que se descuenta**; costo
  real = materiales reales + mano de obra de la receta; aviso si pasa al estimado en más del **10 %** (editable, a
  supervisores y a quien tiene Costos) e informe Costos → Costo real; "Sugerido para comprar" en Compras que pasa a una
  OC; qué fabricar para la Reserva y qué surtir a cada tienda, **listas que una persona confirma (nada se mueve solo)**;
  capacidad del taller en piezas por semana por paso (ritmo real de 4 semanas, ajustable en Gestión → Ajustes); si el
  vendedor promete antes de lo que alcanza el taller, Nueva orden pide confirmar y queda anotado
  (`ordenes.fecha_taller_sugerida` + nota del sistema en el chat). Por defecto mío (**falta confirmar**): con el
  descuento automático apagado, lo gastado solo cuenta para el costo; indirectos sin desperdicio; lo de la receta que no
  se anota queda en 0; una pieza que entró a Prefabricados no pide consumo; las recomendaciones de Surtir ya no listan
  la fábrica y "+" agrega lo que falta (antes 1); sugerido de materiales = gasto de 30 días + mínimo (sin gasto, 2 ×
  mínimo); la fecha que alcanza el taller solo avisa, no frena; la capacidad la ajusta solo un supervisor. **Trampa:** el
  estimado de una OP es el costo congelado del renglón de la orden (`orden_items.costo_unitario`), no la ficha de hoy.

- **Rediseño visual de todo el sistema** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración, solo front, rama
  `claude/visual-redesign-color-palette-fe646c`, sale de `develop`). Pidió azul y blanco ("el rojo está bien, pero
  amarillos, verdes, morados, no sé qué"), usar todo el ancho ("Bonificaciones usa muy poca pantalla… se comen las
  palabras"), letra más grande y animaciones rápidas, sin que la gente tenga que aprender de nuevo: nada cambió de lugar ni de
  nombre, y no cambió ninguna cifra ni regla. Cómo se usa: `AGENT.md` §5. Se cambiaron los colores de base, no clase por clase. Por
  defecto mío (**falta confirmar**): lo listo/pagado es azul (ya no verde); lo pendiente es gris con letra ocre; en el computador
  la barra de abajo sigue abajo; "Cerrar sesión" ya no es rojo; en el taller, paso hecho = azul oscuro y el de ahora = azul claro.
  Los Excel, los PDF, el catálogo público y la firma del cliente no se rediseñaron (comparten la paleta en lo que usan de la
  app); los colores de Materiales en Costos siguen iguales porque ahí el color es el dato. Visto con datos de prueba a 1600 px y 390 px, claro y oscuro;
  no todas las pantallas en las cuatro combinaciones. Trampa: Tailwind 4 deja un tono distinto por uso (`--background-color-green-600`
  gana a `--color-green-600`).
- **Buscadores que recomiendan y lo importante arriba** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración): "que a medida que
  vayas escribiendo te vaya recomendando" y "el precio y lo que falta por pagar está casi en lo último". Detalle en
  `docs/PROYECTO.md` §5b. Los nombres se piden una sola vez al tocar el buscador (10 min de memoria) y se filtran en el
  aparato: nunca una petición por letra. Orden: el resumen (precio, falta por pagar, entrega, Registrar pago) va arriba; igual
  en cotización, cliente, trabajador (Editar primero, Desactivar de último) y consulta. No cambió ninguna cifra ni permiso. Por
  defecto mío (**falta confirmar**): en la tarjeta de Órdenes "Resta" pasó a "Falta"; en Inventario, Reserva y Producción lo de
  arriba (total, surtidos, traslados, garantías) se esconde mientras se busca y vuelve al borrar; en Producción el buscador va
  antes de garantías y devoluciones. Sin recomendaciones: variantes, íconos, módulos, conciliación y los de Alegra. De paso: la
  vigencia de una cotización salía un día antes (pantalla y WhatsApp); un día sin hora se lee con `diaSinHora` (`utils/fechas.js`).
- **Botón Atrás en todas las pantallas** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración, solo front): "hay muchos módulos que no
  tienen el botón de ir hacia atrás". Faltaba en 23 pantallas (Órdenes, Inventario, Clientes, Caja, Reportes…) y donde estaba era de
  cuatro formas distintas. Ahora es uno solo (`BotonAtras`): vuelve a donde estaba la persona; abierta desde un aviso o recargada, a la
  lista de esa pantalla o al Inicio. Por defecto mío (**falta confirmar**): también en las que están en la barra de abajo; en la factura vuelve a
  donde estaba (antes siempre a la lista de facturación).
- **Reemplazos en todo el sistema** (usuario, 2026-12-22: "cuando uno se va a reemplazar a otro… cambia su interfaz
  y la de los demás"; contestó el plan con "Sí, con lo recomendado"; **subido a `develop`** ese día (9ff1929d), no a `main`, sin migración). Trabajadores → ficha
  → "Va a otra tienda" registra el reemplazo (el mismo renglón de Bonificaciones, ya no a mano) y, mientras dura, la
  persona trabaja con esa tienda en Órdenes, Inventario, Surtir, Traslado, Caja y lo demás; sus ventas las sigue viendo.
  Detalle en `docs/PROYECTO.md` §7. **Regla:** "su tienda" del día a día
  es `Usuario::tiendaDeTrabajo()` / `trabajanHoyEn()`, nunca `tienda_default_id` a secas (esa es la ficha, para
  historial y reportes). Por defecto mío (**falta confirmar**): tipo nuevo **apoyo** (va a ayudar sin cubrir a nadie: no
  toca la bonificación); lo registra quien puede administrar a esa persona; la fecha de regreso es obligatoria; una venta
  digital mientras cubre cuenta para la tienda que cubre; al pasarle una orden vieja cuenta donde estaba el día de la
  venta; el pago viene con la caja de donde está; a quien cubren no le cambia nada; el asistente de IA sigue con la ficha.
  Antes de subir: mirar en producción (solo lectura, con permiso) qué reemplazos están vigentes ese día, porque a esas
  personas les cambia la pantalla de una. No visto en el navegador.
- **Entradas: también lo que no es efectivo** (usuario, 2027-01-02, **subido a `develop`** ese día, no a `main`, sin migración): "la caja solo cuenta el
  efectivo y está bien… que quede también el registro de la entrada cuando no es efectivo", en Reportes y en Finanzas. Caja no
  cambió. Detalle en `docs/PROYECTO.md` §6.18. Por defecto mío (**falta confirmar**): la lista arranca en "Sin efectivo" (el
  efectivo ya tiene su registro en Caja); las devoluciones restan y salen en la lista; es el valor que pagó el cliente, sin quitar
  la franquicia de tarjeta/Addi; el saldo a favor pasado entre órdenes no cuenta como entrada.
- **Filtro por paso en Producción** (usuario, 2026-12-23: "saber cuáles están en ebanistería o tapicería", sin
  migración). Detalle en `docs/PROYECTO.md` §6.8. **Regla:** "qué es trabajo del taller" vive en
  `Produccion::scopeEnElTaller()` y la usan Carga de trabajo y este filtro; no volver a escribirla aparte o los números
  de las dos pantallas dejan de cuadrar. Por defecto mío (**falta confirmar**): el número de cada botón es lo que está
  ahí ahora; "Le llegan después" cuenta las que tienen ese paso pendiente; "Limpiar" de Filtros también quita el paso.
- **Programación de producción** (usuario, 2026-12-23: "producir programado… en ese día, en esa semana… a quién
  se lo van a asignar… el mismo formulario", **subido a `develop`** ese día (c379142d), no a `main`, trae **migración** `2026_12_26_000001_programacion_de_produccion`,
  solo agrega). Producir → "Programar": la misma hoja dentro de una programación de un día o una semana; Producción →
  Programación para verla, cambiarla, arrancarla o imprimirla. Detalle en `docs/PROYECTO.md` §6.8. Por defecto mío (**falta
  confirmar**): la pieza se crea al programar, así la **tela y los materiales quedan apartados desde ese día**; arranca sola
  cada hora de 6 a. m. a 6 p. m. el día que toca (también un día cerrado si se programó igual); la semana es lunes a sábado;
  "quién lo hace" es opcional y sirve también en Producir ya; el aviso de capacidad solo avisa; "Quitar lo que espera"
  cancela las piezas (se ven como canceladas) y borra la programación si no queda nada; programa quien tiene
  `gestiona_produccion` (igual que Producir) y la mira quien ve Producción. **Trampa:** una pieza programada es
  `pendiente` con `plan` y sin `plan.arrancada_at` (`Produccion::esperaSuDia()`); no tratarla como una pendiente
  olvidada. Visto con servidor falso (390 px, claro y oscuro); la hoja PDF no se vio impresa.
- **Venta de independiente abonada a una tienda** (`docs/PROYECTO.md §6.10`):
  el documento dice "sin implementar", pero **ya está hecho**: migración
  `2026_08_06_000004_agregar_tienda_abonada_a_ordenes`, selector en
  `NuevaOrdenView` / `EditarOrdenModal`, y comisiones en
  `ComisionIndependientes` + `ComisionController::sincronizarAbonoAlmacen`.
  El plan quedó como histórico; la regla vigente es la de §2 "independientes".
- **Git Flow desde cero** (usuario, 2026-12-15): se borraron todas las ramas y worktrees; quedaron
  `main` y `develop` (iguales ese día). Flujo en `docs/flujo-de-ramas-git.md`. Las ramas `claude/…`
  que nombra este archivo ya no existen. Lo que **no estaba en `main`** quedó en
  `Desktop/Respaldo-ramas-Sistema-De-Ventas-2026-12-15` (`LEEME.md` dice cómo recuperarlo): recibo de
  entrega firmado, devolver sin llevarse nada, hardening de seguridad de septiembre, `COLA_ACTIVA`,
  deudas de clientes, corregir pagos/comisiones (octubre) y el reintento al crear orden sin conexión.
- **Elena asesora experta + Clientes de redes** (`docs/contrato-agentes.md`),
  hecho el 2026-10-08, **sin subir**, rama `claude/ai-sales-improvement-feddff` + repo
  `Desktop/Agentes`. Trae **migración** (`2026_10_16_000001_create_clientes_redes_table`,
  solo crea tabla). Pedido del dueño: método de venta consultivo, pregunta de enganche al
  final, asesor humano siempre a la mano, un intento de retener al que se va, 5 % efectivo,
  y **nombre + celular antes de transferir** → ficha en Clientes → Redes. Si el cliente no
  quiere dar datos se transfiere igual. **El catálogo va primero**: si el cliente pide una
  categoría ("quiero ver camas"), Elena lo manda de una vez y en el mismo mensaje pregunta
  para entender qué busca (dueño: el catálogo despierta el interés; **no usar la palabra
  "antojar"**, le parece rara). El cliente queda en Clientes → Redes **apenas da nombre o
  celular**, aunque no pida asesor (`guardar_contacto` → `POST /api/agentes/clientes-redes`,
  sin tarjeta), y Elena lleva un resumen de lo que busca (`interes`). **Regla del dueño:
  si la IA no sabe un dato, no lo inventa: lo pasa a un asesor** (está por encima de
  cualquier técnica de venta; sección SI NO LO SABES del prompt). Evaluación con el modelo
  real (`npm run eval`, la clave la pone el dueño en su PowerShell; aquí no hay
  `OPENAI_API_KEY`): 72 %/67 % → 97 %/92 %. Trampa: aunque el prompt lo prohíba, gpt-4o
  decía "te envío el catálogo" sin llamar la herramienta; por eso existe
  `core/verificacion.js` (revisión antes de enviar). Orden de despliegue
  sugerido: backend, agentes, front.
  Los `npm run eval` nuevos (9 casos de ventas) **no se han corrido** (cuestan dinero).
- **Clientes → Redes también a mano** (dueño, 2026-10-13): el apartado es la base de datos
  de interesados, no solo lo que guarda Elena. Botón *Agregar*: llamada, vino a la tienda,
  referido, otro, o WhatsApp/Instagram sin pasar por Elena. Un registrado a mano con
  WhatsApp usa el celular como identificador (igual que el agente) y Elena sigue llenando
  esa ficha. No se repite celular. Sin migración. Detalle en `docs/PROYECTO.md` (Clientes).
- **Garantías posventa** (`docs/PROYECTO.md §6.9b`), hechas y **subidas** el
  2026-10-09 (commit 95e0c15, rama `claude/warranty-post-sale-management-b20972`). Trae **migración**
  (`2026_10_17_000001_garantias_posventa`, solo agrega). De paso se corrigió que
  `ProduccionController::crearPasos` borraba los pasos completados (y en cascada las
  horas/calificaciones de `paso_trabajadores`) al rearrancar una pieza: ahora solo quita
  lo no hecho y agrega después (`agregarPasos`). Recoger el mueble de la casa no es ruta
  de conductor: se marca a mano "Ya llegó al taller".
- **Firma remota de la orden** (2026-10-09, **subida** junto con el arreglo de fotos de
  borrador y la revisión del anexo; misma rama, sin migración).
  Decisiones del dueño: orden y anexo se firman **juntos, una sola firma**; se manda
  desde Nueva orden **y** desde una orden ya creada sin firma; **sin firma no se crea
  la orden** (venta virtual: se manda el enlace y se guarda como borrador si el cliente
  se demora); el cliente ve productos completos, plata, entrega y sus datos (si algo
  está mal, se lo dice al asesor: no edita nada). Detalle en `docs/PROYECTO.md` §6.16.
  Trampa: SQLite convierte en texto las columnas que no existen entre comillas; en las
  pruebas, crear de verdad las columnas que se leen (`clientes.telefono`...).
- **Chat de la orden con varias fotos** (2026-10-09, **subido**). Trae **migración**
  `2026_10_18_000001_varias_fotos_en_chat_de_orden` (`orden_mensajes.imagenes`, solo
  agrega; `imagen_url` sigue con la primera). Qué fallaba: una sola foto; el input no se
  limpiaba si algo salía mal (elegir la misma foto otra vez no hacía nada); una foto que
  fallaba borraba a otra que sí subió; `fetch` a mano sin reintento. Además el chat se
  escondía en silencio a Producción y a los compañeros de tienda. Ahora participan
  supervisores, `gestiona_produccion`/`acceso_produccion` y, entre vendedores,
  `Orden::laPuedeEditar` (no conductores); la pantalla pinta el chat y se esconde sola
  si el servidor responde 403.
- **Módulo de Finanzas** (`docs/PROYECTO.md §6.18b`): **implementado el
  2026-10-10 y subido a `main` ese día** (el dueño pidió subirlo al terminar). Trae **3
  migraciones** (`2026_10_19_000001_costo_empleador_en_nomina`,
  `2026_10_20_000001_crear_finanzas`, `2026_10_21_000001_prestaciones_y_liquidaciones`;
  solo crean/agregan). Incluye las recomendaciones: herramienta `resumen_financiero` del
  asistente, cierre de mes (foto congelada; no se registran gastos en meses cerrados),
  resumen del día 1, cuentas por pagar a proveedores (la factura es gasto del mes de la
  factura; sus abonos solo cuentan como caja), garantías, rentabilidad por canal y
  estacionalidad. **El costo de producción real NO está listo** (dueño, 2026-10-10): sigue
  el estimado por fichas, apagable en Ajustes. Nómina ahora tiene **Prestaciones**
  (prima, cesantías, intereses, vacaciones: debido = provisionado en pagos − pagado) y
  **liquidaciones** al retiro (`LiquidacionContrato`: ciclos pendientes, prestaciones,
  vacaciones, indemnización art. 64 configurable, préstamos; se puede anular). Falta
  que el dueño/contador confirme los valores por defecto de Finanzas → Ajustes y de
  Prestaciones (SMMLV, fechas límite, días de vacaciones, indemnización). El simulador usa el factor real de la nómina, no un % fijo. "+ Gasto" va en
  el encabezado y no flotando: abajo a la derecha está el asistente de IA. Junta ventas,
  nómina, comisiones, caja y compras con gastos fijos (plantillas recurrentes calculadas
  como los ciclos de nómina) y variables; P&G (devengado) y flujo de caja, calendario de
  pagos y proyecciones. Fase 0 (huecos) **hecha el 2026-10-09, sin subir**; faltan P1, P2,
  P4–P10 (§12). Decisiones del dueño ese día:
  - **Los reportes no cuentan órdenes canceladas** (ni lo vendido ni lo abonado):
    `Orden::ESTADOS_FUERA_DE_REPORTES` en Stats, Reportes y el asistente. El conteo de
    "canceladas" sigue saliendo aparte. **Cambiado en parte el 2026-11-19** (usuario: "es
    plata que ya no está"): en lo COBRADO por fecha de pago de la empresa/tienda (Reportes
    → Ventas, cobranza del panel, Tiendas, Finanzas cobrado y flujo, asistente) la
    cancelada sí cuenta (`Orden::ESTADOS_FUERA_DE_LO_COBRADO`): el anticipo el día que
    entró, la devolución resta el día que sale (antes el anticipo desaparecía del mes en
    que entró y la devolución no se veía). Lo vendido y lo de cada persona siguen sin
    ella. **Subido a `main`** el 2026-11-19 (commit 7e50509e), sin migración.
    Ojo: un mes cerrado en Finanzas conserva su foto vieja.
  - **La nómina cuesta más de lo que se le paga al trabajador**: aportes del empleador y
    prestaciones se calculan **por detrás** en Nómina (`Services/CostoEmpleador`), sin tocar
    el `total`, y se congelan en `nomina_pagos.costo_empleador(_detalle)`. **Trae migración**
    `2026_10_19_000001_costo_empleador_en_nomina` (solo crea tablas y agrega columnas).
    **Todo personalizable** (pedido del dueño: cambia la ley y no a todos les toca lo mismo):
    conceptos como filas, porcentaje con fecha de vigencia (un cambio de ley se carga
    "desde" y no mueve lo de antes), excepciones por trabajador (sin pensión, ARL del
    taller). Nunca volver a meter porcentajes fijos en el código. Vienen los de ley 2026
    (salud/ICBF/SENA apagados por exoneración, ARL 1): **revisar con el contador**.
  - **La caja de tienda no entra a Finanzas** (es el efectivo de las ventas, ya en `pagos`).
  Trampas: `nomina_pagos.total` es NETO (sin seguridad social ni cuotas de préstamo);
  `ComisionController::resumenDelMes()` escribe (no llamarlo desde lecturas: Finanzas lee
  `comisiones.monto_comision`, que `comisiones:poner-al-dia` deja al día a las 6:30).
- **Corregir abonos, no solo el anticipo** (2026-10-13, **subido a `main`** ese día,
  commits 230be13 + d3ccfcb, rama `claude/edit-order-payments-1cf4f1`, sin migración). Pedido del dueño: el vendedor lo
  pide (motivo + soporte, como el anticipo), el supervisor lo hace directo; queda en el
  historial. Se reutilizó todo el camino de `SolicitudCambio` / `PATCH /pagos/{id}`; lo
  nuevo es la pantalla ("corregir" en el historial de pagos) y que la solicitud se frena
  al pedirla si al aprobarla no se podría aplicar. Decisiones del dueño ese día: el
  monto se corrige también en `listo_entrega` y `en_camino` (no en `entregado`); y
  **corregir un pago a tarjeta/Addi/otro quita el descuento condicionado**, igual que al
  registrarlo (`Pago::pierdeDescuentoSiPasaA`, aviso 409 + `aceptar_perdida_descuento`;
  al aprobar la solicitud de un vendedor se acepta solo, porque el resumen ya lo decía).
  **Y al revés (dueño, mismo día): corregir de tarjeta a efectivo/transferencia
  devuelve el descuento** ("que tal que se haya equivocado el cliente o el vendedor"),
  si ya no queda ningún pago con tarjeta/Addi/otro y si con el total rebajado no queda
  pagado de más (si pagó el precio completo, se corrige solo el medio). La cifra sale de
  `descuento_condicionado` o, si editar la orden la dejó en 0, del historial
  (`DescuentoCondicionadoService::montoPerdido` / `devolver`, `Pago::recuperaDescuentoSiPasaA`).
- **Promociones por tienda** (2026-10-16, **sin subir**, rama
  `claude/inventory-promotions-by-store-d04803`). Trae **migración**
  `2026_10_23_000001_promociones_por_tienda` (crea `promociones` y `promocion_tienda`,
  agrega `orden_items.promocion_id`; solo agrega). Pedido del dueño: escoger producto o
  variante (la cama Bali de 1.40), tiendas, cuánto y fechas, "para no cambiarle el valor a
  cada rato". Decisiones que tomé por defecto y **falta que el dueño confirme**: solo un
  supervisor las programa; cuenta la tienda donde se vende; el descuento manual del
  vendedor y el 5 % de efectivo se aplican **encima** de la promoción (no se cambió ninguna
  regla de plata existente); lo mandado a fabricar igual sí la lleva, lo personalizado no.
  `precio_adicional` de una opción es el **precio completo** de esa versión (commit
  8be6205; en 0 = el del producto). Inventario → Gestionar, las pastillas de la tarjeta,
  Reserva, Editar orden, el Excel de inventario y el **precio sugerido del cambio por
  garantía** todavía lo trataban como recargo ("+$", base + opción); se corrigieron el
  2026-10-16 (mismo trabajo). Nunca volver a sumarlo. **Elena todavía no
  sabe de promociones** (lee precios directo de la BD): cotiza a precio de lista.
  **Una promoción para varios productos** (2026-10-28, **subido a `main`** ese día, commit 764d1b9, rama
  `claude/inventory-promotion-function-5ec0d4`, trae **migración**
  `2026_11_03_000001_promociones_varios_productos`: crea `promocion_productos`, copia las
  promociones que ya existen y afloja las llaves de `promociones.producto_id/config_id/
  variante_id` a `nullOnDelete`). Pedido del usuario: la misma promoción con las mismas
  reglas a varios productos "fácil y rápido", **opcional** (lo normal sigue siendo uno), y
  "ten en cuenta siempre las variantes": por cada producto se pregunta si va a todas sus
  versiones, solo a algunas o a ninguna. Detalle en `docs/PROYECTO.md` (Inventario). No
  cambió ninguna regla de plata ni cómo se calcula el precio.
- **Perfiles alternos guardados en la cuenta** (2026-10-16, **sin subir**, rama
  `claude/dual-profiles-persistence-61ee57`). Trae **migración**
  `2026_10_24_000001_perfiles_alternos_autorizados` (agrega `perfiles_alternos.autorizado_at`).
  Queja del usuario: la sesión de cada perfil vivía en el localStorage; en otro aparato o si
  el navegador lo borraba, había que reactivarlos. Ahora: la principal anota (PATCH
  `mis-perfiles-alternos`) y la otra persona **autoriza con su propia sesión**
  (`POST /auth/perfiles-alternos/confirmar`); al entrar en cualquier aparato,
  `POST /auth/perfiles-alternos/sesiones` le abre la sesión a los autorizados que falten.
  Seguridad: anotar a alguien no lo autoriza (antes cualquiera podía anotar al supervisor);
  desactivarlo o que cambie su contraseña retira el permiso. Los vínculos viejos se
  autorizan solos la primera vez que abre la app el aparato que tiene esa sesión.
- **Comisiones atrasadas: dos meses juntos** (2026-10-15, **sin subir**, sin migración).
  Pedido del dueño: si se demoran en pagar y se juntan dos pagos, que se sepa qué es de
  qué fecha. Hecho: Listas muestra todo lo por pagar con un bloque por mes y la fecha
  en que se debía pagar; se paga del más viejo al más nuevo con un recibo por mes; pagar
  en desorden se frena. **No cambió ninguna regla de plata**: cada mes se calcula y se paga
  igual que antes. Por qué el orden: los anticipos se descuentan "hasta el mes que se
  paga", así que pagar octubre antes que septiembre le descontaba los dos anticipos a
  octubre y lo entregado ese día cambiaba. Las bonificaciones de Nómina no entran (van
  en cada pago de nómina). Tests en `ComisionesAtrasadasTest`.
- **Abonos de comisión** (2026-10-19, **subido a `main`** ese día, commit 8f59fdd, sin migración, rama
  `claude/compassionate-blackwell-a0a2df`). Pedido del dueño: pasó el día de pago de agosto
  y a los vendedores les dieron un abono, no todo; que Listas siga mostrando lo que falta.
  No es todos los meses: se anota el día que se da (Listas → "Registrar abono"). Se guarda
  como un anticipo más del mes de esa comisión, en **su propio renglón** (clave `abono:…`):
  antes `asegurarHasta` buscaba el anticipo fijo por mes y un segundo renglón del mismo mes
  lo habría pisado; ahora busca por clave. No cambia ninguna regla de plata (comisión,
  pool, partes del equipo iguales); solo lo que se entrega al pagar. Trampa evitada: anotarlo
  con el mes de hoy (octubre) no lo descontaba de agosto (el corte de agosto es agosto).
  Tests en `ComisionesAtrasadasTest` (sección abono).
- **Conciliación de comisiones contra los Excel de ventas** (empezó 2026-10-19, pedido del
  dueño: tienda por tienda, mes por mes). Excel `Downloads/VENTAS EDEN 2026.xlsx` (una hoja por
  mes: ventas, restauración, compartidas). La "Hoja1" es un **borrador de alguien, no la
  cuenta oficial**: no compararse contra ella. Agosto El Edén: cuadra (18 ventas $53,59 M +
  R-1093); se corrigió a mano el pago de Laura Parra #4297 a tarjeta; quedó Gladys $301.019,
  Sebastián $257.709, Manuela (5 días de reemplazo) $11.033 por pagar. **Septiembre El Edén
  cuadra** (2026-10-20): 24 ventas $98,25 M + R-1116 $1,8 M; corregidos Natalia #4315 (Addi),
  Claudia #4359 (tarjeta), abonos de Paola #4356; Lorena #4340 se dejó como tarjeta (el Excel
  dice transferencia: pendiente de verificar). Quedó $1.247.352 para Gladys y para Sebastián.
  R-1116 la subió Henry compartida con el Edén y el Excel dice Gladys: **da lo mismo en plata**
  (toda restauración entra al bolsón de independientes, la suba quien la suba; la tienda cobra
  su 5 % igual). Archivo para el usuario: `Downloads/Conciliacion comisiones Eden ago-sep 2026.xlsx`
  (lo arma un script de PHP con PhpSpreadsheet del vendor; marca VERIFICAR lo corregido).
  **Pereira** (2026-10-22, solo órdenes, no comisiones: el dueño pidió "si las órdenes están
  bien subidas"). Excel `Downloads/VENTAS DE CASA JUNIO 2026 (1).xlsx` (hojas AGOSTO 2026 y
  SEPTIEMBRE 2026: Circunvalar + Unicentro) y, para cruzar, `FORMATO INFORME DE VENTAS MENSUAL
  DE CASA UNICENTRO 2025} (1).xlsx` (hasta agosto; necesita `-d memory_limit=2G`). Agosto: sistema
  $57,914 M vs Excel $52,214 M = #1239 Julieth Paola Morales $5,7 M que no está en el Excel.
  Septiembre: $90,127 M vs $89,897 M = Iván Delgado #1255 (+$220.000) y #1242 Karolay ($10.000).
  Las órdenes de Génesis del 27–31 ago están en Unicentro (traslado registrado al cerrar
  Circunvalar) y el Excel las pone en Circunvalar. Q3 de Pereira **sin pagar** a esa fecha.
  2026-10-23: el usuario corrigió todo lo demás de Pereira. **Decidido (dueño, 2026-10-24):
  Circunvalar y Unicentro NO se juntan**, cada una con su meta y su pool, aunque Circunvalar no
  comisione nada: no llegó a la meta de $40 M ni en julio (~$34 M) ni en agosto (~$23 M; cerró
  el 27). Las órdenes de Génesis del 27–31 ago (José Norbey #1235, Yamil Avid
  #1236, Choconta #1238, Nancy Obando #1240, R-1100 Clara Muñoz) **se quedan en Unicentro**
  (ella se cambió de tienda esos días; el traslado del 27–31 ago está bien registrado). La
  mitad de Génesis de la #1224 (julio, compartida con Juan Esteban) sigue en Circunvalar.
  **#1215 de Génesis (WhatsApp, 17 jul, $3,2 M)** contaba para Unicentro (le daba $134.454 en
  julio): la migración de `tienda_vendedor_id` (2026_10_04) llenó las digitales viejas con la
  tienda donde estaba la comisión, y esa ya estaba en la de hoy. Se corrige con la migración
  `2026_11_01_000001_venta_1215_cuenta_para_circunvalar` (solo esa orden; **sin subir** al
  2026-10-24). Desde julio era la única digital, de cualquier tienda, con la tienda del
  vendedor distinta de la de la orden.
  **Norte agosto** (2026-10-23): la fuente es la pestaña NORTE de `Downloads/08 DE AGOSTO 2026.xlsx`
  (reporte de agosto de todas las tiendas, ya validado contra Alegra/caja). Todas las órdenes
  están en el sistema menos la restauración de Alba Lucía Ovalle ($6 M, "no está en Sodege").
  Sistema: $684.368 por persona (Paola, Martha, NN = empresa) vs Excel $682.683 (Martha $650.120:
  el Excel le resta un 2,5 % por un "reemplazo de Jessica" que no está registrado). Diferencias:
  R-1101 cuenta como venta porque un cojín de $0 no está marcado como restauración; tarjeta en
  Aura #4301 y Omar #4310 (Excel) vs efectivo (sistema); Janeth #4309 con tarjeta solo en el
  sistema. **Norte ago+sep con el Excel de la tienda** (`Downloads/RELACION VENTAS DECASA NORTE
  2026 (1).xlsx`, hojas AGOSTO 2026 y SEPTIEMBRE 2026, hechas el 21 oct; la hoja "CORRECCION
  SEPTIEMBRE" es de 2025): todas las órdenes están (sep cuadra exacto $107,516 M). La comisión
  NO cuadra por **reglas que decide el dueño** (no tocar sin que lo diga): (1) ventas de **Jessica
  Rincón** (ago #4275, #4276, #4306, FV2-1 = $17,78 M; sep FV2-14) ya se le pagaron aparte y la
  tienda las saca; en el sistema suman al pool de Norte (las de agosto a nombre de Paola);
  (2) FV2 de **Margarita** en agosto (FV2-7/12/13) la tienda las saca; (3) Martha en agosto
  cobra menos en el Excel ("ingresó 4 agosto") y Paola se lleva sola la venta de Olga #4277
  ("trabajó sola"); (4) la tienda divide las **restauraciones** por 1,19 y el sistema no; (5) en
  septiembre la tienda no resta la tarjeta. Sistema: ago $684.368 c/u, sep $919.713 c/u; tienda:
  ago Paola/NN $503.946 y Martha $245.963, sep $876.414 c/u. Nada de Norte ago/sep pagado aún.
  **Decisión del dueño (2026-10-23):** las ventas de Jessica (ya pagadas aparte) y las FV2 de
  Margarita **no suman al pool de Norte**. Se hizo la marca por orden "fuera del pool" (no
  suma a meta ni pool y no paga comisión; ver `docs/PROYECTO.md`), **sin subir**, con
  **migración** `2026_10_31_000001_ordenes_fuera_del_pool` (solo agrega). Subida a `main` el 2026-10-23 (ver git log). Falta que
  un supervisor marque #4275, #4306, FV2-1, FV2-14 (Jessica: las que se le pagaron) y FV2-7,
  FV2-12, FV2-13 (Margarita). **#4276 (César Martínez) es de Paola: NO se marca** (dueño,
  2026-10-23). Más decisiones de ese día: **Martha no estuvo del 1 al 4 de agosto** (27 días;
  se registra como reemplazo de Paola a Martha del 1 al 4, así Paola no pasa de 31 y solo baja
  Martha); **Helena Grosso #4293 vale $4.640.000** (los $2.190.000 del Excel son lo que le falta
  pagar); Aura #4307 ya está pagada. Con eso agosto da Paola/NN $306.817 y Martha $271.097
  (pool $794.731 + R-1094 $30.000 c/u). La hoja de la tienda ($503.946 Paola/NN) no se puede
  reproducir: lo más probable es que les dejaron las ventas de Jessica dentro del pool.
  Débito sí paga 5,5 %; restauraciones sin IVA y con el 50 % (ver §2 Restauraciones).
  **Norte ago y sep CERRADOS (2026-10-23)**, confirmado en Listas: ago Paola/NN $306.816,
  Martha $271.098; sep Martha/Manuela/NN $892.262; Jessica $0. Las 7 órdenes quedaron marcadas
  "fuera del pool" y el reemplazo "Paola cubre a Martha 1–4 ago" registrado (en realidad la
  cubrió Jessica, de vacaciones; entonces la reemplazo cobraba el 5 % de sus ventas, ya pagado:
  registrar a Jessica le habría dado ~$34.000 más del pool). Desde septiembre, los reemplazos
  se registran con quien de verdad cubrió. Quedan sueltos (no cambian la comisión): pagos que
  faltan en sep (#4348 $3,28 M, #4361 $1,4 M, #4343 $900.000), restauración de Alba Lucía
  Ovalle sin subir, R-1101 con un cojín de $0 sin marcar como restauración.
  **2026-10-28:** Paola subió las restauraciones de agosto que faltaban como R-1133 (Alba Lucía
  Ovalle, $6 M) y R-1134 (Claudia Valencia, $1,1 M); por pedido del usuario la migración
  `2026_11_05_000001_restauraciones_norte_agosto_r1090_r1133` las pasa al 31 y al 15 de agosto
  (la 1134 queda como R-1090 y el contador de R vuelve a 1133) y rehace sus comisiones en agosto
  (equipo Paola/Martha/NN). Agosto de Norte ya estaba pagado: lo de estas dos sale aparte en Listas.
  Archivo: `Downloads/Conciliacion Norte ago-sep 2026.xlsx`. Script reutilizable:
  `conciliar.php` + un archivo de filas por tienda (en el scratchpad de la sesión; se pierde con ella).
  Archivo: `Downloads/Conciliacion ordenes Pereira ago-sep 2026.xlsx`.
  Leer producción solo lectura con `.env.lectura-produccion` (raíz del repo principal), con
  permiso del usuario.
- **Comisiones personalizables** (`docs/PROYECTO.md §6.10`). Pedido del dueño
  (2026-10-26): que las reglas de comisión no estén fijas en el código "por si algún día cambia
  el funcionamiento de todo, sin dañar nada". **Fase 0 hecha y subida a `main` el 2026-10-27
  (commit 7e51c47), sin migración**, rama `claude/comisiones-module-analysis-c42e66`: catálogo `App\Support\ReglasComision`
  con los valores de hoy y todo el cálculo pidiéndolos ahí. **No cambió ni un peso**: prueba
  diferencial byte a byte (8.000 órdenes, todos los caminos, pagos incluidos) y suite completa.
  Mismo patrón que `CostoEmpleador`. Decisiones del dueño (2026-10-27): permiso aparte
  `acceso_reglas_comision` (solo lo da quien ya lo tiene), reglas por tienda y por persona,
  hacia atrás solo sin pagos y con confirmación, Estadísticas siguen 50/50 con la compartida.
  **Fases 1 y 2 subidas a `main` el 2026-10-27 (commit 12d38e3)**. Fase 1 trae **migración**
  `2026_11_02_000001_reglas_de_comision` (solo crea/agrega): tabla con fecha, foto al pagar y
  API. **Fase 2** (sin migración nueva): pantalla Comisiones →
  Reglas con simulador y el interruptor "Reglas de comisión" en la ficha del trabajador.
  **Al subir, nadie tiene el permiso**: el primero lo da un supervisor con acceso a Comisiones
  (después, solo quien ya lo tiene).
  **Fase 4 hecha y subida a `main` el 2026-10-27** (commit 55f6b86, sin migración): repartos como reglas de tipo
  opción (bolsón cada uno/se reparte y quién entra, pool por días/iguales, restauración
  iguales/autor primero, restauraciones como ventas por tienda, no arrastrar deuda trimestral,
  compartida por tienda/persona). Con "restauraciones como ventas" la restauración entra al pool (÷1,19) y deja de pagarse
  aparte, para no pagar doble (confirmado por el dueño el 2026-10-27). Tramos/bono del pool y forzar cobro individual: el dueño dijo "no por ahora".
  El 2026-10-27 pidió el diseño del pool por tramos o bono: está en el §10 del plan (sin
  programar). Decisiones del dueño ese día: los tramos **suman** (cada uno paga su % sobre lo
  que cae en él, sin saltos), el bono va **encima** del pool y es **para el equipo** (se reparte
  como el pool), y **solo en tiendas mensuales** (las trimestrales guardan la deuda en pesos de
  pool, que con tramos no se puede volver ventas). Los tramos empiezan en el 100 % de la meta:
  pagar pool por debajo de la meta rompería una de las 3 condiciones que "no cambian nunca".
  Programado el mismo día (sin subir, sin migración), apagado por defecto: `poolDe` /
  `desglosePool` para el pool mensual, la regla no se deja poner en una tienda trimestral.
  Prueba diferencial sin cambio de montos.
  Trampa: el simulador no muestra reglas que cambian lo guardado en cada renglón
  (`ReglasComision::SE_VEN_AL_RECALCULAR`); avisa y se ven tras el recálculo.
  El dueño confirmó la semántica de "restauraciones como ventas" (2026-10-27) y la Fase 4 quedó
  en el commit 55f6b86.
  **Fase 3 hecha y subida a `main` el 2026-10-27** (commit 8723ad8, sin migración): Ayuda, desglose, totales de la tienda,
  detalle de la comisión, Excel y asistente leen las reglas (`GET /comisiones/reglas/vigentes`,
  `utils/reglasComision.js`). Con las reglas de siempre dicen lo mismo que antes; no cambió
  ningún cálculo. Un texto nuevo con una cifra de regla (5 %, ÷ 1,19, 50 %, día 20) se escribe con
  esas funciones, nunca a mano. Quien no tiene Comisiones recibe solo la regla general (la Ayuda
  es de todos, las excepciones por persona no).
- **Cómo cobra quien reemplaza, personalizable** (2026-10-29, **sin subir**, sin migración, rama
  `claude/mystifying-wozniak-21d359`). Pedido del dueño: poder escoger en Reglas que quien
  reemplaza cobre "por ventas hechas por ese vendedor en esa tienda con cierto porcentaje" en vez
  de por días, **como opción, no aplicada ya**. Reglas `reparto_reemplazo` (`dias` por defecto /
  `sus_ventas`) y `pct_reemplazo` (5 % por defecto). Decisiones del dueño para `sus_ventas`: solo
  los reemplazos (no traslados ni equipo), sus ventas de esos días **no suman a la meta ni al
  pool**, quien faltó **pierde esos días**, el porcentaje es su propia regla. Por defecto mío
  (**falta que el dueño confirme**): mismo 50 % y día de pago; quien cubre no entra ese día al
  reparto de restauraciones ni del almacén. Detalle en `docs/PROYECTO.md` (Comisiones) y §11 del
  plan de comisiones personalizables. Con la regla apagada no cambia ni un peso (suite completa).
- **Comprobante de pago de bonificaciones para firmar** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración). Pidió "una factura
  de pago" con las dos firmas, los meses y el total, con vista previa e impresión. En el papel dice **Comprobante de pago**
  (una factura es un documento de la DIAN). Detalle en `docs/PROYECTO.md` §6.10. No cambió ninguna regla ni cifra. Por
  defecto mío (**falta confirmar**): el comprobante de un mes del medio se puede imprimir (con las cifras de Listas y lo más
  viejo como pendiente), pero el pago no se deja registrar saltándose un mes; se firma a mano, no con la firma guardada; (decidido por el usuario el mismo día: quien paga solo firma, sin nombre ni cédula, porque a veces paga otro; quien recibe lleva solo el nombre) no
  lleva consecutivo sino una referencia (fecha + persona) y no queda guardado: se vuelve a sacar de lo pagado ese día.
  **Abre rápido** (usuario, 2026-12-24: "se demora muchísimo", **subido a `develop`** ese día, sin migración): repetía la cuenta entera de Listas (53
  consultas); ahora usa la que Listas dejó en caché una hora (`foto`, 7 consultas). Se bota si a la persona se le paga o se le mueve un
  anticipo; un pago de un cliente después de cargar Listas no la bota: el papel dice lo que mostraba Listas.
  **Descargar PDF baja el archivo de una** (usuario, mismo día, subido a `develop`: "lo único que me sale es para copiar y compartir"):
  **Cabe en media hoja carta** (usuario, mismo día, subido a `develop`): sin "Forma de pago", y vuelve la cédula en las dos firmas (la de quien paga, en blanco
  para escribirla, sin nombre). Es papel carta con todo en la mitad de arriba; con muchos meses pasa a la hoja completa.
  `descargarPdf`. Nómina sigue con la hoja de compartir (`compartirOBajarPdf`).
- **Excel de Listas** (2026-10-28, **subido a `main`** ese día, commits db021a5 + 8bef5f1,
  sin migración, rama `claude/mystifying-wozniak-21d359`). Revisado con una copia de
  producción hecha en modo solo lectura: cuadró con Listas (13 personas, $13.918.917).
  Datos raros vistos (no tocados, deciden ellos): R-1095 de Henry cuenta como venta y no
  como restauración; R-1101 de Norte por el cojín de $0. Pedido del dueño: estando en Listas, un Excel con todo
  lo que se va a pagar, por persona y tienda, cada orden, por qué se resta o no la tarjeta,
  el ÷ 1,19, de dónde sale cada monto y los totales. Sale de `por-pagar?detalle=1` (la misma
  cuenta de Listas, nada recalculado aparte); detalle en `docs/PROYECTO.md` (Comisiones). No
  cambió ninguna regla de plata. Trampa: en un pool, el monto por orden es solo cómo se
  reparte la parte de la persona sobre sus ventas que ya cuentan (a prorrata); la cuenta real
  es la de la tienda (pool × días ÷ días del equipo − lo ya pagado). El libro lo dice así.
- **Tres Excel en Comisiones** (2026-10-30, **sin subir**, sin migración). Pedido del dueño:
  que un supervisor saque el Excel de cualquier mes o de cómo va el mes, "entendible para
  todos y bien organizado". El botón Excel ahora abre una hoja: lo que se va a pagar (Listas),
  un mes completo (sin los filtros de la pantalla) o cómo va el mes (estimado, en ámbar).
  Detalle en `docs/PROYECTO.md` (Comisiones). No cambió ninguna regla de plata. Por defecto
  mío (**falta que el dueño confirme**): lo sacan los mismos que hoy (acceso a Comisiones);
  "falta cobrar" usa el mayor entre el % para cobrar y el % para la meta.
- **Excel "Pagos pendientes"** (2026-11-23, **subido a `main`** ese día, sin migración, rama
  `claude/analisis-modulo-comisiones-2853b9`). Pedido del usuario: "Lo que se va a pagar" no dice
  bien cuánto le tocaba a cada uno en cada mes atrasado, cuánto se le dio en abonos y cuánto falta.
  Estado de cuenta por persona, detalle en `docs/PROYECTO.md` (Comisiones). No cambió ninguna regla
  ni cifra. Por defecto mío (**falta confirmar**): lo que todavía no se puede pagar mira 12 meses
  hacia atrás e incluye el mes en curso (estimado, en ámbar); lo que ya no se va a pagar (mes
  cerrado sin meta) sale aparte y no suma a lo que falta.
  Mismo día (usuario, **subido a `main`**): en Listas la cifra grande (tarjeta, cada mes, total y
  aviso de atrasados) es **lo que falta entregar**, ya sin anticipos ni abonos; la bonificación
  completa va debajo en pequeño. Antes salía el total y con un abono dado parecía que se debía todo.
  2026-11-24 (usuario, **subido a `main`**): al abrir un mes en Listas sale "Todavía no cuentan" con
  cada orden de `ordenes_pendientes` y su marca (le falta para la mitad y cuánto, espera la meta, no
  bonifica, espera el trimestre). Antes solo había un número en la línea naranja.
  2026-11-25 (usuario, **subido a `main`** ese día, sin migración, solo front): los pagos pendientes también se
  sacan **por tienda, por independiente o por persona** para mandárselos, desde las opciones "Una
  tienda o un independiente" y "Una persona" (Bonificación del mes / Pagos pendientes). Por defecto
  mío (**falta confirmar**): en el de una tienda, quien cubrió en otra sale solo con lo de esa tienda,
  y se le descuenta solo lo de esos meses (la lista de anticipos también, desde el 2026-11-25).
  Mismo día (usuario): el selector "De quién" (Todos / una tienda / un independiente / una persona)
  está también dentro de la opción **Pagos pendientes** (`excelPendDe`; las personas no repiten a los
  independientes). Revisado con servidor falso: los recortes suman lo mismo que el de todos.
  Mismo día: el "De quién" se quedaba "Cargando…" un buen rato en producción porque se llenaba con
  la cuenta entera de 12 meses (`/comisiones/pagos-pendientes`). Ahora sale de `/pagos-pendientes/quienes`
  (una consulta: quién tiene renglones pendientes o listos en 13 meses) y la cuenta se pide solo al
  descargar, una vez por hoja abierta. La cuenta de 12 meses sigue siendo lenta (resumenDelMes por mes).
- **Excel de una tienda, de un independiente o de una persona** (2026-11-05, sin migración; la persona que estuvo en dos tiendas sigue saliendo en el Excel de cada una: decisión del dueño). Pedido
  del dueño: escoger tienda y mes y mandárselo al equipo (agosto de El Edén a Sebastián y Gladys)
  con qué se les paga, si ya está listo y por qué. Cuarta opción del botón Excel; detalle en
  `docs/PROYECTO.md` (Comisiones). No cambió ninguna regla ni cifra. Revisado con una copia de
  producción del 2026-11-05: El Edén ago da Gladys $301.019, Sebastián $257.709 (26 días: Manuela
  lo cubrió 18–22), Manuela $11.033 (ya se le pagaron $32.277); igual que Listas. Por defecto mío
  (**falta que el dueño confirme**): cada hoja de persona trae sus anticipos y abonos, y el
  archivo es uno solo para todo el equipo (cada uno ve lo de los compañeros, como en la tienda).
- **Cada uno ve lo del equipo que todavía no cuenta** (usuario, 2026-12-26, **subido a `develop`**
  ese día, no a `main`, sin migración). Caso: la #4440 de Gladys (El Edén, faltaban $60.000 para la mitad) no le salía a
  Sebastián y a Gladys le salía en $0: "¿cómo voy a sumar a mano si no me aparece lo que en un
  futuro va a contar?". En Listas y Resumen, bloque "Del equipo · todavía no cuentan" (también lo
  compartido con la tienda), "+$" en cada orden y cuánto sube si entran todas. Solo informa: no
  cambia ninguna cifra ni regla. Detalle en `docs/PROYECTO.md` §6.10. Por defecto mío (**falta
  confirmar**): solo en la pantalla (los Excel y el comprobante no cambiaron); en una trimestral van
  sin cifra. Trampa al revisar capturas: en un pool los compañeros tienen los mismos totales; la
  tarjeta se reconoce por sus órdenes.
- **Bonificaciones sin desbordes, en celular y PC** (usuario, 2027-01-02: "en celular se sigue desbordando… las listas se hacen más largas
  por los nombres largos de los clientes… ya he tenido bastantes fallos", **subido a `develop`** ese día, no a `main`, sin migración, solo front). Revisado todo el módulo
  (Listas, Pendientes, Pagadas, Resumen, Metas, Anticipos, Historial, Excel, hojas, Reglas, Ayuda) con nombres larguísimos de 320 a 1920 px.
  No cambió ninguna cifra ni regla. **Una orden en Bonificaciones se pinta con `FilaOrden`** (`docs/PROYECTO.md` §6.10), no con otra copia.
  Por defecto mío (**falta confirmar**): el nombre del cliente va máximo en dos renglones (completo al abrir la orden); el trimestre va un mes por
  renglón en vez de tabla; en Reglas, un valor en palabras va debajo del nombre. **Trampas:** en una fila con plata, el texto lleva `min-w-0`
  y la cifra `shrink-0`; para que una palabra larga baje se usa `break-words` en la raíz, **nunca** `overflow-wrap: anywhere` (deja columnas de
  una letra) ni `min-content` en una grilla (desborda). Al probar con Chrome sin ventana, una pestaña de fondo no corre animaciones: la pantalla sale
  lavada y la barra de abajo encima de las hojas; ponerla al frente (`Page.bringToFront`) antes de creer que es una falla.
- **En Listas, a cada uno le salen las órdenes de TODA la tienda y suman lo que gana** (usuario, 2026-12-30: "me canso de
  decirte… si yo lo sumo me tiene que dar", **subido a `develop`** ese día, no a `main`, sin migración). Somos dos, ganamos lo mismo, y cada uno veía solo
  las suyas con su parte entera repartida entre ellas; el bloque "Del equipo" de 2026-12-02 nunca salía porque restaba esos
  montos ya inflados y le daba cero. Cada orden dice "Suya", "De Gladys" o "Suya y de Gladys". No cambia ninguna cifra que se
  paga (comparado antes y después). Detalle en `docs/PROYECTO.md` §6.10. **Regla: nunca mostrar el `monto_comision` de un
  renglón del pool como lo que da esa orden**; para eso está `cuentas_tienda`. Por defecto mío (**falta confirmar**): lo que
  da cada orden es a prorrata de su valor (la meta es de la tienda, no de una orden); restauraciones y lo individual van
  aparte, debajo; solo en Listas: Resumen, Excel y comprobante siguen con las de cada uno.
- **Listas explica cada pago y por qué una tienda no comisiona** (2026-11-04, **sin subir**,
  sin migración). Pedido del dueño con el caso de Génesis (Unicentro, agosto $58.991 "por estar
  unos pocos días"; trimestral): que Listas, no solo el Excel, diga de dónde sale lo que se
  paga y, "aunque no comisione nada", por qué. Detalle en `docs/PROYECTO.md` (Comisiones). No
  cambió ninguna cifra. Los textos del Excel de Listas y de la pantalla salen del mismo archivo
  (`utils/explicarListas.js`): cambiar uno cambia los dos.
  **Datos para darles (revisado en producción, solo lectura, 2026-11-04; pago del 20 oct =
  septiembre + agosto atrasado, 13 personas, $14.154.505):** Génesis (id 14) estuvo en el equipo
  de Circunvalar en julio (8 órdenes, $34,1 M, con su mitad de #1224) y del 1 al 26 de agosto
  (4 órdenes, $22,4 M); traslado a Unicentro del 27 al 31 ago ("Se pasó a Unicentro al cerrar
  Circunvalar"); en septiembre ya en el equipo de Unicentro. Circunvalar cerró el 27/08/2026 y
  su Q3 no tuvo pool (le faltaron $23.462.380 de ventas que cuentan; deja deuda de $1.115.900):
  lo de ella allá da $0. Unicentro Q3: pool $1.403.125 por días, 127 en total (Juan Esteban 92,
  Génesis 5 + 30). Génesis: ago $55.241 + R-1100 $3.750 = $58.991; sep $331.447 + $93.500 =
  $424.947; total $483.938. Juan Esteban $1.113.687. Norte y El Edén agosto **siguen sin pagar**
  (atrasados desde el 20 sep). Reemplazos que explican días: Paola cubrió a Martha 1–4 ago (Norte),
  Manuela cubrió a Sebastián 18–22 ago (El Edén; de ahí ya se le pagaron $32.277) y a Paola todo
  septiembre (Norte). Jessica Rincón sale con $241.596 en Independientes (sep): verificar con el
  dueño si es lo que se le debe aparte. Para repetir la revisión: copiar producción a un SQLite
  (esquema con `scripts/perf/migrar.php`, quitar NOT NULL/CHECK) y llamar
  `loQueHayPorPagar(null, true)`; `resumenDelMes` escribe, así que nunca contra producción.
  **Regla (dueño, 2026-11-04): Listas y su Excel siempre dicen el porqué, sin que lo pidan.**
  Todo lo que cambia lo que alguien cobra (días, traslados, cierre, trimestre, meta, 50 %, tarjeta,
  compartida, fuera del pool, individual) tiene su línea en `utils/explicarListas.js`. Al tocar
  una regla de comisión, agregar ahí su explicación; `ExplicarListasCubreTodoTest` vigila las
  formas de pago. Visto con producción: Paola (Norte ago) muestra las 6 órdenes de Jessica y
  Margarita sacadas del pool con su motivo; R-1133 de Alba Lucía sigue pendiente (pagó $1 M de $6 M).
- **PDF como comprobante y anexo** (2026-10-28, **subido a `main`** ese día, sin migración,
  rama `claude/exciting-wescoff-65acf7`). Nueva orden, Editar orden, Registrar pago y Despacho
  (comprobante y anexo de la entrega; `DespachoController::subirCloudinary` también sube PDF
  como raw). Pedido del usuario: comprobantes de pago y anexo en
  papel también en PDF. `POST /upload/foto` acepta PDF solo en `UploadController::CARPETAS_CON_PDF`
  (facturas, comprobantes, anexos, borradores) y lo sube a Cloudinary como **raw** con `.pdf` en
  el nombre (subido como imagen, Cloudinary no deja verlo en cuentas sin esa opción: 401). La
  app reconoce el PDF por el enlace (`esUrlDePdf` en `utils/cloudinary.js`; `cloudinaryOpt` no
  le mete transformaciones) y lo muestra con `components/common/TarjetaPdf.vue` (abre en otra
  pestaña, no en el visor). `urlToBase64` devuelve null con un PDF (DomPDF no lo pinta). Para
  aceptar PDF en otra pantalla: agregar su carpeta a la lista y usar `esPdf`/`nombreParaSubir`
  (`utils/comprimirImagen.js`). No se probó una subida real a Cloudinary antes de subir (no hay
  credenciales aquí): si un PDF no abre, revisar primero la respuesta de `raw/upload`.
- **Ayuda de Comisiones** (2026-10-15, pedido del dueño: "todo, absolutamente todo, bien
  explicado"): `/comisiones/ayuda`, sin migración. Cada regla se verificó contra el
  código (`enriquecer`, `libroDelPool`, `cobraIndividual`, `ComisionIndependientes`), no
  contra `explicacion_modulo_comisiones.txt`, que quedó viejo en partes (dice que el pool
  se parte "en partes iguales" y se prorratea por las ventas de cada uno; hoy es por días
  y a nivel tienda con el 50 % pagado). Si cambia una regla, cambiar la ayuda.
- **Gestión → Documentos** (2026-10-15, **sin subir**, trae **migración**
  `2026_10_22_000001_crear_plantillas_documento`, solo crea tabla). Pedido del dueño:
  que Gestión sea un lugar administrativo con cosas editables; empezó por el texto del
  anexo de garantías y la orden de entrega del conductor. Decisiones: cada guardado es
  una **versión nueva** (nunca se pisa: hay anexos firmados con cada texto) y cada anexo
  se lee, firma e imprime con **su** versión; en la orden de entrega solo se edita la
  redacción, los datos salen de la orden. Detalle en `docs/PROYECTO.md` §6.19. Trampa: los
  plazos de `Garantia::MESES` no salen del texto del anexo (si el dueño cambia un plazo
  en el texto, hay que cambiarlo también ahí; está en la lista de candidatos). Trampa de
  pruebas: `AnexoGarantiaController::pdf` hace `set_time_limit(120)` y en la suite
  completa (un proceso) mataba las pruebas siguientes: después de pedir ese PDF en una
  prueba, `set_time_limit(0)`. Trampa Blade: `@php(...)` en línea antes de un bloque
  `@php … @endphp` rompe el bloque ("Undefined variable"): usar bloque.
  El mismo día el dueño escogió los 5 recomendados y quedaron hechos (mismo worktree,
  **sin subir**, sin migración nueva): datos de la empresa (quita los "SODEGE" que veía
  el cliente), plazos de garantía (`Garantia::meses()`), condiciones y días de la
  cotización, acta de satisfacción (por fecha de entrega) y mensajes de WhatsApp. Detalle
  en `docs/PROYECTO.md` §6.19. Pendientes de la lista (no pedidos aún): leyenda de firma de
  la orden, correos completos, textos de la página pública de firma, días del enlace (7).
  Trampa de entorno: la herramienta Bash de este equipo se come las barras invertidas
  (`\App\...` queda `AppSupport...`) en sed/perl/heredocs; para código con `\` usar Edit
  o Write.
- **Surtir desde la Reserva: la variante es opcional** (usuario, 2026-12-04, **subido a `main`** el 2026-12-05 junto con lo de abajo,
  rama `claude/reserva-module-errors-8ddcda`): "en inventario no es obligado que haya una variante asignada".
  Los dos selectores de Surtir (tela/medida y variantes personalizadas) tienen la fila "Sin escoger
  variante"; sin variantes con stock se agrega directo. Al aceptar, lo que sale de la fábrica sin variante
  baja el total y `StockVariantes::cuadrar` recorta lo marcado. De paso: la salida de la Reserva ya no se
  lleva lo apartado por surtidos/órdenes, aceptar/rechazar un surtido con doble toque ya no cuenta dos
  veces (fila bloqueada) y `stockLote` no pisa el total con la suma de variantes. Tests al final de
  `SurtidoFabricaReservaTest`. Mismo día, el usuario pidió arreglar lo que quedaba ("sí, arréglalos"),
  trae **migración** `2026_12_08_000001_cancelar_surtidos_y_apartar_variantes` (solo agrega: estado
  `cancelado` en los enum de `surtidos` y `surtido_tiendas`, `surtidos.cancelado_at/cancelado_por_id/
  motivo_cancelacion`, `surtido_items.variante_apartada`):
  - **Cancelar surtido** (`POST /inventario/surtidos/{id}/cancelar`, quien tiene Surtir, motivo
    obligatorio): cancela solo las tiendas pendientes, suelta lo apartado y avisa al validador
    (`surtido_cancelado`, grupo Traslados). Lo aceptado o rechazado no se toca.
  - **Programado:** no sale en pendientes ni se acepta/rechaza antes de su fecha.
  - **La tela/medida/variante se aparta al crear** el surtido desde la fábrica (y se suelta al aceptar,
    rechazar o cancelar). Los surtidos de antes tienen `variante_apartada` en falso: no se les suelta nada.
  - **Quien tiene `acceso_reserva` maneja la Reserva** (antes "solo lectura" si no era supervisor) y
    mueve las variantes de la fábrica. Regla única `App\Support\QuienMueveStock` (supervisor en todas;
    Reserva en la fábrica; vendedor en su tienda) en los endpoints de stock por variante; de paso
    `variante-configs/entrada` y `variante-combinaciones/entrada` ya revisan quién (antes nada).
  Por defecto mío (**falta confirmar**): cancela cualquiera con Surtir, no solo quien lo creó.
- **Eliminar una variante pregunta y deja reemplazarla** (usuario, 2026-12-07, **subido a `main`** ese día, sin
  migración, rama `claude/variant-deletion-confirmation-c3847c`). En Configuración de variantes la
  papelera de una opción o un tipo borraba de una. Ahora, como "Archivar material" de Costos: dice en
  qué productos está y pide "estoy seguro"; una opción se puede reemplazar por otra del mismo tipo.
  Detalle en `docs/PROYECTO.md` §6.5. Por defecto mío (**falta confirmar**): reemplazo en todos los
  productos de una vez (no escogiendo cuáles, como sí deja Costos); un producto que ya tiene la
  opción nueva no se junta (dos versiones con stock): se queda con las dos y se avisa; el tipo no
  tiene reemplazo. Visto en el navegador con servidor falso (390 px, claro y oscuro) el 2026-12-07.
  Trampa: `useToast` no tiene `warning` (solo success/error/info); llamarlo revienta y cae al `catch`.
  **Segunda vuelta (mismo día, subida a `main` el 2026-12-09, sin migración):** el usuario buscaba el reemplazo en
  "Eliminar esta variante" de la tarjeta (tela/color del producto), no en Configuración de variantes.
  Ahí ahora se reemplaza por otra variante del mismo producto: el stock se junta y lo vivo pasa
  (ver §6.5). Por defecto mío (**falta confirmar**): solo supervisor; lo entregado y las órdenes
  cerradas siguen con la vieja. Esa hoja no se vio en el navegador.
  **Tercera vuelta (2026-12-09, subida a `main` ese día, sin migración):** el usuario borra desde Configuración de
  variantes y pedía "reemplazarlo o dejarlo vacío" también al eliminar un **tipo**. Ahora el tipo se
  reemplaza por otro tipo (ver §6.5). Por defecto mío (**falta confirmar**): las opciones con el mismo
  nombre se juntan; un producto que ya tiene esa opción en el tipo nuevo se queda como estaba. Visto
  en el navegador con servidor falso (390 px, claro y oscuro) el 2026-12-09. Si una opción no deja
  reemplazar, es porque su tipo no tiene otra opción (la hoja dice "Créala primero").
  **Cuarta vuelta (2026-12-09, subida a `main` ese día, sin migración):** las medidas cambian el precio y no igual
  en cada producto; al reemplazar por algo que cambia el precio, la hoja pide el precio de cada
  producto o lo deja **pendiente**. Decisión del usuario: pendiente = se vende al **precio general del
  producto** (precio_adicional 0, sin columna nueva; no se distingue de "sin precio a propósito").
  Por defecto mío (**falta confirmar**): las casillas arrancan vacías (pendientes) y "Usar los de
  antes" las llena con el precio viejo. Visto en el navegador con servidor falso (390 px, claro y
  oscuro) el 2026-12-09; el caso de reemplazar un tipo solo tiene prueba de servidor.
  **Quinta vuelta (2026-12-09, subida a `main` ese día, sin migración):** la papelera del tipo en **Gestionar** (quitar
  el tipo de UN producto) era el `confirm()` del navegador y borraba stock por medida, promociones y
  enlace de recetas sin avisar. Ahora tiene su hoja: qué tiene, reemplazarlo por otro tipo solo en ese
  producto (con precios si cambian) o quitarlo (ver §6.5). Por defecto mío (**falta confirmar**): si el
  otro tipo no tiene la opción, se le crea; quitar sin reemplazar no se deja con órdenes por entregar.
  Visto en el navegador con servidor falso (390 px, claro y oscuro) el 2026-12-09.
- **Prefabricados en la Reserva** (usuario, 2026-12-11, fase 1 hecha, **subida a `main`** ese día (2a197997), trae **migración**
  `2026_12_11_000001_crear_prefabricados`, solo crea 3 tablas y agrega `produccion.prefabricado_id`).
  Esqueletos y piezas a medio hacer de la fábrica: "no se vería para vender, solo cuántos y cuáles hay
  para mandarlos a producción". Decisiones del usuario: **aparte de `productos`** (Elena y el catálogo no
  los ven), una pieza **sirve para varios productos**, **la medida importa pero es opcional**, la ven y
  mueven **quienes ven Reserva o Producción**. Detalle en `docs/PROYECTO.md` §6.6. Por defecto mío (**falta
  confirmar**): con unidades no se archiva; la salida y el conteo piden motivo; al entrar desde el taller se
  suelta la tela apartada.
  **Fase 2 hecha el mismo día, sin subir, sin migración** (usuario: "es mejor preguntar"): al arrancar una
  pieza o en Producir sale "¿Usar un prefabricado?"; los pasos que ya trae se quitan de la lista y la persona
  los cambia ("puede que ya esté lijado"). Por defecto mío (**falta confirmar**): una pieza usa un solo
  prefabricado; si se cancela o se borra, el prefabricado vuelve entero (si se dañó, se saca con una salida);
  no se ofrece en restauraciones ni en piezas ya empezadas; los de otra medida salen con aviso, no se esconden.
  **Subida a `main`** (3a97c4bd). Mismo día (usuario: "son productos que ya están en el inventario… es mejor
  elegir y recargar stock"): "Agregar stock" escoge el producto del inventario y suma unidades; a mano solo
  lo que no está en el inventario; "A producción" en cada tarjeta abre Producir con todo escogido (sin migración,
  solo front). Por defecto mío (**falta confirmar**): "A producción" lo ven el supervisor y quien maneja
  Producción (no quien solo tiene Reserva), y arranca con 1 unidad.
  **Tercera vuelta (mismo día, el usuario: "no me entendiste nada")**: la pestaña es un INVENTARIO con los
  mismos productos de Inventario/Reserva; salen todos y el stock prefabricado se pone en la tarjeta de cada uno
  (Agregar / Quitar / Contar, por medida opcional y "hasta qué paso llega" opcional), y de ahí "Mandar a
  producción". Ya no se crean prefabricados sueltos en pantalla (las filas por medida las crea el sistema).
  Sin migración. **Trampa:** no volver a pensarlo como piezas con nombre propio: es el stock prefabricado de
  cada producto.
  **"Pasar a terminados"** (usuario, 2026-12-12, sin migración): atajo en la tarjeta por si se les pasó
  mandarlo a producción; sale de Prefabricados y entra a Terminados de la Reserva. Por defecto mío (**falta
  confirmar**): lo hace supervisor o quien tiene Reserva (no quien solo tiene Producción); entra al stock del
  producto sin repartir por medida/tela (se reparte en la Reserva).
  **Los que no están en el inventario** (usuario, 2026-12-12, trae **migración** `2026_12_12_000001_productos_por_completar`,
  solo agrega `productos.por_completar`): "Nuevo" en Prefabricados crea uno suelto (sin producto; un modelo viejo
  que no está en el catálogo). Al pasar a Terminados o al mandarlo a producción el sistema crea el producto con
  ese nombre, foto, medida y notas, **apagado** (`activo = 0`: Elena y el catálogo solo leen activos, no lo
  ofrecen a $0) y `por_completar = 1`; sale en Terminados de la Reserva y en Prefabricados con "Completar
  producto" (lo de Agregar producto de Inventario + tiendas; precio ≥ $1), que lo prende. Aviso
  `producto_por_completar` a los supervisores (grupo Producción). Por defecto mío (**falta confirmar**): completa
  el supervisor o quien tiene `edita_catalogo`; el resumen de la Reserva (unidades/plata) no cuenta los por
  completar hasta que se completan; Inventario no los muestra mientras estén apagados.
  **Automatizar Prefabricados** (usuario, 2026-12-14: "lo que se puede mejorar para ayudar y automatizar", **sin
  subir**, trae **migración** `2026_12_14_000001_para_prefabricado_en_produccion`, solo agrega
  `produccion.para_prefabricado_id`). Hecho:
  - del taller entra sola a la fila del producto y su medida, con el paso al que llegó;
  - mínimo por medida, aviso al bajar de él y botón **Reponer**;
  - la fecha sugerida de Nueva orden descuenta los pasos ya hechos;
  - los prefabricados salen en "Qué fabricar" y en Carga de trabajo;
  - filtro "Sin movimiento en 90 días".

  El usuario dijo que **no**: poner plata a los prefabricados y apartar un esqueleto por orden. Detalle en
  `docs/PROYECTO.md` §6.6.

  Por defecto mío (**falta confirmar**):
  - el aviso va a los supervisores y a quien tiene `gestiona_produccion`;
  - con pasos ya hechos, los días de la plantilla se reparten en proporción a los pasos;
  - un prefabricado solo adelanta la fecha si hay unidades para toda la cantidad del renglón;
  - Reponer no ofrece "¿Usar un prefabricado?".

  **Orden de la lista** (usuario, 2026-12-22, **sin subir**, sin migración): de más a menos prefabricados en cada categoría y en
  Todos, como la Reserva. El servidor ya ordenaba los productos así (ahora con desempate por id); lo que se veía mal eran los
  sueltos (sin producto) en un bloque aparte arriba aunque tuvieran 0. Ahora van en la misma lista, cada uno en su lugar por
  unidades (`elementos` en `PrefabricadosPanel.vue`). Test en `PrefabricadosTest`.
  Trampa: `produccion.prefabricado_id` = a qué fila ENTRÓ (la pantalla lo usa para "En prefabricados");
  `para_prefabricado_id` = a cuál VA. No juntarlos.
  **"Nuevo" crea el producto, sin precio ni tiendas, y se edita después** (usuario, 2026-12-21, **sin subir**, sin
  migración: "al crearlo no me aparece para poner la categoría" y luego "son cosas que aún no están listas… el precio no
  lo veo necesario y la tienda tampoco porque está en la fábrica"; "que se pueda cambiar después como Gestionar"). "Nuevo"
  pide nombre, categoría, foto (cámara o galería), medidas, material, descripción, personalizable y tapizado, más medida,
  paso y cuántos hay; `POST /prefabricados/producto-nuevo` crea el producto **siempre apagado y por completar** (solo en la
  fábrica) con su stock prefabricado. El aviso `producto_por_completar` sale al **pasar a Terminados** (o al entrar del
  taller a la Reserva), no al crearlo. Botón **Editar** en cada tarjeta (`PATCH /prefabricados/productos/{id}/datos`):
  nombre, categoría, foto y lo demás, sin precio; también renombra las filas de prefabricados. Por defecto mío (**falta
  confirmar**): uno por completar lo edita quien ve Prefabricados; uno ya a la venta, solo supervisor o `edita_catalogo`
  (cambia lo que dice Elena). **Eliminar** en la misma hoja (`DELETE /prefabricados/productos/{id}`), solo lo por completar:
  si nunca se usó (órdenes, taller, movimientos, surtidos, traslados, stock) se borra con sus prefabricados; si ya se usó,
  se archiva como en Inventario. Uno a la venta se elimina desde Inventario. Por defecto mío (**falta confirmar**): lo
  elimina quien ve Prefabricados. **Los sueltos de antes** (sin producto) también tienen Editar (usuario, mismo día: "no me
  aparece el de gestionar"): al guardar se les crea su producto por completar con esos datos (`POST /prefabricados/{id}/editar`,
  sin aviso) y pasan a ser una tarjeta normal; Eliminar (`DELETE /prefabricados/{id}`) los borra o, si el taller ya los
  usó, los archiva.
  **Categorías de pasos del taller** (usuario, 2026-12-21, **sin subir**, sin migración: "cada paso lo selecciono y lo
  pongo en producción o en restauración, pueden ir a las dos"; "prefabricados no es otra categoría: se selecciona alguna
  categoría o los pasos uno por uno"). Producción → Procesos: pestaña Categorías (nombre libre, sus pasos, si es de muebles
  nuevos o restauraciones), cada paso con sus categorías y filtro en la pestaña Procesos, y pestaña Prefabricados (solo
  super admin) con categorías completas y/o pasos sueltos. `configuracion.grupos_procesos` y `pasos_prefabricados`.
  Detalle en `docs/PROYECTO.md` §6.8. Por defecto mío (**falta confirmar**, el usuario no contestó): una categoría
  escogida en Prefabricados la sigue (paso nuevo en ella también sale); las categorías las arma el supervisor; si nadie
  es super admin, Prefabricados lo ajusta un supervisor; el servidor solo filtra lo que se ofrece.
- **Reserva de Fábrica con la vista de Inventario** (2026-10-16, commit 42b4b69 subido a su
  rama, **no a `main`**, rama
  `claude/reserva-vista-inventario-209f05`, sin migración). Pedido del usuario: que la
  Reserva acomode por stock de más a menos y colapse las variantes como Inventario. Antes
  "Todas" iba por nombre (los de 0 revueltos). El orden/filtro salió de
  `InventarioController` a `App\Support\OrdenExistencias` (los dos lo usan; cambiar uno
  cambia el otro). Tests en `ReservaOrdenStockTest`.
- **Apagar las puntuaciones del taller** (2026-10-16, **subido a `main`** ese día, rama
  `claude/sharp-mcclintock-2308ce`, sin migración). Pedido del dueño: "que se pueda apagar
  lo de las puntuaciones de los trabajadores cuando de producción pasan de un paso a otro",
  desde Gestión. Se interpretó como el formulario de "Terminar paso": tiempo, estrellas y
  opinión de cada trabajador (lo que arma la "puntuación" en Usuarios y el orden de quién
  conviene poner). Apagado se sigue pidiendo **quién lo hizo**. **Desde el 2026-11-27 quién
  lo hizo es opcional** (ver "Hoja de trabajo del taller" abajo). Nueva
  pestaña Gestión → Ajustes (`Support/AjustesSistema`), pensada para más interruptores.
  Verificado que no toca plata: Nómina no lee `paso_trabajadores`. Tests en
  `AjustesCalificarTallerTest`.
- **Visor único de fotos con Descargar y Compartir** (2026-10-17, **subido a `main`** ese día, rama
  `claude/image-download-share-buttons-481f08`, sin migración, solo front). Queja del
  usuario: las fotos se bajaban "en un formato raro" (es el WebP/AVIF que entrega
  Cloudinary por el `f_auto` de `cloudinaryOpt`). Ahora toda foto en grande va por
  `useVisorFoto().abrirFoto(...)` (`components/common/VisorFoto.vue`, montado en App.vue):
  descarga el original en **JPG** (`f_jpg`, o se convierte en el navegador) con nombre
  legible y comparte el archivo con la hoja del celular (`utils/fotos.js`). App.vue además
  intercepta los `<a href="…foto" target="_blank">` (PDF no); `data-sin-visor` lo evita.
  Se quitaron los visores propios de Inventario, Nueva orden, Reserva, Telas, Despacho,
  Orden, Consultas, Costos, soportes de cambios, chat de IA, catálogo público y firma del
  anexo. **Para una foto nueva en grande, usar el visor; no hacer otro lightbox.**
  **Desde el 2026-12-05 (usuario: "abrir las fotos en todo lado", sin subir, solo front):** toda
  `<img>` suelta abre el visor sola (`utils/fotoTocable.js` + `abrirImagenSuelta` en App.vue, lupa
  en `main.css`). No abre si está dentro de algo que ya hace otra cosa (botón, enlace, label,
  `cursor-pointer`), si es de la propia app (logo) o mide < 28 px. `data-sin-visor` la excluye;
  `data-galeria` junta fotos lejanas. Una foto nueva no necesita nada. Informe del análisis del
  sistema de ese día (bugs, velocidad medida): lo que quedó está en `docs/PLAN.md`.
- **Retomar la firma remota en Nueva orden** (2026-10-19, **sin subir**, rama
  `claude/nueva-orden-data-persistence-d8771d`, sin migración). Queja: si la página se
  recargaba o el vendedor salía, Nueva orden volvía a ofrecer "Enviar al cliente" en vez de
  "Esperando firma"; reenviar anulaba el enlace que el cliente ya tenía. La espera vivía
  solo en la pantalla/respaldo del teléfono. Ahora `GET /anexos/en-curso?cliente_id=`
  (remoto, de ese vendedor, sin orden, pendiente vigente o firmado ≤ 3 días) y la pantalla
  lo retoma al escoger el cliente; al recuperar el respaldo pregunta el estado ya; el aviso
  "el cliente firmó" sin orden abre Nueva orden.
- **Crear la orden al firmar a distancia** (2026-10-28, **subido a `main`** ese día, rama
  `claude/order-signature-creation-flow-6841e1`, trae **migración**
  `2026_11_04_000001_crear_orden_al_firmar`, solo agrega columnas a `anexos_garantia`).
  Pedido del usuario: que el cliente vea toda la orden y la marque como revisada antes de
  firmar; que el vendedor escoja antes de mandar el enlace si la orden se crea sola al firmar
  o si espera y la crea él; y que "no se expire tan rápido". Hecho: la orden completa viaja
  en el anexo (`Services/OrdenDelAnexo`, una sola puerta: `OrdenController::store` a nombre
  del vendedor), enlace de 30 días (antes 7) y firmado retomable 30 días (antes 3), lista
  "Pedidos enviados a firmar" en Nueva orden. Detalle en `docs/PROYECTO.md` §6.16.
  Decisiones que tomé por defecto (**falta que el dueño confirme**): la opción viene en
  "crear sola"; mandar el enlace ahora exige la orden completa (antes se podía mandar sin
  anticipo/comprobante y llenarlo después); con precio por consultar no se crea sola. Trampa:
  la cola (`queue:work`) tiene que estar viva para que se cree sola; si no, la firma queda y
  el vendedor la crea desde la lista.
- **Nueva orden a medio hacer se sigue en otro aparato** (2026-10-22, **subido a `main`** ese día, rama
  `claude/cross-device-order-sync-2ede47`, trae **migración**
  `2026_10_29_000001_crear_borradores_en_curso`, solo crea tabla). Queja del usuario: se
  recargaba en el celular, en el computador "me da la opción de seguir pero no se guarda bien".
  Causa: el respaldo vivía solo en el IndexedDB de cada aparato; el otro ofrecía **su** copia
  vieja, al seguir un borrador del servidor la copia vieja pisaba lo nuevo, y al crear la orden
  en uno el otro la seguía ofreciendo (se podía crear dos veces). Ahora `useBorradorLocal` con
  `nube: true` guarda también en la cuenta (`BorradorEnCursoController`, una fila por persona
  y clave, `revision` para no pisar: 409 = otro aparato siguió o terminó → aviso "¿con cuál
  sigues?"). Fotos a Cloudinary carpeta `borradores` (quedan ahí; no se limpian). Al crear la
  orden o "Empezar de cero" se borra en todos lados. Consecuencia: **una sola orden a medio
  hacer por persona** entre todos sus aparatos (antes una por aparato). Tests en `BorradorEnCursoTest`.
- **Anexo: "yo ya marqué todo"** (2026-10-22, subido a `main` ese día, solo front). La última
  sección se abre sola al marcar la penúltima; el cliente la leía y bajaba a firmar sin tocar
  "Leí esta sección", y la firma apagada no decía nada. Ahora `AnexoFirma` lleva a lo primero
  que falta (producto, sección, pregunta, datos) al tocar la firma o el botón, lo nombra y lo
  marca en ámbar. No cambió qué se exige para firmar.
- **Apagar notificaciones por persona** (2026-10-22, **subido a `main`** ese día, trae **migración**
  `2026_10_30_000001_notificaciones_apagadas_en_usuarios`, solo agrega columna JSON). Pedido
  del dueño: "hay supervisores que no necesitan las de cambios de dinero, ni productos
  atrasados ni las de próximos de entrega pero sí las de nuevas ventas, chats". Se apaga por
  **grupo** (22 grupos que juntan los ~60 tipos) en Trabajadores → ficha → Notificaciones.
  Catálogo en `App\Support\TiposNotificacion`; el filtro está en `NotificacionService::crear`
  (lo apagado no se guarda ni sale al celular; lo que ya tiene no se borra). **Un tipo de aviso
  nuevo hay que meterlo en un grupo** (`NotificacionesApagablesTest` falla si no). Los dos
  interruptores viejos (`notif_asignar_fecha`, `notif_stock`) quedaron como grupos del panel
  pero siguen en su columna y se revisan donde se manda el aviso; se quitaron del formulario
  Editar. Decisión que tomé por defecto (**falta que el dueño confirme**): todo se puede apagar,
  también lo que pide una acción (solicitudes, consultas de precio, traslados, rutas); la
  pantalla advierte en ámbar. Lo cambia solo un supervisor.
- **Botón Copiar en la tarjeta de Inventario** (2026-11-03, **sin subir**, sin migración, solo
  front). Pedido del dueño: un atajo para cuando un cliente pregunta por un producto. Copia
  un texto listo para WhatsApp (`utils/textoProducto.js`): nombre, precio ("desde" si las
  versiones valen distinto), juego/pieza suelta, medidas, material, descripción (lo mismo que
  ya muestra el catálogo público), cada opción con su precio, tallas, telas **con stock** y la
  promoción tachada con "hasta el …". Nada de costos ni cantidades. **Confirmado por el
  dueño (2026-11-03):** la promoción es la de la **tienda que se está mirando** (la misma de
  la pastilla 🏷️) y en "Todas las tiendas" no se copia ninguna. Por defecto mío: el nombre de
  la promoción no se copia (es interno). La promoción se busca con `promoParaItem`
  (la misma regla de Nueva orden). Con dos tipos de opción (medida + baúl) cada opción sale
  con su precio por separado, no combinadas.
- **#4423 (Lina María Otálvaro, El Edén) pasa al 31 de octubre** (2026-11-03, **subido a
  `main`** ese día, rama `claude/creation-date-october-fix-715b48`, trae **migración** de datos
  `2026_11_07_000001_orden_4423_es_de_octubre`). Se les olvidó subirla y se subió en noviembre.
  Cambia `created_at` a mediodía en Bogotá, deja el número y los pagos, queda en el historial y
  mueve su comisión a octubre. Busca la orden por número, cliente y fecha de noviembre; si no la
  encuentra así, no hace nada. **Trampa:** `sincronizarValorOrden` NO mueve el mes de la comisión
  de una venta normal (`crearParaOrden` es `firstOrCreate`; solo las restauraciones se rehacen):
  al cambiar la fecha de una venta, actualizar `mes_venta`/`fecha_venta`/`fecha_disponible` en su
  sitio. No borrarlas para recrearlas: `comision_anticipos.comision_id` borra en cascada.
- **Aviso de entrega próxima solo el día antes** (2026-11-03, **subido a `main`** ese día, sin migración).
  Pedido del dueño: "solo notifique cuando la entrega sea en 1 día… en 3 días o en 2 no las
  veo tan necesarias; que se pueda personalizar". Los avisos `por_vencer` ("Entrega próxima")
  salían a 3, 2 y 1 día fijos de cada pieza `en_proceso` (`AlertarRetrasoProduccion`, 7:00 a. m.).
  Ahora los días se escogen en **Gestión → Ajustes** (casillas 1/2/3, clave
  `avisar_entrega_dias_antes` en `configuracion`, `AjustesSistema::diasAvisoEntrega`); de
  fábrica, solo 1. Es **para todo el sistema** (supervisores y vendedor de la orden); por
  persona ya se apaga el grupo "Próximos a entregar" en Trabajadores. "Entrega hoy" no cambia.
  Tests en `AvisoEntregaProximaTest`.
- **Declaración de diseños y medidas especiales** (2026-10-21, **subido a `main`** ese día, rama
  `claude/special-warranty-client-signature-ed7f21`, trae **migración**
  `2026_10_26_000001_declaracion_disenos_especiales`, solo agrega). Pedido del dueño: el papel
  "suministré las medidas… los exonero" que se firma en lo que no está en el catálogo, en el
  sistema, con ficha + bocetos, que el cliente lo vea y firme, PDF o imagen, editable en Gestión.
  Decisiones del dueño: **seguro en diseños especiales; en personalizados "que sea activable"**
  (Gestión → Ajustes, apagado). Decisiones que tomé por defecto (**falta que el dueño confirme**):
  una sola firma con el anexo pero dos documentos (igual que orden+anexo, 2026-10-09); se exige
  donde se exige el anexo, y en la tienda vale la foto del papel; el cliente no edita: "pide un
  cambio" y el asesor corrige y reenvía; los bocetos no entran a la huella (quedan congelados en
  el anexo). Al subirlo, las órdenes presenciales con diseño especial empiezan a pedir la
  declaración. Detalle en `docs/PROYECTO.md` §6.16. Trampa vista: la clase CSS `input` solo existe
  en el `<style>` de NuevaOrdenView; en la página pública del cliente las cajas salían sin borde
  (los componentes nuevos y AnexoFirma usan clases explícitas).
  `MisEstadisticasVendedorTest::test_se_compara_con_el_periodo_anterior` falla también en el repo
  principal (depende de la fecha): no es de este trabajo.
- **Vender la medida sin la tela** (2026-10-20, **sin subir**, rama
  `claude/orden-creation-422-error-1b173c`). Trae **migración**
  `2026_10_25_000001_tela_por_definir_en_orden_items` (solo agrega `orden_items.tela_por_definir`).
  Queja del usuario: Nueva orden daba 422 "Stock insuficiente para variante ID 36" con una
  cama de 1.40 que sí tenía stock por medida; el selector obligaba a escoger tela × medida y,
  sin combinaciones registradas, todo salía "Sin stock" ("muchas veces se sabe el tamaño de la
  cama pero no la tela"). Hecho y aprobado por el usuario: la medida se revisa aparte
  (`Support/StockMedida`), fila "1.40 · tela por definir" en el selector (`?para_venta=1`; sin
  el parámetro Inventario ve lo de siempre), botón "Definir tela" en la orden
  (`POST /ordenes/{id}/items/{itemId}/definir-tela`) y **no se despacha sin la tela**
  (`EntregaService::entregablesDe`). Mensajes de stock con nombre, medida y tienda (nada de IDs).
  Trampas: (1) las ventas **nunca apartaban ni descontaban la medida**; al entregar,
  `StockVariantes::cuadrar` recortaba la del montón más grande (se vendía la 1.60 y bajaba la
  1.40). Ahora la entrega baja la medida vendida. (2) Lo apartado de la medida **no lleva
  contador**: se cuenta de las órdenes abiertas (así las órdenes viejas cuentan bien); no
  agregarle un `increment` a `inventario_variante_configs.cantidad_reservada`. (3) Si ninguna
  medida del producto tiene stock anotado en esa tienda, no se frena por medida (manda el total).
  `completarBorrador` (camino viejo) sigue sin revisar stock, como antes. Tests en
  `VentaPorMedidaSinTelaTest`. **Se puede apagar** (dueño, 2026-11-06, **sin subir**, sin migración):
  Gestión → Ajustes → Ventas, clave `ventas_tela_por_definir` (de fábrica prendido). En Decasa la
  tela va en las notas y hay importados (sillas Nube: cuero/tela) sin tela que escoger; "no
  quitarlo, que otra empresa lo use". Apagado: la medida se vende sola, sin aviso ni botón, y lo
  ya marcado también se despacha (`OrdenItem::esperaTela()`; no tocar `tela_por_definir` directo
  para frenar el despacho). Falla aparte: `MisEstadisticasVendedorTest::test_se_compara_con_el_periodo_anterior`
  falla solo el día 20 de cada mes (sus dos fechas caen el mismo día); no es de este cambio.
- **Cambio de producto entregado, con reemplazo** (2026-10-21, **subido a `main`** ese día, rama
  `claude/order-detail-return-function-8db111`, trae **migración**
  `2026_10_27_000001_recogida_de_devoluciones`, solo agrega columnas). Pedido del usuario: un
  respaldo de la devolución del conductor para cuando el cliente ya recibió y "no le
  sirvió" (no es garantía), cambiándolo por catálogo (stock o fabricar) o diseño especial;
  si vale más, la venta sube. Se amplió `cambiarProducto` (`Services/CambioDeProducto`,
  `CambioProductoModal`); sin reemplazo hace lo mismo de antes. Decisiones que tomé por
  defecto (**falta que el dueño confirme**): solo supervisor (como antes: mueve plata);
  el precio del nuevo lo pone él (por defecto el de lista); si vale menos, queda **a
  favor** (no se reembolsa aquí). Mismo día, pedido del usuario: escoger qué pasa con
  lo devuelto (a qué tienda, a la fábrica/bodega o merma) y **programar la recogida**
  "como opción porque puede que sea de una": la orden cambia ya, el inventario espera a
  "Ya llegó" (Despacho → Por recoger). Recoger es manual, no parada de ruta (igual que
  en garantías). Detalle en
  `docs/PROYECTO.md` §6.9c. De paso: el modal "Definir tela" (6b92f09) estaba dentro del
  `<Transition>` del de daño y en desarrollo Detalle de la orden no compilaba (en
  producción sí); ahora cada uno tiene el suyo. Tests en `CambioProductoConReemplazoTest`.
- **Asistente de IA al día y con permisos** (2026-10-26, **subido a `main`** ese día, commits d17e0dc + 8e66a2a, rama
  `claude/update-system-ai-9bce19`, sin migración). Pedido del dueño: que la IA conozca los
  módulos nuevos, que analice mejor ("¿qué producto fabricar más?" mirando Reportes) y
  "siempre manteniendo una buena seguridad": **a un vendedor sin acceso a Comisiones no se
  le responde nada de comisiones** (antes le daba la suya con desglose y le explicaba el
  pool). Regla única en `Services/Asistente/PermisosAsistente` (herramientas que se le
  mandan al modelo + revisión al ejecutar + secciones del prompt). Fugas cerradas de paso:
  fichas técnicas a cualquiera, chat abierto en la API a conductores, órdenes de vendedor
  sin la regla de la tienda. Nuevas: `analisis_ventas` (mismos métodos de Stats/Reportes),
  `recomendar_fabricacion` (`QueFabricar`), `consultar_garantias`, `consultar_promociones`.
  Detalle en `docs/PROYECTO.md` §6.12. No se probó con el modelo real (no hay
  `OPENAI_API_KEY` aquí). Mismo día, pedido del usuario: `GET /stats/tendencia` aceptaba
  `vendedor_id` de cualquiera (un vendedor veía la tendencia de otro); ahora solo el
  supervisor escoge, el vendedor siempre ve lo suyo.
- **El asistente lleva a la pantalla y guía paso a paso** (usuario, 2026-12-03, **sin subir**, sin
  migración). A "necesito subir una venta" contestaba pasos genéricos; ahora llama `guiar_en_la_app`,
  explica los pasos reales de esa pantalla (`Services/Asistente/GuiaDeLaApp`) y la app pone "Ir a Nueva
  orden" + una guía abajo mientras la persona está ahí. Lista cerrada de claves, solo lo que `puedeAbrir`
  deja (servidor y app). Detalle en `docs/PROYECTO.md` §6.12. **No probado con el modelo real** (no hay
  `OPENAI_API_KEY` aquí): ver con el primer uso que gpt-4o sí llame la herramienta. Por defecto mío
  (**falta confirmar**): al tocar "Ir a…" el chat se cierra y queda la guía; Bonificaciones → Ayuda solo
  se ofrece con `acceso_comisiones`. Los pasos son texto escrito a mano: si una pantalla cambia, cambiarlos.
- **Carga de trabajo** (2026-10-28, **subida a `main`** ese día, commit ab1802e, sin migración, rama
  `claude/workload-dashboard-656524`). Pedido del dueño: "pendientes para todo para saber
  cuánto trabajo tenemos" (órdenes por entregar, cuántas tienen algo por fabricar /
  personalizado / diseño nuevo, piezas empezadas y sin arrancar, cuántas tiene cada paso y
  cuántas le esperan). Pantalla nueva `/carga-trabajo` (detalle en `docs/PROYECTO.md` §6.8b).
  Solo lee, no cambia reglas. Decisiones que tomé por defecto (**falta que el dueño
  confirme**): la ven supervisor y quien ve producción (no el vendedor); "atrasada" = la
  regla de la lista de Órdenes; "el más cargado" = más de 7 días de trabajo al ritmo de las
  últimas 4 semanas. De paso, Órdenes y Producción aceptan el filtro en la dirección y
  Órdenes tiene la opción "Devuelto" en el menú de estado. Tests en `CargaDeTrabajoTest`.
- **Renombrar y juntar categorías de inventario** (2026-10-29, **sin subir**, rama
  `claude/strange-shaw-a9d11b`, trae **migración** `2026_11_06_000001_crear_categorias_renombradas`,
  solo crea tabla; y cambio en el repo `Desktop/Agentes`: `core/contrato-bd.js`, ya sincronizado,
  **sin desplegar**). Queja del usuario: "si me equivoco no puedo editar los nombres de las
  categorías". Aprobado por el usuario tras explicarle los riesgos (links ya mandados y Elena).
  Solo supervisor; crear categorías sigue igual (vendedores también). Detalle en
  `docs/PROYECTO.md` §6.5. Orden de despliegue: backend (crea la tabla) y luego los agentes; si
  los agentes van antes, no pasa nada (la tabla es opcional). Trampa: en MySQL la comparación es
  sin tildes ni mayúsculas, así que "Sofa" y "sofa" ya eran una sola en la lista; en SQLite no.
- **Segunda foto para Elena + nombre de las hojas del catálogo** (2026-10-30, **subido a `main`** ese día con los dos bots,
  rama `claude/sharp-poincare-53acaf` + `Desktop/Agentes` (core, Agente-ws, Agente-ig), trae
  **migración** `2026_11_06_000002_nombre_de_hojas_del_catalogo`, solo agrega
  `catalogo_paginas.nombre`). Pedido del usuario: "2 imágenes en inventario para que la IA
  tenga 2 opciones o mandarle las 2 al cliente" y "ponerle nombre a las hojas del catálogo
  para saber qué hoja le está mandando". Lo que se encontró: `foto_url_2` ya existía e
  Instagram ya mandaba las dos, pero **WhatsApp nunca mandaba la segunda** (`db.js` la leía en
  el SELECT y no la pasaba al producto) y el reconocimiento de la foto del cliente (hash exacto
  y comparación con IA) solo miraba la primera. Ahora las dos se usan en los dos bots
  (`core/fotos-producto.js`: la segunda se indexa en `producto_imagen_hash` con la clave
  `<nombre> · foto 2`, sin cambiar la tabla). Hojas: el **nombre** es interno (Elena) y la
  **nota** la ve el cliente; no se reusó la nota por eso. `enviar_catalogo` acepta `hoja`
  (`core/catalogos.js` → `resolverHoja`: todas las palabras pedidas en el nombre; varias →
  pregunta) y manda la imagen de la hoja + `/c/<slug>?hoja=<id>`. Orden de despliegue:
  backend (migración) y después los bots (si no, el contrato opcional avisa que falta la
  columna; sin ella se manda el catálogo completo como antes). No se probó con el modelo real
  (`npm run eval` cuesta y no hay clave aquí). Comparar con dos fotos sube un poco los tokens de
  visión en los productos que tienen foto adicional.
- **Revisión del módulo de Costos + 4 arreglos** (2026-11-06, **subido a `main`** ese día con las
  tres vueltas siguientes en el commit 109029a, que trae las migraciones `2026_11_09_000001` y
  `000002`; rama `claude/analisis-modulo-costos-aa07c1`; pedido del usuario). (1) Responder/ajustar una consulta de
  costo dejaba `valor_total` = cantidad × precio a secas (perdía descuentos y contaba lo devuelto):
  ahora `Orden::recalcularTotal()` + `sincronizarValorOrden`. (2) Aprendizaje: estimado y corrección
  se enlazan **solo por el nombre** (`hashInput($nombre, null)`; antes nombre+especificaciones y
  categorías distintas, casi nunca coincidían; en catálogo se usa el nombre del producto) y el
  "Precio manual" del ebanista **ya no se aprende** (es precio de venta, no costo). Los estimados
  viejos quedan con su hash viejo. (3) Restauración: la IA cotiza UNA pieza (antes daba el total y
  la pantalla lo ponía como unitario: 2 sillas = 4). (4) "Solo retapizado / solo ajuste" de un
  producto del catálogo (`costo_es_del_cambio`): `SanityChecker` solo marca si el cambio cuesta más
  que la ficha completa, no se registra para aprender, y Nueva orden dice "Costo del cambio" sin el
  botón "Usar fabricación". Tests en `CotizadorCostosArreglosTest`. **Preguntas abiertas para el
  dueño** (no tocadas): cambio de tela = retapizado de stock o fabricación con otra tela; tela +
  medidas a la vez aplica `catalogo_mas_costo` sobre una receta completa (catálogo + costo entero);
  el vendedor ajusta el precio de una consulta sin aprobación; `/calcular-precio-item` sin
  `acceso_costos` muestra precios de materiales; restauración con ×1,8 fijo y la IA escribiendo
  cifras (Fase 1b); `enviar` no revisa el estado de la orden.
  **Mismo día, segunda vuelta (fichas y materiales, sin migración):** (1) al guardar una ficha, el
  precio de lo enlazado (material del catálogo o trabajo de Tarifas) lo pone el servidor
  (`Support/PreciosVigentes`, misma regla que el recálculo de Materiales/Tarifas): antes la pantalla
  mandaba los precios de cuando abrió la ficha y guardar devolvía los viejos. (2) El precio de un
  material del catálogo ya no se edita en la ficha (como la mano de obra de Tarifas); lo escrito a
  mano sin catálogo sí. Al guardar, una ficha vieja con un precio distinto al del catálogo queda con
  el del catálogo. (3) `materiales.unidad_norm` se pone al crear, importar y cambiar la unidad
  (`Support/UnidadMaterial`, mismo mapa que la migración de julio); la pantalla avisa que las
  cantidades de las fichas no se convierten. (4) No se crea ni se renombra un material con un nombre
  que ya existe (422 con `existente_id`); los repetidos de antes se pueden seguir editando. Tests al
  final de `CostosFichasTest`. **Pendiente:** mano de obra sin trabajo de Tarifas no sigue el
  incentivo (contar en producción), borrar material/ficha es borrado real (necesita migración), y las
  dudas del dueño: márgenes contra precio con IVA, fichas por medida (se enlazan solo al producto),
  secciones = partes o medidas, y si un material puede tener precio propio en una ficha.
  **Mismo día, tercera vuelta: Costos conectado con Inventario** (pedido del usuario: "meterlo una
  vez en inventario y que aparezca en costos", con la imagen, y los que no tienen materiales "en
  espera"). Trae **migración** `2026_11_09_000001_fichas_por_version_del_producto` (solo agrega
  `fichas_tecnicas.variante_config_id`). Diseño y decisiones en `docs/PROYECTO.md` §6.11. Por
  defecto mío (**falta que el dueño confirme**): no se crean fichas vacías por producto (el "en
  espera" sale de no tener ficha); recetas por versión opcionales (solo tipos con
  `afecta_precio`); una receta por producto/versión (las repetidas de antes se marcan, no se
  borran); los productos apagados no salen y sus fichas pasan a "sin producto". Finanzas y "Qué
  fabricar" no se tocaron: siguen promediando / tomando la más barata de las fichas del producto,
  que ahora puede incluir las de cada versión. Tests en `CostosConectadoConInventarioTest`.
  **Regla del usuario (2026-11-06): el precio de Inventario es el precio de VENTA, ya con
  ganancia; lo de Costos es el COSTO de fabricación.** Nunca usar uno como el otro: el margen es
  venta ÷ costo. Las pantallas lo dicen ("venta" / "fabricar"). **El IVA no importa aquí**
  (usuario, mismo día): la función de Costos es sacar el costo de fabricación con materiales y
  mano de obra; el margen es solo una referencia. No volver a preguntar ni ajustar Márgenes por IVA.
  **Vincular = tomar nombre y foto del producto** (usuario, mismo día): el nombre viejo queda de
  descripción (migración `2026_11_09_000002_descripcion_en_fichas_tecnicas`, solo agrega). Detalle
  en `docs/PROYECTO.md` §6.11. Por defecto mío (**falta confirmar**): la foto no se copia (se ve la
  del producto y la sigue); vinculada, el nombre solo se cambia desde Inventario; renombrar la
  opción de una variante (1.40 → 1,40) no renombra la receta de esa versión.
  **Cada medida lleva su receta** (usuario, mismo día: "si es una cama hay varias medidas y no
  todas cuestan lo mismo"): con medidas, la que no tiene receta queda en espera (ya no "usa la del
  producto"); la general es solo plantilla, sin margen. Finanzas y "Qué fabricar" siguen
  promediando / tomando la más barata de todas las fichas del producto (incluida la general): si
  se usan en serio, cruzarlas por la medida vendida. Visto en
  390 px, claro y oscuro, con servidor falso (sin probar contra datos reales).
- **Valor del inventario en pesos** (2026-11-06, **subido a `main`** ese día, commit 7fdc9fc, sin migración, rama
  `claude/inventory-monetary-value-2820f6`). Pedido del dueño: en Inventario, por categoría y en
  "Todas", además de cuántos hay, cuánta plata es ("31 sofás a 1 millón = 31 millones"), por tienda
  y en total, "teniendo en cuenta las variantes"; lo mismo en Reserva. Regla en
  `Support/ValorInventario` (detalle en `docs/PROYECTO.md` §6.5). Es **precio de venta de lista**
  (sin promociones), nunca costo. **La plata la ven solo los supervisores** (dueño, 2026-11-06),
  en Inventario, en Reserva (tener `acceso_reserva` no basta) y en el Excel de Inventario (antes
  le mostraba "Valor en tienda" a todos; ahora a los demás les sale sin esa columna). Los demás ven
  las unidades. **La cifra grande es lo disponible para vender** (dueño, mismo día); lo apartado
  (comprado, sin entregar) y el total van debajo. Por defecto mío (**falta confirmar**): la tienda
  cerrada no cuenta.
  No cambió ninguna regla de plata.
  **Interruptor "Ver valor"** (usuario, 2026-11-17, **subido a `main`** ese día, trae **migración**
  `2026_11_17_000002_ver_valor_inventario_en_usuarios`, solo agrega `usuarios.ver_valor_inventario`,
  de fábrica 1): en la tarjeta del total de Inventario el supervisor esconde o muestra la plata;
  se guarda en su cuenta (`PATCH /auth/mi-inventario`, viaja en `/auth/me`), no en el aparato.
  Solo supervisores. La Reserva tiene su propio interruptor, aparte (mismo día, **subido a `main`**, migración `2026_11_17_000003_ver_valor_reserva_en_usuarios`, columna `ver_valor_reserva`, mismo PATCH con `ver_valor_reserva`). El Excel no se esconde. Revisado ese día que una unidad marcada como
  una versión suma el precio de esa versión y la sin marcar el general (test del sofá).
  **2026-12-18 (usuario, en `main` ese día, v1.1.0, sin migración):** el interruptor de la Reserva ahora se llama "Ver
  resumen", lo tiene **cualquier rol** que entre a la Reserva (antes solo salía con la plata, o sea al
  supervisor) y apagado esconde **todo** lo de arriba (conteos, plata y por categoría), no solo la plata.
  El servidor deja guardar `ver_valor_reserva` a cualquiera; `ver_valor` (Inventario) sigue solo de
  supervisor. El resumen de Prefabricados no tiene interruptor. Mismo día: Reserva y Prefabricados cargan
  la página siguiente solas al llegar al final (`composables/useCargarAlFinal.js`; Prefabricados tenía
  botón "Ver más"). Trampa: el pane del navegador escondido no dispara `IntersectionObserver`; para
  probar scroll infinito hay que mostrar el pane. Cambiar de pestaña en la Reserva remonta toda la vista
  (`:key="route.fullPath"` en App.vue).
- **Traslados: un supervisor también puede recibirlos** (dueño, 2026-11-07, **sin subir**, sin
  migración, rama `claude/traslado-modulo-inventario-f24b9e`). La Reserva como **destino** ya
  existía (2431961); como **origen no** (dueño: para eso está Surtir desde Reserva). Ahora quien
  manda (todo el que no es supervisor) puede escoger como receptor a un supervisor, a la tienda y
  a la Reserva (`SurtidoController::vendedoresTienda`, que también usa Surtir). El servidor valida
  quién puede recibir (vendedor o supervisor activo; en la Reserva, acceso a Reserva o supervisor)
  y que nadie se reciba su propio traslado. Arreglos de paso: Inventario no le mostraba al
  supervisor los traslados pendientes (le llegaba el aviso y no tenía dónde aceptar); si acepta
  alguien que no es de la tienda destino, a esa tienda le llega "Llegó mercancía"; y la pantalla
  de Traslado le saltaba el paso del receptor a quien tiene `acceso_surtir` sin rol vendedor (422).
  Tests en `TrasladoLoRecibeUnSupervisorTest`.
- **Facturación electrónica con Alegra** (2026-11-09, **subida a `main`** ese día, commit 0760199, rama
  `claude/alegra-billing-integration-a51e78`, trae **migración** `2026_11_10_000001_facturacion_electronica`,
  solo agrega). Detalle en `docs/PROYECTO.md §6.4`. Decisiones del dueño ese día: se
  factura **al entregar**, **las FV2 no se facturan**, el **facturador revisa** la orden y toca
  Facturar, y **todo personalizable** desde el programa (Ajustes del módulo: supervisor o quien tenga la función de facturación, usuario 2026-11-13). Viene
  apagado y en "solo borrador". Necesita `ALEGRA_TOKEN` en Render: el usuario creó el 2026-11-11 un
  **JWT** "Sodege" con permisos escogidos (vence **11 nov 2027**: renovarlo antes). El sistema lo
  manda como `Bearer`; con el token clásico usa Basic + `ALEGRA_EMAIL` (2026-11-11, **sin subir**).
  La documentación de Alegra solo describe el clásico: el JWT en `/api/v1` no está probado (subido
  a `main`, a9a2295; Ajustes ya cargó los catálogos con él: funciona). **Numeraciones de Decasa
  (2026-11-11):** FEN preferida, vigente hasta 20 feb 2027 con 83 números; FEF vigente hasta 30 ene
  2027; **FEU vencida (7 nov 2026) y FP PEREIRA vencida (feb 2026)**: el contador tiene que pedir
  resoluciones nuevas a la DIAN. El sistema ahora avisa/bloquea por numeración vencida o agotada
  (`EstadoNumeracion`) y Ajustes solo muestra tiendas abiertas (subido, 7b07cd9). **Revisión a fondo
  del 2026-11-11** (12 arreglos, tabla en §5c del plan; **sin subir**, trae migración
  `2026_11_12_000001_pagos_alegra_en_facturas_electronicas`): pagos aparte después de la factura,
  municipios con el nombre exacto de Alegra, contacto actualizado antes de facturar, nada inactivo
  en Ajustes, sin dobles al cambiar el modo, garantías no reviven órdenes (subido, 4851747).
  **Proceso real del contador (2026-11-11):** cada pago se digita a mano en Alegra → Pagos
  recibidos como **anticipo de clientes** (eso es "Tomar → Marcar facturado" del detalle de la
  orden: `pagos.facturacion_hecha_at` = recibo digitado, NO factura) y al facturar se cruzan;
  la retención del cliente empresa (2,5 %) se descuenta del pago y se cruza al pagar la factura;
  datáfono va por Bold a la Davivienda de Decasa (llega después), Addi parecido. Por eso
  "Registrar pagos" queda **apagado**, el módulo ya no toca esa marca, avisa los recibos sin
  digitar, anota la retención (factura de contado) y muestra "Para terminar en Alegra" con qué
  cruzar (**sin subir**, migración `2026_11_13_000001_retencion_del_cliente_en_facturas_electronicas`).
  La API de Alegra no documenta cruzar anticipos en Colombia: el cruce sigue a mano.
  **Independientes = ingresos de Decasa** (usuario, 2026-11-11: "vendedores normales pero sin
  tienda fija"): se facturan como cualquier venta, nada de "ingresos para terceros".
  **Segunda ronda del contador (2026-11-12, §5e del plan; sin subir, sin migración):** se factura
  con **FEN**; factura detallada (nombre, versión, medidas, tela); **las restauraciones no se
  facturan** (en orden mixta va solo el mueble); sin consumidor final: nombre completo + cédula +
  correo obligatorios; **el régimen de IVA no se supone** (naturales pueden ser responsables);
  plazo 1 día (1/15/30); factura al correo del cliente; botón "Usar 2,5 %" de retención; notas
  crédito a mano (subido, 928e9f2). Usuario, 2026-11-12: **las FV2 nunca se facturan**; ventas y
  restauraciones **van en órdenes separadas** (el sistema no deja juntarlas: lo de la orden mixta
  en ArmarFactura queda solo de seguro); se factura **al entregar el mueble**. **Factura real
  FEN1917 (2026-11-12, §5f del plan; sin subir, migración `2026_11_14_000001_productos_en_alegra`):**
  cada mueble es su propio producto en Alegra ("SOFA TELAVID", descripción "TAUPE") con inventario
  por bodega; cada tienda tiene bodega y centro de costo; notas = régimen ZESE; términos = letra
  de cambio; transferencia = "Transferencia débito"; Alegra ya le manda el correo al cliente. El
  sistema empareja mueble ↔ producto de Alegra por nombre o lo escoge el facturador una vez
  (`alegra_productos`). El JWT necesita además ver "Almacenes" y "Centros de costos". Por defecto mío
  (**falta confirmar**): restauraciones e independientes sí se facturan, sin cédula se pide, los
  pagos se registran en Alegra. No probado contra una cuenta real de Alegra (los campos del CUFE y
  del PDF en la respuesta se leen con cuidado). Pendiente: nota crédito desde el sistema (hoy la
  orden sale en "Diferencias" y la nota se hace en Alegra). Trampa: Alegra no tiene idempotencia;
  nunca reintentar un POST /invoices sin pasar por `EmitirFactura` (busca por la marca
  `[DECASA-ORDEN-ID]` antes de crear otra). El `vendor` del worktree venía incompleto: se copió el
  del repo principal.
  **Tercera ronda del contador (2026-11-13, §5g del plan; sin subir, sin migración):** se factura el
  **mismo día de la entrega** (lo de otro día sale "Atrasada" y a las 5 p. m., configurable, se avisa
  lo que quedó sin facturar); diseño nuevo = producto "diseño especial"; **bodega y centro de costo
  de la tienda que vendió**, con la regla de comisiones (WhatsApp de El Edén → El Edén); lo de
  **Tienda Virtual** lo maneja la fábrica: en Ajustes, a Tienda Virtual se le pone la bodega y el
  centro de Fábrica.
- **Costos: apartar importados y comprados** (2026-11-10, **sin subir**, trae **migración**
  `2026_11_10_000002_productos_que_no_se_fabrican`, solo crea tabla; misma rama, ya con `main`
  mezclado). Pedido del usuario: un botón para omitir los productos importados cuyo costo no se
  sabe, clasificados como importado o comprado. Detalle en `docs/PROYECTO.md` §6.11. Por defecto
  mío (**falta confirmar**): nota opcional; lo marca quien tiene acceso a Costos (o el ebanista);
  un producto con una sola receta abre la ficha directo, así que el botón solo se ve en el panel
  (productos en espera o con medidas). Tests en `CostosConectadoConInventarioTest`.
- **Reemplazar un material solo en algunas fichas** (2026-11-10, **subido a `main`** ese día, commit 3c4c9fc, sin migración,
  rama `claude/analisis-modulo-costos-39e664`). Pedido del usuario: desde Materiales, escoger en
  qué fichas se cambia un material por otro (uno recién creado) sin eliminarlo. Detalle en
  `docs/PROYECTO.md` §6.11. Por defecto mío (**falta confirmar**): lo puede hacer quien edita
  materiales (no solo supervisor); si la ficha ya tenía el material nuevo, quedan dos renglones
  (no se juntan). Test al final de `CostosFichasTest`.
  Mismo día y rama: al abrir un material sale "Dónde se usa" (antes solo en Eliminar), y
  **cualquier variante del producto se puede enlazar a una receta**, no solo las de tipos con
  `afecta_precio` (queja: "solo me deja enlazarlo al producto"; la marca solo esconde el campo en
  Inventario). Por defecto mío (**falta confirmar**): solo las de tipos con `afecta_precio` son
  requeridas (en espera / "faltan N"); las demás son opcionales. Finanzas, Márgenes (receta general
  sin margen) y el cotizador no cambiaron. Test al final de `CostosConectadoConInventarioTest`.
- **Cambiar o quitar un producto desde su tarjeta** (usuario, 2026-12-14, **subido a `main`** ese día, sin migración, solo front).
  Botones "Cambiar" y "Quitar" en cada producto del detalle de la orden: un atajo de Editar orden (`EditarOrdenModal`
  con el prop `atajo = { itemId, accion }`) que muestra solo ese producto y, al cambiarlo, "Producto que va en su
  lugar". Al vendedor no se le aplica: va por `revisar` → `SolicitarCambioModal` (supervisor que escoja, motivo,
  soporte) y se aplica al aprobarlo; el supervisor lo guarda directo. El servidor no cambió. Por defecto mío (**falta
  confirmar**): mismas condiciones que el botón Editar (no en orden que ya salió ni pasados los 5/8 días de garantía;
  ahí sigue "Pedir cambio de dinero"), solo lo que no se ha entregado, y "Quitar" no sale si es el único producto
  (para eso está cancelar). Visto con servidor falso (390 px, claro y oscuro).
- **Cambiar un producto es montar uno como en Nueva orden, antes y después de entregar** (usuario, 2026-12-17, **subido
  a `main`** ese día, sin migración, rama `claude/product-change-options-order-107277`). Queja: en lo ya entregado no salía
  "fabricar" (estaba escondido tras escoger el producto y solo pedía notas) y el diseño especial pedía menos que Nueva
  orden. Ahora los dos caminos usan el mismo `FormularioProducto.vue` y `Services/AgregarItemsALaOrden`: del catálogo,
  para fabricar, personalizado, diseño especial, mueble único (y restauración en Editar), con tela, medidas, bocetos
  (también dibujados), ficha, cotizador de IA, descuento, obsequio y fecha. Detalle en `docs/PROYECTO.md` §6.9c.
  Por defecto mío (**falta confirmar**): en lo entregado se puede llevar varios productos a cambio de uno; lo del
  taller exige precio salvo obsequio; "Consultar costo" no se ofrece (dejaría la orden esperando cotización);
  cualquier producto del catálogo se puede personalizar, no solo los marcados. Pendiente de decidir: Editar orden
  sigue dejando meter una restauración en una venta (Nueva orden no deja). Visto con servidor falso (390 px, claro y
  oscuro). El "Hay en:" de otras tiendas solo le sale a supervisor o quien maneja Producción.
  **Cobro de la diferencia (mismo día, usuario: "le toca pagar el resto… descuento, cuánto va a pagar, comprobante"):**
  `PagoDiferencia.vue` en los dos caminos (monto vacío + "Usar saldo", como Registrar pago), obliga a decir si paga ahora (todo o parte) o queda debiendo. "Ya se lo
  lleva" entrega de una lo que está hecho. Por defecto mío (**falta confirmar**): comprobante obligatorio también en
  efectivo (igual que Registrar pago); se puede llevar lo nuevo debiendo; al vendedor no se le pide el pago ahí (su
  cambio espera aprobación y después usa Registrar pago). De paso: `Orden::recalcularTotal` revivía el descuento por
  efectivo ya perdido con tarjeta (la orden cobraba de menos tras un cambio, devolución o garantía); ya no
  (**confirmado por el usuario**, 2026-12-17). Las
  órdenes viejas que hayan quedado así no se tocaron.
- **Materiales repetidos juntados** (usuario, 2026-12-14, **subido a `main`** ese día, trae **migración** de datos
  `2026_12_14_000002_juntar_materiales_repetidos`; hecho en el worktree
  `duplicate-materials-analysis-87dfb0`, en HEAD separado sobre `origin/main`). El 2026-12-01 se sacó de producción la
  lista de posibles repetidos (`Downloads/Materiales posiblemente repetidos 2026-12-01.xlsx`) y el usuario
  la marcó (`…(Posibles repetidos) (1).csv`). La migración corrige 8 precios/nombres y pasa 95 repetidos al
  que se queda como "Eliminar con reemplazo" (recetas al nuevo con su precio, recalculadas, el repetido
  archivado + `equivalente_a_id`). Probada en una copia de producción: 185 materiales quedan, 218 recetas
  cambian de costo (198 suben). Decisiones del usuario: gris = penta (se deja la penta); FLOR MORADO (#1),
  MADERA FLOR MORADO y FLOR MORADO MADERA son uno ($4.000 la pulgada), salvo el renglón de la receta #1538
  a $390.000, que es la lámina de 12 mm (lo decidí yo); los "revisar" sin marcar van al más usado (15 mm
  pasa a 12 mm); LA FAYYETE se queda a $73.000. No se juntan: chapilla natural/pino natural, TELA PP/cambre,
  rieles de 35 ($9.000/$32.000), tablas de pino 0,12/TPINO/nacional/IMPOR (pendiente), patas cónicas/
  talladas, dilatadores. Resultado: `Downloads/Materiales repetidos - lo que cambia 2026-12-14.xlsx`.
  **Segunda pasada** (`Downloads/Materiales repetidos - segunda pasada 2026-12-14.xlsx`): el 2026-12-21 el usuario
  juntó él mismo en la app los 4 "probables" (#502, #392, #140, #43). Ese día pidió corregir los 26 nombres de la
  hoja 3 (VISAGRAS → BISAGRAS, espacios dobles…): migración `2026_12_21_000003_corregir_nombres_de_materiales`,
  **sin subir**. Solo cambia nombres: no toca precios ni costos (probado en una copia de producción).
  Siguen sin decidir: CARPINFLEX (#164), que se usa en 102 recetas; los renglones "TRIPLEX PINO DE 12 M.M",
  escritos a mano y a $100.000; los dilatadores en $0; y los grupos "Revisar".
- **Colores en materiales** (2026-11-10, **subido a `main`** ese día, trae **migración**
  `2026_11_11_000001_color_en_materiales`, solo agrega `materiales.color`). Pedido del usuario:
  marcar materiales con un color que signifique algo ("falta actualizar el precio") y que se vea
  también en la lista de materiales de cada ficha. Detalle en `docs/PROYECTO.md` §6.11. Por defecto
  mío (**falta confirmar**): 6 colores fijos con significado editable (no colores libres); un color
  por material; cambiar el precio NO le quita el color solo; lo marca y edita la leyenda quien
  edita materiales (`acceso_costos` o ebanista).
- **Mano de obra por trabajo, con el costo escrito en la ficha** (2026-11-11, **subido a `main`** ese día, trae
  **migración** `2026_11_11_000002_tipos_de_mano_de_obra`: crea `tipos_mano_obra` con 5 de arranque
  y agrega `ficha_tecnica_items.tipo_mano_obra_id`). Pedido del usuario: un apartado para crear las
  opciones de mano de obra y, al agregarla, escoger una y poner el costo, porque no tienen un costo
  fijo ni calculable. Detalle en `docs/PROYECTO.md` §6.11. Por defecto mío (**falta confirmar**):
  vive en Tarifas; los 5 tipos de arranque (las secciones del Excel); se agrega con cantidad 1
  "trabajo" (se puede cambiar); "De Tarifas" sigue existiendo debajo; lo maneja quien tiene
  `acceso_costos` o el ebanista. El cotizador de IA sigue usando solo los oficios por hora
  (`salarios_cargo`): no conoce estos tipos. Test en `CostosFichasTest`.
  `FichaTecnicaController::$hayTipos` está registrado en `CachesDePeticion`.
- **13 mejoras del módulo de Costos** (usuario, 2026-12-04: "aplica esas 13 mejoras y luego te pido
  mi función", **subido a `main`** el 2026-12-04 a pedido del usuario, rama `claude/analisis-modulo-costos-aebfbc`, trae **migración**
  `2026_12_05_000001_mejoras_del_modulo_de_costos`, solo agrega). Detalle en `docs/PROYECTO.md`
  §6.11. Con los valores de fábrica no cambia ninguna cifra. Restauración, Fase 1b: la IA ya no
  escribe precios. Tests en `MejorasModuloCostosTest` y `CotizadorCostosArreglosTest`.
  Por defecto mío (**falta confirmar**):
  - desperdicio e indirectos en 0 %;
  - el costo se congela al crear el renglón y otra vez cuando la cotización o el borrador pasa a venta;
  - el aviso de unidad distinta no cambia el estado de la receta;
  - un material archivado sigue en sus recetas con su precio;
  - factor de restauración ×1,8, editable en Tarifas;
  - la receta que sale de una consulta toma el precio del catálogo en lo enlazado;
  - archivar sigue siendo solo de supervisor con Costos.

  Trampa: `CostoDeItem::sqlMateriales` arma un COALESCE y SQLite no acepta uno de un solo argumento.
- **Flete (costo de envío)** (usuario, 2026-12-04, **subido a `main`** ese día, rama `claude/shipping-cost-new-order-957d2e`,
  trae **migración** `2026_12_07_000001_costo_envio_en_ordenes`, solo agrega `ordenes.costo_envio`).
  Un agregado que se le cobra al cliente en Nueva orden, cotizaciones y Editar orden. Se guarda en el respaldo,
  en el borrador y en la cotización, y pasa a la orden. Va dentro de `valor_total` (saldo, cartera, pagos y
  entregas lo cobran solos) y además aparte en su columna. Se muestra en el detalle, el PDF, el resumen y la
  firma remota (entra en la huella como descuento negativo).
  - **Decidido por el usuario:** no suma a la meta, al pool, al 5 % ni a "lo vendido" (`Orden::valorSinEnvio`
    / `sqlValorSinEnvio`). Ningún descuento lo rebaja: va al final, entero.
  - **Por defecto mío (falta confirmar):**
    - el 50 % se mide contra el total con flete;
    - Finanzas y el asistente lo siguen contando como vendido;
    - Facturación lo deja fuera de la factura, con un aviso;
    - un vendedor que lo cambia en Editar orden genera una solicitud (es plata).
  - Detalle en `docs/PROYECTO.md` §6.1. Tests al final de `CotizacionCrearYConvertirTest`.
  - **Confirmado 2026-12-10:** el flete no suma a la meta ("no es venta, es gasolina y cosas así").
- **Flete por viaje en entregas por partes** (usuario, 2026-12-10, **sin subir**, rama
  `claude/analizar-costo-envios-8e48a9`, trae **migración** `2026_12_10_000003_flete_por_viaje_en_despacho_items`,
  solo agrega `despacho_items.flete` y `flete_cobrado`).
  - **Decidido por el usuario:** el flete de Nueva orden cubre el primer viaje; desde el segundo, cada viaje cobra
    el suyo. Lo escribe **Despacho al programar** (agregar a ruta / asignar camión), prellenado con el flete de la
    orden; $0 si el viaje extra fue por la fábrica.
  - **Por defecto mío (falta confirmar):** lo que el cliente se llevó del mostrador o una entrega directa no cuenta
    como viaje (el prellenado arranca en $0, pero Despacho puede escribirlo); el flete se cobra aunque el cliente
    devuelva todo en el camión (el viaje sí se hizo).
  - Se suma a `costo_envio` y `valor_total` **solo al registrar la entrega** (`FleteDeViaje::cobrar`); deshacer la
    entrega lo quita (`devolver`). Quitar la parada o borrar la ruta no cobra nada.
  - Tests al final de `EntregaPorProductoTest`.
- **Copiar la receta a otra medida con un %** (usuario, 2026-12-04, **subido a `main`** ese día; misma rama, trae
  **migración** `2026_12_06_000001_copia_ajustada_de_recetas`, solo agrega
  `fichas_tecnicas.copia_de_id` y `copia_pct`).
  - **Pedido:** "reutilizar los mismos materiales… y con un porcentaje irlos bajando si la medida es
    menor o subiendo si es mayor". Detalle en `docs/PROYECTO.md` §6.11.
  - **Decidido por el usuario:** las medidas copiadas quedan **independientes** (no atadas a la
    principal). Si después cambia la principal, se usa "Volver a copiar".
  - **Por defecto mío (falta confirmar):**
    - los materiales cambian y la mano de obra no;
    - lo contado por unidades (und, par, lámina…) se redondea hacia arriba;
    - el % sugerido va por el área cuando las dos medidas traen los mismos números.
  - No cambia cómo se calcula ningún costo.
- **Pasar a Inventario desde una ficha de Costos** (usuario, 2026-12-04, **subido a `main`** ese día, sin migración; misma
  rama). Al revés de vincular: la receta suelta crea su producto con precio de venta (% sobre el costo o
  precio directo), categoría (o una nueva), foto, tiendas en 0 y medidas opcionales con su receta y su precio.
  Detalle en `docs/PROYECTO.md` §6.11. Tests al final de `CostosConectadoConInventarioTest`.
  - **Decidido por el usuario:** el producto nace **activo** (Elena ya lo ofrece); solo productos nuevos.
  - **Por defecto mío (falta confirmar):**
    - lo hace quien tiene Costos y además `edita_catalogo`;
    - el precio sugerido es costo × factor de Tarifas, redondeado a miles hacia arriba;
    - con medidas, el precio del producto es el de la más barata;
    - solo se ofrecen tipos de variante que cambian el precio;
    - de entrada se marcan todas las tiendas abiertas (sin la fábrica).
- **Roles y módulos personalizables** (2026-11-19, solo diseño, sin código; rama
  `claude/roles-responsabilidades-metodologia-2ba06b`, `docs/PROYECTO.md §7`).
  Pedido del usuario: que el programa sirva a cualquier empresa que fabrica y vende (ropa,
  cerrajería, carros), no solo muebles; roles con nombre libre, módulos activables por rol y por
  persona, el taller genérico (pasos con nombre libre, ya existe). **Decidido (corregido el mismo día):**
  el rol trae en vivo solo los módulos del día a día; **los delicados (facturación, costos,
  bonificaciones, nómina, finanzas, compras, despacho, cambiar inventario…) nunca vienen con el
  rol: se dan por persona y solo un super admin**. A la persona se le puede agregar o quitar
  encima del rol (se guardan solo las diferencias). **Super admin** (marca por persona): crea
  roles y reparte lo delicado; nadie cambia sus propios permisos; siempre queda al menos uno. **Escala por rangos**: el super
  admin pone/quita módulos a todos; el supervisor solo a los que no son supervisores
  (vendedores, conductores, fábrica), nunca a otro supervisor ni a sí mismo; a un trabajador le puede dar **cualquier** módulo,
  aunque él no lo tenga (usuario: "no, cualquiera"; el control es el historial + aviso al super admin). Predeterminados
  del Vendedor (se pueden quitar): Nueva orden, Órdenes, Ver inventario, Clientes, Traslado,
  Cotizaciones, Mis estadísticas, Consultar costo, Citas; Caja y Redes van aparte. El supervisor sí crea
  trabajadores y les escoge el rol, **nunca uno de base Administra** (ni toca a quien ya lo tiene).
  Primer super admin: el usuario que maneja el sistema (confirmar su cuenta al subir). Es una
  marca encima de su rol: sigue siendo supervisor de tienda y vendedor, con todos esos módulos.
  Hoy cualquier supervisor edita los permisos de cualquiera, incluso los suyos (solo
  `acceso_reglas_comision` está protegido). Bases (lo que no se personaliza):
  Administra, Vende en tienda, Vende por su cuenta, Entrega, Fábrica; sin base "Solo factura".
  Inventario = dos módulos, "Ver" (todos) y "Cambiar" (vendedor en su tienda, supervisor).
  Hallado: `/inventario/variante-configs/entrada` y `/variante-combinaciones/entrada` no
  revisan rol ni tienda (cualquiera reparte stock entre medidas en cualquier tienda).
  Trampa hallada: un rol nuevo guarda `usuarios.rol` = su clave ("gerente"), y ~200 sitios
  comparan `rol === 'supervisor'`: un rol nuevo de base supervisor no se comporta como
  supervisor. **Fase 1 hecha el 2026-11-19, sin subir**, trae **migración**
  `2026_11_20_000001_roles_nuevos_se_comportan_como_su_base` (solo actualiza `usuarios.rol` de
  quien tiene un rol que no es de fábrica): `Rol::rolEnElCodigo` guarda la palabra del arquetipo;
  los de **taller se quedan con su clave**. Revisado en producción (solo lectura, con permiso,
  2026-11-19): los únicos roles nuevos son de taller (Tapicero, Lijador, Pintor, Pelador,
  Esqueletero, Laquero, Operario; 22 personas), así que la migración hoy no le cambia nada a
  nadie allá. Pasarlos a `ebanista` les habría abierto costos en Consultas: no hacerlo.
  **Fase 2 hecha el 2026-11-19, sin subir**, trae **migración**
  `2026_11_20_000002_modulos_de_venta_en_usuarios` (agrega 7 columnas `acceso_*` de venta y las
  prende a todos menos conductor/despachador). El servidor ya frena cada módulo de venta
  (`permiso:`, que ahora acepta `a|b`). Trampa: Nueva orden y Cotizaciones buscan/crean clientes,
  por eso esas rutas pasan con cualquiera de los tres. Antes un conductor listaba todas las
  órdenes por la API (`GET /ordenes` no tenía freno). No visto en el navegador.
  **Fase 3 hecha el 2026-11-19, sin subir**, trae **migración**
  `2026_11_20_000003_super_admin_y_modulos_por_rol` (agrega `usuarios.es_super_admin`,
  `usuarios.modulos_ajustados`, `roles.modulos_venta` y la tabla `permisos_bitacora`; guarda lo de
  cada uno como ajuste, nadie cambia). `RangoDeUsuarios` lleva los rangos. **Al subir, nadie es
  super admin y todo sigue como antes** hasta correr `php artisan usuarios:super-admin <correo>`
  en Render (Shell) con la cuenta del usuario: preguntarle el correo ese día. Trampa: la ficha
  manda todos los campos al guardar; los rangos solo frenan si un permiso cambia de verdad
  (`RangoDeUsuarios::cambios`). `RangoDeUsuarios::superAdmins` se recuerda por petición
  (`olvidar()` tras cambiarlo; registrado en `CachesDePeticion`). Visto en el navegador el
  2026-11-19 con servidor falso (390 px, claro y oscuro): ficha con "del rol / agregado / quitado",
  cambio de rol en el formulario, aviso al supervisor normal, Gestión → Roles. De paso, el
  encabezado del formulario de rol salía blanco en oscuro (`bg-white/95`): ya es `bg-white`.
  **Fase 4 hecha el 2026-11-19, sin subir** (solo front): Inicio y barra por permisos, no por
  rol. Un acceso nuevo del Inicio va en `CATALOGO` de `DashboardView` con su `ve` (la misma regla
  del guard). Trampa vieja arreglada: un vendedor con "descontar telas" (`acceso_telas`) tenía una
  barra de abajo con solo Telas; ahora ese caso es solo para quien no vende.
  **Fase 5 hecha el 2026-11-19, sin subir** (sin migración): Facturación, Redes y Telas sin
  amarrar al rol. Para avisar a quien factura una orden, usar `Usuario::facturadoresDe($tiendaId)`
  (nunca `where('rol', 'vendedor')->where('facturacion', true)`: dejaba por fuera al contador).
  **Fase 6 hecha el 2026-11-19, sin subir**, trae **migración**
  `2026_11_20_000004_permisos_especiales_en_usuarios`: asignar fechas (`asigna_fechas`) y editar
  catálogo (`edita_catalogo`) por persona, prendidos a los supervisores. **Decisión del usuario:
  aprobar cambios de plata sigue siendo solo de supervisores, sin interruptor** (no volver a
  proponerlo: aplicar la solicitud corre como si el supervisor editara, `rol === 'supervisor'`
  decide si va directo o como solicitud en Orden/Pago).
  **Fase 7 hecha el 2026-11-19, sin subir**, trae **migración**
  `2026_11_20_000005_surtir_y_traslado_separados`: `acceso_traslado` (tienda → tienda) aparte de
  `acceso_surtir` (fábrica → tiendas). A los no supervisores se les quitó `acceso_surtir` (solo lo
  tenían por la API; en pantalla hacían traslados) y quedaron con `acceso_traslado`. Con esto
  quedan hechas las 7 fases del plan de roles; pendiente aparte: palabras de muebles en pantalla.
- **Bonificación cobrada de más por una venta cancelada** (2026-11-19, **subido a `main`** ese día,
  commit a2d949cc, sin migración). Antes lo pagado de una venta cancelada
  se quedaba con quien lo cobró. Decisiones del usuario: **se le descuenta al equipo** (en tienda con
  meta se rehace el pool del mes sin la venta y a cada uno se le descuenta lo que cobró de más por
  días; si sin ella no llegaba a la meta, el pool entero; en 5 % directo, lo pagado por esa orden; en
  el bolsón de independientes, su parte), **solo del próximo pago** (renglón `anticipo` con clave
  `demas:` en `comision_anticipos`, se resta solo al pagar; si no alcanza sigue debiendo; nunca pago
  negativo) y **solo cancelaciones desde ese día**. `Services/BonificacionCobradaDeMas`: foto con
  `resumenDelMes` antes de cancelar (dentro de una transacción que se deshace) y otra al guardar
  (`DB::afterCommit`); cobra `max(0, pagado − después) − max(0, pagado − antes)`, así lo que ya
  estaba de más por otra razón no se le carga a esta orden. Entra por `CancelacionDeOrden::alCancelar`
  (botón Cancelar, Devoluciones, Garantías). No entra: trimestrales (su pool queda quieto al pagarse)
  (lo de bajar de valor, abajo). Finanzas no cuenta ese renglón como plata que salió. Por defecto mío
  (**falta confirmar**): aviso a cada persona y mensaje en la orden; no hay botón para perdonarlo.
  **Renglón de la diferencia rechazado por la base (2026-12-17, #4368, subido a `main` ese día, trae migración
  `2026_12_17_000001_diferencia_de_bonificacion_en_comisiones`):** `comisiones` tenía única (orden, vendedor) y
  la diferencia de una orden que sube después de pagada nunca se pudo abrir en producción: 500 con el cambio (o el
  pago) ya guardado. Ahora la única lleva `complemento` (0 = el de siempre; todo segundo renglón se crea con
  `complementoDe`). **Trampa:** las tablas hechas a mano en las pruebas no traían la llave; ya la traen.
  **Repaso de la #4368 (2026-12-17, subido a `main` ese día, sin migración).** La diferencia es del mes de la venta (septiembre) y
  de su equipo de ese mes, y se paga en el siguiente pago; lo cobrado cuenta en diciembre (solo los $180.000).
  Revisado con copia de producción: $2.521 a Martha, NN y Manuela. Arreglado: (1) si el cambio **baja** el valor de
  una venta ya pagada, `CambioDeProducto` sincroniza en transacción (suelto, `DB::afterCommit` corría antes de
  bajar y no descontaba nada); (2) `ReporteController` cortaba el mes en UTC (esta venta salía en octubre en Canales
  y Excel): usar `RangoFechas::utc()` para comparar con `created_at`; (3) Excel de vendedores = pestaña Vendedores, y
  el de pagos dice quién vendió, quién registró y el número de la orden; (4) lo que se lleva en un cambio queda con
  fecha de hoy y una orden entregada no pide fecha. **Sin decidir:** un pago con tarjeta que llega después de pagada
  la bonificación baja la base, pero no se descuenta de lo cobrado (`PagoController` sincroniza fuera de transacción).
  **Hueco 3, mismo día (subido a `main`, commit 9ed37857, sin migración):** cuando la orden BAJA de valor (quitar/cambiar
  producto, cancelar lo que falta, devolución, reembolso de garantía), `sincronizarValorOrden` ahora
  le baja el `valor_orden` también al renglón pagado (antes la meta del mes seguía contando lo
  quitado); `monto_comision` no se toca. Antes de bajarlo llama `BonificacionCobradaDeMas::alBajarElValor`
  (misma foto antes/después; en 5 % directo cobra la proporción en que bajó). **Si la orden SUBE se
  paga la diferencia** (usuario, mismo día, subido a `main`, commit d59f29e0): el pagado se queda y se abre un renglón
  pendiente con la diferencia (mismo origen, tienda y mes), así la meta suma pagado + diferencia sin
  contar dos veces; en pool a los compañeros se les abre su parte (`crearPartesDePool`). Para
  independientes no se abre al sincronizar: `ComisionIndependientes::delMes` saca por orden la
  `diferencia` = lo que paga hoy − lo ya pagado + lo que se le descontó por cobro de más (claves
  `demas:{vid}:{orden}:…`), la suma a `por_pagar_ventas`, y `pagarIndependiente` la registra en un
  renglón propio ya pagado (usuario, 2026-11-19, subido a `main`, commit 8a23af8e; si bajó y vuelve a subir, se le paga
  otra vez lo descontado). Un vendedor con renglones pagados: `sincronizarValorOrden` ya no pone
  el valor entero en cada renglón, reparte "lo que vale − lo pagado". Listas y sus Excel dicen el
  porqué de cada descuento (`cobros_de_mas` en Listas, `cobrosDeMasTexto` en `explicarListas.js`;
  pedido del usuario). El aviso de Editar orden dice cuál de las dos pasó.
  Revisado también (pregunta del usuario, caso #1275): con el mes **sin pagar**, una orden cancelada
  sale de la meta y del pool, y una devolución que la deja por debajo del 50 % también (el 50 % suma
  todos los pagos de la orden, de cualquier fecha, contra el valor de hoy). Tests en
  `AuditoriaComisionesTest` y `EditarOrdenEntregadaTest`. Trampa: la foto llama `resumenDelMes`, que
  puede volver a llamar `sincronizarValorOrden`; `$calculando` y `$pendientes` evitan fotos dobles
  (la lista se limpia en `CachesDePeticion`). Lo que NO cubre: quitar o corregir un pago de un mes
  ya pagado que lo deja bajo el 50 % (no pasa por `sincronizarValorOrden`) y las restauraciones del
  bolsón que solo bajan de valor.
  Tests al final de la sección "cobrado de más" de `AuditoriaComisionesTest`.
- **"Lo recoge en la tienda"** (usuario, 2026-11-28, **subido a `main`** ese día, commit 4e122629, trae **migración**
  `2026_11_28_000001_recoge_en_tienda_en_ordenes`, solo agrega `ordenes.recoge_en_tienda`; rama
  `claude/store-pickup-delivery-option-b2f0f4`). El cliente compró algo que ya existe y queda de ir por él
  en unos días: no es "se lo lleva ahora" (eso se entrega al vender) ni va en el camión. Se marca en Nueva
  orden o después en el detalle (`PATCH /ordenes/{id}/recoge-en-tienda`, quien puede editar la orden);
  la orden sale de la cola de Despacho (`candidatasDeLaCola`, `cabeEnRuta`) y se entrega con la entrega
  directa de siempre ("Entregar ahora": acta, foto, saldo en la última). Solo si nada pasa por el taller
  (`Orden::porQueNoRecogeEnTienda`); si Editar orden le agrega algo para fabricar, la marca se apaga sola.
  No mueve plata ni inventario (lo apartado sigue apartado). Por defecto mío (**falta confirmar**): quien no
  tiene `acceso_entregas` no la puede entregar él (igual que hoy); al supervisor le sigue llegando "Asignar
  fecha de entrega". Elena sigue diciendo "Lista para entregar", no "lista para recoger": el usuario
  decidió dejarlo así (2026-11-28). Tests al final de `EntregaPorProductoTest`.
- **Orden "separado", sin fecha de entrega todavía** (usuario, 2026-12-11, **sin subir**, trae **migración**
  `2026_12_11_000001_separado_en_ordenes`, solo agrega `ordenes.es_separado`). El cliente paga al hacer la
  orden pero no dice para cuándo; después avisa cuándo empezar a fabricar. En Nueva orden el interruptor
  "Es un separado" esconde la fecha prometida (no aplica si se lo lleva todo ya); el servidor deja la orden y
  sus productos sin fecha. Sin fecha nunca sale atrasada (y `estaAtrasada()` además mira la marca); al
  supervisor le llega "Orden separada: sin fecha todavía" sin urgencia en vez de "Falta la fecha". En el
  detalle, "Fechas de entrega" dice que es un separado; poner fechas lo quita y el botón "Es un separado:
  dejarla sin fecha todavía" (`PATCH /ordenes/{id}/fechas-entrega` con `separado: true`) le quita las fechas
  (también al taller). Chip "Separado" en la lista y el detalle, y "Separado: esperar fecha" en la pieza de
  Producción. Por defecto mío (**falta confirmar**): el taller sí recibe la pieza (pendiente, sin fecha),
  solo con el aviso; Editar orden no cambia la marca.
- **Visitas asignadas en Citas** (usuario, 2026-11-30, **subido a `main`** ese día, commit 41cb6b9d, rama
  `claude/strange-wright-3123ba`, trae **migración** `2026_11_30_000001_crear_visitas`, solo crea tabla).
  Pedido: los vendedores le asignan a quien va a las casas a cotizar restauraciones "visitar a tal
  cliente"; no es cita con hora fija, se marca en el calendario y se cierra Realizada / No realizada
  con la razón. Decisiones del usuario ese día: se asigna **a cualquiera activo** (que use el
  programa), **orden opcional por número**, y **número de pendientes en el botón Citas del Inicio**.
  Tabla aparte de `citas` (esa la llenan los agentes por Redes; no se tocó el contrato). Detalle en
  `docs/PROYECTO.md` §6.15. Por defecto mío (**falta confirmar**): fecha y hora opcionales; la razón
  solo es obligatoria al no realizarla; cancela quien la asignó o un supervisor; quien la hace también
  puede reasignarla o cambiarle la fecha; el supervisor ve todas con "Ver las de todos"; recordatorio
  a las 8:00 del día de la visita; una cerrada no se reabre (no hay "deshacer").
- **Sedes y horario de atención con una sola fuente** (usuario, 2026-12-09, **sin subir**, rama
  `claude/sedes-horarios-fuente-unica-e318cd`, trae **migración** `2026_12_10_000001_sedes_y_horario_fuente_unica`:
  agrega 4 columnas opcionales a `tiendas`, crea `dias_especiales`, inserta `configuracion.horario_atencion`
  y apaga —no borra— las filas de Herramientas "Sedes" y "Horario de atención"). Estaban repetidos en
  `tiendas`, Herramientas y el `negocio.json` de los agentes, y ya no coincidían. Decisiones del usuario:
  **un solo horario**, el del sistema (no uno de tiendas y otro de redes); la dirección es la de `tiendas`
  (Unicentro se queda "CC Unicentro, Cra. 14 #11-93"; Circunvalar ya no existe); **los teléfonos son
  internos** (no salen en Herramientas ni al cliente); desactivar las filas repetidas. Se sembró L-V
  8:00–17:00 (lo que decía Herramientas; los agentes usaban 16:35), sábado 8:00–12:00, última cita 16:00 /
  11:00 (las de los agentes). Al conectar los agentes, Elena pasa a decir que se atiende hasta las 5 pm entre
  semana: si no es así, se cambia en Gestión → Ajustes. Los agentes lo van a leer de la base cada 30 min
  (repo `Desktop/Agentes`, todavía sin conectar). Detalle en `docs/PROYECTO.md` §6.19 y `docs/contrato-agentes.md`.
  Por defecto mío (**falta confirmar**): una tienda nueva arranca "visible al cliente"; el margen de cierre
  de las transferencias sigue en `negocio.json`. No visto en el navegador.
- **Orden de entrega desde Despacho, con vista previa** (usuario, 2026-12-07, **subido a `main`** ese día, sin migración,
  rama `claude/delivery-order-print-dispatch-8cb974`). Pedido: imprimir la orden de entrega de cada orden
  desde Despacho antes de mandarla al camión, solo con lo que va (3 cosas, 2 listas y 1 en producción = 2).
  Bug de fondo: sin `?entrega=` la hoja listaba TODO lo que faltaba, también lo del taller (también en el
  detalle de la orden). Ahora lista lo listo o lo marcado, y lo del taller sale como pendiente. Botón en cada
  orden de la cola (con lo marcado para el camión), de las rutas y de los activos; "📄 Órdenes" baja las de toda
  la ruta en un PDF. Además: fecha en hora de Bogotá (después de las 7 p. m. decía mañana) y la del viaje si
  tiene ruta; descuento y flete en la hoja. Detalle en `docs/PROYECTO.md` §6.9. Tests al final de la sección
  "Los papeles para imprimir" de `EntregaPorProductoTest`. Visto en el navegador con servidor falso (390 px, claro y oscuro) el 2026-12-07.
- **Filtro por vendedor en Órdenes** (usuario, 2026-11-27, **subido a `main`** ese día, sin migración).
  `GET /ordenes?vendedor_id=` trae lo que vendió **y lo que le compartieron** (`covendedor_id`), encima de
  `visiblesPara` (nunca abre órdenes de otra tienda). La lista del menú sale de `GET /ordenes/vendedores`:
  quienes aparecen en las órdenes que uno ve (no la tabla de usuarios). Tests en `VerOrdenesCompartidasTest`.
- **"A algunas órdenes no dejan registrar abonos"** (usuario, 2026-11-27, **subido a `main`** ese día, sin migración). Eran
  las ventas de un compañero de la misma tienda: el servidor las dejaba cobrar y editar (`laDeSuTienda`, desde
  el 2026-10-03), pero Detalle de la orden repetía la regla a mano con la versión vieja y escondía "Registrar
  pago" y "Editar". Ahora `GET /ordenes/{id}` manda `puede_cobrar` / `puede_editar` (de `laPuedeCobrar` /
  `laPuedeEditar`) y la pantalla los lee. **No volver a copiar en la pantalla una regla de quién puede: que
  la mande el servidor.**
- **Bonificaciones más rápida** (2026-11-20, pedido del usuario: "que cargue más rápido", sin quitar
  información; **sin subir**, sin migración). Medido con `scripts/perf/medir.sh` (200 ms por consulta):
  (1) los anticipos de Listas y de los Excel se leían persona por persona y dos veces (la nota de
  cobrado de más del 2026-11-19 lo empeoró): ahora `AnticiposComision::pendientesDeVarios`, 2
  consultas para todos. Listas de un mes 114 → 46 consultas (~25 s → ~12 s). (2) `GET /comisiones`
  ya no manda la orden completa con pagos y cliente (la pantalla y los Excel no la usan): 2,1 MB →
  0,9 MB. (3) El selector de vendedores sale de la lista del mes en la pantalla
  (`utils/vendedoresDelMes.js`, misma cuenta que `ComisionController::vendedores`); solo se pide al
  servidor con un vendedor filtrado. (4) Al abrir, metas, asesores y estado del recálculo van a la
  vez. Prueba diferencial: 11 respuestas idénticas byte a byte (la de `/comisiones` igual salvo la
  llave `orden`) y el selector idéntico al del servidor. No se hizo: dejar Listas para después (es
  la pestaña que se ve al abrir) ni lo de los totales repetidos por mes en Listas (~10 consultas con
  2–3 meses atrasados). Trampa: una prueba que llama `loQueHayPorPagar(null)` depende del día
  (el 20 cambia qué meses entran); pasarle el mes.
- **La caja registra todo** (2026-11-23, **sin subir**, rama `claude/caja-registro-incompleto-387b8d`,
  trae **migración** `2026_11_24_000001_bitacora_de_caja`: crea `caja_bitacora` y agrega
  `caja_movimientos.anulado_at/anulado_por_id/motivo_anulacion`; solo agrega). Queja del usuario:
  "se restó cosas en una caja y ni siquiera se sabe por qué". Causa de fondo: el saldo se suma
  cada vez con los pagos de ese momento, así que cambiar uno viejo lo mueve sin rastro. Arreglado:
  devoluciones como "Devolución" (salían como "Venta" con "+$-200.000"), a nombre de quien entregó
  la plata y de la caja que escoge (antes: vendedor y tienda de la orden); correcciones y borrados
  de pagos dejan renglón en la caja (no suma); egresos/ingresos manuales se anulan, no se borran.
  Detalle en `docs/PROYECTO.md` §6.4. **Caso real (producción, solo lectura, 2026-11-23):** #1275
  (Jairo Arcila, Unicentro Pereira) pagó $1 M por **transferencia** en octubre; el 19 nov la
  cancelaron, el cliente pasó la plata a la #1316 y Juan David lo registró con "Devolver plata" en
  **efectivo** (pago 1029, −$1 M): la caja de Unicentro bajó $1 M que nunca salió del cajón (se veía
  como "Venta efectivo #1275 +$-1.000.000" de Juan Esteban). En la #1316 entró como abono por
  transferencia (pago 1052, 23 nov). Se corrige con la migración
  `2026_11_24_000002_devolucion_1275_no_salio_de_la_caja` (pedido del usuario; **sin subir**): el pago
  1029 pasa a medio "otro" (el monto no cambia) y deja renglón en la caja, historial y chat; solo si lo
  encuentra tal cual. Los reembolsos no se editan desde la app (`PagoController::update` los bloquea). No hay forma de "pasar el saldo a favor a otra orden" (por eso se
  usó Devolver plata). También bajaron cajas sin rastro por correcciones de efectivo a otro medio
  (oct–nov): Norte $5,55 M (#4301, #4310), Unicentro $2,83 M (#1281, R-1135, #1299), Circunvalar
  $1,89 M (#1226), El Edén $1,35 M (#4390, 21 nov). Esas sí eran errores de registro corregidos.
  **Quedan sin decidir (preguntar al usuario):** (1) marcar a alguien independiente saca de la caja
  de su tienda TODO su efectivo viejo (se mira quién es independiente hoy; pasó el 2026-11-13 con
  Margarita, Juan Peláez y Nicolás); (2) el efectivo cobrado al entregar nunca entra a la caja ni
  hay cómo registrar que el conductor lo trajo; (3) la lista trae solo los últimos 60, sin filtro
  de fechas ni cierre/arqueo diario. Las devoluciones viejas siguen con el vendedor y la tienda de
  la orden (no se movieron).
- **Hoja de trabajo del taller** (2026-11-27, **hecho, sin subir**, sin migración; Nómina → Taller,
  `docs/PROYECTO.md` §6.13, rama
  `claude/monthly-work-accumulation-plan-6c6f27`; tests en `TrabajoDelTallerTest`). Hoy cada trabajador llena a mano lo que hizo
  en el mes y se puede poner de más; la idea es sacarlo de `paso_trabajadores`. Decisiones del
  usuario: un paso devuelto cuenta una vez, para quien lo termina; con varios trabajadores, completo
  a cada uno; garantías y restauraciones también; el destino (orden/Reserva/tienda) no importa,
  solo lo que hizo; vive en **Nómina, en una sección aparte** (no se conecta a la plata ni a la
  bonificación por producción); periodo quincenal por defecto, cambiable a mensual, 20 días,
  semanal o personalizado; la ve e imprime quien tiene `acceso_nomina`; se imprime solo el trabajo
  y el nombre (sin horas ni calidad), carta, máximo 2 hojas por persona; una persona o todas.
  **Mismo día (usuario): poner quién hizo el paso es OPCIONAL por ahora** ("que deje hacerlo
  sin eso, como ahora se está haciendo", mientras deciden cómo manejar lo que va a inventario y
  Reserva). `completarPaso` ya no exige trabajador (desde 2026-08-25 lo exigía); si alguien se
  apuntó al empezar, sigue figurando. El formulario dice "(opcional)". Consecuencia: un paso
  cerrado sin nadie no sale en la hoja de nadie. Si un día lo vuelven obligatorio, sería un
  interruptor en Gestión → Ajustes (no existe aún).
- **Rediseño visual de Bonificaciones** (usuario, 2026-12-01, **subido a `main`** ese día, ed239347, sin migración, solo front, rama
  `claude/bonificaciones-metas-modal-8160f7`). No cambió ninguna cifra ni regla. Metas/equipos/anticipos/historial en
  una hoja con pestañas; encabezado con Metas + Excel + menú ⋯ (Recalcular, Reglas, Ayuda); **una sola barra**
  Listas · Pendientes · Pagadas · Resumen ("Por vendedor" pasó a ser filtro de persona, vale en las tres); un solo
  selector de mes debajo (en Listas, "Todos los meses" = todo lo por pagar); independientes cerrados dentro de
  Resumen; confirmar un pago es una hoja (`pedirConfirmacion`), no `confirm()`; sin degradados ni rellenos `*-50`,
  nada a 10 px. Se dejó el nombre "Listas" (la Ayuda y `explicarListas.js` lo usan). Colores: verde = listo,
  ámbar = falta algo, rojo = atrasado, morado = restauración. Su modo oscuro va en un `<style>` sin scoped con
  `html.dark .bonificaciones-vista …`. Trampa: en `<style scoped>`, `:global(.dark) .x` Vue lo deja como `.dark`
  a secas (pintaba toda la página); usar un bloque sin scoped.
- **Videos cortos en bocetos y garantías** (usuario, 2026-12-02, **subido a `main`** ese día, commit 1ae0e3d1, sin migración, rama
  `claude/video-upload-trimming-30fcd1`). Pedido: subir videos "comprimidos y de ciertos segundos",
  recortándolos como en WhatsApp; Cloudinary en plan **gratis**, "que no ocupen mucho espacio".
  Decidido: **máx. 30 s**, 720p. Fase 1 (hecha): bocetos de Nueva orden y Editar orden (venta y
  restauración) y garantías (reportar y visita). **Fase 2 (usuario, 2026-12-03, sin subir):**
  entregas (foto de cada producto y comprobante de cada pago, en Despacho y en la entrega directa:
  el celular manda `videos_producto[id][]` / `videos_pago[]` / `videos_pago_por_pago[i][]` con el
  enlace y `DespachoController` lo cuenta como su foto; solo acepta videos de nuestra cuenta,
  `VideosCloudinary::esVideoSubido`), comprobantes (anticipo de Nueva orden, Registrar pago, egreso de
  Caja) y el formulario de "producto que no está en el catálogo / mueble único" de Nueva orden
  ("para fabricar", personalizado y diseño especial ya usaban la sección de bocetos). Siguen sin
  video (no pedido): devoluciones, novedad de la entrega, chat de la orden, cambio de producto,
  la foto del formulario de restauración (la del carrito sí). Detalle en
  `docs/PROYECTO.md` §Archivos. Medido en Chrome: 40 s a 1080p (8,1 MB) → 30 s a 720p = 3,7 MB.
  **No probado contra Cloudinary real** (no hay credenciales aquí): la firma con `transformation`
  + `format=mp4` en `video/upload` es la parte a revisar con el primer video de verdad (si falla,
  la respuesta de Cloudinary sale en el aviso). Trampa: el video se sube apenas se escoge el tramo
  y no entra al respaldo del celular; si después se quita, queda en Cloudinary (igual que las
  fotos de borradores).
- Cotizador: Fase 1b (restauración) pendiente; constantes `ESCALA` y `× 0.70`
  en `AgentService` quedaron sin efecto y se pueden limpiar.

- **Velocidad de todo el sistema, módulo por módulo** (usuario, 2026-12-23: "que sea más veloz… uno por uno", **subido a
  `develop`** ese día, no a `main`, sin migración). Medido con el arnés en las 161 consultas de la app, como supervisor y como vendedor: **3.381 →
  1.758 consultas a la base**, respuestas idénticas byte a byte (menos las horas de generación). No cambió ninguna cifra ni
  regla. Cómo funciona: `docs/PROYECTO.md` §4 "Velocidad".
  **Reglas nuevas:**
  - En un GET, el mismo SELECT se responde de memoria (`RecuerdaLecturas`). Cualquier escritura lo borra. Quien necesite
    volver a preguntar a propósito (esperar un candado) llama `DB::connection()->olvidarLecturas()`.
  - `Esquema::tabla/columna`, nunca `Schema::hasTable/hasColumn` en `app/` (cada uno es un viaje a la base).
  - Una lista de tarjetas no pide detalle tarjeta por tarjeta: se pide por página (`/inventario/detalle-tarjetas`).
  - En `onMounted`, no esperar tiendas o categorías si la pantalla no las necesita para pedir lo suyo.
  - `/tiendas`, `/productos/categorias`, `/roles` y `/reserva/info` se recuerdan 5 min en la app (`memoriaCatalogos.js`);
    guardar cualquier cosa desde ese aparato lo borra. Lo que cambie otra persona puede tardar esos 5 min en verse.
  **No probado contra MySQL real** (aquí no hay): la conexión (`ATTR_EMULATE_PREPARES`, 1 viaje por consulta en vez de 2)
  se vio contra un servidor falso. Si al subir algo sale raro con la base, poner `DB_EMULAR_PREPARES=false` en Render
  vuelve a lo de antes sin tocar código. **Subir primero el backend**; si la app llega antes, las tarjetas piden de a una
  como antes. Trampa de pruebas: SQLite toma una columna inexistente entre comillas como texto; `"pagos"."columna"` sí
  falla (así salió que la tabla `pagos` de `TestCase` no tenía `despacho_item_id`).
  Suite ese día: **1.948 pruebas, 0 fallos**.
- **Rendimiento** (`MEMORY.md §4, rendimiento`): la causa n.º 1 de la lentitud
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
- **Una sola variante de medidas para camas y otra para colchones** (usuario, 2026-12-30, **subido a `develop`** ese día, no a `main`, trae **migración**
  de datos `2026_12_31_000006`): "como a cada una se le puede poner su propio precio por su medida, no veo la necesidad de
  hacer todos esos". Detalle en `docs/PROYECTO.md` §6.5. **Una cama o colchón nuevo usa "Medidas camas" / "Medidas
  colchones"; no se crea un tipo por producto.** Decidido por el usuario: cada producto conserva solo las medidas que ya tenía,
  con su precio; las demás las pone él desde Gestionar. Por defecto mío (**falta confirmar**): "baul 1.40" de la Bethel queda
  como "1.40 x 1.90 con baúl"; el 1.00 x 1.80 del Sophia se conserva (la #4488 lo espera); la 1.80 deja de ofrecerse; el Protector
  de colchón también pasó; el Sofá cama Roma no (es el ancho del sofá). Simulado con una copia de producción: ningún precio,
  unidad ni valor del inventario cambió. "Empezar por las camas": los demás tipos repetidos (sofás, bases, "Oulet") siguen igual.
- **Cliente repetido en Nueva orden** (usuario, 2026-12-15, **subido a `main`** el 2026-12-17, sin migración). "Que revise si ya existe, le lance una alerta y una
  sugerencia; si está seguro de que es otro, continúa." Ya había un aviso, pero arriba del formulario
  (en el celular no se veía), Guardar no se detenía y solo encontraba datos escritos igual. Detalle en
  `docs/PROYECTO.md` §6.3. Por defecto mío (**falta confirmar**): con la misma cédula no hay "es otra
  persona" (no se puede repetir); un nombre solo *parecido* con cédulas distintas no avisa; si la
  revisión falla o tarda más de 8 s, se guarda igual; Clientes → Nuevo avisa pero no frena. No junta
  los repetidos que ya hay.
- **Registrar pago arranca vacío** (usuario, 2026-12-16, **subido a `main`** el 2026-12-17, sin migración, solo front). Venía con todo el
  saldo puesto y los vendedores lo mandaban así aunque el cliente hubiera pagado una parte. No volver a
  prellenarlo: para pagar todo está el botón "Usar saldo" (lo pidió él). Tampoco se sube solo al pasar a tarjeta. Debajo dice cuánto
  queda debiendo o si se pasa. Igual el abono de una entrega parcial; la última entrega sí viene con lo que falta.
- **Envío a un corregimiento o vereda** (usuario, 2026-12-15, **subido a `main`** el 2026-12-17, sin migración).
  En Nueva orden, Municipio tiene "Vereda u otro…": se escribe el lugar y, opcional, a qué municipio
  pertenece. Se guarda en la misma `ciudad_envio` como "Barcelona, Calarcá" (`DireccionColombia.vue`,
  prop `permite-otro`); `MunicipiosAlegra::municipio` usa lo que va después de la última coma para la
  factura. Sin municipio, el facturador tiene que escogerlo. La dirección de la factura sigue solo con
  la lista oficial (la DIAN no acepta otra cosa): no ponerle `permite-otro`.

- **Nota por parada en Despacho** (usuario, 2026-12-23, **subido a `develop`** ese día (8a52357c), no a `main`, trae **migración**
  `2026_12_26_000001_nota_por_parada_en_despacho_items`, solo agrega la columna). Pidió poner a cada
  entrega una nota opcional ("está paga con tarjeta", "llega a las 11 que la señora no está") y aprobó
  la propuesta: nota por parada, visible al conductor y en la hoja de ruta, no en los papeles del
  cliente; lo de "pagada con tarjeta" lo pone solo el sistema. De paso se corrigió (aprobado) que la
  lista del conductor mostraba "Cobra" en entregas parciales y sin el flete del viaje extra, y que
  Despacho llamaba "parcial" a la última entrega por contar productos. Detalle en `docs/PROYECTO.md` §6.9.

- **Burbuja de mensajes de las órdenes, tipo Messenger** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración): para que
  vendedor y supervisor se contesten sin ir a la orden, buscarla y bajar. "Al responderlo la bolita se va… o lo marque como
  leído"; es solo un atajo, el chat de la orden sigue igual. Detalle en `docs/PROYECTO.md` §6.1. **No se va hasta
  responder todos los chats o marcarlos leídos** (usuario, mismo día); verlos en la orden o en la campana no la quita, y vuelve
  con un mensaje nuevo. Por defecto mío (**falta confirmar**): una respuesta contesta todo lo anterior de esa orden; le sale a
  todo el que recibe avisos del chat y no a quien los apagó; borrar el aviso en la campana sí la quita; los mensajes de antes
  de estrenarla no salen.
  **Sigue igual:** si un vendedor escribe sin arrobar a nadie y ningún supervisor ha participado, a ninguno le llega.
  Trampa: `scale` sobre una caja ubicada con `transform: translate()` también achica el desplazamiento.

- **Fecha de entrega en la tarjeta de Órdenes** (usuario, 2026-12-23, **subido a `develop`** ese día, no a `main`, sin migración): "para no
  tener que entrar a cada una". Solo en **en espera** y **atrasadas**, que fue lo que pidió (detalle en
  `docs/PROYECTO.md` §6.1). Por defecto mío (**falta confirmar**): en una atrasada sale la fecha vencida más
  vieja, no la última de la orden.
  Mismo día (usuario: "un filtro por fecha de entrega… las que se entregan más rápido a las que menos, de las que
  están en espera o atrasadas"): el botón "Por entregar" pasó a ser **Fecha de entrega**, en los dos sentidos.
  Consecuencia: ya no salen ahí las de producción o listas que van al día (salen escogiendo el estado).

- **Teclado numérico y sin letras en los campos de números** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración, solo
  front). Directiva global `v-numero` (`utils/soloNumeros.js`); cómo usarla en `AGENT.md` §5. Por defecto mío (**falta
  confirmar**): la cédula deja hasta 3 letras al principio (pasaporte AB123456, V-12345678) y sigue con teclado numérico;
  con tipo de documento PP/PEP/DIE/NIT extranjero, letras libres y teclado normal. Libres a propósito: número de orden
  (R-1098), referencias de pago, número de factura, placa, serial, direcciones, medidas en texto, cantidad de la solicitud
  de compra ("2 cajas") y los buscadores. "Otros acordados" de la liquidación admite negativo. El anticipo de un mes en
  Bonificaciones pasó de `prompt()` a hoja propia. No probado en un celular real.

- **Apartados de la Reserva** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, trae
  **migración** `2026_12_29_000001_crear_secciones_de_la_reserva`, solo crea 2 tablas). Pidió nombrar las salas y el almacén
  donde hay reserva ("es para saber dónde están"), verlo por apartado y todo junto, con etiqueta, también en Prefabricados.
  Son solo ubicación: no tienen stock propio. Detalle en `docs/PROYECTO.md` §6.6. Por defecto mío (**falta confirmar**): se
  ubica por producto, no por tela ni medida (en Prefabricados sí por medida); lo que sale solo (surtido, traslado, entrega)
  baja primero de "Sin apartado" y después del apartado que más tenga; una sola lista para Terminados y Prefabricados; los
  crea y borra quien ve Prefabricados; en la Reserva "Apartado" (comprado sin entregar) pasó a decir "Reservado". Visto con
  datos de prueba en 390 px, claro y oscuro.
- **Flechas en las filas que se pasan de lado** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración, solo front): "cuando estoy
  en un computador… con el clic no puedo pasar, necesito flechitas". `FilaDesliza` en las 26 filas y tablas de 21 archivos;
  cómo usarlo en `AGENT.md` §5. Por defecto mío (**falta confirmar**): en el celular no salen (se desliza con el dedo); las
  filas de pastillas ya no muestran la barra gris, las tablas sí. `RestauracionView.vue` (sin uso) tiene un error de
  plantilla de antes. **Trampa:** un comentario que nombre `<script setup>` confunde a un script que inserte imports (pasó en
  `OrdenesView`: compiló y la fila quedó sin componente).

- **Los permisos van dentro de cada módulo** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, trae **2 migraciones** que solo agregan
  columnas a `usuarios` y dejan a cada uno con lo que ya podía: `2026_12_30_000001_edita_prefabricados_en_usuarios` y
  `2026_12_30_000002_inventario_es_un_modulo_con_sus_permisos`). "Si yo le activo el módulo de inventario, que me pregunte ahí
  mismo si le doy el permiso de editar los productos… lo mismo la reserva y los prefabricados". **Regla: un permiso nuevo de un
  módulo se pregunta adentro de ese módulo, no suelto ni en Delicados.** Inventario ya no lo ve todo el mundo: se prende
  (`acceso_inventario`) con editar (`edita_catalogo`) y crear (`crea_productos`) adentro; Reserva lleva `edita_reserva` y
  `edita_prefabricados`. Detalle en `docs/PROYECTO.md` §7. Por defecto mío (**falta confirmar**): Inventario lo traen de
  entrada todos los roles menos el conductor; los vendedores siguen pudiendo crear productos; editar en la Reserva es un
  permiso aparte, pero toca los mismos productos (el cambio se ve en Inventario y en lo que dice Elena); editar Prefabricados
  incluye crear y eliminar; a nadie se le quitó nada, hay que quitarlo a mano; eliminar uno a la venta, sus variantes y sus
  precios por medida siguen siendo de supervisor. De paso: crear un producto sin ser vendedor ni supervisor lo dejaba creado,
  sin tienda y con error; ahora quien no tiene tienda escoge en cuáles queda.

- **Pasar un prefabricado a otro producto** (usuario, 2026-12-24, **subido a `develop`** ese día, no a `main`, sin migración): a medio hacer un mueble no se
  parece al terminado y a veces se crea como nuevo uno que ya estaba. Detalle en `docs/PROYECTO.md` §6.6. Por defecto mío
  (**falta confirmar**): solo en los creados en Prefabricados (los que no se venden todavía); pasa todo el stock, no una parte;
  no viene marcado si se elimina o se deja (hay que escogerlo); con piezas en el taller o en Terminados solo se puede "Dejarlo".

- **Auditoría de seguridad completa** (usuario, 2026-12-24: "que sea super seguro… ve apuntando en un archivo las
  vulnerabilidades y para solucionarlas como un plan"). Plan en `docs/PLAN.md` §7. **Fase A hecha el 2026-12-26** (usuario:
  "Fase A completa"), **subida a `develop`** ese día, no a `main`, sin migración; cómo quedó en `docs/PROYECTO.md` §7 y §11. **De la fase B, hechos S8, S9,
  S10 y S13 el 2026-12-26** (inventario de otra tienda, devoluciones, sueldo propio y pagos a la vez), **subidos a `develop`** ese día, no a `main`, trae
  **migración** `2026_12_31_000001_clave_envio_en_pagos` (solo agrega la columna). Por defecto mío (**falta confirmar**): con
  Nómina tampoco se cambia lo propio, salvo que no haya nadie más con Nómina o sea el único super admin; un vendedor solo
  anota pagos en la caja de la orden, la compartida o la de donde trabaja hoy (antes la pantalla ofrecía todas).
  **Entrada y sesiones (S6 y S7) hechas el mismo día, subidas a `develop`**, no a `main`, trae **migración** `2026_12_31_000002_sesion_en_push_subscriptions`
  (solo agrega la columna); cómo quedó en `docs/PROYECTO.md` §7. Por defecto mío (**falta confirmar**): 5 fallos y esperas de
  1, 5, 15 y 30 minutos; la sesión se cierra a los 14 días sin uso, 7 para supervisores y quien maneja plata. Al subir,
  a quien lleve más de esos días sin entrar se le pide la contraseña.
  **Código para entrar (segundo paso, S7) hecho el mismo día, subido a `develop`**, no a `main`, trae **migración**
  `2026_12_31_000003_segundo_paso_al_entrar` (agrega 5 columnas a `usuarios` y crea `aparatos_confiables`); cómo quedó en
  `docs/PROYECTO.md` §7. **Obligatorio solo para los super admin** (dueño, 2026-12-28, **subido a `develop`** ese día, no a `main`, sin migración: los demás supervisores son
  personas mayores a las que instalar una app de códigos les queda muy difícil; no volver a proponérselo como obligatorio. El 26 había dicho
  supervisores y quien maneja plata). A cambio, cuando un supervisor o quien maneja plata entra desde un aparato nuevo les llega
  aviso a esa persona y a los super admin. Por defecto mío (**falta confirmar**): a los vendedores no se les avisa. Los primeros
  días saldrá un aviso por cada aparato donde vuelvan a entrar, porque ninguno es conocido todavía. Decidido el 26: con una app de códigos y códigos de respaldo; se vuelve a pedir cada 30 días en un
  aparato de confianza; 7 días de plazo y después no siguen sin activarlo. Por defecto mío (**falta confirmar**): con Google
  también se pide; los demás lo pueden activar si quieren; a quien se lo quitan por perder el celular no se le da otro plazo;
  una cuenta sin código ya no abre sola la de un supervisor que sí lo tiene. **Subir backend y front juntos**: con la app vieja,
  a quien ya lo activó le sale "Recarga la página". No probado con un celular real ni con Google Authenticator (los códigos
  sí cuadran con los de la norma RFC 6238). Trampa: una hoja que depende de la sesión se cierra sola cuando `fetchMe` la
  refresca al volver a la app (se perdían los códigos de respaldo a la vista): lo que se está usando se deja fijo.
  **"¿Cómo lo hago?" al activar el código** (usuario, 2026-12-28, "para que Margarita sepa cómo hacerlo", **subido a `develop`** ese día, no a `main`, sin migración, solo
  front): `docs/PROYECTO.md` §7. Los nombres de los botones de Google Authenticator van escritos a mano y no se vieron en un celular real.
  **Contraseña otra vez para lo grave (cierra S7) hecho el mismo día, subido a `develop`**, no a `main`, sin migración; cómo quedó en
  `docs/PROYECTO.md` §7. Pedido del usuario: roles, pagar nómina y cambiar correos. Por defecto mío (**falta confirmar**): vale
  15 minutos; "roles" incluye los permisos y la contraseña de otro, crear cuentas y quitarle a otro el código para entrar;
  "pagar nómina" incluye prestaciones, vacaciones, liquidaciones, adelantos y préstamos; pagar Bonificaciones y Finanzas
  **no** la piden. Quien entra siempre con Google necesita saber su contraseña del programa. Subir backend y front juntos.
  **Invitar con el correo real, hecho el mismo día, subido a `develop`**, no a `main`, trae **migración** `2026_12_31_000004_invitaciones_de_cuenta` (crea
  `invitaciones_cuenta` y agrega `usuarios.correo_confirmado_at`); cómo quedó en `docs/PROYECTO.md` §7. Pedido del usuario: muchas
  cuentas tienen correos inventados y quiere que cada uno entre con el suyo "sin borrar toda esa información". Por defecto mío
  (**falta confirmar**): también se acepta creando contraseña, sin Google; el enlace vence a los 7 días; quien maneja plata crea
  contraseña aunque entre con Google; invitar viene escogido al crear. **Google no estaba configurado en producción** ese día (ni la
  variable de Render ni la de Vercel): sin eso, la invitación sirve con contraseña. No probado con un correo ni un Google reales.
  **Todo lo de seguridad está en `main` desde el 2026-12-28** (PR #22, sin tag). Ese día la API dio 500 a todos unos minutos: en Render
  estaba puesta `MYSQL_ATTR_SSL_CA` sin haber probado el certificado. El usuario la borró y puso `DB_TLS=false`; así quedó, o sea que
  **la base va sin cifrar** (como antes). Para volver a cifrar: quitar `DB_TLS` a una hora sin ventas; el certificado, solo después de que
  `php artisan base:probar-certificado /etc/secrets/aiven-ca.pem` diga "Bien". Falta confirmar las 4 migraciones.
  Causa confirmada: el Secret File solo lo lee root y quien conecta es www-data (`Permission denied`). Arreglo **subido a `develop`** ese día, no a `main`, sin migración: si el archivo falta o no se puede leer, conecta
  cifrado sin comprobar, y `DB_TLS=false` le gana al certificado. **No volver a poner `MYSQL_ATTR_SSL_CA` hasta que esto esté en `main`.**
  Trampa: `base:probar-certificado` en el Shell corre como root: decía "Bien" con la API caída.
  **Los correos del sistema rebotan en Gmail** (visto el 2026-12-28 en Brevo: "Soft bounce", salen como
  `…@11383885.brevosend.com`): el remitente es un `@gmail.com` y Brevo lo cambia por una dirección suya. Les puede pasar a
  **todos** los correos (cotizaciones, órdenes, anexos), no solo a las invitaciones. Se arregla con `decasa.com.co` (en Hostinger,
  tienda en Shopify, sin buzones), autenticado en Brevo ese día, como remitente. **Trampa:** el respaldo diario se mandaba al mismo remitente;
  con uno sin buzón se perdía. Ahora va a `MAIL_REPLY_TO` (también las respuestas de los clientes) o a `RESPALDO_CORREO` (**subido a `develop`**
  ese día, no a `main`, sin migración). `MAIL_FROM_ADDRESS` ya se cambió en Render ese día: hasta que esto llegue a `main`, el respaldo de las 3 a. m. se pierde.
  **Invitar por WhatsApp** (usuario, 2026-12-28, **subido a `develop`** ese día, no a `main`, sin migración): por lo anterior y porque a los mayores se les hace más fácil. Por
  defecto mío (**falta confirmar**): con contraseña en vez de Google el correo queda "sin confirmar"; al crear un usuario nuevo sigue siendo por
  correo y el enlace de WhatsApp se saca después desde su ficha. Google funciona en producción y su app está publicada desde ese día.
  **Todo lo anterior de los correos y WhatsApp está en `main` desde el 2026-12-28** (PR #23) y `MAIL_REPLY_TO` / `MAIL_FROM_ADDRESS` están puestas en Render; falta el certificado de la base.
  **Entrada nueva y "Olvidé mi contraseña"** (usuario, 2026-12-28, **subido a `develop`** ese día, no a `main`, sin migración): `docs/PROYECTO.md` §7. Por defecto mío (**falta
  confirmar**): solo a correos confirmados, porque muchos son inventados (por los demás se avisa al super admin); 60 minutos; el botón dice
  "Entrar" (antes "Ingresar"). No probado con un correo real. Una pantalla nueva de antes de entrar va en `MarcoEntrada` y en `esLaEntrada` de App.vue.
  **Cada uno corrige sus datos en Configuración** (usuario, 2026-12-28, **subido a `develop`** ese día, no a `main`, trae **migración**
  `2026_12_31_000005_datos_personales_en_usuarios`, solo agrega 3 columnas): `docs/PROYECTO.md` §7. Por defecto mío (**falta confirmar**): se cambia
  de una, sin aprobación, y se le avisa al super admin si fue el nombre o el documento; agregué a quién llamar en una emergencia; la
  cuenta del banco **no** la cambia la persona (con una sesión ajena abierta le desviarían el pago).
  **Páginas `/sodege` y `/privacidad`** (usuario, 2026-12-28, **subido a `develop`** ese día, no a `main`, sin migración): Google las pide para publicar la app de
  "Entrar con Google". El texto de la política lo escribí yo con lo que el programa guarda de verdad; **falta** que el usuario
  ponga razón social y correo en Gestión → Documentos y que lo revise un abogado o el contador. Mientras tanto, Google queda
  "En prueba": solo entran los correos anotados como usuarios de prueba (máximo 100).
  **Enlaces y Excel (S12 y S16) hechos el mismo día, subidos a `develop`**, no a `main`, sin migración; cómo quedó en `docs/PROYECTO.md` §7. No
  probado con una subida real a Cloudinary: al subirlo, mirar en Render si sale `[archivo-ajeno]` con gente trabajando
  normal (sería una pantalla que manda un enlace no contemplado; `ARCHIVOS_SOLO_NUESTROS=false` lo suelta mientras tanto).
  **Trampa:** `parse_url` y el navegador no leen igual `https://otro.com\@res.cloudinary.com/…`: un enlace se compara entero,
  no por su dominio. En las pruebas, `cloud_name` vacío acepta cualquier https.
  **Cabeceras del navegador (S15) hechas el mismo día, subidas a `develop`**, no a `main`, sin migración; cómo quedaron en `docs/PROYECTO.md` §7. La
  política de contenido está **solo en aviso**; pasarla a bloquear una semana después de llegar a `main` (`PLAN.md` §7.3).
  Probada en Chrome **bloqueando**: todas las pantallas (menos Mis pasos) con respuestas vacías, foto de Cloudinary,
  Google, letras, workers y PDF, sin nada bloqueado de lo nuestro. **Trampa:** la mudanza del backend (`mudanza a Virginia`)
  tiene que cambiar también la política de `vercel.json`; si no, `vite build` falla a propósito. **Costos (S11) hecho el mismo día, subido a `develop`**, no a `main`, sin migración (`PROYECTO.md` §7). Decidido por el dueño: quien no tiene
  Costos ve **solo el precio de venta** (cotizador, chat y consultas; ya no sale "Usar fabricación"), y **todos los
  supervisores ven los costos** ahí aunque no tengan el módulo. Por defecto mío (**falta confirmar**): el ebanista también los
  ve; el cotizador es de quien tiene Nueva orden, Órdenes, Cotizaciones o Costos. Queda así a propósito: en un cambio sobre un
  producto del catálogo, el sugerido es catálogo + costo del cambio, y restando se saca ese costo. Subir backend y front
  juntos: con la app vieja abierta, al vendedor no le sale el resultado del cotizador hasta recargar. Falta el resto
  de la B, la C, la D y los pasos de los paneles. **Antes de subirla a `main` tiene que estar `RESPALDO_CLAVE` en Render, o deja de salir el respaldo.**
  Por defecto mío (**falta confirmar**): un supervisor sigue editando nombre, sueldo y tienda de otro supervisor (lo del
  sueldo es S10, fase B); el aviso de "te cambiaron la cuenta" se puede apagar como cualquier otro. Decisiones que faltan
  del dueño: §7.6.
  **Reglas:** una ruta nueva sin `permiso:`/`role:` tiene que revisar quién pregunta dentro del controlador (así se colaron
  la entrada de inventario a otra tienda y la lista de devoluciones); quien cambie correo o contraseña llama
  `Usuario::cortarAccesos`; quien cierre una sesión usa `SesionesAbiertas` (también quita sus avisos), nunca
  `tokens()->delete()` a secas; `costos_seed.sql` no lleva `usuarios`.
  Todo lo que crea un pago calcula el saldo **dentro** de la transacción con la orden bloqueada, nunca antes; para probarlo
  sin dos conexiones, meter el otro pago en `TransactionBeginning` (ver `RegistrarAnticipoTest`).
  **Trampas:** `PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false` a secas **no cifra** (la base iba en claro); las opciones de
  PDO se juntan con `+`, no con `...` (vuelve a numerar las llaves y PDO las ignora, sin error). `request()->ip()` en Render
  es la del intermediario, la misma para todos: no sirve para frenar a una persona. `navigator.serviceWorker.ready` no
  termina nunca si el service worker no se registró: dejaba "Cerrar sesión" sin hacer nada (arreglado).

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
- **Recontado 2026-10-09 (rama de garantías): 767 tests, 10 fallos preexistentes** (las mismas 6 clases).
- **Recontado 2026-10-10 (finanzas + prestaciones): 817 tests, 10 fallos preexistentes** (las mismas 6 clases).
- **2026-10-16: 871 tests, 0 fallos** (rama `claude/dual-profiles-persistence-61ee57`). Se
  arreglaron los 10: `APP_KEY` de prueba en `phpunit.xml`; `assertJsonPath(x, 6.0)` → `6`
  (PHP manda 6.0 como 6 en el JSON); esquemas a mano con columna duplicada o filas de
  `insert` con llaves distintas; AnularOrden con el grupo vacío (caso irreal). Y un **bug
  real de comisiones** en `TiendaReemplazo::pesosDelMes`: a quien llegaba trasladado y
  luego se iba a otra tienda el mismo mes se le restaban los días de la otra tienda (y
  dependía del orden de lectura); ahora solo se resta al equipo fijo. Desde aquí, **un
  fallo es nuevo**: ya no hay "preexistentes".
- Trampa MySQL vs SQLite (2026-10-10, 500 en `/finanzas/resumen`): `GROUP BY alias` en
  MySQL busca **primero una columna de las tablas** con ese nombre; SQLite usa el alias.
  `->selectRaw('… AS mes')->groupBy('mes')` con una tabla que tiene columna `mes`
  (`comision_anticipos`, `presupuestos_gasto`, `metas_tienda`…) revienta en producción
  (ONLY_FULL_GROUP_BY) y pasa en las pruebas. Agrupar por la expresión (`groupByRaw`).
- Rendimiento de Finanzas (2026-10-10): lo recordado por petición va con
  `Periodo::recordar` / `porMesRecordado`. Trampa: guardar sobre lo que haya al
  terminar de cargar, no sobre una copia de antes (lo que se carga recuerda cosas
  por dentro y se perdían). `Esquema` guarda en la caché solo los "sí existe"
  (llave con la versión de las migraciones). Resumen: 55 → ~26 consultas.
  2026-10-13 (con nómina sembrada, ~1.200 pagos sin costo congelado): `CostoEmpleador`
  recuerda los conceptos por trabajador + porcentajes vigentes + excepciones (dePago
  2,4 s → 0,4 s), `Periodo::repartir` sin Carbon (fuzz de 20.000 rangos idéntico; Carbon
  3 da días float: dividir por float), nómina en una sola lectura, `Configuracion::valor`
  trae las 3 claves de Finanzas en un viaje, el resumen trae la serie de 12 meses
  (`?serie=1`) y el front pinta lo último visto mientras recarga (`utils/memoriaFinanzas`,
  solo memoria; Gastos y "Próximos pagos" nunca con datos viejos: tienen botón Pagar).
  Queda ~45 consultas × 200 ms: **lo que falta es terminar la mudanza a Virginia**
  (vercel.json sigue apuntando a `decasa-api-b91v`, Oregón).
  2026-10-28 (rama `claude/finance-module-optimization-2ae343`, **sin subir**, sin
  migración; queja: "se demora demasiado cargando"): medido en un proceso nuevo (como
  Render: los estáticos se pierden en cada petición) eran resumen 50, flujo 48,
  calendario 63. **Prestaciones::vencimientos** volvía a cargar trabajadores y ciclos
  (~9 consultas) por CADA vencimiento en la ventana: de diciembre a febrero (prima,
  intereses, cesantías) el resumen y el flujo sumaban ~27 de más. Ahora lo sin pagar se
  arma una vez y Finanzas pasa lo ya cargado (`FuenteNomina::sinPagar`). Además: las 4
  sumas de caja de comisiones en un UNION ALL, garantías 5 → 2 consultas, lo vendido se
  carga 24 meses de una (la proyección pedía 24 y volvía a consultar) y la cartera por
  antigüedad sin Carbon. Quedó resumen 44, flujo 36, calendario 36; prueba diferencial
  idéntica byte a byte en 9 endpoints (con nómina, garantías, anticipos/abonos,
  reembolsos y prestaciones sembrados: el script de siembra estaba en el scratchpad).
  El PHP (sin la base) es ~1,5 s del resumen; la mitad es `CostoEmpleador::dePago` de
  los pagos viejos sin costo congelado.
  **Última foto en el servidor** (mismo día, pedido del dueño: "que Finanzas se pinte al
  instante y se actualice por detrás"): cada cálculo de resumen, resultados, flujo,
  calendario, proyección, por tienda y por canal deja su copia en la caché
  (`Services/Finanzas/UltimaFoto`, 40 días) y `?foto=1` la devuelve sin calcular (2
  consultas: las de la sesión). La pantalla, si no tiene nada en memoria, pide la foto y
  lo nuevo a la vez, pinta la foto atenuada con "Cifras de las 3:40 p. m. · actualizando…"
  (`FotoAviso.vue`) y la cambia cuando llega lo nuevo. **La foto del resumen va sin
  `proximos`** (botón Pagar) y Gastos no tiene foto, por lo mismo. La foto vive en el
  servidor, nunca en el aparato. Si se agrega otra pantalla pesada: `conFoto()` en
  FinanzasController + `getFoto()` en la pantalla.
- **La suite completa moría a la mitad** (2026-12-21, "Maximum execution time of 120 seconds" o "Premature end of PHP process" en una prueba cualquiera): un PDF o correo deja `set_time_limit(120)` y en un solo proceso ese reloj mataba lo que corriera dos minutos después (pasaba solo con la máquina ocupada). Desde ese día `TestCase::tearDown` pone `set_time_limit(0)` en cada prueba. Suite ese día: 1.777 pruebas, 0 fallos.
- Trampa SQLite: Eloquent guarda las fechas como `Y-m-d H:i:s`; comparar columnas de fecha con `whereDate`, no con `where(fecha, "<=", "Y-m-d")`.
- **Trampa (2026-10-10): Finanzas daba 502 en producción** recién subido. Los pagos de nómina de
  antes de la migración no traen el costo congelado y `CostoEmpleador::dePago` buscaba trabajador y
  excepciones pago por pago: ~5.000 consultas en /finanzas/resumen. Con la base de `medir.sh` no se
  veía porque **no tiene nómina**: para medir Finanzas, sembrar `nomina_sueldos`, trabajadores con
  `nomina_sueldo_id` y ~1.000 `nomina_pagos` sin `costo_empleador_detalle`. Arreglo: `with(
  CostoEmpleador::relacionesDePago())` en toda lista de pagos que llame `dePago`, y cada fuente "por
  mes" se carga una vez por petición (`Periodo::porMesRecordado` / `recordar`, `App\Support\Esquema`).
  Prueba diferencial: respuestas idénticas byte a byte.
- Trampa (2026-10-10): `php -r` con `preg_replace` desde Git Bash rompe los `$` y, si el
  patrón falla, `file_put_contents` escribe vacío: así se vació `UsuarioController.php`
  (se restauró con `git checkout`). Para cambiar código, usar la herramienta Edit.
- Herramientas instaladas el 2026-10-08 (skills, graphify, claude-security): ver `AGENT.md` §9.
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
- Trampa (2026-10-08): en `wa_seguimientos`/`ig_seguimientos` el índice único incluye
  `referencia`, y en MySQL dos NULL no chocan: con `referencia = NULL` cada llamada creaba
  otra fila (un cliente con 3 productos recibía 3 recordatorios). Los seguimientos de "uno
  por cliente" usan referencia fija (`carrito`, `interes`). Y nunca programar a 24 h exactas:
  la ventana de WhatsApp/IG ya cerró y se descarta (se usan 20 h).
- Lección de la auditoría: antes de tocar un bot, contrastar **cada dato que le dice al
  cliente** con su dueño en el sistema (catálogos, sedes, categorías, precios, juegos).

- **Horario de cada tienda en Ajustes** (usuario, 2026-12-12, **sin subir**, sin migración, solo front). Un solo apartado
  (usuario: "no 2 para lo mismo"): en "Horario de atención", pastillas General + cada tienda; la tienda usa el general o
  el suyo (`HorarioAtencionPanel.vue`). Ya existía
  la columna `tiendas.horario` (2026-12-10) pero solo se editaba escondida en Tiendas. Al pasar a "Su propio
  horario" arranca con el general. Lo leen Herramientas y, cuando se conecten, los agentes.

- **Listas de fabricación en Gestión** (usuario, 2026-12-12, **sin subir**, sin migración). Lo que se escoge en los
  selects de lo personalizado/diseño nuevo (material, patas, estructura…, de `specsConfig.js`) se cambia en Gestión →
  Ajustes → Listas de fabricación (`ListasFabricacionPanel.vue`, `configuracion.opciones_fabricacion`). Por defecto
  mío (**falta confirmar**): solo los selects (los campos de texto siguen libres); cada lista deja al menos una opción.
  **Un select nuevo en `specsConfig.js` sale solo en Gestión** (`LISTAS_FABRICACION` se arma de los templates).
  Mismo día: en comedor y mesa el material es **base + cubierta** (pueden ser distintos). Para partir otro campo así,
  ponerle `antes: 'clave_vieja'` a los nuevos (Gestión hereda la lista vieja) y la etiqueta en los mapas de
  OrdenDetalle, resumenParaFirma, ProduccionView y los PDF.
  Mismo día (usuario: "que se pueda poner otro"): esas listas son pastillas + "Otro…" (`CampoOpciones.vue`) en vez del
  select/ComboInput; para una lista corta de especificaciones, usar ese componente.

- **Gestión ayuda a los otros módulos: 5 mejoras** (usuario, 2026-12-14: "hazlo en el orden que me dijiste", **sin
  subir**, sin migración). Detalle en `docs/PROYECTO.md` §6.19.
  1. **Calendario del negocio** (`CalendarioNegocio`): fecha prometida, citas, visitas y rutas avisan si caen en un
     día que no se abre; citas/visitas/rutas piden "Programar igual"; los avisos de la mañana no salen ese día.
  2. **Pasos y días por mueble** (`PlantillasTaller`): Producción los trae marcados y Nueva orden dice para cuándo
     alcanza el taller.
  3. **Cerrar una tienda** con asistente: pasa a su gente (traslado en Bonificaciones) y manda a Traslado el stock.
  4. **Módulo apagado de verdad**: ni pantalla, ni avisos, ni tareas.
  5. **"De Costos"** en las listas de material.

  Por defecto mío (**falta confirmar**):
  - la fecha prometida de la orden solo avisa, no frena;
  - la espera del taller se mide con 4 semanas;
  - al cerrar una tienda, el stock no se mueve solo;
  - Bonificaciones sigue calculando con el módulo apagado.

  Trampa: en un `<input type="number" v-model>` Vue guarda un número, y `.trim()` revienta. Usar `String(v ?? '')`.

## 6. Trampas conocidas

- **"Busco al cliente en Producción, me lo recomienda y no aparece"** (usuario, 2026-12-29, **subido a `develop`** el 2026-12-30, no a `main`, sin migración).
  La pantalla recuerda sus filtros (paso, estado, tienda, "Por entregar") y la búsqueda miraba solo adentro de ellos; lo
  recomendado sale de todo el taller. El paso escogido ni siquiera prendía el punto de "Filtros". Arreglo en
  `docs/PROYECTO.md` §6.8. Por defecto mío (**falta confirmar**): los filtros no se quitan solos al buscar; si ahí no
  está, se muestra lo de todo Producción con un aviso. **Regla: lo que recomienda un buscador tiene que aparecer al
  escogerlo** (prueba en `CargaDeTrabajoTest`).
  **Segunda vuelta** (usuario, 2026-12-30: "sí, arréglalas", **subido a `develop`** ese día, no a `main`, sin migración): lo mismo en Órdenes,
  Inventario, Reserva y Clientes, con una pieza común (`docs/PROYECTO.md` §5b). Por defecto mío (**falta confirmar**): en
  Inventario no se cambia de tienda.
  **Tercera vuelta** (usuario, 2026-12-30: "sí, revísalas", **subido a `develop`** ese día, no a `main`, sin migración): lo mismo en Cotizaciones, Compras
  (historial), Despacho (historial, por conductor) y Trabajadores; Consultas no tiene buscador. De paso salieron tres fallas:
  Cotizaciones solo traía **las 20 más recientes** (una más vieja no salía ni buscándola); su pestaña Convertidas estaba siempre
  vacía (una convertida ya es una orden); y en Trabajadores los filtros de tienda y estado no filtraban. Por defecto mío
  (**falta confirmar**): pestaña "Todas" en Cotizaciones; una convertida se abre como orden; en Trabajadores la tienda es la de
  la ficha. **Trampa:** una lista paginada del servidor nunca se filtra en la pantalla: solo mira la primera página.

- **"La pantalla no carga ni recargando" tras un despliegue** (usuario, 2026-12-28, **subido a `develop`** ese día, no a `main`, solo front). Los archivos
  daban 404 en su navegador y 200 en Vercel: Vercel contesta también los **404** de `/assets/` con
  `Cache-Control: immutable` de un año (la cabecera de `vercel.json` no distingue el estado), así que quien pidió uno en medio
  del cambio de versión se quedaba con el error. Arreglo en `public/sw.js` (`decasa-v22`): si un archivo de `/assets/`
  falla, lo vuelve a pedir con `cache: 'reload'`. Reproducido y probado en Chrome sin ventana (el panel de la app no admite
  service workers). A mano, sin cerrar sesión: F12 → clic derecho en recargar → "Vaciar caché y volver a cargar".

- **Órdenes volvía arriba al salir de una orden** (usuario, 2026-12-23, **subido a `develop`** ese día, sin migración, solo front). La
  restauración ya existía pero nunca corrió: `let dondeIba` estaba dentro de `<script setup>`, que nace de nuevo en cada
  montaje. **Lo que tenga que sobrevivir a la pantalla va en un `<script>` normal aparte (o en un módulo), no en el setup.**
  Ahora la lista vuelve a la misma altura con lo ya cargado y se pone al día por debajo (varios bloques si bajó más de 200;
  el servidor da máximo 200). El sitio se apunta en `onBeforeRouteLeave`, y `seVolvioAtras()` / `pantallaAnterior()` se
  saben antes de montar (`router.afterEach`). También si la app se recargó dentro de la orden (sessionStorage). Por defecto
  mío (**falta confirmar**): regresar de la orden tocando Órdenes en la barra también vuelve al sitio; desde otra pantalla
  por el menú, arranca arriba. Trampa de pruebas: con el panel del navegador escondido casi no hay cuadros y el scroll
  infinito no carga; usar Chrome headless.
  **Segunda vuelta (mismo día, subida a `develop`, solo front):** "como que se me sube un poco". Guardar la altura en píxeles no
  alcanza: una venta nueva arriba o la marca de mensajes sin leer (llega después y hace más alta la tarjeta) corrían la
  lista ~145 px. Ahora `composables/useMismoSitio.js` recuerda QUÉ tarjetas se veían y en qué punto de la pantalla y las
  sostiene ahí hasta que la persona toque algo; también al refrescarse sola. Para otra lista: `data-sitio` en cada tarjeta
  y `[overflow-anchor:none]` en la raíz. **Probar scroll con tarjetas de alturas distintas**: con todas iguales no se ve.

- **La Reserva muestra quién tiene apartado cada producto** (usuario, 2026-12-22, **sin subir**, sin migración: "ver los
  reservados como las órdenes donde están reservados, como en inventario"). "Reservado" de cada tarjeta abre la misma
  lista de Inventario (`components/inventario/FilasApartado.vue`). **En la fábrica también apartan los surtidos
  pendientes** (hasta que la tienda acepta, rechaza o se cancela): `GET /inventario/{id}/reservas` ahora trae
  `surtidos` (en la fábrica o en "todas") y quien tiene `acceso_reserva` ve el detalle de la fábrica aunque no sea su
  tienda. Antes Inventario contaba lo de un surtido como "apartado sin orden" (los descuadres del servidor ya lo
  contaban bien). En la Reserva, lo que no sostiene ni orden ni surtido manda al supervisor a Inventario → Descuadres.

- **"Todas las tiendas" sumaba las tiendas cerradas** (usuario, 2026-12-22, **en `develop`** ese día (097ea9a0), no en `main`, sin migración: "5 sofás,
  Unicentro 1, 5 disponibles… ¿dónde están los otros 4?"). El total de cada producto (`inventarioTodas`) sumaba el
  inventario de todas las tiendas, también las cerradas; "En cada tienda", el total de la categoría y la plata solo
  las abiertas. Lo de una cerrada no se veía ni se podía mover (Traslado solo lista tiendas abiertas: `/tiendas`).
  Ahora el total, los filtros y el orden cuentan solo tiendas abiertas (también tallas/telas y medidas en la vista
  global) y la tarjeta dice aparte "En tiendas cerradas" (`en_cerradas`). **Un total de stock nuevo va con
  `tiendas.activa`.** Revisado en producción (solo lectura, ese día): solo Circunvalar está cerrada (27 ago) y tiene
  109 unidades de 66 productos, ninguna apartada. Mismo día (usuario: "sí, agrégalo"): Traslado ofrece al supervisor
  las tiendas cerradas como **origen** (`GET /tiendas?con_cerradas=1`, cada una con `activa`) y el servidor no deja
  mandar **a** una cerrada (422). La tarjeta de Inventario lleva "Pasarlo con Traslado". De paso: "Cerrar tienda" de
  Gestión mandaba a Traslado con `?origen=` de la tienda ya cerrada y abría vacío; ahora la trae escogida. Falta que
  alguien decida, mueble por mueble, a qué tienda pasarlos o darles salida.

- **Un módulo nuevo va también en Gestión → Módulos** (usuario, 2026-12-12: "no aparecen todos"). La lista sale de la
  tabla `modulos`, llenada una vez el 2026-09-12; lo que se hizo después no salía (Carga de trabajo, Fact. electrónica)
  y la fila "facturacion" era de la Facturación vieja (quitada el 2026-11-14). Arreglado con la **migración**
  `2026_12_12_000002_modulos_que_faltaban_en_gestion` (agrega `carga-trabajo`, la fila `facturacion` pasa a la
  electrónica, "Comisiones" → "Bonificaciones" solo si seguía con el nombre de fábrica) y `modulo:` en el Inicio
  (`DashboardView` CATALOGO) y el menú (`App.vue`). Gestión no se apaga ("Siempre"; el servidor la deja prendida).
  **Para un módulo nuevo:** una migración que inserte su fila en `modulos` + `modulo: 'clave'` en el Inicio y en
  `NAV_EXTRAS`; si su icono no está en `constants/iconos.js`, agregarlo.

- **Un módulo tiene una sola clave y un solo nombre para todos los roles** (usuario, 2026-12-21, **sin subir**, trae
  **migración** `2026_12_21_000001_reserva_es_un_solo_modulo`). La Reserva salía como "Fábrica" (clave `fabrica`) a
  quien no es supervisor y como "Reserva" al supervisor: eran dos filas en Gestión → Módulos para la misma pantalla.
  Ahora todo usa `reserva`; la migración junta las filas (si alguna estaba prendida, queda prendida; respeta el nombre
  que puso la empresa) y quita la de `fabrica`. No volver a darle a un rol otra clave para la misma pantalla: si un rol
  lo ve en otro orden, se repite el acceso con la misma clave (como en `DashboardView` CATALOGO).

- **Tela paso a paso con `EscogerTela`** (usuario, 2026-12-22, en `develop` lo de Reserva/Surtir/Producir; lo de abajo **sin subir**; sin migración, solo front: "en móvil aparece abajo y
  no se ve nada"). El `ComboInput` cuelga su lista debajo del campo; dentro de una hoja inferior, en el celular, queda fuera de la
  pantalla. Reserva (nueva variante), Surtir (especificaciones) y Producir (nueva tela) usan ahora `components/common/EscogerTela.vue`:
  marca → tela → color con `ListaEscoger` y foto del color. `claves` dice cómo se llaman los campos de cada pantalla; con
  `marcaManual`… "Otro" deja 'Otro' y lo escrito va aparte (Reserva); sin ellos lo escrito va en el mismo campo. Surtir ya no ofrece
  tipos de tela sin escoger marca. Mismo día (usuario: "busca dónde más hay selectores así feos"), **sin subir**: `TelaPicker`
  (Nueva orden, Editar orden, formulario de producto) también usa `EscogerTela`, con `fuente` (solo telas con metros) y
  `detalleColor` ("12 m libres"); las listas de resultados de garantía (otro producto), Editar orden (cambiar producto), mueble
  único de Nueva orden, material de Consultas y producto de Surtir ya no flotan (`absolute`): salen dentro de la hoja. `ComboInput`
  ahora es `fixed`, abre hacia arriba si abajo no cabe (mira `visualViewport`, por el teclado) y tiene campo y renglones más grandes.
  **Una lista de resultados nueva va dentro del flujo, no `absolute`.** Grupo 2 (mismo día, **sin subir**): ya no hay `<datalist>`;
  Telas (tipo, referencia, proveedor), categoría de Costos (ficha nueva, ficha, pasar a inventario), sección de Herramientas y
  marca/tipo del catálogo de telas usan `components/common/CampoSugerencias.vue` (texto libre + pastillas filtradas debajo, hasta 8).
  En el catálogo de telas los colores que ya existen salen como "Ya tiene:" (solo se miran: ahí se agregan colores nuevos).
  **Para sugerir valores existentes, `CampoSugerencias`; nunca `<datalist>`.** Grupo 3 (mismo día, **sin subir**): los `<select>` (153 en 40 pantallas) tienen
  un solo cuadro en `main.css`, sin capa para ganarle a las clases de cada pantalla: borde gris 300, esquinas 10 px, alto mínimo 40 px
  (32 px con `text-xs`), anillo azul al enfocar, apagado si está deshabilitado; en oscuro, borde azul al enfocar. **Un select nuevo no
  necesita clases de borde, esquinas ni foco**: solo ancho, padding y tamaño de letra.
- **Lista con buscador en vez de `<select>`** (usuario, 2026-12-09, **subido a `main`** ese día, sin migración: "algo más bonito
  que un select todo feo, una lista con buscador"). `components/common/ListaEscoger.vue` (v-model, opciones
  `{ id, nombre, detalle?, foto?, chip?, chipTono?, buscar? }`; el buscador sale con más de 5; sin tildes; Enter
  escoge la primera). Puesta en los tres "reemplazar por…" de variantes (tarjeta de Inventario, Configuración de
  variantes, quitar tipo en Gestionar); ahí la tarjeta marcada queda resaltada (`bg-blue-50`) y la lista va debajo,
  fuera del `<label>`. El uso de una variante (`/variantes/{id}/uso`) ahora manda `foto_url` y `stock` de las otras.
  Para una decisión con cuidado entre varias cosas, usar esta lista, no un `<select>`. Vista en el navegador con
  servidor falso (390 px, claro y oscuro) salvo la hoja de la tarjeta de Inventario.
  **Se desbordaba** (usuario, 2026-12-10, **subido a `main`** ese día, solo front): la hoja se salía por la derecha en el celular.
  Causa: un `<fieldset>` toma de ancho mínimo su texto más largo (`min-width: min-content`), así que un
  `truncate` adentro no corta y empuja todo (medido: 479 px en una pantalla de 375). Arreglo: `min-w-0` en los
  tres `<fieldset>` y en la lista; los nombres y detalles largos bajan a dos renglones (`line-clamp-2`) en vez
  de cortarse. **Todo `<fieldset>` con texto largo adentro lleva `min-w-0`.**

- **Ningún `confirm()` del navegador** (usuario, 2026-12-09, **subido a `main`** ese día, sin migración, solo front: "cámbiala
  por una propia dependiendo de lo que se haga"). Los 72 que había (borrar, descartar cambios, pagar nómina,
  cerrar mes, cambiar número de orden…) pasaron a `confirmar(texto, { boton, tono, titulo? })` de
  `composables/useConfirmar.js`, una sola hoja en App.vue (`HojaConfirmar.vue`, z-[90], Escape cancela).
  La pregunta del principio del texto sale de título; cada llamada dice su botón ("Eliminar", "Marcar
  pagados"…) y su color. La hoja propia de pagar de Bonificaciones (`pedirConfirmacion`) se dejó como estaba.
  Trampa: en `ReglasComisionView` ya existía una variable `confirmar` (se importa como `pedirConfirmar`).
  Visto en el navegador con servidor falso (390 px, claro y oscuro); las 72 pantallas no se abrieron una por una.
  **2026-12-21 (usuario, sin subir):** "Borrar todas" de la campana salía con la pregunta DETRÁS del panel (hoja en
  z-[90], panel de avisos en z-[110]). La hoja ahora va en **z-[180]**: encima de avisos (110), personalizar barra y
  recortar video (120) y visor de fotos (150); solo toasts y la carga (200) van más arriba. **Un panel nuevo que
  pueda llamar `confirmar()` va por debajo de 180.**

- **"?" en el PDF o la imagen de la orden** (usuario, 2026-12-03, **subido a `main`** ese día, sin migración). Los PDF en
  Helvetica (orden, cotización, entregas, ruta, surtido, nómina) solo tienen Windows-1252: el menos de los
  descuentos (−), la flecha del cambio de tela ("Azul → Rojo"), ✓, ≈ y los emojis de notas o nombres salían como
  "?" (probado con un PDF real leído de vuelta con pdfjs). Arreglo sin cambiar la letra (DejaVu es más ancha y
  movería el "cabe en una hoja"): `App\Support\TextoPdf::limpiar` cambia cada uno por uno que sí existe (- > Sí ~)
  y quita los emojis. **Todo PDF nuevo en Helvetica se arma con `TextoPdf::vista(...)`, no con `Pdf::loadView`.**
  Los anexos y la declaración usan DejaVu Sans y no pasan por ahí. Mismo día: el PDF de la orden y el de la
  cotización dicen la promoción de cada producto, los descuentos por producto con % y, bajo el total, el
  "Descuento total" en pesos y %.

- **Doble carga: un círculo con la S encima** (usuario, 2026-11-30, **subido a `main`** ese día, solo front). Una
  pantalla con su propio círculo (`border-… rounded-full animate-spin`) no le avisa a la S global
  (`CargandoS` en App.vue), que aparece encima a los 300 ms. Se cambiaron los 55 círculos que
  quedaban (Nómina, Compras, Gestión, Proveedores, Encargos, catálogos, modales…) por `IconoS`,
  que registra la carga y calla la global. **Toda carga nueva, también la de un botón "Guardando…",
  va con `IconoS` (o `AppSpinner`), nunca con un círculo ni un ícono con `animate-spin`.**
  2026-12-01 (**subido a `main`** ese día): lo mismo pasaba con los bloques grises que parpadean (`animate-pulse`) y
  los textos "Cargando…" en lugar de una lista: tampoco callan la global. Se cambiaron 28 (Caja,
  Cotizaciones, Cartera, Atrasos, Despacho, movimientos de Inventario/Reserva…). Quedan "Cargando…"
  solo como nombre provisional en un título o texto de un botón. Revisado en Chrome sin backend
  (servidor falso que tarda 60 s): las 44 pantallas muestran una sola carga. Las pestañas internas
  (Nómina → Prestaciones…) no se pudieron probar así porque la pantalla no aparece sin datos.

- **Nueva orden en blanco al seguir la orden a medio hacer** (2026-10-27, consola:
  `Cannot read properties of null (reading 'trim')` en NuevaOrdenView). Laravel convierte `''`
  en `null` en todo lo que recibe (`ConvertEmptyStringsToNull`, y `TrimStrings` recorta): el
  respaldo en la cuenta (`PUT /borradores-en-curso`, del 2026-10-22) guardaba notas, motivo y
  dirección como null, y al recuperarlo `resumenOrden` y `DireccionColombia` hacían `.trim()`.
  Arreglo: esa ruta queda fuera de los dos middleware (`bootstrap/app.php`) y la pantalla
  repara los respaldos viejos al restaurar (`sinNulos`). Para guardar JSON "tal cual" que
  manda el front, recordar estos dos middleware.

- **Modo oscuro rediseñado** (usuario, 2026-12-03, **subido a `main`** ese día, sin migración, solo front, rama
  `claude/dark-mode-design-e4a11c`). Queja: "parece que se hizo a la ligera, el logo se pierde, para alguien con
  problemas de los ojos no se lee". Antes solo se oscurecían grises y blanco: el fondo era azul marino (el logo es
  azul marino y se perdía), el gris 400 de fechas/tienda/vendedor daba 1,9:1, los chips y avisos `*-50/100` quedaban
  como parches claros y los textos `*-700/800` oscuros sobre oscuro; la pestaña activa era igual a su pastilla.
  Ahora: neutros grafito (fondo `#111214`, tarjeta `#1c1d21`), la escala de cada color se voltea (tintes =
  el color transparente, textos = el tono 200/300), rellenos sólidos 500 bajan a 600, el logo lleva un filo claro
  (`.logo-app`), barra del celular (`theme-color`) oscura y sin destello blanco al abrir. Todo sale de
  `scripts/generar-tema.mjs` (antes `generar-modo-oscuro.mjs`) → `src/assets/modo-oscuro.css` (no editar el .css; volver a correr el script).
  **Arreglos de paso:** la firma (lienzo y foto) se pintaba oscura con tinta oscura y no se veía: los lienzos e
  imágenes `bg-white` y la clase `papel` siguen blancos; las etiquetas `.label`/`.campo-label` de Nueva orden y la
  entrega eran gris oscuro a mano. Se quitó el modo oscuro propio de Bonificaciones (ya lo cubre lo general).
  Visto con servidor falso en 390 px (Inicio, Órdenes, Nueva orden, Configuración, notificaciones; claro sin
  cambios). No revisadas una por una las ~50 pantallas: si alguna se ve rara en oscuro, casi siempre es un color
  escrito a mano en su `<style>`.

- **La manito en todo lo que se toca** (usuario, 2026-12-03, **subido a `main`** ese día, solo front). Tailwind 4 les quitó
  `cursor: pointer` a los botones (quedan con la flecha). Arreglo global en `src/assets/main.css` (`@layer base`:
  botones, enlaces, `role="button|switch|tab"`, casillas, selects, labels de casillas; deshabilitado =
  `not-allowed`). Un `div`/`tr`/`img` con `@click` no lo alcanza la regla: **lleva `cursor-pointer` en su clase**
  (se pusieron los que faltaban: interruptores de Nueva orden y Surtir, tarjeta de Despacho, visor del catálogo,
  video). Los fondos oscuros de los modales no llevan manito.
- **"El aviso del día de pago llegó el 26"** (2026-10-26, **subido a `main`** ese día, commit ea01cf8, sin migración). En
  producción el aviso se creó el 20 a las 6:36 a. m.: el sistema avisó a tiempo. El push
  salía sin vencimiento (el servidor de Google/Apple lo guarda hasta 4 semanas y lo entrega
  cuando el celular o el navegador vuelve) y el título decía "Hoy se pagan…". Ahora el push
  vence a los 2 días (`PushService::VENCE_EN_SEGUNDOS`, todos los avisos; la campana los
  guarda igual) y el título lleva la fecha ("Día de pago (20 de octubre): …"). Antes de
  culpar a la tarea de las 6:30, mirar `notificaciones.created_at`. Daniela (supervisora)
  no tiene celular registrado para push.

- **Configuración por secciones** (usuario, 2026-12-03, **subido a `main`** ese día, sin migración, solo front: "un buen
  módulo de configuración profesional"). `PerfilView` (el engrane, ruta `/perfil`) ya no es una columna
  larga: Mi cuenta, Notificaciones (avisos en este aparato + urgentes + resumen del día), Apariencia, Mi
  firma, Varios perfiles, Seguridad. Celular: lista que abre cada sección con volver; PC (≥640 px): menú a
  la izquierda. La sección vive en la pantalla, no en la dirección (App.vue remonta la página al cambiar
  la dirección y se perdería lo escrito); `?seccion=notificaciones` abre directo. No cambió ninguna lógica.
  Una opción nueva de la persona va como sección o dentro de una, no suelta.
- **Avisos que se repiten: uno por uno o resumen del día** (usuario, 2026-12-03, **subido a `main`** ese día, trae
  **migración** `2026_12_03_000001_notificaciones_en_resumen_en_usuarios`, solo agrega columna JSON; rama
  `claude/notificaciones-repetitivas-personalizables-dff7f7`). "Las atrasadas me llegan una por una y me
  molesta mucho": cada persona escoge por tipo (Perfil → Avisos que se repiten, o Trabajadores) si siguen
  uno por uno (de fábrica, nada cambia) o un aviso al día con la lista de órdenes desplegable y "Ir a la
  orden". Tipos: atrasados, entregas de hoy, próximas, rutas atrasadas, cotizaciones, citas/visitas.
  Detalle en `docs/PROYECTO.md` §8. Por defecto mío (**falta confirmar**): en resumen la lista de atrasados
  trae TODO lo que sigue atrasado cada día (no solo lo nuevo); con una sola cosa llega el aviso normal; lo
  marcado a mano en Producción sigue suelto. **Una tarea diaria nueva que mande un aviso por cosa: correrla
  dentro de `NotificacionService::agrupando()` y agregar su tipo a `TiposNotificacion::RESUMIBLES`.**
  Mismo día (usuario, **sin subir**): en Trabajadores la opción va dentro de cada grupo prendido (no suelta
  abajo). Ojo, el usuario confundía "productos atrasados" con "rutas atrasadas": un supervisor recibe los dos
  (los atrasados le llegan a todos los supervisores con `usuario_id = null`); las descripciones ya lo dicen.
- **Avisos urgentes: menciones del chat y escogidos por persona** (2026-11-17, **sin subir**, trae
  **migración** `2026_11_18_000001_notificaciones_urgentes_en_usuarios`, solo agrega columna JSON;
  rama `claude/urgent-order-chat-messages-895aa8`). Pedido del usuario: que cuando arroban a alguien
  en el chat de una orden sea urgente (rojo, fijado hasta que lo ve o lo borra) y que cada uno desde
  su perfil y los supervisores escojan qué avisos le llegan urgentes, de los que tiene activos y le
  llegan por su rol. Detalle en `docs/PROYECTO.md` §8. Por defecto mío (**falta confirmar**): solo
  agrega urgencia (lo de plata sigue urgente siempre, nadie lo quita); la persona no apaga avisos desde
  su perfil (sigue siendo del supervisor); "Leer todas" ya no marca las urgentes; tener el chat de la
  orden a la vista las da por vistas. Un grupo nuevo en `TiposNotificacion` hay que agregarlo también
  a `leLlegaPorRol` (si no, se ofrece a todos). No visto en el navegador.

- **Firma remota en bucle: "la orden cambió"** (2026-11-23, **subido a `main`** ese día, commit 91d26ca3, sin migración; lo del anticipo de abajo, **sin subir**). Con el
  5 % de efectivo (descuento condicionado) y el anticipo con tarjeta/Addi/otro, Nueva orden seguía
  mostrando el total con descuento y se lo mandaba al cliente; `OrdenController::store` no lo da
  con ese anticipo, así que la huella nunca cuadraba: firmar, "cambió", reenviar, firmar… sin fin.
  No cambió ninguna regla de plata: la pantalla ahora hace lo mismo que el servidor
  (`anticipoPierdeDescuento`, total sin el descuento y aviso en el paso del anticipo) y
  `POST /anexos` frena el enlace con esa combinación (`pierdeElDescuentoAlCrear`). Test en
  `AnexoGarantiaTest`. Si vuelve a pasar un bucle así, buscar otra cuenta que la pantalla y
  `store` hagan distinto (la huella compara líneas y descuentos).
  **Mismo día, el anticipo "no se guardaba"** (pista del usuario: en el celular lo perdía al
  recargar/seguir; en el PC, hecho de nuevo, sí lo dejó). Dos causas: (1) guardar como borrador
  (la venta virtual mientras el cliente firma) manda el anticipo en $0 y el servidor solo guardaba
  el %; al seguirlo volvía a $0 y en efectivo. Ahora va como `anticipo_plan` y queda en
  `ordenes.anticipo_borrador` (JSON, **migración** `2026_11_23_000001_anticipo_en_borradores`, solo
  agrega; se borra al confirmar; no es plata recibida). (2) `irAPaso3` ponía siempre el mínimo al
  pasar del paso 2 al 3: ahora respeta lo puesto si alcanza y cabe. Test en `BorradorNoReservaTest`.

- **"Las notificaciones recientes se borran solas"** (2026-11-09, **sin subir**, sin migración,
  rama `claude/notificaciones-ordenes-chat-51d65d`). El servidor nunca borra avisos (solo la
  persona con la papelera o "Limpiar"). Lo que pasaba era en la campana: se pedía **una sola
  vez** al abrir la app y cada pedido **reemplazaba** la lista. En el celular la app queda abierta
  días, el WebSocket se cae en segundo plano y lo que llegaba solo salía en el push: al abrir desde
  el push la campana no lo tenía. Ahora `stores/notificaciones.cargar()` **junta** (no pisa lo que
  llegó en vivo ni lo de "Ver anteriores"; quita solo lo que se borró en otro aparato) y App.vue la
  pone al día al volver a la app, cada 2 min y cuando el service worker avisa `push-recibido`
  (sw.js `decasa-v20`). Chat de la orden: ahora también le llega a quien **ya arrobaron antes** en
  el hilo aunque no haya contestado, no a cuentas inactivas, y una mención como texto ("5") ya
  dice "Te preguntaron". Tests en `ChatOrdenNotificacionTest`.

- **Chat de la orden: venta compartida, respaldo y aviso directo** (2026-11-25, **subido a `main`** ese día, commit f8817356, sin
  migración, rama `claude/elated-pike-5bbb9b`). Pedido del usuario: "la venta no es solo de una
  persona sino de la que la subió y de la que está compartida": en la @ salen el vendedor, el
  covendedor, los vendedores de la tienda de la orden y los de la tienda compartida
  (`tienda_abonada_id`), con un botón "Toda la tienda"; tope de menciones 5 → 15. La lista y los
  avisos se filtran con `puedeParticipar`: a quien ya no puede abrir el chat (se cambió de tienda)
  no le llega el texto, y la API ya no deja arrobar a cualquiera. El chat se vuelve a pedir cada
  minuto y al volver a la app (el WebSocket se cae en el celular) y el aviso lleva directo al chat
  (`?chat=<mensaje>`; antes el conductor covendedor caía en Mis entregas). Por defecto mío (**falta
  confirmar**): a la tienda compartida no le llega cada mensaje; solo si la arroban o si ya escribió.
  Informe completo con los demás problemas (mensajes del sistema a nombre de la persona, chat cerrado
  después de entregar, Enter en el celular, duplicados, sin "no leídos" por orden) en la carpeta de
  notas de esa sesión; pendientes de decidir con el usuario.
  **Mismo día, notas automáticas del chat** (**subido a `main`** ese día, trae **migración**
  `2026_11_26_000002_mensajes_del_sistema_en_chat_de_orden`, solo agrega `orden_mensajes.es_sistema`):
  cancelaciones, garantías, devoluciones, firma, etc. se escriben con `OrdenMensaje::delSistema`
  (única puerta; nunca `OrdenMensaje::create` para una nota automática): van marcadas, salen en vivo
  (al terminar la transacción) y no cuentan como "ya escribió" para los avisos. La pantalla las pinta
  al centro, en gris, "Aviso del sistema · quién". Las viejas quedan como mensajes normales.
  **Mismo día, tercera vuelta** (**subido a `main`** ese día, trae **migración**
  `2026_11_26_000003_editar_y_no_repetir_mensajes_del_chat`, solo agrega columnas). Decisiones del
  usuario: el chat **ya no se cierra al entregar** (solo al cancelar); el autor **edita y elimina**
  su mensaje y queda marcado "Editado / Mensaje eliminado" con fecha y hora (lo de antes queda en
  `orden_mensajes.ediciones`; eliminar no lo quita del hilo); en el celular Enter baja de línea;
  clave por envío (`clave_envio`) para no repetir mensajes al reintentar; marca de mensajes sin leer
  por orden en la lista de Órdenes (`GET /mensajes-de-ordenes/sin-leer`, sale de los avisos sin leer
  de la persona). Por defecto mío (**falta confirmar**): editar/eliminar sin límite de tiempo
  mientras el chat esté abierto; solo el texto se edita (las fotos no); los avisos que ya salieron
  no cambian al editar ni borrar; nadie ve lo que decía antes en pantalla (solo queda en la base).
- **Análisis de Nómina + 2 arreglos** (2026-11-18, **subido a `main`** ese día, sin migración, rama
  `claude/dazzling-shaw-39a885`). Lo que queda del análisis (A7, B–E y las preguntas
  para el dueño/contador) está en `docs/PLAN.md` §3 y §6. Arreglados A1 y A2 (pedido del usuario): (1) **cambiar la frecuencia de
  pago** pagaba días dos veces (semanal → quincenal: la quincena del 1 al 15 se pagaba entera
  encima de la semana del 2 al 8) o se los comía (quincenal → mensual: del 16 al 30 nunca salía,
  el mes figuraba pagado por la fecha de inicio). Ahora el ciclo de transición arranca el día
  siguiente al último pago (`NominaLiquidador::rangoSinLoPagado`), con el tope de días rebajado, y
  `registrar` frena todo ciclo que se cruce con un pago hecho. (2) **Deshacer un pago** solo el
  último de la persona y nunca uno de una liquidación. No cambió ninguna regla de plata: con la
  misma frecuencia todo da igual que antes. Mismo día, también A5 y A6 (pedido del usuario): (3) la
  **cuota del préstamo** se descuenta como máximo lo que el ciclo deja (nunca un pago negativo; el
  resto sigue en el saldo y sale en el próximo; la pantalla avisa "no alcanza la cuota completa"), y
  (4) con **varios ciclos pendientes** cada uno descuenta sobre el saldo que deja el anterior
  (`liquidar(..., &$cuotasPrevias)`, igual en la liquidación al retiro); al pagar se guarda la cuota
  que calculó la liquidación, no la fija. Tests en `NominaCambioDeFrecuenciaYDeshacerTest`.
  **Febrero (A3), pedido del usuario el mismo día (subido a `main` ese día, sin migración):** quincenas y meses
  cuentan con la convención de 30 días (`CicloNomina::diasEntre`): la segunda quincena de febrero
  paga 15 (antes 13), febrero 30 (antes 28), el 31 no suma. Consecuencia: quien entra a mitad de un
  mes de 31 cobra un día menos que antes (entra el 20 → 11 días, no 12). Diario, semanal y cada 20
  días siguen con días corridos. Tests en `NominaDiasDeFebreroTest`.
  **Intereses de cesantías (A4), pedido del usuario el mismo día (subido a `main` ese día, sin
  migración):** lo que se debe (Prestaciones) y la liquidación usan la fórmula de ley, cesantías ×
  días (máx. 360) × % del concepto ÷ 360 (`Prestaciones::interesesDeLey`). Antes sumaban el 12 % de
  cada quincena: el doble en medio año (Jul–Dic: $59.973 y no $119.952). En año completo da lo mismo.
  Lo ya pagado no cambia. **Finanzas también** (pedido del usuario, mismo día, **subido a `main`** ese día, sin
  migración): `FuenteNomina` quita la línea de intereses de la provisión de cada pago y suma, mes a
  mes, lo que crece la deuda de ley (`sumarInteresesDeLey`: cesantías del año hasta el mes × días ÷
  360 × %, reinicia cada enero). El total del año es lo que se paga; mes a mes sube (enero poco,
  diciembre más). Una consulta más por carga (pagos desde el 1 de enero). Sin tocar: la proyección
  de meses futuros (sigue con la provisión de cada pago) y lo congelado en `costo_empleador_detalle`.
  Ojo: un mes **cerrado** en Finanzas conserva su foto vieja; si 2026 tiene meses cerrados con la
  provisión de antes, el total de intereses de ese año en Finanzas queda algo por encima (solo ese año).
  **Visual, mismo día (queja del usuario: "re difícil de encontrar", estaba al final de los
  sueldos):** botón **Ajustes** (pastilla) en el encabezado de Nómina abre una hoja con Horas extra
  y recargos (abierto), Lo que paga la empresa y un acceso a Prestaciones; Sueldos tiene el acceso
  arriba. En Gente, cada trabajador tiene botones con nombre (Faltas y novedades, **Horas extra**,
  Adelanto, Préstamos) en vez de íconos grises sin texto; "Horas extra" abre directo esa pestaña.
  Las hojas nuevas van dentro del `<Teleport>` (si no, el botón del asistente queda encima) y con
  `bg-white` sólido en el encabezado (`bg-white/95` no tiene versión oscura).
- **Horas extra en Nómina** (2026-11-18, **subido a `main`** ese día, misma rama, trae **migración**
  `2026_11_19_000001_horas_extra_en_nomina`: crea 3 tablas y agrega `nomina_pagos.horas_extra(_detalle)`).
  Antes solo había una pastilla "Hora extra" en Ajustes con el valor a mano, fuera de la base salarial.
  Diseño aprobado por el usuario: tipos con % por fecha (como el costo del empleador), se anotan horas,
  el valor sale del valor hora × factor, cuentan como salario, se congelan en el pago. Detalle en
  `docs/PROYECTO.md` §6.13. Por defecto mío (**falta que el contador confirme**): los porcentajes
  de arranque (extra diurna 25, nocturna 75, recargo nocturno 35, dominical 75→80→90→100 por la Ley
  2466, extras dominicales = dominical + extra); los topes de 2/día y 12/semana solo avisan; las
  horas valen con el sueldo del ciclo en que se pagan (no del día en que se anotan). La pantalla dice
  "Bonificación" en Ajustes y "hora extra"/"recargo" escritos ahí mandan a la pestaña nueva (los
  ajustes viejos con ese nombre no se tocaron). La jornada nocturna (desde qué hora) no la calcula el
  sistema: la persona escoge el tipo.
  **Mismo día, pedido del usuario: los cálculos se editan desde el módulo** (**subido a `main`** ese día, sin migración):
  el panel de tipos y porcentajes va también dentro de Novedades → Horas extra, cada tipo cambia de
  extra a recargo y viceversa, y las horas sin pagar se corrigen con el lápiz del historial. El valor
  nunca se escribe a mano: lo calcula la liquidación.
- **Nómina "Marcar todos como pagados" daba 502** (2026-11-10, **subido a `main`** ese día, commit 923786f, sin migración, rama
  `claude/nomina-pago-lote-502-503-38cb6e`). Una sola petición con ~25 consultas por trabajador
  (×200 ms) pasaba de los ~100 s y Render la cortaba: los pagos quedaban hechos, pero la pantalla
  no recargaba ni avisaba. Ahora `NominaPagoController::lote` carga a todos de una (si la misma
  persona trae otro ciclo, se relee: la cuota del préstamo cambia), responde liviano, y la pantalla
  manda tandas de 5 y siempre recarga la lista al final (también si algo se corta). Mismo patrón
  que "Recalcular comisiones": nada pesado en una sola petición.
  Mismo día, pedido del usuario: **los ciclos acumulados van en una tarjeta por persona** (total
  acumulado + "Pagar los N ciclos", del más viejo al más nuevo). Trampa: `NominaLiquidador::pendientes`
  arranca después del ÚLTIMO pago (`MAX(fecha_fin)`), así que pagar un ciclo más nuevo escondía para
  siempre los viejos sin pagar. La pantalla solo deja pagar suelto el más viejo y **el servidor lo frena**
  (`NominaLiquidador::cicloAnteriorSinPagar` en `registrar`, 422; el lote se ordena solo). La
  liquidación al retiro (con corte) no pasa por ese freno. Huecos de antes (un ciclo viejo sin pagar
  detrás de uno pagado) no frenan nada: el recorrido empieza después del último pago, como la lista.

- **Abonos a préstamos por fuera de la nómina** (2026-11-10, **sin subir**, misma rama, trae
  **migración** `2026_11_10_000003_abonos_de_prestamo_por_fuera`, solo agrega `tipo`, `nota`,
  `registrado_por` a `nomina_prestamo_cuotas`). Pedido del usuario: "viene un 10 y me paga todo y
  ese 15 ya se le pagaría normal". El abono es una fila más de cuotas (`tipo = 'abono'`, sin
  `nomina_pago_id`): el saldo baja solo y la nómina siguiente descuenta lo que falte. **Confirmado
  por el usuario (2026-11-10): con un abono parcial la cuota no cambia** (termina antes, no paga
  menos por quincena). Por defecto mío (**falta confirmar**): no se puede abonar más de lo que debe; el abono no entra a caja ni a
  Finanzas (los préstamos tampoco entraban). "N de M cuotas" cuenta solo las de nómina. Desde el
  modal Préstamos: "Pagó por fuera" y "Deshacer". Test en `NominaCongelaCostoEmpleadorTest`.

- **Adelantos de sueldo** (2026-11-10, **sin subir**, misma rama, trae **migración**
  `2026_11_10_000004_adelantos_de_sueldo`: crea `nomina_adelantos` y agrega `nomina_pagos.adelantos`).
  Pedido del usuario: "el típico pago por adelantado, ya sea por todo el sueldo o por una parte".
  Nómina → Gente → reloj del trabajador. **No es un ajuste negativo** (el atajo "Anticipo" de
  Novedades): un ajuste baja `total_ajustes`, y Finanzas cuenta eso como **menos costo** de nómina.
  El pago guarda su `total` completo y aparte `adelantos`; se entrega `total − adelantos`
  (`a_entregar`). Se descuenta en el próximo pago que se registre, lo más viejo primero; si es más
  que el pago (adelantó todo y después faltó), el pago queda en $0 y el resto se parte en otra fila
  (`resto_de_id`) para el siguiente ciclo: nunca un pago negativo. Finanzas: caja el día del
  adelanto (no el del pago); costo igual. Liquidación al retiro: lo que no se descontó va como
  deducción "Adelantos de sueldo". Por defecto mío (**falta confirmar**): no se adelanta más de los
  ciclos sin pagar + el ciclo en curso completo; solo quien tiene acceso a Nómina; borrar solo lo
  no descontado. **El atajo "Anticipo" de Novedades ahora manda a Adelantos** (usuario, 2026-11-10);
  un descuento con "anticipo"/"adelanto" en el nombre no se deja guardar. Los anticipos viejos
  guardados como ajuste no se tocaron. **Lo mismo con "Préstamo"** (usuario, mismo día): el atajo
  manda a Préstamos y un descuento con "préstamo" en el nombre no se deja guardar. En Novedades solo
  queda "Herramienta" como descuento rápido. Test en `NominaCongelaCostoEmpleadorTest`.

- **Vacaciones que la quincena conoce** (2026-11-10, **sin subir**, misma rama, trae **migración**
  `2026_11_10_000005_vacaciones_en_la_quincena`: agrega `nomina_pagos.dias_vacaciones` y
  `nomina_prestaciones_pagos.adelanto_id`). Antes las fechas solo se anotaban: "pagadas aparte" con
  descanso pagaba esos días dos veces y la quincena traía el auxilio completo. Ahora 3 formas:
  `con_nomina` (descansa, la quincena paga igual), `adelantado` (descansa y se le paga antes de
  salir = un NominaAdelanto que la quincena descuenta) y `dinero` (sin descansar, tope la mitad de lo
  causado). La forma vieja `pago` queda en registros viejos. La fecha de regreso la calcula
  `Prestaciones::fechasVacaciones` (domingos y `FestivosColombia`; el sábado según Ajustes).
  Con descanso, no se dejan fechas que caigan en una quincena ya pagada ni encima de otras vacaciones.
  Por defecto mío (**falta que el dueño/contador confirme**, los dos se apagan en Prestaciones →
  Ajustes): el sábado es hábil y la quincena no paga auxilio de transporte los días de vacaciones.
  El adelanto de vacaciones = días calendario × valor día − seguridad social de esos días.
  Test en `PrestacionesYLiquidacionTest`.

- **Detalle de la orden se recargaba solo sin fin** (2026-11-10, #1282, **subido a `main`** ese día,
  solo front). Orden firmada a distancia el 16 oct con un diseño especial; la declaración se exige
  desde el 21 oct, así que la tarjeta `FirmaRemotaOrden` seguía a la vista, veía el enlace viejo
  `firmado`, emitía `firmada` → `cargarOrden` → spinner (`v-if="loading"`) desmonta y vuelve a
  montar la tarjeta → otra vez. Ahora solo emite al pasar de `pendiente` a `firmado`. Trampa
  general: un hijo que emite "recarga" al montarse dentro de un `v-if` que la recarga apaga = bucle.

- **`NotificacionService::crear` con usuario `null` = a TODOS los supervisores.** Pasar
  `$orden->vendedor_id` sin revisar que exista reparte el aviso a todos. Pasó con
  cotización por vencer/vencida (dueño, 2026-11-04: "es solo para las personas que las
  crearon"); ahora `AvisarCotizacionesPorVencer` salta las que no tienen vendedor (**subido
  a `main`** el 2026-11-04, sin migración; test `CotizacionPorVencerSoloAQuienLaHizoTest`).

- **Orden trabada en `devuelto` (#1231, 2026-10-21, subido a `main` ese día)**. En la entrega los 2
  tomacorrientes volvieron en el camión; la orden quedó en `devuelto` (a propósito no se
  sale a mano: solo decidiendo la devolución en Producción). Pero ninguna salida servía:
  "Otra igual" pedía OTRAS unidades libres y las únicas eran las apartadas para la orden;
  "Otro producto" la dejaba en `pendiente_anticipo` con todo entregado y "Marcar entregado"
  decía "No queda nada por entregar" (trabada para siempre). Arreglo: decisiones nuevas
  `reentregar` (estaba bien, se lleva otra vez, no mueve inventario: lo que vuelve en el
  camión nunca salió y sigue apartado) y `quitar` (el cliente se queda sin eso; al
  inventario soltando el apartado, o merma; lo pagado de más queda a favor); y "entregado"
  cierra una orden que ya tiene todo en la casa. Lo que vuelve en el camión ≠ lo que el
  cliente ya tenía: mirar `pendienteEntregar()` antes de mover inventario.
  **Causa de fondo (hallada después de subir):** `GET /devoluciones` pedía
  `orden:id,referencia,…` y `referencia` NO es columna (es accesor): en MySQL daba 500,
  la pantalla lo tragaba y la lista salía vacía en la orden y en Producción. Nadie podía
  ver ni decidir la devolución. Nunca poner `referencia` en un select/`with(':cols')`;
  test `test_la_lista_no_pide_columnas_que_no_existen` revisa el SQL (SQLite no falla).

- **"Sin conexión" al crear la orden que era una foto borrada** (2026-10-21, consola:
  `/api/upload/foto net::ERR_FILE_NOT_FOUND` + `AxiosError: Network Error`, repetido en
  cada reintento). No es la red ni el servidor: el `File` del selector apunta al archivo
  del teléfono y se lee al subir; si Android lo borró (temporales de la cámara), se movió
  o era de la nube, la subida falla siempre. Solo pasaba con fotos de **menos de 1 MB**
  (capturas de transferencias, WhatsApp): las grandes se comprimían y quedaban en memoria.
  Arreglo (**subido a `main`** el 2026-10-21, commit a08967a): `comprimirAlTomar` copia a
  memoria también las chicas, y Nueva orden revisa cada foto antes de subirla
  (`fotoSigueAhi`), quita la perdida y lo dice claro. Para fotos nuevas: tomarlas siempre
  con `comprimirAlTomar`.

- **Enlace de firma con la dirección de Render** (2026-10-21, queja: "el enlace no abre
  nada"). `AnexoGarantiaController::enlace` usaba `FRONTEND_URL` (no está en Render) o el
  `Origin`, y si no, `app.url` (la API). Los navegadores solo mandan `Origin` en POST: al
  preguntar el estado por GET (cada 5 s, y al retomar la espera) el enlace bueno se cambiaba
  por `…onrender.com/firmar/…`. Ahora `baseApp()`: FRONTEND_URL → Origin → Referer → la app en
  Vercel, nunca el host de la API; y `routes/web.php` redirige `/firmar/{token}` de Render a la
  app (los enlaces ya mandados abren). Para links al cliente, usar `baseApp()`.

- **Recalcular comisiones daba 502** (2026-10-19, **sin subir**, sin migración). Pone al día
  todas las comisiones sin pagar orden por orden; con ~300 renglones abiertos y ~200 ms por
  consulta son minutos y el proxy cortaba la petición (la bitácora no tenía ni un
  "recalcular" que hubiera terminado). La tarea de las 6:30 sí funcionaba (sin límite). Ahora
  el botón deja el pedido en caché (`ComisionController::CLAVE_RECALCULO`), la tarea
  `comisiones:recalcular-pedido` (cada minuto, en segundo plano) lo corre y la pantalla
  pregunta en `GET /comisiones/recalcular/estado`. No se metió a la cola: con un solo
  trabajador habría frenado los push varios minutos. Algo pesado en una petición = lo mismo.

- **Recarga en bucle de una pantalla** (2026-10-17, queja: "en otro PC Producción se
  queda cargando en bucle rápido"). `router.onError` recargaba la página cada vez que una
  pantalla no cargaba su archivo, sin límite: si fallaba siempre (navegador viejo, la
  compilación de Vite 8 + Tailwind 4 pide Chrome/Edge ≥ 111; Windows 7 se queda en
  Chrome 109), recargaba sin fin. Ahora (subido a `main` el 2026-10-17) recarga una vez por pantalla por minuto y luego
  avisa. Si vuelve a pasar, preguntar navegador y versión de ese PC.

- **"Atrasado" solo mira lo que al cliente le falta** (usuario, 2026-12-07, caso #1328, **sin subir**, sin
  migración). La base y las sillas (prometidas el 4 dic) se entregaron el 5 en una entrega parcial; el sofá
  cama quedó para el 30 de enero y la orden salía "⚠ Atrasado" por la fecha de lo ya entregado. Usuario: si
  lo de antes no se hubiera entregado, ahí sí estaría atrasada. La regla estaba copiada en la lista, el detalle,
  el filtro "Atrasadas", Reportes → Atrasos y el aviso diario (sección 4), todas mirando todos los productos;
  ahora es una sola: `Orden::estaAtrasada()` / `scopeAtrasadas` y `OrdenItem::estaAtrasado()` / `scopePorEntregar`
  (cantidad > entregada y no devuelto). Carga de trabajo ya lo hacía bien. De paso: dar una fecha nueva que
  todavía no llega le quita el "retrasado" que puso el aviso de las 7 a. m. a la pieza del taller
  (`Produccion::moverFechaCompromiso`, en Editar orden y Asignar fechas); antes quedaba retrasada para siempre.
  Reportes → Atrasos ahora usa "hoy" en Bogotá (era CURDATE() en UTC). Reportes → Atrasos no corre en
  el arnés (SQLite no tiene `DATE_SUB … INTERVAL`); se probó su SQL en producción (solo lectura, 2026-12-07):
  corre bien, la vieja daba 73 y la nueva 72, la única que sale es la #1328 y no entra ninguna. Tests en `AtrasadoSoloLoQueFaltaTest`.
- **"Fecha de entrega 10 jul · Prometida 10 nov"** (2026-10-31, subido a `main` ese día, sin
  migración). Los ítems nacen con la fecha prometida, pero corregir la prometida en Editar orden
  no los movía (el vendedor se equivocó de mes y lo arregló solo arriba). Ahora
  `OrdenController::update` mueve los ítems que seguían con la vieja (o sin fecha) y el
  `fecha_compromiso` del taller; los que un supervisor puso en otra fecha se quedan. Las órdenes
  que ya estaban así se corrigen a mano ("usar fecha sugerida" en Detalle).
- **Catálogo visual borroso y recortado** (2026-11-03, **subido a `main`** ese día, commit 0857a88, sin migración, solo front,
  rama `claude/catalogo-imagen-calidad-e355ef`). Queja: en el link `/c/<slug>` las hojas se veían
  "con zoom", recortadas y en mala calidad. Causas: (1) el visor pedía la imagen por el tamaño de
  la ventana suponiendo hoja vertical y densidad máx. 2 (hoja horizontal en PC: llegaba a 1.000 px
  para 1.250 en pantalla; celular de densidad 3: 800 para 1.160) → el navegador la estiraba;
  ahora se pide por el ancho real de la hoja × densidad (hasta 3) con `q_auto:best`.
  (2) La subida pasaba a JPEG 88 % a 2.400 px toda hoja de más de 1 MB y Cloudinary la
  recomprimía; ahora se sube el original si cabe en 10 MB. (3) Portada pública, miniaturas del
  visor y de Gestión con `object-cover` (+ zoom al pasar el mouse en la portada): ahora enteras.
  Las hojas ya subidas mejoran por (1); las que se comprimieron al subir solo mejoran si se
  vuelven a subir. **Mismo día, el link de las categorías de Inventario** (`/catalogo/:seccion`,
  `CatalogoPublicoView`, **sin subir**): fotos cuadradas o verticales en cajas 4:5 con
  `object-cover` (al reloj Angel le cortaba el aro, al Romano casi un tercio). Ahora enteras
  (`contain`) sobre caja **blanca**; se probó `mix-blend-multiply` sobre el marfil y teñía de
  beige lo blanco del mueble: no usarlo. Una foto que en el inventario es chica (Reloj Togo,
  205 px) se ve borrosa igual: hay que subirla mejor.
  Trampa de entorno: ese día `vite build` del worktree se caía con "Illegal instruction" (exit
  132), también con el código de `main`; para revisar un .vue sirve `@vue/compiler-sfc`.
- **Errores que salen solo en el PWA del celular** (usuario, 2026-11-30, **subido a `main`** ese día, commit 02c62d11, sin migración).
  Le salían al asignar fechas de entrega y en otros sitios que no recuerda; en el PC no. No había cómo
  verlos. Hecho: registro de errores del front (`utils/registroErrores.js` → `POST /api/errores-front`,
  `ErrorFrontController`, solo log). **Para diagnosticar: Render → Logs, buscar `[front]`** (o
  `chrome://inspect` con el Android por USB). Causas probables según el código, sin confirmar: versión
  vieja abierta días cuyos chunks ya dan 404 en Vercel (el SW además borra el caché viejo al cambiar
  `CACHE_NAME`), axios sin `timeout` y mensajes genéricos ("Error al guardar las fechas") que esconden
  red caída o 502/503, permisos viejos en localStorage (`fetchMe` se traga errores), un 401 por detrás
  cierra todos los perfiles, `window.open(blob)` después de un `await` en modo instalado. Nada de eso
  se arregló todavía: primero mirar qué dicen los `[front]`.
- **Seleccionar texto cerraba el modal** (usuario, 2026-11-30, **subido a `main`**, 8c38e21f, sin migración, solo front).
  Apretar dentro del panel (texto, campo) y soltar un poco afuera manda el `click` al ancestro común,
  que es el fondo con `@click.self`: el modal se cerraba al seleccionar para copiar. Arreglado para
  todos los modales en `utils/clicSinArrastre.js` (instalado en `main.js`): un clic sobre un elemento
  que tapa casi toda la pantalla solo cuenta si se apretó y se soltó en ese mismo elemento. Un modal
  nuevo no necesita nada; no hacer arreglos modal por modal.
  Mismo día (usuario, **subido a `main`**, 00ff4090): en Órdenes, copiar de una tarjeta abría la orden. El mismo
  archivo descarta el clic si el mouse se movió (o fue doble/triple clic), quedó texto seleccionado
  dentro y lo tocado no es botón, enlace o campo: vale para todas las listas con `@click` en la
  tarjeta. No se puede evitar que el PRIMER clic de un doble clic abra la tarjeta.
- **"Hay una versión nueva, recarga"** (2026-10-30, **sin subir**, sin migración, solo front).
  Queja: a alguien el Excel de Listas le bajaba el de octubre; tenía la app abierta desde
  antes de subirlo (en el celular queda abierta días) y su versión no conocía ese libro. Los
  datos siempre llegan frescos; lo viejo es el código. Ahora cada compilación lleva su versión
  (`__VERSION_APP__` y `/version.json`, en `vite.config.js`) y `AvisoVersionNueva.vue` pregunta
  al volver a la app y cada 5 min; si cambió, aviso con "Recargar" (no recarga solo: podría
  estar a mitad de una orden). El service worker no cachea `/version.json`. Cuando algo nuevo
  "no le sale" a una persona, lo primero es preguntar si recargó.

- **Producto cancelado en Producción trababa la orden** (2026-11-17, **subido a `main`** ese día, trae
  **migración** `2026_11_16_000001_cantidad_cancelada_en_orden_items`, solo agrega). Cancelar una
  pieza solo cambiaba su estado: el producto seguía en la orden "por entregar" y cobrándose; lo
  demás se entregaba pero la orden quedaba en "entrega parcial" para siempre. Además la
  sincronización de `ProduccionController` contaba la pieza cancelada como "no lista" y dejaba la
  orden en `en_produccion`. **Decisiones del usuario:** el producto que el cliente ya no quiere
  **deja de cobrarse** (sale como en el "quitar" de devoluciones: `devuelto_en` + `recalcularTotal`
  + `sincronizarValorOrden`, lo pagado de más queda a favor) y **al cancelar se pregunta cada vez**
  (`que_pasa`: `sale_de_la_orden` | `solo_fabricacion`, que es lo de antes: estaba en la tienda y
  se corrige en Editar orden). Se puede **descancelar** (`POST /produccion/{id}/descancelar`: la
  pieza vuelve a `pendiente` y, si salió, vuelve a la orden y a cobrarse; `cantidad_cancelada`
  dice cuántas) y una pieza cancelada a la manera vieja se saca con
  `POST /produccion/{id}/quitar-de-la-orden` (para destrabar las órdenes que ya están así).
  Regla en `Services/CancelarProductoDeLaOrden`. Por defecto mío (**falta confirmar**): lo hace un
  supervisor o quien maneja Producción (cambia el total), no el vendedor; si se suelta un mueble
  de tienda que iba a retapizar, vuelve a quedar libre en el inventario. Tests al final de
  `CancelarProduccionTest`.

- **Eliminar piezas canceladas en Producción** (usuario, 2026-11-20, **subido a `main`** ese día, sin migración).
  Botón "Eliminar" en la tarjeta de una pieza cancelada (`DELETE /produccion/{id}`, supervisor o
  `gestionaProduccion`). Regla en `CancelarProductoDeLaOrden::eliminar`: solo si ya no la espera
  nadie (Reserva, salió de la orden, ya se entregó o la orden está cancelada); si el producto sigue
  por entregar en una orden viva, 422 "primero quítalo de la orden". No mueve plata ni inventario;
  después ya no se descancela. Borrar una orden ya se llevaba sus piezas; ahora las dos formas de
  borrar (venta y borrador) pasan por `Produccion::borrarConLoQueCuelga` (retornos → pasos →
  pieza; el borrador borraba la pieza sin sus pasos y la llave lo frenaba). Por defecto mío
  (**falta confirmar**): queda una nota en el chat de la orden. Tests al final de `CancelarProduccionTest`.
- **FV2 "no restar el IVA" desde Editar orden** (usuario, 2026-11-20, **subido a `main`** ese día, sin migración, rama
  `claude/fv2-order-edit-superadmin-52e418`). Si a quien vendió (`puede_fv2_sin_iva`) se le olvidó la
  casilla en Nueva orden, **solo un super admin** la prende o la quita en Editar orden, también
  entregada (`PATCH /ordenes/{id}` con `sin_descontar_iva`; queda en el historial). Para qué sirve
  `ordenes.sin_descontar_iva` (revisado ese día): (1) bonificación del 5 % directo de **quien la
  vendió** sin ÷ 1,19 (independientes y tiendas sin meta; en el pool de una tienda con meta no cambia
  nada; covendedor y almacén cobran normal); (2) Finanzas la cuenta como venta no gravada
  (`fv2_sin_iva_no_gravada`); (3) la factura saldría sin IVA (las FV2 no se facturan). Lo pagado no se
  mueve, salvo al independiente: `ComisionIndependientes` saca sola la diferencia en Listas si sube. Si
  baja con algo pagado, no se descuenta solo (se avisa). Tests en `Fv2SinIvaAlEditarTest`.
- **Cambiar la fecha de una venta** (usuario, 2026-11-20, **subido a `main`** ese día, sin migración, misma rama).
  Vendida el 31, subida el 1: un super admin la pasa al día real desde el detalle de la orden
  ("Cambiar" junto a la fecha; `PATCH /ordenes/{id}/fecha-venta`, `Services/CambiarFechaDeVenta`).
  Reemplaza las migraciones por orden como la de la #4423. Mueve `created_at` (mediodía en Bogotá) y,
  en su sitio, `mes_venta`/`fecha_venta`/`fecha_disponible` de los renglones sin pagar; luego
  `sincronizarValorOrden` + `pedirRecalculo`. Reportes, estadísticas, metas, Finanzas y cartera leen
  `created_at` al pedirlo y se acomodan solos. No cambian número, pagos, `confirmada_en` ni
  `tienda_vendedor_id`. Con una bonificación de la orden ya pagada no se deja (422). Si sale de un mes
  ya pagado, `BonificacionCobradaDeMas::alMoverDeMes` descuenta lo cobrado de más; si llega a uno ya
  pagado, Listas paga la diferencia. Mes cerrado en Finanzas: solo avisa. Por defecto mío (**falta
  confirmar**): sin límite de días hacia atrás, no a una fecha futura. Tests en `CambiarFechaDeVentaTest`
  (no cubren el cobro de más al salir de un mes pagado).
- **Agregar lo que se olvidó a una orden ya entregada** (usuario, 2026-11-24, **subido a `main`** ese día, sin migración,
  rama `claude/superadmin-edit-delivered-orders-a391c5`). Pedido: el cliente se llevó algo que el
  vendedor no puso en la orden, la venta vale menos y no cuadran las bonificaciones; "solamente el
  superadministrador, para que no se enloquezca todo", la orden queda entregada y que no dañe
  facturación. Puerta aparte (`POST /ordenes/{id}/agregar-entregado`, `Services/AgregarProductoEntregado`,
  detalle en `docs/PROYECTO.md` §6.9d); Editar orden sigue igual. No cambió ninguna regla de plata: el
  valor sube por los caminos de siempre. Por defecto mío (**falta confirmar**): un producto por vez;
  precio obligatorio (> 0); "No salió del inventario" y "Otro" quedan como `producto_unico`; la entrega
  nueva toma la fecha de la última entrega (no hoy); no registra el pago (se hace con "Registrar pago").
  Visto en el navegador con servidor falso (390 px, claro y oscuro) el 2026-11-24.
- **"Agregar producto" de Editar orden completo** (usuario, 2026-12-01, **subido a `main`** ese día, sin migración, rama
  `claude/ordenes-agregar-producto-846f0d`). Queja: "solo me deja agregar producto normal… me toca agregarlo y
  después ir a editarlo". Ahora pide lo mismo que Nueva orden: tela/medida/talla con el selector `para_venta`
  (incluye "tela por definir"), versión (medida) en lo que se fabrica, juego o piezas sueltas, promoción de la
  tienda de la orden, descuento propio ($ o %), obsequio, fecha prometida por producto, mueble único, trabajos de
  restauración con cantidad, especificaciones con selects y la ficha de la declaración. El servidor antes
  **descartaba** `producto_unico` (no estaba en la validación) y no tenía juego, tela por definir, promoción ni
  ficha; tampoco apartaba la combinación tela × medida, y lo personalizado entraba al taller sin la fecha
  prometida. No cambió ninguna regla de plata: el precio llega ya rebajado como en `store`. No se agregó
  "consultar costo" (en una orden ya creada la pasaría a esperar cotización) ni "se lo lleva ahora" (se entrega
  desde el detalle). Quitar un ítem en Editar orden soltaba la reserva del producto pero no la de su
  variante ni su combinación, y la soltaba entera aunque ya se hubiera entregado algo: **arreglado el
  2026-12-05** (usuario: "sí, arréglalo", **sin subir**, sin migración) con `soltarApartadoItem` y
  `pendienteEntregar()`, la misma puerta de cancelar y eliminar la orden. Revisado en producción
  (solo lectura, 2026-12-07): no quedó nada descuadrado (81 apartadas = 81 esperadas por las
  órdenes abiertas, también por tela y tela × medida). Tests en `AgregarProductoAlEditarTest`.
- **Revisión de cotizaciones: crear y pasar a orden sin perder nada** (usuario, 2026-12-03, **subido a `main`** ese día, sin
  migración). La cotización no guardaba si un producto era restauración, obsequio, con promoción o "tela por
  definir", ni el descuento por efectivo (la pantalla lo dejaba poner y el total guardado era otro). Lo grave: una
  restauración cotizada pasaba a orden como **venta** (número de venta en vez de R-, suma a la meta, anexo de
  ventas). Ahora se guarda todo, `tipo` = restauración si todo lo es, y venta + restauración juntas dan 422 (misma
  regla de la orden). Conversión: recibe el comprobante del anticipo (`factura_fotos`) y pide la dirección de
  entrega (antes la orden quedaba sin las dos); el descuento por efectivo se quita si el anticipo es con
  tarjeta/Addi/otro (la regla de `store`, que nunca lo da en ese caso). "Cambiaron los precios" ya no salta por el
  descuento del producto, por la promoción ni por la medida (compara con el precio de la versión). La vigencia
  cuenta desde hoy en Bogotá (después de las 7 p. m. valía un día menos). Una cotización con algo en "Consultar
  precio" nunca se podía guardar ("necesita todos los precios") aunque la pantalla ofrecía preguntar el costo: ya
  se puede. El detalle muestra medida/tela, tipo, obsequio, promoción y descuentos; el PDF, obsequio y los dos
  descuentos. Tests en `CotizacionCrearYConvertirTest`.
- **Las cotizaciones pasan a orden desde Nueva orden** (usuario, 2026-12-03, **subido a `main`** ese día, sin migración).
  "Convertir" abre `nueva-orden?cotizacion=<id>`: `para-continuar` carga la cotización como un borrador
  (`es_cotizacion`) y `POST /ordenes` con `cotizacion_id` la convierte **en su sitio** (misma fila y mismos ítems,
  `cotizacion_estado` = convertida, conserva su COT-N), por la misma puerta de cualquier venta: anexo aquí o a
  distancia, anticipo en dos medios, comprobantes, compartida, se lo lleva ahora. Pedido del usuario: antes de crearla
  se ve el resumen completo (`ResumenOrdenModal`) con de qué cotización viene y qué cambió (vencida, precios, stock:
  `AvisosCotizacion.vue`, sale de `/cotizaciones/{id}/verificar`). Si se guarda como borrador (firma a distancia),
  queda borrador y `cotizacion_id` lo sigue como tal. Perdida o ya convertida: 422; solo la convierte quien la puede
  ver (supervisor, facturación o quien la hizo). Sin cliente (contacto suelto) arranca en el paso 1 con "cliente
  nuevo" lleno. El modal viejo de convertir se quitó de la pantalla; `POST /cotizaciones/{id}/convertir` sigue en el
  servidor para apps viejas abiertas.
- **El descuento de cada producto se guarda y se ve** (usuario, 2026-12-03, **subido a `main`** ese día, trae **migración**
  `2026_12_04_000001_descuento_por_producto_en_orden_items`, solo agrega `orden_items.descuento_unitario` y
  `descuento_pct`). Antes el precio del ítem llegaba ya rebajado y el descuento no quedaba en ningún lado: el
  detalle, el PDF y la imagen solo mostraban el descuento al total, y al seguir un borrador el precio rebajado
  pasaba a ser el de lista (el descuento "se borraba"). Ahora Nueva orden, cotización y Editar orden (agregar
  producto o descuento a uno que ya estaba) mandan cuánto se rebajó por unidad (en la unidad del precio: piezas
  si va en juego) y el % si fue en %; `OrdenItem::descuentoDe`. **No cambió ninguna cuenta**: `precio_unitario`
  sigue siendo lo que se cobra; la promoción va aparte (su chip). Detalle y PDF: precio de antes tachado,
  "Desc. −$X (Z%)" y "Descuentos por producto" en el pie. Si se cambia el precio a mano en Editar orden sin
  descuento, el anotado se suelta. Al seguir el borrador además: la pieza suelta de un juego vuelve a su propio
  precio y la tienda del borrador ya no la pisa Tienda Virtual si las tiendas cargan tarde. Órdenes viejas no
  tienen el dato (no se puede reconstruir). Tests al final de `BorradorNoReservaTest`.
- **La fecha prometida no va en un día que ya pasó** (usuario, 2026-12-02, **sin subir**, sin migración:
  "por equivocación ponen un día anterior y la orden queda atrasada"). Selectores con `min` = `hoyBogota()`
  en Nueva orden (ya lo tenía), Editar orden (la de la orden, la de cada producto y la del producto nuevo) y
  convertir cotización; el servidor lo frena con `Support/FechaPrometida` en `OrdenController::store/update` y
  `CotizacionController::convertir`. Solo una fecha **nueva o cambiada**: la que ya tenía la orden o el
  borrador se deja aunque esté vieja. La orden que se crea sola al firmar no se frena (marca
  `orden_del_anexo` en `attributes`, no se manda desde afuera). No se tocó "Asignar fechas" del detalle.
  Trampa vista: `app()->instance('request', $req)` dispara el `rebinding` de `AuthServiceProvider`, que le
  pisa el `setUserResolver` y deja el usuario de la sesión: en `OrdenDelAnexo::comoVendedor` desde la cola
  (sin sesión) `$request->user()` podría salir null. **Sin verificar en producción.**
  Tests en `FechaPrometidaNoEnElPasadoTest`; dos de `EditarOrdenEntregadaTest` ahora fijan el reloj.
- **Buscador de Órdenes** (usuario, 2026-12-01, **subido a `main`** ese día, sin migración: "a veces es raro" y
  "que salgan primero las activas y de último las entregadas"). Causa de lo raro: la pantalla no botaba las
  respuestas viejas (escribir rápido dejaba la lista de lo anterior; ahora `pedidoLista` en `OrdenesView`), y
  el número se comparaba también con el id interno (buscar "45" traía una orden que en pantalla es otra).
  Ahora: el id solo cuenta en las que no tienen consecutivo; por número, exacta → empieza así → lo contiene;
  el nombre se busca por palabras en cualquier orden y también en `contacto_nombre` (órdenes sin cliente); 7+
  dígitos buscan además el celular. Siempre: activas, luego entregadas, al final canceladas (antes de fijadas y
  fecha). Regla en `OrdenController::buscarPorClienteONumero`; tests en `BuscarOrdenPorNumeroTest`.
- **Revisión de cancelaciones y devoluciones** (2026-11-17, pedido del usuario; informe con 9
  problemas en la carpeta de notas de la sesión). **Todo arreglado y subido a `main` el 2026-11-17**
  (sin migración, rama `claude/upbeat-archimedes-cded7e`). Decisiones del usuario ese día: (1) cancelar
  una orden que ya entregó algo **cancela solo lo que falta** (sale de la orden, deja de cobrarse; la
  orden queda entregada con lo que el cliente tiene, venta y comisión con eso; la numeración no se
  corre); (6) **"Devolver plata"** en el detalle de la orden, solo supervisor, **hasta el saldo a
  favor** (`Orden::saldoAFavor`: en una cancelada, todo lo pagado), como pago negativo
  `tipo=reembolso` con medio, y lista "Saldos a favor" en Reportes → Cartera (supervisor o
  facturación; `SaldoAFavorController`); pieza ya terminada o sofá en retapizado de una orden que se
  cancela: **se avisa a los supervisores y queda escrito en la orden** (no se mueve solo a ningún
  lado). Además: (5) "Devolver la plata" de Devoluciones pregunta inventario o merma; (7) el servidor
  solo acepta devoluciones de lo no entregado; (8) Devoluciones y Cancelar en Producción mueven
  combinación y medida; (9) los rankings de lo vendido (Reportes, Estadísticas, Qué fabricar) no
  cuentan renglones devueltos (`OrdenItem::vivos`); al covendedor le llega la cancelación. Sigue
  igual (decisión vieja): la comisión ya pagada de una venta cancelada no se recupera
  (**cambiado el 2026-11-19**: ver "Bonificación cobrada de más" en §3);
  **una orden "lista para entregar" también se cancela desde el detalle** (usuario, mismo día; antes
  había que devolverla a espera), solo si nadie la está despachando; "en camino" sigue bloqueada;
  **el vendedor que la subió (o el covendedor) pide cancelarla** y la aprueba un supervisor (usuario,
  mismo día): es una `SolicitudCambio` con `cambios_orden = {cancelar: true}`, motivo obligatorio y
  soporte opcional; al aprobarla pasa por `updateEstado` (con algo entregado, cancela lo que falta); una orden que
  queda sin productos se queda abierta hasta que alguien la cancele.
  Primero se arreglaron el 2 y el 3: (2) "Devolver la plata" en Devoluciones solo
  anotaba un egreso de caja: la orden seguía valiendo lo mismo y la comisión y la meta contaban lo
  devuelto. Ahora es igual al reembolso de garantía (renglón fuera, total y comisión recalculados,
  pago negativo `tipo=reembolso` con medio, tope = lo pagado, aviso a facturación y al vendedor);
  la pantalla pregunta efectivo/transferencia/otro. (3) Una orden que quedaba cancelada por
  Devoluciones o Garantías no borraba su comisión pendiente (y en 5 % directo / restauraciones /
  almacén se podía pagar), ni cancelaba el taller ni avisaba: ahora todo pasa por
  `Services/CancelacionDeOrden` y `enriquecer` da $0 a la comisión sin pagar de una cancelada. De
  paso: tras el reembolso la orden queda en `estadoTrasEntrega` (antes "entregado" con algo en el
  taller) y Finanzas → garantías solo suma reembolsos de garantía. Los reembolsos viejos (egreso de
  caja) no se tocaron.

- **Varias formas de pago al entregar** (usuario, 2026-11-17, **subido a `main`** ese día, sin migración, rama
  `claude/entregas-multiples-pagos-10d2b6`). La entrega directa (Detalle de la orden) y la del conductor
  usan el mismo formulario (`EntregaDetalleModal`) y el mismo `POST /despacho/mis-entregas/{id}/pago`:
  ahora acepta `pagos` (JSON [{monto, metodo, referencia}], hasta 4) y guarda **un pago por medio**,
  como el anticipo partido de Nueva orden. No cambió ninguna regla de plata: comisiones ya restaba
  el 5,5 % sumando pago por pago lo de tarjeta/Addi; el descuento condicionado se pierde si **un**
  medio es tarjeta/Addi/otro (misma regla del anticipo). En la última entrega el último renglón es
  "lo que falta". **Cada pago lleva su propio comprobante** (`fotos_pago_por_pago[i][]`, obligatorio en cada uno; usuario, mismo día, subido a `main`); los `fotos_pago[]` sueltos valen para todos (app vieja). Con lista,
  la app manda `metodo=varios` para que un servidor viejo dé 422 en vez de guardar un solo medio:
  **subir backend y front juntos**. Tests al final de la sección "Varias formas de pago" de
  `EntregaPorProductoTest`.
- **Barra de abajo y "Más" personalizables** (usuario, 2026-11-17, **subido a `main`** ese día, trae **migración**
  `2026_11_17_000004_nav_mas_en_usuarios`, solo agrega `usuarios.nav_mas` JSON). "Personalizar barra"
  tiene tres partes: En la barra (4), En "Más" (se quita para dejarlo vacío, se ordena) y Otros
  módulos (los del Inicio que no salen abajo). Lo que se ofrece = barra del rol + `NAV_EXTRAS` de
  App.vue, filtrado con `puedeAbrir` (la regla del guard, sacada a una función en `router/index.js`)
  y `soloVisibles`. Conductor y quien solo ve Telas no reciben extras. `nav_mas` null = lo de
  siempre; sin la llave (app vieja) no se toca. Probado en el navegador con servidor falso.
  Un módulo nuevo del Inicio hay que agregarlo también a `NAV_EXTRAS` para que se pueda poner abajo.
- **Revisión de seguridad** (2026-11-14, **subido a `main`** ese día, sin migración; tests en
  `RevisionSeguridadTest`). Cerrado: (1) **todos los canales en tiempo real son privados**
  (`new PrivateChannel`, reglas en `routes/channels.php`, permiso en `POST /api/broadcasting/auth`
  con Sanctum, la app usa `Echo.private` con `authorizer` en `plugins/echo.js`). Antes eran
  públicos y las reglas de channels.php no se aplicaban: con la clave de Reverb (va en la app)
  cualquiera escuchaba avisos, chats de orden y conversaciones de WhatsApp. **Un evento nuevo
  va por canal privado con su regla; un test falla si alguno usa `new Channel(`.** (2) Una cuenta
  desactivada o sin programa ya no entra con su sesión (`Sanctum::authenticateAccessTokensUsing`
  en AppServiceProvider); desactivar o cambiarle la contraseña cierra sus sesiones. (3) Asignar
  fechas de entrega: solo supervisor (decía y no revisaba). (4) `PATCH /productos/{id}` (precio,
  nombre, fotos): **solo supervisor** (dueño, mismo día); en Inventario → Gestionar esas secciones
  solo las ve el supervisor. (5) Historial de órdenes del cliente con `visiblesPara`; editar
  clientes solo supervisor, vendedor o facturador. (6) Redes (bandeja, tomar, terminar y el canal)
  con `acceso_redes` o supervisor, como la pantalla. (7) Despacho por orden con `laPuedeVer`.
  (8) Lo que el servidor descarga para un PDF: solo https de Cloudinary/S3, sin redirecciones
  (`Support/UrlsPermitidas`); el correo de cotización no revisaba nada. (9) Push solo a servicios
  de navegador. (10) Cabeceras en `decasa-app/vercel.json`. Pendiente del usuario: cerrar la
  allowlist de Aiven. No cambiado: crear variantes con precio (`POST /productos/{id}/variantes`)
  sigue para supervisor y vendedor.
- **"Hoy" en UTC después de las 7 p. m.** (2026-11-14, **subido a `main`** ese día, commit c23f2216, sin migración). El servidor
  (`app.timezone = UTC`) y `new Date().toISOString()` en la app dan el día de mañana desde las 7 p. m.
  de Colombia. Se cambiaron ~38 sitios del servidor (fecha de despacho, pieza lista, inicio de
  producción, daños, nómina, "aún no puedes iniciar la ruta", atrasadas) y 26 de la app (fecha mínima
  de Nueva orden, mes de Bonificaciones, Despacho, Reportes, mínimo de Surtir programado, que estaba
  5 h corrido). **Para un día de negocio: `RangoFechas::hoy()` / `hoyTexto()` / `mesActual()` en el
  servidor y `utils/fechas.js` (`hoyBogota`, `fechaBogota`, `mesBogota`, `fechaHoraBogota`) en la
  app.** Las tareas programadas de la mañana (7 a. m. = 12 UTC) no se tocaron: ahí UTC y Bogotá
  coinciden. Quedan otros "hoy" repetidos (`ComisionController::hoy`, `CicloNomina::hoy`,
  `Periodo::hoy`, `Promocion::hoy`) que ya estaban bien. Carbon 3: `diffInDays` da decimales;
  contar días con `startOfDay()` en los dos lados y `(int)`.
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
