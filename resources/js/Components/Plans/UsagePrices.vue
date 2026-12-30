<script setup lang="ts">
import UiDetail from '@/Components/ui/UiDetail.vue';
import { money } from '@/lib/format';
import { envelopes, monthName, tierRows, type UsageBilling } from './usage';

/** Os preços do Pague pelo uso, iguais na janela Ver valores e na de ativar: os grátis, as faixas por envelope e os links curtos. */
defineProps<{ usage: UsageBilling }>();
</script>

<template>
    <div class="ods-detail-summary space-y-4 text-sm">
        <div>
            <p class="mb-2 font-medium">Preço de cada envelope no mês</p>
            <dl class="space-y-2">
                <UiDetail v-if="usage.free_until" :label="`${envelopes(usage.price.free_envelopes)} por mês, até ${monthName(usage.free_until)}`"><span class="font-medium">Grátis</span></UiDetail>
                <UiDetail v-for="t in tierRows(usage.price.tiers)" :key="t.key" :label="t.label"><span class="font-medium tabular-nums">{{ t.price }}</span></UiDetail>
            </dl>
        </div>
        <div v-if="usage.price.link !== null" class="border-t border-outline-variant pt-4">
            <p class="mb-2 font-medium">Links curtos</p>
            <dl class="space-y-2">
                <UiDetail label="Cada link criado"><span class="font-medium tabular-nums">{{ money(usage.price.link) }}</span></UiDetail>
                <UiDetail label="Final personalizado, por mês"><span class="font-medium tabular-nums">{{ money(usage.price.custom_link) }}</span></UiDetail>
            </dl>
        </div>
    </div>
</template>
