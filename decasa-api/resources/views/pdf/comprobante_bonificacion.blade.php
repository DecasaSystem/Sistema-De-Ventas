{{-- El mismo HTML es la vista previa en la app (iframe), lo que se imprime y el PDF. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Comprobante de pago de bonificaciones — {{ $d['recibe']['nombre'] }}</title>
    <style>
        @page { size: letter; margin: 14mm; }
        body { font-family: Helvetica, Arial, sans-serif; font-size: 11px; color: #333; margin: 0; background: #fff; }
        table { width: 100%; border-collapse: collapse; }
        p { margin: 2px 0; }
        .azul { color: #1d4ed8; }
        .gris { color: #6b7280; font-size: 9.5px; }
        .der { text-align: right; }
        .lista th { background: #f3f4f6; text-align: left; padding: 6px 5px; font-size: 10px; }
        .lista td { padding: 6px 5px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        .lista .der { text-align: right; white-space: nowrap; }
        .lista tr { page-break-inside: avoid; }
        .total td { font-weight: bold; border-bottom: none; border-top: 1.5px solid #9ca3af; }
        .titulo { font-size: 11px; font-weight: bold; margin: 14px 0 4px 0; }
        .caja { border: 1.5px solid #1d4ed8; padding: 10px 12px; margin-top: 14px; page-break-inside: avoid; }
        .casilla { display: inline-block; width: 10px; height: 10px; border: 1px solid #6b7280; }
        .firmas { margin-top: 62px; page-break-inside: avoid; }
        .firmas .f { width: 45%; border-top: 1px solid #333; padding-top: 5px; vertical-align: top; }
        {{-- DomPDF se toma por pantalla: sin esto el PDF salía con el margen doble. --}}
        @unless($enPdf ?? false)
        @media screen { body { padding: 14mm; } }
        @endunless
        @media print { body { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
    </style>
</head>
@php $pesos = fn ($n) => ($n < 0 ? '-' : '') . '$' . number_format(abs((float) $n), 0, ',', '.'); $e = $d['empresa']; @endphp
<body>
    <table style="border-bottom: 2px solid #1d4ed8; margin-bottom: 12px;">
        <tr>
            <td style="padding-bottom: 8px; vertical-align: top;">
                <div class="azul" style="font-size: 18px; font-weight: bold;">{{ $e['nombre_completo'] ?? '' }}</div>
                @if(! empty($e['nit']))<p class="gris">NIT {{ $e['nit'] }}</p>@endif
                @if(! empty($e['direccion']))<p class="gris">{{ $e['direccion'] }}</p>@endif
            </td>
            <td class="der" style="padding-bottom: 8px; vertical-align: top;">
                <div class="azul" style="font-size: 13px; font-weight: bold;">COMPROBANTE DE PAGO<br>DE BONIFICACIONES</div>
                <p class="gris">Ref. {{ $d['referencia'] }}</p>
                <p style="font-size: 10.5px;">{{ $d['fecha'] }}</p>
            </td>
        </tr>
    </table>

    <table>
        <tr>
            <td style="width: 50%; vertical-align: top;">
                <p class="gris">Se le paga a</p>
                <p style="font-size: 13px; font-weight: bold;">{{ $d['recibe']['nombre'] }}</p>
                @if($d['recibe']['cedula'])<p>C.C. {{ $d['recibe']['cedula'] }}</p>@endif
            </td>
            <td style="width: 50%; vertical-align: top;">
                <p class="gris">Por concepto de</p>
                <p style="font-weight: bold;">Bonificaciones de {{ $d['meses'] }}</p>
            </td>
        </tr>
    </table>

    <p class="titulo">{{ $d['cuantos_meses'] === 1 ? 'El mes que se paga' : 'Los ' . $d['cuantos_meses'] . ' meses que se pagan' }}</p>
    <table class="lista">
        <thead>
            <tr>
                <th>Mes</th><th>Tienda</th><th>Se debía pagar el</th>
                <th class="der">Bonificación</th><th class="der">Anticipos y abonos</th><th class="der">A entregar</th>
            </tr>
        </thead>
        <tbody>
            @foreach($d['renglones'] as $r)
                <tr>
                    <td><strong>{{ ucfirst($r['mes_texto']) }}</strong>
                        @foreach($r['incluye'] as $i)<br><span class="gris">Incluye {{ $i }}</span>@endforeach
                    </td>
                    <td>{{ $r['tienda'] }}</td>
                    <td>{{ $r['se_debia'] }}@if($r['atrasada'])<br><span class="gris">Atrasada</span>@endif</td>
                    <td class="der">{{ $pesos($r['monto']) }}</td>
                    <td class="der">{{ $r['descuento'] > 0 ? '-' . $pesos($r['descuento']) : '$0' }}</td>
                    <td class="der"><strong>{{ $pesos($r['neto']) }}</strong></td>
                </tr>
            @endforeach
            <tr class="total">
                <td colspan="3">Total</td>
                <td class="der">{{ $pesos($d['monto']) }}</td>
                <td class="der">{{ $d['descuento'] > 0 ? '-' . $pesos($d['descuento']) : '$0' }}</td>
                <td class="der">{{ $pesos($d['neto']) }}</td>
            </tr>
        </tbody>
    </table>

    @if($d['anticipos'])
        <p class="titulo">Lo que ya había recibido y se descuenta</p>
        <table class="lista">
            @foreach($d['anticipos'] as $a)
                <tr><td>{{ $a['texto'] }}</td><td class="der">{{ $pesos($a['monto']) }}</td></tr>
            @endforeach
        </table>
    @endif
    @if($d['sigue_debiendo'] > 0)
        <p style="margin-top: 6px;">Después de este pago sigue debiendo {{ $pesos($d['sigue_debiendo']) }} de anticipos, que se descuentan en el siguiente.</p>
    @endif

    <div class="caja">
        <table>
            @if($d['se_debia'] !== null && $d['quedan'])
                <tr><td style="padding-bottom: 4px;">Se le debía en total</td><td class="der" style="padding-bottom: 4px;">{{ $pesos($d['se_debia']) }}</td></tr>
            @endif
            <tr>
                <td class="azul" style="font-size: 14px; font-weight: bold;">Total {{ $d['pagado'] ? 'pagado' : 'a pagar' }}</td>
                <td class="azul der" style="font-size: 17px; font-weight: bold;">{{ $pesos($d['neto']) }}</td>
            </tr>
            <tr><td colspan="2" class="gris" style="padding-top: 3px;">Son: {{ $d['en_letras'] }}</td></tr>
            @foreach($d['quedan'] as $q)
                <tr><td style="padding-top: 5px;">Queda pendiente: {{ $q['texto'] }}</td><td class="der" style="padding-top: 5px;">{{ $pesos($q['monto']) }}</td></tr>
            @endforeach
        </table>
    </div>

    <p style="margin-top: 14px;">
        <strong>Forma de pago:</strong>&nbsp;&nbsp;
        <span class="casilla"></span> Efectivo &nbsp;&nbsp;&nbsp;
        <span class="casilla"></span> Transferencia &nbsp;&nbsp;&nbsp;
        <span class="casilla"></span> Otro: ______________________
    </p>

    <table class="firmas">
        <tr>
            <td class="f">
                <strong>Firma de quien paga</strong>
                <p>{{ collect($d['paga'])->pluck('nombre')->filter()->join(', ', ' y ') ?: ' ' }}</p>
                <p>C.C. {{ count($d['paga']) === 1 && $d['paga'][0]['cedula'] ? $d['paga'][0]['cedula'] : '______________________' }}</p>
            </td>
            <td style="width: 10%;"></td>
            <td class="f">
                <strong>Firma de quien recibe</strong>
                <p>{{ $d['recibe']['nombre'] }}</p>
                <p>C.C. {{ $d['recibe']['cedula'] ?: '______________________' }}</p>
            </td>
        </tr>
    </table>

    <p class="gris" style="margin-top: 18px;">
        {{ $d['pagado'] ? 'Pago registrado en el sistema.' : 'Hecho antes de registrar el pago en el sistema.' }}
    </p>

    {{-- En hoja aparte: en medio empujaba las firmas a otra hoja, lejos del total que firman. --}}
    @if($conOrdenes)
        <div style="page-break-before: always;"></div>
        <p class="azul" style="font-size: 13px; font-weight: bold;">Detalle de las órdenes</p>
        <p class="gris">{{ $d['recibe']['nombre'] }} · Ref. {{ $d['referencia'] }}</p>
        @foreach($d['renglones'] as $r)
            <p class="titulo">Órdenes de {{ $r['mes_texto'] }} · {{ $r['tienda'] }}</p>
            <table class="lista">
                <thead><tr><th>Orden</th><th>Cliente o concepto</th><th class="der">Valor que cuenta</th><th class="der">Bonificación</th></tr></thead>
                <tbody>
                    @foreach($r['ordenes'] as $o)
                        <tr>
                            <td>{{ $o['orden'] }}</td><td>{{ $o['detalle'] }}</td>
                            <td class="der">{{ $o['valor'] === null ? '' : $pesos($o['valor']) }}</td>
                            <td class="der">{{ $pesos($o['monto']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endforeach
    @endif
</body>
</html>
