# Detecção de rosto e de documento nas fotos de quem assina

Os dois primeiros arquivos são lidos pela página (orientação ao vivo da selfie) e pelo servidor (conferência da foto recebida),
com a mesma conta dos dois lados: o Vite publica o primeiro com hash em `public/build/assets` e põe o segundo dentro do
JavaScript. O terceiro é só do servidor, depois da foto.

| Arquivo | O que é | Quem lê |
|---|---|---|
| `facenet.bin` | Pesos do detector de rosto YuNet | `app/Services/Identity/FaceDetector.php`, `resources/js/lib/faceDetect.ts` |
| `card-model.json` | Votação que diz se um retângulo parece um documento | `app/Services/Identity/CardFinder.php`, `resources/js/lib/cardFinder.ts` |
| `docnet.bin` | Pesos da rede que diz se há um documento pessoal na foto | `app/Services/Identity/DocumentDetector.php` |

Só dizem onde há um rosto e se há um documento: não reconhecem nem comparam pessoas, nem leem ou identificam o documento.
Medições e limites em `docs/modulos/auth-selfie.md` e `docs/modulos/auth-document.md`.

## `facenet.bin`

Pesos do **YuNet** (Wei Wu, Hanyang Peng e Shiqi Yu, "YuNet: A Tiny Millisecond-level Face Detector", 2023), tirados sem
alteração de `face_detection_yunet_2023mar.onnx` do OpenCV Zoo
(<https://huggingface.co/opencv/face_detection_yunet>, SHA-256
`8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4`), sem a saída dos pontos do rosto (olhos, nariz e
boca), que não é usada. 203.980 bytes, SHA-256 `0f75753ce60998459b5940db5debfc0d8ba544068f7edfe6c7e196ec5f88e9d3`.

Formato: as 47 convoluções na ordem da rede; em cada uma, canais de entrada, canais de saída e lado do filtro (int32), os
pesos e os termos constantes (float32), tudo little-endian. O resultado confere com o do OpenCV até a terceira casa.

## `card-model.json`

Feito aqui (22/12/2026): 80 árvores de até 3 níveis (gradient boosting), com `base`, `rate` e, em cada nó, `[medida, corte,
nó se menor ou igual, nó se maior]`; medida `-1` é uma folha, com o voto no lugar do corte. As medidas são as de
`CardFinder::features`, na ordem: mudar a ordem ou a conta delas exige calibrar de novo. Nenhuma imagem do conjunto de
calibração está no arquivo nem no repositório.

## `docnet.bin`

Feito aqui (28/12/2026), a partir da **LCNet 0,5** (Cui et al., "PP-LCNet: A Lightweight CPU Convolutional Neural Network",
2021) com os pesos `lcnet_050.ra2_in1k` do projeto timm (Ross Wightman,
<https://huggingface.co/timm/lcnet_050.ra2_in1k>, licença Apache 2.0), sem as camadas finais dela e com uma saída só: há ou não
um documento pessoal na foto. 271 mil pesos em 1.074.308 bytes, SHA-256
`94bacac4a2c1a3f3a91c532cc71ffc8c40c58a9f7004c453aa6030d1afaf8b15`.

**Formato:** uma camada depois da outra; em cada uma, tipo (0 a primeira convolução, 1 por canal, 2 de 1 × 1, 3 e 4 a atenção
por canal, 5 a resposta), canais de entrada, canais de saída, lado do filtro e passo (int32), os pesos e os termos constantes
(float32), tudo little-endian. As normalizações do treino já estão somadas aos pesos. A entrada é a foto reduzida a 192 × 128
(128 × 192 em pé), com a exposição de `DocumentDetector::score`; mudar o tamanho ou essa conta exige treinar de novo. O
resultado em PHP confere com o do PyTorch até a terceira casa.

**Como foi treinada:** com 81.500 fotos montadas aqui, perto da metade de cada lado, em 6.400 passos de 64 fotos e três
etapas: a geral; com mais carteiras de vacinação, capas de passaporte e documentos de papel; e com mais do que engana
(recibo, cardápio, jornal, cédula, caderno e folha impressa ou escrita à mão). Os pesos são a média dos da segunda e da
terceira etapas. Documento: cartões e folhas de documento postos por computador sobre mesas, tecidos e teclados, e fotos de
documento na mesa e na mão. Não documento: fotos comuns e, em dobro, o que mais se parece com um (cartão de banco, crachá em
branco, recibo, contrato, caderno, teclado, tela, embalagem, mão, rosto). As duas partes passam pelas mesmas mudanças de luz,
sombra, reflexo, giro, dedos, desfoque, ruído e JPEG. O que mede a rede (documentos de países, pessoas e fotos separados
antes) nunca entra no treino.

**Bases públicas** (nenhuma imagem delas está no arquivo nem no repositório):

| Base | O que tem | Condições |
|---|---|---|
| [MIDV-500](https://arxiv.org/abs/1807.05786) e [MIDV-2020](https://arxiv.org/abs/2107.00396) (Smart Engines) | documentos fictícios de vários países, em fotos e vídeos de celular | CC BY-SA 2.5; rostos de [Generated Photos](https://generated.photos/) |
| [BID](https://github.com/ricardobnjunior/Brazilian-Identity-Document-Dataset) (Soares, das Neves Junior e Bezerra, SIBGRAPI 2020) | RG, CNH e CPF, com os dados trocados por fictícios | pública, pede a citação e não declara uma licença |
| [Open Images V7](https://storage.googleapis.com/openimages/web/index.html) (Google) | fotos comuns, por assunto | CC BY 2.0 |
| [Wikimedia Commons](https://commons.wikimedia.org/) | documentos antigos e atuais, brasileiros e de fora, capas de passaporte e carteiras de vacinação | a de cada foto |
| Desenhos feitos aqui | documentos, carteiras de vacinação, cartões, contratos, recibos, telas e teclados fictícios | — |

## Licença do YuNet

```
MIT License

Copyright (c) 2020 Shiqi Yu <shiqi.yu@gmail.com>

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```
