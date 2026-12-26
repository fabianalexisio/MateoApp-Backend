<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Throwable;

#[Signature('catalog:send-mail-test {--recipient= : Destinatario de la prueba; si se omite, se solicita de forma interactiva}')]
#[Description('Envía una prueba controlada del correo transaccional del Catálogo')]
class SendTransactionalMailTest extends Command
{
    public function handle(): int
    {
        if (! config('mail.transactional_enabled')) {
            $this->error('El correo transaccional está deshabilitado. Configure MAIL_TRANSACTIONAL_ENABLED=true antes de probarlo.');

            return self::FAILURE;
        }

        $recipient = $this->option('recipient');

        if (! is_string($recipient) || $recipient === '') {
            $recipient = $this->ask('Destinatario de la prueba');
        }

        if (! is_string($recipient) || filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
            $this->error('Debes indicar una dirección de correo válida.');

            return self::FAILURE;
        }

        try {
            Mail::raw(
                'Esta es una prueba controlada del correo transaccional de MateoApp. No requiere ninguna acción.',
                function (Message $message) use ($recipient): void {
                    $message->to($recipient)->subject('Prueba de correo transaccional de MateoApp');
                },
            );
        } catch (Throwable) {
            $this->error('El proveedor SMTP no aceptó la prueba. Revisa la configuración sin exponer la contraseña.');

            return self::FAILURE;
        }

        $this->info('El proveedor SMTP aceptó la prueba. Confirma la recepción en el buzón destinatario.');

        return self::SUCCESS;
    }
}
