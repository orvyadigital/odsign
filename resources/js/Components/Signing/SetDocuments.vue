<script setup lang="ts">
import { Download } from '@/icons';
import UiBadge from '@/Components/ui/UiBadge.vue';
import type { SetItemState, SigningSet } from '@/types';

/** Os documentos do mesmo envio (um PDF assinado para cada um), com a situação de cada um e o arquivo que já dá para baixar. */
defineProps<{ items: SigningSet['items']; title?: string }>();
const STATES: Record<SetItemState, { label: string; tone: 'neutral' | 'success' | 'danger' | 'warning' | 'accent' }> = {
    sign: { label: 'Falta assinar', tone: 'accent' },
    signed: { label: 'Você concluiu', tone: 'success' },
    finalizing: { label: 'Finalizando', tone: 'accent' },
    completed: { label: 'Concluído', tone: 'success' },
    declined: { label: 'Recusado', tone: 'danger' },
    voided: { label: 'Anulado', tone: 'danger' },
    expired: { label: 'Expirado', tone: 'warning' },
    waiting: { label: 'Aguardando', tone: 'neutral' },
    correcting: { label: 'Em correção', tone: 'warning' },
};
</script>

<template>
    <div class="text-left">
        <p v-if="title" class="mb-1 text-sm font-medium">{{ title }}</p>
        <ul class="divide-y divide-outline-variant border-y border-outline-variant">
            <li v-for="i in items" :key="i.envelope_id" class="flex min-h-12 items-center gap-3 py-2 text-sm">
                <span class="min-w-0 flex-1 break-words">{{ i.name }}</span>
                <UiBadge :tone="STATES[i.state].tone">{{ STATES[i.state].label }}</UiBadge>
                <a v-if="i.download_url || i.original_url" :href="(i.download_url || i.original_url)!" class="ods-hit shrink-0 text-accent-600" v-tooltip="i.download_url ? 'Baixar o documento assinado' : 'Baixar o documento original'">
                    <Download :size="20" aria-hidden="true" /><span class="sr-only">Baixar {{ i.name }}{{ i.download_url ? ', assinado' : ', como foi enviado' }}</span>
                </a>
            </li>
        </ul>
    </div>
</template>
