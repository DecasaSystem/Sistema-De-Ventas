{{--
  Los correos de la cuenta (invitación, contraseña nueva): el logo, un botón y lo
  que hay que saber. Tablas y estilos en línea, que es lo que respetan Gmail y
  Outlook. Secciones: titulo, cuerpo, boton, enlace, pie.
  El nombre de la empresa sale de Gestión → Documentos → Datos de la empresa.
--}}
@php
  $empresa = \App\Support\PlantillasDocumento::empresa();
  $app     = \App\Http\Controllers\AnexoGarantiaController::baseApp(null);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light">
  <title>@yield('titulo')</title>
</head>
<body style="margin:0;padding:0;background:#eaeff6;font-family:'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#1f2a3b;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eaeff6;">
    <tr><td align="center" style="padding:32px 16px;">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;background:#ffffff;border-radius:16px;overflow:hidden;">
        <tr><td bgcolor="#08204f" style="background:#08204f;padding:20px 32px;">
          <table role="presentation" cellpadding="0" cellspacing="0"><tr>
            <td style="background:#ffffff;border-radius:10px;padding:5px;line-height:0;"><img src="{{ $app }}/logo_192x192.png" width="34" height="34" alt="" style="display:block;border:0;"></td>
            <td style="padding-left:14px;">
              <div style="font-size:17px;font-weight:700;color:#ffffff;line-height:1.25;">SODEGE</div>
              <div style="font-size:13px;color:#bfdbfe;line-height:1.35;">{{ $empresa['nombre_completo'] }}</div>
            </td>
          </tr></table>
        </td></tr>
        <tr><td style="padding:32px 32px 28px;">
          <h1 style="margin:0 0 14px;font-size:24px;line-height:1.25;font-weight:700;color:#121b2a;">@yield('titulo')</h1>
          <div style="font-size:16px;line-height:1.6;color:#354154;">@yield('cuerpo')</div>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:26px 0;"><tr>
            <td align="center" bgcolor="#2563eb" style="background:#2563eb;border-radius:12px;">
              <a href="@yield('enlace')" style="display:block;padding:16px 24px;font-size:17px;font-weight:700;color:#ffffff;text-decoration:none;">@yield('boton')</a>
            </td>
          </tr></table>
          <div style="font-size:13px;line-height:1.55;color:#536176;">
            ¿El botón no abre? Copia este enlace en el navegador:<br>
            <a href="@yield('enlace')" style="color:#1d4ed8;word-break:break-all;">@yield('enlace')</a>
          </div>
        </td></tr>
        <tr><td style="padding:18px 32px 22px;border-top:1px solid #d9e1ec;font-size:13px;line-height:1.55;color:#536176;">@yield('pie')</td></tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
