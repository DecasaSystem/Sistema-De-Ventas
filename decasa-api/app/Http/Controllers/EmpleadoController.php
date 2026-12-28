<?php

namespace App\Http\Controllers;

use App\Models\NominaConceptoTrabajador;
use App\Models\NominaPago;
use App\Models\Usuario;
use App\Services\CicloNomina;
use App\Services\CostoEmpleador;
use Illuminate\Support\Facades\DB;
use App\Services\NominaLiquidador;
use App\Support\QuienCambiaElSueldo;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * La vista de Nómina sobre los trabajadores.
 *
 * Acá NO se crea gente: un trabajador se da de alta una sola vez en
 * Trabajadores (UsuarioController) y aparece solo en esta lista. Lo que se
 * hace desde acá es lo propio de Nómina — asignarle sueldo, bonificación y
 * cada cuánto se le paga — más ver lo que lleva devengado en el ciclo.
 *
 * Antes esto era una segunda tabla de personas (`empleados`) paralela a
 * `usuarios`, y la misma persona podía existir dos veces sin relación.
 */
class EmpleadoController extends Controller
{
    private function comoJson(Usuario $e, ?Carbon $hoy = null): array
    {
        $base = [
            'id'                 => $e->id,
            'nombre'             => $e->nombre,
            'cedula'             => $e->cedula,
            // El cargo es el rol del trabajador, que se mantiene en Trabajadores.
            'cargo'              => $e->rolAsignado?->nombre,
            'no_usa_programa'    => (bool) $e->no_usa_programa,
            'nomina_sueldo_id'   => $e->nomina_sueldo_id,
            'nomina_desde'       => $e->nomina_desde?->toDateString(),
            'sueldo'             => $e->relationLoaded('sueldo') ? $e->sueldo : null,
            'nomina_bonificacion_id' => $e->nomina_bonificacion_id,
            'bonificacion_nombre'    => $e->bonificacion?->nombre,
            'periodicidad'       => $e->periodicidad,
            'periodicidad_label' => $e->labelPeriodicidad(),
            'activo'             => (bool) $e->activo,
            'valor_dia_efectivo'          => $e->valorDiaEfectivo(),
            'valor_hora_efectivo'         => $e->valorHoraEfectivo(),
            'horas_dia_efectivo'          => $e->horasDiaEfectivo(),
            'valor_auxilio_dia_efectivo'  => $e->valorAuxilioDiaEfectivo(),
            // Si le aplican, y cuánto es al mes en su sueldo (para que la
            // ficha pueda decir "+124.548 de auxilio en la quincena").
            'nomina_auxilio'              => $e->recibeAuxilio(),
            'nomina_seguridad_social'     => $e->aportaSeguridadSocial(),
            'valor_auxilio_mes_efectivo'          => $e->valorAuxilioMesEfectivo(),
            'valor_seguridad_social_mes_efectivo' => $e->valorSeguridadSocialMesEfectivo(),
            'nomina_tipo_contrato'        => $e->nomina_tipo_contrato,
            'nomina_fondo_cesantias'      => $e->nomina_fondo_cesantias,
            'nomina_fin_contrato'         => $e->nomina_fin_contrato ? \Carbon\Carbon::parse($e->nomina_fin_contrato)->toDateString() : null,
            'nomina_eps'                  => $e->nomina_eps,
            'nomina_fondo_pension'        => $e->nomina_fondo_pension,
            'nomina_caja_compensacion'    => $e->nomina_caja_compensacion,
            'nomina_arl'                  => $e->nomina_arl,
            'nomina_banco'                => $e->nomina_banco,
            'nomina_tipo_cuenta'          => $e->nomina_tipo_cuenta,
            'nomina_cuenta'               => $e->nomina_cuenta,
            'nomina_retiro'               => $e->nomina_retiro?->toDateString(),
            // Lo que paga la empresa por detrás, concepto por concepto: si le
            // aplica, con qué porcentaje y si es una excepción suya.
            'conceptos_empleador'         => CostoEmpleador::hayTablas()
                ? CostoEmpleador::conceptosDe($e, $hoy ?? CicloNomina::hoy())
                : [],
            'label_efectivo'      => $e->labelEfectivo(),
        ];

        if (! $hoy || ! $e->activo || ! $e->nomina_sueldo_id) {
            return $base + ['ciclo' => null, 'faltas_futuras' => 0];
        }

        $ciclo = NominaLiquidador::cicloActual($e, $hoy);

        $finCiclo = CicloNomina::fecha($ciclo['fecha_fin']);
        $futuras = $e->ausencias
            ->filter(fn ($a) => CicloNomina::fecha($a->fecha)->greaterThan($finCiclo))
            ->count();

        return $base + ['ciclo' => $ciclo, 'faltas_futuras' => $futuras];
    }

