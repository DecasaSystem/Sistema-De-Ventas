# Cualquier módulo a cualquier trabajador: qué pasa hoy y cómo lograrlo

Análisis del 2026-12-18, sobre `develop`. Ese mismo día el dueño aprobó el paso 1 y después el 2; **hechos los pasos 1, 2, 4 y 5
y lo de Órdenes del 3 (sin desplegar)**. Respondió todas las preguntas (§7). Los apartados 1 a 4 cuentan cómo estaba antes.

Pedido: que cada rol traiga unos módulos prendidos, pero que el super admin pueda dar
**cualquiera** a **cualquiera**; que sean independientes (Órdenes sin Nueva orden); y que algunos
traigan su configuración (en Órdenes: ¿ve todas o solo las suyas?).

## 1. La respuesta corta

- **Por qué el Operario solo deja algunos:** la pantalla esconde las otras casillas según el rol.
  El servidor sí las aceptaría. No es por falta de permisos del super admin.
- **Órdenes y Nueva orden ya están separadas.** Hoy se le puede dar Órdenes a un Operario sin
  Nueva orden.
- **Pero no conviene darlo todavía.** Muchas reglas dicen "si no es vendedor, puede todo". Un
  Operario con Órdenes ve las de todas las tiendas y además puede cobrarlas, editarlas y, por fuera
  de la pantalla, cancelarlas, sin que nadie lo apruebe (§3).
- **Orden recomendado:** primero cerrar ese hueco, después abrir las casillas.

## 2. Por qué el Operario solo deja algunos módulos

Al crear o editar un trabajador, la pantalla muestra las casillas según el tipo de rol:

| Módulo o permiso | A quién se le ofrece hoy |
|---|---|
| Bonificaciones, Despacho, Nómina, Finanzas, Producción | Solo supervisor |
| Costos, Reserva, Entregas directas | Vendedor y supervisor |
| Crear y editar proveedores, "Ve todas las órdenes" | Solo vendedor |
| Tienda asignada | Vendedor y supervisor |
| Órdenes, Nueva orden, Clientes, Cotizaciones, Caja, Consultar costo, Estadísticas | Todos |
| Facturación, Redes, Telas, Surtir, Traslado, Compras, Encargos, asignar fechas, editar catálogo | Todos |

En varios (Bonificaciones, Despacho, Nómina, Finanzas, Entregas, "Ve todas") la pantalla además
manda "apagado" al guardar si el rol no es el esperado. Aunque se prendieran por otro lado, al
guardar la ficha se apagarían.

En el servidor, el super admin puede dar casi todo a cualquier rol. Las excepciones son las Reglas
de bonificación (las da quien ya las tiene) e "independiente" (solo vendedor o supervisor).

**Error encontrado de paso.** El formulario de crear arranca con Reserva, Proveedores, Compras y
Traslado prendidos, pensados para un vendedor. Al escoger Operario, las casillas de **Reserva** y
**Proveedores** se esconden pero **siguen prendidas y se guardan**. Un Operario nuevo queda con
Reserva (que deja mover el stock de la fábrica) sin que quien lo crea lo vea. Conviene revisar a los
creados así, por ejemplo el que se intentó crear ahora.

Además, **Gestión → Roles** solo deja escoger los 7 módulos de venta. Los demás no vienen con el rol.

## 3. Lo más importante: "si no es vendedor, puede todo"

Las reglas de Órdenes se escribieron cuando solo las usaban vendedores y supervisores: frenan al
vendedor y dejan pasar a los demás. Se comprobó así, con un Operario sin tienda y una orden de otra
tienda:

| Qué intenta | Resultado | Cómo se comprobó |
|---|---|---|
| Ver la lista y abrir una orden ajena, con precios y datos del cliente | Puede | Prueba |
| Registrar un pago en esa orden | **Puede**; el pago quedó guardado | Prueba |
| Cancelar esa orden | **Puede**; quedó cancelada. La pantalla no muestra el botón, pero el servidor lo acepta | Prueba |
| Editar esa orden | **Puede**; ningún permiso lo frenó | Prueba hasta el momento de guardar (a la base de prueba le faltaba una columna) |
| Que el cambio de plata espere aprobación | **No**: solo se le pide al vendedor | Lectura del código |

La prueba fue temporal, en una base de mentira en memoria, y ya se borró.

Dos cosas más:

