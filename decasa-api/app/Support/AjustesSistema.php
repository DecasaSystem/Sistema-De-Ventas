<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Interruptores del sistema que se manejan desde Gestión → Ajustes.
 *
 * Cada uno es una fila de `configuracion` con '1' o '0'. Sin fila vale lo de
 * fábrica, que es como el sistema funcionaba antes de existir el interruptor:
 * así una base sin tocar no cambia de comportamiento por subir el código.
 *
 * Para agregar uno: una entrada en DEFINICION y quien lo respete en el
 * backend (no basta con esconderlo en la pantalla).
 */
class AjustesSistema
{
    /**
     * Pedir tiempo, estrellas y opinión de cada trabajador al terminar un
     * paso de Producción (dueño, 2026-10-16: "que se pueda apagar lo de las
     * puntuaciones"). Apagado, al terminar el paso solo se dice quién lo hizo.
     * No toca plata: las bonificaciones de Nómina se cargan a mano
     * (`nomina_producciones`) y no leen las calificaciones.
     */
    public const CALIFICAR_TALLER = 'produccion_calificar_trabajadores';

    /**
     * Pedirle al cliente la declaración de diseños y medidas especiales
     * (DeclaracionEspeciales) en lo que no está en el catálogo y se fabrica
     * desde cero. Dueño, 2026-10-21: "de eso sí estoy seguro". Prendido.
     */
    public const DECLARACION_ESPECIALES = 'declaracion_disenos_especiales';

    /**
     * La misma declaración en lo personalizado (un producto del catálogo al
     * que se le cambian detalles). El dueño no estaba seguro: "que sea
     * activable". Apagado hasta que lo prendan.
     */
    public const DECLARACION_PERSONALIZADOS = 'declaracion_personalizados';

    /**
     * Con cuántos días de anticipación avisa AlertarRetrasoProduccion que una
     * pieza del taller se vence ("Entrega próxima"). Antes eran 3, 2 y 1 día
     * fijos; el dueño (2026-11-03): "solo notifique cuando la entrega sea en 1
     * día porque se llena mucho… en 3 días o en 2 no las veo tan necesarias;
     * que se pueda personalizar". Se guarda como '1,2' (vacío = ninguno). El
     * aviso del mismo día ("Entrega hoy") no depende de esto.
     */
    public const DIAS_AVISO_ENTREGA = 'avisar_entrega_dias_antes';

    /**
     * Vender la medida con la tela por definir ("1.40 · tela por definir") y
     * frenar el despacho hasta que alguien la escoja con "Definir tela".
     * Dueño, 2026-11-06: en Decasa casi siempre la tela se anota en las notas,
     * y hay productos importados (sillas Nube: cuero o tela) donde no hay
     * tela que escoger; "no quitarlo, pero poderlo desactivar" (otra empresa
     * sí lo usaría). Apagado: la medida se vende sola, sin aviso ni botón, y
     * se despacha como cualquier producto. Prendido es como funcionaba antes.
     */
    public const PEDIR_TELA = 'ventas_tela_por_definir';

    /**
     * Los trabajos que se escogen al agregar una restauración en Nueva orden
     * (dueño, 2026-11-12: "separar los trabajos a realizar en vez de un solo
     * input… y poder elegir cuántos aplica"). Lista fija que se edita aquí;
     * en la orden se marcan los que aplican, cada uno con su cantidad, y
     * sigue el espacio de notas. Se guarda como JSON; sin fila, la de fábrica.
     * No toca plata: el precio del mueble sigue siendo uno solo.
     */
    public const TRABAJOS_RESTAURACION = 'restauracion_trabajos';

