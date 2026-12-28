<?php

namespace App\Services\Support;

use App\Models\Integration;
use App\Support\Dates;

/**
 * Atendimento no Libredesk (docs/integracoes/atendimento.md): o chat do app e, com interruptor próprio, as ferramentas com que o
 * assistente de IA de lá agiria na conta da pessoa (28/12/2026: ligar o chat nunca as abre). Nasce desligado e é configurado só pelo comando `support:atende`. Do token das ferramentas fica só
 * o hash SHA-256; o segredo da caixa (que assina o login da pessoa no chat) fica nas credenciais cifradas da integração.
 */
class SupportAtende
{
    public const TYPE = 'support_atende';

    public static function integration(): ?Integration
    {
        return Integration::active(self::TYPE);
    }

    /** O chat no app. */
    public static function enabled(): bool
    {
        return self::integration() !== null;
    }

    /** As ferramentas da conta: só com o interruptor delas, além do chat. */
    public static function toolsEnabled(): bool
    {
        return self::integration()?->credential('tools') === true;
    }

    public static function accepts(?string $token): bool
    {
        $hash = (string) self::integration()?->credential('token_hash');

        return $hash !== '' && $token !== null && $token !== '' && hash_equals($hash, hash('sha256', $token));
    }

    /** Endereço do Libredesk, UUID da caixa do chat e segredo da caixa; null se falta algum (o chat não carrega). */
    public static function widget(): ?array
    {
        $i = self::integration();
        $url = rtrim(trim((string) $i?->credential('url')), '/');
        $inbox = trim((string) $i?->credential('inbox_uuid'));
        if ($url === '' || $inbox === '') {
            return null;
        }

        return ['url' => $url, 'inbox' => $inbox, 'secret' => trim((string) $i?->credential('widget_secret'))];
    }

    /**
     * Os dados dos envelopes são Dados do Cliente: só chegam a um suboperador novo (a IA do atendimento) depois dos 30 dias
     * de aviso do Acordo de tratamento de dados (7.2). Sem a data do fim do aviso, ficam fechados.
     */
    public static function envelopesAllowed(): bool
    {
        $from = (string) self::integration()?->credential('envelopes_from');

        return $from !== '' && now()->timezone(Dates::tz())->toDateString() >= $from;
    }
}
