/**
 * Captura do documento pessoal pela câmera do navegador (a selfie com documento reaproveita a câmera, a geometria e a
 * análise do cartão: resources/js/lib/selfieCapture.ts), no padrão do DocuSign ID Verification: a câmera abre na
 * própria página (getUserMedia), nunca por <input type="file"> nem pelo aplicativo de câmera do celular, então não há
 * como escolher uma foto da galeria. Uma moldura no formato do cartão guia o enquadramento e cada quadro do vídeo é
 * medido só para orientar: a moldura fica verde quando a imagem está em foco (`inFocus`, 28/12/2026), e não porque há um
 * documento nela, mas a foto só sai quando a pessoa toca em "Tirar a foto" (nunca automaticamente). Ao toque, a página
 * tira uma rajada curta e envia o quadro mais nítido (o próprio toque costuma tremer o celular). Quem diz se há um
 * documento pessoal na foto é o servidor, depois dela (app/Services/Identity/IdDocumentService.php), sem confiar nestas
 * medidas. O foco é medido no próprio recorte que a página enviaria, com a conta do servidor (`FrameAnalyzer.shot`).
 */
import { HttpError } from '@/lib/http';

/** Proporção do cartão ID-1 (RG novo/CIN, CNH em cartão): 85,60 × 53,98 mm. */
export const CARD_RATIO = 85.6 / 53.98;

export interface Rect {
    x: number;
    y: number;
    w: number;
    h: number;
}

export type CameraErrorKind = 'insecure' | 'unsupported' | 'denied' | 'notfound' | 'busy' | 'failed';

export class CameraError extends Error {
    constructor(
        public kind: CameraErrorKind,
        message: string,
    ) {
        super(message);
    }
}

export interface CameraHandle {
    stream: MediaStream;
    track: MediaStreamTrack;
    deviceId: string | null;
    label: string;
    /** 'environment' (traseira), 'user' (frontal/webcam) ou null quando o navegador não informa. */
    facing: string | null;
    torch: boolean;
}

const REAR = /back|rear|traseira|environment|trás|tras\b|posterior|world/i;
const FRONT = /front|frontal|user|facetime|selfie/i;
/** Lentes secundárias: ultra-angular, teleobjetiva, macro, profundidade, infravermelho (pior foco para documento). */
const SECONDARY = /ultra|grande.?angular|wide.?angle|tele|zoom|macro|depth|profundidade|infra|\bir\b|mono/i;

/** Câmera pedida: traseira (documento pessoal) ou frontal (selfie com documento). */
export type Facing = 'environment' | 'user';

function constraints(deviceId?: string | null, facing: Facing = 'environment'): MediaStreamConstraints {
    // Resolução alta (o texto pequeno do documento precisa de detalhe) e o formato nativo da câmera, sem o navegador
    // recortar ou redimensionar o quadro para caber na proporção pedida (resizeMode "none"). Na selfie, 4:3: é o sensor
    // inteiro, com o campo de visão mais largo que o 16:9 (que corta as laterais com o celular em pé), então rosto e
    // documento cabem com o celular mais perto, sem esticar o braço. Sem formato 4:3 de boa resolução, a câmera fica
    // no 16:9 Full HD (o mais próximo do pedido), nunca numa resolução baixa.
    const size: MediaTrackConstraints = facing === 'user' ? { width: { ideal: 1920 }, height: { ideal: 1440 }, aspectRatio: { ideal: 4 / 3 } } : { width: { ideal: 2560 }, height: { ideal: 1440 } };
    const video = { ...size, frameRate: { ideal: 30, max: 30 }, resizeMode: { ideal: 'none' } } as MediaTrackConstraints;
    if (deviceId) video.deviceId = { exact: deviceId };
    else video.facingMode = { ideal: facing };
    return { audio: false, video };
}

function cameraError(e: unknown): CameraError {
    switch ((e as DOMException | undefined)?.name) {
        case 'NotAllowedError':
        case 'SecurityError':
            return new CameraError('denied', 'O acesso à câmera foi negado.');
        case 'NotFoundError':
        case 'DevicesNotFoundError':
        case 'OverconstrainedError':
            return new CameraError('notfound', 'Nenhuma câmera foi encontrada neste aparelho.');
        case 'NotReadableError':
        case 'TrackStartError':
        case 'AbortError':
            return new CameraError('busy', 'A câmera está em uso por outro aplicativo.');
        default:
            return new CameraError('failed', 'Não foi possível abrir a câmera.');
    }
}

