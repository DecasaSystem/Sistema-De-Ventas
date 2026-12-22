# Reemplazos en todo el sistema (análisis y diseño)

Pedido del usuario (2026-12-22): poner desde **Trabajadores** que alguien se va a reemplazar
a otro, y que eso cambie la interfaz de esa persona y la de los demás: en Surtir y Traslado
le sale la tienda donde está, ve el inventario de esa tienda, las órdenes de esa tienda más
las suyas (las que trae, para seguirlas atendiendo), y Bonificaciones lo cuenta solo, sin
registrarlo a mano.

**Estado (2026-12-22): hecho y subido a `develop` (9ff1929d), no a `main`; sin migración.** El usuario contestó §6 con "Sí, con
lo recomendado". Lo que quedó y cómo se usa está en `docs/PROYECTO.md` §7 ("Reemplazos y
apoyos"). Tests en `ReemplazoEnTodoElSistemaTest`. No se tocó el asistente de IA (`AgentService`
sigue con la tienda de la ficha).

---

## 1. Cómo está hoy

### Hay dos "tiendas de la persona" que no se hablan

| Dónde | Qué guarda | Quién lo lee |
|---|---|---|
| `usuarios.tienda_default_id` (la **sede** de la ficha) | Dónde trabaja, sin fechas | **Todo el programa**: Órdenes, Inventario, Surtir, Traslado, Caja, Citas, Redes, chat, avisos… (~130 lecturas en el servidor, ~40 en la app) |
| `tienda_reemplazos` (Bonificaciones → Reemplazos) | Quién cubre a quién, en qué tienda, `desde`/`hasta`, tipo `reemplazo` o `traslado` | **Solo Bonificaciones** (`TiendaReemplazo::pesosDelMes`, `equipoElDia`) y la meta de Mis estadísticas (`StatsController::tiendaParaMetaDe`) |

Consecuencia: un reemplazo registrado en Bonificaciones **no cambia nada más**. Quien va a cubrir
sigue viendo su tienda de siempre en Órdenes, Inventario, Surtir, Traslado y Caja.

La pantalla de Trabajadores lo dice así (`UsuarioDetalleView.vue`, junto al selector de tienda):
*"Si solo va a cubrir a alguien unos días, no cambies la tienda: regístralo en Bonificaciones →
Reemplazos."* Y si alguien sí cambia la sede para que la persona vea la otra tienda, el
servidor lo trata como **traslado definitivo** (`ComisionController::trasladarPorCambioDeSede`:
lo saca del equipo de su tienda desde el mes siguiente). Lo único que lo frena es que ya exista
un reemplazo vigente, y eso depende del orden en que se hagan las dos cosas.

Hoy, para que un reemplazo funcione en todo el programa hay que hacer dos cosas a mano:
registrarlo en Bonificaciones y cambiar la sede. Después hay que acordarse de devolverla, y si
se hace en el orden equivocado, la bonificación cambia.

### Lo que ya sirve y se puede reusar

- `tienda_reemplazos` ya tiene todo lo necesario: persona, tienda, a quién cubre, fechas y la
  revisión de choques (`ComisionController::movimientoQueChoca`: no puede estar en dos sitios a la vez
  ni ser cubierto por dos).
- `ComisionController::registrarMovimiento()` es la puerta única para crear un movimiento
  (valida, anota en la bitácora y rehace los repartos). Ya existe separada para poder llamarla
  desde otro sitio.
- `StatsController::tiendaParaMetaDe()` ya calcula "dónde está hoy" con un movimiento vigente.
  Es justo la regla que falta en el resto del programa.
- Las reglas de quién ve las órdenes (`Orden::visiblesPara` / `laDeSuTienda`) ya hacen lo que se
  pide si se les pasa la tienda correcta: **las suyas** (vendedor o covendedor, de cualquier tienda)
  **más las de la tienda donde trabaja**. Lo que vendió en su tienda de siempre lo sigue viendo,
  cobrando y editando; lo que venden sus compañeros de allá deja de salirle mientras esté afuera.

---

## 2. Módulo por módulo: qué mira hoy y qué pasa con un reemplazo

"Ficha" = `tienda_default_id`. Todos los casos de abajo miran la ficha y **ninguno mira el reemplazo**.

