<?php

namespace App\Support;

use App\Models\PersonalAccessToken;
use App\Models\Usuario;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Las sesiones abiertas de cada quien (auditoría de seguridad, S7).
 *
 * Una sesión duraba 60 días aunque nadie la usara: un celular perdido seguía
 * adentro dos meses. Ahora se cierra sola a los DIAS sin uso, y antes en las
 * cuentas que mueven plata o permisos. Los 60 días de siempre
 * (config/sanctum.php) siguen siendo el máximo aunque se use a diario.
 *
 * Cerrar una sesión también quita los avisos de ese aparato: si no, al celular
 * perdido le seguían llegando ventas y chats con la sesión ya cerrada.
 */
class SesionesAbiertas
{
    /** Días sin uso. Se cambian en Render con SESION_DIAS_SIN_USO y _DELICADA. */
    public static function diasSinUso(?Usuario $u): int
    {
        $normal = max(1, (int) config('sanctum.dias_sin_uso', 14));

        return $u && self::esDelicada($u) ? min($normal, max(1, (int) config('sanctum.dias_sin_uso_delicada', 7))) : $normal;
    }

    /** Supervisores y quien maneja nómina, finanzas, facturación o paga bonificaciones. */
    public static function esDelicada(Usuario $u): bool
    {
        if ($u->rol === 'supervisor') return true;
        foreach (['es_super_admin', 'acceso_nomina', 'acceso_finanzas', 'facturacion', 'paga_comisiones'] as $marca) {
            if (! empty($u->getAttributes()[$marca])) return true;
        }

        return false;
    }

    /** Cuándo se cierra sola si no se vuelve a usar. */
    public static function seCierra(PersonalAccessToken $s, Usuario $u): CarbonInterface
    {
        $cierra = ($s->last_used_at ?? $s->created_at)->copy()->addDays(self::diasSinUso($u));
        if ($max = (int) config('sanctum.expiration')) {
            $tope = $s->created_at->copy()->addMinutes($max);
            if ($tope->lt($cierra)) $cierra = $tope;
        }

        return $s->expires_at && $s->expires_at->lt($cierra) ? $s->expires_at : $cierra;
    }

    public static function vigente(PersonalAccessToken $s, Usuario $u): bool
    {
        return self::seCierra($s, $u)->isFuture();
    }

    /** Las que de verdad están abiertas, la usada más reciente primero. */
    public static function de(Usuario $u)
    {
        return $u->tokens()->get()
            ->filter(fn ($s) => self::vigente($s, $u))
            ->sortByDesc(fn ($s) => ($s->last_used_at ?? $s->created_at)->timestamp)
            ->values();
    }

    /** Cierra una sola. */
    public static function cerrar(PersonalAccessToken $s): void
    {
        if (self::hayAvisosPorSesion()) {
            DB::table('push_subscriptions')->where('sesion_id', $s->getKey())->delete();
        }
        $s->delete();
    }

    /** Cierra todas las de la persona; con `$menosEsta`, todas las demás. */
    public static function cerrarTodas(Usuario $u, ?int $menosEsta = null): int
    {
        $cerradas = $u->tokens()->when($menosEsta, fn ($q) => $q->whereKeyNot($menosEsta))->delete();

        // Los avisos anotados antes de saber de qué sesión eran también se van:
        // el aparato que sigue adentro se vuelve a anotar solo al abrir la app.
        if (Esquema::tabla('push_subscriptions')) {
            DB::table('push_subscriptions')->where('usuario_id', $u->id)
                ->when($menosEsta && self::hayAvisosPorSesion(), fn ($q) => $q->where(
                    fn ($w) => $w->whereNull('sesion_id')->orWhere('sesion_id', '!=', $menosEsta)))
                ->delete();
        }

        return $cerradas;
    }

    /**
     * Borra las que ya no sirven (tarea diaria). Con el plazo largo a propósito:
     * lo que importa ya lo frena `vigente` en cada petición.
     */
    public static function limpiar(): int
    {
        $sinUso = now()->subDays(self::diasSinUso(null));
        $max    = (int) config('sanctum.expiration');

        $ids = PersonalAccessToken::query()
            ->where(fn ($q) => $q
                ->whereRaw('COALESCE(last_used_at, created_at) < ?', [$sinUso->format('Y-m-d H:i:s')])
                ->when($max, fn ($w) => $w->orWhere('created_at', '<', now()->subMinutes($max))))
            ->pluck('id');

        foreach ($ids->chunk(500) as $grupo) {
            if (self::hayAvisosPorSesion()) {
                DB::table('push_subscriptions')->whereIn('sesion_id', $grupo)->delete();
            }
            PersonalAccessToken::query()->whereIn('id', $grupo)->delete();
        }

        return $ids->count();
    }

    public static function hayAvisosPorSesion(): bool
    {
        return Esquema::tabla('push_subscriptions') && Esquema::columna('push_subscriptions', 'sesion_id');
    }

    /**
     * "Chrome en celular Android", "Safari en iPhone": con qué nombre se
     * reconoce el aparato en Mis sesiones. Sale de lo que dice el navegador;
     * es para orientarse, no una prueba.
     */
    public static function nombreDelAparato(?string $ua): string
    {
        $ua = (string) $ua;
        $navegador = match (true) {
            (bool) preg_match('/Edg(e|A|iOS)?\//', $ua)    => 'Edge',
            str_contains($ua, 'SamsungBrowser')            => 'Samsung Internet',
            (bool) preg_match('/OPR\/|Opera/', $ua)        => 'Opera',
            (bool) preg_match('/Firefox|FxiOS/', $ua)      => 'Firefox',
            (bool) preg_match('/Chrome|CriOS/', $ua)       => 'Chrome',
            str_contains($ua, 'Safari')                    => 'Safari',
            default                                        => 'Navegador',
        };
        $equipo = match (true) {
            str_contains($ua, 'iPhone')                    => 'iPhone',
            str_contains($ua, 'iPad')                      => 'iPad',
            str_contains($ua, 'Android')                   => str_contains($ua, 'Mobile') ? 'celular Android' : 'tablet Android',
            str_contains($ua, 'Windows')                   => 'computador Windows',
            str_contains($ua, 'Macintosh')                 => 'Mac',
            str_contains($ua, 'CrOS')                      => 'Chromebook',
            str_contains($ua, 'Linux')                     => 'computador Linux',
            default                                        => 'un aparato sin identificar',
        };

        return "{$navegador} en {$equipo}";
    }
}