- Abrir, cobrar, editar y cambiar el estado **no revisan si la persona tiene el módulo Órdenes**;
  solo la lista lo revisa. Alguien del taller o un conductor sin ese módulo podría hacerlo, aunque
  no desde los botones normales.
- Las cifras del panel de Reportes y la cartera tampoco revisan el permiso en el servidor. La
  pantalla sí esconde Reportes. Esto es por lectura del código.

**A quién le toca hoy:** el 19 de noviembre, al separar los módulos de venta, se le prendieron los
7 a todos menos conductores y despachadores, para que nadie perdiera nada. Entonces la gente de
taller que usa el programa probablemente ya tiene Órdenes y Caja. No se miró la base real; para
saber cuántos son se necesita permiso de lectura.

## 4. Qué tan independientes son los módulos

**Ya funcionan solos** (basta la casilla): Órdenes (con el problema de §3), Nueva orden, Clientes,
Cotizaciones, Facturación, Redes, Telas, Surtir, Traslado, Compras, Encargos, Reserva, Despacho,
Nómina, Costos.

**Siguen amarrados al rol.** Mostrar la casilla no basta:

| Módulo | Qué lo amarra |
|---|---|
| Finanzas | Pide ser supervisor **y** tener el permiso |
| Bonificaciones | Con el permiso se puede mirar; pagar, metas y anticipos son solo de supervisor |
| Reportes, Trabajadores, Gestión | Solo supervisor; no existe casilla |
| Cambiar el stock de Inventario | Supervisor, o vendedor en su tienda. Quedó decidido como módulo aparte en noviembre y no se hizo |
| Caja | Muestra la de la tienda de la persona. Sin tienda sale en $0 y no deja registrar movimientos |
| Nueva orden | Sin tienda asignada, la persona no puede escogerla: queda vacía, o cae sola en la primera de la lista o en Tienda Virtual, según el canal |
| Mis estadísticas | Son cifras de vendedor; a alguien de taller le salen vacías |
| Mis entregas | Solo conductor |
| Asistente de IA | Solo supervisor y vendedor |
| Chat de la orden | Supervisor, producción y vendedores |

## 5. "Todas las órdenes o solo las suyas"

Son **dos preguntas distintas** que hoy están mezcladas:

1. **¿Cuáles ve?**
   - *Las suyas y las de su tienda*: lo de siempre para un vendedor.
   - *Las de unas tiendas que se escojan*.
   - *Todas*.
   - *Solo en las que trabajó*: para taller, las que tienen un paso suyo.
2. **¿Qué puede hacer?**
   - *Solo mirar*.
   - *Cobrar*.
   - *Editar* (la plata, con aprobación de un supervisor).

   Y aparte: **¿ve precios y pagos?** Para quien revisa cuántas hay y a dónde van, no hacen falta.

**Lo que no se toca: las ventas de la tienda son de la tienda.** A un vendedor con tienda nunca se le
ofrece "solo las suyas": su mínimo es *las suyas y las de su tienda*, y ahí puede cobrar y editar
como hoy. Lo nuevo solo se **agrega** encima.

**Ver no es tocar.** Darle "todas" a alguien no le da derecho a cobrar ni editar las ajenas.
Facturación ya funciona así. Ojo: hoy un vendedor con "Ve todas las órdenes" sí puede cobrar y editar
las de otras tiendas; eso hay que decidirlo (pregunta 4).

**Cómo se haría:** las cuatro reglas que ya existen (ver, listar, cobrar y editar) dejan de preguntar
por el rol y leen la configuración de la persona. Son un solo lugar, así que Órdenes, Producción y
Carga de trabajo cambian juntas. Trae una migración que solo agrega columnas.

## 6. Propuesta por pasos

Cada paso se puede subir solo. 💰 = toca plata o permisos delicados.

**Paso 1. Cerrar el hueco** 💰 — **hecho el 2026-12-18, en `develop` sin desplegar**
- Quien no es vendedor ni supervisor no cobra, edita, cambia el estado ni cancela, salvo que se le dé
  ese permiso. Se mantiene lo que ya hacen Producción, Despacho, Facturación y los conductores.
- La plata que cambie alguien que no es supervisor siempre espera aprobación.
- El servidor revisa el permiso también al abrir una orden y en las cifras de Reportes y cartera.

