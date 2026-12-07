# Análisis del sistema: bugs, velocidad y fotos (2026-12-05)

Pedido del usuario: revisar el sistema entero en busca de errores, ver qué se puede
acelerar y que las fotos se puedan abrir en grande en todo lado.

Cómo se hizo: no a ojo. Pruebas automáticas, el medidor de rendimiento del repo
(`scripts/perf/medir.sh`, 8.000 órdenes sintéticas y 200 ms por consulta como en
producción) y cruces mecánicos entre el front y el back. Lo que no se pudo medir se dice.

---

## 1. Lo que se hizo (sin subir, sin migración, solo front)

| # | Qué | Archivo |
|---|-----|---------|
| 1 | **Toda foto se abre en grande al tocarla**, también las que se agreguen después. Antes solo las envueltas en un enlace o con un `@click` a mano. Regla en un solo sitio; App.vue escucha los toques. Lupa en el cursor. Las de una misma fila se pasan deslizando. | `utils/fotoTocable.js`, `App.vue`, `main.css`, `VisorFoto.vue` |
| 2 | El asistente de IA se descarga aparte: el paquete inicial que baja todo el mundo pasó de **318 KB a 264 KB** (−17 %). | `App.vue` |
| 3 | Una consulta que se queda colgada en el celular ya no deja la pantalla cargando para siempre: a los 100 s da error (Render corta igual a los ~100 s). Solo GET; las subidas no se cortan. | `api/index.js` |
| 4 | El Excel de Costos se llamaba con la fecha de mañana después de las 7 p. m. | `costos/TabProductos.vue` |

**Cuál foto NO se abre sola:** la que está dentro de algo que ya hace otra cosa al tocarla
(botón, enlace, tarjeta con `cursor-pointer`, label), la que lleva `data-sin-visor`, el logo
y los íconos de la app, y las de menos de 28 px. Si una foto nueva no debe abrir, se le pone
`data-sin-visor`; si varias deben pasarse juntas aunque estén lejos, `data-galeria` en el
contenedor. Revisado con un analizador de las plantillas: los 127 `<img>` de la app; los
únicos que estaban dentro de un `@click` son fondos de modal con `.self` (no chocan).

Verificación: `vite build` sin errores; la regla probada en Chrome con 8 casos (suelta, fila,
dentro de botón, dentro de tarjeta, logo, ícono, `data-sin-visor`, foto recién tomada).
**No probado dentro de la app completa con datos** (no hay backend local).

---

## 2. Lo que se revisó y está bien

- **Pruebas del backend: 1.583 de 1.583 pasan** (suite completa).
- **Cada llamada del front existe en la API:** ~718 llamadas contra 597 rutas, ninguna rota
  ni con el método equivocado.
- Ninguna pantalla manda a un nombre de ruta que no existe.
- Ningún `Notificacion::create` directo, ningún canal público de tiempo real, ninguna
  consulta que meta lo que manda el usuario dentro de SQL crudo.
- Los relojes (`setInterval`) y escuchas de la ventana se limpian al salir de cada pantalla
  (una excepción menor, abajo).

---

## 3. Velocidad: dónde se va el tiempo (medido)

Consultas por endpoint y tiempo estimado con 200 ms por consulta (la base está lejos):

| Endpoint | Consultas | Estimado | Tamaño | Qué pasa |
|---|---|---|---|---|
| `/comisiones/por-pagar` (Listas) | **227** | **~48 s** | 215 KB | Recalcula mes por mes. Ya conocido; es la pantalla más lenta del sistema. |
| `/despacho/cola` | 9–10 | ~10 s* | 8,9 MB* | Manda la orden completa con todos sus productos: ~4,5 KB y ~4 ms de CPU por orden, casi todo en convertir a JSON. |
| `/carga-trabajo` | 20 | ~9,5 s* | 1 MB | Mucha CPU; parte puede ser la emulación de funciones de MySQL en SQLite. |
| `/stats/cartera` | 3 | 1,4 s | 1 MB | Manda todas las órdenes con saldo de una vez. |
| `/reportes/pendientes` | 3 | 0,6 s | 860 KB | Igual: la lista entera. |
| `/auth/me` | 7–9 | 1,5–1,9 s | — | Se pide al volver a la app. |

