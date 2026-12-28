<?php

namespace App\Console\Commands;

use App\Models\Usuario;
use App\Services\SegundoPaso;
use App\Support\RangoDeUsuarios;
use Illuminate\Console\Command;

/**
 * La última salida: el único super admin perdió el celular y los códigos de
 * respaldo, y nadie más se lo puede quitar. Va por la consola de Render.
 *
 *   php artisan usuarios:quitar-segundo-paso correo@ejemplo.com
 */
class QuitarSegundoPaso extends Command
{
    protected $signature = 'usuarios:quitar-segundo-paso {correo : El correo con el que entra la persona}';

    protected $description = 'Quita el código para entrar a la persona de ese correo; lo activa de nuevo al entrar';

    public function handle(): int
    {
        $u = Usuario::where('email', $this->argument('correo'))->first();
        if (! $u) {
            $this->error('No hay nadie con ese correo.');
            return self::FAILURE;
        }
        if (! SegundoPaso::activo($u)) {
            $this->info("{$u->nombre} no lo tiene activado.");
            return self::SUCCESS;
        }

        SegundoPaso::quitar($u, sinPlazo: true);
        $u->cortarAccesos();
        RangoDeUsuarios::anotar(null, $u, ['dos_pasos' => [true, false], 'desde' => 'consola']);
        $this->info("Listo: {$u->nombre} entra con su contraseña y lo activa de nuevo.");

        return self::SUCCESS;
    }
}
