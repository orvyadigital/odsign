<?php

namespace App\Services\Identity;

use GdImage;

/**
 * Diz se há um documento pessoal na foto: RG, CIN, CNH, passaporte, carteira de trabalho, de conselho ou de vacinação,
 * qualquer um, de frente ou de verso, com ou sem a foto da pessoa. Não diz qual é, não lê nada dele nem confere se é
 * verdadeiro.
 *
 * É uma rede convolucional pequena (LCNet 0,5; Cui et al., 2021; 271 mil pesos em resources/identity/docnet.bin), treinada
 * para esta única pergunta e executada aqui em PHP puro, como o FaceDetector: sem extensão nem serviço externo, a foto não
 * sai do servidor. Origem dos pesos e medições em resources/identity/README.md e docs/modulos/auth-document.md.
 */
class DocumentDetector
{
    /** Lados da foto na rede: deitada, 192 × 128; em pé, 128 × 192. */
    public const LONG = 192;

    public const SHORT = 128;

    /**
     * Exposição: a foto escura é clareada, só para a rede, até o ponto claro dela (percentil 97 da luz) chegar aqui, no
     * máximo GAIN_MAX vezes. É a conta do treino.
     */
    public const LIGHT = 230;

    public const GAIN_MAX = 4;

    /** Média e desvio de cada cor (0 a 1) nas fotos em que a rede aprendeu a ver. */
    protected const COLORS = [[0.485, 0.229], [0.456, 0.224], [0.406, 0.225]];

    /** Tipos de camada no arquivo dos pesos. */
    protected const FIRST = 0;

    protected const DEPTHWISE = 1;

    protected const POINTWISE = 2;

    protected const SQUEEZE = 3;

    protected const EXPAND = 4;

    protected const ANSWER = 5;

    /** @var list<array{kind: int, in: int, out: int, k: int, stride: int, w: list<float>, b: list<float>}>|null */
    protected static ?array $layers = null;

    public static function path(): string
    {
        return resource_path('identity/docnet.bin');
    }