    /**
     * Caja del conductor (usuario, 2026-12-22): de fábrica APAGADA. El efectivo
     * que el conductor cobra al entregar no entra a ninguna caja (lo usa para
     * gasolina y otras cosas). Prendida, queda a cargo de quien lo cobró hasta
     * que lo entrega en una tienda (CajaController::efectivoDeEntregas). Al
     * prenderla se anota desde qué día: lo cobrado antes no se le cobra a nadie.
     */
    public const CAJA_CONDUCTOR = 'caja_conductor';
    // Embudo comercial (usuario, 2026-12-23): cómo nos conoció el cliente y por
    // qué se perdió una cotización. Se cambian en Gestión → Ajustes.
    public const ORIGENES_CLIENTE = 'origenes_cliente';
    public const MOTIVOS_PERDIDA = 'motivos_perdida';
    public const ORIGENES_FABRICA = ['Instagram', 'Facebook', 'WhatsApp', 'Referido', 'Pasó por la tienda', 'Google', 'Ya era cliente', 'Otro'];
    public const MOTIVOS_FABRICA = ['Precio', 'Tiempo de entrega', 'Compró en otro lado', 'No respondió', 'Lo pensó mejor', 'No había lo que buscaba', 'Otro'];
    public const CAJA_CONDUCTOR_DESDE = 'caja_conductor_desde';

    /**
     * Hasta qué % baja solo el vendedor el precio que respondió fábrica en una
     * consulta de costo (usuario, 2026-12-26). Más que eso lo aprueba un
     * supervisor (App\Services\RebajaDeConsulta). 0 = siempre con aprobación.
     */
    public const TOPE_REBAJA_CONSULTA = 'tope_rebaja_consulta';
    private const TOPE_REBAJA_FABRICA = 5.0;

    private const TRABAJOS_FABRICA = [
        'Tapizado', 'Laca', 'Lijado', 'Pintura', 'Reparación de estructura',
        'Cambio de espuma', 'Cambio de resortes', 'Limpieza',
    ];

    /**
     * Lo que se escoge en las listas de fabricación de Nueva orden (material,
     * patas, estructura, tamaño…) para lo personalizado y los diseños nuevos
     * (usuario, 2026-12-12: "un select predeterminado de maderas que ni
     * siquiera manejamos"). JSON { "mesas:material": ["Cedro", …], … }: la
     * clave es plantilla:campo de `constants/specsConfig.js` (la pantalla sabe
     * cuáles hay y trae las listas de fábrica). Solo se guardan las que se
     * cambiaron; sin la clave, la de fábrica. No toca plata.
     */
    public const OPCIONES_FABRICACION = 'opciones_fabricacion';

    /** Los días que se pueden escoger en la pantalla. */
    public const DIAS_AVISO_POSIBLES = [1, 2, 3];

    private const DIAS_AVISO_FABRICA = [1];

    /** clave => valor de fábrica */
    private const DEFINICION = [
        self::CALIFICAR_TALLER           => true,
        self::DECLARACION_ESPECIALES     => true,
        self::DECLARACION_PERSONALIZADOS => false,
        self::PEDIR_TELA                 => true,
        self::CAJA_CONDUCTOR             => false,
    ];

    public static function activo(string $clave): bool
    {
        $valor = Configuracion::valor($clave, self::clavesJuntas());

        return $valor === null ? self::DEFINICION[$clave] : $valor === '1';
    }

    /** @return int[] ordenados de menor a mayor */
    public static function diasAvisoEntrega(): array
    {
        // Las pruebas del taller montan el esquema a mano y a veces sin `configuracion`.
        if (! Esquema::tabla('configuracion')) return self::DIAS_AVISO_FABRICA;

        $valor = Configuracion::valor(self::DIAS_AVISO_ENTREGA, self::clavesJuntas());
        if ($valor === null) return self::DIAS_AVISO_FABRICA;

        return self::limpiarDias(explode(',', $valor));
    }

