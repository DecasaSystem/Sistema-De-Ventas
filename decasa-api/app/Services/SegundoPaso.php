<?php

namespace App\Services;

use App\Models\Usuario;
use App\Support\CodigoDeApp;
use App\Support\Esquema;
use App\Support\SesionesAbiertas;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El código de una app además de la contraseña (auditoría de seguridad, S7).
 *
 * Decisiones del usuario: es obligatorio solo para los super admin (2026-12-28;
 * dos días antes también lo era para supervisores y quien maneja plata, pero es
 * gente a la que instalar una app de códigos se le hace muy difícil: a esas
 * cuentas se les avisa cuando entran desde un aparato nuevo, ver
 * AvisarAparatoNuevo); sale de una app de códigos; en un aparato en el que se
 * confía se vuelve a pedir a los 30 días; y hay 7 días de plazo para activarlo.
 * A los demás se les ofrece en Configuración → Seguridad.
 *
 * El plazo arranca la primera vez que el servidor ve a esa persona después de
 * que le toque, no el día que se subió: quien estaba de vacaciones no vuelve a
 * una cuenta cerrada, y a quien nombran super admin también le dan sus 7 días.
 *
 * SEGUNDO_PASO=false en Render lo apaga entero sin tocar código, por si un día
 * nadie puede entrar.
 */
final class SegundoPaso
{
    public const DIAS_DE_PLAZO = 7;
    public const DIAS_DE_CONFIANZA = 30;
    public const CODIGOS_DE_RESPALDO = 8;
    /** Los aparatos confiables que tiene el navegador, uno por cuenta. */
    public const CABECERA = 'X-Confianza';

    private const MINUTOS_PARA_EL_CODIGO = 10;
    private const MINUTOS_PARA_ACTIVAR = 20;

    public static function prendido(): bool
    {
        return (bool) config('sanctum.segundo_paso', true) && Esquema::columna('usuarios', 'dos_pasos_desde');
    }

    public static function activo(Usuario $u): bool
    {
        return self::prendido() && ! empty($u->getAttributes()['dos_pasos_desde']);
    }

    public static function obligatorio(Usuario $u): bool
    {
        return self::prendido() && ! empty($u->getAttributes()['es_super_admin']);
    }

    /** Le toca, no lo ha activado y ya se le acabó el plazo. */
    public static function vencido(Usuario $u): bool
    {
        // Se pregunta en cada petición, con la persona recién cargada entera de la
        // base: sin la columna es que falta la migración, y no hay que ir a mirarlo.
        if (! array_key_exists('dos_pasos_desde', $u->getAttributes())) return false;
        if (! self::obligatorio($u) || self::activo($u)) return false;

        return self::plazo($u)->isPast();
    }

    /** Hasta cuándo puede dejarlo para después. La primera vez lo anota. */
    private static function plazo(Usuario $u): \Carbon\CarbonInterface
    {
        $hasta = $u->getAttributes()['dos_pasos_plazo'] ?? null;
        if (! $hasta) {
            $hasta = now()->addDays(self::DIAS_DE_PLAZO)->format('Y-m-d H:i:s');
            DB::table('usuarios')->where('id', $u->id)->whereNull('dos_pasos_plazo')->update(['dos_pasos_plazo' => $hasta]);
            $u->setRawAttributes(['dos_pasos_plazo' => $hasta] + $u->getAttributes());
            $u->syncOriginalAttribute('dos_pasos_plazo');
        }

        return \Illuminate\Support\Carbon::parse($hasta);
    }

    /** Lo que la app necesita saber (viaja en la sesión). */
    public static function estado(Usuario $u): array
    {
        $activo = self::activo($u);
        $toca   = self::obligatorio($u);
        $plazo  = $toca && ! $activo ? self::plazo($u) : null;

        return [
            'disponible'  => self::prendido(),
            'activo'      => $activo,
            'obligatorio' => $toca,
            'vencido'     => (bool) $plazo?->isPast(),
            'dias'        => $plazo ? max(0, (int) ceil(now()->diffInSeconds($plazo, false) / 86400)) : null,
        ];
    }

    // ── Entrar ───────────────────────────────────────────────────────────────

    /** ¿Hay que pedirle el código a quien acaba de acertar la contraseña (o entró con Google)? */
    public static function loPide(Usuario $u, Request $r): bool
    {
        return self::activo($u) && ! self::confia($u, $r);
    }

