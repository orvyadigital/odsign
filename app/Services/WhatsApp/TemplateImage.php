<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappTemplate;
use App\Support\Raster;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * A imagem do cabeçalho de um modelo (marketing, 26/12/2026). Ela não vem do app: é a que foi aprovada, lida do endereço que a
 * Meta devolve com o modelo. Esse endereço vence, e a Meta não garante o uso dele no envio; por isso a imagem sobe uma vez para
 * o número (a Meta guarda por 30 dias) e todas as mensagens vão com o ID.
 */
class TemplateImage
{
    /** Limite da Meta para imagens. */
    protected const MAX_BYTES = 5 * 1024 * 1024;

    protected const MEDIA_DAYS = 25;

    /** Só os servidores de arquivos da Meta: o endereço vem de fora. */
    protected const HOSTS = '/(^|\.)(whatsapp\.net|fbcdn\.net|fbsbx\.com)$/';

    public function __construct(protected WhatsAppService $whatsapp) {}

    public static function url(WhatsappTemplate $t): ?string
    {
        $header = $t->component('HEADER');
        $url = strtoupper((string) ($header['format'] ?? '')) === 'IMAGE' ? ($header['example']['header_handle'][0] ?? null) : null;
        $parts = is_string($url) ? parse_url($url) : null;

        return $parts && ($parts['scheme'] ?? '') === 'https' && ! isset($parts['user']) && ! isset($parts['port']) && preg_match(self::HOSTS, strtolower($parts['host'] ?? '')) ? $url : null;
    }

    /** Muda só quando a imagem muda: a assinatura do endereço, no fim dele, é outra a cada leitura. */
    public static function version(WhatsappTemplate $t): string
    {
        return substr(sha1((string) parse_url((string) self::url($t), PHP_URL_PATH)), 0, 16);
    }

    /** ID da imagem no número em uso, para o cabeçalho do envio. */
    public function mediaId(WhatsappTemplate $t): string
    {
        $key = $this->key($t);
        if ($id = Cache::get($key)) {
            return $id;
        }
        $image = $this->read($t);
        $id = $this->whatsapp->client()->uploadMedia($image['bytes'], $image['mime'], self::filename($image['mime']));
        Cache::put($key, $id, now()->addDays(self::MEDIA_DAYS));

        return $id;
    }

    /** O nome com que a imagem vai para a Meta. */
    public static function filename(string $mime): string
    {
        return 'imagem.'.($mime === 'image/png' ? 'png' : 'jpg');
    }

    /** A Meta recusou a mídia: a próxima mensagem sobe a imagem de novo. */
    public function forget(WhatsappTemplate $t): void
    {
        Cache::forget($this->key($t));
    }

    protected function key(WhatsappTemplate $t): string
    {
        return 'whatsapp.template-image.'.($this->whatsapp->credentials()['phone_number_id'] ?? '').".{$t->id}.".self::version($t);
    }

    /**
     * @return array{bytes: string, mime: string}
     *
     * @throws MetaApiException
     */
    public function read(WhatsappTemplate $t): array
    {
        $image = $this->fetch(self::url($t));
        if (! $image && $t->meta_id) {
            // O endereço venceu: o modelo é lido de novo, e vem outro.
            $t = $this->whatsapp->upsertTemplate($this->whatsapp->client()->template((string) $t->meta_id));
            $image = $this->fetch(self::url($t));
        }

        return $image ?? throw new MetaApiException('A Meta não devolveu a imagem do modelo. Toque em Sincronizar e confira o modelo no Gerenciador do WhatsApp.', httpStatus: 422);
    }

    /** @return array{bytes: string, mime: string}|null */
    protected function fetch(?string $url): ?array
    {
        if (! $url) {
            return null;
        }
        try {
            $res = Http::withOptions(['allow_redirects' => false])->withHeaders(['User-Agent' => 'ODSign'])->connectTimeout(5)->timeout(20)->get($url);
        } catch (ConnectionException) {
            throw new MetaApiException('Meta: sem resposta ao ler a imagem do modelo.');
        }
        if ($res->serverError()) {
            throw new MetaApiException('Meta: não foi possível ler a imagem do modelo (HTTP '.$res->status().').', httpStatus: $res->status());
        }
        $bytes = $res->body();
        $info = $res->successful() && $bytes !== '' && strlen($bytes) <= self::MAX_BYTES ? @getimagesizefromstring($bytes) : false;

        return Raster::fits($info) && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) ? ['bytes' => $bytes, 'mime' => $info['mime']] : null;
    }
}
