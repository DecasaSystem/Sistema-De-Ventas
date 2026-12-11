# Contrato con los agentes de WhatsApp e Instagram

Los agentes conversacionales (`Agente-ws`, `Agente-ig`, en el repo aparte
`Desktop/Agentes`) son parte del sistema: atienden a los clientes por chat y le
pasan al equipo lo que necesita una persona. Se conectan con este backend por
**dos vías**. Si vas a tocar algo de esta lista, lee esto antes.

## 1. Webhook `POST /api/redes/webhook`

`RedesController::webhook`. Protegido con `X-Agent-Token` = `AGENT_TOKEN`; en los
agentes la variable se llama `DECASA_AGENT_TOKEN`. Hay que rotarla en los tres sitios a la vez.

| Campo | Notas |
|---|---|
| `tipo` | `pedido`, `cita`, `asesor`, `personalizacion`, `otro` (lo desconocido pasa a `otro`) |
| `telefono` | WhatsApp: `+57…` · Instagram: `ig_<psid>`. Es la llave que cruza con `clientes_wa.telefono` del bot |
| `datos_cita` | `{nombre, ubicacion, sede_nombre, dia, fecha (ISO), hora, motivo, cita_agente_id}`. Al Tomar, `fecha` va a `citas.fecha_cita` y `cita_agente_id` a `citas.cita_agente_id`. **Cancelación:** mismo `tipo=cita` con `cancelada: true` y `cita_id` (= `citas_agentes.id`). Se cruza por id y, si la cita es vieja y no lo tiene, por el día |
| `carrito` | `[{producto, precio, cantidad}]` |
| `idempotencia` | UUID por notificación, el mismo en todos los reintentos. Sin él, se usa el hash viejo (teléfono + resumen + minuto) |
| `fuente` | `whatsapp` / `instagram` |
| `contacto` | (desde 2026-10-08) `{nombre, telefono, usuario_red, ciudad, forma_pago, presupuesto, espacio, interes, preferencias[], productos_interes[], categorias_interes[], no_quiso_dar_datos}`, todo opcional. Arma la ficha en **Clientes → Redes** (`clientes_redes`, `ClientesRedes::registrarDesdeAviso`). Solo se valida que sea un objeto: lo de adentro se limpia en el servicio para no dar 422 por un dato raro del chat. El resumen trae además una línea `Contacto: Nombre · +57…` |

Antes de transferir o confirmar un pedido, Elena pide **nombre y celular** (`core/contacto.js`):
si faltan, la herramienta no transfiere y le pide que los pregunte en un mensaje; si el
cliente no quiere darlos, transfiere igual con `no_quiso_dar_datos`. Los agentes **no leen**
`clientes_redes`.

**Tarjetas programadas (2026-11-03):** cuando el cliente pide que lo contacten más tarde
("mañana a las 11"), el agente no manda el aviso de una vez: lo deja en su propia cola de
avisos y lo envía 10 minutos antes de esa hora (solo en horario de atención). La tarjeta llega
como cualquier otra (`asesor` o `personalizacion`) y su `resumen` empieza con
`⏰ CONTACTAR EL <día> A LAS <hora>`. El sistema de ventas no tiene que cambiar nada.

### `POST /api/agentes/clientes-redes` (sin tarjeta)

`ClienteRedController::desdeAgente`, middleware `agente`. Elena pide nombre y celular
**temprano** (aunque no transfiera) y los guarda con la herramienta `guardar_contacto`; también
se llama al actualizar lo que busca (`recordar_preferencia` con `interes`) o al mandar un
catálogo. Cuerpo: `{fuente, telefono (número del chat o ig_<psid>), contacto, contacto_url}`.
No crea tarjeta ni avisa a nadie. Solo **crea** la ficha si `contacto` trae nombre o celular;
si ya existe, la actualiza. Responde `{ok, guardado}` y nada más (regla: los agentes nunca
reciben datos de clientes). Sin cola de reintentos: si falla, la próxima sincronización o el
aviso de transferencia llevan lo mismo.