### Órdenes
| Sitio | Qué decide | Con reemplazo debería |
|---|---|---|
| `Orden::tiendaDelEquipo` (→ `scopeSuyas`, `laDeSuTienda`, `laPuedeCobrar`, `laPuedeEditar`) | Qué ventas de la tienda ve, cobra y edita | Usar la tienda donde está hoy |
| `Orden::scopeSuyas` / `laPuedeCobrar` / `laPuedeEditar` (`tienda_abonada_id`) | Ventas compartidas con su tienda | Usar la tienda donde está hoy |
| `Orden::laPuedeEntregarDirecto` y `OrdenController::updateEstado` (marcar lista) | Solo entrega lo que salió de su tienda | Usar la tienda donde está hoy (lo de su tienda de siempre lo entrega quien esté allá) |
| `Orden::booted` → `tienda_vendedor_id` | A qué tienda cuenta una venta digital (WhatsApp) para la meta | Usar la tienda donde está hoy (**pregunta 3**) |
| `OrdenController::update` al reasignar el vendedor (`tiendaDelNuevo`) | La orden se va a la tienda del vendedor nuevo | **Pregunta 4** |
| `Services/Cartera` | Cartera de su tienda | Usar la tienda donde está hoy |
| `OrdenMensajeController` (a quién se puede arrobar en el chat) | Vendedores de la tienda de la orden | Incluir a quien cubre ahí y sacar a quien está afuera |
| `OrdenController` y `AgregarItemsALaOrden` (aviso "venta desde otra tienda") | Avisar a los vendedores de la tienda de donde sale el mueble | Igual: a quien está hoy en esa tienda |
| `NuevaOrdenView.vue` (tienda por defecto, búsqueda de stock) | La orden nace en la tienda de la ficha | Nace en la tienda donde está hoy |
| `OrdenDetalleView.vue` (`miTienda`, botón Entregar) | Igual a lo del servidor | Lo mismo que el servidor |
| `RegistroPagoModal.vue` (en qué caja entra el efectivo) | Por defecto, la tienda de la orden | Si cobra una orden suya de su tienda de siempre, la plata entra a la caja de donde está (**pregunta 6**) |

### Inventario
| Sitio | Qué decide |
|---|---|
| `Support/QuienMueveStock` (entradas por variante, medidas, combinaciones) | El vendedor mueve el stock de **su** tienda |
| `InventarioController` (quitar stock, movimientos, detalle de lo apartado) | Solo su tienda |
| `VarianteController` (crear variante) y `ProductoController` (producto nuevo nace en su tienda) | Solo su tienda |
| `KardexController` | El kardex de su tienda |
| `InventarioView.vue` (tienda que abre, si puede editar, "Tu tienda") | La de la ficha |

Todo esto debe pasar a la tienda donde está hoy. Así la persona mueve el stock de la tienda que
cubre y deja de mover el de la suya mientras está afuera.

### Surtir
| Sitio | Qué decide | Problema con reemplazos |
|---|---|---|
| `SurtidoController::vendedoresTienda` | Lista de quién recibe, los de esa tienda primero | Quien cubre sale al final, como "de otra tienda"; la persona cubierta sale primero aunque esté de vacaciones |
| `SurtidoController::pendientes / aceptar / rechazar` | **Solo** el validador escogido (ni el supervisor) | Si el validador sale a vacaciones, el surtido queda **trabado**: nadie lo puede aceptar, solo cancelar |
| `SurtirView.vue` (etiqueta "— otra tienda") | Igual que arriba | |

### Traslado
| Sitio | Qué decide |
|---|---|
| `TrasladoController::stockTienda` | No supervisor: solo el stock de su tienda |
| `TrasladoController::store` | Solo traslada **desde** su tienda |
| `TrasladoController::index` | Lista los de origen o destino su tienda |
| `TrasladoController` aceptar/rechazar | Solo el validador o un supervisor (mismo problema de Surtir: si el validador está cubierto, nadie de la tienda lo acepta) |
| `TrasladoController` "¿lo aceptó alguien de allá?" y `Services/AvisoTraslado::genteDeLaTienda` | A quién avisar que llegó mercancía (consulta por `tienda_default_id`) |
| `SurtirView.vue` (pestaña Traslado: origen = su tienda) | |

### Otros módulos que también miran "su tienda"
Caja (`CajaController::tiendaId`: la caja que ve y donde anota egresos), Citas, Visitas, Clientes
(tienda del cliente nuevo), Clientes de redes, Redes (bandeja por tienda), Restauraciones (a quién
avisar) y `Usuario::scopeFacturadoresDe`. Ninguno sabe del reemplazo. Si se cambia la regla en un solo
sitio central, todos estos se acomodan solos.

### Lo que **no** debe cambiar
Reportes y Estadísticas que agrupan por la tienda de la ficha (`StatsController` 638, 890, 934,
1014, 1059, 1228; `ReporteController` 815), la nómina por tienda de Finanzas
(`RentabilidadTiendas`) y la ficha misma (Trabajadores, `UsuarioController`, `TiendaController`).
Son historia o "a qué tienda pertenece". Si se movieran con el reemplazo, lo que alguien vendió el
año pasado se pasaría a la tienda que está cubriendo esta semana.

