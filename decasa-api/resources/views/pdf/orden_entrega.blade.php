<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Orden de entrega — {{ $orden->referencia }}</title>
</head>
{{--
    El papel que lleva quien entrega. Es la hoja que ya se hacía a mano:
    datos del cliente, la lista de lo que va, el total, lo abonado y lo que
    hay que cobrar contra entrega, y un espacio para que firme quien recibe.

    Con entregas por producto, la lista es lo que va en ESTA entrega (lo
    cargado en el viaje, lo marcado en Despacho o, sin nada, lo que ya está
    listo); lo del taller y lo ya entregado se anotan aparte.

    El cuerpo está en pdf/partials/hoja_entrega: el PDF de toda la ruta
    (ordenes_entrega_ruta) usa el mismo, una hoja por parada.
--}}
<body style="font-family: 'Helvetica', Arial, sans-serif; font-size: 12px; color: #111; margin: 0; padding: 22px 26px;">
    @include('pdf.partials.hoja_entrega')
</body>
</html>