function describe(stream: MediaStream): CameraHandle {
    const track = stream.getVideoTracks()[0];
    const settings = track.getSettings?.() ?? {};
    const caps = (track.getCapabilities?.() ?? {}) as MediaTrackCapabilities & { torch?: boolean };
    const label = track.label ?? '';
    return {
        stream,
        track,
        deviceId: settings.deviceId ?? null,
        label,
        facing: (settings.facingMode as string | undefined) ?? (REAR.test(label) ? 'environment' : FRONT.test(label) ? 'user' : null),
        torch: !!caps.torch,
    };
}

export async function listCameras(): Promise<MediaDeviceInfo[]> {
    try {
        return (await navigator.mediaDevices.enumerateDevices()).filter((d) => d.kind === 'videoinput');
    } catch {
        return [];
    }
}

/**
 * Câmera principal traseira. `facingMode: environment` costuma abrir a principal, mas em aparelhos com várias lentes
 * o navegador pode escolher a ultra-angular ou a teleobjetiva (o facingMode não escolhe entre lentes traseiras); com a
 * permissão concedida os rótulos ficam disponíveis e a principal é escolhida pelo nome: traseira, sem lente
 * secundária e, no Android, a de menor índice ("camera2 0, facing back").
 */
async function bestRearCamera(current: CameraHandle): Promise<MediaDeviceInfo | null> {
    const cams = await listCameras();
    if (cams.length < 2) return null;
    const isRear = current.facing === 'environment' || REAR.test(current.label);
    if (isRear && !SECONDARY.test(current.label)) return null;
    const score = (d: MediaDeviceInfo) => {
        let s = 0;
        if (REAR.test(d.label)) s += 10;
        if (FRONT.test(d.label)) s -= 10;
        if (SECONDARY.test(d.label)) s -= 6;
        const index = /camera2? (\d+)/i.exec(d.label);
        if (index) s -= Number(index[1]) * 0.1;
        return s;
    };
    const best = [...cams].sort((a, b) => score(b) - score(a))[0];
    return best && score(best) > 0 && best.deviceId !== current.deviceId ? best : null;
}

/** Foco contínuo quando a câmera permite (documento a ~20 cm). */
async function tune(handle: CameraHandle): Promise<void> {
    const caps = (handle.track.getCapabilities?.() ?? {}) as { focusMode?: string[] };
    if (!caps.focusMode?.includes('continuous')) return;
    try {
        await handle.track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] } as unknown as MediaTrackConstraints);
    } catch {
        // sem ajuste de foco: segue com o padrão da câmera
    }
}

/**
 * Abre a câmera (a escolhida, a principal traseira ou, na selfie, a frontal). Erros viram CameraError com o motivo para
 * a tela.
 */
export async function openCamera(deviceId?: string | null, facing: Facing = 'environment'): Promise<CameraHandle> {
    if (!window.isSecureContext) throw new CameraError('insecure', 'A câmera só funciona em uma conexão segura (https).');
    if (!navigator.mediaDevices?.getUserMedia) throw new CameraError('unsupported', 'Este navegador não permite usar a câmera.');
    let handle: CameraHandle;
    try {
        handle = describe(await navigator.mediaDevices.getUserMedia(constraints(deviceId, facing)));
    } catch (e) {
        if (deviceId && (e as DOMException)?.name === 'OverconstrainedError') return openCamera(null, facing);
        throw cameraError(e);
    }
    if (!deviceId && facing === 'environment') {
        const best = await bestRearCamera(handle);
        if (best) {
            stopCamera(handle);
            try {
                handle = describe(await navigator.mediaDevices.getUserMedia(constraints(best.deviceId)));
            } catch {
                handle = describe(await navigator.mediaDevices.getUserMedia(constraints(null)));
            }
        }
    }
    await tune(handle);
    return handle;
}

export function stopCamera(handle: CameraHandle | null | undefined): void {
    handle?.stream.getTracks().forEach((t) => t.stop());
}

