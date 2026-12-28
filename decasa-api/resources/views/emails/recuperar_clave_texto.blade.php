Hola {!! $persona !!}.

Pediste cambiar la contraseña con la que entras a SODEGE. Abre este enlace y escribe la nueva:

{!! $enlace !!}

Vence en {{ \App\Services\RecuperarClave::MINUTOS }} minutos y sirve una sola vez.
Si no fuiste tú, ignora este correo: tu contraseña sigue igual. No le pases el enlace a nadie.
