<!DOCTYPE html>
{{--
    Programación de producción (2026-12-22): la hoja para la pared del taller.
    Qué se fabrica ese día o esa semana, cuántos, qué día arranca y quién hace
    cada paso. Sin plata. La gente del taller casi no entra al programa: esta
    hoja es como se entera de lo que le toca.
--}}
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $prog['titulo'] }}</title>
</head>
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 11px; color: #333; margin: 0; padding: 14px 18px;">
@php
    $dia = fn ($f) => $f ? ucfirst(\Carbon\Carbon::parse($f)->locale('es')->isoFormat('ddd D MMM')) : '—';
    $etapas = [
        'programada' => 'Programada',
        'en_taller'  => 'En el taller',
        'sin_pasos'  => 'Sin pasos',
        'terminada'  => 'Terminada',
        'cancelada'  => 'Quitada',
    ];
    $porDia = collect($prog['piezas'])->reject(fn ($p) => $p['etapa'] === 'cancelada')->groupBy(fn ($p) => $p['arranca_el'] ?? '');
@endphp

<table style="width: 100%; border-bottom: 2px solid #2563eb; padding-bottom: 6px; margin-bottom: 10px;">
    <tr>
        <td style="vertical-align: middle;">
            <h1 style="font-size: 18px; font-weight: bold; color: #2563eb; margin: 0;">Programación de producción</h1>
            <p style="font-size: 13px; font-weight: bold; margin: 3px 0 0 0;">{{ $prog['titulo'] }}</p>
        </td>
        <td style="text-align: right; vertical-align: middle;">
            <p style="font-size: 12px; font-weight: bold; margin: 0;">{{ $prog['productos'] }} producto{{ $prog['productos'] === 1 ? '' : 's' }} · {{ $prog['unidades'] }} unidad{{ $prog['unidades'] === 1 ? '' : 'es' }}</p>
            <p style="font-size: 10px; color: #666; margin: 2px 0 0 0;">Impresa el {{ now()->timezone('America/Bogota')->format('d/m/Y h:i a') }}</p>
        </td>
    </tr>
</table>

@if($prog['notas'])
    <p style="margin: 0 0 10px 0; padding: 6px 10px; background-color: #f9fafb; border: 1px solid #e5e7eb;">{{ $prog['notas'] }}</p>
@endif

@foreach($porDia as $fecha => $piezas)
    <p style="font-weight: bold; font-size: 12px; margin: 10px 0 4px 0; color: #1e3a8a;">Arranca: {{ $dia($fecha) }}</p>
    <table style="width: 100%; border-collapse: collapse; margin-bottom: 6px;">
        <thead>
            <tr style="background-color: #eff6ff;">
                <th style="text-align: left; padding: 4px 6px; border: 1px solid #dbeafe; width: 32%;">Producto</th>
                <th style="text-align: center; padding: 4px 6px; border: 1px solid #dbeafe; width: 6%;">Cant.</th>
                <th style="text-align: left; padding: 4px 6px; border: 1px solid #dbeafe;">Pasos y quién los hace</th>
                <th style="text-align: left; padding: 4px 6px; border: 1px solid #dbeafe; width: 13%;">Estado</th>
            </tr>
        </thead>
        <tbody>
        @foreach($piezas as $p)
            <tr>
                <td style="padding: 4px 6px; border: 1px solid #e5e7eb; vertical-align: top;">
                    <strong>{{ $p['producto'] }}</strong>
                    <span style="color: #999;"> · OP-{{ $p['id'] }}</span>
                    @if($p['detalle'])<br><span style="color: #555;">{{ $p['detalle'] }}</span>@endif
                    @if($p['fecha_compromiso'])<br><span style="color: #555;">Para el {{ $dia($p['fecha_compromiso']) }}</span>@endif
                    @if($p['notas'])<br><span style="color: #555;">{{ $p['notas'] }}</span>@endif
                </td>
                <td style="padding: 4px 6px; border: 1px solid #e5e7eb; text-align: center; vertical-align: top; font-weight: bold;">{{ $p['cantidad'] }}</td>
                <td style="padding: 4px 6px; border: 1px solid #e5e7eb; vertical-align: top;">
                    @forelse($p['pasos'] as $i => $paso)
                        {{ $i + 1 }}. {{ $paso['nombre'] }}@if($paso['quienes']): <strong>{{ implode(', ', $paso['quienes']) }}</strong>@else: <span style="color: #999;">________________</span>@endif
                        @if($paso['estado'] === 'completado') <span style="color: #15803d;">(hecho)</span>@endif
                        <br>
                    @empty
                        <span style="color: #999;">Sin pasos todavía</span>
                    @endforelse
                </td>
                <td style="padding: 4px 6px; border: 1px solid #e5e7eb; vertical-align: top;">
                    {{ $etapas[$p['etapa']] ?? $p['etapa'] }}
                    @if($p['paso_actual'])<br><span style="color: #555;">{{ $p['paso_actual'] }}</span>@endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endforeach

@if($porDia->isEmpty())
    <p style="color: #999;">No hay nada programado.</p>
@endif

@if(!empty($prog['capacidad']))
    <p style="margin: 10px 0 2px 0; font-weight: bold; color: #b45309;">Ojo con la capacidad del taller</p>
    @foreach($prog['capacidad'] as $c)
        <p style="margin: 0; color: #b45309;">{{ $c['nombre'] }}: {{ $c['programadas'] }} piezas programadas y el taller saca unas {{ rtrim(rtrim(number_format($c['alcanza'], 1, ',', '.'), '0'), ',') }} en esos días.</p>
    @endforeach
@endif
</body>
</html>
