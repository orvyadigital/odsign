<?php

namespace App\Support;

use App\Services\Support\SupportAtende;
use Illuminate\Support\Facades\Vite;

/**
 * Content-Security-Policy das telas (28/12/2026). O que nenhuma tela usa já é barrado: <base>, plugins e a moldura de outro site. As
 * regras de script e de conexão saem só como relato (Report-Only), com as recusas em Superadmin › Painel › Últimos erros, sem o
 * endereço da página, que leva o token de quem assina. Dias sem nenhum relato: passar REPORTED para ENFORCED.
 */
final class ContentPolicy
{
    public const ENFORCED = "base-uri 'self'; object-src 'none'; frame-ancestors 'self'";

    /** Câmera só no próprio app (documento pessoal e selfie); o resto, nenhuma tela pede. */
    public const PERMISSIONS = 'camera=(self), microphone=(), geolocation=(), payment=(), usb=(), serial=(), midi=()';

    public static function reported(): string
    {
        $chat = rtrim((string) (SupportAtende::widget()['url'] ?? ''), '/');
        $nonce = Vite::cspNonce();

        return implode('; ', [
            "default-src 'self'",
            // O leitor de PDF decodifica imagens em WebAssembly.
            trim("script-src 'self' 'wasm-unsafe-eval' ".($nonce ? "'nonce-{$nonce}' " : '').$chat),
            "style-src 'self' 'unsafe-inline'",
            trim("img-src 'self' data: blob: ".$chat),
            "font-src 'self' data:",
            "media-src 'self' blob:",
            "worker-src 'self' blob:",
            trim("connect-src 'self' ".($chat ? $chat.' '.preg_replace('#^http#', 'ws', $chat) : '')),
            trim("frame-src 'self' blob: ".$chat),
            'report-uri '.route('csp.report', [], false),
        ]);
    }
}