Respuestas: `201` creada, `200` repetida (idempotencia), `401` token, `422`
validación. **Un 4xx hace que el agente descarte el aviso y alerte**; un 5xx o
un timeout hacen que lo reintente hasta por un día. No devuelvas 4xx por errores
transitorios.

**Tarjetas del Instagram en modo "solo comentarios"** (2026-12-10). El `resumen` empieza por
"Respondió por DM", "Escribió por DM" o "Mientras lo atienden", y trae qué comentó, el
enlace a la publicación ("Publicación: …") y el catálogo que se le mandó ("Le enviamos: …").
`RedesView → abrirContacto` las reconoce por ese comienzo. Para ellas, "Abrir IG" copia un
saludo que sigue la conversación, sin presentarse con nombre y sin el resumen. Ese resumen es
una nota para el asesor y, pegado al cliente, delataría el paso de la IA a una persona. Si se
cambia ese comienzo, hay que cambiarlo en los dos lados.

### `GET /api/agentes/pedidos?telefono=…` (solo WhatsApp)

`AgentePedidosController`. Mismo token (middleware `agente` = `TokenDelAgente`, que ahora
protege también el webhook). "¿Cómo va mi pedido?": devuelve las órdenes del cliente cuyo
teléfono (o `contacto_telefono`) termina en los mismos 10 dígitos: `referencia`, `estado` en
palabras, `fecha_compra`, `entrega_estimada` (`Orden::fechaEntregaEstimada`), `entregados` /
`unidades` (`resumenEntrega`) y nombres de `productos`. **Nada de montos, saldo, pagos,
vendedor, tienda, dirección ni notas** (decisión del dueño, 2026-10-08). Sin borradores,
cotizaciones ni anuladas; las entregadas o canceladas solo de los últimos 60 días. El agente
consulta solo el número desde el que escribe (Twilio lo verifica), nunca otro que le dicten.

## 2. La base de datos (la misma de Aiven)

### Lo que los agentes LEEN de tablas de Laravel

No renombres ni borres estas columnas sin cambiar antes los agentes
(`core/contrato-bd.js` allá; al arrancar lo comparan con el esquema y alertan):

| Tabla | Columnas |
|---|---|
| `productos` | id, nombre, precio_base, foto_url, foto_url_2 (foto adicional: `enviar_foto` manda las dos y el reconocimiento de fotos del cliente compara con las dos, 2026-10-30), medidas, material, categoria, activo, descripcion, piezas_por_juego, precio_pieza. Con `piezas_por_juego` el bot dice que el precio es **del juego** y da la pieza suelta como `Producto::precioPieza` |
| `inventario` | producto_id, tienda_id, cantidad_disponible, cantidad_reservada |
| `tiendas` | id, nombre, es_fabrica, activa. Los ids de las sedes están en `negocio.json` de los agentes; cada hora comparan con `activa` y **dejan de ofrecer para citas la sede cuya tienda esté cerrada**, y alertan. **Desde 2026-12-10 (opcionales, ver "Sedes y horario" abajo):** ciudad, direccion, es_independientes, visible_publico, nombre_publico, maps_url, horario. `telefono` es **interno**: no se le da al cliente |
| `producto_variante_configs` | producto_id, tipo_variante_id, opcion_id, precio_adicional (**precio absoluto**, 0 = precio_base), piezas_por_juego (opcional, consulta aparte). Con dos o más tipos con precio, el sistema suma; el bot **no** cotiza esa combinación, la pasa a un asesor (`core/precio-variantes.js`) |
| `tipos_variante` | id, nombre, afecta_precio, activo |
| `tipo_variante_opciones` | id, nombre, activo |
| `producto_variantes` | producto_id, medida, precio_variante, activo |
| `herramientas` | clave (`catalogo_*`), contenido, activo, orden. Es la fuente de los catálogos que manda el bot |
| `configuracion` | clave, valor. Respaldo viejo de catálogos (no borrar las filas `catalogo_*` todavía) |
| `conversaciones_wa` | telefono, estado, tipo, created_at. El bot se calla si hay una tarjeta `tomada`. "Archivar terminadas" llena `archivada_at`; **no borres filas**: el bot las mira para saber si un asesor ya atendió |

