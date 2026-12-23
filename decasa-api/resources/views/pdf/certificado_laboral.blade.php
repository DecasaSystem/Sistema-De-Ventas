<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Certificado laboral — {{ $c['nombre'] }}</title>
</head>
@php $e = $c['empresa']; @endphp
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 12px; color: #222; margin: 0; padding: 48px 56px; line-height: 1.6;">
    <div style="text-align: center; border-bottom: 2px solid #2563eb; padding-bottom: 10px; margin-bottom: 28px;">
        <h1 style="font-size: 18px; margin: 0; color: #2563eb;">{{ $e['nombre_completo'] ?? '' }}</h1>
        <p style="font-size: 11px; color: #6b7280; margin: 2px 0 0 0;">{{ \App\Support\PlantillasDocumento::renglonEmpresa() }}</p>
    </div>

    <p style="margin: 0 0 24px 0;">{{ ! empty($e['ciudad']) ? $e['ciudad'] . ', ' : '' }}{{ $c['fecha'] }}</p>
    <p style="margin: 0 0 24px 0; font-weight: bold;">{{ $c['dirigido_a'] }}</p>

    <h2 style="text-align: center; font-size: 15px; letter-spacing: 2px; margin: 0 0 24px 0;">CERTIFICA</h2>

    <p style="text-align: justify;">
        Que <strong>{{ mb_strtoupper($c['nombre']) }}</strong>@if($c['cedula']), identificado(a) con cédula de ciudadanía
        n.º <strong>{{ $c['cedula'] }}</strong>@endif,
        {{ $c['retirado'] ? 'laboró' : 'labora' }} en esta empresa
        @if($c['desde']) desde el {{ $c['desde'] }}@endif
        @if($c['hasta']) hasta el {{ $c['hasta'] }}@endif
        @if($c['contrato']), con contrato {{ mb_strtolower($c['contrato']) }}@endif
        @if($c['fin_contrato']) vigente hasta el {{ $c['fin_contrato'] }}@endif
        @if($c['cargo']), desempeñando el cargo de <strong>{{ $c['cargo'] }}</strong>@endif.
    </p>

    @if($c['salario'])
        <p style="text-align: justify;">
            {{ $c['retirado'] ? 'Su último salario mensual fue de' : 'Devenga un salario mensual de' }}
            <strong>${{ number_format($c['salario'], 0, ',', '.') }}</strong> ({{ $c['salario_letras'] }}).
        </p>
    @endif

    <p style="text-align: justify;">Se expide a solicitud del interesado.</p>

    <div style="margin-top: 80px; width: 260px; border-top: 1px solid #555; padding-top: 4px;">
        <p style="margin: 0; font-weight: bold;">{{ $e['nombre_completo'] ?? '' }}</p>
        @if(! empty($e['nit']))<p style="margin: 0; font-size: 11px;">NIT {{ $e['nit'] }}</p>@endif
    </div>
</body>
</html>