---

## 3. Cómo hacerlo (recomendado)

### Una sola fuente: el renglón de `tienda_reemplazos`

**No** cambiar `usuarios.tienda_default_id` durante el reemplazo. Se descartó por esto:
- dispara `trasladarPorCambioDeSede` (traslado definitivo en Bonificaciones);
- mueve Reportes, Estadísticas y Finanzas que agrupan por la ficha;
- necesita una tarea programada que lo devuelva al terminar, y si falla la persona se queda en
  la otra tienda;
- serían dos datos que se pueden contradecir (la ficha dice una cosa y el reemplazo otra).

En cambio, **el reemplazo es la fuente y "la tienda de hoy" se calcula**:

```
tienda donde trabaja hoy =
    la tienda de un movimiento vigente hoy (hora de Bogotá), si tiene uno
    si no, la de la ficha (tienda_default_id)
```

Es la misma regla de `StatsController::tiendaParaMetaDe` (paso 1), sacada a un solo sitio.
Empieza y termina sola con las fechas: sin tareas programadas y sin nada que devolver. Y lo que
se registre o corrija en Bonificaciones → Reemplazos también cambia la interfaz, porque es el
mismo renglón.

### Piezas

1. **`Usuario::tiendaDeTrabajo(): ?int`**: la regla de arriba, recordada por petición (registrar
   la caché en `CachesDePeticion`). La ficha sigue siendo `tienda_default_id`.
2. **`Usuario::scopeTrabajanHoyEn($q, $tiendaId)`** para las consultas de "quién está en la
   tienda X": la ficha es X y hoy no está cubriendo en otra parte, **o** tiene un movimiento
   vigente hoy en X. Lo usan `AvisoTraslado`, `vendedoresTienda`, el chat, "venta desde otra
   tienda", Redes, Restauraciones y `facturadoresDe`.
3. **Cambiar las lecturas operativas** de §2 (Órdenes, Inventario, Surtir, Traslado, Caja, Citas,
   Clientes, Redes) de `->tienda_default_id` a `->tiendaDeTrabajo()`, una por una y sin tocar las de
   historia. Son unos 45 sitios del servidor. Así se hizo con `QuienMueveStock` y `facturadoresDe`.
   `StatsController::tiendaParaMetaDe` pasa a usar el mismo método.
4. **`/auth/me`**: manda `tienda_default_id` = la tienda donde trabaja hoy (así las ~40 lecturas de
   la app funcionan sin tocarlas), y aparte `tienda_ficha_id` y `reemplazo` = {tienda, a quién cubre,
   hasta}. La app ya pide `/auth/me` al volver a la pantalla (cada minuto como mucho), así que el
   cambio de tienda le llega el mismo día sin cerrar sesión. Trabajadores no se afecta: usa
   `GET /usuarios/{id}`, que sigue mandando la ficha.
5. **Aviso en la app** mientras dura: una franja arriba, por ejemplo "Estás cubriendo a Paola en
   Norte hasta el 30 dic". Así nadie se confunde de por qué ve otra tienda.
6. **Surtidos y traslados de la persona cubierta**: los acepta o rechaza el validador **o quien lo
   está cubriendo hoy en esa tienda**. No se mueve ninguna fila: al volver, los que sigan
   pendientes vuelven a ser solo suyos. Se hace en `pendientes`, `aceptar` y `rechazar` de los dos
   controladores (una función común).
7. **Trabajadores → ficha → "Va a reemplazar a alguien"**: una hoja con tienda, a quién cubre
   (lista con buscador, solo los del equipo de esa tienda), desde, hasta y nota. Llama
   `ComisionController::registrarMovimiento()` (la misma puerta del botón de Bonificaciones), así
   que valida y rehace las bonificaciones igual que hoy. En la ficha se ve el reemplazo vigente o
   próximo, con "Cambiar fechas" (llama `editReemplazo`), "Ya volvió" (pone `hasta` en ayer) y
   "Quitar". En la ficha de la persona cubierta también sale "La cubre X hasta…".
8. **Avisos** (con `NotificacionService::crear` y un tipo nuevo metido en un grupo de
   `TiposNotificacion`): a quien va a cubrir, a la persona cubierta y al equipo de la tienda.
9. **Rangos**: lo registra quien puede cambiar la tienda de esa persona en Trabajadores
   (`RangoDeUsuarios`: un supervisor normal no se lo hace a otro supervisor). Ver la pregunta 1.