| `catalogos`, `catalogo_paginas` | nombre, slug, activo, orden · id, catalogo_id, imagen_url, **nombre**, orden. Catálogos visuales de Gestión (opcionales para el bot). `catalogo_paginas.nombre` (2026-10-30) es el nombre interno de la hoja: el bot lo usa para mandar una hoja puntual; el cliente no lo ve (ve la `nota`) |

### Sedes y horario de atención (desde 2026-12-10, migración `2026_12_10_000001_sedes_y_horario_fuente_unica`)

Este sistema es la **única fuente** de las sedes y del horario (usuario, 2026-12-09). Lo
mismo arma el panel Herramientas del asesor (`SedesYHorario::herramientasAutomaticas`), así
que lo que copia el asesor y lo que dice Elena no se pueden separar. Los agentes lo leen de
la base cada 30 minutos y usan su `negocio.json` de respaldo si algo falta. **Todo es
opcional**: sin las columnas, la clave o la tabla, el sistema sigue igual.

**Sedes que se le dicen al cliente** (la misma regla que `SedesYHorario::sedesPublicas`):

```sql
SELECT id, COALESCE(NULLIF(TRIM(nombre_publico), ''), nombre) AS nombre,
       ciudad, direccion, maps_url, horario
FROM tiendas
WHERE activa = 1 AND visible_publico = 1 AND es_fabrica = 0 AND es_independientes = 0
  AND direccion IS NOT NULL AND direccion <> ''
ORDER BY id
```

| Columna | Tipo | Qué es |
|---|---|---|
| `visible_publico` | bool, default 0 | Es un lugar que el cliente puede visitar. Bodega Fábrica, Tienda Virtual, Independientes y Feria van en 0 |
| `nombre_publico` | varchar(80), null | Cómo se le dice al cliente ("Av. Bolívar", "Unicentro"). Null → `nombre` |
| `maps_url` | varchar(500), null | Enlace https de Google Maps. Null → el bot puede buscar `direccion, ciudad` en el mapa |
| `horario` | JSON, null | Solo si esa sede abre distinto del general. **Misma forma** que el horario general. Null → el general |
| `telefono` | — | Interno. **No se le da al cliente** (usuario, 2026-12-09) |

**Horario general**: `configuracion` con `clave = 'horario_atencion'`, `valor` JSON. Un
solo horario (usuario, 2026-12-09: no hay uno de tiendas y otro de redes; el que usan los
agentes es este). Horas `"HH:MM"` en 24 h, hora de Colombia. Un grupo en `null` = ese día
no se abre. `ultima_cita` puede ser `null` (sin límite aparte del cierre).

```json
{
  "lunes_a_viernes": { "abre": "08:00", "cierra": "17:00", "ultima_cita": "16:00" },
  "sabado":          { "abre": "08:00", "cierra": "12:00", "ultima_cita": "11:00" },
  "domingo":         null,
  "cerrado_en_festivos": true
}
```

El servidor garantiza al guardar (Gestión → Ajustes, `PATCH /api/ajustes-sistema`
`horario_atencion`): las tres llaves de días siempre están, `cierra > abre` y
`abre ≤ ultima_cita < cierra`. Un valor que no cumpla (editado a mano en la base) el sistema
lo trata como "no hay horario"; el bot debería hacer lo mismo y usar su respaldo. El margen
de cierre para transferencias (`margenCierreTransferenciaMin`) **no** está aquí: sigue en
`negocio.json`.

