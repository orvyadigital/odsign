import type { PendingVisit } from '@inertiajs/core';
import { router } from '@inertiajs/vue3';

/** O que o servidor pede antes de uma ação sensível (App\Services\Auth\AccessConfirmation) e o pedido que espera. */
export type AccessRequest = { method: 'password' | 'totp' | 'whatsapp'; email: string; phone: string | null; retry: () => void };


let listener: ((request: AccessRequest) => void) | null = null;
let last: PendingVisit | null = null;
router.on('start', ({ detail: { visit } }) => void (visit.async || (last = visit)));

/** A janela "Confirme que é você" (Components/Auth/ConfirmAccess.vue) escuta por aqui; devolve como parar. */
export function onConfirmAccess(fn: (request: AccessRequest) => void): () => void {
    listener = fn;
    return () => void (listener === fn && (listener = null));
}

/** Resposta 423: abre a janela. Só o que descreve o pedido vai para a repetição, nunca a situação da visita que já terminou. */
export function askConfirmation(data: unknown): boolean {
    let body: { confirm?: Omit<AccessRequest, 'retry'> } = {};
    try {
        body = typeof data === 'string' ? JSON.parse(data) : (data as typeof body);
    } catch {
        return false;
    }
    if (!body?.confirm || !listener || !last) return false;
    const visit = last as unknown as Record<string, unknown>;
    const url = last.url;
    const keep = ['method', 'data', 'headers', 'errorBag', 'forceFormData', 'only', 'except', 'preserveScroll', 'preserveState', 'replace', 'onCancelToken', 'onStart', 'onProgress', 'onSuccess', 'onError', 'onCancel', 'onFinish'];
    const options = Object.fromEntries(keep.filter((k) => visit[k] !== undefined).map((k) => [k, visit[k]]));
    listener({ ...body.confirm, retry: () => router.visit(url, options) });
    return true;
}
