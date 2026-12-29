<?php

namespace Tests\Concerns;

use App\Services\Identity\DocumentDetector;
use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Fotos de tests/Fixtures/camera, desenhadas, com pessoas e documentos fictícios. O servidor procura um documento pessoal de
 * verdade na foto (DocumentDetector): retângulos e linhas quaisquer não passam por um.
 */
trait DocumentPhotos
{
    /** Como o navegador envia: "documento_frente", "documento_verso", "carteira_vacinacao", "teclado"… */
    protected function cameraPhoto(string $name = 'documento_frente'): UploadedFile
    {
        return new UploadedFile(base_path("tests/Fixtures/camera/{$name}.jpg"), "{$name}.jpg", 'image/jpeg', null, true);
    }

    /** No lugar da rede, estas chances de haver um documento, uma por busca; a última se repete. */
    protected function detecting(float ...$chances): void
    {
        $this->app->instance(DocumentDetector::class, new class($chances) extends DocumentDetector
        {
            /** @param  list<float>  $chances */
            public function __construct(protected array $chances) {}

            public function score(GdImage $img): float
            {
                return count($this->chances) > 1 ? array_shift($this->chances) : $this->chances[0];
            }
        });
    }
}