**Días especiales**: tabla `dias_especiales` (Gestión → Ajustes). Uno por fecha y sede, o
uno por fecha para todas. El de una sede manda sobre el de todas ese día. Los festivos de
Colombia **no** se cargan aquí: los agentes los calculan solos.

| Columna | Tipo | Qué es |
|---|---|---|
| `fecha` | date | El día |
| `tienda_id` | FK `tiendas`, null | null = todas las sedes |
| `cerrado` | bool | Ese día no se abre |
| `abre`, `cierra` | varchar(5) `"HH:MM"`, null | Si no está cerrado, el horario de ese día (`cierra > abre`). Null si está cerrado |
| `nota` | varchar(200), null | "Nochebuena", "Inventario": se le puede decir al cliente |

Las filas que había escritas a mano en Herramientas (sección "Sedes" y el texto "Horario de
atención") quedaron con `activo = 0`; no se borraron.

### Enlaces públicos que mandan los agentes

`enviar_catalogo` busca en este orden y manda el primero que exista:

1. Catálogo de Gestión → Catálogos (visual): `https://<app>/c/<slug>`, si está activo y
   tiene páginas. Es el catálogo oficial; reemplazó a los PDF de Drive.
2. Página de la sección del inventario: `https://<app>/catalogo/<categoría>`, la misma del
   botón Compartir de Inventario (`CatalogoPublicoController::seccion`). Existe para toda
   categoría con productos activos, aunque no tenga catálogo (p. ej. Cunas).
3. Enlace viejo de Herramientas (`herramientas.clave = catalogo_*`), solo si no hay nada de
   lo anterior. Si da 404/410 no se manda, y el bot alerta por Telegram.

**Una hoja puntual** (2026-10-30): `enviar_catalogo` acepta `hoja` (el nombre que la tienda le puso en Gestión → Catálogos, o lo que busca el cliente). Si encaja una sola hoja (todas las palabras pedidas están en su nombre), el bot manda la imagen de esa hoja (Cloudinary, 1600 px) y el enlace `https://<app>/c/<slug>?hoja=<id>`, que abre el visor en esa hoja (va por **id**, no por posición: la portada se adelanta y el orden cambia). Si encajan varias, manda el catálogo completo y pregunta cuál; si ninguna, el catálogo completo. Al mandar un catálogo visual, la respuesta de la herramienta le lista al modelo los nombres de sus hojas. `GET /api/c/{slug}` devuelve el `id` de cada hoja (no su nombre). **No cambiar `?hoja=` sin avisar a los agentes.**

Sin categoría ("el catálogo") el bot manda la portada `https://<app>/c`. La categoría se
compara por palabras (sin tildes ni conectores, singular/plural) y tienen que ser las
mismas: lo ambiguo ("sillas") se le pregunta al cliente.

`<app>` sale de `catalogoPublico.urlBase` en `negocio.json` de los agentes (o la variable
`CATALOGO_PUBLICO_URL`). **Si cambian estas rutas del front, el dominio de Vercel o la forma
de comparar la categoría en `CatalogoPublicoController::normalizar`, avisar a los agentes.**

### Lo que los agentes ESCRIBEN (tablas suyas, sin migración de Laravel)

`clientes_wa`, `estado_usuario`, `conversaciones`, `pedidos`, `citas_agentes`,
`producto_imagen_hash`, `wa_*`, `ig_*`. Las crean los agentes al arrancar.
**No las toques desde migraciones de Laravel.** Laravel solo escribe
`estado_usuario.transferido` (`RedesController::silenciarBot`, al Tomar/Terminar)
y lee `wa_eventos` / `ig_eventos` para `/redes/metricas`.

### Categorías

Los agentes conocen las categorías de `categorias` / `mapaCategoriasBD` en su
`negocio.json`. Si en Inventario aparece una categoría nueva, sus productos se venden igual
(las búsquedas y la foto usan la base), pero el bot avisa una vez por Telegram para que se
le ponga nombre en `negocio.json`.

Desde 2026-10-29 un supervisor puede **renombrar o juntar** categorías (Inventario →
Categorías). Cada cambio queda en `categorias_renombradas` (`nombre_viejo`, `clave_vieja`,
`nombre_nuevo`; tabla opcional del contrato). El bot la lee al arrancar y cada hora y agrega
el nombre nuevo a su `mapaCategoriasBD` con la clave del viejo (`aplicarRenombres`), así que
una renombrada no sale como "nueva". Una categoría que el bot no conocía sigue avisando.
Los links `/catalogo/<nombre viejo>` siguen abriendo (`CatalogoPublicoController::seccion`).

## 3. Reglas de este sistema que el bot copia (cambiarlas en los dos lados)

| Regla aquí | Dónde está en el agente | Qué pasa si cambia solo aquí |
|---|---|---|
| Precio de variante = suma de `precio_adicional` de lo elegido (0 → `precio_base`), sin mirar `afecta_precio` (`NuevaOrdenView`) | `core/precio-variantes.js` | El bot cotiza distinto de lo que se cobra. Con 2+ tipos con precio, el bot no suma: pasa a un asesor |
| Venta por juego: `piezas_por_juego`, `Producto::precioPieza()` y `piezasDelJuego()` (por opción) | `core/precio-variantes.js → infoVentaPorJuego` | El bot dice el precio del juego como si fuera de una pieza |
| Stock libre = `cantidad_disponible − cantidad_reservada` | `consultarStock` en los `db.js` | Solo afecta `/debug-stock` (el bot no promete stock al cliente) |
| Tienda cerrada: `tiendas.activa = 0` (+ `cerrada_en`) | `negocio.json → sedes[].activa` + `verificarSedes` cada hora | El bot deja de ofrecerla solo y alerta para actualizar `negocio.json` |
| **Sedes** (nombre, dirección, ciudad, mapa): `tiendas` con `visible_publico` (desde 2026-12-10). El teléfono no sale | Se leen de la base cada 30 min; `negocio.json → sedes` queda de respaldo | — (los lee de la base). Si el bot todavía usa su copia, dice otra dirección que la del asesor |
| **Horario de atención**: `configuracion.horario_atencion` + `tiendas.horario` + `dias_especiales` (desde 2026-12-10) | Se lee de la base cada 30 min; `negocio.json → horario` queda de respaldo | — (lo lee de la base). Si el bot todavía usa su copia, dice que hay alguien atendiendo a otra hora |
| Categorías de `productos.categoria` | `negocio.json → categorias / mapaCategoriasBD` | Se vende igual; el bot alerta "categoría nueva" para nombrarla |
| Catálogos: Gestión → Catálogos (`/c/<slug>`) y sección de Inventario (`/catalogo/<cat>`) | `core/catalogos.js` | — (los lee de la base) |
| Estados de una orden y sus nombres para el cliente | `AgentePedidosController::ESTADOS` (aquí) | Un estado nuevo sale como "En proceso" hasta agregarlo |
| Formas de pago: efectivo, transferencia, tarjeta, Addi | `negocio.json → pagos` | El bot ofrece una forma de pago que no existe |
| Teléfono del cliente: se compara por los últimos 10 dígitos | `AgentePedidosController` | — |
| Descuento por pago en efectivo o transferencia: **5 %**; más lo decide un asesor (dueño, 2026-10-08). Tarjeta y Addi sin descuento | `negocio.json → pagos.descuentos.porcentaje` + `negocio.conDescuentoEfectivo` (el código calcula la cifra) | El bot promete un porcentaje que ya no es |
| Celular: `+57` + 10 dígitos (3… o 60…) | `core/contacto.js → normalizarTelefono` y `ClientesRedes::telefono` | La ficha y el bot guardan el número en formatos distintos |

Decisiones del dueño que viven en los agentes (2026-10-08): **no se abre en festivos**
(los agentes los calculan solos, Ley Emiliani); Circunvalar cerró el 2026-08-27.
