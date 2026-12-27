<script setup lang="ts">
import { ref, watch } from 'vue';
import { CheckCheck, Copy, ExternalLink, Reply } from '@/icons';
import { waFormat as format, type WaPreviewData } from './types';

/**
 * Prévia da mensagem como aparece no WhatsApp (balão, rodapé e botões), com a formatação do WhatsApp
 * (*negrito*, _itálico_, ~riscado~). Só papéis do tema: fundo surface-container-high, balão surface, botões e ✓✓ em accent-600.
 */
const props = withDefaults(defineProps<{ preview: WaPreviewData; auth?: boolean; sender?: string | null; compact?: boolean }>(), { auth: false, sender: null, compact: false });

// A imagem vem da Meta e pode faltar: a prévia diz, sem o ícone de imagem quebrada.
const broken = ref(false);
watch(
    () => props.preview.image,
    () => (broken.value = false),
);
</script>

<template>
    <div class="rounded-lg bg-surface-container-high" :class="compact ? 'p-3' : 'p-5'" aria-label="Prévia da mensagem no WhatsApp">
        <p v-if="sender" class="mb-3 text-center text-xs text-on-surface-variant">{{ sender }}</p>
        <div class="max-w-[340px]">
            <div class="rounded-md rounded-tl-none bg-surface px-3 pt-2 pb-1.5 shadow-sm">
                <template v-if="preview.image">
                    <p v-if="broken" class="mb-2 rounded-sm bg-surface-container-high px-3 py-6 text-center text-xs text-on-surface-variant">A imagem do modelo não abriu agora.</p>
                    <img v-else :src="preview.image" alt="Imagem do modelo" class="mb-2 max-h-80 min-h-24 w-full rounded-sm bg-surface-container-high object-contain" @error="broken = true" />
                </template>
                <p v-if="preview.header" class="mb-1 text-sm font-semibold break-words">{{ preview.header }}</p>
                <p v-if="preview.body" class="text-sm leading-5 break-words text-on-surface" v-html="format(preview.body)" />
                <p v-else class="text-sm text-on-surface-variant italic">Escreva o texto da mensagem…</p>
                <p v-if="preview.footer" class="mt-1 text-xs text-on-surface-variant">{{ preview.footer }}</p>
                <p class="mt-0.5 flex items-center justify-end gap-1 text-xs text-on-surface-variant">10:24<CheckCheck :size="16" class="text-accent-600" aria-hidden="true" /></p>
            </div>
            <div v-for="(b, i) in preview.buttons" :key="i" class="mt-0.5 flex items-center justify-center gap-2 rounded-md bg-surface px-3 py-2 text-sm font-medium text-accent-600 shadow-sm">
                <component :is="auth || b.type === 'OTP' || b.type === 'COPY_CODE' ? Copy : b.type === 'QUICK_REPLY' ? Reply : ExternalLink" :size="18" class="shrink-0" aria-hidden="true" />{{ b.text }}
            </div>
        </div>
    </div>
</template>
