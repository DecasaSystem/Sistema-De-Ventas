<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Desprendible de pago — {{ $d['trabajador']['nombre'] ?? '' }}</title>
</head>
@php $pesos = fn ($n) => '$' . number_format((float) $n, 0, ',', '.'); $e = $d['empresa']; @endphp
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 11px; color: #333; margin: 0; padding: 24px;">

    <table style="width: 100%; border-bottom: 2px solid #2563eb; padding-bottom: 8px; margin-bottom: 14px;">
        <tr>
            <td>
                <h1 style="font-size: 18px; margin: 0; color: #2563eb;">{{ $e['nombre_completo'] ?? '' }}</h1>
                @if(! empty($e['nit']))<p style="font-size: 10px; color: #6b7280; margin: 2px 0 0 0;">NIT {{ $e['nit'] }}</p>@endif
            </td>
            <td style="text-align: right;">
                <h2 style="font-size: 14px; margin: 0; color: #2563eb;">DESPRENDIBLE DE PAGO</h2>
                <p style="font-size: 10px; color: #6b7280; margin: 2px 0 0 0;">N.º {{ $d['numero'] }} · Pagado el {{ $d['pagado'] ?? '—' }}</p>
            </td>
        </tr>
    </table>

    <table style="width: 100%; margin-bottom: 12px;">
        <tr>
            <td style="width: 55%; vertical-align: top;">
                <p style="margin: 2px 0;"><strong>Trabajador:</strong> {{ $d['trabajador']['nombre'] }}</p>
                <p style="margin: 2px 0;"><strong>Cédula:</strong> {{ $d['trabajador']['cedula'] ?: '—' }}</p>
                <p style="margin: 2px 0;"><strong>Cargo:</strong> {{ $d['trabajador']['cargo'] ?: '—' }}</p>
                @if($d['trabajador']['cuenta'])<p style="margin: 2px 0;"><strong>Cuenta:</strong> {{ $d['trabajador']['cuenta'] }}</p>@endif
            </td>
            <td style="width: 45%; vertical-align: top;">
                <p style="margin: 2px 0;"><strong>Periodo:</strong> {{ $d['periodo'] }}</p>
                <p style="margin: 2px 0;"><strong>Del</strong> {{ $d['desde'] }} <strong>al</strong> {{ $d['hasta'] }}</p>
                @if($d['sueldo'])<p style="margin: 2px 0;"><strong>Sueldo:</strong> {{ $d['sueldo'] }}</p>@endif
                @if($d['trabajador']['eps'] || $d['trabajador']['pension'])
                    <p style="margin: 2px 0;"><strong>EPS / Pensión:</strong> {{ $d['trabajador']['eps'] ?: '—' }} / {{ $d['trabajador']['pension'] ?: '—' }}</p>
                @endif
            </td>
        </tr>
    </table>

    <table style="width: 100%; border-collapse: collapse;">
        <tr>
            @foreach(['devengado' => 'Devengado', 'deducciones' => 'Deducciones'] as $k => $titulo)
            <td style="width: 50%; vertical-align: top; padding: {{ $k === 'devengado' ? '0 6px 0 0' : '0 0 0 6px' }};">
                <table style="width: 100%; border-collapse: collapse;">
                    <tr style="background: #f3f4f6;">
                        <th style="text-align: left; padding: 5px;">{{ $titulo }}</th>
                        <th style="text-align: right; padding: 5px;">Valor</th>
                    </tr>
                    @forelse($d[$k] as $l)
                        <tr>
                            <td style="padding: 5px; border-bottom: 1px solid #f3f4f6;">
                                {{ $l['nombre'] }}
                                @if($l['detalle'])<br><span style="color: #6b7280; font-size: 9px;">{{ $l['detalle'] }}</span>@endif
                            </td>
                            <td style="padding: 5px; border-bottom: 1px solid #f3f4f6; text-align: right;">{{ $pesos($l['monto']) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="2" style="padding: 5px; color: #9ca3af;">Nada</td></tr>
                    @endforelse
                    <tr>
                        <td style="padding: 5px; font-weight: bold;">Total {{ mb_strtolower($titulo) }}</td>
                        <td style="padding: 5px; text-align: right; font-weight: bold;">{{ $pesos($d['total_' . $k]) }}</td>
                    </tr>
                </table>
            </td>
            @endforeach
        </tr>
    </table>

    <table style="width: 100%; margin-top: 12px; border-top: 2px solid #2563eb;">
        <tr>
            <td style="padding: 6px 0; font-size: 13px; font-weight: bold;">Neto a pagar</td>
            <td style="padding: 6px 0; font-size: 13px; font-weight: bold; text-align: right;">{{ $pesos($d['neto']) }}</td>
        </tr>
        @if($d['adelantos'] > 0)
            <tr>
                <td style="padding: 2px 0; color: #6b7280;">Ya se le había adelantado</td>
                <td style="padding: 2px 0; text-align: right; color: #6b7280;">-{{ $pesos($d['adelantos']) }}</td>
            </tr>
            <tr>
                <td style="padding: 2px 0; font-weight: bold;">Entregado ese día</td>
                <td style="padding: 2px 0; text-align: right; font-weight: bold;">{{ $pesos($d['entregado']) }}</td>
            </tr>
        @endif
    </table>

    @if($d['produccion'])
        <p style="margin-top: 8px; color: #6b7280; font-size: 10px;">Producción del ciclo: {{ $pesos($d['produccion']) }}.</p>
    @endif
    @if($d['observaciones'])
        <p style="margin-top: 6px; font-size: 10px;"><strong>Observaciones:</strong> {{ $d['observaciones'] }}</p>
    @endif

    <table style="width: 100%; margin-top: 48px;">
        <tr>
            <td style="width: 45%; border-top: 1px solid #9ca3af; padding-top: 4px; font-size: 10px;">Firma del trabajador</td>
            <td style="width: 10%;"></td>
            <td style="width: 45%; border-top: 1px solid #9ca3af; padding-top: 4px; font-size: 10px;">{{ $e['nombre_completo'] ?? 'La empresa' }}</td>
        </tr>
    </table>
</body>
</html>
