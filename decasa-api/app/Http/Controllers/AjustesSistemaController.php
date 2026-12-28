<?php

namespace App\Http\Controllers;

use App\Support\AjustesSistema;
use App\Support\SedesYHorario;
use Illuminate\Http\Request;

/**
 * Gestión → Ajustes: interruptores que cambian cómo trabaja el sistema.
 *
 * Leerlos lo necesita cualquiera con sesión (la pantalla del taller pregunta
 * si tiene que pedir estrellas); cambiarlos, solo un supervisor (la ruta va
 * con `role:supervisor`).
 */
class AjustesSistemaController extends Controller
{
    /** GET /api/ajustes-sistema */
    public function index()
    {
        return response()->json(AjustesSistema::todos());
    }

    /** PATCH /api/ajustes-sistema */
    public function update(Request $request)
    {
        $data = $request->validate([
            'calificar_trabajadores_taller'  => 'sometimes|boolean',
            'declaracion_disenos_especiales' => 'sometimes|boolean',
            'declaracion_personalizados'     => 'sometimes|boolean',
            'tela_por_definir'               => 'sometimes|boolean',
            'caja_conductor'                 => 'sometimes|boolean',
            // Hasta qué % baja solo el vendedor el precio de una consulta de costo.
            'tope_rebaja_consulta'           => 'sometimes|numeric|min:0|max:100',
            // Vacío vale: no avisar con anticipación (el "Entrega hoy" sigue).
            'avisar_entrega_dias_antes'      => 'sometimes|array',
            'avisar_entrega_dias_antes.*'    => 'integer|in:' . implode(',', AjustesSistema::DIAS_AVISO_POSIBLES),
            // Los trabajos que se escogen al agregar una restauración.
            'trabajos_restauracion'          => 'sometimes|array|max:40',
            'trabajos_restauracion.*'        => 'nullable|string|max:60',
            // Embudo: cómo nos conoció el cliente y por qué se pierde una cotización.
            'origenes_cliente'               => 'sometimes|array|min:1|max:30',
            'origenes_cliente.*'             => 'nullable|string|max:60',
            'motivos_perdida'                => 'sometimes|array|min:1|max:30',
            'motivos_perdida.*'              => 'nullable|string|max:60',
            // Las listas de fabricación de Nueva orden (material, patas…): todas
            // las cambiadas juntas, clave plantilla:campo.
            'opciones_fabricacion'           => 'sometimes|array|max:80',
            'opciones_fabricacion.*'         => 'array|max:40',
            'opciones_fabricacion.*.*'       => 'nullable|string|max:60',
            // Pasos del taller y días de fabricación por tipo de mueble.
            'plantillas_taller'              => 'sometimes|array|max:40',
            'plantillas_taller.*.pasos'      => 'nullable|array|max:20',
            'plantillas_taller.*.pasos.*'    => 'string|max:40',
            'plantillas_taller.*.dias'       => 'nullable|integer|min:1|max:180',
            // El horario de atención que dicen Herramientas y los agentes de chat
            // (SedesYHorario valida la forma: cierre después de abrir, etc.).
            'horario_atencion'               => 'sometimes|array',
        ]);

        if (array_key_exists('horario_atencion', $data)) {
            SedesYHorario::definirHorario($data['horario_atencion']);
        }

        if (array_key_exists('avisar_entrega_dias_antes', $data)) {
            AjustesSistema::definirDiasAvisoEntrega($data['avisar_entrega_dias_antes'] ?? []);
        }
        if (array_key_exists('tope_rebaja_consulta', $data)) {
            AjustesSistema::definirTopeRebajaConsulta((float) $data['tope_rebaja_consulta']);
        }
        if (array_key_exists('plantillas_taller', $data)) {
            \App\Support\PlantillasTaller::definir($data['plantillas_taller'] ?? []);
        }
        if (array_key_exists('opciones_fabricacion', $data)) {
            AjustesSistema::definirOpcionesFabricacion($data['opciones_fabricacion'] ?? []);
        }
        foreach (['origenes_cliente' => AjustesSistema::ORIGENES_CLIENTE, 'motivos_perdida' => AjustesSistema::MOTIVOS_PERDIDA] as $k => $clave) {
            if (array_key_exists($k, $data)) AjustesSistema::definirLista($clave, $data[$k] ?? []);
        }
        if (array_key_exists('trabajos_restauracion', $data)) {
            AjustesSistema::definirTrabajosRestauracion($data['trabajos_restauracion'] ?? []);
        }

        $claves = [
            'calificar_trabajadores_taller'  => AjustesSistema::CALIFICAR_TALLER,
            'declaracion_disenos_especiales' => AjustesSistema::DECLARACION_ESPECIALES,
            'declaracion_personalizados'     => AjustesSistema::DECLARACION_PERSONALIZADOS,
            'tela_por_definir'               => AjustesSistema::PEDIR_TELA,
            'caja_conductor'                 => AjustesSistema::CAJA_CONDUCTOR,
        ];
        // Al prender la caja del conductor se anota desde cuándo: lo cobrado
        // antes no queda a cargo de nadie. Apagarla y volverla a prender
        // arranca otra vez desde ese día.
        if (! empty($data['caja_conductor']) && ! AjustesSistema::cajaConductor()) {
            \Illuminate\Support\Facades\DB::table('configuracion')->updateOrInsert(
                ['clave' => AjustesSistema::CAJA_CONDUCTOR_DESDE],
                ['valor' => \App\Services\RangoFechas::hoyTexto()],
            );
        }
        foreach ($claves as $campo => $clave) {
            if (array_key_exists($campo, $data)) AjustesSistema::definir($clave, (bool) $data[$campo]);
        }

        return response()->json(AjustesSistema::todos());
    }
}