export async function setTorch(handle: CameraHandle, on: boolean): Promise<boolean> {
    try {
        await handle.track.applyConstraints({ advanced: [{ torch: on }] } as unknown as MediaTrackConstraints);
        return true;
    } catch {
        return false;
    }
}

// ---------------------------------------------------------------- geometria

/**
 * Retângulo na tela (relativo ao elemento de vídeo com object-fit: cover, ou contain na selfie) em pixels do vídeo. Com
 * o vídeo espelhado na tela (selfie), o retângulo é desespelhado antes: o quadro do vídeo nunca é espelhado (o
 * object-position horizontal é sempre o centro, então o espelho não muda a posição do quadro).
 */
export function toVideoRect(video: HTMLVideoElement, r: Rect, mirrored = false, fit: 'cover' | 'contain' = 'cover', posY = 0.5): Rect {
    const vw = video.videoWidth;
    const vh = video.videoHeight;
    const s = (fit === 'cover' ? Math.max : Math.min)(video.clientWidth / vw, video.clientHeight / vh);
    // posY: o object-position vertical do vídeo (0,5 = centralizado).
    const ox = (video.clientWidth - vw * s) / 2;
    const oy = (video.clientHeight - vh * s) * posY;
    const x = mirrored ? video.clientWidth - r.x - r.w : r.x;
    return { x: (x - ox) / s, y: (r.y - oy) / s, w: r.w / s, h: r.h / s };
}

/** Amplia o retângulo por frações da largura e da altura, sem sair do quadro. */
export function expand(r: Rect, fx: number, fy: number, maxW: number, maxH: number): Rect {
    const x = Math.max(0, r.x - r.w * fx);
    const y = Math.max(0, r.y - r.h * fy);
    const x2 = Math.min(maxW, r.x + r.w * (1 + fx));
    const y2 = Math.min(maxH, r.y + r.h * (1 + fy));
    return { x, y, w: Math.max(1, x2 - x), h: Math.max(1, y2 - y) };
}

/** Recorte enviado ao servidor: a moldura (em pixels do vídeo) com 5% de folga. */
export function cropFor(video: HTMLVideoElement, guide: Rect): Rect {
    return expand(guide, 0.05, 0.05, video.videoWidth, video.videoHeight);
}

/** Moldura na tela: cartão deitado, o maior possível sem passar de 90% da largura nem de 42% da altura. */
export function frameFor(width: number, height: number): Rect {
    let w = Math.min(width * 0.9, 640);
    let h = w / CARD_RATIO;
    if (h > height * 0.42) {
        h = height * 0.42;
        w = h * CARD_RATIO;
    }
    return { x: (width - w) / 2, y: Math.max(64, (height - h) / 2 - height * 0.05), w, h };
}

// ---------------------------------------------------------------- análise ao vivo

export interface FrameReport {
    /** Luminosidade média da moldura (0–255). */
    brightness: number;
    /** Fração de pixels estourados (reflexo). */
    glare: number;
    /** Variância do laplaciano na área interna: foco. */
    sharpness: number;
    /** Fração de pixels com borda forte: há detalhe (texto, foto) na moldura. */
    density: number;
    /** Diferença média para o quadro anterior: mão tremendo ou documento se mexendo. */
    motion: number;
    /** O recorte que seria enviado agora, medido como no servidor (FrameAnalyzer.shot); null quando não medido. */
    shot: ShotReport | null;
}

/** Medidas de uma foto com a conta do servidor (ImageAnalyzer::analyze e ::blur). */
export interface ShotReport {
    /** Ponto claro da foto (percentil 97 da luz, 0–255): documento preto com boa luz não é foto escura. */
    light: number;
    /** Nitidez (variância do laplaciano). */
    sharpness: number;
    /** Fração de pixels com borda forte: sem nenhum detalhe, não há foco a medir. */
    density: number;
    /** Desfoque (0 nítida, 1 borrada). */
    blur: number;
}

/**
 * Limites do foco ao vivo. Tolerantes de propósito (quem assina pode ter pouca prática com a câmera), e um pouco mais
 * exigentes que os do servidor (IdDocumentService: luz a partir de 48, desfoque até 0,48), para o quadro em foco não
 * voltar por escuro ou borrado. `minDensity` e `minLight` são o mínimo para haver foco a medir: parede lisa e lente
 * tapada não têm.
 */
