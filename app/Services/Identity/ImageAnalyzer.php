<?php

namespace App\Services\Identity;

use GdImage;

/**
 * Medidas da foto do documento pessoal e da selfie (GD, sem dependências): luminosidade, contraste, nitidez, reflexo,
 * densidade de bordas e o desfoque (`blur`). São as da análise ao vivo no navegador (resources/js/lib/idCapture.ts), que
 * pinta a moldura de verde com a imagem em foco (a foto só sai pelo botão); aqui são refeitas sobre a imagem recebida, sem
 * confiar no que o navegador informou. Se há um documento na foto, quem diz é o DocumentDetector.
 */
final class ImageAnalyzer
{
    /** Largura da versão reduzida usada nas medidas (a mesma do navegador). */
    public const WIDTH = 360;

    /** Largura do recorte na medida do desfoque (a mesma do navegador: BLUR_WIDTH em idCapture.ts). */
    public const BLUR_WIDTH = 480;

    /** Tamanho da média que borra a foto de novo na medida do desfoque (o padrão do skimage.measure.blur_effect). */
    public const BLUR_FILTER = 11;

    /**
     * A luz (`light`) é o ponto claro da foto (percentil 97), e não a média: um documento preto com boa luz não é uma foto
     * escura. A página mede o mesmo recorte com a mesma conta (`measureShot` em idCapture.ts): mudou aqui, mude lá.
     *
     * @return array{light: int, brightness: float, contrast: float, sharpness: float, glare: float, density: float}
     */
    public function analyze(GdImage $img): array
    {
        ['w' => $w, 'h' => $h, 'l' => $l] = $this->luma($img);
        // Área interna: sem as faixas das margens (fundo e bordas do cartão).
        $x0 = max(1, (int) ($w * 0.12));
        $x1 = min($w - 2, (int) ($w * 0.88));
        $y0 = max(1, (int) ($h * 0.15));
        $y1 = min($h - 2, (int) ($h * 0.85));
        $n = 0;
        $sum = 0;
        $sq = 0;
        $glare = 0;
        $edges = 0;
        $lap = 0;
        $lapSq = 0;
        $levels = array_fill(0, 256, 0);
        for ($y = $y0; $y < $y1; $y++) {
            $row = $y * $w;
            for ($x = $x0; $x < $x1; $x++) {
                $v = $l[$row + $x];
                $levels[$v]++;
                $n++;
                $sum += $v;
                $sq += $v * $v;
                if ($v >= 250) {
                    $glare++;
                }
                $left = $l[$row + $x - 1];
                $right = $l[$row + $x + 1];
                $up = $l[$row - $w + $x];
                $down = $l[$row + $w + $x];
                if (abs($right - $left) + abs($down - $up) > 48) {
                    $edges++;
                }
                $lv = 4 * $v - $left - $right - $up - $down;
                $lap += $lv;
                $lapSq += $lv * $lv;
            }
        }
        $n = max(1, $n);
        $mean = $sum / $n;
        $lapMean = $lap / $n;
        $light = 255;
        for ($above = $levels[$light]; $light > 0 && $above <= $n * 0.03;) {
            $above += $levels[--$light];
        }

        return [
            'light' => $light,
            'brightness' => round($mean, 1),
            'contrast' => round(sqrt(max(0, $sq / $n - $mean * $mean)), 1),
            'sharpness' => round(max(0, $lapSq / $n - $lapMean * $lapMean), 1),
            'glare' => round($glare / $n, 4),
            'density' => round($edges / $n, 4),
        ];
    }

    /**
     * Luminância (0–255) da imagem reduzida para WIDTH de largura, linha a linha.
     *
     * @return array{w: int, h: int, l: list<int>}
     */
    public function luma(GdImage $img, int $width = self::WIDTH): array
    {
        // Imagem muito estreita não cresce sem fim: a altura para em 4 larguras, bem além de qualquer foto de documento.
        $h = max(3, min(4 * $width, (int) round(imagesy($img) * $width / max(1, imagesx($img)))));
        $small = imagecreatetruecolor($width, $h);
        imagecopyresampled($small, $img, 0, 0, 0, 0, $width, $h, imagesx($img), imagesy($img));

        return ['w' => $width, 'h' => $h, 'l' => $this->pixels($small)];
    }

