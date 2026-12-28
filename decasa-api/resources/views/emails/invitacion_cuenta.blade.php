{{-- El nombre de la empresa sale de Gestión → Documentos → Datos de la empresa. --}}
@php($empresa = \App\Support\PlantillasDocumento::empresa())
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Tu cuenta para entrar a SODEGE — {{ $empresa['nombre'] }}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Arial,sans-serif;color:#1f2937;">
  <div style="max-width:560px;margin:0 auto;padding:24px 16px;">
    <div style="background:#fff;border-radius:12px;overflow:hidden;box-shadow:0 1px 4px rgba(0,0,0,0.08);">
      <div style="background:#1f2937;padding:24px 28px;">
        <h1 style="margin:0;color:#fff;font-size:20px;">{{ $empresa['nombre_completo'] }}</h1>
        <p style="margin:6px 0 0;color:#d1d5db;font-size:14px;">Tu cuenta para entrar a SODEGE</p>
      </div>
      <div style="padding:24px 28px;font-size:15px;line-height:1.55;">
        <p style="margin:0 0 14px;">Hola {{ $persona }},</p>
        <p style="margin:0 0 14px;">
          {{ $quien }} te invitó a entrar al programa con este correo. Desde que aceptes, entras con él;
          si ya usabas el programa, todo lo tuyo sigue igual.
        </p>
        <p style="margin:0 0 22px;text-align:center;">
          <a href="{{ $enlace }}" style="display:inline-block;background:#2563eb;color:#fff;text-decoration:none;font-weight:600;padding:14px 26px;border-radius:10px;">
            Aceptar y entrar
          </a>
        </p>
        <p style="margin:0;font-size:12px;color:#6b7280;">
          Si el botón no abre, copia este enlace en el navegador:<br>
          <span style="word-break:break-all;">{{ $enlace }}</span>
        </p>
      </div>
      <div style="padding:16px 28px;background:#f9fafb;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;text-align:center;">
        El enlace es solo para ti, sirve una vez y vence en {{ \App\Services\InvitarCuenta::DIAS }} días.
        Si no trabajas aquí, ignora este correo.
      </div>
    </div>
  </div>
</body>
</html>
