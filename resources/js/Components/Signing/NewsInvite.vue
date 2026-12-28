<script setup lang="ts">
import { ref } from 'vue';
import { CircleCheck } from '@/icons';
import UiButton from '@/Components/ui/UiButton.vue';
import UiCodeInput from '@/Components/ui/UiCodeInput.vue';
import UiCodeSubmit from '@/Components/ui/UiCodeSubmit.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiPhoneInput from '@/Components/ui/UiPhoneInput.vue';
import { useCountdown } from '@/composables/useCountdown';
import { HttpError } from '@/lib/http';
import { signingHttp } from '@/lib/signing';

/**
 * Convite das novidades do ODSign pelo WhatsApp, na tela depois de assinar (App\Services\WhatsApp\SignerNews). Fechado, é uma
 * linha com um botão. A pessoa digita o próprio nome e o próprio celular, que nunca vêm preenchidos com os do envelope, e confirma o número por código.
 */
const props = defineProps<{ token: string; resendIn: number; ttl: number; privacyUrl?: string | null }>();

const step = ref<'closed' | 'phone' | 'code' | 'done'>('closed');
const name = ref<string | null>('');
const phone = ref<string | null>('');
const code = ref('');
const masked = ref('');
const busy = ref(false);
const errors = ref<Record<string, string>>({});
const { wait, restart } = useCountdown(() => props.resendIn);

async function call<T>(to: 'send' | 'confirm', body: Record<string, unknown>): Promise<T | null> {
    busy.value = true;
    errors.value = {};
    try {
        return await signingHttp<T>(route(`signing.news.${to}`, props.token), 'POST', body);
    } catch (e) {
        const found = e instanceof HttpError ? Object.fromEntries(Object.entries(e.errors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : String(v)])) : {};
        errors.value = Object.keys(found).length ? found : { [step.value === 'code' ? 'code' : 'phone']: e instanceof HttpError ? e.message : 'Não deu certo agora. Tente de novo.' };
        return null;
    } finally {
        busy.value = false;
    }
}
async function send() {
    const r = await call<{ masked: string; resend_in: number }>('send', { name: name.value, phone: phone.value });
    if (!r) return;
    masked.value = r.masked;
    code.value = '';
    restart(r.resend_in);
    step.value = 'code';
}
async function confirm() {
    if (await call('confirm', { name: name.value, code: code.value })) step.value = 'done';
}
</script>

<template>
    <div class="ods-detail-summary mt-3 text-left">
        <p v-if="step === 'done'" class="flex items-center gap-2 text-sm" role="status"><CircleCheck :size="20" class="shrink-0 text-success-600" aria-hidden="true" />Pronto! Você vai receber as novidades do ODSign pelo WhatsApp.</p>
        <template v-else>
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <p class="min-w-0 flex-1 text-sm">
                    <span class="block font-medium text-on-surface">Novidades do ODSign pelo WhatsApp</span>
                    <span class="block text-on-surface-variant">Dicas e ofertas, só se você quiser. Dá para sair em qualquer mensagem.</span>
                </p>
                <UiButton v-if="step === 'closed'" variant="secondary" class="shrink-0" @click="step = 'phone'">Quero receber</UiButton>
            </div>
            <form v-if="step === 'phone'" class="mt-5 space-y-6" novalidate @submit.prevent="send">
                <UiInput id="news-name" v-model="name" label="Seu nome" autocomplete="name" required autofocus maxlength="60" :error="errors.name" />
                <UiPhoneInput id="news-phone" v-model="phone" label="Seu celular com WhatsApp" required :error="errors.phone" />
                <p class="text-xs text-on-surface-variant">
                    Ao confirmar o código, você aceita receber novidades e ofertas do ODSign neste número.
                    <a v-if="privacyUrl" :href="privacyUrl" target="_blank" rel="noopener" class="text-accent-600 underline">Política de privacidade</a>
                </p>
                <div class="flex flex-wrap justify-end gap-2">
                    <UiButton variant="ghost" @click="step = 'closed'">Agora não</UiButton>
                    <UiButton type="submit" variant="primary" :loading="busy">Enviar código</UiButton>
                </div>
            </form>
            <form v-else-if="step === 'code'" class="mt-5 space-y-4" @submit.prevent="confirm">
                <p class="text-sm text-on-surface-variant">Enviamos um código pelo WhatsApp para <b class="text-on-surface tabular-nums">{{ masked }}</b>.</p>
                <UiCodeInput id="news-code" v-model="code" required autofocus :error="errors.code || errors.phone" :help="`O código vale por ${ttl} minutos.`" />
                <UiCodeSubmit :code="code" :loading="busy" :wait="wait" @resend="send">
                    Confirmar
                    <template #aside><UiButton variant="link" @click="step = 'phone'">Usar outro número</UiButton></template>
                </UiCodeSubmit>
            </form>
        </template>
    </div>
</template>
