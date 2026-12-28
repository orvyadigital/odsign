<?php

namespace App\Services\Pdf;

use RuntimeException;

/** O documento passa do teto de páginas (config limits.pdf_pages): a mensagem é para quem envia. */
class TooManyPages extends RuntimeException
{
    public function __construct(int $limit)
    {
        parent::__construct('tem mais de '.number_format($limit, 0, ',', '.').' páginas. Divida em mais de um documento.');
    }
}
