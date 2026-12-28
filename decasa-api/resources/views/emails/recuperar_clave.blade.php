@extends('emails.marco_cuenta')
@section('titulo', 'Crea tu contraseña nueva')
@section('cuerpo')
  Hola {{ $persona }}. Pediste cambiar la contraseña con la que entras al programa.
  Toca el botón, escribe la nueva y quedas adentro.
@endsection
@section('boton', 'Crear contraseña')
@section('enlace', $enlace)
@section('pie')
  El enlace vence en {{ \App\Services\RecuperarClave::MINUTOS }} minutos y sirve una sola vez. Al cambiarla se cierran tus sesiones en otros aparatos.<br><br>
  <strong style="color:#354154;">¿No fuiste tú?</strong> Ignora este correo: tu contraseña sigue igual. No le pases el enlace a nadie.
@endsection
