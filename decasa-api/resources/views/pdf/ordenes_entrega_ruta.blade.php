<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Órdenes de entrega de la ruta</title>
</head>
{{--
    Las órdenes de entrega de todas las paradas de una ruta, en el orden de la
    ruta y cada una en su hoja: se imprimen de una vez antes de cargar el
    camión. Cada hoja es la misma de la orden suelta (pdf/partials/hoja_entrega).
--}}
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 12px; color: #111; margin: 0; padding: 0;">
    @foreach($hojas as $hoja)
        <div style="padding: 22px 26px; {{ $loop->last ? '' : 'page-break-after: always;' }}">
            @include('pdf.partials.hoja_entrega', $hoja)
        </div>
    @endforeach
</body>
</html>
