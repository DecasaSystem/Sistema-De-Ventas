    @php $texto = $plantilla ?? \App\Support\PlantillasDocumento::deFabrica('orden_entrega')['contenido']; @endphp
    {{-- La redacción (título, condiciones, rótulos de la firma, pie) se edita en
         Gestión → Documentos. Los datos del cliente, los productos y la plata
         salen de la orden y no se tocan desde allá. --}}

    <table style="width: 100%; border-collapse: collapse; margin-bottom: 10px;">
        <tr>
            <td style="width: 40%; vertical-align: middle;">
                @if(!empty($logoBase64))
                    <img src="{{ $logoBase64 }}" style="height: 48px; max-width: 180px; object-fit: contain;" alt="{{ \App\Support\PlantillasDocumento::empresa()['nombre'] }}">
                @endif
                @if($renglon = \App\Support\PlantillasDocumento::renglonEmpresa())
                    <p style="font-size: 9px; color: #555; margin: 2px 0 0 0;">{{ $renglon }}</p>
                @endif
            </td>
            <td style="text-align: right; vertical-align: middle;">
                <h2 style="font-size: 18px; font-weight: bold; margin: 0; letter-spacing: 1px;">{{ $texto['titulo'] }}</h2>
                <p style="font-size: 11px; color: #555; margin: 3px 0 0 0;">
                    Orden {{ $orden->referencia }}
                    @if($parcial) · <strong>entrega parcial</strong> @endif
                </p>
            </td>
        </tr>
    </table>

    {{-- Datos del cliente: la misma cabecera de la hoja a mano --}}
    <table style="width: 100%; border-collapse: collapse; border: 1px solid #111; margin-bottom: 12px; font-size: 11.5px;">
        @php
            $filas = [
                ['FECHA',     $fechaHoja ?? now('America/Bogota')->locale('es')->isoFormat('D [de] MMMM [de] YYYY')],
                ['NOMBRE',    $orden->cliente->nombre ?? '—'],
                ['CÉDULA',    $orden->cliente->cedula ?? '—'],
                ['DIRECCIÓN', $orden->direccion_envio ?: ($orden->cliente->direccion ?? '—')],
                ['TELÉFONO',  $orden->cliente->telefono ?? '—'],
                ['CIUDAD',    trim(($orden->ciudad_envio ?: '') . ($orden->departamento_envio ? ', ' . $orden->departamento_envio : '')) ?: '—'],
                ['ASESOR',    $orden->vendedor->nombre ?? '—'],
            ];
        @endphp
        @foreach($filas as [$k, $v])
            <tr>
                <td style="width: 90px; padding: 4px 8px; border-bottom: 1px solid #ccc; font-weight: bold; text-transform: uppercase; color: #333;">{{ $k }}:</td>
                <td style="padding: 4px 8px; border-bottom: 1px solid #ccc;">{{ $v }}</td>
            </tr>
        @endforeach
    </table>

    {{-- Nada estaba listo: la lista es lo que falta, y el papel lo advierte
         para que no se cargue un mueble que sigue en el taller. --}}
    @if(!empty($sinNadaListo))
        <p style="font-size: 11px; font-weight: bold; color: #b91c1c; border: 1px solid #b91c1c; padding: 5px 8px; margin: 0 0 8px 0;">
            OJO: ninguno de estos productos está listo para entregar todavía.
        </p>
    @endif

    {{-- Lo que va --}}
    <table style="width: 100%; border-collapse: collapse; border: 1px solid #111; font-size: 11.5px;">
        <thead>
            <tr style="background: #111; color: #fff;">
                <th style="padding: 6px 8px; text-align: left;">PRODUCTO</th>
                <th style="padding: 6px 8px; text-align: center; width: 60px;">CANT.</th>
                <th style="padding: 6px 8px; text-align: right; width: 110px;">VALOR</th>
            </tr>
        </thead>
        <tbody>
            @foreach($lineas as $l)
                <tr>
                    <td style="padding: 6px 8px; border-bottom: 1px dotted #999;">
                        {{ mb_strtoupper($l['nombre']) }}
                        @if($l['variante'])
                            <br><span style="font-weight: bold; color: #b91c1c;">{{ $l['variante'] }}</span>
                        @endif
                    </td>
                    <td style="padding: 6px 8px; border-bottom: 1px dotted #999; text-align: center;">{{ $l['cantidad'] }}</td>
                    <td style="padding: 6px 8px; border-bottom: 1px dotted #999; text-align: right;">$ {{ number_format($l['valor'], 0, ',', '.') }}</td>
                </tr>
            @endforeach
            {{-- Renglones en blanco, como en la hoja de siempre: para anotar a mano --}}
            @for($i = count($lineas); $i < (int) $texto['renglones_blanco']; $i++)
                <tr>
                    <td style="padding: 9px 8px; border-bottom: 1px dotted #999;">&nbsp;</td>
                    <td style="border-bottom: 1px dotted #999;"></td>
                    <td style="border-bottom: 1px dotted #999;"></td>
                </tr>
            @endfor
        </tbody>
        <tfoot>
            {{-- En una parcial se separa lo que va hoy del total del pedido:
                 si no, quien recibe suma los renglones y no le cuadra. --}}
            @if($parcial)
                <tr>
                    <td colspan="2" style="padding: 6px 8px; text-align: right; font-weight: bold; border-top: 1px solid #111;">VALOR DE ESTA ENTREGA</td>
                    <td style="padding: 6px 8px; text-align: right; font-weight: bold; border-top: 1px solid #111;">$ {{ number_format($valorEntrega, 0, ',', '.') }}</td>
                </tr>
            @endif
            {{-- Lo que explica por qué los renglones no suman el total: el
                 descuento de la orden y el flete (que va entero, sin descuento). --}}
            @php
                $descuentoPedido = (float) ($descuentoPedido ?? 0);
                $flete = (float) ($flete ?? 0);
                $borde = 'border-top: 1px solid #111;';
            @endphp
            @if($descuentoPedido > 0)
                <tr>
                    <td colspan="2" style="padding: 6px 8px; text-align: right; font-weight: bold; {{ $parcial ? '' : $borde }}">DESCUENTO DEL PEDIDO</td>
                    <td style="padding: 6px 8px; text-align: right; {{ $parcial ? '' : $borde }}">- $ {{ number_format($descuentoPedido, 0, ',', '.') }}</td>
                </tr>
            @endif
            @if($flete > 0)
                <tr>
                    <td colspan="2" style="padding: 6px 8px; text-align: right; font-weight: bold; {{ ($parcial || $descuentoPedido > 0) ? '' : $borde }}">FLETE</td>
                    <td style="padding: 6px 8px; text-align: right; {{ ($parcial || $descuentoPedido > 0) ? '' : $borde }}">$ {{ number_format($flete, 0, ',', '.') }}</td>
                </tr>
            @endif
            @php $bordeTotal = ($parcial || $descuentoPedido > 0 || $flete > 0) ? '' : $borde; @endphp
            <tr>
                <td colspan="2" style="padding: 6px 8px; text-align: right; font-weight: bold; {{ $bordeTotal }}">TOTAL PEDIDO</td>
                <td style="padding: 6px 8px; text-align: right; font-weight: bold; {{ $bordeTotal }}">$ {{ number_format($totalPedido, 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td colspan="2" style="padding: 6px 8px; text-align: right; font-weight: bold;">ABONOS</td>
                <td style="padding: 6px 8px; text-align: right;">$ {{ number_format($abonos, 0, ',', '.') }}</td>
            </tr>
            <tr style="background: #f3f4f6;">
                <td colspan="2" style="padding: 7px 8px; text-align: right; font-weight: bold; font-size: 12.5px;">
                    {{ $parcial ? 'SALDO DE LA ORDEN (se cobra en la última entrega)' : $texto['etiqueta_saldo'] }}
                </td>
                <td style="padding: 7px 8px; text-align: right; font-weight: bold; font-size: 12.5px;">$ {{ number_format($saldo, 0, ',', '.') }}</td>
            </tr>
        </tfoot>
    </table>

    {{-- Lo que NO va hoy. En una parcial es lo primero que pregunta quien
         recibe: "¿y el comedor?". Que el papel lo responda. --}}
    @if($pendientes->isNotEmpty())
        <table style="width: 100%; border-collapse: collapse; border: 1px dashed #b45309; margin-top: 10px; font-size: 10.5px; background: #fffbeb;">
            <tr>
                <td style="padding: 6px 8px; font-weight: bold; color: #92400e; text-transform: uppercase;">
                    Queda pendiente para otra entrega
                </td>
            </tr>
            @foreach($pendientes as $p)
                <tr>
                    <td style="padding: 3px 8px 3px 16px; color: #78350f;">
                        {{ mb_strtoupper($p['nombre']) }}
                        @if(!empty($p['variante'])) <span style="color: #b91c1c;">{{ $p['variante'] }}</span> @endif
                        ×{{ $p['cantidad'] }}
                        <span style="color: #a16207;">— {{ $p['motivo'] }}</span>
                    </td>
                </tr>
            @endforeach
        </table>
    @endif

    @if($yaEntregado->isNotEmpty())
        <p style="font-size: 10px; color: #555; margin: 8px 0 0 0;">
            Ya entregado antes (no va en esta hoja):
            {{ $yaEntregado->map(fn ($e) => $e['nombre'] . ' ×' . $e['cantidad'])->implode(', ') }}.
        </p>
    @endif

    @if($orden->notas)
        <p style="font-size: 10.5px; margin: 10px 0 0 0;"><strong>Notas:</strong> {{ $orden->notas }}</p>
    @endif

    @if(!empty($texto['condiciones']))
        <div style="margin-top: 12px; font-size: 9.5px; color: #333; line-height: 1.4; text-align: justify;">
            @foreach($texto['condiciones'] as $c)
                <p style="margin: 0 0 3px 0;">{{ $c }}</p>
            @endforeach
        </div>
    @endif

    {{-- Firma --}}
    <table style="width: 100%; margin-top: 38px;">
        <tr>
            <td style="width: 55%; vertical-align: bottom;">
                <div style="border-top: 1px solid #111; padding-top: 4px; margin-right: 30px;">
                    <p style="font-size: 11px; font-weight: bold; margin: 0;">{{ $texto['firma_recibe'] }}</p>
                    @if($texto['firma_recibe_ayuda'] !== '')<p style="font-size: 10px; color: #555; margin: 2px 0 0 0;">{{ $texto['firma_recibe_ayuda'] }}</p>@endif
                </div>
            </td>
            <td style="width: 45%; vertical-align: bottom;">
                <div style="border-top: 1px solid #111; padding-top: 4px;">
                    <p style="font-size: 11px; font-weight: bold; margin: 0;">{{ $texto['firma_entrega'] }}</p>
                    <p style="font-size: 10px; color: #555; margin: 2px 0 0 0;">{{ $entregador ?? 'Conductor / asesor' }}</p>
                </div>
            </td>
        </tr>
    </table>

    <p style="text-align: center; font-size: 9px; color: #888; margin-top: 22px;">
        {{ $texto['pie'] !== '' ? $texto['pie'] . ' — ' : '' }}{{ $orden->tienda->nombre ?? '' }} · Generado el {{ $generado ?? now('America/Bogota')->format('d/m/Y H:i') }}
    </p>