    public static function definirDiasAvisoEntrega(array $dias): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::DIAS_AVISO_ENTREGA],
            ['valor' => implode(',', self::limpiarDias($dias))],
        );
        Configuracion::olvidar();
    }

    /** Solo los días permitidos, sin repetir; un valor raro en la tabla no rompe la tarea. */
    private static function limpiarDias(array $dias): array
    {
        $dias = array_values(array_unique(array_filter(
            array_map(fn ($d) => (int) trim((string) $d), $dias),
            fn ($d) => in_array($d, self::DIAS_AVISO_POSIBLES, true),
        )));
        sort($dias);

        return $dias;
    }

    private static function clavesJuntas(): array
    {
        return [...array_keys(self::DEFINICION), self::DIAS_AVISO_ENTREGA, self::TRABAJOS_RESTAURACION, self::ORIGENES_CLIENTE, self::MOTIVOS_PERDIDA,
                SedesYHorario::CLAVE_HORARIO, self::OPCIONES_FABRICACION, PlantillasTaller::CLAVE, self::TOPE_REBAJA_CONSULTA];
    }

    public static function topeRebajaConsulta(): float
    {
        if (! Esquema::tabla('configuracion')) return self::TOPE_REBAJA_FABRICA;
        $valor = Configuracion::valor(self::TOPE_REBAJA_CONSULTA, self::clavesJuntas());

        // Algo raro escrito en la tabla no abre la puerta: vale el de fábrica.
        return is_numeric($valor) && $valor >= 0 && $valor <= 100 ? (float) $valor : self::TOPE_REBAJA_FABRICA;
    }

    public static function definirTopeRebajaConsulta(float $pct): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::TOPE_REBAJA_CONSULTA],
            ['valor' => (string) round(max(0, min(100, $pct)), 1)],
        );
        Configuracion::olvidar();
    }

    /** @return string[] en el orden en que se guardaron */
    public static function trabajosRestauracion(): array
    {
        if (! Esquema::tabla('configuracion')) return self::TRABAJOS_FABRICA;

        $valor = Configuracion::valor(self::TRABAJOS_RESTAURACION, self::clavesJuntas());
        if ($valor === null) return self::TRABAJOS_FABRICA;

        $lista = json_decode($valor, true);

        return is_array($lista) ? self::limpiarTrabajos($lista) : self::TRABAJOS_FABRICA;
    }

    public static function definirTrabajosRestauracion(array $trabajos): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::TRABAJOS_RESTAURACION],
            ['valor' => json_encode(self::limpiarTrabajos($trabajos), JSON_UNESCAPED_UNICODE)],
        );
        Configuracion::olvidar();
    }

    /** Una lista de texto de Gestión (orígenes, motivos), o la de fábrica. */
    public static function lista(string $clave): array
    {
        $fabrica = $clave === self::ORIGENES_CLIENTE ? self::ORIGENES_FABRICA : self::MOTIVOS_FABRICA;
        if (! Esquema::tabla('configuracion')) return $fabrica;
        $valor = Configuracion::valor($clave, self::clavesJuntas());
        $lista = $valor !== null ? json_decode($valor, true) : null;

        return is_array($lista) && $lista ? self::limpiarTrabajos($lista) : $fabrica;
    }

    public static function definirLista(string $clave, array $valores): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => $clave],
            ['valor' => json_encode(self::limpiarTrabajos($valores), JSON_UNESCAPED_UNICODE)],
        );
        Configuracion::olvidar();
    }

    /** Sin vacíos ni repetidos (sin mirar mayúsculas), recortados. */
    private static function limpiarTrabajos(array $trabajos): array
    {
        $out = [];
        foreach ($trabajos as $t) {
            $t = trim(preg_replace('/\s+/u', ' ', (string) $t));
            if ($t === '') continue;
            $out[mb_strtolower($t)] ??= mb_substr($t, 0, 60);
        }

        return array_values($out);
    }

    /** @return array<string, string[]> solo las listas cambiadas (vacío = todas de fábrica) */
    public static function opcionesFabricacion(): array
    {
        if (! Esquema::tabla('configuracion')) return [];

        $valor = Configuracion::valor(self::OPCIONES_FABRICACION, self::clavesJuntas());
        $mapa  = $valor === null ? null : json_decode($valor, true);

        return is_array($mapa) ? self::limpiarOpciones($mapa) : [];
    }

    /** Reemplaza todas las listas cambiadas. Una lista vacía vuelve a la de fábrica. */
    public static function definirOpcionesFabricacion(array $mapa): array
    {
        $limpio = self::limpiarOpciones($mapa);
        DB::table('configuracion')->updateOrInsert(
            ['clave' => self::OPCIONES_FABRICACION],
            ['valor' => json_encode((object) $limpio, JSON_UNESCAPED_UNICODE)],
        );
        Configuracion::olvidar();

        return $limpio;
    }

    /** Claves plantilla:campo; cada lista sin vacíos ni repetidos, como los trabajos. */
    private static function limpiarOpciones(array $mapa): array
    {
        $out = [];
        foreach ($mapa as $clave => $lista) {
            if (! is_string($clave) || ! preg_match('/^[\p{Ll}_]{1,40}:[\p{Ll}_]{1,40}$/u', $clave)) continue;
            if (! is_array($lista)) continue;
            $lista = array_slice(self::limpiarTrabajos($lista), 0, 40);
            if ($lista) $out[$clave] = $lista;
        }
        ksort($out);

        return $out;
    }

    public static function definir(string $clave, bool $activo): void
    {
        DB::table('configuracion')->updateOrInsert(
            ['clave' => $clave],
            ['valor' => $activo ? '1' : '0'],
        );
        Configuracion::olvidar();
    }

    /** ¿Está prendida la caja del conductor? Sin tabla de configuración, no. */
    public static function cajaConductor(): bool
    {
        try {
            return self::activo(self::CAJA_CONDUCTOR);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Desde qué día cuenta el efectivo de entregas (Y-m-d), o null. */
    public static function cajaConductorDesde(): ?string
    {
        try {
            return Configuracion::valor(self::CAJA_CONDUCTOR_DESDE) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Todos, como los lee la pantalla. */
    public static function todos(): array
    {
        return [
            'calificar_trabajadores_taller' => self::activo(self::CALIFICAR_TALLER),
            'declaracion_disenos_especiales' => self::activo(self::DECLARACION_ESPECIALES),
            'declaracion_personalizados'     => self::activo(self::DECLARACION_PERSONALIZADOS),
            'avisar_entrega_dias_antes'      => self::diasAvisoEntrega(),
            'tela_por_definir'               => self::pideTela(),
            'caja_conductor'                 => self::cajaConductor(),
            'tope_rebaja_consulta'           => self::topeRebajaConsulta(),
            'trabajos_restauracion'          => self::trabajosRestauracion(),
            'origenes_cliente'               => self::lista(self::ORIGENES_CLIENTE),
            'motivos_perdida'                => self::lista(self::MOTIVOS_PERDIDA),
            // Solo las listas de fabricación cambiadas; la pantalla trae las de fábrica.
            'opciones_fabricacion'           => (object) self::opcionesFabricacion(),
            // Pasos y días del taller por tipo de mueble (PlantillasTaller).
            'plantillas_taller'              => (object) PlantillasTaller::todas(),
            // null si nadie lo ha puesto (los agentes usan su negocio.json).
            'horario_atencion'               => SedesYHorario::horario(),
        ];
    }

    /**
     * ¿Se exige definir la tela de lo que se vendió solo por la medida?
     * Las pruebas de entregas montan el esquema a mano y a veces sin
     * `configuracion`: ahí vale lo de fábrica (prendido).
     */
    public static function pideTela(): bool
    {
        if (! Esquema::tabla('configuracion')) return true;

        return self::activo(self::PEDIR_TELA);
    }

    public static function calificaTaller(): bool
    {
        return self::activo(self::CALIFICAR_TALLER);
    }
}
