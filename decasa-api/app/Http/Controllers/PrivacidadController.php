<?php

namespace App\Http\Controllers;

use App\Support\EsquemasPlantillas;
use App\Support\PlantillasDocumento;

/**
 * La política de privacidad, abierta a cualquiera: Google la pide para dejar
 * entrar con sus cuentas y la ley de datos (1581) para tratar los de clientes y
 * trabajadores. El texto se cambia en Gestión → Documentos.
 */
class PrivacidadController extends Controller
{
    /** GET /api/public/privacidad */
    public function __invoke()
    {
        $e    = PlantillasDocumento::empresa();
        $doc  = PlantillasDocumento::vigente(EsquemasPlantillas::PRIVACIDAD);
        $t    = $doc['contenido'];
        $dato = fn (string $campo, string ...$siNo) => collect([$t[$campo] ?? '', ...array_map(fn ($k) => $e[$k] ?? '', $siNo)])
            ->first(fn ($v) => trim((string) $v) !== '', '');
        $responsable = $dato('responsable', 'nombre_completo', 'nombre');

        $secciones = [];
        foreach (EsquemasPlantillas::de(EsquemasPlantillas::PRIVACIDAD)['campos'] as $c) {
            if ($c['tipo'] !== 'multilinea' || trim((string) ($t[$c['campo']] ?? '')) === '') continue;
            $secciones[] = ['titulo' => $c['etiqueta'], 'texto' => PlantillasDocumento::conDatos($t[$c['campo']], ['empresa' => $responsable])];
        }

        return response()->json([
            'responsable' => $responsable,
            'nit'         => $e['nit'] ?? '',
            'direccion'   => $e['direccion'] ?? '',
            'telefono'    => $e['telefono'] ?? '',
            'correo'      => $dato('correo', 'correo'),
            // La versión es el día en que se guardó; el texto de fábrica no tiene fecha.
            'desde'       => preg_match('/^\d{4}-\d{2}-\d{2}/', $doc['version'], $m) ? $m[0] : null,
            'secciones'   => $secciones,
        ]);
    }
}
