<?php

namespace App\Services\Nomina;

use App\Models\NominaAjuste;
use App\Models\NominaPago;
use App\Models\NominaPrestamoCuota;
use App\Models\Usuario;

/**
 * El desprendible (colilla) de un pago de nómina y el certificado laboral
 * (usuario, 2026-12-22: "un apartado profesional como los ERP").
 *
 * No calcula nada nuevo: lee lo congelado en el pago (`nomina_pagos`) y lo
 * acomoda en devengado y deducciones. La suma tiene que dar el `total` del
 * pago; si un pago viejo no cuadra (redondeos de antes), la diferencia sale en
 * un renglón "Ajuste de redondeo" para que el papel nunca diga otra cifra.
 */
class Desprendible
{
    public static function de(NominaPago $p): array
    {
        $p->loadMissing(['trabajador.rolAsignado', 'ajustes', 'producciones']);
        $dev = [];
        $ded = [];
        $agregar = function (array &$lista, string $nombre, float $monto, ?string $detalle = null) {
            if (abs($monto) >= 0.5) $lista[] = ['nombre' => $nombre, 'detalle' => $detalle, 'monto' => round($monto, 2)];
        };

        $agregar($dev, 'Sueldo', (float) $p->subtotal, self::num($p->dias) . ' días × ' . self::pesos($p->valor_dia)
            . ((float) ($p->dias_vacaciones ?? 0) > 0 ? ' (incluye ' . self::num($p->dias_vacaciones) . ' de vacaciones)' : ''));
        $agregar($dev, 'Auxilio de transporte', (float) $p->auxilio_transporte);
        $agregar($dev, 'Horas extra y recargos', (float) ($p->horas_extra ?? 0), self::detalleHoras($p->horas_extra_detalle));
        $agregar($dev, $p->bonificacion_nombre ?: 'Bonificación', (float) $p->bonificacion, $p->bonificacion_detalle);
        foreach ($p->ajustes as $a) {
            /** @var NominaAjuste $a */
            (float) $a->monto >= 0
                ? $agregar($dev, $a->nombre, (float) $a->monto, $a->fecha?->format('d/m/Y'))
                : $agregar($ded, $a->nombre, -(float) $a->monto, $a->fecha?->format('d/m/Y'));
        }

        $agregar($ded, 'Faltas', (float) $p->descuento_faltas);
        $agregar($ded, 'Incapacidad (auxilio de esos días)', (float) $p->descuento_incapacidad);
        $agregar($ded, 'Salud y pensión', (float) $p->descuento_seguridad_social);
        $cuotas = NominaPrestamoCuota::where('nomina_pago_id', $p->id)->sum('monto');
        $agregar($ded, 'Cuota de préstamo', (float) $cuotas);

        $totalDev = round(array_sum(array_column($dev, 'monto')), 2);
        $totalDed = round(array_sum(array_column($ded, 'monto')), 2);
        $dif = round((float) $p->total - ($totalDev - $totalDed), 2);
        if (abs($dif) >= 1) {
            $dif > 0 ? $agregar($dev, 'Ajuste de redondeo', $dif) : $agregar($ded, 'Ajuste de redondeo', -$dif);
            $totalDev = round(array_sum(array_column($dev, 'monto')), 2);
            $totalDed = round(array_sum(array_column($ded, 'monto')), 2);
        }
        $adelantos = (float) ($p->adelantos ?? 0);
        $t = $p->trabajador;

        return [
            'empresa'     => \App\Support\PlantillasDocumento::empresa(),
            'numero'      => $p->id,
            'trabajador'  => [
                'nombre' => $t?->nombre, 'cedula' => $t?->cedula, 'cargo' => $t?->rolAsignado?->nombre,
                'eps' => $t?->nomina_eps, 'pension' => $t?->nomina_fondo_pension,
                'cuenta' => $t?->nomina_cuenta ? trim(($t->nomina_banco ?? '') . ' ' . ($t->nomina_tipo_cuenta ?? '') . ' ' . self::ultimos($t->nomina_cuenta)) : null,
            ],
            'periodo'     => $p->nombreCiclo(),
            'desde'       => $p->fecha_inicio?->format('d/m/Y'),
            'hasta'       => $p->fecha_fin?->format('d/m/Y'),
            'pagado'      => $p->pagado_at?->timezone('America/Bogota')->format('d/m/Y'),
            'sueldo'      => $p->sueldo_nombre,
            'devengado'   => $dev,
            'deducciones' => $ded,
            'total_devengado'   => $totalDev,
            'total_deducciones' => $totalDed,
            'neto'        => round((float) $p->total, 2),
            'adelantos'   => round($adelantos, 2),
            'entregado'   => round((float) $p->total - $adelantos, 2),
            'produccion'  => (float) $p->produccion_total > 0 ? round((float) $p->produccion_total, 2) : null,
            'observaciones' => $p->observaciones,
        ];
    }

    /** Lo del certificado laboral. Con salario es opcional (el trabajador lo pide para un banco, por ejemplo). */
    public static function certificado(Usuario $u, bool $conSalario, ?string $dirigidoA = null): array
    {
        $u->loadMissing(['rolAsignado', 'sueldo']);
        $retirado = $u->nomina_retiro !== null || ! $u->activo;
        $mensual = round($u->valorDiaEfectivo() * 30);

        return [
            'empresa'    => \App\Support\PlantillasDocumento::empresa(),
            'nombre'     => $u->nombre,
            'cedula'     => $u->cedula,
            'cargo'      => $u->rolAsignado?->nombre,
            'contrato'   => \App\Models\NominaLiquidacion::CONTRATOS[$u->nomina_tipo_contrato ?? ''] ?? null,
            'desde'      => $u->nomina_desde ? self::fechaLarga($u->nomina_desde) : null,
            'hasta'      => $retirado && $u->nomina_retiro ? self::fechaLarga($u->nomina_retiro) : null,
            'fin_contrato' => ! $retirado && $u->nomina_fin_contrato ? self::fechaLarga($u->nomina_fin_contrato) : null,
            'retirado'   => $retirado,
            'salario'    => $conSalario && $mensual > 0 ? $mensual : null,
            'salario_letras' => $conSalario && $mensual > 0 ? NumeroEnLetras::pesos($mensual) : null,
            'dirigido_a' => trim((string) $dirigidoA) ?: 'A quien interese',
            'fecha'      => self::fechaLarga(now('America/Bogota')),
        ];
    }

    private static function detalleHoras($detalle): ?string
    {
        $d = is_array($detalle) ? $detalle : [];
        $partes = [];
        foreach ($d as $h) {
            if (! is_array($h)) continue;
            $partes[] = self::num($h['horas'] ?? 0) . ' h ' . mb_strtolower((string) ($h['tipo'] ?? $h['nombre'] ?? ''));
        }
        return $partes ? implode(' · ', $partes) : null;
    }

    private static function ultimos(string $cuenta): string
    {
        $c = preg_replace('/\s+/', '', $cuenta);
        return strlen($c) > 4 ? '··' . substr($c, -4) : $c;
    }

    public static function fechaLarga($fecha): string
    {
        $f = \Carbon\Carbon::parse($fecha);
        $meses = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
        return $f->day . ' de ' . $meses[$f->month - 1] . ' de ' . $f->year;
    }

    private static function num($n): string
    {
        $n = (float) $n;
        return fmod($n, 1.0) == 0.0 ? number_format($n, 0, ',', '.') : number_format($n, 1, ',', '.');
    }

    private static function pesos($n): string
    {
        return '$' . number_format((float) $n, 0, ',', '.');
    }
}
