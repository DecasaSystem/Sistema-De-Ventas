{{-- El resumen del negocio (ResumenNegocioMail). Las cifras vienen hechas de TableroDireccion. --}}
@php
  $empresa = \App\Support\PlantillasDocumento::empresa();
  $pesos = fn ($v) => '$' . number_format(round((float) $v), 0, ',', '.');
  $valor = fn ($t) => match ($t['formato']) {
      'pesos' => $pesos($t['valor']),
      'porcentaje' => number_format((float) $t['valor'], 1, ',', '.') . ' %',
      default => number_format((float) $t['valor'], 0, ',', '.'),
  };
  $colores = ['bien' => '#15803d', 'aviso' => '#b45309', 'peligro' => '#dc2626', 'normal' => '#111827'];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{{ $d['titulo'] }}</title>
  <style>
    * { margin: 0; padding: 0; box-sizing: border-box; }
    body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Arial, sans-serif; background: #f3f4f6; color: #1f2937; }
    .wrapper { max-width: 600px; margin: 0 auto; padding: 24px 16px; }
    .card { background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 1px 4px rgba(0,0,0,0.08); }
    .header { background: #1d4ed8; padding: 24px 28px; }
    .header h1 { color: #fff; font-size: 20px; font-weight: 700; }
    .header p { color: #dbeafe; font-size: 13px; margin-top: 4px; }
    .body { padding: 22px 28px; }
    .seccion { font-size: 12px; font-weight: 600; color: #6b7280; text-transform: uppercase; letter-spacing: 0.5px; margin: 18px 0 8px; border-bottom: 1px solid #e5e7eb; padding-bottom: 6px; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 8px 4px; font-size: 13px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
    td.v { text-align: right; font-weight: 700; white-space: nowrap; }
    .det { color: #6b7280; font-size: 12px; margin-top: 2px; }
    .periodo td.v { font-size: 16px; }
    .footer { padding: 16px 28px; background: #f9fafb; border-top: 1px solid #e5e7eb; font-size: 12px; color: #9ca3af; text-align: center; }
  </style>
</head>
<body>
  <div class="wrapper">
    <div class="card">
      <div class="header">
        <h1>{{ $d['titulo'] }}</h1>
        <p>{{ $d['rango'] }}</p>
      </div>
      <div class="body">
        <p class="seccion" style="margin-top:0">{{ $d['nombre_periodo'] }}</p>
        <table class="periodo">
          @foreach ($d['periodo'] as $fila)
            <tr>
              <td>{{ $fila['titulo'] }}<div class="det">{{ $fila['detalle'] }}</div></td>
              <td class="v">{{ $pesos($fila['valor']) }}</td>
            </tr>
          @endforeach
        </table>

        @foreach ($d['secciones'] as $s)
          <p class="seccion">{{ $s['titulo'] }} (hoy)</p>
          <table>
            @foreach ($s['tarjetas'] as $t)
              <tr>
                <td>{{ $t['titulo'] }}<div class="det">{{ $t['detalle'] }}</div></td>
                <td class="v" style="color: {{ $colores[$t['tono']] ?? '#111827' }}">{{ $valor($t) }}</td>
              </tr>
            @endforeach
          </table>
        @endforeach
      </div>
      <div class="footer">
        <strong>{{ $empresa['nombre'] }}</strong> · Lo mismo está en Reportes → Tablero, con cómo se calcula cada número.
      </div>
    </div>
  </div>
</body>
</html>
