<?php

namespace App\Services\Identity;

use App\Models\IdentityDocument;
use App\Models\Recipient;
use App\Services\AuditLogger;
use App\Services\SigningService;
use App\Services\Storage\DocumentStorage;
use App\Support\Raster;
use GdImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Autenticação por documento pessoal: recebe a foto da frente ou do verso tirada pela câmera do navegador (sem
 * galeria nem aplicativo de câmera: a página só envia quadros do vídeo ao vivo, recortados pela moldura) ou do WhatsApp,
 * confere se ela serve e a guarda cifrada, sem os metadados do arquivo. A conferência (decisão de 28/12/2026): luz, um
 * documento pessoal na foto (DocumentDetector) e nitidez. Qualquer documento pessoal vale, com a foto da pessoa em
 * qualquer lado ou sem ela: não se pergunta nem se diz qual é, não se lê nada dele, nem se confere o lado ou a foto
 * repetida. Não verifica a identidade da pessoa.
 *
 * Selfie com documento (captureSelfie): a mesma ideia com a câmera frontal. A foto tem o rosto na moldura oval e o
 * documento na moldura ao lado; o servidor acha o rosto (FaceDetector) e o documento junto dele (CardFinder: o
 * retângulo do cartão; ou a foto do titular impressa nele, ou o que o DocumentDetector vê ali) e guarda a foto aceita do
 * mesmo jeito. Sem o rosto ou sem o documento, a pessoa lê o que faltou e tira de novo. Não diz qual é o documento nem
 * compara o rosto com a foto dele.
 */
class IdDocumentService
{
    /** Tentativas por signatário e hora (aceitas ou recusadas). */
    public const MAX_ATTEMPTS = 30;

    /** Dias até sair a foto de quem não assinou, contados do fim do envelope (forgetUnsigned). */
    public const UNSIGNED_DAYS = 30;

    /** Largura máxima guardada (o recorte do navegador já vem perto disso). */
    public const MAX_WIDTH = 1600;

    /**
     * Foto escura (lente tapada, quarto apagado): o ponto claro dela (ImageAnalyzer: `light`, percentil 97) abaixo disso.
     * Documento claro num quarto escuro fica até 44; documento preto com pouca luz, a partir de 61. Não é a média: a capa
     * do passaporte e a carteira preta são escuras com qualquer luz.
     */
    public const LIGHT_MIN = 48;

    /**
     * Documento: desfoque máximo (ImageAnalyzer::blur, 0 a 1). Calibrado com documentos fictícios do conjunto público
     * BID borrados de propósito: nítidos ficam entre 0,19 e 0,34; com o texto ainda legível, até perto de 0,48; acima
     * disso, o texto pequeno some. Nas 34 fotos reais de documento aceitas até 02/12/2026: de 0,16 a 0,41.
     */
    public const BLUR_MAX = 0.48;

    /**
     * Documento: desfoque máximo depois de STRIKES recusas por desfoque do mesmo lado (câmera que não foca de perto):
     * passa a foto um pouco borrada, com o texto grande legível, e só recusa a que não mostra nada.
     */
    public const BLUR_MAX_RELAXED = 0.56;

    /** Recusas pelo mesmo motivo (e do mesmo lado) na mesma hora antes de o limite afrouxar: ninguém fica preso na câmera. */
    public const STRIKES = 2;

    /**
     * Chance mínima (0 a 1) de haver um documento pessoal na foto (DocumentDetector). Em fotos que o treino não viu, passam na
     * primeira tentativa 98% dos documentos e 3% do que não é um. Medições em docs/modulos/auth-document.md.
     */
    public const DOCUMENT_MIN = 0.5;

    /**
     * Chance mínima quando já se insistiu ou o outro lado já provou o documento: depois de STRIKES recusas por este motivo
     * do mesmo lado, para o documento gasto ou de um tipo raro não travar a assinatura, e no segundo lado, quando o primeiro
     * passou pelo limite cheio (o verso quase em branco de muitos documentos). O que não é documento continua voltando.
     */
    public const DOCUMENT_MIN_RELAXED = 0.3;

    /** Foto inteira da câmera do WhatsApp, sem a moldura da página: a parte do meio também procurada, mais de perto. */
    public const WHOLE_CENTER = 0.7;

