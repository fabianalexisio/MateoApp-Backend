@extends('mail.layout', ['mailCategory' => 'access'])

@section('content')
    <h1 style="margin:40px 0 12px; color:#193c59; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:26px; line-height:1.25; font-weight:700;">Código de verificación</h1>
    <p style="margin:0; color:#193c59; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:16px; line-height:1.6;">Usa este código para confirmar la acción solicitada en MateoApp:</p>
    <p style="margin:24px 0; color:#193c59; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:28px; font-weight:700; letter-spacing:0.2em;">{{ $code }}</p>
    <p style="margin:0; color:#365b78; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:14px; line-height:1.6;">Este código vence en {{ $expiresInMinutes }} minutos, solo puede utilizarse una vez y no debe compartirse con nadie.</p>
    <p style="margin:12px 0 0; color:#365b78; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:14px; line-height:1.6;">Si no solicitaste esta acción, puedes ignorar este correo.</p>
@endsection