    /**
     * GET /api/nomina/empleados?incluir_inactivos=1
     *
     * Todos los trabajadores, no solo los de fábrica: a un vendedor con
     * sueldo base también se le puede liquidar. Quien no tenga sueldo
     * asignado sale igual en la lista, para poder asignárselo desde acá.
     */
    public function index(Request $request)
    {
        $hoy = CicloNomina::hoy();

        $q = Usuario::with(NominaLiquidador::relaciones())->orderBy('nombre');

        if (! $request->boolean('incluir_inactivos')) {
            $q->where('activo', true);
        }

        // "En nómina" es tener sueldo asignado. Sin este filtro la lista traía
        // a los 53 trabajadores, así que sacar a alguien no se notaba: se le
        // quitaba el sueldo pero seguía ahí, y parecía que el botón no servía.
        // Con `sin_sueldo=1` se piden los otros, para poder agregarlos.
        if ($request->boolean('sin_sueldo')) {
            $q->whereNull('nomina_sueldo_id');
        } elseif (! $request->boolean('todos')) {
            $q->whereNotNull('nomina_sueldo_id');
        }

        return response()->json($q->get()->map(fn (Usuario $e) => $this->comoJson($e, $hoy)));
    }

    /**
     * PATCH /api/nomina/empleados/{id}
     *
     * Solo lo que le toca a Nómina. El nombre, la cédula y el rol se cambian
     * en Trabajadores: acá se rebotan a propósito para que no haya dos sitios
     * editando lo mismo.
     */
    public function update(Request $request, int $id)
    {
        $trabajador = Usuario::findOrFail($id);

        $data = $request->validate([
            'nomina_sueldo_id'       => 'sometimes|nullable|exists:nomina_sueldos,id',
            'nomina_bonificacion_id' => 'sometimes|nullable|exists:nomina_bonificaciones,id',
            'periodicidad'           => ['sometimes', 'required', Rule::in(CicloNomina::FRECUENCIAS)],
            // Se puede corregir a mano: si alguien entró el 20 y se carga el
            // 25, hay que poder decirlo para que la primera quincena cuadre.
            'nomina_desde'           => 'sometimes|nullable|date',
            // Si le toca auxilio de transporte y si aporta seguridad social.
            // El mismo sueldo lo comparten unos con y otros sin.
            'nomina_auxilio'         => 'sometimes|boolean',
            'nomina_seguridad_social' => 'sometimes|boolean',
            // Sus excepciones a lo que paga la empresa por detrás: a uno no se
            // le paga pensión, otro tiene la ARL del taller. `aplica` null =
            // quitar la excepción y volver a lo de la empresa.
            // Contrato y fondo de cesantías: los usa la liquidación y la consignación.
            'nomina_tipo_contrato'   => ['sometimes', 'nullable', Rule::in(array_keys(\App\Models\NominaLiquidacion::CONTRATOS))],
            'nomina_fondo_cesantias' => 'sometimes|nullable|string|max:120',
            // Ficha completa: la usan el desprendible, el certificado y la PILA.
            'nomina_fin_contrato'      => 'sometimes|nullable|date',
            'nomina_eps'               => 'sometimes|nullable|string|max:120',
            'nomina_fondo_pension'     => 'sometimes|nullable|string|max:120',
            'nomina_caja_compensacion' => 'sometimes|nullable|string|max:120',
            'nomina_arl'               => 'sometimes|nullable|string|max:120',
            'nomina_banco'             => 'sometimes|nullable|string|max:120',
            'nomina_tipo_cuenta'       => ['sometimes', 'nullable', Rule::in(['ahorros', 'corriente', 'billetera'])],
            'nomina_cuenta'            => 'sometimes|nullable|string|max:40',
            'conceptos_empleador'                => 'sometimes|array',
            'conceptos_empleador.*.concepto_id'  => 'required|integer|exists:nomina_conceptos_empleador,id',
            'conceptos_empleador.*.aplica'       => 'nullable|boolean',
            'conceptos_empleador.*.porcentaje'   => 'nullable|numeric|min:0|max:100',
        ]);

        if ($porQue = QuienCambiaElSueldo::porQueNo($request->user(), $trabajador, $data)) {
            return response()->json(['message' => $porQue], 403);
        }

        $conceptos = $data['conceptos_empleador'] ?? null;
        unset($data['conceptos_empleador']);

        // Entra a nómina ahora: desde hoy, salvo que se diga otra fecha. Sin
        // esto, los ciclos ya cerrados le saldrían como pagos atrasados.
        if (! empty($data['nomina_sueldo_id']) && ! $trabajador->nomina_desde
            && ! array_key_exists('nomina_desde', $data)) {
            $data['nomina_desde'] = \App\Services\RangoFechas::hoyTexto();
        }

        DB::transaction(function () use ($trabajador, $data, $conceptos) {
            $trabajador->update($data);

            foreach ($conceptos ?? [] as $c) {
                $sinExcepcion = ($c['aplica'] ?? null) === null && ($c['porcentaje'] ?? null) === null;
                if ($sinExcepcion) {
                    NominaConceptoTrabajador::where('usuario_id', $trabajador->id)
                        ->where('concepto_id', $c['concepto_id'])->delete();
                    continue;
                }

                NominaConceptoTrabajador::updateOrCreate(
                    ['usuario_id' => $trabajador->id, 'concepto_id' => $c['concepto_id']],
                    // Solo el porcentaje distinto: le sigue aplicando.
                    ['aplica' => $c['aplica'] ?? true, 'porcentaje' => $c['porcentaje'] ?? null],
                );
            }
        });

        return response()->json($this->comoJson(
            $trabajador->fresh(NominaLiquidador::relaciones()), CicloNomina::hoy()
        ));
    }