    /** Chance (0 a 1) de haver um documento pessoal na foto. */
    public function score(GdImage $img): float
    {
        [$w, $h] = imagesx($img) >= imagesy($img) ? [self::LONG, self::SHORT] : [self::SHORT, self::LONG];
        $small = imagecreatetruecolor($w, $h);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img));
        $rgb = [[], [], []];
        $light = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($small, $x, $y);
                $rgb[0][] = $r = ($c >> 16) & 0xFF;
                $rgb[1][] = $g = ($c >> 8) & 0xFF;
                $rgb[2][] = $b = $c & 0xFF;
                $light[] = 0.299 * $r + 0.587 * $g + 0.114 * $b;
            }
        }
        sort($light);
        $gain = min(self::GAIN_MAX, max(1, self::LIGHT / max(1, $light[(int) (0.97 * (count($light) - 1))])));
        foreach (self::COLORS as $i => [$mean, $deviation]) {
            foreach ($rgb[$i] as $p => $v) {
                $rgb[$i][$p] = (min(255, $gain * $v) / 255 - $mean) / $deviation;
            }
        }

        return 1 / (1 + exp(-self::run($rgb, $h, $w)));
    }

    /**
     * A rede: uma convolução 3 × 3 que reduz a imagem à metade e 13 blocos (filtro por canal, seguido da mistura 1 × 1 dos
     * canais); nos dois últimos, os canais se pesam pela média deles. No fim, a média de cada canal vira uma resposta só.
     *
     * @param  list<list<float>>  $x  um canal por linha, cada um com a imagem linha a linha
     */
    protected static function run(array $x, int $h, int $w): float
    {
        $squeezed = [];
        foreach (self::layers() as $l) {
            switch ($l['kind']) {
                case self::FIRST:
                    $x = self::swish(self::first($x, $h, $w, $l));
                    [$h, $w] = [intdiv($h, 2), intdiv($w, 2)];
                    break;
                case self::DEPTHWISE:
                    $x = self::swish(self::depthwise($x, $h, $w, $l));
                    [$h, $w] = [intdiv($h, $l['stride']), intdiv($w, $l['stride'])];
                    break;
                case self::POINTWISE:
                    $x = self::swish(self::pointwise($x, $l));
                    break;
                case self::SQUEEZE:
                    $squeezed = array_map(fn (float $v) => max(0.0, $v), self::dense(self::means($x), $l));
                    break;
                case self::EXPAND:
                    foreach (self::dense($squeezed, $l) as $c => $weight) {
                        $weight = max(0.0, min(1.0, ($weight + 3) / 6));
                        foreach ($x[$c] as $p => $v) {
                            $x[$c][$p] = $v * $weight;
                        }
                    }
                    break;
            }
        }

        return self::dense(self::means($x), $l)[0];
    }

    /** Convolução 3 × 3 de passo 2 sobre os três canais de cor. */
    protected static function first(array $x, int $h, int $w, array $l): array
    {
        $pw = $w + 2;
        $x = array_map(fn (array $channel) => self::pad($channel, $h, $w, 1), $x);
        $out = [];
        for ($o = 0; $o < $l['out']; $o++) {
            $sum = array_fill(0, intdiv($h, 2) * intdiv($w, 2), $l['b'][$o]);
            foreach ($x as $c => $a) {
                [$k0, $k1, $k2, $k3, $k4, $k5, $k6, $k7, $k8] = array_slice($l['w'], ($o * 3 + $c) * 9, 9);
                $q = 0;
                for ($y = 0; $y < $h; $y += 2) {
                    $p = $y * $pw;
                    for ($end = $p + $w; $p < $end; $p += 2, $q++) {
                        $m = $p + $pw;
                        $d = $m + $pw;
                        $sum[$q] += $k0 * $a[$p] + $k1 * $a[$p + 1] + $k2 * $a[$p + 2]
                            + $k3 * $a[$m] + $k4 * $a[$m + 1] + $k5 * $a[$m + 2]
                            + $k6 * $a[$d] + $k7 * $a[$d + 1] + $k8 * $a[$d + 2];
                    }
                }
            }
            $out[] = $sum;
        }

        return $out;
    }

    /** Um filtro 3 × 3 ou 5 × 5 para cada canal. As contas ficam abertas, sem laço: é o que deixa a rede rápida em PHP. */
    protected static function depthwise(array $x, int $h, int $w, array $l): array
    {
        ['k' => $k, 'stride' => $s] = $l;
        $r = intdiv($k, 2);
        $pw = $w + 2 * $r;
        $out = [];
        foreach ($x as $c => $a) {
            $a = self::pad($a, $h, $w, $r);
            $bias = $l['b'][$c];
            $f = array_slice($l['w'], $c * $k * $k, $k * $k);
            $channel = [];
            if ($k === 3) {
                [$k0, $k1, $k2, $k3, $k4, $k5, $k6, $k7, $k8] = $f;
                for ($y = 0; $y < $h; $y += $s) {
                    $p = $y * $pw;
                    for ($end = $p + $w; $p < $end; $p += $s) {
                        $m = $p + $pw;
                        $d = $m + $pw;
                        $channel[] = $bias + $k0 * $a[$p] + $k1 * $a[$p + 1] + $k2 * $a[$p + 2]
                            + $k3 * $a[$m] + $k4 * $a[$m + 1] + $k5 * $a[$m + 2]
                            + $k6 * $a[$d] + $k7 * $a[$d + 1] + $k8 * $a[$d + 2];
                    }
                }
            } else {
                [$k0, $k1, $k2, $k3, $k4, $k5, $k6, $k7, $k8, $k9, $k10, $k11, $k12, $k13, $k14, $k15, $k16, $k17, $k18, $k19, $k20, $k21, $k22, $k23, $k24] = $f;
                for ($y = 0; $y < $h; $y += $s) {
                    $p = $y * $pw;
                    for ($end = $p + $w; $p < $end; $p += $s) {
                        $q = $p + $pw;
                        $m = $q + $pw;
                        $d = $m + $pw;
                        $e = $d + $pw;
                        $channel[] = $bias + $k0 * $a[$p] + $k1 * $a[$p + 1] + $k2 * $a[$p + 2] + $k3 * $a[$p + 3] + $k4 * $a[$p + 4]
                            + $k5 * $a[$q] + $k6 * $a[$q + 1] + $k7 * $a[$q + 2] + $k8 * $a[$q + 3] + $k9 * $a[$q + 4]
                            + $k10 * $a[$m] + $k11 * $a[$m + 1] + $k12 * $a[$m + 2] + $k13 * $a[$m + 3] + $k14 * $a[$m + 4]
                            + $k15 * $a[$d] + $k16 * $a[$d + 1] + $k17 * $a[$d + 2] + $k18 * $a[$d + 3] + $k19 * $a[$d + 4]
                            + $k20 * $a[$e] + $k21 * $a[$e + 1] + $k22 * $a[$e + 2] + $k23 * $a[$e + 3] + $k24 * $a[$e + 4];
                    }
                }
            }
            $out[] = $channel;
        }

        return $out;
    }

    /** Convolução 1 × 1: cada canal de saída é a soma pesada de todos os de entrada (sempre múltiplos de 8). */
    protected static function pointwise(array $x, array $l): array
    {
        ['in' => $in, 'w' => $k] = $l;
        $size = count($x[0]);
        $out = [];
        for ($o = 0; $o < $l['out']; $o++) {
            $sum = array_fill(0, $size, $l['b'][$o]);
            for ($c = 0; $c < $in; $c += 8) {
                $i = $o * $in + $c;
                [$k0, $k1, $k2, $k3] = [$k[$i], $k[$i + 1], $k[$i + 2], $k[$i + 3]];
                [$k4, $k5, $k6, $k7] = [$k[$i + 4], $k[$i + 5], $k[$i + 6], $k[$i + 7]];
                [$x0, $x1, $x2, $x3] = [$x[$c], $x[$c + 1], $x[$c + 2], $x[$c + 3]];
                [$x4, $x5, $x6, $x7] = [$x[$c + 4], $x[$c + 5], $x[$c + 6], $x[$c + 7]];
                foreach ($sum as $p => $v) {
                    $sum[$p] = $v + $k0 * $x0[$p] + $k1 * $x1[$p] + $k2 * $x2[$p] + $k3 * $x3[$p]
                        + $k4 * $x4[$p] + $k5 * $x5[$p] + $k6 * $x6[$p] + $k7 * $x7[$p];
                }
            }
            $out[] = $sum;
        }

        return $out;
    }

    /** @return list<float> cada saída é a soma pesada de todas as entradas */
    protected static function dense(array $values, array $l): array
    {
        $out = [];
        for ($o = 0; $o < $l['out']; $o++) {
            $sum = $l['b'][$o];
            for ($c = 0, $i = $o * $l['in']; $c < $l['in']; $c++) {
                $sum += $l['w'][$i + $c] * $values[$c];
            }
            $out[] = $sum;
        }

        return $out;
    }

    /** @return list<float> a média de cada canal */
    protected static function means(array $x): array
    {
        return array_map(fn (array $channel) => array_sum($channel) / count($channel), $x);
    }

    /** Hard-swish, a função entre as camadas. */
    protected static function swish(array $x): array
    {
        foreach ($x as $c => $channel) {
            foreach ($channel as $p => $v) {
                $channel[$p] = $v <= -3.0 ? 0.0 : ($v >= 3.0 ? $v : $v * ($v + 3.0) / 6.0);
            }
            $x[$c] = $channel;
        }

        return $x;
    }

    /** O canal com uma borda de zeros de $r pontos. */
    protected static function pad(array $channel, int $h, int $w, int $r): array
    {
        $margin = array_fill(0, $r, 0.0);
        $edge = array_fill(0, $r * ($w + 2 * $r), 0.0);
        $out = $edge;
        for ($y = 0; $y < $h; $y++) {
            array_push($out, ...$margin, ...array_slice($channel, $y * $w, $w), ...$margin);
        }
        array_push($out, ...$edge);

        return $out;
    }

    /**
     * Pesos na ordem da rede: em cada camada, o tipo, os canais de entrada e de saída, o lado do filtro e o passo (int32),
     * os pesos e os termos constantes (float32), tudo little-endian.
     *
     * @return list<array{kind: int, in: int, out: int, k: int, stride: int, w: list<float>, b: list<float>}>
     */
    protected static function layers(): array
    {
        if (self::$layers === null) {
            $bytes = (string) file_get_contents(self::path());
            $layers = [];
            for ($p = 0; $p < strlen($bytes);) {
                $l = unpack('Vkind/Vin/Vout/Vk/Vstride', $bytes, $p);
                // No filtro por canal, cada saída vem de uma entrada só, e o arquivo já traz 1 ali.
                $n = $l['in'] * $l['out'] * $l['k'] ** 2;
                $values = array_values(unpack('g'.($n + $l['out']), $bytes, $p + 20));
                $layers[] = $l + ['w' => array_slice($values, 0, $n), 'b' => array_slice($values, $n)];
                $p += 20 + 4 * ($n + $l['out']);
            }
            self::$layers = $layers;
        }

        return self::$layers;
    }
}
