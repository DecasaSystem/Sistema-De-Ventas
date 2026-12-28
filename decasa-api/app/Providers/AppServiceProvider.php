<?php

namespace App\Providers;

use App\Models\PersonalAccessToken;
use App\Support\CachesDePeticion;
use App\Support\RegistroAuditoria;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Mailer\Bridge\Brevo\Transport\BrevoTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // La conexión que, durante un GET, no pregunta dos veces lo mismo (ver
        // App\Support\Db\RecuerdaLecturas). El arnés de rendimiento pone la suya.
        foreach (['mysql' => \App\Support\Db\ConexionMysql::class, 'sqlite' => \App\Support\Db\ConexionSqlite::class] as $motor => $clase) {
            if (\Illuminate\Database\Connection::getResolver($motor)) continue;
            \Illuminate\Database\Connection::resolverFor($motor, fn (...$partes) => new $clase(...$partes));
        }
    }


    public function boot(): void
    {
        // Sin el UPDATE de last_used_at en cada petición (ver el modelo).
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        // Una sesión de una cuenta desactivada no sirve (revisión de
        // seguridad, 2026-11-14). Antes, desactivar a alguien solo cerraba la
        // puerta del login: las sesiones que ya tenía abiertas seguían
        // entrando hasta que vencían (60 días). Se revisa en cada petición
        // porque el token se carga con su usuario de todos modos.
        Sanctum::authenticateAccessTokensUsing(function ($token, bool $esValido) {
            if (! $esValido) return false;
            $u = $token->tokenable;
            if (! $u) return false;
            // null = esquema de pruebas sin la columna: no se frena.
            if ($u->activo !== null && ! $u->activo) return false;
            if (! empty($u->no_usa_programa)) return false;
            // Y la que lleva días sin usarse se cierra sola (S7, 2026-12-26).
            return ! $u instanceof \App\Models\Usuario || \App\Support\SesionesAbiertas::vigente($token, $u);
        });

        // Cada acción de la tabla de permisos es un Gate: `$u->can('produccion.manejar')`,
        // `Gate::allows(...)`, `@can`. La regla vive en App\Support\Permisos.
        foreach (\App\Support\Permisos::claves() as $clave) {
            \Illuminate\Support\Facades\Gate::define($clave,
                fn (\App\Models\Usuario $u, mixed $registro = null) => \App\Support\Permisos::tiene($u, $clave, $registro));
        }

        // El trabajador de la cola vive horas: que un trabajo no herede lo que
        // el anterior dejó guardado (ver CachesDePeticion).
        Queue::before(fn () => CachesDePeticion::olvidarTodo());

        // Bitácora de auditoría: lo anotado dentro de una transacción que se
        // deshace no pasó, así que no se escribe (ver RegistroAuditoria).
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $e) {
            RegistroAuditoria::alDeshacer($e->connection->transactionLevel());
            \App\Support\RegistroKardex::alDeshacer($e->connection->transactionLevel());
        });
        // Y lo de una transacción de adentro que se confirmó pasa a la de afuera.
        Event::listen(\Illuminate\Database\Events\TransactionCommitted::class, function ($e) {
            RegistroAuditoria::alConfirmar($e->connection->transactionLevel());
            \App\Support\RegistroKardex::alConfirmar($e->connection->transactionLevel());
        });

        Mail::extend('brevo', function (array $config) {
            $factory = new BrevoTransportFactory();
            return $factory->create(
                new Dsn('brevo+api', 'default', $config['key'] ?? '')
            );
        });

        /*
         * Un techo para toda la API.
         *
         * Solo siete rutas de casi trescientas tenían límite, así que con un
         * token válido se podía barrer la base entera a la velocidad que
         * diera la red — clientes, órdenes, precios— sin que nada lo frenara.
         *
         * 300 por minuto es muy por encima de lo que hace una persona usando
         * la app (la pantalla más pesada dispara ocho o diez peticiones), así
         * que nadie lo va a notar; lo que corta es el barrido automático.
         *
         * Por usuario cuando hay sesión, y por IP cuando no: si fuera solo por
         * IP, toda una tienda tras el mismo router compartiría el cupo.
         */
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(300)
            ->by($request->user()?->id ?: (\App\Support\PaseDeAparato::deLaPeticion($request) ?? $request->ip())));

        /*
         * Entrar (contraseña y Google). En Render `ip()` es la del
         * intermediario, la misma para todos: con 10 por minuto, cualquiera
         * dejaba a la empresa sin poder entrar. El aparato donde ya entró
         * alguien (PaseDeAparato) tiene su propio cupo y los nuevos comparten
         * uno más amplio. A quien adivina la clave de UNA persona no lo frena
         * esto sino FrenoDeEntrada. No se confía en X-Forwarded-For: se
         * falsifica llamando directo a Render.
         */
        // Con cupo aparte para "olvidé mi contraseña": quien la pida muchas veces no
        // le gasta el cupo de entrar a los demás.
        foreach (['entrar', 'recuperar'] as $puerta) RateLimiter::for($puerta, function (Request $request) {
            $pase = \App\Support\PaseDeAparato::deLaPeticion($request);

            return ($pase ? Limit::perMinute(10)->by('pase:' . $pase) : Limit::perMinute(30)->by('nuevo:' . $request->ip()))
                ->response(fn ($r, array $cabeceras) => response()->json([
                    'message' => 'Hay muchos intentos en este momento. Espera un minuto y vuelve a intentar.',
                ], 429, $cabeceras));
        });
    }
}
