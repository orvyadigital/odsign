<?php

namespace App\Support;

use php_user_filter;

/**
 * Destino para a resposta de um servidor de fora: guarda só os primeiros bytes e descarta o resto à medida que chega, sem
 * passar pela memória nem pelo disco. Quem escreve não percebe o corte: um destino que aceitasse menos do que recebeu faria o
 * cURL encerrar o pedido com erro.
 */
class CappedStream extends php_user_filter
{
    protected const FILTER = 'odsign.capped';

    protected int $kept = 0;

    /** @return resource para a opção `sink` do cliente HTTP */
    public static function open(int $bytes)
    {
        if (! in_array(self::FILTER, stream_get_filters(), true)) {
            stream_filter_register(self::FILTER, self::class);
        }
        $stream = fopen('php://memory', 'w+');
        stream_filter_append($stream, self::FILTER, STREAM_FILTER_WRITE, $bytes);

        return $stream;
    }

    /**
     * @param  resource  $in
     * @param  resource  $out
     * @param  int  $consumed
     */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            $consumed += $bucket->datalen;
            $data = substr($bucket->data, 0, max(0, (int) $this->params - $this->kept));
            if ($data !== '') {
                $this->kept += strlen($data);
                $bucket->data = $data;
                stream_bucket_append($out, $bucket);
            }
        }

        return PSFS_PASS_ON;
    }
}