    /**
     * Selfie: a foto é borrada com pouca nitidez (variância do laplaciano) e, ao mesmo tempo, muito desfoque
     * (ImageAnalyzer::blur). Só a nitidez depende do que há na foto: um rosto diante da parede lisa, com o foco suave da
     * câmera da frente, tem pouca. Depois de STRIKES recusas, bastam o rosto e o documento identificados.
     */
    public const SELFIE_SHARPNESS_MIN = 12;

    public const SELFIE_BLUR_MAX = 0.75;

    /**
     * Selfie: luz do rosto (0 a 255) abaixo disso é rosto no escuro. Bem baixa de propósito: a pele escura com luz normal
     * mede de 35 a 65, menos que a clara contra a luz, e a mesma luz vale para todos.
     */
    public const SELFIE_FACE_LIGHT_MIN = 12;

    /** Selfie: menor lado da foto, em pixels. A página envia mais (MIN_SIDE em selfieCapture.ts). */
    public const SELFIE_MIN_SIDE = 360;

    /** Selfie: menor rosto aceito, em fração da largura da foto (mais longe, o documento ao lado fica ilegível). */
    public const SELFIE_FACE_MIN = 0.18;

    /**
     * Selfie: na moldura do documento, um rosto a partir desta fração da largura da foto é o da pessoa. A foto do titular
     * impressa num documento que ocupa a moldura (40% da largura) fica perto de 10%.
     */
    public const SELFIE_FACE_IN_CARD = 0.25;

    /** Pontuação mínima do retângulo do documento (CardFinder), calibrada em docs/modulos/auth-selfie.md. */
    public const CARD_MIN_SCORE = 0.0;

    /**
     * Selfie: pontuação mínima depois de STRIKES recusas por falta do documento, para um documento difícil (gasto,
     * plastificado, da cor do fundo) não travar a assinatura.
     */
    public const CARD_MIN_SCORE_RELAXED = -1.5;

    public function __construct(
        protected ImageAnalyzer $analyzer,
        protected DocumentDetector $documents,
        protected DocumentStorage $storage,
        protected AuditLogger $audit,
        protected FaceDetector $faces,
        protected CardFinder $cards,
    ) {}

    /** A selfie com documento depende só do detector de rosto. */
    public function selfieAvailable(): bool
    {
        return $this->faces->available();
    }

    /**
     * Confere e guarda a foto do lado informado (substitui a anterior do mesmo lado). Volta a foto escura, a que não mostra
     * um documento pessoal (documentScore) e a borrada. O documento e o desfoque afrouxam depois de STRIKES recusas pelo
     * mesmo motivo no mesmo lado, para a câmera que não foca de perto e o documento gasto não travarem a assinatura. O
     * limite de tentativas continua, contra abuso.
     *
     * @param  array<string, mixed>  $client  dados da captura informados pelo navegador (câmera, resolução, medidas)
     * @return array{accepted: bool, side: string, message: string, reason?: string, captured_at?: string}
     */
    public function capture(Recipient $r, string $side, UploadedFile $file, array $client = []): array
    {
        // A origem é a do canal, e não o que o navegador informa: a trilha diz de qual câmera a foto veio.
        return $this->captureBytes($r, $side, (string) @file_get_contents($file->getRealPath()), ['source' => 'camera'] + $client);
    }

    /**
     * O mesmo de capture(), com a foto em bytes: a da página e a que chega pelo Flow do WhatsApp (12/12/2026, câmera do
     * WhatsApp, sem a moldura da página). $origin: de onde veio, quando não é a requisição (o WhatsApp não tem IP da
     * pessoa): ['ip' => null, 'user_agent' => '...'].
     *
     * @param  array<string, mixed>  $client
     * @param  array{ip?: string|null, user_agent?: string|null}|null  $origin
     * @return array{accepted: bool, side: string, message: string, reason?: string, captured_at?: string}
     */
    public function captureBytes(Recipient $r, string $side, string $raw, array $client = [], ?array $origin = null): array
    {
        $key = "identity-capture:{$r->id}";
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return $this->reject($r, $side, 'Muitas tentativas seguidas. Tente de novo em '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' min.', 'rate_limit', log: false);
        }
        RateLimiter::hit($key, 3600);