export const LIVE = { minDensity: 0.01, minLight: 52, maxBlur: 0.45, maxMotion: 18 };

/** Largura do recorte nas medidas do servidor (ImageAnalyzer::WIDTH). */
const SHOT_WIDTH = 360;

/** Largura do recorte na medida do desfoque: a mesma do servidor (ImageAnalyzer::BLUR_WIDTH). */
export const BLUR_WIDTH = 480;

/** Tamanho da média que borra a foto de novo na medida do desfoque (ImageAnalyzer::BLUR_FILTER). */
const BLUR_FILTER = 11;

const AW = 320;

/**
 * Desfoque (0 nítido, 1 todo borrado) da área [x0, x1) × [y0, y1) da luminância, pela métrica de Crété-Roffet et al.
 * ("The blur effect", SPIE 2007), a mesma do servidor (ImageAnalyzer::blur) e do skimage.measure.blur_effect: compara o
 * Sobel da foto com o da foto borrada de novo (média de 11 px) em cada direção. Na foto nítida, borrar de novo apaga boa
 * parte das variações; na já borrada, quase nada muda. É uma razão, então não depende de quanto texto o documento tem.
 * Vale a pior direção (foto tremida é borrada numa direção só). A área precisa de 7 px de folga para os filtros.
 */
export function blurEffect(l: Float32Array, w: number, h: number, x0: number, x1: number, y0: number, y1: number): number {
    const r = BLUR_FILTER >> 1;
    const n = 2 * r + 1;
    const b = new Float32Array(l.length);
    // Área lisa (sem nenhuma variação): nada a medir, conta como borrada.
    const ratio = (m1: number, m2: number) => (m1 > 0 ? (m1 - m2) / m1 : 1);

    // Na horizontal: média de 11 px em cada linha e Sobel horizontal.
    for (let y = y0 - 1; y <= y1; y++) {
        const row = y * w;
        let s = 0;
        for (let i = -r; i <= r; i++) s += l[row + Math.min(w - 1, Math.max(0, x0 - 1 + i))];
        for (let x = x0 - 1; x <= x1; x++) {
            b[row + x] = s / n;
            s += l[row + Math.min(w - 1, x + 1 + r)] - l[row + Math.max(0, x - r)];
        }
    }
    let m1 = 0;
    let m2 = 0;
    for (let y = y0; y < y1; y++) {
        for (let x = x0, i = y * w + x0; x < x1; x++, i++) {
            const s = Math.abs(l[i - w + 1] + 2 * l[i + 1] + l[i + w + 1] - l[i - w - 1] - 2 * l[i - 1] - l[i + w - 1]);
            const t = Math.abs(b[i - w + 1] + 2 * b[i + 1] + b[i + w + 1] - b[i - w - 1] - 2 * b[i - 1] - b[i + w - 1]);
            m1 += s;
            if (s > t) m2 += s - t;
        }
    }
    const horizontal = ratio(m1, m2);

    // Na vertical: média de 11 px em cada coluna e Sobel vertical.
    for (let x = x0 - 1; x <= x1; x++) {
        let s = 0;
        for (let i = -r; i <= r; i++) s += l[Math.min(h - 1, Math.max(0, y0 - 1 + i)) * w + x];
        for (let y = y0 - 1; y <= y1; y++) {
            b[y * w + x] = s / n;
            s += l[Math.min(h - 1, y + 1 + r) * w + x] - l[Math.max(0, y - r) * w + x];
        }
    }
    m1 = 0;
    m2 = 0;
    for (let y = y0; y < y1; y++) {
        for (let x = x0, i = y * w + x0; x < x1; x++, i++) {
            const s = Math.abs(l[i + w - 1] + 2 * l[i + w] + l[i + w + 1] - l[i - w - 1] - 2 * l[i - w] - l[i - w + 1]);
            const t = Math.abs(b[i + w - 1] + 2 * b[i + w] + b[i + w + 1] - b[i - w - 1] - 2 * b[i - w] - b[i - w + 1]);
            m1 += s;
            if (s > t) m2 += s - t;
        }
    }

    return Math.max(horizontal, ratio(m1, m2));
}