\* Con 1.971 órdenes en la cola sintética; la cola real es mucho más corta. Para saber si
pesa de verdad hay que contar cuántas órdenes tiene la cola en producción (solo lectura,
con tu permiso).

**Lo que más aceleraría todo, en orden:**
1. **Terminar la mudanza a Virginia** (`docs/mudanza-virginia.md`). Hoy cada consulta cuesta
   ~200 ms porque la base (Nueva York) y el servidor (Oregón) están lejos; juntos bajaría a
   ~2–5 ms y **todas** las pantallas irían varias veces más rápido sin tocar código. Después,
   cerrar la lista de IPs de Aiven (está abierta a todo internet).
2. **Listas de Bonificaciones:** guardar el resultado de cada mes ya cerrado (no cambia) y
   recalcular solo lo abierto. Toca plata: necesita prueba diferencial byte a byte.
3. **Cola de Despacho:** mandar solo los campos que pinta la pantalla.
4. **Cartera y Pendientes:** paginar o mandar solo los totales y abrir el detalle al tocar.

---

## 4. Errores conocidos que siguen abiertos (no se tocaron: necesitan decisión o son de inventario/plata)

1. ~~Quitar un producto en Editar orden suelta su reserva pero no la de su variante ni la de
   su combinación tela × medida~~ **Arreglado el mismo día** (usuario: "sí, arréglalo"): ahora
   pasa por `soltarApartadoItem`, la misma puerta que cancelar y eliminar la orden. De paso,
   soltaba la cantidad entera aunque algo ya se hubiera entregado (le quitaba el apartado a
   otra orden); ahora suelta solo lo que falta por entregar. Pruebas al final de
   `AgregarProductoAlEditarTest` (fallan con el código viejo).
   **Revisado en producción el 2026-12-07 (solo lectura, con permiso; la sesión de MySQL
   rechazaba escrituras): no hay nada descuadrado.** Lo apartado en el inventario (81 unidades
   en 54 filas de producto, 2 de tela, 1 de tela × medida) es exactamente lo que esperan las 58
   líneas de órdenes abiertas; no hay surtidos pendientes apartando. Desde agosto se han quitado
   10 productos en Editar orden, pero casi nada se vende con la tela marcada (hoy 2 líneas), así
   que el bug no alcanzó a dejar nada pegado. No hay que corregir datos.
   De paso: la cola real de Despacho es corta (10 órdenes listas + las del taller con algo
   listo), así que el peso de `/despacho/cola` de la tabla de la §3 no se nota hoy.
2. **Un 401 de una petición de fondo cierra todos los perfiles** del aparato, no solo el que
   falló.
3. **Caja:** el efectivo cobrado al entregar nunca entra a la caja; marcar a alguien
   independiente saca de la caja de su tienda todo su efectivo viejo. Decisiones del dueño
   pendientes (ver `MEMORY.md`, "La caja registra todo").
4. **Bonificaciones:** corregir o quitar un pago de un mes ya pagado que deja la orden bajo el
   50 % no descuenta lo cobrado de más.
5. Menor: al soltar el recorte de un video, una escucha de `pointercancel` queda pegada hasta
   el siguiente gesto (`AgregarVideo.vue`). Sin efecto visible.

---

## 5. Lo que este análisis no cubre

No es una lectura línea por línea de todo (el back tiene controladores de 4.000+ líneas).
Se priorizó lo que se puede probar con datos. Las cifras de velocidad son con datos
sintéticos; las reales salen del log `[lenta]` y la cabecera `Server-Timing` en Render.