    /**
     * Desfoque da área interna (0 = nítida, 1 = toda borrada), pela métrica de Crété-Roffet et al. ("The blur effect",
     * SPIE 2007), a mesma do skimage.measure.blur_effect e da análise ao vivo (blurEffect em idCapture.ts): compara as
     * variações da foto com as de uma cópia borrada de novo (média de 11 px em cada direção). Na foto nítida, borrar de
     * novo apaga boa parte das variações; na já borrada (fora de foco ou tremida), quase nada muda. Por ser uma razão,
     * não depende de quanto texto o documento tem, ao contrário da variância do laplaciano (o verso claro da CNH, nítido,
     * tem bem menos detalhe que a frente). Medida na área interna do recorte reduzido a BLUR_WIDTH (sem ampliar a foto
     * menor que isso); vale a pior das duas direções (tremida é borrada numa direção só).
     */
    public function blur(GdImage $img): float
    {
        $sw = imagesx($img);
        $sh = imagesy($img);
        $w = min(self::BLUR_WIDTH, $sw);
        $h = max(8, (int) round($sh * $w / $sw));
        $x0 = max(1, (int) ($w * 0.12));
        $x1 = min($w - 2, (int) ($w * 0.88));
        $y0 = max(1, (int) ($h * 0.15));
        $y1 = min($h - 2, (int) ($h * 0.85));
        // Só a área interna, com folga para a média e o Sobel, reduzida à escala da medida.
        $m = intdiv(self::BLUR_FILTER, 2) + 2;
        $ax = max(0, $x0 - $m);
        $ay = max(0, $y0 - $m);
        $aw = min($w, $x1 + $m) - $ax;
        $ah = min($h, $y1 + $m) - $ay;
        $k = $sw / $w;
        $small = imagecreatetruecolor($aw, $ah);
        imagecopyresampled($small, $img, 0, 0, (int) round($ax * $k), (int) round($ay * $k), $aw, $ah, (int) round($aw * $k), (int) round($ah * $k));
        $l = $this->pixels($small);

        return round(max(
            $this->blurAlong($l, $aw, $ah, $x0 - $ax, $x1 - $ax, $y0 - $ay, $y1 - $ay, true),
            $this->blurAlong($l, $aw, $ah, $x0 - $ax, $x1 - $ax, $y0 - $ay, $y1 - $ay, false),
        ), 3);
    }

    /**
     * Desfoque numa direção: Sobel da foto (S) e da foto borrada de novo só nessa direção (B, média de BLUR_FILTER
     * px com a borda repetida); (ΣS − Σmax(0, S − B)) / ΣS na área [x0, x1) × [y0, y1).
     *
     * @param  list<int>  $l
     */
    protected function blurAlong(array $l, int $w, int $h, int $x0, int $x1, int $y0, int $y1, bool $alongX): float
    {
        $r = intdiv(self::BLUR_FILTER, 2);
        $n = 2 * $r + 1;
        $b = [];
        if ($alongX) {
            for ($y = $y0 - 1; $y <= $y1; $y++) {
                $row = $y * $w;
                $s = 0;
                for ($i = -$r; $i <= $r; $i++) {
                    $s += $l[$row + min($w - 1, max(0, $x0 - 1 + $i))];
                }
                for ($x = $x0 - 1; $x <= $x1; $x++) {
                    $b[$row + $x] = $s / $n;
                    $s += $l[$row + min($w - 1, $x + 1 + $r)] - $l[$row + max(0, $x - $r)];
                }
            }
        } else {
            for ($x = $x0 - 1; $x <= $x1; $x++) {
                $s = 0;
                for ($i = -$r; $i <= $r; $i++) {
                    $s += $l[min($h - 1, max(0, $y0 - 1 + $i)) * $w + $x];
                }
                for ($y = $y0 - 1; $y <= $y1; $y++) {
                    $b[$y * $w + $x] = $s / $n;
                    $s += $l[min($h - 1, $y + 1 + $r) * $w + $x] - $l[max(0, $y - $r) * $w + $x];
                }
            }
        }
        $m1 = 0.0;
        $m2 = 0.0;
        for ($y = $y0; $y < $y1; $y++) {
            for ($x = $x0; $x < $x1; $x++) {
                $i = $y * $w + $x;
                if ($alongX) {
                    $s = abs($l[$i - $w + 1] + 2 * $l[$i + 1] + $l[$i + $w + 1] - $l[$i - $w - 1] - 2 * $l[$i - 1] - $l[$i + $w - 1]);
                    $t = abs($b[$i - $w + 1] + 2 * $b[$i + 1] + $b[$i + $w + 1] - $b[$i - $w - 1] - 2 * $b[$i - 1] - $b[$i + $w - 1]);
                } else {
                    $s = abs($l[$i + $w - 1] + 2 * $l[$i + $w] + $l[$i + $w + 1] - $l[$i - $w - 1] - 2 * $l[$i - $w] - $l[$i - $w + 1]);
                    $t = abs($b[$i + $w - 1] + 2 * $b[$i + $w] + $b[$i + $w + 1] - $b[$i - $w - 1] - 2 * $b[$i - $w] - $b[$i - $w + 1]);
                }
                $m1 += $s;
                if ($s > $t) {
                    $m2 += $s - $t;
                }
            }
        }

        // Área lisa (sem nenhuma variação): nada a medir, conta como borrada.
        return $m1 > 0 ? ($m1 - $m2) / $m1 : 1.0;
    }

    /**
     * Luminância (0–255) de cada pixel, linha a linha.
     *
     * @return list<int>
     */
    protected function pixels(GdImage $img): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        $l = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($img, $x, $y);
                $l[] = (int) ((($c >> 16) & 0xFF) * 0.299 + (($c >> 8) & 0xFF) * 0.587 + ($c & 0xFF) * 0.114);
            }
        }

        return $l;
    }
}
