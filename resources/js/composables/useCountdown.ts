import { onBeforeUnmount, onMounted, ref, watch, type Ref } from 'vue';

/**
 * Segundos que faltam para reenviar um código (entrar por SMS, recuperar a senha, confirmar o celular, cadastro, Google e
 * os códigos da assinatura): começa no valor de `source`, desce um por segundo até zero e recomeça quando `source` muda
 * (o servidor manda o novo intervalo depois de cada envio). `restart(s)` recomeça na hora, sem esperar a página.
 */
export function useCountdown(source: () => number | null | undefined): { wait: Ref<number>; restart: (seconds?: number) => void } {
    const wait = ref(0);
    let until = 0;
    let timer: ReturnType<typeof setInterval> | undefined;
    const start = (seconds: number) => {
        until = Date.now() + seconds * 1000;
        wait.value = seconds;
    };
    start(source() ?? 0);
    // Pela hora, e não por batida: o navegador segura as batidas de quem saiu da página para buscar o código no WhatsApp ou no e-mail.
    onMounted(() => (timer = setInterval(() => (wait.value = Math.max(0, Math.ceil((until - Date.now()) / 1000))), 1000)));
    onBeforeUnmount(() => clearInterval(timer));
    watch(source, (v) => start(v ?? 0));
    return { wait, restart: (seconds) => start(seconds ?? source() ?? 0) };
}