/** Luminância (0–255) dos pixels RGBA, como no servidor (inteira). */
function luminance(px: Uint8ClampedArray, n: number): Float32Array {
    const l = new Float32Array(n);
    for (let i = 0, p = 0; i < n; i++, p += 4) l[i] = Math.floor(px[p] * 0.299 + px[p + 1] * 0.587 + px[p + 2] * 0.114);
    return l;
}

/** As medidas do servidor na luminância `l` da foto reduzida a w × h: ImageAnalyzer::analyze, conta por conta. */
export function measureShot(l: Float32Array, w: number, h: number): Omit<ShotReport, 'blur'> {
    const strong = (i: number) => Math.abs(l[i + 1] - l[i - 1]) + Math.abs(l[i + w] - l[i - w]) > 48;
    // Área interna: sem as faixas das margens (fundo e bordas do cartão).
    const x0 = Math.max(1, Math.floor(w * 0.12));
    const x1 = Math.min(w - 2, Math.floor(w * 0.88));
    const y0 = Math.max(1, Math.floor(h * 0.15));
    const y1 = Math.min(h - 2, Math.floor(h * 0.85));
    const levels = new Uint32Array(256);
    let edges = 0;
    let lap = 0;
    let lapSq = 0;
    for (let y = y0; y < y1; y++) {
        for (let x = x0, i = y * w + x0; x < x1; x++, i++) {
            levels[l[i]]++;
            if (strong(i)) edges++;
            const v = 4 * l[i] - l[i - 1] - l[i + 1] - l[i - w] - l[i + w];
            lap += v;
            lapSq += v * v;
        }
    }
    const n = Math.max(1, (x1 - x0) * (y1 - y0));
    let light = 255;
    for (let above = levels[light]; light > 0 && above <= n * 0.03; ) above += levels[--light];
    return { light, sharpness: Math.max(0, lapSq / n - (lap / n) ** 2), density: edges / n };
}

export class FrameAnalyzer {
    private canvas = document.createElement('canvas');
    private ctx = this.canvas.getContext('2d', { willReadFrequently: true })!;
    private focusCanvas = document.createElement('canvas');
    private focusCtx = this.focusCanvas.getContext('2d', { willReadFrequently: true })!;
    private shotCanvas = document.createElement('canvas');
    private shotCtx = this.shotCanvas.getContext('2d', { willReadFrequently: true })!;
    private previous: Float32Array | null = null;

    reset(): void {
        this.previous = null;
    }

    /**
     * Desfoque do recorte `crop` de `source` (em pixels da fonte: o vídeo ao vivo ou a foto da rajada), medido como o
     * servidor mede a foto recebida (ImageAnalyzer::blur): a área interna (12–88% da largura, 15–85% da altura) do
     * recorte reduzido a BLUR_WIDTH de largura, sem ampliar.
     */
    blur(source: CanvasImageSource, crop: Rect): number {
        const w = Math.max(16, Math.min(BLUR_WIDTH, Math.round(crop.w)));
        const h = Math.max(8, Math.round((w * crop.h) / crop.w));
        const x0 = Math.max(1, Math.floor(w * 0.12));
        const x1 = Math.min(w - 2, Math.floor(w * 0.88));
        const y0 = Math.max(1, Math.floor(h * 0.15));
        const y1 = Math.min(h - 2, Math.floor(h * 0.85));
        // Só a área interna, com folga para a média e o Sobel.
        const m = (BLUR_FILTER >> 1) + 2;
        const ax = Math.max(0, x0 - m);
        const ay = Math.max(0, y0 - m);
        const aw = Math.min(w, x1 + m) - ax;
        const ah = Math.min(h, y1 + m) - ay;
        if (this.focusCanvas.width !== aw || this.focusCanvas.height !== ah) {
            this.focusCanvas.width = aw;
            this.focusCanvas.height = ah;
        }
        const k = crop.w / w;
        this.focusCtx.imageSmoothingQuality = 'high';
        this.focusCtx.drawImage(source, crop.x + ax * k, crop.y + ay * k, aw * k, ah * k, 0, 0, aw, ah);
        const l = luminance(this.focusCtx.getImageData(0, 0, aw, ah).data, aw * ah);
        return blurEffect(l, aw, ah, x0 - ax, x1 - ax, y0 - ay, y1 - ay);
    }

