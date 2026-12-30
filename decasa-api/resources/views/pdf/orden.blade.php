<!DOCTYPE html>
{{--
    Orden en PDF — pensada para imprimirse en UNA hoja carta.

    Los bocetos y fotos no van aquí: cada uno se llevaba media página y la orden
    salía en dos hojas. Se consultan en el detalle de la orden, en el sistema.
    Si algo se agrega a esta plantilla, comprobar que siga cabiendo en una hoja.
--}}
<html>
<head>
    <meta charset="utf-8">
    <title>Orden {{ $orden->referencia }}</title>
</head>
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 11px; color: #333; margin: 0; padding: 14px 18px;">

    <!-- Header -->
    <table style="width: 100%; border-bottom: 2px solid #2563eb; padding-bottom: 6px; margin-bottom: 10px;">
        <tr>
            <td style="vertical-align: middle;">
                {{-- Nombre y datos: Gestión → Documentos → Datos de la empresa --}}
                @php
                    $empresa        = \App\Support\PlantillasDocumento::empresa();
                    $renglonEmpresa = \App\Support\PlantillasDocumento::renglonEmpresa();
                @endphp
                @if(!empty($logoBase64))
                    <img src="{{ $logoBase64 }}" style="height: 38px; max-width: 150px; object-fit: contain;" alt="{{ $empresa['nombre'] }}">
                @else
                    <h1 style="font-size: 20px; font-weight: bold; color: #2563eb; margin: 0;">{{ mb_strtoupper($empresa['nombre']) }}</h1>
                @endif
                @if($renglonEmpresa)<p style="font-size: 8px; color: #6b7280; margin: 1px 0 0 0;">{{ $renglonEmpresa }}</p>@endif
            </td>
            <td style="text-align: right; vertical-align: middle;">
                <h2 style="font-size: 16px; font-weight: bold; margin: 0;">Orden {{ $orden->referencia }}</h2>
                @if($orden->es_descuento_especial)
                    <p style="font-size: 9px; color: #92400e; margin: 1px 0 0 0; font-weight: bold;">Descuento especial</p>
                @endif
                @php
                    $estadoLabel = [
                        'pendiente_anticipo' => 'En Espera',
                        'en_produccion'      => 'En Producción',
                        'listo_entrega'      => 'Listo Entrega',
                        'entregado'          => 'Entregado',
                        'cancelado'          => 'Cancelado',
                    ];
                    $estadoColor = [
                        'pendiente_anticipo' => '#f59e0b',
                        'en_produccion'      => '#3b82f6',
                        'listo_entrega'      => '#8b5cf6',
                        'entregado'          => '#10b981',
                        'cancelado'          => '#ef4444',
                    ];
                @endphp
                <span style="display: inline-block; padding: 2px 10px; border-radius: 10px; font-size: 10px; font-weight: bold; color: white; background-color: {{ $estadoColor[$orden->estado] ?? '#666' }}; margin-top: 3px;">
                    {{ $estadoLabel[$orden->estado] ?? $orden->estado }}
                </span>
            </td>
        </tr>
    </table>

    {{-- Fecha de entrega, arriba y grande: es lo primero que se busca en la
         hoja impresa, y antes había que ir leyendo la columna Entrega ítem
         por ítem para deducirla. --}}
    @php
        $fechaEntrega = $orden->fechaEntregaEstimada();
        $itemsVivos   = $orden->items->filter->estaVivo();
        $variasFechas = $itemsVivos->pluck('fecha_entrega_prom')->filter()
            ->map(fn ($f) => \Carbon\Carbon::parse($f)->toDateString())->unique()->count() > 1;
    @endphp
    {{-- La fecha que el vendedor le prometió al cliente NO va acá a propósito:
         esta hoja se la lleva el cliente, y si la entrega termina siendo
         posterior a lo prometido, tener las dos fechas juntas es un reclamo
         servido. Se sigue viendo en el detalle de la orden, que es interno. --}}
    <table style="width: 100%; margin-bottom: 10px; border-collapse: collapse; background-color: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px;">
        <tr>
            <td style="padding: 6px 10px; vertical-align: middle;">
                <span style="font-size: 9px; font-weight: bold; color: #1d4ed8; text-transform: uppercase;">Fecha de entrega</span>
                <span style="font-size: 14px; font-weight: bold; color: #1e3a8a; margin-left: 8px;">{{ $fechaEntrega ? $fechaEntrega->format('d/m/Y') : ($orden->estado === 'entregado' ? 'Entregada' : 'Por definir') }}</span>
                @if($fechaEntrega && $variasFechas)
                    <span style="font-size: 9px; color: #3b82f6;">(la última de los ítems)</span>
                @endif
            </td>
        </tr>
    </table>

    <!-- Info General -->
    <table style="width: 100%; margin-bottom: 10px; border-collapse: collapse;">
        <tr>
            <td style="width: 50%; vertical-align: top; padding-right: 8px;">
                <div style="background-color: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px;">
                    <p style="font-size: 9px; font-weight: bold; color: #6b7280; text-transform: uppercase; margin: 0 0 5px 0;">Información General</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Cliente:</strong> {{ $orden->cliente->nombre ?? 'N/A' }}</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Cédula / NIT:</strong> {{ $orden->cliente->cedula ?? 'N/A' }}</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Teléfono:</strong> {{ $orden->cliente->telefono ?? 'N/A' }}</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Tienda:</strong> {{ $orden->tienda->nombre ?? 'N/A' }}</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Vendedor:</strong> {{ $orden->vendedor->nombre ?? 'N/A' }}</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Canal:</strong> {{ ucfirst($orden->canal) }}</p>
                    <p style="margin: 2px 0; font-size: 10px;"><strong>Fecha compra:</strong> {{ \Carbon\Carbon::parse($orden->created_at)->format('d/m/Y H:i') }}</p>
                    @if($orden->departamento_envio || $orden->ciudad_envio || $orden->direccion_envio)
                        <p style="margin: 5px 0 2px 0; font-size: 9px; font-weight: bold; color: #6b7280; text-transform: uppercase;">Envío</p>
                        @if($orden->ciudad_envio || $orden->departamento_envio)
                            <p style="margin: 2px 0; font-size: 10px;"><strong>Ciudad:</strong>
                                {{ $orden->ciudad_envio }}{{ $orden->departamento_envio ? ', ' . $orden->departamento_envio : '' }}
                            </p>
                        @endif
                        @if($orden->direccion_envio)
                            <p style="margin: 2px 0; font-size: 10px;"><strong>Dirección:</strong> {{ $orden->direccion_envio }}</p>
                        @endif
                    @endif
                    @if($orden->notas)
                        <p style="margin: 2px 0; font-size: 10px;"><strong>Notas:</strong> {{ $orden->notas }}</p>
                    @endif
                </div>
            </td>
            <td style="width: 50%; vertical-align: top; padding-left: 8px;">
                <div style="background-color: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px;">
                    <p style="font-size: 9px; font-weight: bold; color: #6b7280; text-transform: uppercase; margin: 0 0 5px 0;">Resumen Financiero</p>
                    <table style="width: 100%; font-size: 10px;">
                        <tr>
                            <td style="padding: 2px 0;"><strong>Total:</strong></td>
                            <td style="text-align: right; font-weight: bold;">$ {{ number_format($orden->valor_total, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 2px 0;"><strong>Pagado:</strong></td>
                            <td style="text-align: right; color: #16a34a; font-weight: bold;">$ {{ number_format($orden->total_pagado, 0, ',', '.') }}</td>
                        </tr>
                        <tr>
                            <td style="padding: 2px 0;"><strong>Saldo:</strong></td>
                            <td style="text-align: right; color: #dc2626; font-weight: bold;">$ {{ number_format($orden->saldo_pendiente, 0, ',', '.') }}</td>
                        </tr>
                    </table>
                    <div style="margin-top: 5px;">
                        <div style="width: 100%; background-color: #e5e7eb; border-radius: 8px; height: 9px; overflow: hidden;">
                            <div style="width: {{ $orden->porcentaje_pagado }}%; background-color: {{ $orden->porcentaje_pagado >= 100 ? '#10b981' : '#2563eb' }}; height: 100%; border-radius: 8px;"></div>
                        </div>
                        <p style="text-align: right; font-size: 9px; color: #6b7280; margin: 2px 0 0 0;">{{ $orden->porcentaje_pagado }}% pagado</p>
                    </div>
                </div>
            </td>
        </tr>
    </table>

    <!-- Ítems -->
    <div style="margin-bottom: 10px;">
        <p style="font-size: 9px; font-weight: bold; color: #6b7280; text-transform: uppercase; margin: 0 0 4px 0;">Ítems ({{ $itemsVivos->count() }})</p>
        <table style="width: 100%; border-collapse: collapse; font-size: 10px;">
            <thead>
                <tr style="background-color: #2563eb; color: white;">
                    <th style="padding: 5px; text-align: center; width: 24px;">#</th>
                    <th style="padding: 5px; text-align: left;">Producto</th>
                    <th style="padding: 5px; text-align: center;">Cant.</th>
                    <th style="padding: 5px; text-align: right;">P. Unit.</th>
                    <th style="padding: 5px; text-align: right;">Subtotal</th>
                    <th style="padding: 5px; text-align: center;">Entrega</th>
                </tr>
            </thead>
            <tbody>
                {{-- Lo devuelto para cambio no va: esta hoja es el comprobante
                     de lo que el cliente recibe, no el historial de la orden. --}}
                @foreach($itemsVivos as $idx => $item)
                    <tr style="border-bottom: 1px solid #e5e7eb; {{ $loop->even ? 'background-color:#f9fafb;' : '' }}">
                        <td style="padding: 4px 5px; text-align: center; color: #6b7280; font-size: 9px;">{{ $idx + 1 }}</td>
                        <td style="padding: 4px 5px;">
                            {{ $item->producto->nombre ?? $item->nombre_custom ?? 'Producto personalizado' }}
                            {{-- La variante va en rojo y pegada al nombre: el nombre solo
                                 no basta para despachar, hay varias telas del mismo mueble
                                 y sin esto se manda el que no es. --}}
                            @if($item->variante_texto)
                                <br><span style="font-size: 9px; font-weight: bold; color: #dc2626;">{{ $item->variante_texto }}</span>
                            @endif
                            @php
                                $tipoBadge = match($item->tipo_item) {
                                    'personalizado'   => ['Personalizado',   '#ede9fe', '#7c3aed'],
                                    'restauracion'    => ['Restauración',    '#e0e7ff', '#4338ca'],
                                    'diseno_especial' => ['Diseño especial', '#e0e7ff', '#4f46e5'],
                                    'fabricar'        => ['Para fabricar',    '#fef3c7', '#d97706'],
                                    'retapizar'       => ['Cambio de tela',   '#ffedd5', '#c2410c'],
                                    default           => null,
                                };
                            @endphp
                            @if($tipoBadge)
                                <span style="display: inline-block; padding: 0 5px; background-color: {{ $tipoBadge[1] }}; color: {{ $tipoBadge[2] }}; font-size: 8px; border-radius: 6px; margin-left: 3px;">{{ $tipoBadge[0] }}</span>
                            @endif
                            @php
                                $specs = $item->specs_personalizacion ?? [];
                                $marca = $specs['variante_marca'] ?? null;
                                $color = $specs['variante_color'] ?? null;
                            @endphp
                            @if($marca || $color)
                                <br><span style="font-size: 8px; color: #7c3aed;">{{ implode(' · ', array_filter([$marca, $color])) }}</span>
                            @endif
                            @if(!empty($specs['descripcion']))
                                <br><span style="font-size: 8px; color: #6b7280;">{{ $specs['descripcion'] }}</span>
                            @endif
                            @php
                                $origenInventario = (!$item->es_personalizado || $item->usa_stock_tienda)
                                    ? ($item->tiendaOrigen->nombre ?? $orden->tienda->nombre ?? null)
                                    : null;
                            @endphp
                            @if($origenInventario)
                                <br><span style="font-size: 8px; color: #059669;">Inventario {{ $origenInventario }}</span>
                            @endif
                            {{-- Con promoción de la tienda: el precio ya la trae. --}}
                            @if($item->relationLoaded('promocion') && $item->promocion)
                                <br><span style="font-size: 8px; color: #e11d48;">Promoción: {{ $item->promocion->nombre ?: 'de la tienda' }}</span>
                            @endif
                        </td>
                        <td style="padding: 4px 5px; text-align: center;">{{ $item->cantidad }}</td>
                        @php
                            // El descuento propio del producto: el precio ya va
                            // rebajado; se muestra el de antes y cuánto se rebajó.
                            $descUnit  = $item->es_regalo ? 0 : (float) ($item->descuento_unitario ?? 0);
                            $precioAntes = (float) $item->precio_unitario + $descUnit;
                            $descPct   = $descUnit > 0
                                ? ((float) ($item->descuento_pct ?? 0) ?: ($precioAntes > 0 ? $descUnit / $precioAntes * 100 : 0))
                                : 0;
                            $descPctTexto = rtrim(rtrim(number_format(round($descPct, 1), 1, ',', '.'), '0'), ',');
                        @endphp
                        <td style="padding: 4px 5px; text-align: right;">
                            @if($descUnit > 0)
                                <span style="font-size: 8px; color: #9ca3af; text-decoration: line-through;">$ {{ number_format($precioAntes, 0, ',', '.') }}</span><br>
                            @endif
                            $ {{ number_format($item->precio_unitario, 0, ',', '.') }}
                        </td>
                        <td style="padding: 4px 5px; text-align: right; font-weight: bold;">
                            $ {{ number_format($item->cantidad * $item->precio_unitario, 0, ',', '.') }}
                            @if($descUnit > 0)
                                <br><span style="font-size: 8px; font-weight: normal; color: #059669;">Desc. - $ {{ number_format($descUnit * $item->cantidad, 0, ',', '.') }} ({{ $descPctTexto }}%)</span>
                            @endif
                        </td>
                        <td style="padding: 4px 5px; text-align: center; font-size: 9px; color: {{ $item->fecha_entrega_prom ? '#374151' : '#9ca3af' }};">
                            {{ $item->fecha_entrega_prom ? \Carbon\Carbon::parse($item->fecha_entrega_prom)->format('d/m/Y') : '—' }}
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                @php
                    // El monto es la fuente de verdad; el % se deriva solo para
                    // que el cliente vea a cuánto equivale la rebaja.
                    $subtotalBruto = $orden->subtotalBruto();
                    $pctTexto = function ($monto) use ($subtotalBruto) {
                        if ($subtotalBruto <= 0 || $monto <= 0) return '';
                        $pct = round($monto / $subtotalBruto * 100, 1);
                        return rtrim(rtrim(number_format($pct, 1, ',', '.'), '0'), ',');
                    };
                    // Lo rebajado producto por producto (ya está en cada precio).
                    $descProductos = collect($itemsVivos)->sum(fn ($i) => $i->es_regalo ? 0
                        : (float) ($i->descuento_unitario ?? 0) * (int) $i->cantidad);
                    $condVigente = $orden->descuento_condicionado_revertido_at ? 0 : (float) $orden->descuento_condicionado;
                    // Todo lo rebajado junto, sobre lo que valía sin esos descuentos.
                    $descGeneral = $descProductos + (float) $orden->descuento_total + $condVigente;
                    $antesDeDesc = $subtotalBruto + $descProductos;
                    $pctDe = fn ($monto) => $antesDeDesc > 0
                        ? rtrim(rtrim(number_format(round($monto / $antesDeDesc * 100, 1), 1, ',', '.'), '0'), ',')
                        : '0';
                @endphp

                @if($descProductos > 0)
                <tr>
                    <td colspan="4" style="padding: 3px 5px; text-align: right; font-size: 10px; color: #059669;">
                        Descuentos por producto (ya incluidos en cada precio):
                    </td>
                    <td style="padding: 3px 5px; text-align: right; font-size: 10px; color: #059669;">- $ {{ number_format($descProductos, 0, ',', '.') }} ({{ $pctDe($descProductos) }}%)</td>
                    <td></td>
                </tr>
                @endif

                @if($orden->descuento_total > 0 || $orden->descuento_condicionado > 0 || round(max(0, (float) ($orden->costo_envio ?? 0)), 2) > 0)
                <tr>
                    <td colspan="4" style="padding: 3px 5px; text-align: right; font-size: 10px; color: #6b7280;">Subtotal:</td>
                    <td style="padding: 3px 5px; text-align: right; font-size: 10px; color: #6b7280;">$ {{ number_format($subtotalBruto, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
                @endif

                @if($orden->descuento_total > 0)
                <tr>
                    <td colspan="4" style="padding: 3px 5px; text-align: right; font-size: 10px; color: #059669;">
                        Descuento ({{ $pctTexto($orden->descuento_total) }}%):
                    </td>
                    <td style="padding: 3px 5px; text-align: right; font-size: 10px; color: #059669;">- $ {{ number_format($orden->descuento_total, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
                @endif

                @if($orden->descuento_condicionado > 0 && ! $orden->descuento_condicionado_revertido_at)
                <tr>
                    <td colspan="4" style="padding: 3px 5px; text-align: right; font-size: 10px; color: #059669;">
                        Descuento por pago en efectivo o transferencia ({{ $pctTexto($orden->descuento_condicionado) }}%):
                    </td>
                    <td style="padding: 3px 5px; text-align: right; font-size: 10px; color: #059669;">- $ {{ number_format($orden->descuento_condicionado, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
                @endif
                {{-- El flete va al final, entero: ningún descuento lo rebaja. --}}
                @if(round(max(0, (float) ($orden->costo_envio ?? 0)), 2) > 0)
                <tr>
                    <td colspan="4" style="padding: 3px 5px; text-align: right; font-size: 10px; color: #374151;">Flete (costo de envío):</td>
                    <td style="padding: 3px 5px; text-align: right; font-size: 10px; color: #374151;">+ $ {{ number_format(round(max(0, (float) ($orden->costo_envio ?? 0)), 2), 0, ',', '.') }}</td>
                    <td></td>
                </tr>
                @endif
                <tr style="background-color: #eff6ff;">
                    <td colspan="4" style="padding: 5px; text-align: right; font-weight: bold;">TOTAL:</td>
                    <td style="padding: 5px; text-align: right; font-weight: bold; font-size: 12px; color: #2563eb;">$ {{ number_format($orden->valor_total, 0, ',', '.') }}</td>
                    <td></td>
                </tr>
                @if($descGeneral > 0)
                <tr>
                    <td colspan="4" style="padding: 3px 5px; text-align: right; font-size: 10px; font-weight: bold; color: #059669;">Descuento total:</td>
                    <td style="padding: 3px 5px; text-align: right; font-size: 10px; font-weight: bold; color: #059669;">- $ {{ number_format($descGeneral, 0, ',', '.') }} ({{ $pctDe($descGeneral) }}%)</td>
                    <td></td>
                </tr>
                @endif
            </tfoot>
        </table>
    </div>

    <!-- Detalles de Personalización -->
    @php
        // Solo los que tienen algo que detallar: un personalizado sin specs, sin
        // notas y sin boceto solo repetía el nombre que ya está en la tabla de
        // arriba y gastaba una línea. El cambio de tela entra aunque sea de
        // stock: la tela nueva es justo lo que hay que detallar.
        $itemsPersonalizados = $itemsVivos
            ->filter(fn ($i) => $i->es_personalizado || $i->retapizar)
            ->filter(function ($i) {
                $s = $i->specs_personalizacion ?? [];
                $tieneSpecs = ! empty(array_filter($s, fn($v) => $v !== null && $v !== '' && $v !== []));
                return $tieneSpecs || ! empty($i->boceto_url);
            });
        // Etiquetas legibles para claves conocidas de specs_personalizacion (mismas que
        // usa el detalle web); cualquier clave nueva que no esté aquí se muestra con su
        // nombre formateado en vez de ocultarse.
        $etiquetasSpec = [
            'marca' => 'Marca', 'tela' => 'Tela', 'color' => 'Color', 'medidas' => 'Medidas',
            'acabado' => 'Acabado', 'descripcion' => 'Descripción', 'notas' => 'Notas',
            'material' => 'Material', 'material_base' => 'Base', 'material_cubierta' => 'Cubierta', 'color_material' => 'Color/acabado',
            'largo_cm' => 'Largo', 'ancho_cm' => 'Ancho', 'alto_cm' => 'Alto',
            'variante_marca' => 'Marca', 'variante_color' => 'Color',
            'tela_original' => 'Tela actual',
        ];
    @endphp
    @if($itemsPersonalizados->isNotEmpty())
    <div style="margin-bottom: 10px; border: 1px solid #ede9fe; border-radius: 6px; padding: 8px 10px; background-color: #faf5ff;">
        <p style="font-size: 9px; font-weight: bold; color: #7c3aed; text-transform: uppercase; margin: 0 0 6px 0;">Detalles de Personalizacion</p>
        @foreach($itemsPersonalizados as $item)
            @php
                $specs = $item->specs_personalizacion ?? [];
                $notas = $specs['notas'] ?? null;
                // El tipo de trabajo ya va en el paréntesis de al lado.
                unset($specs['notas'], $specs['trabajo']);
                $tipoTexto = match($item->tipo_item) {
                    'restauracion'    => 'restauración',
                    'diseno_especial' => 'diseño especial',
                    'fabricar'        => 'para fabricar',
                    'retapizar'       => mb_strtolower($item->trabajo_fabrica_label) . ' en fábrica',
                    default           => 'ítem personalizado',
                };
            @endphp
            <div style="margin-bottom: 5px; padding-bottom: 5px; {{ $loop->last ? '' : 'border-bottom: 1px solid #ede9fe;' }}">
                <p style="font-size: 10px; font-weight: bold; color: #374151; margin: 0 0 2px 0;">
                    {{ $item->producto->nombre ?? $item->nombre_custom ?? 'Producto personalizado' }}
                    <span style="color: #7c3aed; font-weight: normal; font-size: 9px;">({{ $tipoTexto }})</span>
                </p>
                @if($item->variante_texto)
                    <p style="font-size: 10px; font-weight: bold; color: #dc2626; margin: 0 0 2px 0;">{{ $item->variante_texto }}</p>
                @endif
                @if(!empty(array_filter($specs, fn($v) => $v !== null && $v !== '')))
                    <p style="font-size: 10px; color: #374151; margin: 0 0 2px 0;">
                        @foreach($specs as $key => $val)
                            @continue($val === null || $val === '')
                            <strong>{{ $etiquetasSpec[$key] ?? ucfirst(str_replace('_', ' ', $key)) }}:</strong> {{ $val }}@if(!$loop->last) &nbsp;·&nbsp; @endif
                        @endforeach
                    </p>
                @endif
                @if(!empty($notas))
                    <p style="font-size: 10px; color: #374151; margin: 0 0 2px 0; white-space: pre-wrap;"><strong>Notas:</strong> {{ $notas }}</p>
                @endif
                {{-- El boceto no se imprime: ocupaba media hoja por ítem. Se avisa
                     de que existe y de dónde verlo. --}}
                @if($item->boceto_url)
                    <p style="font-size: 9px; color: #7c3aed; margin: 0;">
                        Tiene boceto — se consulta en el sistema, en el detalle de la orden.
                    </p>
                @endif
            </div>
        @endforeach
    </div>
    @endif

    <!-- Historial de Pagos -->
    <div style="margin-bottom: 10px;">
        <p style="font-size: 9px; font-weight: bold; color: #6b7280; text-transform: uppercase; margin: 0 0 4px 0;">Historial de Pagos ({{ count($orden->pagos) }})</p>
        @if(count($orden->pagos) > 0)
            <table style="width: 100%; border-collapse: collapse; font-size: 10px;">
                <thead>
                    <tr style="background-color: #16a34a; color: white;">
                        <th style="padding: 5px; text-align: left;">Tipo</th>
                        <th style="padding: 5px; text-align: left;">Método</th>
                        <th style="padding: 5px; text-align: left;">Referencia</th>
                        <th style="padding: 5px; text-align: right;">Monto</th>
                        <th style="padding: 5px; text-align: right;">Fecha</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($orden->pagos as $pago)
                        <tr style="border-bottom: 1px solid #e5e7eb;">
                            <td style="padding: 4px 5px;">
                                @switch($pago->tipo)
                                    @case('anticipo') Anticipo @break
                                    @case('abono') Abono @break
                                    @case('saldo_final') Saldo Final @break
                                    @case('reembolso') Reembolso @break
                                    @case('traslado_saldo') {{ $pago->monto < 0 ? 'Saldo pasado a otra orden' : 'Saldo a favor' }} @break
                                    @default {{ $pago->tipo }}
                                @endswitch
                            </td>
                            <td style="padding: 4px 5px; text-transform: capitalize;">{{ $pago->metodo ?? '—' }}</td>
                            <td style="padding: 4px 5px;">{{ $pago->referencia ?? '—' }}</td>
                            <td style="padding: 4px 5px; text-align: right; color: {{ $pago->monto < 0 ? '#dc2626' : '#16a34a' }}; font-weight: bold;">$ {{ number_format($pago->monto, 0, ',', '.') }}</td>
                            <td style="padding: 4px 5px; text-align: right;">{{ \Carbon\Carbon::parse($pago->created_at)->format('d/m/Y H:i') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @else
            <p style="font-size: 10px; color: #9ca3af; text-align: center; padding: 8px; background-color: #f9fafb; border-radius: 6px;">No hay pagos registrados.</p>
        @endif
    </div>

    <!-- Como en la orden de papel, junto a las firmas (usuario, 2026-11-30). La imagen sale de este PDF. -->
    <div style="border: 1px solid #374151; border-radius: 6px; padding: 6px 10px; margin-bottom: 8px; text-align: center;">
        <p style="font-size: 11px; font-weight: bold; color: #111827; text-transform: uppercase; margin: 0; letter-spacing: 0.3px;">{{ \App\Support\NoDevolucionesDeDinero::TITULO }}</p>
    </div>

    <!-- Firmas -->
    <div style="border: 1px solid #e5e7eb; border-radius: 6px; padding: 8px 10px;">
        <p style="font-size: 9px; font-weight: bold; color: #6b7280; text-transform: uppercase; margin: 0 0 6px 0;">Confirmación de la Orden</p>
        <table style="width: 100%;">
            <tr>
                <!-- Firma del vendedor -->
                <td style="width: 50%; padding-right: 12px; vertical-align: bottom;">
                    <div style="border-top: 1px solid #374151; padding-top: 4px; height: 46px;">
                        @if($firmaVendedor)
                            <img src="{{ $firmaVendedor }}" style="max-height: 42px; max-width: 170px; display: block;" alt="Firma vendedor" />
                        @endif
                    </div>
                    <p style="font-size: 10px; color: #374151; margin: 2px 0 0 0;"><strong>{{ $orden->vendedor->nombre ?? 'Vendedor' }}</strong></p>
                    <p style="font-size: 8px; color: #6b7280; margin: 0;">Vendedor — {{ $empresa['nombre'] }}</p>
                </td>
                <!-- Firma del cliente -->
                <td style="width: 50%; padding-left: 12px; vertical-align: bottom; border-left: 1px solid #e5e7eb;">
                    <div style="border-top: 1px solid #374151; padding-top: 4px; height: 46px;">
                        @if($firmaCliente)
                            <img src="{{ $firmaCliente }}" style="max-height: 42px; max-width: 170px; display: block;" alt="Firma cliente" />
                        @endif
                    </div>
                    <p style="font-size: 10px; color: #374151; margin: 2px 0 0 0;"><strong>{{ $orden->cliente->nombre ?? 'Cliente' }}</strong></p>
                    <p style="font-size: 8px; color: #6b7280; margin: 0;">{{ $orden->cliente?->cedula ? 'C.C. / NIT: ' . $orden->cliente->cedula : 'Cliente' }}</p>
                </td>
            </tr>
        </table>
        <p style="font-size: 8px; color: #9ca3af; margin: 6px 0 0 0; text-align: center;">
            Al firmar, ambas partes confirman haber leído y aceptado los términos de esta orden.
        </p>
    </div>

    <!-- Footer -->
    <div style="border-top: 1px solid #e5e7eb; padding-top: 5px; margin-top: 8px; text-align: center;">
        <p style="font-size: 8px; color: #9ca3af; margin: 0;">Documento generado el {{ now()->format('d/m/Y H:i:s') }} | {{ $empresa['nombre'] }}</p>
    </div>
</body>
</html>
