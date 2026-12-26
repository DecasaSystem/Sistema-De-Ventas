<?php

namespace App\Support;

use App\Models\Usuario;

/**
 * Quién puede tocar lo que gana una persona: su sueldo, su bonificación, cada
 * cuánto y desde cuándo se le paga, el auxilio y la seguridad social.
 *
 *  - Solo quien tiene Nómina. La ficha de Trabajadores (que es de cualquier
 *    supervisor) también aceptaba el sueldo, y uno sin Nómina se lo podía
 *    cambiar (auditoría de seguridad, 2026-12-24).
 *  - Nadie el suyo, tampoco desde Nómina: se lo cambia otra persona con
 *    Nómina. Con dos excepciones para que nadie quede trabado: cuando no hay
 *    otra persona con Nómina, y el único super admin.
 *
 * Solo frena si algo cambia de verdad: la pantalla manda todos los campos al
 * guardar, y corregir la EPS propia no es subirse el sueldo.
 */
class QuienCambiaElSueldo
{
    public const CAMPOS = [
        'nomina_sueldo_id', 'nomina_bonificacion_id', 'periodicidad',
        'nomina_desde', 'nomina_auxilio', 'nomina_seguridad_social',
    ];

    /** Por qué no puede, o null si puede. `$a` null = una persona nueva. */
    public static function porQueNo(Usuario $quien, ?Usuario $a, array $datos): ?string
    {
        if (! self::cambia($a, $datos)) return null;

        if (! $quien->tienePermiso('acceso_nomina')) {
            return 'El sueldo y cada cuánto se paga los pone quien tiene Nómina.';
        }
        if ($a && (int) $quien->id === (int) $a->id && ! self::puedeElSuyo($quien)) {
            return 'Nadie se cambia lo que gana: pídeselo a otra persona con Nómina.';
        }

        return null;
    }

    private static function cambia(?Usuario $a, array $datos): bool
    {
        foreach (self::CAMPOS as $campo) {
            if (! array_key_exists($campo, $datos)) continue;
            if (self::plano($campo, $datos[$campo]) !== self::plano($campo, $a?->{$campo})) return true;
        }

        return false;
    }

    /** El valor como texto, para comparar "3" con 3 y una fecha con otra. */
    private static function plano(string $campo, mixed $v): string
    {
        return match ($campo) {
            'periodicidad'            => (string) ($v ?: 'quincenal'),
            'nomina_desde'            => $v ? \Carbon\Carbon::parse($v)->toDateString() : '',
            // Sin dato es que sí le aplica (Usuario::llevaAuxilio…).
            'nomina_auxilio', 'nomina_seguridad_social'
                                      => filter_var($v ?? true, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            default                   => $v ? (string) (int) $v : '',
        };
    }

    private static function puedeElSuyo(Usuario $quien): bool
    {
        if (RangoDeUsuarios::esSuperAdmin($quien) && RangoDeUsuarios::puedeCambiarseLoSuyo($quien)) return true;

        return ! Usuario::where('activo', true)->where('acceso_nomina', true)->whereKeyNot($quien->id)->exists();
    }
}