    /** O recorte `crop` de `source` medido como o servidor mede a foto recebida (ImageAnalyzer): luz, detalhe e nitidez. */
    shot(source: CanvasImageSource, crop: Rect): ShotReport {
        const w = SHOT_WIDTH;
        const h = Math.max(3, Math.round((w * crop.h) / crop.w));
        if (this.shotCanvas.width !== w || this.shotCanvas.height !== h) {
            this.shotCanvas.width = w;
            this.shotCanvas.height = h;
        }
        this.shotCtx.imageSmoothingQuality = 'high';
        this.shotCtx.drawImage(source, crop.x, crop.y, crop.w, crop.h, 0, 0, w, h);
        return { ...measureShot(luminance(this.shotCtx.getImageData(0, 0, w, h).data, w * h), w, h), blur: this.blur(source, crop) };
    }

    /**
     * Analisa o quadro atual dentro da moldura (`guide` em pixels do vídeo).
     */
    analyze(video: HTMLVideoElement, guide: Rect): FrameReport {
        // Região analisada: a moldura com 15% de folga.
        const region = expand(guide, 0.15, 0.15, video.videoWidth, video.videoHeight);
        const w = AW;
        const h = Math.max(16, Math.round((AW * region.h) / region.w));
        if (this.canvas.width !== w || this.canvas.height !== h) {
            this.canvas.width = w;
            this.canvas.height = h;
            this.previous = null;
        }
        this.ctx.drawImage(video, region.x, region.y, region.w, region.h, 0, 0, w, h);
        const px = this.ctx.getImageData(0, 0, w, h).data;
        const l = new Float32Array(w * h);
        for (let i = 0, p = 0; i < l.length; i++, p += 4) l[i] = px[p] * 0.299 + px[p + 1] * 0.587 + px[p + 2] * 0.114;

        const gx0 = ((guide.x - region.x) / region.w) * w;
        const gx1 = ((guide.x + guide.w - region.x) / region.w) * w;
        const gy0 = ((guide.y - region.y) / region.h) * h;
        const gy1 = ((guide.y + guide.h - region.y) / region.h) * h;
        const gw = gx1 - gx0;
        const gh = gy1 - gy0;

        // Luz, reflexo, foco e conteúdo na área interna da moldura.
        const x0 = Math.max(1, Math.floor(gx0 + gw * 0.12));
        const x1 = Math.min(w - 2, Math.ceil(gx1 - gw * 0.12));
        const y0 = Math.max(1, Math.floor(gy0 + gh * 0.15));
        const y1 = Math.min(h - 2, Math.ceil(gy1 - gh * 0.15));
        let n = 0;
        let sum = 0;
        let glare = 0;
        let edges = 0;
        let lap = 0;
        let lapSq = 0;
        for (let y = y0; y < y1; y++) {
            for (let x = x0; x < x1; x++) {
                const i = y * w + x;
                const v = l[i];
                n++;
                sum += v;
                if (v >= 250) glare++;
                const left = l[i - 1];
                const right = l[i + 1];
                const up = l[i - w];
                const down = l[i + w];
                if (Math.abs(right - left) + Math.abs(down - up) > 48) edges++;
                const lv = 4 * v - left - right - up - down;
                lap += lv;
                lapSq += lv * lv;
            }
        }
        n = Math.max(1, n);
        const lapMean = lap / n;

        // Movimento: diferença média para o quadro anterior numa grade 32 × 20.
        const grid = new Float32Array(32 * 20);
        for (let gy = 0; gy < 20; gy++) {
            for (let gx = 0; gx < 32; gx++) grid[gy * 32 + gx] = l[Math.floor(((gy + 0.5) * h) / 20) * w + Math.floor(((gx + 0.5) * w) / 32)];
        }
        let motion = 0;
        if (this.previous) {
            for (let i = 0; i < grid.length; i++) motion += Math.abs(grid[i] - this.previous[i]);
            motion /= grid.length;
        }
        this.previous = grid;

        return {
            brightness: sum / n,
            glare: glare / n,
            sharpness: Math.max(0, lapSq / n - lapMean * lapMean),
            density: edges / n,
            motion,
            shot: null,
        };
    }
}

