<?php

namespace App\Support;

use App\Http\Controllers\ComisionController;
use App\Services\ComisionIndependientes;

/**
 * Las reglas con las que se calcula una comisión, en un solo sitio.
 *
 * Hasta ahora cada cifra —el 5 %, el ÷ 1,19, el 5,5 % del datáfono, el 50 %
 * pagado, el día 20, la mitad de una venta compartida— estaba escrita a mano
 * en el cálculo, a veces en cinco sitios y dentro de SQL. El dueño quiere
 * poder cambiarlas sin programar "por si algún día cambia el funcionamiento
 * de todo" (2026-10-26, `docs/plan-comisiones-personalizables.md`).
 *
 * Fase 0: el cálculo ya no tiene cifras propias, las pide aquí. Sin cambiar
 * nada, cada regla vale lo mismo que valía en el código (comprobado con la
 * prueba diferencial: respuestas idénticas byte a byte).
 *
 * Fase 1: cada regla puede tener filas en `comision_reglas` con "desde qué
 * mes" y por alcance —persona > tienda > general—, como los conceptos de
 * `CostoEmpleador`. Por eso quien pregunta dice SIEMPRE de qué mes es la
 * comisión y, si aplica, de qué tienda y de qué persona: manda la regla
 * vigente en el mes de la venta, no la de hoy, y cambiar una regla desde
 * noviembre no mueve agosto. Sin filas, todo da lo de siempre.
 *
 * En cada nivel manda la última fila hasta ese mes. Una fila con valor nulo
 * en una tienda o una persona quiere decir "desde aquí, sin excepción":
 * vuelve a regir el nivel de arriba.
 *
 * Una cifra nueva del cálculo de comisiones se agrega al catálogo, no se
 * escribe suelta en el código.
 */
