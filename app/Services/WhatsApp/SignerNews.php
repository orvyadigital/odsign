<?php

namespace App\Services\WhatsApp;

use App\Models\Recipient;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Convite das novidades pelo WhatsApp a quem acabou de assinar (26/12/2026): só na tela depois de assinar, nunca por mensagem.
 * A pessoa digita o próprio celular e o confirma por um código. O número, o nome e o aceite são dados por ela ao ODSign: nada do
 * que o cliente digitou para o envelope é usado, e o código não conta na cota dele.
 */
class SignerNews
{
    /** Códigos por hora para o mesmo celular, de qualquer página. */
    protected const PER_PHONE = 3;

    public function __construct(protected WhatsAppMarketing $marketing, protected WhatsAppService $whatsapp, protected WhatsAppCodes $codes) {}

    /** Quem tem cadastro escolhe no app; o canal é o WhatsApp da Cloud API, o mesmo que manda as novidades. */
    public function offers(Recipient $r): bool
    {
        return $this->marketing->inviting() && ! $this->whatsapp->qrMode() && $this->whatsapp->ready('phone_verification')
            && ! ($r->email && User::where('email', mb_strtolower(trim($r->email)))->exists());
    }

    /** @throws RuntimeException com a mensagem para a pessoa */
    public function send(Recipient $r, string $phone): void
    {
        $key = 'news-code:'.sha1($phone);
        if (RateLimiter::tooManyAttempts($key, self::PER_PHONE)) {
            throw new RuntimeException('Muitos códigos pedidos para este celular. Tente de novo mais tarde.');
        }
        RateLimiter::hit($key, 3600);
        $this->codes->send('news', $r, $phone);
    }

    /** @throws RuntimeException com a mensagem para a pessoa */
    public function confirm(Recipient $r, string $code, string $name): void
    {
        $row = $this->codes->verify('news', $r, $code);
        $this->marketing->subscribe((string) $row->phone, $name, 'signing');
    }

    public function cooldown(Recipient $r): int
    {
        return $this->codes->cooldown('news', $r);
    }
}