    /** La constancia de que ya puso la contraseña. No abre nada sin el código. */
    public static function reto(Usuario $u): string
    {
        return Crypt::encryptString(json_encode([
            'que' => 'reto', 'u' => $u->id, 'h' => self::huellaDeClave($u),
            'x' => now()->addMinutes(self::MINUTOS_PARA_EL_CODIGO)->timestamp,
        ]));
    }

    /** De quién es, o null si no es de verdad o se venció. */
    public static function deQuien(string $reto): ?array
    {
        $d = self::abrir($reto, 'reto');

        return $d ? ['id' => (int) $d['u'], 'huella' => (string) $d['h']] : null;
    }

    public static function huellaDeClave(Usuario $u): string
    {
        return substr(hash('sha256', (string) $u->password), 0, 16);
    }

    /**
     * ¿Es bueno este código? 'app', 'respaldo' o null. Cada uno sirve una sola
     * vez: el de la app queda anotado y el de respaldo se gasta, con la fila
     * bloqueada para que dos peticiones al tiempo no usen el mismo.
     */
    public static function revisar(Usuario $u, string $codigo): ?string
    {
        $codigo = strtoupper(preg_replace('/[^0-9A-Za-z]/', '', $codigo));

        return DB::transaction(function () use ($u, $codigo) {
            $fila = DB::table('usuarios')->where('id', $u->id)->lockForUpdate()
                ->first(['dos_pasos_secreto', 'dos_pasos_codigos', 'dos_pasos_ultimo']);
            if (! $fila) return null;

            $secreto = self::descifrar($fila->dos_pasos_secreto);
            $turno   = $secreto ? CodigoDeApp::turno($secreto, $codigo) : null;
            if ($turno !== null) {
                if ($fila->dos_pasos_ultimo !== null && $turno <= (int) $fila->dos_pasos_ultimo) return null;
                DB::table('usuarios')->where('id', $u->id)->update(['dos_pasos_ultimo' => $turno]);

                return 'app';
            }

            $guardados = json_decode($fila->dos_pasos_codigos ?? '[]', true) ?: [];
            $pos = strlen($codigo) === 10 ? array_search(self::huellaDeRespaldo($u->id, $codigo), $guardados, true) : false;
            if ($pos === false) return null;
            unset($guardados[$pos]);
            DB::table('usuarios')->where('id', $u->id)->update(['dos_pasos_codigos' => json_encode(array_values($guardados))]);

            return 'respaldo';
        });
    }

    public static function quedan(Usuario $u): int
    {
        return count(json_decode(DB::table('usuarios')->where('id', $u->id)->value('dos_pasos_codigos') ?? '[]', true) ?: []);
    }

    // ── Activar, cambiar de celular, quitar ──────────────────────────────────

    /** Secreto nuevo, todavía sin guardar: vuelve firmado y solo sirve con un código bueno. */
    public static function preparar(Usuario $u): array
    {
        $secreto = CodigoDeApp::secretoNuevo();

        return [
            'preparacion' => Crypt::encryptString(json_encode([
                'que' => 'activar', 'u' => $u->id, 's' => $secreto,
                // Lo que tenía al empezar: preparar dos y activar la vieja no sirve.
                'd' => (string) ($u->getAttributes()['dos_pasos_desde'] ?? ''),
                'x' => now()->addMinutes(self::MINUTOS_PARA_ACTIVAR)->timestamp,
            ])),
            'secreto' => $secreto,
            'enlace'  => CodigoDeApp::enlace($secreto, (string) $u->email, 'SODEGE'),
        ];
    }

    /** Guarda el secreto si el código es de él. Devuelve los de respaldo, o null si no era. */
    public static function activar(Usuario $u, string $preparacion, string $codigo): ?array
    {
        $d = self::abrir($preparacion, 'activar');
        if (! $d || (int) $d['u'] !== (int) $u->id || $d['d'] !== (string) ($u->getAttributes()['dos_pasos_desde'] ?? '')) return null;
        $turno = CodigoDeApp::turno($d['s'], preg_replace('/\D/', '', $codigo));
        if ($turno === null) return null;

        [$claros, $huellas] = self::respaldosNuevos($u);
        DB::table('usuarios')->where('id', $u->id)->update([
            'dos_pasos_secreto' => Crypt::encryptString($d['s']),
            'dos_pasos_codigos' => json_encode($huellas),
            'dos_pasos_ultimo'  => $turno,
            'dos_pasos_desde'   => now(),
        ]);
        self::olvidarAparatos($u);
        $u->refresh();

        return $claros;
    }

