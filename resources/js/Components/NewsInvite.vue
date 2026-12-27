<script setup lang="ts">
import { Megaphone } from '@/icons';
import UiAlert from '@/Components/ui/UiAlert.vue';
import UiButton from '@/Components/ui/UiButton.vue';

/** Convite do Início para as novidades do ODSign pelo WhatsApp: a pessoa aceita num toque, e "Agora não" o tira da página. */
defineProps<{ busy?: boolean }>();
const emit = defineEmits<{ answer: [accept: boolean] }>();
</script>

<template>
    <UiAlert tone="accent" prominent :icon="Megaphone" title="Receber novidades do ODSign pelo WhatsApp?">
        Dicas, novidades e ofertas no seu celular. Dá para sair em qualquer mensagem ou em Meu perfil.
        <template #action>
            <UiButton variant="ghost" :disabled="busy" @click="emit('answer', false)">Agora não</UiButton>
            <UiButton variant="ghost" :disabled="busy" @click="emit('answer', true)">Aceitar</UiButton>
        </template>
    </UiAlert>
</template>