### Bonificaciones: qué queda automático y qué no
- Con un reemplazo hecho desde Trabajadores, Bonificaciones queda igual que si se hubiera hecho a
  mano en Reemplazos: es el mismo renglón y la misma puerta. No cambia ninguna regla de plata.
- `registrarMovimiento` exige que la persona cubierta sea **del equipo de esa tienda** ese mes. En una
  tienda sin equipo de bonificaciones (sin meta) no se podría registrar. Ver la pregunta 2.
- Si se cambia la sede en la ficha **mientras** hay un reemplazo vigente, hoy no se hace traslado
  (está bien). Con esto, cambiar la sede ya no hace falta para cubrir. El aviso del selector de tienda
  pasa a decir "usa *Va a reemplazar a alguien*".

### Pruebas
Una clase nueva (`ReemplazoEnTodoElSistemaTest`): con un reemplazo vigente la persona ve, cobra y
edita las órdenes de la tienda que cubre y las suyas de su tienda de siempre, y no las de sus
compañeros de allá; mueve el stock de la tienda que cubre y no el de la suya; traslada desde la
tienda que cubre; acepta el surtido pendiente de la persona cubierta; al día siguiente de `hasta`
todo vuelve solo; Reportes no se mueve. Además, volver a correr `ManuelaCubrioASebastianEnElEdenTest`,
`CambioDeSedeTest`, `VerOrdenesCompartidasTest`, `TrasladoLoRecibeUnSupervisorTest` y
`SurtidoFabricaReservaTest`.

### Migración
Si se agrega el tipo "apoyo" (pregunta 2): `tipo` ya es `string(12)`, así que no hace falta
migración, solo filtrarlo en `TiendaReemplazo::queSolapan` para que no sume días al pool. Sin
"apoyo", no hay migración.

### Antes de subir
Ver en producción (solo lectura y con permiso) qué reemplazos quedarían **vigentes hoy**. Al subir,
esas personas pasan a ver la tienda que cubren apenas abran la app.

---

## 4. Orden sugerido

1. `tiendaDeTrabajo` + `trabajanHoyEn` + pruebas (no cambia nada visible).
2. Órdenes, Inventario, Surtir y Traslado (lo que pidió el usuario), con los validadores.
3. `/auth/me` + franja de aviso.
4. Trabajadores: la hoja, los botones y los avisos.
5. Caja, Citas, Clientes, Redes, chat y avisos de tienda.

---

## 5. Riesgos

- **Regla 5 de AGENT.md**: la visibilidad sigue pasando por `visiblesPara`/`laPuede*`. Solo cambia
  de dónde sale la tienda, no la regla.
- Un reemplazo **sin fecha de regreso** deja a la persona en la otra tienda hasta que alguien toque
  "Ya volvió". Ver la pregunta 5.
- Agentes de chat (Elena): no leen `tienda_reemplazos` ni la sede de los vendedores; no les afecta.

---

## 6. Preguntas para el usuario

1. **¿Quién lo registra desde Trabajadores?** ¿Cualquier supervisor (con su rango) o solo quien
   tiene Bonificaciones (hoy Reemplazos pide `acceso_comisiones`)?
2. **¿Y si va a ayudar sin cubrir a nadie?** Bonificaciones hoy no lo registra (sus ventas suman a la
   meta y cobra su 5 %). Para que vea la otra tienda haría falta un tipo **"apoyo"** que cambie la
   interfaz y no toque la bonificación. ¿Se agrega? Esto también cubre tiendas sin equipo de
   bonificaciones.
3. **Venta por WhatsApp mientras cubre**: ¿cuenta para la tienda que cubre (lo recomendado, como
   su meta en Mis estadísticas) o para la suya?
4. **Reasignar una orden a quien está cubriendo**: hoy la orden se va a la tienda del vendedor
   nuevo. ¿A la que cubre o a la de su ficha? Recomiendo la de su ficha, salvo que la orden se
   haya hecho dentro de las fechas del reemplazo.
5. **¿Fecha de regreso obligatoria?** Recomiendo que sí, que se pueda alargar, y que haya
   "Ya volvió" para cerrarlo antes.
6. **Plata en la caja**: si cobra en efectivo una orden suya de su tienda de siempre, ¿la plata entra
   por defecto a la caja de donde está? (Hoy el formulario sugiere la tienda de la orden y se puede
   cambiar.)
7. **La persona cubierta**: si sigue usando el programa (no está de vacaciones), ¿sigue viendo su
   tienda normal? Recomiendo que sí: a ella no le cambia nada.