class ReglasComision
{
    /**
     * El catálogo: qué se puede ajustar, cuánto vale si nadie lo cambia (lo
     * mismo que hacía el código) y a qué niveles se puede cambiar.
     *
     * tipo: 'fraccion' (0,05 = 5 %), 'numero', 'entero', 'si_no', 'lista', y
     * 'opcion': una forma de calcular escogida de una lista cerrada que el
     * código sabe hacer (`opciones`: valor => [nombre, explica]). La primera
     * opción es siempre lo que hacía el código antes de poder escoger.
     */
    public const CATALOGO = [
        // ── Porcentajes ──────────────────────────────────────────────────
        'pct_pool' => [
            'tipo' => 'fraccion', 'defecto' => ComisionController::PORCENTAJE_DIRECTO, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Porcentaje de la bonificación de la tienda',
            'explica' => 'Lo que el equipo se reparte de lo vendido por encima de la meta.',
        ],
        'pct_individual' => [
            'tipo' => 'fraccion', 'defecto' => ComisionController::PORCENTAJE_DIRECTO, 'alcances' => ['general', 'tienda', 'usuario'],
            'nombre' => 'Porcentaje individual',
            'explica' => 'Lo que cobra de sus ventas quien no reparte la bonificación de la tienda: tienda sin meta, tienda que no comparte, o alguien de fuera del equipo.',
        ],
        'pct_restauracion' => [
            'tipo' => 'fraccion', 'defecto' => ComisionController::PORCENTAJE_DIRECTO, 'alcances' => ['general', 'tienda', 'usuario'],
            'nombre' => 'Porcentaje de una restauración',
            'explica' => 'Sobre el valor de la restauración. En una tienda que comparte, ese porcentaje se parte entre los que estaban ese día.',
        ],

        // ── IVA ──────────────────────────────────────────────────────────
        'iva_divisor' => [
            'tipo' => 'numero', 'defecto' => ComisionController::IVA, 'alcances' => ['general'],
            'nombre' => 'Divisor del IVA',
            'explica' => 'Por cuánto se divide el valor para quitarle el IVA (1,19 = IVA del 19 %).',
        ],
        'iva_en_venta' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Quitar el IVA a las ventas',
            'explica' => 'Antes de sacar el porcentaje de una venta (y de la bonificación de la tienda) se le quita el IVA.',
        ],
        // Una FV2 es venta sin IVA: no hay IVA que quitarle (usuario,
        // 2026-11-25: "a ningún FV2, ni de vendedores ni de nadie"). El
        // defecto es lo de antes (se le quitaba, salvo la marcada a mano); la
        // migración 2026_11_26_000002 lo apaga desde el primer mes sin pagar.
        'iva_en_fv2' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Quitar el IVA a las FV2',
            'explica' => 'Con "No", la FV2 se bonifica entera: en el 5 % de quien la vendió, de quien la comparte, '
                . 'del almacén y dentro de la bonificación de la tienda. Con "Sí" se le quita como a cualquier venta '
                . '(salvo la que se marcó a mano "no se resta el IVA").',
        ],
        'iva_en_restauracion' => [
            'tipo' => 'si_no', 'defecto' => false, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Quitar el IVA a las restauraciones',
            'explica' => 'En la restauración se cobra mano de obra: hoy no se le quita el IVA.',
        ],

        // ── Datáfono ─────────────────────────────────────────────────────
        'franquicia_pct' => [
            'tipo' => 'fraccion', 'defecto' => ComisionController::COSTO_TARJETA, 'alcances' => ['general'],
            'nombre' => 'Lo que se queda la franquicia',
            'explica' => 'De lo pagado con estos medios, esta parte no le llega a la empresa y nadie bonifica sobre ella.',
        ],
        'franquicia_metodos' => [
            'tipo' => 'lista', 'defecto' => ['tarjeta', 'addi'], 'alcances' => ['general'],
            'nombre' => 'Medios de pago con franquicia',
            'explica' => 'Solo para bonificaciones. El descuento condicionado y Finanzas tienen su propia lista (Orden::METODOS_CON_FRANQUICIA).',
        ],

        // ── Cuándo se cobra ──────────────────────────────────────────────
        'req_pagado_pct' => [
            'tipo' => 'fraccion', 'defecto' => 0.5, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Lo que el cliente tiene que haber pagado para cobrar',
            'explica' => 'Parte de la orden entera que el cliente debe haber pagado para que la bonificación de esa venta se pueda pagar.',
        ],
        'req_pagado_restauracion' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Las restauraciones también esperan ese pago',
            'explica' => 'Dueño, 2026-10-23: las restauraciones esperan el 50 % pagado como las ventas.',
        ],
        'meta_req_pagado_pct' => [
            'tipo' => 'fraccion', 'defecto' => 0.5, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Lo que el cliente tiene que haber pagado para sumar a la meta',
            'explica' => 'Una venta suma a la meta y a la bonificación de la tienda cuando el cliente pagó esta parte. En 0 cuenta todo lo vendido.',
        ],
        'dia_pago' => [
            'tipo' => 'entero', 'defecto' => 20, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Día de pago',
            'explica' => 'Día del mes en que la bonificación queda disponible.',
        ],
        'meses_espera' => [
            'tipo' => 'entero', 'defecto' => 1, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Meses de espera',
            'explica' => 'Cuántos meses después de la venta (o del cierre del trimestre) llega su día de pago.',
        ],
        // Cada mes o cada trimestre, con fecha (dueño, 2026-11-04, tras pasar
        // Unicentro a mensual desde julio). Antes solo se podía cambiar en la
        // tienda y valía para todo lo no pagado, sin fecha. Solo puede empezar
        // el primer mes de un trimestre (enero, abril, julio, octubre): así un
        // trimestre nunca queda partido y nada se paga dos veces.
        'periodicidad' => [
            'tipo' => 'opcion', 'defecto' => 'de_la_tienda', 'alcances' => ['general', 'tienda'],
            'nombre' => 'Cada cuánto se liquida la bonificación de la tienda',
            'explica' => 'Cada mes o por trimestre (los tres meses juntos, se paga al cerrar). Empieza siempre el primer mes de un trimestre: enero, abril, julio u octubre.',
            'opciones' => [
                'de_la_tienda' => ['nombre' => 'Lo que dice la tienda',
                    'explica' => 'Lo que está escogido en Bonificaciones → Metas ("Se liquida").'],
                'mensual'      => ['nombre' => 'Cada mes',
                    'explica' => 'Cada mes con su meta y su bonificación de la tienda; se paga el día de pago del mes siguiente.'],
                'trimestral'   => ['nombre' => 'Por trimestre',
                    'explica' => 'Los tres meses del trimestre suman en una sola bonificación de la tienda; se paga al cerrar el trimestre.'],
            ],
        ],

        // ── Repartos ─────────────────────────────────────────────────────
        'reparto_pool' => [
            'tipo' => 'opcion', 'defecto' => 'dias', 'alcances' => ['general', 'tienda'],
            'nombre' => 'Cómo se reparte la bonificación de la tienda',
            'explica' => 'Entre los del equipo de la tienda (con quien llegó a cubrir).',
            'opciones' => [
                'dias'    => ['nombre' => 'Por días',
                    'explica' => 'Cada uno se lleva según los días que estuvo en la tienda. Si nadie faltó, todos lo mismo.'],
                'iguales' => ['nombre' => 'Partes iguales',
                    'explica' => 'Todos los que estuvieron ese mes se llevan lo mismo, aunque uno haya estado menos días.'],
            ],
        ],
        // Quien llega a cubrir (dueño, 2026-10-29: "en vez de pagar por días
        // en la tienda pagar por ventas hechas por ese vendedor en esa tienda
        // con cierto porcentaje"). Lo escogió así: solo el reemplazo (no el
        // traslado ni el equipo), sus ventas de esos días no suman a la meta ni
        // al pool —no se paga dos veces la misma venta—, y quien faltó pierde
        // esos días: su parte se reparte entre los que estaban.
        'reparto_reemplazo' => [
            'tipo' => 'opcion', 'defecto' => 'dias', 'alcances' => ['general', 'tienda'],
            'nombre' => 'Cómo cobra quien llega a reemplazar',
            'explica' => 'Solo los reemplazos (quien cubre a alguien del equipo). Un traslado entra siempre al equipo por días.',
            'opciones' => [
                'dias'       => ['nombre' => 'Entra a la bonificación de la tienda por días',
                    'explica' => 'Se lleva la parte de la bonificación de la tienda de los días que cubrió, y quien faltó pierde esos días. Sus ventas suman a la meta.'],
                'sus_ventas' => ['nombre' => 'Un porcentaje de lo que vendió',
                    'explica' => 'Cobra el "Porcentaje de quien reemplaza" sobre lo que vendió en esa tienda esos días. Esas ventas no suman a la meta ni a la bonificación de la tienda, '
                        . 'y quien faltó igual pierde esos días: su parte se reparte entre los que estaban.'],
            ],
        ],
        'pct_reemplazo' => [
            'tipo' => 'fraccion', 'defecto' => ComisionController::PORCENTAJE_DIRECTO, 'alcances' => ['general', 'tienda', 'usuario'],
            'nombre' => 'Porcentaje de quien reemplaza',
            'explica' => 'Solo con "Un porcentaje de lo que vendió": sobre lo que vendió en la tienda los días que cubrió (sin IVA en las ventas). '
                . 'Espera el mismo pago del cliente y el mismo día de pago que las demás. Por tienda: la tienda que cubrió.',
        ],
        // Si una restauración se paga aunque la tienda no llegue a la meta.
        // Hoy sí (es mano de obra, va aparte del pool); el dueño preguntó por
        // ella el 2026-11-04 al ver agosto de Unicentro, y queda escogible.
        'restauracion_espera_meta' => [
            'tipo' => 'si_no', 'defecto' => false, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Las restauraciones esperan la meta',
            'explica' => 'Apagado (lo de siempre), una restauración se paga aunque la tienda no llegue a la meta. Encendido, en esa tienda solo se paga '
                . 'si la tienda llegó a la meta de ese mes (o del trimestre). No cambia su porcentaje ni el bolsón de los independientes.',
        ],
        'restauracion_suma_meta' => [
            'tipo' => 'si_no', 'defecto' => false, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Las restauraciones cuentan como ventas',
            'explica' => 'Encendido, en esa tienda una restauración es una venta más: suma a la meta, entra a la bonificación de la tienda '
                . '(sin IVA, como toda venta de la bonificación de la tienda) y ya no se paga aparte con su porcentaje ni se reparte por días. '
                . 'Al bolsón de los independientes entra igual que siempre.',
        ],
        // Decisión del dueño, 2026-11-04: "si las restauraciones ayudan a llegar
        // a la meta, se cobra todo, el IVA se le cobra a todo; si las ventas
        // llegan solas, las restauraciones son aparte y no se les quita el IVA".
        'restauracion_ayuda_meta' => [
            'tipo' => 'si_no', 'defecto' => false, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Las restauraciones ayudan a llegar a la meta',
            'explica' => 'Solo tiendas mensuales con meta. Si las ventas solas llegan a la meta, todo como siempre: la bonificación de la tienda sale de las ventas y '
                . 'las restauraciones aparte, sin quitarles el IVA. Si las ventas no llegan pero con las restauraciones sí, ese mes '
                . 'las restauraciones cuentan como ventas: entran a la bonificación de la tienda (con el IVA quitado) y no se pagan aparte. Si ni con ellas '
                . 'llega, no se paga nada, tampoco las restauraciones.',
        ],
        'arrastra_deuda_trimestre' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general', 'tienda'],
            'nombre' => 'La deuda del trimestre pasa al siguiente',
            'explica' => 'En las tiendas trimestrales: si un trimestre no llega a la meta, lo que faltó se descuenta de la bonificación del trimestre siguiente. Apagado, cada trimestre arranca de cero. Rige el último mes del trimestre que empieza.',
        ],
        // Pool por tramos y bono (pieza 8, dueño 2026-10-27): los tramos suman
        // (cada uno paga su % sobre lo que cae en él, sin saltos), el bono va
        // encima del pool y es del equipo, y solo en tiendas MENSUALES: la
        // deuda de un trimestre se guarda en pesos de pool y con tramos no se
        // puede volver ventas. Ver docs/plan-comisiones-personalizables.md §10.
        'formula_pool' => [
            'tipo' => 'opcion', 'defecto' => 'excedente', 'alcances' => ['general', 'tienda'],
            'nombre' => 'Cómo se saca la bonificación de la tienda',
            'explica' => 'Solo en tiendas mensuales: las trimestrales siguen con el porcentaje de siempre sobre lo que pasa de la meta.',
            'opciones' => [
                'excedente' => ['nombre' => 'Un porcentaje sobre lo que pasa de la meta',
                    'explica' => 'El "Porcentaje de la bonificación de la tienda" sobre todo lo vendido por encima de la meta.'],
                'tramos'    => ['nombre' => 'Por tramos',
                    'explica' => 'Cada tramo paga su porcentaje sobre lo que cae en él (regla de abajo). Sin meta cumplida, $0.'],
            ],
        ],
        'tramos_pool' => [
            'tipo' => 'tramos', 'defecto' => [['desde' => 1.0, 'pct' => ComisionController::PORCENTAJE_DIRECTO]],
            'alcances' => ['general', 'tienda'],
            'nombre' => 'Tramos de la bonificación de la tienda',
            'explica' => 'Solo con "Por tramos". Desde qué parte de la meta empieza cada tramo y qué porcentaje paga. '
                . 'El primero empieza en el 100 % (por debajo de la meta no hay bonificación de la tienda).',
        ],
        'bono_meta' => [
            'tipo' => 'pesos', 'defecto' => 0, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Bono al llegar a la meta',
            'explica' => 'Un monto fijo para el equipo, encima de la bonificación de la tienda, el mes que la tienda llega a la meta. '
                . 'Se reparte como la bonificación de la tienda. En $0 no hay bono. Solo en tiendas mensuales.',
        ],
        'compartida_parte_vendedor' => [
            'tipo' => 'fraccion', 'defecto' => 0.5, 'alcances' => ['general', 'tienda', 'usuario'],
            'nombre' => 'Parte de quien vendió en una venta compartida',
            'explica' => 'El resto es del covendedor. Por tienda: la tienda a la que cuenta la venta. Por persona: cuando esa persona es la que registró la venta.',
        ],
        'restauracion_se_reparte' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general', 'tienda'],
            'nombre' => 'La restauración se reparte con el equipo',
            'explica' => 'En una tienda que comparte, el porcentaje de una restauración se parte entre los que estaban ese día.',
        ],
        'reparto_restauracion' => [
            'tipo' => 'opcion', 'defecto' => 'iguales', 'alcances' => ['general', 'tienda'],
            'nombre' => 'Cómo se reparte la restauración',
            'explica' => 'Cuando se reparte con el equipo: entre los que estaban en la tienda ese día.',
            'opciones' => [
                'iguales'       => ['nombre' => 'Partes iguales',
                    'explica' => 'Todos los que estaban ese día se llevan lo mismo, también quien la hizo.'],
                'autor_primero' => ['nombre' => 'Quien la hizo primero',
                    'explica' => 'Quien la hizo se lleva su parte (la regla de abajo) y el resto se reparte igual entre los demás.'],
            ],
        ],
        'parte_autor_restauracion' => [
            'tipo' => 'fraccion', 'defecto' => 0.5, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Parte de quien hizo la restauración',
            'explica' => 'Solo con "Quien la hizo primero": qué parte de la bonificación de la restauración es suya.',
        ],

        // ── Independientes y almacenes ───────────────────────────────────
        'indep_pct_venta' => [
            'tipo' => 'fraccion', 'defecto' => ComisionIndependientes::PORCENTAJE, 'alcances' => ['general', 'usuario'],
            'nombre' => 'Porcentaje de un independiente sobre sus ventas',
            'explica' => 'Sobre lo suyo, sin IVA.',
        ],
        'indep_pct_bolson' => [
            'tipo' => 'fraccion', 'defecto' => ComisionIndependientes::PORCENTAJE, 'alcances' => ['general', 'usuario'],
            'nombre' => 'Porcentaje de cada independiente sobre el bolsón',
            'explica' => 'Todas las restauraciones del mes se juntan en un bolsón y cada independiente cobra este porcentaje del bolsón completo.',
        ],
        'bolson_modo' => [
            'tipo' => 'opcion', 'defecto' => 'cada_uno_completo', 'alcances' => ['general'],
            'nombre' => 'Cómo se cobra el bolsón',
            'explica' => 'Entre los independientes que entran al bolsón de restauraciones.',
            'opciones' => [
                'cada_uno_completo' => ['nombre' => 'Cada uno, el bolsón completo',
                    'explica' => 'Cada independiente cobra su porcentaje del bolsón entero. Con dos, la empresa paga el doble.'],
                'se_reparte' => ['nombre' => 'Se reparte entre ellos',
                    'explica' => 'El porcentaje del bolsón se parte en partes iguales entre los que entran.'],
            ],
        ],
        'entra_al_bolson' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general', 'usuario'],
            'nombre' => 'Entra al bolsón de restauraciones',
            'explica' => 'Si un independiente cobra del bolsón. Sacarlo no le quita "independiente" (caja propia, lo que ve).',
        ],
        'bolson_incluye_almacenes' => [
            'tipo' => 'si_no', 'defecto' => true, 'alcances' => ['general'],
            'nombre' => 'El bolsón incluye las restauraciones de los almacenes',
            'explica' => 'Toda restauración le suma a los independientes, la suba quien la suba.',
        ],
        'almacen_pct' => [
            'tipo' => 'fraccion', 'defecto' => ComisionIndependientes::PORCENTAJE, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Porcentaje del almacén que ayudó a un independiente',
            'explica' => 'La gente del almacén se lo reparte.',
        ],
        // Restauración de un independiente compartida con OTRA PERSONA (no con
        // una tienda). Usuario, 2026-11-24: "si la comparte con un vendedor sin
        // tienda, ese vendedor también se lleva el 5%" — 5% Henry, 5% Flabio y
        // 5% el compañero, como cuando se comparte con una tienda, pero el 5%
        // es solo de esa persona. Antes se partía como una venta: al bolsón
        // entraba la mitad y el compañero cobraba sobre la otra mitad.
        'restauracion_compartida_persona' => [
            'tipo' => 'opcion', 'defecto' => 'mitad', 'alcances' => ['general'],
            'nombre' => 'Restauración de un independiente compartida con otra persona',
            'explica' => 'Cuando un independiente comparte una restauración con un vendedor o un supervisor, no con una tienda.',
            // La primera es lo que hacía el código antes (el valor por defecto).
            'opciones' => [
                'mitad' => ['nombre' => 'Se parte por la mitad, como una venta',
                    'explica' => 'Al bolsón entra solo la mitad del independiente y el compañero cobra sobre la otra mitad. '
                        . 'Es como funcionaba antes de agosto de 2026.'],
                'cinco_cada_uno' => ['nombre' => 'Entera al bolsón y el compañero cobra aparte',
                    'explica' => 'La restauración entra entera al bolsón (cada independiente cobra su porcentaje) y el compañero cobra '
                        . 'su propio porcentaje sobre la restauración entera, solo para él. Si el compañero ya cobra del bolsón, '
                        . 'no se le paga dos veces.'],
            ],
        ],
        'pct_restauracion_compartida_persona' => [
            'tipo' => 'fraccion', 'defecto' => ComisionIndependientes::PORCENTAJE, 'alcances' => ['general', 'usuario'],
            'nombre' => 'Porcentaje del compañero en una restauración compartida',
            'explica' => 'Con "Entera al bolsón y el compañero cobra aparte": lo que cobra la persona con la que el independiente '
                . 'compartió la restauración, sobre la restauración entera y sin quitarle el IVA. Por persona: quien cobra.',
        ],
        'almacen_fraccion_meta' => [
            'tipo' => 'fraccion', 'defecto' => 0.5, 'alcances' => ['general', 'tienda'],
            'nombre' => 'Parte de la venta que le suma a la meta del almacén',
            'explica' => 'Cuando un independiente cierra una venta con un contacto del almacén. Las restauraciones no suman a la meta.',
        ],
    ];

    /** Cómo se agrupan en la pantalla (Comisiones → Reglas). Cada regla va en uno. */
    public const GRUPOS = [
        'porcentajes'     => ['titulo' => 'Porcentajes',               'claves' => ['pct_pool', 'pct_individual', 'pct_restauracion']],
        'iva'             => ['titulo' => 'IVA',                       'claves' => ['iva_divisor', 'iva_en_venta', 'iva_en_fv2', 'iva_en_restauracion']],
        'datafono'        => ['titulo' => 'Datáfono',                  'claves' => ['franquicia_pct', 'franquicia_metodos']],
        'cobro'           => ['titulo' => 'Cuándo se cobra',           'claves' => ['req_pagado_pct', 'req_pagado_restauracion', 'meta_req_pagado_pct', 'dia_pago', 'meses_espera', 'periodicidad']],
        'pool'            => ['titulo' => 'Bonificación de la tienda',         'claves' => ['reparto_pool', 'reparto_reemplazo', 'pct_reemplazo', 'restauracion_espera_meta', 'restauracion_ayuda_meta', 'restauracion_suma_meta', 'arrastra_deuda_trimestre', 'formula_pool', 'tramos_pool', 'bono_meta']],
        'repartos'        => ['titulo' => 'Repartos',                  'claves' => ['compartida_parte_vendedor', 'restauracion_se_reparte', 'reparto_restauracion', 'parte_autor_restauracion']],
        'independientes'  => ['titulo' => 'Independientes y almacenes', 'claves' => ['indep_pct_venta', 'indep_pct_bolson', 'bolson_modo', 'entra_al_bolson', 'bolson_incluye_almacenes', 'almacen_pct', 'almacen_fraccion_meta', 'restauracion_compartida_persona', 'pct_restauracion_compartida_persona']],
    ];

    /**
     * Reglas que cambian algo GUARDADO en cada renglón (la base de la venta en
     * `valor_orden`, la fecha en que se cobra): el simulador no las puede
     * mostrar al instante —habría que reescribir cada orden— y se ven después
     * del recálculo.
     */
    public const SE_VEN_AL_RECALCULAR = [
        'franquicia_pct', 'franquicia_metodos', 'compartida_parte_vendedor', 'almacen_fraccion_meta',
        'dia_pago', 'meses_espera', 'periodicidad',
        // El reparto de la restauración entre el equipo queda escrito por persona.
        'restauracion_suma_meta', 'restauracion_ayuda_meta', 'reparto_restauracion', 'parte_autor_restauracion',
        // Quien reemplaza deja de entrar al reparto de la restauración y del
        // almacén de esos días, y eso también queda escrito por persona.
        'reparto_reemplazo',
        // Con la restauración entera, el compañero recibe su renglón aparte: queda escrito.
        'restauracion_compartida_persona',
    ];

    /**
     * Lo que vale una regla para una comisión.
     *
     * @param string   $mes        'YYYY-MM': el mes de la venta (manda la regla vigente entonces)
     * @param int|null $tiendaId   la tienda a la que se le cuenta, si la regla se puede cambiar por tienda
     * @param int|null $usuarioId  la persona que cobra, si la regla se puede cambiar por persona
     */
    public static function valor(string $clave, string $mes, ?int $tiendaId = null, ?int $usuarioId = null): mixed
    {
        if (! isset(self::CATALOGO[$clave])) {
            throw new \InvalidArgumentException("Regla de bonificación desconocida: {$clave}");
        }

        $filas = self::filas()[$clave] ?? null;
        if (! $filas) return self::CATALOGO[$clave]['defecto'];

        // La última fila de cada nivel hasta ese mes (vienen de la más vieja
        // a la más nueva). Un nivel que la regla no admite no cuenta.
        $alcances = self::CATALOGO[$clave]['alcances'];
        $nivel = ['usuario' => null, 'tienda' => null, 'general' => null];
        foreach ($filas as $f) {
            if ($f->desde_mes > $mes) break;
            if (! in_array($f->alcance, $alcances, true)) continue;

            if ($f->alcance === 'general'
                || ($f->alcance === 'tienda' && $tiendaId !== null && (int) $f->alcance_id === $tiendaId)
                || ($f->alcance === 'usuario' && $usuarioId !== null && (int) $f->alcance_id === $usuarioId)) {
                $nivel[$f->alcance] = $f;
            }
        }

        // Gana la más específica; nula = "sin excepción", sigue la de arriba.
        foreach ($nivel as $f) {
            if ($f !== null && $f->valor !== null) return $f->valor;
        }

        return self::CATALOGO[$clave]['defecto'];
    }

    /**
     * Todas las reglas que rigen para una comisión, para guardarlas con el
     * pago (`comisiones.reglas_usadas`): así se sabe después con qué se pagó
     * aunque las reglas cambien.
     *
     * @return array<string, mixed>
     */
    public static function foto(string $mes, ?int $tiendaId = null, ?int $usuarioId = null): array
    {
        $out = [];
        foreach (array_keys(self::CATALOGO) as $clave) {
            $out[$clave] = self::valor($clave, $mes, $tiendaId, $usuarioId);
        }

        return $out;
    }

    /**
     * Las excepciones de tienda y de persona que rigen en un mes: para que la
     * Ayuda, el desglose y el Excel digan "en Norte el pool va en partes
     * iguales" en vez de la regla general (Fase 3). Por cada tienda o persona,
     * la última fila hasta ese mes; una nula es "sin excepción" y no sale.
     *
     * @return list<array{clave: string, alcance: string, alcance_id: int, valor: mixed}>
     */
    public static function excepcionesDelMes(string $mes): array
    {
        $out = [];
        foreach (self::filas() as $clave => $filas) {
            $alcances = self::CATALOGO[$clave]['alcances'] ?? [];
            $ultima = [];
            foreach ($filas as $f) {
                if ($f->desde_mes > $mes) break;
                if ($f->alcance === 'general' || ! in_array($f->alcance, $alcances, true)) continue;
                $ultima[$f->alcance . ':' . $f->alcance_id] = $f;
            }
            foreach ($ultima as $f) {
                if ($f->valor === null) continue;
                $out[] = ['clave' => $clave, 'alcance' => $f->alcance, 'alcance_id' => (int) $f->alcance_id, 'valor' => $f->valor];
            }
        }

        return $out;
    }

    /** Un valor de regla dicho para una persona: "5%", "Sí", "Partes iguales", "tarjeta, addi". */
    public static function valorTexto(string $clave, mixed $valor): string
    {
        $regla = self::CATALOGO[$clave] ?? null;

        return match ($regla['tipo'] ?? null) {
            'fraccion' => ComisionController::pctTexto((float) $valor),
            'si_no'    => $valor ? 'Sí' : 'No',
            'opcion'   => $regla['opciones'][$valor]['nombre'] ?? (string) $valor,
            'lista'    => implode(', ', (array) $valor),
            'pesos'    => '$' . number_format((float) $valor, 0, ',', '.'),
            'tramos'   => implode(' · ', array_map(fn ($t) => 'desde el '
                . ComisionController::pctTexto((float) $t['desde']) . ': ' . ComisionController::pctTexto((float) $t['pct']), (array) $valor)),
            default    => rtrim(rtrim(number_format((float) $valor, 4, ',', ''), '0'), ','),
        };
    }

    /** Hay al menos una regla cambiada (para no hacer trabajo de más). */
    public static function hayCambios(): bool
    {
        return self::filas() !== [];
    }

    /** Esa regla tiene alguna fila, o alguna de ese nivel: si no, no hace falta averiguar la tienda o la persona. */
    public static function hayFilas(string $clave, ?string $alcance = null): bool
    {
        foreach (self::filas()[$clave] ?? [] as $f) {
            if ($alcance === null || $f->alcance === $alcance) return true;
        }

        return false;
    }

    /**
     * Un valor como lo guarda la regla, según su tipo: 0,05 como fracción, 20
     * como entero, sí/no, una lista de textos. Null si no sirve para esa regla.
     */
    public static function normalizar(string $clave, mixed $valor): mixed
    {
        $tipo = self::CATALOGO[$clave]['tipo'] ?? null;

        return match ($tipo) {
            'fraccion', 'numero' => is_numeric($valor) ? (float) $valor : null,
            'entero'             => is_numeric($valor) && (float) $valor == (int) $valor ? (int) $valor : null,
            'si_no'              => is_bool($valor) ? $valor : (in_array($valor, [0, 1, '0', '1'], true) ? (bool) $valor : null),
            'lista'              => is_array($valor) ? array_values(array_unique(array_map('strval', $valor))) : null,
            'opcion'             => is_string($valor) && isset(self::CATALOGO[$clave]['opciones'][$valor]) ? $valor : null,
            'pesos'              => is_numeric($valor) ? (float) round((float) $valor) : null,
            'tramos'             => self::normalizarTramos($valor),
            default              => null,
        };
    }

    /**
     * Una lista de tramos [{desde, pct}] ordenada por "desde" (fracción de la
     * meta: 1 = 100 %). Null si algo no es número o se repite un "desde"; los
     * límites (empieza en 100 %, % razonable) los revisa quien guarda.
     *
     * @return list<array{desde: float, pct: float}>|null
     */
    private static function normalizarTramos(mixed $valor): ?array
    {
        if (! is_array($valor) || ! $valor) return null;

        $out = [];
        foreach ($valor as $t) {
            if (! is_array($t) || ! is_numeric($t['desde'] ?? null) || ! is_numeric($t['pct'] ?? null)) return null;
            $out[] = ['desde' => (float) $t['desde'], 'pct' => (float) $t['pct']];
        }
        usort($out, fn ($a, $b) => $a['desde'] <=> $b['desde']);
        if (count(array_unique(array_column($out, 'desde'))) !== count($out)) return null;

        return $out;
    }

    /**
     * Las filas de `comision_reglas`, por clave y de la más vieja a la más
     * nueva, con el valor ya convertido a su tipo. Se leen una vez por
     * petición (ver CachesDePeticion).
     *
     * @return array<string, array<int, object>>
     */
    private static function filas(): array
    {
        if (self::$filas !== null) return self::$filas;
        if (! Esquema::tabla('comision_reglas')) return self::$filas = [];

        $out = [];
        foreach (\Illuminate\Support\Facades\DB::table('comision_reglas')
                     ->orderBy('desde_mes')->orderBy('id')->get() as $f) {
            if (! isset(self::CATALOGO[$f->clave])) continue;
            $crudo = $f->valor === null ? null : json_decode((string) $f->valor, true);
            $f->valor = $crudo === null ? null : self::normalizar($f->clave, $crudo);
            $out[$f->clave][] = $f;
        }

        return self::$filas = $out;
    }

    /** [clave => filas]. Ver filas(). */
    private static ?array $filas = null;

    /** valor() como número. */
    public static function numero(string $clave, string $mes, ?int $tiendaId = null, ?int $usuarioId = null): float
    {
        return (float) self::valor($clave, $mes, $tiendaId, $usuarioId);
    }

    /** valor() como sí/no. */
    public static function si(string $clave, string $mes, ?int $tiendaId = null, ?int $usuarioId = null): bool
    {
        return (bool) self::valor($clave, $mes, $tiendaId, $usuarioId);
    }

    /**
     * Le quita el IVA a un valor si la regla de ese tipo lo pide.
     *
     * Se divide (no se multiplica por el inverso) para que la cifra salga
     * idéntica a la de siempre: `valor / 1,19`.
     */
    public static function sinIva(float $valor, bool $esRestauracion, string $mes, ?int $tiendaId = null): float
    {
        $quitar = self::si($esRestauracion ? 'iva_en_restauracion' : 'iva_en_venta', $mes, $tiendaId);

        return $quitar ? $valor / self::numero('iva_divisor', $mes, $tiendaId) : $valor;
    }

    /**
     * ¿Esta FV2 se bonifica sin quitarle el IVA? Solo dice algo de las FV2
     * (regla iva_en_fv2); la marca a mano de una orden se mira aparte.
     */
    public static function fv2SinIva(?string $serie, string $mes, ?int $tiendaId = null): bool
    {
        return $serie === \App\Models\Orden::SERIE_FV2
            && self::si('iva_en_venta', $mes, $tiendaId)
            && ! self::si('iva_en_fv2', $mes, $tiendaId);
    }

    /**
     * Una regla dentro de una consulta SQL que suma muchas filas, de
     * distintas tiendas y meses a la vez.
     *
     * Devuelve una expresión SQL: sin reglas cambiadas, la cifra de siempre
     * escrita como literal (0.5); con reglas, un CASE por tienda y mes con la
     * misma prioridad que valor() (tienda sobre general, la última fila hasta
     * ese mes). Va escrita y no como parámetro (`?`) a propósito: MySQL trata
     * un literal como 0.055 como DECIMAL exacto y un parámetro como DOUBLE,
     * y `ROUND(100 * 0.055)` da 6 con el primero y 5 con el segundo.
     *
     * Solo para reglas sin nivel de persona: una suma de muchas órdenes no
     * sabe de quién es cada una.
     *
     * @param string $tiendaSql  la columna (o expresión) con la tienda, p. ej. 'c.tienda_id'
     * @param string $mesSql     la columna (o expresión) con el mes 'YYYY-MM'
     */
    public static function sql(string $clave, string $tiendaSql, string $mesSql): string
    {
        // Un sí/no entra como 1 o 0; una lista, una opción o unos tramos no tienen número.
        if (! isset(self::CATALOGO[$clave]) || in_array(self::CATALOGO[$clave]['tipo'], ['lista', 'opcion', 'tramos'], true)) {
            throw new \InvalidArgumentException("Regla de bonificación sin número: {$clave}");
        }

        $defecto = self::literal((float) self::CATALOGO[$clave]['defecto']);
        $filas   = self::filas()[$clave] ?? [];
        if (! $filas) return $defecto;

        $alcances = self::CATALOGO[$clave]['alcances'];
        $num = fn ($v) => $v === null ? null : self::literal((float) $v);

        $general = self::casePorMes(
            array_filter($filas, fn ($f) => $f->alcance === 'general'), $mesSql, $num, $defecto
        );

        $cuando = [];
        if (in_array('tienda', $alcances, true)) {
            $porTienda = [];
            foreach ($filas as $f) {
                if ($f->alcance === 'tienda') $porTienda[(int) $f->alcance_id][] = $f;
            }
            foreach ($porTienda as $tid => $suyas) {
                foreach (array_reverse($suyas) as $f) {
                    $cuando[] = "WHEN {$tiendaSql} = {$tid} AND {$mesSql} >= " . self::texto($f->desde_mes)
                        . ' THEN ' . ($num($f->valor) ?? $general);
                }
            }
        }

        return $cuando ? '(CASE ' . implode(' ', $cuando) . " ELSE {$general} END)" : $general;
    }

    /**
     * Una regla de tipo lista dentro de SQL: "columna IN ('tarjeta','addi')",
     * con la lista que regía en cada mes. Solo nivel general.
     */
    public static function sqlEnLista(string $clave, string $columnaSql, string $mesSql): string
    {
        if (! isset(self::CATALOGO[$clave]) || self::CATALOGO[$clave]['tipo'] !== 'lista') {
            throw new \InvalidArgumentException("Regla de bonificación sin lista: {$clave}");
        }

        $enLista = function (?array $valores) use ($columnaSql): ?string {
            if ($valores === null) return null;
            if (! $valores) return '1 = 0';

            return '(' . $columnaSql . ' IN (' . implode(',', array_map(fn ($v) => self::texto((string) $v), $valores)) . '))';
        };

        $defecto = $enLista((array) self::CATALOGO[$clave]['defecto']);
        $filas   = array_filter(self::filas()[$clave] ?? [], fn ($f) => $f->alcance === 'general');
        if (! $filas) {
            // Sin cambios, igual que siempre: sin paréntesis de más.
            $valores = (array) self::CATALOGO[$clave]['defecto'];
            return $valores ? $columnaSql . ' IN (' . implode(',', array_map(fn ($v) => self::texto((string) $v), $valores)) . ')' : '1 = 0';
        }

        return self::casePorMes($filas, $mesSql, $enLista, $defecto);
    }

    /**
     * CASE WHEN mes >= 'desde' THEN valor … ELSE defecto END, de la fila más
     * nueva a la más vieja. Una fila nula vuelve al valor de siempre.
     */
    private static function casePorMes(array $filas, string $mesSql, callable $comoSql, string $defecto): string
    {
        if (! $filas) return $defecto;

        $cuando = [];
        foreach (array_reverse(array_values($filas)) as $f) {
            $cuando[] = "WHEN {$mesSql} >= " . self::texto($f->desde_mes) . ' THEN ' . ($comoSql($f->valor) ?? $defecto);
        }

        return '(CASE ' . implode(' ', $cuando) . " ELSE {$defecto} END)";
    }

    /** Un texto como literal SQL, con las comillas de la base. */
    private static function texto(string $v): string
    {
        return \Illuminate\Support\Facades\DB::connection()->getPdo()->quote($v);
    }

    /** Un número como literal SQL decimal: 0.055, 0.5, 20. Nunca notación científica. */
    public static function literal(float $v): string
    {
        $s = rtrim(rtrim(number_format($v, 10, '.', ''), '0'), '.');

        return $s === '' || $s === '-0' ? '0' : $s;
    }

    /** Se vuelve a preguntar a la base: alguien cambió una regla. */
    public static function olvidarCache(): void
    {
        self::$filas = null;
    }
}
