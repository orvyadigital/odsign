<script setup lang="ts">
import type { Component } from 'vue';
import { TONE_SOFT, type Tone } from '@/lib/tones';

/**
 * Círculo com ícone, no lugar do escrito à mão:
 *  - neutro, sem `tone`: o de toda lista (conta = Building2, plano = Package...), md nas listas e sm fora delas;
 *  - com `tone`, só quando a cor diz uma situação (ligada, "Tudo em dia", alerta) ou no destaque fora de lista (canal,
 *    cabeçalho): accent = contêiner do primary; success, danger, warning, info = fundo -100 com o ícone -600.
 * Tamanhos e ícone: xs 20/16 · sm 32/18 · md 40/20 · lg 56/28 (cabeçalho de página e de detalhe).
 * Decorativo (aria-hidden): o nome vem do texto ao lado.
 */
withDefaults(defineProps<{ icon: Component; tone?: Tone; size?: 'xs' | 'sm' | 'md' | 'lg' }>(), { size: 'md' });
const ICON = { xs: 16, sm: 18, md: 20, lg: 28 } as const;
</script>

<template>
    <span
        class="ods-avatar"
        :class="[`ods-avatar--${size}`, tone && TONE_SOFT[tone]]"
        aria-hidden="true"
        ><component :is="icon" :size="ICON[size]"
    /></span>
</template>
