@php
    $themes = config('mail-themes');
    $theme = $themes[$mailCategory ?? 'access'] ?? $themes['access'];
@endphp
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>MateoApp</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Google+Sans+Flex:wght@400;600;700&display=swap');
        @font-face {
            font-family: 'Google Sans Flex';
            font-style: normal;
            font-weight: 400;
            src: local('Google Sans Flex'), url('https://fonts.gstatic.com/s/googlesansflex/v26/t5s6IQcYNIWbFgDgAAzZ34auoVyXkJCOvoOmPWNbN5hF8Ju1x5Vwd0N3l9sIcwowNJwGpVd4AZzz0v6lJ4qFXNZhGjLvDSkV4USKMo6qQzwliVdHAy8Bzg.ttf') format('truetype');
        }
        @font-face {
            font-family: 'Google Sans Flex';
            font-style: normal;
            font-weight: 700;
            src: local('Google Sans Flex'), url('https://fonts.gstatic.com/s/googlesansflex/v26/t5s6IQcYNIWbFgDgAAzZ34auoVyXkJCOvoOmPWNbN5hF8Ju1x5Vwd0N3l9sIcwowNJwGpVd4AZzz0v6lJ4qFXNZhGjLvDSkV4USKMo6qQzwliVdH5CgBzg.ttf') format('truetype');
        }
        @media only screen and (max-width: 600px) {
            .mateo-card { width: 100% !important; }
            .mateo-content { padding: 28px 22px !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#ffffff; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; color:#193c59;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#ffffff;">
        <tr>
            <td align="center" style="padding:24px 16px; background-color:#ffffff;">
                <table role="presentation" class="mateo-card" width="560" cellpadding="0" cellspacing="0" border="0" bgcolor="{{ $theme['end'] }}" style="width:100%; max-width:560px; background-color:{{ $theme['end'] }}; background-image:linear-gradient(180deg, {{ $theme['start'] }} 0%, {{ $theme['middle'] }} 48%, {{ $theme['end'] }} 100%); border-radius:20px;">
                    <tr><td class="mateo-content" align="center" style="padding:36px 36px 32px; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif;">
                        <img src="{{ $message->embed(resource_path('mail-assets/logo-mateo.png')) }}" width="160" alt="" style="display:block; width:160px; max-width:100%; height:auto; border:0;">
                        <p style="margin:0; color:#ffffff; text-shadow:0 1px 2px #285d8e; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:28px; line-height:1.15; font-weight:700;">MateoApp</p>
                        @yield('content')
                        <p style="margin:30px 0 0; color:#365b78; font-family:'Google Sans Flex','Google Sans',Roboto,Arial,Helvetica,sans-serif; font-size:12px; line-height:1.5;">MateoApp · Conectando a tu comunidad educativa</p>
                    </td></tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
