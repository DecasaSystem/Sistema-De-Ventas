@extends('emails.marco_cuenta')
@section('titulo', 'Tu cuenta para entrar a SODEGE')
@section('cuerpo')
  Hola {{ $persona }}. {{ $quien }} te invitó a entrar al programa con este correo. Desde que aceptes, entras con él;
  si ya usabas el programa, todo lo tuyo sigue igual.
@endsection
@section('boton', 'Aceptar y entrar')
@section('enlace', $enlace)
@section('pie')
  El enlace es solo para ti, sirve una vez y vence en {{ \App\Services\InvitarCuenta::DIAS }} días. Si no trabajas aquí, ignora este correo.
@endsection
