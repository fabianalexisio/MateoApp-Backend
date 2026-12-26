@extends('mail.layout', ['mailCategory' => 'access'])

@section('content')
    <h1 style="margin:40px 0 12px; color:#193c59; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:26px; line-height:1.25; font-weight:700;">¡Te damos la bienvenida!</h1>
    <p style="margin:0 0 14px; color:#193c59; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:16px; line-height:1.6;">Has recibido una invitación para ingresar a <strong>{{ $schoolName }}</strong> en MateoApp.</p>
    <p style="margin:0 0 24px; color:#193c59; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:16px; line-height:1.6;">Crea tu contraseña para comenzar.</p>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0"><tr><td align="center" bgcolor="#2f91ff" style="border-radius:9999px;">
        <a href="{{ $invitationUrl }}" style="display:inline-block; padding:14px 28px; border-radius:9999px; color:#ffffff; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:16px; line-height:21px; font-weight:700; text-decoration:none;"><img src="{{ $message->embed(resource_path('mail-assets/login-key.png')) }}" width="21" height="21" alt="" style="display:inline-block; width:21px; height:21px; border:0; vertical-align:middle; margin-right:8px;">Crear</a>
    </td></tr></table>
    <p style="margin:24px 0 0; color:#365b78; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:14px; line-height:1.6;">Esta invitación vence en 48 horas y se puede usar una sola vez.</p>
    <p style="margin:12px 0 0; color:#365b78; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:14px; line-height:1.6;">Si no esperabas esta invitación, puedes ignorar este correo.</p>
@endsection