/**
 * O recorte que iria ao servidor está em foco? É só isto que deixa a moldura verde (28/12/2026): se é um documento, quem diz
 * é o servidor, depois da foto. Sem detalhe ou sem luz não há foco a medir.
 */
export function inFocus(r: FrameReport): boolean {
    const s = r.shot;
    return s !== null && s.density >= LIVE.minDensity && s.light >= LIVE.minLight && s.blur <= LIVE.maxBlur;
}

/** Orientação para a pessoa, na ordem do que mais atrapalha. */
export function guidance(r: FrameReport | null, side: 'front' | 'back'): string {
    const s = r?.shot;
    if (!r || !s || s.density < LIVE.minDensity) return `Posicione ${side === 'front' ? 'a frente' : 'o verso'} do documento dentro da moldura`;
    if (s.light < LIVE.minLight) return 'Pouca luz: procure um lugar mais iluminado';
    if (s.blur > LIVE.maxBlur) return 'Imagem desfocada: segure firme e espere focar';
    if (r.motion > LIVE.maxMotion) return 'Segure firme…';
    return 'Imagem nítida: toque em Tirar a foto';
}

const wait = (ms: number) => new Promise<void>((resolve) => setTimeout(resolve, ms));

/**
 * Tira a foto: recorta a moldura (com 5% de folga) numa rajada curta, `shots` quadros a cada `gap` ms a partir do
 * toque, e devolve em JPEG de até `maxWidth` pixels de largura o quadro menos borrado, pela mesma medida do servidor
 * (o toque no botão costuma tremer o celular justo no primeiro quadro; um dos seguintes sai firme).
 */
export async function captureSharpest(
    video: HTMLVideoElement,
    guide: Rect,
    analyzer: FrameAnalyzer,
    maxWidth = 1600,
    shots = 4,
    gap = 90,
): Promise<{ blob: Blob; width: number; height: number; blur: number }> {
    const crop = cropFor(video, guide);
    const width = Math.max(1, Math.min(maxWidth, Math.round(crop.w)));
    const height = Math.max(1, Math.round((width * crop.h) / crop.w));
    let best: HTMLCanvasElement | null = null;
    let spare: HTMLCanvasElement | null = null;
    let bestBlur = Infinity;
    for (let i = 0; i < shots; i++) {
        if (i) await wait(gap);
        const canvas: HTMLCanvasElement = spare ?? document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d')!;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(video, crop.x, crop.y, crop.w, crop.h, 0, 0, width, height);
        const blur = analyzer.blur(canvas, { x: 0, y: 0, w: width, h: height });
        if (!best || blur < bestBlur) {
            spare = best;
            best = canvas;
            bestBlur = blur;
        } else {
            spare = canvas;
        }
    }
    const shot = best!;
    const blob = await new Promise<Blob>((resolve, reject) => shot.toBlob((b) => (b ? resolve(b) : reject(new Error('Não foi possível gerar a foto.'))), 'image/jpeg', 0.92));
    return { blob, width, height, blur: bestBlur };
}

/**
 * Mensagem para a foto que não chegou a ser conferida. O 422 traz o texto do próprio app; nos demais (limite de pedidos,
 * sessão vencida, servidor ou internet fora) a resposta vem em inglês ou vazia, e a pessoa precisa saber só o que fazer.
 */
export function captureFailure(e: unknown): string {
    // O que não vem do http() falhou antes do envio, ao gerar a foto; sem resposta (sem internet, servidor fora), o status é 0.
    if (!(e instanceof HttpError)) return 'Não conseguimos tirar a foto. Tente de novo.';
    if (e.status === 0) return 'Não conseguimos enviar a foto. Confira sua internet e tente de novo.';
    if (e.status === 422) return e.message;
    if (e.status === 429) return 'Muitas tentativas seguidas. Espere um minuto e tente de novo.';
    if (e.status < 500 && e.status !== 413) return 'Esta página ficou aberta por muito tempo. Atualize a página e tire a foto de novo.';
    return 'Não conseguimos conferir a foto agora. Espere um instante e tente de novo.';
}

/** Aparelho de toque (celular/tablet): a captura é feita nele; no computador, oferece continuar no celular. */
export function isMobileDevice(): boolean {
    return window.matchMedia?.('(pointer: coarse)').matches || /Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent);
}