    public static function cambiarRespaldos(Usuario $u): array
    {
        [$claros, $huellas] = self::respaldosNuevos($u);
        DB::table('usuarios')->where('id', $u->id)->update(['dos_pasos_codigos' => json_encode($huellas)]);

        return $claros;
    }

    /**
     * Lo quita. Con `$sinPlazo`, si a la persona le toca tenerlo se le pide
     * activar otra vez apenas entre: quitárselo porque perdió el celular no
     * puede dejar la cuenta 7 días sin código.
     */
    public static function quitar(Usuario $u, bool $sinPlazo = false): void
    {
        DB::table('usuarios')->where('id', $u->id)->update([
            'dos_pasos_secreto' => null, 'dos_pasos_codigos' => null, 'dos_pasos_ultimo' => null, 'dos_pasos_desde' => null,
            // A quien no le toca, nada: si un día lo nombran super admin, estrena su plazo.
            'dos_pasos_plazo'   => $sinPlazo && self::obligatorio($u) ? now()->subMinute() : null,
        ]);
        self::olvidarAparatos($u);
        $u->refresh();
    }

    // ── Aparatos en los que se confía ────────────────────────────────────────

    /** Devuelve la seña que guarda el navegador; aquí solo queda su huella. */
    public static function confiar(Usuario $u): string
    {
        $sena = Str::random(48);
        DB::table('aparatos_confiables')->where('vence_at', '<', now())->delete();
        DB::table('aparatos_confiables')->insert([
            'usuario_id' => $u->id, 'huella' => hash('sha256', $sena),
            'nombre'     => SesionesAbiertas::nombreDelAparato(request()->userAgent()),
            'vence_at'   => now()->addDays(self::DIAS_DE_CONFIANZA), 'created_at' => now(),
        ]);

        return $sena;
    }

    private static function confia(Usuario $u, Request $r): bool
    {
        // El navegador manda las de todas las cuentas que han entrado ahí: con
        // Google no se sabe de quién es hasta que Google contesta.
        $huellas = collect(explode(',', (string) $r->header(self::CABECERA)))->take(10)
            ->filter(fn ($s) => preg_match('/^[A-Za-z0-9]{48}$/', $s))->map(fn ($s) => hash('sha256', $s))->values();

        return $huellas->isNotEmpty() && DB::table('aparatos_confiables')
            ->where('usuario_id', $u->id)->whereIn('huella', $huellas)->where('vence_at', '>', now())->exists();
    }

    public static function aparatos(Usuario $u)
    {
        return DB::table('aparatos_confiables')->where('usuario_id', $u->id)->where('vence_at', '>', now())
            ->orderByDesc('id')->get(['id', 'nombre', 'vence_at'])
            ->map(fn ($a) => ['id' => $a->id, 'nombre' => $a->nombre,
                              'vence' => \Illuminate\Support\Carbon::parse($a->vence_at)->toIso8601String()]);
    }

    public static function olvidarAparatos(Usuario $u): void
    {
        if (Esquema::tabla('aparatos_confiables')) DB::table('aparatos_confiables')->where('usuario_id', $u->id)->delete();
    }

    // ── Internos ─────────────────────────────────────────────────────────────

    /** @return array{0: string[], 1: string[]} [para mostrar una sola vez, huellas] */
    private static function respaldosNuevos(Usuario $u): array
    {
        // Sin 0/O ni 1/I/L: se copian a mano de un papel.
        $letras = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $claros = $huellas = [];
        for ($i = 0; $i < self::CODIGOS_DE_RESPALDO; $i++) {
            $c = '';
            for ($j = 0; $j < 10; $j++) $c .= $letras[random_int(0, strlen($letras) - 1)];
            $claros[]  = substr($c, 0, 5) . '-' . substr($c, 5);
            $huellas[] = self::huellaDeRespaldo($u->id, $c);
        }

        return [$claros, $huellas];
    }

    private static function huellaDeRespaldo(int $id, string $codigo): string
    {
        return hash_hmac('sha256', "respaldo|{$id}|{$codigo}", (string) config('app.key'));
    }

    private static function abrir(string $sobre, string $que): ?array
    {
        $d = json_decode((string) self::descifrar($sobre), true);

        return is_array($d) && ($d['que'] ?? null) === $que && ($d['x'] ?? 0) > now()->timestamp ? $d : null;
    }

    private static function descifrar(?string $v): ?string
    {
        if (! $v) return null;
        try {
            return Crypt::decryptString($v);
        } catch (DecryptException) {
            return null;
        }
    }
}
