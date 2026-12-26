<?php

namespace Tests\Feature;

use App\Mail\SchoolInvitationMail;
use App\Mail\VerificationCodeMail;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SchoolInvitationMailTest extends TestCase
{
    public function test_invitation_contains_escaped_html_plain_text_and_embedded_brand_assets(): void
    {
        $url = 'https://example.test/escolar/#invitation='.str_repeat('a', 64);
        $mail = new SchoolInvitationMail('Colegio <Especial>', $url);
        Mail::mailer('array')->to('destinatario@example.test')->send($mail);

        $sent = Mail::mailer('array')->getSymfonyTransport()->messages()->last();
        $message = $sent->getOriginalMessage();
        $html = $message->getHtmlBody();
        $text = $message->getTextBody();
        self::assertStringContainsString('Colegio &lt;Especial&gt;', $html);
        self::assertStringNotContainsString('Colegio <Especial>', $html);
        self::assertStringContainsString($url, $html);
        self::assertStringContainsString('>Crear</a>', $html);
        self::assertStringContainsString('48 horas', $html);
        self::assertStringContainsString($url, $text);
        self::assertStringContainsString('Colegio <Especial>', $text);
        self::assertStringContainsString('48 horas', $text);
        self::assertCount(2, $message->getAttachments());
        self::assertStringContainsString('cid:', $html);
        self::assertStringNotContainsString('#f6f4f0', strtolower($html));
        self::assertStringContainsString('Google Sans Flex', $html);
        self::assertContains('logo-mateo.png', array_map(fn ($attachment) => $attachment->getName(), $message->getAttachments()));
        self::assertContains('login-key.png', array_map(fn ($attachment) => $attachment->getName(), $message->getAttachments()));
        self::assertStringContainsString('linear-gradient', $html);
        self::assertStringNotContainsString('login-pattern.png', $html);
    }

    public function test_verification_code_uses_access_template_and_contains_a_plain_text_alternative(): void
    {
        Mail::mailer('array')->to('destinatario@example.test')->send(new VerificationCodeMail('123456', 10));

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
        self::assertStringContainsString('123456', $message->getHtmlBody());
        self::assertStringContainsString('123456', $message->getTextBody());
        self::assertStringContainsString('10 minutos', $message->getTextBody());
        self::assertStringContainsString('#2f91ff', $message->getHtmlBody());
        self::assertCount(1, $message->getAttachments());
    }
}
