<?php

namespace App\Http\Controllers;

use App\Events\NuevaConversacionWa;
use App\Models\Cita;
use App\Models\ConversacionWa;
use App\Models\Herramienta;
use App\Models\Usuario;
use App\Services\ClientesRedes;
use App\Services\NotificacionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RedesController extends Controller
{
    // GET /api/redes/conversaciones
    public function index(Request $request)
    {
        $usuario = $request->user();
        $estado  = $request->query('estado'); // pendiente | tomada | terminada | null (todas)

        // Las archivadas ("Limpiar terminadas") no salen en la bandeja, pero siguen
        // en la base para el agente y las métricas.
        $q = ConversacionWa::with('tomadaPor:id,nombre')
            ->whereNull('archivada_at')
            ->orderByRaw("FIELD(estado, 'pendiente', 'tomada', 'terminada')")
            ->orderBy('created_at', 'desc');

        // Solo vendedores ven limitado a su tienda; supervisores y admin ven todo
        if ($usuario->rol === 'vendedor' && ($suTienda = $usuario->tiendaDeTrabajo())) {
            $q->where(function ($query) use ($suTienda) {
                $query->where('tienda_id', $suTienda)
                      ->orWhereNull('tienda_id');
            });
        }

        if ($estado) {
            $q->where('estado', $estado);
        }

        // El número del menú, que se pide en cada carga de la app: sin bajar las
        // conversaciones enteras con su historial (2026-12-23).
        if ($request->boolean('conteo')) {
            return response()->json(['total' => min(100, $q->reorder()->count())]);
        }

        return response()->json($q->limit(100)->get());
    }

    // POST /api/redes/webhook — recibe notificaciones de los agentes de WhatsApp e
    // Instagram. Sin usuario: el token lo verifica el middleware TokenDelAgente.
    public function webhook(Request $request)
    {
        $data = $request->validate([
            'tipo'           => 'required|string',
            'telefono'       => 'required|string',
            'nombre_cliente' => 'nullable|string',
            'resumen'        => 'required|string',
            'historial'      => 'nullable|array',
            'carrito'        => 'nullable|array',
            'datos_cita'     => 'nullable|array',
            'tienda_id'      => 'nullable|integer|exists:tiendas,id',
            'whatsapp_url'   => 'nullable|string',
            'contacto_url'   => 'nullable|string',
            'fuente'         => 'nullable|string|in:whatsapp,instagram',
            'idempotencia'   => 'nullable|string|max:100',
            // Nombre, celular y lo que contó el cliente (desde 2026-10-08). Solo se exige
            // que sea un objeto: lo de adentro lo limpia ClientesRedes. Un 422 aquí haría
            // que el agente descartara el aviso entero, tarjeta incluida.
            'contacto'       => 'nullable|array',
        ]);
        $contacto = $data['contacto'] ?? null;
        unset($data['contacto']);

        $tipos_validos  = ['pedido', 'cita', 'asesor', 'personalizacion', 'otro'];
        $data['tipo']   = in_array($data['tipo'], $tipos_validos) ? $data['tipo'] : 'otro';
        $data['fuente'] = $data['fuente'] ?? 'whatsapp';

        // Idempotencia: el mismo aviso no puede crear dos tarjetas.
        //
        // Los agentes mandan una clave por notificación (`idempotencia`) que se
        // conserva en su cola de reintentos. Hace falta porque el hash por minuto
        // no alcanza: si Render tarda más de 25 s en contestar, el agente da la
        // llamada por perdida y la repite a los 6 s —o la encola y la repite
        // horas después—, ya en otro minuto, y salían dos tarjetas y dos avisos
        // al celular de cada vendedor. Sin clave (agente viejo) se usa el hash
        // de siempre.
        $clave = $data['idempotencia'] ?? null;
        unset($data['idempotencia']);
        $hash = $clave
            ? hash('sha256', 'id|' . $clave)
            : hash('sha256', ($data['telefono'] ?? '') . '|' . ($data['resumen'] ?? '') . '|' . date('Y-m-d H:i'));
        $data['hash_idempotencia'] = $hash;

        $existente = ConversacionWa::where('hash_idempotencia', $hash)->first();
        if ($existente) {
            return response()->json($existente, 200);
        }

        try {
            $conv = ConversacionWa::create($data);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // Dos entregas del mismo aviso al mismo tiempo: la otra ya la guardó.
            return response()->json(ConversacionWa::where('hash_idempotencia', $hash)->firstOrFail(), 200);
        }

        // El cliente canceló su cita con el agente: la cita que ya estaba en el
        // módulo Citas se marca cancelada para que nadie lo espere en la tienda.
        if ($this->esCancelacionDeCita($conv)) {
            $this->cancelarCitaDelCliente($conv);
        }

        // Ficha en Clientes → Redes (nombre, celular, qué busca). Nunca debe tumbar la
        // tarjeta: si falla, se registra y la tarjeta sigue su camino.
        try {
            ClientesRedes::registrarDesdeAviso($conv, $contacto, $this->esCancelacionDeCita($conv));
        } catch (\Throwable $e) {
            \Log::warning('[clientes-redes] no se pudo registrar el aviso ' . $conv->id . ': ' . $e->getMessage());
        }

        try {
            broadcast(new NuevaConversacionWa($conv));
        } catch (\Throwable $e) {
            \Log::warning('[broadcast] Fallo webhook NuevaConversacionWa: ' . $e->getMessage());
        }

        $esInstagram = ($conv->fuente === 'instagram');
        $canal       = $esInstagram ? 'Instagram' : 'WhatsApp';

        $titulos = [
            'pedido'          => "Nuevo pedido ({$canal})",
            'cita'            => "Cita agendada ({$canal})",
            'asesor'          => "Cliente solicita asesor ({$canal})",
            'personalizacion' => "Solicitud de personalización ({$canal})",
            'otro'            => "Mensaje de {$canal}",
        ];
        $titulo  = $this->esCancelacionDeCita($conv)
            ? "Cita cancelada ({$canal})"
            : ($titulos[$conv->tipo] ?? "Mensaje de {$canal}");
        $mensaje = ($conv->nombre_cliente ? $conv->nombre_cliente . ': ' : '') . $conv->resumen;

        // Solo usuarios con acceso al módulo de redes
        $queryUsuarios = Usuario::whereIn('rol', ['vendedor', 'supervisor'])
            ->where('activo', true)
            ->where('acceso_redes', true);
        if ($conv->tipo === 'cita' && $conv->tienda_id) {
            $queryUsuarios->where(function ($q) use ($conv) {
                $q->where('rol', 'supervisor')
                  ->orWhere(fn ($q2) => $q2->trabajanHoyEn((int) $conv->tienda_id));
            });
        }
        $usuarios = $queryUsuarios->get();

        foreach ($usuarios as $u) {
            NotificacionService::crear('redes', $titulo, $mensaje, ['conversacion_id' => $conv->id], $u->id);
        }

        return response()->json($conv, 201);
    }

    // POST /api/redes/conversaciones/{id}/tomar — atómico: primero que llega toma
    public function tomar(Request $request, $id)
    {
        $usuario = $request->user();

        // Transacción mínima: solo el UPDATE atómico
        $convId = DB::transaction(function () use ($id, $usuario) {
            $c = ConversacionWa::lockForUpdate()->findOrFail($id);

            if ($c->estado !== 'pendiente') {
                return null;
            }

            $c->update([
                'estado'     => 'tomada',
                'tomada_por' => $usuario->id,
                'tomada_at'  => now(),
            ]);

            $this->silenciarBot($c->telefono, true);

            return $c->id;
        });

        if (!$convId) {
            return response()->json(['error' => 'Esta conversación ya fue tomada por otro vendedor.'], 409);
        }

        // Cargar el modelo con la relación fuera de la transacción
        $conv = ConversacionWa::with('tomadaPor:id,nombre')->findOrFail($convId);

        // Si es una cita, crear registro en módulo Citas
        $citaCreada = false;
        $citaId     = null;

        // Una tarjeta de cita crea la cita en el módulo Citas, salvo que sea el
        // aviso de una cancelación, o que el cliente ya la haya cancelado con el
        // agente antes de que alguien tomara la tarjeta: antes las dos terminaban
        // en una cita "confirmada" de alguien que avisó que no iba.
        if ($conv->tipo === 'cita' && ! $this->esCancelacionDeCita($conv) && ! $this->seCanceloDespues($conv)) {
            try {
                $dc   = $conv->datos_cita ?? [];
                $cita = Cita::firstOrCreate(
                    ['conversacion_wa_id' => $conv->id],
                    [
                        'asesor_id'      => $usuario->id,
                        'tienda_id'      => $conv->tienda_id ?? null,
                        'nombre_cliente' => $conv->nombre_cliente,
                        'telefono'       => $conv->telefono,
                        'contacto_url'   => $conv->contacto_url,
                        'fuente'         => $conv->fuente ?? 'whatsapp',
                        'dia'            => $dc['dia']    ?? 'Por definir',
                        'hora'           => $dc['hora']   ?? 'Por definir',
                        'motivo'         => $dc['motivo'] ?? null,
                        'estado'         => 'confirmada',
                        'fecha_cita'     => $this->fechaDeCita($dc),
                        'cita_agente_id' => $this->citaAgenteId($dc),
                    ]
                );
                $citaCreada = $cita->wasRecentlyCreated;
                $citaId     = $cita->id;
                \Log::info('tomar: Cita ' . ($citaCreada ? 'creada' : 'ya existía'), ['conv_id' => $conv->id, 'cita_id' => $citaId]);
            } catch (\Throwable $e) {
                \Log::error('tomar: error creando Cita', ['conv_id' => $conv->id, 'error' => $e->getMessage()]);
            }
        }

        try {
            broadcast(new NuevaConversacionWa($conv));
        } catch (\Throwable $e) {
            \Log::warning('[broadcast] Fallo al emitir NuevaConversacionWa: ' . $e->getMessage());
        }

        return response()->json(array_merge($conv->toArray(), [
            'cita_creada' => $citaCreada,
            'cita_id'     => $citaId,
        ]));
    }

    // El agente avisa la cancelación de una cita con tipo 'cita' y
    // datos_cita.cancelada = true (Agente-ws / Agente-ig, herramienta cancelar_cita).
    private function esCancelacionDeCita(ConversacionWa $conv): bool
    {
        return $conv->tipo === 'cita' && ! empty(($conv->datos_cita ?? [])['cancelada']);
    }

    // ¿Las dos cosas hablan del mismo día de cita? El agente manda el día como
    // texto ("Jueves 9 de octubre"); si los dos se pueden leer como fecha se
    // comparan fechas, y si no, el texto sin mayúsculas ni espacios de más.
    private function mismoDiaDeCita(?string $diaA, ?string $diaB, ?string $fechaB = null): bool
    {
        if (! $diaA) return false;
        $fechaA = $this->parsearFechaCita($diaA);
        $fechaB = $fechaB ?: ($diaB ? $this->parsearFechaCita($diaB) : null);
        if ($fechaA && $fechaB) return $fechaA === substr($fechaB, 0, 10);

        $norm = fn ($s) => mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $s)));
        return $diaB !== null && $norm($diaA) === $norm($diaB);
    }

    // La fecha real de la cita. Los agentes nuevos la mandan en ISO (`fecha`);
    // con los viejos se adivina del texto del día como antes.
    private function fechaDeCita(array $dc): ?string
    {
        if (! empty($dc['fecha']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dc['fecha'])) {
            return $dc['fecha'];
        }
        return ! empty($dc['dia']) ? $this->parsearFechaCita($dc['dia']) : null;
    }

    // Id de la cita en el agente (citas_agentes.id), si vino y es un número.
    private function citaAgenteId(array $dc): ?int
    {
        $id = $dc['cita_agente_id'] ?? null;
        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }

    // ¿Llegó, después de esta tarjeta de cita, el aviso de que el cliente la canceló?
    private function seCanceloDespues(ConversacionWa $conv): bool
    {
        $dc = $conv->datos_cita ?? [];
        if (! $conv->telefono || (empty($dc['dia']) && ! $this->citaAgenteId($dc))) return false;

        return ConversacionWa::where('telefono', $conv->telefono)
            ->where('tipo', 'cita')
            ->where('id', '>', $conv->id)
            ->get(['id', 'datos_cita'])
            ->contains(function ($c) use ($dc) {
                $cancelacion = $c->datos_cita ?? [];
                if (empty($cancelacion['cancelada'])) return false;

                // Con los dos ids (agentes nuevos) se compara la identidad, no el día.
                $idCancelada = $this->citaAgenteId(['cita_agente_id' => $cancelacion['cita_id'] ?? null]);
                $idAgendada  = $this->citaAgenteId($dc);
                if ($idCancelada && $idAgendada) return $idCancelada === $idAgendada;

                return $this->mismoDiaDeCita($cancelacion['dia'] ?? null, $dc['dia'] ?? null, $this->fechaDeCita($dc));
            });
    }

    // Cancela en el módulo Citas la cita de ese cliente para el día que avisó.
    private function cancelarCitaDelCliente(ConversacionWa $conv): void
    {
        $dc = $conv->datos_cita ?? [];
        try {
            $citas = Cita::where('telefono', $conv->telefono)
                ->whereIn('estado', ['pendiente', 'confirmada'])
                ->get();

            // El agente manda el id de SU cita (citas_agentes.id) en `cita_id`.
            // Si la cita del módulo lo tiene guardado, se cruza por ahí; si no
            // (citas creadas antes de este cambio), por el día.
            $idCancelada = $this->citaAgenteId(['cita_agente_id' => $dc['cita_id'] ?? null]);

            foreach ($citas as $cita) {
                $coincide = ($idCancelada && $cita->cita_agente_id)
                    ? (int) $cita->cita_agente_id === $idCancelada
                    : $this->mismoDiaDeCita($dc['dia'] ?? null, $cita->dia, $cita->fecha_cita?->toDateString());
                if (! $coincide) {
                    continue;
                }
                $nota = 'Cancelada por el cliente con el agente' . (! empty($dc['motivo']) ? ': ' . $dc['motivo'] : '.');
                $cita->update([
                    'estado' => 'cancelada',
                    'notas'  => trim(($cita->notas ? $cita->notas . "\n" : '') . $nota),
                ]);
            }
        } catch (\Throwable $e) {
            \Log::warning('[redes] no se pudo cancelar la cita del cliente: ' . $e->getMessage(), ['conv_id' => $conv->id]);
        }
    }

    // Los bots de WhatsApp/Instagram comparten esta misma base de datos y se
    // auto-silencian leyendo estado_usuario.transferido (join por clientes_wa.telefono,
    // que llega igual en ambos lados — con prefijo ig_<psid> cuando es Instagram, ver
    // InstagramAgent/db.js). Antes solo el propio bot podía activar ese flag (cuando el
    // cliente pedía asesor); ahora el clic real de "Tomar"/"Terminar" en este panel es
    // la fuente de verdad, para que la IA no le siga respondiendo al cliente mientras un
    // asesor humano ya se está haciendo cargo (y evitar que hablen los dos al tiempo).
    private function silenciarBot(?string $telefono, bool $transferido): void
    {
        if (!$telefono) return;

        try {
            DB::update(
                'INSERT INTO estado_usuario (usuario_id, transferido)
                 SELECT id, ? FROM clientes_wa WHERE telefono = ?
                 ON DUPLICATE KEY UPDATE transferido = VALUES(transferido)',
                [$transferido, $telefono]
            );
        } catch (\Throwable $e) {
            \Log::warning('[redes] no se pudo sincronizar transferido con el bot: ' . $e->getMessage());
        }
    }

    private function parsearFechaCita(string $dia): ?string
    {
        static $meses = [
            'enero' => 1, 'febrero' => 2, 'marzo' => 3, 'abril' => 4,
            'mayo' => 5, 'junio' => 6, 'julio' => 7, 'agosto' => 8,
            'septiembre' => 9, 'octubre' => 10, 'noviembre' => 11, 'diciembre' => 12,
        ];

        // Matches: "martes 3 de junio", "3 de junio", "martes 03 de junio de 2026"
        if (!preg_match('/(\d{1,2})\s+de\s+(\w+)(?:\s+de\s+(\d{4}))?/i', $dia, $m)) {
            return null;
        }

        $mesNom = strtolower($m[2]);
        if (!isset($meses[$mesNom])) return null;

        $tz  = 'America/Bogota';
        $hoy = Carbon::today($tz);
        $anio = isset($m[3]) && $m[3] ? (int) $m[3] : $hoy->year;

        $fecha = Carbon::createFromDate($anio, $meses[$mesNom], (int) $m[1], $tz);

        // If the calculated date is in the past (and no explicit year was given), assume next year
        if (!isset($m[3]) && $fecha->lt($hoy)) {
            $fecha->addYear();
        }

        return $fecha->toDateString();
    }

    // DELETE /api/redes/conversaciones/terminadas — solo supervisor
    //
    // Archiva, no borra (ver migración archivar_conversaciones_de_redes): el
    // agente usa estas filas para saber si un asesor ya atendió al cliente, y las
    // métricas se calculan con ellas. Se sigue respondiendo `eliminadas` porque
    // es lo que lee la pantalla.
    public function limpiarTerminadas()
    {
        $archivadas = ConversacionWa::where('estado', 'terminada')
            ->whereNull('archivada_at')
            ->update(['archivada_at' => now()]);

        return response()->json(['eliminadas' => $archivadas, 'archivadas' => $archivadas]);
    }

    // POST /api/redes/conversaciones/{id}/terminar
    public function terminar(Request $request, $id)
    {
        $usuario = $request->user();
        $conv    = ConversacionWa::with('tomadaPor:id,nombre')->findOrFail($id);

        // Solo quien la tomó o un supervisor puede terminarla
        if ($conv->tomada_por !== $usuario->id && $usuario->rol !== 'supervisor') {
            return response()->json(['error' => 'Solo quien tomó la conversación puede terminarla.'], 403);
        }

        if ($conv->estado === 'terminada') {
            return response()->json(['error' => 'Ya está terminada.'], 409);
        }

        $conv->update([
            'estado'       => 'terminada',
            'terminada_at' => now(),
        ]);

        $this->silenciarBot($conv->telefono, false);

        // Si la conversación tiene una cita vinculada, también completarla
        Cita::where('conversacion_wa_id', $conv->id)
            ->whereNotIn('estado', ['completada', 'cancelada'])
            ->update(['estado' => 'completada', 'updated_at' => now()]);

        try {
            broadcast(new NuevaConversacionWa($conv->fresh('tomadaPor:id,nombre')));
        } catch (\Throwable $e) {}

        return response()->json($conv->fresh('tomadaPor:id,nombre'));
    }

    // GET /api/redes/metricas — panel de métricas de los agentes de IA (WhatsApp + Instagram).
    // Base cross-canal: conversaciones_wa (propiedad de Laravel, tiene fuente/estado/tomada_por).
    // Embudo conversacional del bot de Instagram: ig_eventos (propiedad del agente IG).
    public function metricas(Request $request)
    {
        [$desde, $hasta] = $this->rangoMetricas($request);
        // Los días son de Bogotá y la base guarda UTC: sin pasar el rango a UTC,
        // lo que llegaba después de las 7 p. m. se contaba en el día siguiente
        // (y "hoy" quedaba vacío a esa hora). Mismo criterio que StatsController.
        $rango = [
            Carbon::parse($desde, 'America/Bogota')->startOfDay()->setTimezone('UTC')->toDateTimeString(),
            Carbon::parse($hasta, 'America/Bogota')->endOfDay()->setTimezone('UTC')->toDateTimeString(),
        ];

        $base  = ConversacionWa::whereBetween('created_at', $rango);
        $total = (clone $base)->count();

        $porFuente = (clone $base)->selectRaw('fuente, COUNT(*) as n')->groupBy('fuente')->pluck('n', 'fuente');
        $porTipo   = (clone $base)->selectRaw('tipo, COUNT(*) as n')->groupBy('tipo')->pluck('n', 'tipo');
        $porEstado = (clone $base)->selectRaw('estado, COUNT(*) as n')->groupBy('estado')->pluck('n', 'estado');

        // Tiempo promedio de respuesta del equipo: de creada a tomada, en minutos.
        $tiempoRespuesta = (clone $base)->whereNotNull('tomada_at')
            ->selectRaw('AVG(TIMESTAMPDIFF(MINUTE, created_at, tomada_at)) as m')->value('m');

        $porVendedor = DB::table('conversaciones_wa as c')
            ->leftJoin('usuarios as u', 'u.id', '=', 'c.tomada_por')
            ->whereBetween('c.created_at', $rango)
            ->whereNotNull('c.tomada_por')
            ->selectRaw("COALESCE(u.nombre, 'Sin asignar') as vendedor, COUNT(*) as n")
            ->groupBy('vendedor')->orderByDesc('n')->limit(15)->get();

        // Serie diaria para el gráfico de tendencia.
        $serie = (clone $base)->selectRaw("DATE(CONVERT_TZ(created_at, '+00:00', '-05:00')) as dia, COUNT(*) as n")
            ->groupBy('dia')->orderBy('dia')->get();

        // Embudo del bot de Instagram. La tabla ig_eventos la crea el agente IG; si aún no
        // existe (o está vacía) se omite esta sección sin romper el resto del panel.
        $instagram = null;
        $igTop = [];
        try {
            $ev = DB::table('ig_eventos')->whereBetween('created_at', $rango)
                ->selectRaw('tipo, COUNT(*) as n')->groupBy('tipo')->pluck('n', 'tipo');
            $conv = (int) ($ev['conversacion'] ?? 0);
            $ped  = (int) ($ev['pedido'] ?? 0);
            $instagram = [
                'conversaciones'   => $conv,
                'busquedas'        => (int) ($ev['busqueda'] ?? 0),
                'productos_vistos' => (int) ($ev['producto_visto'] ?? 0),
                'transferencias'   => (int) ($ev['transferencia'] ?? 0),
                'citas'            => (int) ($ev['cita'] ?? 0),
                'pedidos'          => $ped,
                'sin_resolver'     => (int) ($ev['sin_resolver'] ?? 0),
                'tasa_conversion'  => $conv ? round($ped / $conv * 100, 1) : 0,
            ];
            $igTop = DB::table('ig_eventos')->whereBetween('created_at', $rango)
                ->where('tipo', 'producto_visto')->whereNotNull('detalle')
                ->selectRaw('detalle as nombre, COUNT(*) as veces')
                ->groupBy('detalle')->orderByDesc('veces')->limit(8)->get();
        } catch (\Throwable $e) {
            \Log::info('[metricas] ig_eventos no disponible: ' . $e->getMessage());
        }

        // Embudo del bot de WhatsApp. La tabla wa_eventos la crea el agente de WhatsApp;
        // si aún no existe (o está vacía) se omite esta sección sin romper el panel.
        $whatsapp = null;
        $waTop = [];
        try {
            $evW = DB::table('wa_eventos')->whereBetween('created_at', $rango)
                ->selectRaw('tipo, COUNT(*) as n')->groupBy('tipo')->pluck('n', 'tipo');
            $convW = (int) ($evW['conversacion'] ?? 0);
            $pedW  = (int) ($evW['pedido'] ?? 0);
            $whatsapp = [
                'conversaciones'   => $convW,
                'busquedas'        => (int) ($evW['busqueda'] ?? 0),
                'productos_vistos' => (int) ($evW['producto_visto'] ?? 0),
                'transferencias'   => (int) ($evW['transferencia'] ?? 0),
                'citas'            => (int) ($evW['cita'] ?? 0),
                'pedidos'          => $pedW,
                'sin_resolver'     => (int) ($evW['sin_resolver'] ?? 0),
                'tasa_conversion'  => $convW ? round($pedW / $convW * 100, 1) : 0,
            ];
            $waTop = DB::table('wa_eventos')->whereBetween('created_at', $rango)
                ->where('tipo', 'producto_visto')->whereNotNull('detalle')
                ->selectRaw('detalle as nombre, COUNT(*) as veces')
                ->groupBy('detalle')->orderByDesc('veces')->limit(8)->get();
        } catch (\Throwable $e) {
            \Log::info('[metricas] wa_eventos no disponible: ' . $e->getMessage());
        }

        return response()->json([
            'desde'                   => $desde,
            'hasta'                   => $hasta,
            'total'                   => $total,
            'por_fuente'              => $porFuente,
            'por_tipo'                => $porTipo,
            'por_estado'              => $porEstado,
            'tiempo_respuesta_min'    => $tiempoRespuesta !== null ? round($tiempoRespuesta, 1) : null,
            'por_vendedor'            => $porVendedor,
            'serie'                   => $serie,
            'instagram'               => $instagram,
            'instagram_top_productos' => $igTop,
            'whatsapp'                => $whatsapp,
            'whatsapp_top_productos'  => $waTop,
        ]);
    }

    /**
     * GET /api/redes/catalogos — los enlaces de los catálogos.
     *
     * Ahora salen de `herramientas`, que es donde se editan: antes vivían en
     * `configuracion` y no había pantalla para cambiarlos. Se responde igual
     * que siempre —{clave_corta: url}— y con la misma clave de antes, para que
     * lo que ya consumía esto no note el cambio.
     */
    public function catalogos()
    {
        $filas = Herramienta::where('activo', true)
            ->where('clave', 'like', 'catalogo_%')
            ->orderBy('orden')
            ->get(['clave', 'contenido']);

        $out = [];
        foreach ($filas as $f) {
            $out[str_replace('catalogo_', '', $f->clave)] = $f->contenido;
        }

        return response()->json($out);
    }

    private function rangoMetricas(Request $r): array
    {
        $hoy = Carbon::now('America/Bogota');
        switch ($r->query('periodo')) {
            case 'hoy':
                return [$hoy->toDateString(), $hoy->toDateString()];
            case 'semana':
                return [$hoy->copy()->startOfWeek()->toDateString(), $hoy->toDateString()];
            case 'mes_anterior':
                return [$hoy->copy()->subMonth()->startOfMonth()->toDateString(), $hoy->copy()->subMonth()->endOfMonth()->toDateString()];
            case 'anio':
                return [$hoy->copy()->startOfYear()->toDateString(), $hoy->toDateString()];
            default: // 'mes' o rango personalizado
                return [
                    $r->query('desde', $hoy->copy()->startOfMonth()->toDateString()),
                    $r->query('hasta', $hoy->toDateString()),
                ];
        }
    }
}