        $img = Raster::open($raw);
        if (! $img) {
            return $this->reject($r, $side, 'Não conseguimos ler a foto. Tente de novo.', 'unreadable');
        }
        if (imagesx($img) > self::MAX_WIDTH) {
            $img = imagescale($img, self::MAX_WIDTH, -1, IMG_BICUBIC) ?: $img;
        }
        $img = $this->upright($img, $raw);

        [$blurred, $missing] = ["identity-blur:{$r->id}:{$side}", "identity-document:{$r->id}:{$side}"];
        $quality = $this->analyzer->analyze($img) + [
            'blur' => $this->analyzer->blur($img),
            'blur_max' => $this->insisted($blurred) ? self::BLUR_MAX_RELAXED : self::BLUR_MAX,
        ];
        if ($quality['light'] < self::LIGHT_MIN) {
            return $this->reject($r, $side, 'A foto ficou escura. Procure um lugar mais iluminado e tente de novo.', 'dark', $quality);
        }
        $quality['document_min'] = $this->insisted($missing) || $this->otherSideProved($r, $side) ? self::DOCUMENT_MIN_RELAXED : self::DOCUMENT_MIN;
        $quality['document'] = $this->documentScore($img, ($client['source'] ?? null) === 'whatsapp', $quality['document_min']);
        if ($quality['document'] < $quality['document_min']) {
            return $this->reject($r, $side, 'Não identificamos um documento pessoal na foto. Encaixe o documento inteiro na moldura e tente de novo.', 'no_document', $quality, strikes: $missing);
        }
        if ($quality['blur'] > $quality['blur_max']) {
            return $this->reject($r, $side, 'A foto ficou tremida ou fora de foco. Segure firme, espere a imagem ficar nítida e tente de novo.', 'blur', $quality, strikes: $blurred);
        }

        $result = $this->store($r, $side, $img, $quality, $client, origin: $origin);
        Cache::forget($blurred);
        Cache::forget($missing);

