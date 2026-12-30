<script setup lang="ts">
import { computed, useId } from 'vue';

/**
 * Faíscas da IA (Preencher com IA; redesenho de 30/12/2026): três faíscas de quatro pontas, soltas, sem fundo, no degradê do
 * primary. Ao abrir, a grande surge girando e as pequenas saltam dela; depois a grande respira com um brilho passando por dentro,
 * as pequenas piscam e pontos de luz se soltam. `active` acelera tudo (a leitura começando). Só cores da paleta, em matiz azul
 * (nunca lilás). Com o movimento reduzido, ficam paradas e inteiras.
 */
const props = withDefaults(defineProps<{ size?: number; active?: boolean }>(), { size: 96, active: false });

/** Faísca de quatro pontas com os lados curvos para dentro, centrada em (cx, cy) com raio r. */
function star(cx: number, cy: number, r: number): string {
    const k = r * 0.16;
    return [
        `M${cx} ${cy - r}`,
        `Q${cx + k} ${cy - k} ${cx + r} ${cy}`,
        `Q${cx + k} ${cy + k} ${cx} ${cy + r}`,
        `Q${cx - k} ${cy + k} ${cx - r} ${cy}`,
        `Q${cx - k} ${cy - k} ${cx} ${cy - r}Z`,
    ].join(' ');
}
const id = useId();
const main = star(21, 27, 16);
/** As duas pequenas: `from` é o caminho até o centro da grande, de onde elas saltam. */
const small = [
    { d: star(38, 11, 7), from: '-17px, 16px', delay: '.32s' },
    { d: star(39.5, 38.5, 4), from: '-18.5px, -11.5px', delay: '.44s' },
];
/** Pontos de luz: saem de perto da grande e somem para fora. */
const dots = [
    { cx: 10, cy: 14, r: 1.1, to: '-5px, -8px', delay: '.9s' },
    { cx: 30, cy: 19, r: 0.9, to: '3px, -11px', delay: '1.7s' },
    { cx: 9, cy: 38, r: 0.9, to: '-6px, 6px', delay: '2.4s' },
    { cx: 31, cy: 33, r: 1.1, to: '10px, -3px', delay: '3.1s' },
];
const style = computed(() => ({ width: `${props.size}px`, height: `${props.size}px` }));
</script>

<template>
    <svg viewBox="0 0 48 48" class="ods-ai-spark" :class="{ 'ods-ai-spark--active': active }" :style="style" aria-hidden="true">
        <defs>
            <linearGradient :id="`${id}-g`" x1="0" y1="0" x2="1" y2="1">
                <stop offset="0" class="ods-ai-spark-light" />
                <stop offset=".55" class="ods-ai-spark-deep" />
            </linearGradient>
            <linearGradient :id="`${id}-s`">
                <stop offset="0" class="ods-ai-spark-glint" stop-opacity="0" />
                <stop offset=".5" class="ods-ai-spark-glint" stop-opacity=".7" />
                <stop offset="1" class="ods-ai-spark-glint" stop-opacity="0" />
            </linearGradient>
            <clipPath :id="`${id}-c`"><path :d="main" /></clipPath>
        </defs>
        <circle v-for="(p, i) in dots" :key="i" class="ods-ai-spark-dot" :cx="p.cx" :cy="p.cy" :r="p.r" :style="{ '--to': p.to, animationDelay: p.delay }" />
        <g class="ods-ai-spark-in">
            <g class="ods-ai-spark-main">
                <path :d="main" :fill="`url(#${id}-g)`" />
                <g :clip-path="`url(#${id}-c)`"><rect class="ods-ai-spark-sheen" x="-18" y="6" width="14" height="42" :fill="`url(#${id}-s)`" /></g>
            </g>
        </g>
        <g v-for="(s, i) in small" :key="i" class="ods-ai-spark-out" :style="{ '--from': s.from, animationDelay: s.delay }">
            <path class="ods-ai-spark-small" :d="s.d" :fill="`url(#${id}-g)`" :style="{ animationDelay: `${1.1 + i * 0.8}s` }" />
        </g>
    </svg>
</template>