    /**
     * DELETE /api/nomina/empleados/{id}
     *
     * Sacar a alguien de Nómina es quitarle el sueldo, no borrar a la
     * persona: el trabajador sigue existiendo en Trabajadores. Borrarlo de
     * verdad se hace allá, y solo si nunca cobró.
     */
    /**
     * PATCH /api/nomina/empleados/lote
     *
     * Ponerle el mismo sueldo y la misma frecuencia a varios de una. Los nueve
     * lijadores ganan lo mismo: cargarlos uno por uno son treinta y dos
     * formularios, y eso es lo que hace que nómina no arranque nunca.
     */
    public function lote(Request $request)
    {
        $data = $request->validate([
            'usuarios'           => 'required|array|min:1',
            'usuarios.*'         => 'integer|exists:usuarios,id',
            'nomina_sueldo_id'   => 'nullable|exists:nomina_sueldos,id',
            'periodicidad'       => ['nullable', Rule::in(['diario', 'semanal', 'quincenal', '20_dias', 'mensual'])],
            'nomina_bonificacion_id' => 'nullable|exists:nomina_bonificaciones,id',
        ]);

        // Solo se toca lo que venga: mandar el sueldo no debe borrarle a nadie
        // la frecuencia que ya tenía puesta.
        $cambios = array_filter([
            'nomina_sueldo_id'       => $data['nomina_sueldo_id'] ?? null,
            'periodicidad'           => $data['periodicidad'] ?? null,
            'nomina_bonificacion_id' => $data['nomina_bonificacion_id'] ?? null,
        ], fn ($v) => $v !== null);

        if (empty($cambios)) {
            return response()->json([
                'message' => 'No mandaste nada que cambiar: elige el sueldo, la frecuencia o la bonificación.',
            ], 422);
        }

        // En el grupo tampoco va uno mismo.
        $quien = $request->user();
        if (in_array((int) $quien->id, array_map('intval', $data['usuarios']), true)
            && ($porQue = QuienCambiaElSueldo::porQueNo($quien, $quien, $cambios))) {
            return response()->json(['message' => $porQue . ' Quítate de la selección para seguir con los demás.'], 403);
        }

        // Al entrar a nómina se marca desde cuándo, si no lo tenían: sin eso,
        // los ciclos ya cerrados aparecerían como pagos atrasados que nadie debe.
        if (isset($cambios['nomina_sueldo_id'])) {
            Usuario::whereIn('id', $data['usuarios'])
                ->whereNull('nomina_desde')
                ->update(['nomina_desde' => \App\Services\RangoFechas::hoyTexto()]);
        }

        $n = Usuario::whereIn('id', $data['usuarios'])->update($cambios);

        return response()->json([
            'ok'      => true,
            'message' => $n === 1 ? 'Se actualizó 1 trabajador.' : "Se actualizaron {$n} trabajadores.",
        ]);
    }

    public function destroy(int $id)
    {
        $trabajador = Usuario::findOrFail($id);
        $pagos = NominaPago::where('usuario_id', $id)->count();

        $trabajador->update(['nomina_sueldo_id' => null, 'nomina_bonificacion_id' => null]);

        return response()->json([
            'message' => $pagos > 0
                ? "\"{$trabajador->nombre}\" tiene {$pagos} pago(s) en el historial, que se conservan. " .
                  'Se le quitó el sueldo, así que deja de aparecer para cobrar.'
                : "Se le quitó el sueldo a \"{$trabajador->nombre}\": deja de aparecer para cobrar.",
        ]);
    }
}
