<?php

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\NotificacionService;
use App\Support\Esquema;
use App\Support\RangoDeUsuarios;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Configuración → Mi cuenta: cada uno pone al día sus datos (usuario, 2026-12-28).
 *
 * Solo los de la persona. Con qué entra va en Seguridad y pide la contraseña;
 * el puesto, la tienda, los permisos, el sueldo y la cuenta donde se le paga
 * los sigue poniendo otro: con una sesión ajena abierta no se puede desviar un pago.
 *
 * El nombre y el documento salen en comprobantes, certificados y nómina: se
 * cambian de una, pero se entera el super admin. Todo queda en la bitácora.
 */
class MisDatosController extends Controller
{
    /** GET /api/auth/mis-datos */
    public function show(Request $request)
    {
        return response()->json($this->de($request->user()));
    }

    /** PATCH /api/auth/mis-datos — los que mande; lo demás queda igual. */
    public function update(Request $request)
    {
        $yo = $request->user();
        $data = $request->validate([
            'nombre'              => 'sometimes|required|string|min:3|max:100',
            'cedula'              => 'sometimes|nullable|string|max:20',
            'telefono'            => ['sometimes', 'nullable', 'string', 'max:30', self::telefono()],
            'emergencia_nombre'   => 'sometimes|nullable|string|max:100',
            'emergencia_telefono' => ['sometimes', 'nullable', 'string', 'max:30', self::telefono()],
        ], [
            'nombre.required' => 'Escribe tu nombre.',
            'nombre.min'      => 'Escribe tu nombre completo.',
            'cedula.max'      => 'Ese documento es muy largo.',
            '*.max'           => 'Es muy largo.',
        ]);
        $data = collect($data)
            ->filter(fn ($v, $c) => Esquema::columna('usuarios', $c))
            ->map(fn ($v) => ($v = trim(preg_replace('/\s+/u', ' ', (string) $v))) === '' ? null : $v)
            // Lo que no cambia no se revisa: hay nombres y documentos de antes escritos de otra forma.
            ->filter(fn ($v, $c) => $v !== ($yo->getAttribute($c) ?: null))
            ->all();

        if (isset($data['nombre'])) $this->revisarNombre($data['nombre'], $yo);
        if (array_key_exists('cedula', $data)) $data['cedula'] = $this->revisarDocumento($data['cedula'], $yo);

        $antes = $yo->nombre;
        if ($data) $yo->update($data);
        if ($yo->wasChanged(['nombre', 'cedula'])) $this->avisar($yo, $antes);

        return response()->json($this->de($yo));
    }

    private function de(Usuario $u): array
    {
        return [
            'nombre'              => $u->nombre,
            'cedula'              => $u->cedula,
            'telefono'            => $u->telefono,
            'emergencia_nombre'   => $u->emergencia_nombre,
            'emergencia_telefono' => $u->emergencia_telefono,
        ];
    }

    /** Vacío se deja: es quitarlo. Lo usa también la ficha de Trabajadores. */
    public static function telefono(): \Closure
    {
        return function (string $campo, mixed $v, \Closure $falla) {
            $digitos = strlen(preg_replace('/\D/', '', (string) $v));
            if (! preg_match('/^[\d+\-() .]*$/', (string) $v) || $digitos < 7 || $digitos > 15) {
                $falla('Ese teléfono no está completo.');
            }
        };
    }

    /** Dos personas con el mismo nombre no se distinguen en una orden ni en un pago. */
    private function revisarNombre(string $nombre, Usuario $yo): void
    {
        if (! preg_match("/^\p{L}[\p{L}\p{M} .'’\-]*$/u", $nombre)) {
            throw ValidationException::withMessages(['nombre' => ['El nombre solo lleva letras.']]);
        }
        if (Usuario::whereKeyNot($yo->id)->whereRaw('LOWER(nombre) = ?', [mb_strtolower($nombre)])->exists()) {
            throw ValidationException::withMessages(['nombre' => ['Ya hay otra persona con ese nombre. Agrega tu segundo nombre o apellido.']]);
        }
    }

    /** Sin puntos ni espacios, como se compara para no repetirlo. */
    private function revisarDocumento(?string $documento, Usuario $yo): string
    {
        $limpio = mb_strtoupper(preg_replace('/[.\s]/', '', (string) $documento));
        $porQueNo = match (true) {
            $limpio === ''                                          => 'El documento no se puede dejar vacío: va en tus pagos.',
            ! preg_match('/^[A-Z]{0,3}-?\d[\d-]{4,17}$/', $limpio)   => 'Ese documento no está completo.',
            Usuario::whereKeyNot($yo->id)
                ->whereRaw("REPLACE(REPLACE(cedula, '.', ''), ' ', '') = ?", [$limpio])->exists()
                                                                    => 'Ese documento ya lo tiene otra persona en el programa. Revísalo o avísale a un supervisor.',
            default => null,
        };
        if ($porQueNo) throw ValidationException::withMessages(['cedula' => [$porQueNo]]);

        return $limpio;
    }

    private function avisar(Usuario $yo, string $antes): void
    {
        $que = implode(' y ', array_filter([
            $yo->wasChanged('nombre') ? "su nombre (antes {$antes})" : '',
            $yo->wasChanged('cedula') ? 'su documento' : '',
        ]));
        $aQuien = RangoDeUsuarios::activo() ? RangoDeUsuarios::superAdmins()->where('id', '!=', $yo->id)->pluck('id')->all() : [null];
        foreach ($aQuien as $id) {
            try {
                NotificacionService::crear('datos_cambiados_equipo', "{$yo->nombre} actualizó sus datos",
                    "Cambió {$que}. Salen en sus pagos y certificados: revísalo en su ficha.", ['usuario_id' => $yo->id], $id);
            } catch (\Throwable $e) {
                report($e); // Los datos ya quedaron guardados.
            }
        }
    }
}