**Paso 2. Ficha nueva del trabajador** — **hecho el 2026-12-18, en `develop` sin desplegar** (trae migración)
- Una sola lista de módulos, igual para todos los roles, por grupos: día a día, taller, plata.
- Cada uno dice "viene con el rol", "agregado" o "quitado". Los delicados van marcados.
- Arregla la Reserva y los Proveedores que se prenden a escondidas.
- 💰 Deja dar Nómina, Costos, Despacho y Bonificaciones (solo mirar) a cualquier rol. Se mantiene el
  registro de quién dio cada permiso.
- Lo que siga siendo solo de supervisor se ve apagado y dice por qué.

**Paso 3. Configuración de cada módulo** 💰
- Órdenes: todas o solo las suyas — **hecho el 2026-12-18, en `develop` sin desplegar** (trae migración). Lo demás de §5
  quedó decidido sin casilla: ve toda la información y no cobra ni edita.
- Caja y Nueva orden: de qué tienda.
- Inventario: ver o cambiar, y en qué tienda.
- Producción: ver o mandar. Encargos: ver o revisar. Estos dos ya existen como casillas sueltas.

**Paso 4. El rol trae más módulos de entrada** — **hecho con el paso 2**
- Gestión → Roles deja escoger todos los del día a día, no solo los 7 de venta.
- ~~Los delicados siguen sin venir con el rol~~ Cambiado por el dueño el mismo 2026-12-18: un rol puede traer
  cualquier módulo con su configuración, y la persona sale tal cual.

**Paso 5. Soltar lo que sigue amarrado al supervisor** 💰 — **hecho el 2026-12-18** (trae migración)
- Finanzas, Reportes y pagar Bonificaciones, uno por uno y solo los que el dueño quiera.
- Recomendación: dejar solo en supervisores aprobar cambios de plata (ya decidido), Trabajadores y
  Gestión.

## 7. Preguntas para el dueño

**Respuestas (2026-12-18):** 1, como se recomienda. 2, ve toda la información. 3, no cobra ni edita.
4, solo las ve; actúa en las de su tienda. 5, el Operario trae Producción, Telas, Reserva, Surtir,
Compras, Proveedores, Encargos, Herramientas e Inventario; el resto se puede activar. 6, sí, a los que él
escoja. 7, sí, un supervisor los puede seguir dando.

1. **¿Qué ve en Órdenes alguien de taller sin tienda?** Recomendado: se escoge al darle el módulo;
   si no se escoge, todas en modo solo mirar.
2. **¿Ve precios, pagos y el teléfono y la dirección del cliente?** Recomendado: dirección sí,
   precios y pagos no, salvo que se prendan.
3. **¿Alguien que no es vendedor ni supervisor debe poder cobrar o editar órdenes?** Recomendado: no
   de entrada; se prende por persona y la plata espera aprobación.
4. **Un vendedor con "Ve todas las órdenes", ¿puede cobrar y editar las de otras tiendas, o solo
   verlas?** Hoy puede.
5. **¿Qué módulos debe traer el Operario?** Recomendado: ninguno de venta; solo lo suyo del taller.
   ¿Se les quitan los que les quedaron prendidos en noviembre?
6. **¿Finanzas, Reportes y pagar Bonificaciones se podrán dar a quien no es supervisor?**
7. **Un supervisor que no es super admin, ¿puede seguir dando los delicados?** Hoy sí, a quien no es
   supervisor, y al super admin le llega aviso. Con la ficha nueva tendría más para dar (Nómina,
   Costos).

## 8. Dónde está en el código

- Casillas según el rol: `decasa-app/src/views/UsuarioCrearView.vue`, `UsuarioDetalleView.vue`.
- Guardado y rangos: `UsuarioController` (`store`, `update`), `App\Support\RangoDeUsuarios`,
  `ModulosDeVenta`, `RolController`.
- "Si no es vendedor, puede todo": `Usuario::soloVeSusOrdenes()`; `Orden::scopeVisiblesPara`,
  `laPuedeVer`, `laPuedeCobrar`, `laPuedeEditar`; `OrdenController::updateEstado`;
  `CambiosDePlata::requiereAprobacion`.
- Rutas de la orden sin permiso: `routes/api.php`, desde `GET /ordenes/{id}`, `/ordenes/{id}/pagos` y
  el grupo `/stats`.
- Módulos que se prendieron a todos: migración `2026_11_20_000002_modulos_de_venta_en_usuarios`.
- Decisiones anteriores: `docs/metodologia-de-trabajo-por-rol.md`.
