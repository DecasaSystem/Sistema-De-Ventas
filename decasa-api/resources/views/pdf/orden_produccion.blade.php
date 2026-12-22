<!DOCTYPE html>
{{--
    Orden de producción (auditoría ERP, Fase 2 paso 3; 2026-12-22): la hoja que va con la pieza
    en el taller. Qué se fabrica, para quién, con qué receta y materiales, los pasos y quién los
    hizo. Sin plata: la ve todo el taller. Abajo, el espacio para anotar lo que de verdad se gastó
    si se imprime antes de terminar.
--}}
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $op['referencia'] }}</title>
</head>
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 11px; color: #333; margin: 0; padding: 14px 18px;">
@php
    $fecha = fn ($f) => $f ? \Carbon\Carbon::parse($f)->format('d/m/Y') : '—';
    $num   = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, ',', '.'), '0'), ',');
    $estados = ['pendiente' => 'Sin empezar', 'en_proceso' => 'En proceso', 'completado' => 'Hecho'];
    $lineas = $op['consumo_confirmado'] ? $op['consumo'] : $op['planeado'];
@endphp

<table style="width: 100%; border-bottom: 2px solid #2563eb; padding-bottom: 6px; margin-bottom: 10px;">
    <tr>
        <td style="vertical-align: middle;">
            <h1 style="font-size: 18px; font-weight: bold; color: #2563eb; margin: 0;">Orden de producción</h1>
        </td>
        <td style="text-align: right; vertical-align: middle;">
            <h2 style="font-size: 18px; font-weight: bold; margin: 0;">{{ $op['referencia'] }}</h2>
            <p style="font-size: 10px; color: #666; margin: 2px 0 0 0;">Impresa el {{ now()->timezone('America/Bogota')->format('d/m/Y h:i a') }}</p>
        </td>
    </tr>
</table>

<table style="width: 100%; border-collapse: collapse; margin-bottom: 10px;">
    <tr>
        <td style="width: 60%; padding: 6px 10px; background-color: #f9fafb; border: 1px solid #e5e7eb; vertical-align: top;">
            <p style="font-size: 9px; color: #888; margin: 0; text-transform: uppercase;">Qué se fabrica</p>
            <p style="font-size: 14px; font-weight: bold; margin: 2px 0;">{{ $op['producto'] }} × {{ $num($op['cantidad']) }}</p>
            @if($op['detalle'])<p style="margin: 0;">{{ $op['detalle'] }}</p>@endif
            @if($op['receta'])<p style="margin: 2px 0 0 0; color: #666;">Receta: {{ $op['receta']['nombre'] }}</p>@endif
        </td>
        <td style="width: 40%; padding: 6px 10px; background-color: #f9fafb; border: 1px solid #e5e7eb; vertical-align: top;">
            <p style="font-size: 9px; color: #888; margin: 0; text-transform: uppercase;">Para</p>
            <p style="font-size: 12px; font-weight: bold; margin: 2px 0;">{{ $op['para'] }}</p>
            @if($op['cliente'])<p style="margin: 0;">Cliente: {{ $op['cliente'] }}</p>@endif
            @if($op['responsable'])<p style="margin: 0;">Responsable: {{ $op['responsable'] }}</p>@endif
            <p style="margin: 2px 0 0 0;">Empezó: {{ $fecha($op['fecha_inicio']) }} · Para el: <strong>{{ $fecha($op['fecha_compromiso']) }}</strong></p>
        </td>
    </tr>
</table>

@if(!empty($op['especificaciones']) && is_array($op['especificaciones']))
    <p style="font-weight: bold; margin: 8px 0 4px 0;">Especificaciones</p>
    <table style="width: 100%; border-collapse: collapse; margin-bottom: 8px;">
        @foreach($op['especificaciones'] as $clave => $valor)
            @if(!is_array($valor) && $valor !== null && $valor !== '')
                <tr>
                    <td style="width: 30%; padding: 3px 6px; border-bottom: 1px solid #eee; color: #666;">{{ ucfirst(str_replace('_', ' ', $clave)) }}</td>
                    <td style="padding: 3px 6px; border-bottom: 1px solid #eee;">{{ is_bool($valor) ? ($valor ? 'Sí' : 'No') : $valor }}</td>
                </tr>
            @endif
        @endforeach
    </table>
@endif

<p style="font-weight: bold; margin: 8px 0 4px 0;">Materiales {{ $op['consumo_confirmado'] ? '(lo que se gastó)' : '(según la receta)' }}</p>
@if(count($lineas))
    <table style="width: 100%; border-collapse: collapse; margin-bottom: 8px;">
        <tr style="background-color: #f3f4f6;">
            <th style="text-align: left; padding: 4px 6px; border: 1px solid #e5e7eb;">Material</th>
            <th style="text-align: right; padding: 4px 6px; border: 1px solid #e5e7eb; width: 18%;">Receta</th>
            <th style="text-align: right; padding: 4px 6px; border: 1px solid #e5e7eb; width: 22%;">Se gastó</th>
        </tr>
        @foreach($lineas as $l)
            <tr>
                <td style="padding: 4px 6px; border: 1px solid #e5e7eb;">{{ $l['descripcion'] }}</td>
                <td style="text-align: right; padding: 4px 6px; border: 1px solid #e5e7eb;">{{ $num($l['cantidad_receta'] ?? $l['cantidad']) }} {{ $l['unidad'] }}</td>
                <td style="text-align: right; padding: 4px 6px; border: 1px solid #e5e7eb;">
                    @if($op['consumo_confirmado']){{ $num($l['cantidad']) }} {{ $l['unidad'] }}@else&nbsp;@endif
                </td>
            </tr>
        @endforeach
    </table>
@else
    <p style="color: #888; margin: 0 0 8px 0;">Esta pieza no tiene receta con materiales en Costos.</p>
@endif

<p style="font-weight: bold; margin: 8px 0 4px 0;">Pasos</p>
<table style="width: 100%; border-collapse: collapse;">
    <tr style="background-color: #f3f4f6;">
        <th style="text-align: left; padding: 4px 6px; border: 1px solid #e5e7eb;">Paso</th>
        <th style="text-align: left; padding: 4px 6px; border: 1px solid #e5e7eb; width: 18%;">Estado</th>
        <th style="text-align: left; padding: 4px 6px; border: 1px solid #e5e7eb; width: 32%;">Quién</th>
        <th style="text-align: left; padding: 4px 6px; border: 1px solid #e5e7eb; width: 16%;">Terminó</th>
    </tr>
    @foreach($op['pasos'] as $s)
        <tr>
            <td style="padding: 4px 6px; border: 1px solid #e5e7eb;">{{ $s['nombre'] }}</td>
            <td style="padding: 4px 6px; border: 1px solid #e5e7eb;">{{ $estados[$s['estado']] ?? $s['estado'] }}</td>
            <td style="padding: 4px 6px; border: 1px solid #e5e7eb;">{{ $s['quien'] ?: '' }}</td>
            <td style="padding: 4px 6px; border: 1px solid #e5e7eb;">{{ $s['completado'] ? $fecha($s['completado']) : '' }}</td>
        </tr>
    @endforeach
</table>

@if($op['consumo_confirmado'])
    <p style="font-size: 10px; color: #666; margin-top: 10px;">Lo gastado lo anotó {{ $op['consumo_confirmado_por'] ?? '—' }} el {{ $fecha($op['consumo_confirmado_en']) }}.</p>
@else
    <p style="font-size: 10px; color: #666; margin-top: 10px;">Al terminar, anote en la columna "Se gastó" lo que de verdad se usó y páselo al sistema.</p>
@endif
</body>
</html>
