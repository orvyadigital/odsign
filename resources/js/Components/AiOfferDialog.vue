<script setup lang="ts">
import { Sparkles } from '@/icons';
import AiSparkIcon from '@/Components/AiSparkIcon.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiModal from '@/Components/ui/UiModal.vue';

/**
 * Preencher com IA (24/12/2026; redesenho de 30/12/2026, docs/integracoes/anthropic.md): a pergunta que Preparar faz a cada
 * documento adicionado, com as faíscas animadas e duas frases. É o único caminho para a IA, e o documento só vai para ela com a
 * resposta: por isso a janela não fecha pelo X, pelo Esc nem no clique fora.
 */
defineProps<{ busy: boolean; documents: number }>();
const open = defineModel<boolean>('open', { default: false });
defineEmits<{ accept: []; decline: [] }>();
</script>

<template>
    <UiModal v-model:open="open" title="Preencher com IA?" size="sm" :dismissible="false">
        <template #header>
            <div class="flex w-full flex-col items-center gap-4 pt-2 text-center">
                <AiSparkIcon :size="96" :active="busy" />
                <h2 class="ods-ai-offer-title">Preencher com IA?</h2>
            </div>
        </template>
        <div class="ods-ai-offer-text">
            <p>A IA lê {{ documents > 1 ? 'os documentos' : 'o documento' }} e adiciona quem assina.</p>
            <p>É grátis, e você confere antes de enviar.</p>
        </div>
        <template #footer>
            <!-- Empilhados também no computador, a principal em cima: lado a lado, os dois não cabem na janela pequena. -->
            <div class="flex w-full flex-col-reverse gap-2">
                <UiButton variant="ghost" :disabled="busy" @click="$emit('decline')">Preencher manualmente</UiButton>
                <UiButton variant="primary" :loading="busy" @click="$emit('accept')"><Sparkles v-if="!busy" :size="18" aria-hidden="true" />Preencher com IA</UiButton>
            </div>
        </template>
    </UiModal>
</template>