        return $result;
    }

    /**
     * A foto em pé. A câmera do celular pode gravar a imagem deitada, com o giro só nos metadados, que não são guardados: a
     * foto do WhatsApp ficaria de lado na trilha. A da página sai do vídeo, sem metadados.
     */
    protected function upright(GdImage $img, string $raw): GdImage
    {
        if (! str_starts_with($raw, "\xFF\xD8") || ! function_exists('exif_read_data')) {
            return $img;
        }
        $file = fopen('php://memory', 'r+b');
        fwrite($file, $raw);
        rewind($file);
        $angle = [3 => 180, 6 => -90, 8 => 90][(int) (@exif_read_data($file)['Orientation'] ?? 1)] ?? 0;
        fclose($file);

        return $angle ? (imagerotate($img, $angle, 0) ?: $img) : $img;
    }

    /**
     * Já foram STRIKES recusas por este motivo na última hora? O limite dele afrouxa. A conta zera com a foto aceita.
     */
    protected function insisted(string $strikes): bool
    {
        return (int) Cache::get($strikes, 0) >= self::STRIKES;
    }

    /**
     * Chance (0 a 1) de haver um documento pessoal na foto. $whole: a foto inteira da câmera do WhatsApp, onde ele pode estar
     * longe; sem o mínimo nela toda, vale o meio, mais de perto.
     */
    protected function documentScore(GdImage $img, bool $whole, float $min): float
    {
        $score = $this->documents->score($img);
        if ($whole && $score < $min) {
            [$w, $h] = [(int) (imagesx($img) * self::WHOLE_CENTER), (int) (imagesy($img) * self::WHOLE_CENTER)];
            $center = imagecrop($img, ['x' => intdiv(imagesx($img) - $w, 2), 'y' => intdiv(imagesy($img) - $h, 2), 'width' => $w, 'height' => $h]);
            $score = $center ? max($score, $this->documents->score($center)) : $score;
        }

        return round($score, 3);
    }

    /** O outro lado já foi aceito pelo limite cheio: ali há um documento, e este lado pode ser o verso quase em branco dele. */
    protected function otherSideProved(Recipient $r, string $side): bool
    {
        $other = $r->identityDocuments()->whereIn('side', IdentityDocument::DOCUMENT_SIDES)->where('side', '!=', $side)->first();

        return ($other?->analysis['quality']['document'] ?? 0) >= self::DOCUMENT_MIN;
    }

    /**
     * Confere e guarda a selfie com o documento (substitui a anterior). A página manda o quadro da câmera frontal sem
     * espelhar (o texto do documento fica legível), recortado em volta das molduras do rosto e do documento, e a
     * posição das molduras em `guides` (frações da foto): elas só dizem onde procurar o documento; o servidor confere
     * tudo de novo.
     *
     * @param  array<string, mixed>  $client
     * @return array{accepted: bool, side: string, message: string, reason?: string, captured_at?: string}
     */
    public function captureSelfie(Recipient $r, UploadedFile $file, array $client = []): array
    {
        $side = 'selfie';
        $key = "identity-capture:{$r->id}";
        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            return $this->reject($r, $side, 'Muitas tentativas seguidas. Tente de novo em '.max(1, (int) ceil(RateLimiter::availableIn($key) / 60)).' min.', 'rate_limit', log: false);
        }
        RateLimiter::hit($key, 3600);
        if (! $this->selfieAvailable()) {
            return ['accepted' => false, 'side' => $side, 'message' => 'A verificação da selfie está indisponível no momento. Tente de novo mais tarde.', 'reason' => 'unavailable'];
        }

        $raw = (string) @file_get_contents($file->getRealPath());
        $img = Raster::open($raw);
        if (! $img) {
            return $this->reject($r, $side, 'Não conseguimos ler a foto. Tente de novo.', 'unreadable');
        }
        [$w, $h] = [imagesx($img), imagesy($img)];
        if (min($w, $h) < self::SELFIE_MIN_SIDE) {
            return $this->reject($r, $side, 'A foto ficou pequena. Tire a selfie de novo pela câmera desta página.', 'small');
        }
        if ($w / $h < 0.45 || $w / $h > 2.4) {
            return $this->reject($r, $side, 'Tire a selfie pela câmera desta página, com o rosto e o documento nas molduras.', 'ratio');
        }
        if (max($w, $h) > self::MAX_WIDTH) {
            $img = imagescale($img, $w >= $h ? self::MAX_WIDTH : (int) round($w * self::MAX_WIDTH / $h), -1, IMG_BICUBIC) ?: $img;
            [$w, $h] = [imagesx($img), imagesy($img)];
        }

        $quality = $this->analyzer->analyze($img) + ['blur' => $this->analyzer->blur($img)];
        if ($quality['light'] < self::LIGHT_MIN) {
            return $this->reject($r, $side, 'A foto ficou escura. Fique de frente para uma janela ou lâmpada e tente de novo.', 'dark', $quality);
        }
        $hint = $this->hintRect($client['guides']['card'] ?? null, $w, $h);
        [$face, $frame] = [null, $hint];
        foreach ($this->faceSearches($img, $quality['light']) as $found) {
            [$face, $frame] = $this->person($found, $hint, $w);
            if ($face) {
                break;
            }
        }
        if (! $face) {
            // Nem o rosto nem o documento: uma mensagem só, para a pessoa não corrigir um e voltar pelo outro.
            $card = $hint ? $this->findCard($img, null, $hint, self::CARD_MIN_SCORE) : null;
            if ($card && ! $card['present']) {
                return $this->reject($r, $side, 'Não identificamos seu rosto nem o documento: a foto não ficou boa. Encaixe os dois nas molduras e tente de novo.', 'no_face_no_document', $quality + ['card' => $card]);
            }

            return $this->reject($r, $side, 'Não identificamos seu rosto: a foto não ficou boa. Encaixe o rosto na moldura oval e tente de novo.', 'no_face', $quality + ($card ? ['card' => $card] : []));
        }
        $faceInfo = $this->faceInfo($img, $face) + ['ratio' => round($face['size'] / $w, 3)];
        if ($face['size'] < $w * self::SELFIE_FACE_MIN) {
            return $this->reject($r, $side, 'Seu rosto ficou pequeno na foto. Aproxime o celular até o rosto preencher a moldura oval e tente de novo.', 'face_small', $quality + ['face' => $faceInfo]);
        }
        if ($faceInfo['brightness'] < self::SELFIE_FACE_LIGHT_MIN) {
            return $this->reject($r, $side, 'Seu rosto ficou escuro na foto. Procure um lugar mais iluminado, com a luz à sua frente, e tente de novo.', 'face_dark', $quality + ['face' => $faceInfo]);
        }
        [$blurred, $missing] = ["identity-blur:{$r->id}:{$side}", "identity-selfie-card:{$r->id}"];
        if ($quality['sharpness'] < self::SELFIE_SHARPNESS_MIN && $quality['blur'] > self::SELFIE_BLUR_MAX && ! $this->insisted($blurred)) {
            return $this->reject($r, $side, 'A foto ficou tremida ou fora de foco. Segure o celular firme e tente de novo.', 'blur', $quality + ['face' => $faceInfo], strikes: $blurred);
        }

        $card = $this->findCard($img, $face, $frame, $this->insisted($missing) ? self::CARD_MIN_SCORE_RELAXED : self::CARD_MIN_SCORE);
        if (! $card['present'] && ($zone = imagecrop($img, $card['zone']))) {
            // Sem as bordas do cartão nem a foto do titular, vale o documento que a rede da forma Documento pessoal vê ali.
            $card['document'] = round($this->documents->score($zone), 3);
            $card['present'] = $card['document'] >= self::DOCUMENT_MIN;
        }
        if (! $card['present']) {
            return $this->reject($r, $side, 'Não identificamos o documento: a foto não ficou boa. Segure-o inteiro na moldura ao lado do rosto e tente de novo.', 'no_document', $quality + ['face' => $faceInfo, 'card' => $card], strikes: $missing);
        }

        $result = $this->store($r, $side, $img, $quality, ['source' => 'camera'] + $client, ['face' => $faceInfo, 'card' => $card]);
        Cache::forget($blurred);
        Cache::forget($missing);

        return $result;
    }

    /**
     * Rostos achados na foto, uma busca de cada vez, até uma servir. Depois da comum, a foto como a página a vê (espelhada e
     * menor), para o rosto que deixou a moldura verde não sumir aqui; e, com pouca luz, clareada até a luz normal: a pele
     * escura some para o detector antes da clara.
     *
     * @return iterable<list<array{x: float, y: float, size: float, score: float}>>
     */
    protected function faceSearches(GdImage $img, int $light): iterable
    {
        yield $this->faces->detect($img);
        imageflip($img, IMG_FLIP_HORIZONTAL);
        $mirrored = $this->faces->detect($img, FaceDetector::PAGE_WIDTH);
        imageflip($img, IMG_FLIP_HORIZONTAL);
        yield array_map(fn (array $f) => array_replace($f, ['x' => imagesx($img) - $f['x']]), $mirrored);
        if ($light < 200) {
            yield $this->faces->detect($img, gain: 230 / $light);
        }
    }

    /**
     * O rosto da pessoa, entre os achados, e a moldura do documento que vale para ele. A foto do titular impressa no
     * documento também é um rosto: o da pessoa é o maior fora da moldura. Com rosto e documento em lados trocados, um rosto
     * grande dentro dela é o da pessoa; a moldura deixa de valer e o documento é procurado dos dois lados do rosto.
     *
     * @param  list<array{x: float, y: float, size: float, score: float}>  $found
     * @param  array{x: float, y: float, w: float, h: float}|null  $hint
     * @return array{0: array{x: float, y: float, size: float, score: float}|null, 1: array{x: float, y: float, w: float, h: float}|null}
     */
    protected function person(array $found, ?array $hint, int $w): array
    {
        $found = collect($found);
        $face = $found->first(fn ($f) => ! $hint || ! $this->within($f['x'], $f['y'], $hint));
        if ((! $face || $face['size'] < $w * self::SELFIE_FACE_MIN) && ($swapped = $found->first(fn ($f) => $f['size'] >= $w * self::SELFIE_FACE_IN_CARD))) {
            return [$swapped, null];
        }

        return [$face, $hint];
    }

    /**
     * Luz e posição do rosto: luminosidade média do quadrado do rosto e o centro e o tamanho em frações da foto.
     *
     * @param  array{x: float, y: float, size: float, score: float}  $face
     * @return array{x: float, y: float, size: float, score: float, brightness: float}
     */
    protected function faceInfo(GdImage $img, array $face): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $box = $this->clampRect(['x' => $face['x'] - $face['size'] * 0.35, 'y' => $face['y'] - $face['size'] * 0.35, 'w' => $face['size'] * 0.7, 'h' => $face['size'] * 0.7], $w, $h);
        $crop = imagecrop($img, $box);
        $l = $crop ? $this->analyzer->luma($crop, 64)['l'] : [];

        return [
            'x' => round($face['x'] / $w, 3),
            'y' => round($face['y'] / $h, 3),
            'size' => round($face['size'] / $w, 3),
            'score' => $face['score'],
            'brightness' => $l ? round(array_sum($l) / count($l), 1) : 0.0,
        ];
    }

    /**
     * Documento junto do rosto: na moldura informada pela página ou, sem ela, dos dois lados do rosto. Conta como
     * documento o retângulo de um cartão com ao menos $minScore (CardFinder) ou a foto do titular impressa nele (um rosto
     * pequeno na área do documento).
     *
     * @param  array{x: float, y: float, size: float, score: float}|null  $face  null quando o rosto não foi achado
     * @param  array{x: float, y: float, w: float, h: float}|null  $hint  moldura do documento informada pela página, em pixels
     * @return array{present: bool, zone: array{x: int, y: int, width: int, height: int}, score: float|null, sides: list<float>, angle: int|null, photo: bool, source: string}
     */
    protected function findCard(GdImage $img, ?array $face, ?array $hint, float $minScore): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $frames = $hint ? ['guide' => $hint] : [];
        if (! $hint && $face) {
            // Sem a moldura, um cartão do tamanho esperado (cerca de 85% da largura do rosto) de cada lado do rosto.
            [$cw, $ch] = [0.85 * $face['size'], 0.54 * $face['size']];
            foreach (['left' => -1, 'right' => 1] as $name => $dir) {
                $frames[$name] = ['x' => $face['x'] + $dir * 1.05 * $face['size'] - $cw / 2, 'y' => $face['y'] + 0.15 * $face['size'] - $ch / 2, 'w' => $cw, 'h' => $ch];
            }
        }
        $best = null;
        foreach ($frames as $source => $frame) {
            // A moldura com folga de 12% e, para a foto do titular, também com os 6% em que a página a procura.
            [$zone, $tight] = array_map(fn (float $m) => $this->clampRect(['x' => $frame['x'] - $frame['w'] * $m, 'y' => $frame['y'] - $frame['h'] * $m, 'w' => $frame['w'] * (1 + 2 * $m), 'h' => $frame['h'] * (1 + 2 * $m)], $w, $h), [0.12, 0.06]);
            if ($zone['width'] < 60 || $zone['height'] < 40) {
                continue;
            }
            $found = $this->cards->find($img, $frame);
            $candidate = [
                'present' => $found && $found['score'] >= $minScore,
                'zone' => $zone, 'score' => $found['score'] ?? null, 'sides' => $found['sides'] ?? [], 'angle' => $found['angle'] ?? null, 'photo' => false, 'source' => $source,
            ];
            foreach ($candidate['present'] ? [] : [$zone, $tight] as $area) {
                // A foto do titular impressa no documento é um rosto pequeno, fora do rosto da pessoa.
                $limit = 0.7 * ($face['size'] ?? $frame['w']);
                $candidate['photo'] = $candidate['present'] = ($crop = imagecrop($img, $area)) && collect($this->faces->detect($crop))
                    ->contains(fn ($f) => $f['size'] < $limit && ! ($face && $this->inside($f['x'] + $area['x'], $f['y'] + $area['y'], $face)));
                if ($candidate['present']) {
                    break;
                }
            }
            if ($candidate['present']) {
                return $candidate;
            }
            if (! $best || $candidate['score'] > $best['score']) {
                $best = $candidate;
            }
        }

        return $best ?? ['present' => false, 'zone' => $this->clampRect(['x' => 0, 'y' => 0, 'w' => $w, 'h' => $h], $w, $h), 'score' => null, 'sides' => [], 'angle' => null, 'photo' => false, 'source' => 'none'];
    }

    /**
     * Moldura do documento informada pela página ([x, y, largura, altura] em frações da foto), em pixels; null quando
     * falta ou não é plausível (a página só diz onde procurar: o servidor confere o que há lá).
     *
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    protected function hintRect(mixed $hint, int $w, int $h): ?array
    {
        if (! is_array($hint) || count($hint) !== 4 || ! array_is_list($hint) || ! collect($hint)->every(fn ($v) => is_numeric($v))) {
            return null;
        }
        [$x, $y, $gw, $gh] = array_map('floatval', $hint);
        if ($x < -0.05 || $y < -0.05 || $x + $gw > 1.05 || $y + $gh > 1.05 || $gw < 0.12 || $gh < 0.06) {
            return null;
        }

        return ['x' => $x * $w, 'y' => $y * $h, 'w' => $gw * $w, 'h' => $gh * $h];
    }

    /** @param  array{x: float, y: float, w: float, h: float}  $r */
    protected function within(float $x, float $y, array $r): bool
    {
        return $x >= $r['x'] && $x <= $r['x'] + $r['w'] && $y >= $r['y'] && $y <= $r['y'] + $r['h'];
    }

    /** O ponto está dentro do quadrado do rosto? */
    protected function inside(float $x, float $y, array $face): bool
    {
        return abs($x - $face['x']) < $face['size'] / 2 && abs($y - $face['y']) < $face['size'] / 2;
    }

    /**
     * @param  array{x: float, y: float, w: float, h: float}  $r
     * @return array{x: int, y: int, width: int, height: int}
     */
    protected function clampRect(array $r, int $w, int $h): array
    {
        $x = (int) max(0, floor($r['x']));
        $y = (int) max(0, floor($r['y']));
        $x2 = (int) min($w, ceil($r['x'] + $r['w']));
        $y2 = (int) min($h, ceil($r['y'] + $r['h']));

        return ['x' => $x, 'y' => $y, 'width' => max(1, $x2 - $x), 'height' => max(1, $y2 - $y)];
    }

    /** Conteúdo (JPEG) de uma foto guardada. */
    public function read(IdentityDocument $doc): string
    {
        return Crypt::decryptString($this->storage->get($doc->path));
    }

    /**
     * Remove as fotos do signatário (correção que troca a forma de autenticação, reinicia ou retira o destinatário). O
     * arquivo só sai depois do commit de quem chamou: se a transação for desfeita, o registro volta com a foto (sem
     * isso, a trilha da conclusão tentaria ler um arquivo apagado e o envelope não concluiria).
     */
    public function forget(Recipient $r): void
    {
        foreach ($r->identityDocuments()->get() as $doc) {
            $doc->delete();
            DB::afterCommit(fn () => $this->storage->delete($doc->path));
        }
    }

    /**
     * Fotos de quem não assinou, depois de UNSIGNED_DAYS da recusa, da anulação ou do vencimento do envelope (23/12/2026). As de quem
     * assinou nunca saem, nem num envelope que não concluiu. O arquivo sai antes do registro: com o armazenamento fora do ar, a foto
     * continua no envelope e a rotina tenta na noite seguinte. A trilha não muda.
     *
     * @return array{erased: int, left: int} quantas saíram agora e quantas ainda faltam
     */
    public function forgetUnsigned(int $limit): array
    {
        $due = fn () => IdentityDocument::query()
            ->whereHas('recipient', fn (Builder $r) => $r->whereNull('signed_at')->whereNotIn('status', ['signed', 'completed']))
            ->whereHas('envelope', fn (Builder $e) => $e->withoutGlobalScopes()->whereIn('status', ['declined', 'voided', 'expired'])
                ->whereRaw('coalesce(status_changed_at, updated_at) < ?', [now()->subDays(self::UNSIGNED_DAYS)->toDateTimeString()]));
        $erased = 0;
        foreach ($due()->orderBy('id')->limit($limit)->get(['id', 'path']) as $doc) {
            if (! $this->storage->delete($doc->path)) {
                break;
            }
            $erased += (int) $doc->delete();
        }

        return ['erased' => $erased, 'left' => $due()->count()];
    }

    /** Links de teste (SigningTestLinks): sem as fotos, as tentativas e as recusas já contadas, como na primeira visita. */
    public function restart(Recipient $r): void
    {
        $this->forget($r);
        RateLimiter::clear("identity-capture:{$r->id}");
        Cache::forget("identity-selfie-card:{$r->id}");
        foreach (array_keys(IdentityDocument::SIDES) as $side) {
            Cache::forget("identity-blur:{$r->id}:{$side}");
            Cache::forget("identity-document:{$r->id}:{$side}");
        }
    }

    /**
     * @param  array<string, mixed>  $quality
     * @param  array<string, mixed>  $client
     */
    protected function store(Recipient $r, string $side, GdImage $img, array $quality, array $client, array $extra = [], ?array $origin = null): array
    {
        // Reencodificada no servidor: nenhum metadado do arquivo enviado (EXIF, localização) é guardado.
        ob_start();
        imagejpeg($img, null, 90);
        $jpeg = (string) ob_get_clean();
        $sha = hash('sha256', $jpeg);
        $path = "envelopes/{$r->envelope->account_id}/{$r->envelope_id}/identity/{$r->id}-{$side}-".Str::random(12).'.jpg.enc';
        $this->storage->put($path, Crypt::encryptString($jpeg));
        $request = request();
        $analysis = [
            'quality' => $quality,
            'capture' => collect($client)->only(['source', 'auto', 'camera', 'facing', 'video', 'crop', 'metrics', 'attempt', 'device', 'guides', 'mirrored', 'layout'])->all(),
        ] + $extra;

        try {
            // Com o envelope travado e a pessoa ainda na vez dela: a foto que estava em conferência quando ela assinou em outro
            // aparelho não troca a da assinatura. Duas fotos do mesmo lado ao mesmo tempo (computador e celular, ou dois
            // toques) entram uma depois da outra, e a segunda substitui a primeira.
            [$doc, $old] = app(SigningService::class)->whileSigning($r, function () use ($r, $side, $path, $sha, $img, $jpeg, $analysis, $request, $origin) {
                $old = $r->identityDocuments()->where('side', $side)->first();
                $old?->delete();
                $doc = $r->identityDocuments()->create([
                    'envelope_id' => $r->envelope_id,
                    'side' => $side,
                    'document_type' => IdentityDocument::TYPE,
                    'path' => $path,
                    'sha256' => $sha,
                    'width' => imagesx($img),
                    'height' => imagesy($img),
                    'bytes' => strlen($jpeg),
                    'analysis' => $analysis,
                    'ip' => $origin ? ($origin['ip'] ?? null) : $request?->ip(),
                    'user_agent' => substr((string) ($origin ? ($origin['user_agent'] ?? '') : $request?->userAgent()), 0, 1000),
                ]);
                $what = match ($side) {
                    'back' => "Verso do documento pessoal de {$r->name} fotografado",
                    'selfie' => "Selfie de {$r->name} com o documento pessoal tirada",
                    default => "Frente do documento pessoal de {$r->name} fotografada",
                };
                $this->audit->log($r->envelope, 'identity_document_captured', "{$what} pela {$doc->cameraLabel()}".($side === 'selfie' ? ', com o rosto detectado e o documento ao lado' : ''), $r, ['side' => $side], $sha);

                return [$doc, $old];
            });
        } catch (\Throwable $ex) {
            $this->storage->delete($path);

            throw $ex;
        }
        if ($old) {
            $this->storage->delete($old->path);
        }

        return [
            'accepted' => true,
            'side' => $side,
            'message' => match ($side) {
                'front' => 'Frente reconhecida.', 'back' => 'Verso reconhecido.', default => 'Selfie aceita.'
            },
            'captured_at' => $doc->created_at?->toIso8601String(),
        ];
    }

    /**
     * Foto recusada: nada é guardado e a trilha do envelope não muda (as tentativas não são prova de nada). O log do
     * app registra só as medidas, sem imagem, para ajustar os limites com fotos reais. $strikes: a conta de
     * recusas deste motivo (insisted).
     *
     * @param  array<string, mixed>  $details
     */
    protected function reject(Recipient $r, string $side, string $message, string $reason, array $details = [], bool $log = true, ?string $strikes = null): array
    {
        if ($strikes) {
            Cache::put($strikes, (int) Cache::get($strikes, 0) + 1, now()->addHour());
        }
        if ($log) {
            Log::warning('Documento pessoal recusado na assinatura.', ['recipient' => $r->id, 'side' => $side, 'reason' => $reason]
                + collect($details)->only(['light', 'brightness', 'contrast', 'sharpness', 'glare', 'density', 'document', 'document_min', 'blur', 'blur_max', 'face', 'card'])->all());
        }

        return ['accepted' => false, 'side' => $side, 'message' => $message, 'reason' => $reason];
    }
}
