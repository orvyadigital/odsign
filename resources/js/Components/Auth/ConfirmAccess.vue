<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiModal from '@/Components/ui/UiModal.vue';
import UiResendButton from '@/Components/ui/UiResendButton.vue';
import { useCountdown } from '@/composables/useCountdown';
import { onConfirmAccess, type AccessRequest } from '@/lib/confirmAccess';
import { http, HttpError } from '@/lib/http';

/**
 * "Confirme que é você", antes de uma ação sensível (o servidor respondeu 423): o código das duas etapas ou, sem elas, a senha ou um
 * código no e-mail. Confirmado, o pedido que esperava segue sozinho.
 */
const request = ref<AccessRequest | null>(null);
const busy = ref(false);
const open = computed({ get: () => !!request.value, set: (v) => !v && !busy.value && (request.value = null) });
const byEmail = ref(false);
const sent = ref(false);
const value = ref('');
const error = ref('');
const sending = ref(false);
const { wait, restart } = useCountdown(() => 0);

const asksPassword = computed(() => request.value?.method === 'password' && !byEmail.value);
const sends = computed(() => request.value?.method === 'whatsapp' || byEmail.value);
const text = computed(() => {
    if (asksPassword.value) return 'Digite a senha da sua conta para continuar.';
    if (byEmail.value) return `Enviamos um código para ${request.value?.email}.`;
    if (request.value?.method === 'totp') return 'Digite o código do app autenticador ou um código de recuperação.';
    return `Envie o código para o WhatsApp de ${request.value?.phone ?? 'seu celular'} ou digite um código de recuperação.`;
});

const stop = onConfirmAccess((r) => {
    request.value = r;
    byEmail.value = sent.value = false;
    value.value = error.value = '';
});
onBeforeUnmount(stop);

const explain = (e: unknown) => (error.value = e instanceof HttpError ? e.message : 'Não foi possível concluir. Tente de novo.');
async function send() {
    sending.value = true;
    error.value = '';
    try {
        restart((await http<{ resend_in: number }>(route('access.code'), 'POST')).resend_in);
        sent.value = true;
    } catch (e) {
        explain(e);
    } finally {
        sending.value = false;
    }
}
function useEmail() {
    byEmail.value = true;
    value.value = '';
    send();
}
async function confirm() {
    if (busy.value || !request.value) return;
    busy.value = true;
    error.value = '';
    try {
        await http(route('access.confirm'), 'POST', asksPassword.value ? { current_password: value.value } : { code: value.value });
        const { retry } = request.value;
        request.value = null;
        retry();
    } catch (e) {
        explain(e);
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <UiModal v-model:open="open" title="Confirme que é você" size="sm" :dismissible="!busy">
        <form id="confirm-access" class="space-y-4" @submit.prevent="confirm">
            <p class="ods-modal-text">{{ text }}</p>
            <UiInput v-if="asksPassword" id="confirm-access-password" v-model="value" label="Senha" type="password" required autofocus autocomplete="current-password" :error="error" />
            <UiInput v-else id="confirm-access-code" v-model="value" label="Código" required autofocus autocomplete="one-time-code" autocapitalize="none" spellcheck="false" :error="error" />
            <UiResendButton v-if="sends" :wait="wait" :sending="sending" :sent="sent" @resend="send" />
            <UiButton v-if="asksPassword" variant="ghost" class="-ml-4" :loading="sending" @click="useEmail">Receber um código por e-mail</UiButton>
        </form>
        <template #footer>
            <UiButton variant="ghost" :disabled="busy" @click="open = false">Cancelar</UiButton>
            <UiButton variant="primary" type="submit" form="confirm-access" :loading="busy" :disabled="!value">Confirmar</UiButton>
        </template>
    </UiModal>
</template>
