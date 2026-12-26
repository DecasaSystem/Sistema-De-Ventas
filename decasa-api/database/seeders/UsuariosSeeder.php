<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Tres cuentas para probar en un computador de desarrollo.
 *
 * La contraseña no va escrita aquí (auditoría de seguridad, 2026-12-24: estaba,
 * y quien leyera el repo podía entrar como supervisor donde se hubiera corrido).
 * Sale de SEED_PASSWORD o se inventa una y se muestra una sola vez. En
 * producción no corre, y a una cuenta que ya existe no le toca nada.
 */
class UsuariosSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->warn('UsuariosSeeder no corre en producción: crea las cuentas desde Trabajadores.');

            return;
        }

        $clave = (string) env('SEED_PASSWORD') ?: Str::password(16, symbols: false);

        $usuarios = [
            ['nombre' => 'Admin Supervisor', 'email' => 'admin@decasa.com', 'rol' => 'supervisor', 'tienda_default_id' => 1],
            ['nombre' => 'Vendedor Demo', 'email' => 'vendedor@decasa.com', 'rol' => 'vendedor', 'tienda_default_id' => 1],
            ['nombre' => 'Conductor Demo', 'email' => 'conductor@decasa.com', 'rol' => 'conductor', 'tienda_default_id' => null],
        ];

        $creadas = 0;
        foreach ($usuarios as $usuario) {
            if (DB::table('usuarios')->where('email', $usuario['email'])->exists()) continue;
            DB::table('usuarios')->insert($usuario + ['password' => Hash::make($clave), 'activo' => true]);
            $creadas++;
        }

        if ($creadas) {
            $this->command?->info("Cuentas de prueba creadas: {$creadas}. Contraseña: {$clave}");
        }
    }
}
