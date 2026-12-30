<script setup lang="ts">
import UiAlert from '@/Components/ui/UiAlert.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import { formatDate, money } from '@/lib/format';
import { envelopes, tierRows, type UsageBilling } from './usage';

/** Avisos do Pague pelo uso e do excedente em Plano e consumo: a troca marcada, o preço novo e um plano mensal mais barato. */
defineProps<{ usage: UsageBilling; planName: string | null; readonly: boolean }>();
</script>

<template>
    <UiAlert v-if="usage.starts_on && !usage.on" tone="info" title="Pague pelo uso marcado">
        Começa em <b>{{ formatDate(usage.starts_on) }}</b>, no fim do período já pago do {{ planName }}. Para continuar no plano atual, use Desfazer cancelamento.
    </UiAlert>
    <UiAlert v-if="usage.next_price && (usage.on || usage.overage?.on)" tone="info" :title="`Novos preços a partir de ${formatDate(usage.next_price.starts_on)}`">
        <template v-if="usage.on">
            {{ tierRows(usage.next_price.tiers).map((t) => `${t.label}: ${t.price}`).join('; ') }}<template v-if="usage.next_price.link !== null">; link curto: {{ money(usage.next_price.link) }}; final personalizado: {{ money(usage.next_price.custom_link) }} por mês</template>.
        </template>
        <template v-else>Excedente: {{ money(usage.next_price.overage) }} por envelope.</template>
        O que for usado antes segue nos preços de hoje.
    </UiAlert>
    <UiAlert v-if="usage.cheaper" tone="info" :title="`O plano ${usage.cheaper.plan} sairia mais barato neste mês`">
        Com {{ envelopes(usage.cheaper.envelopes) }}, você paga {{ money(usage.cheaper.cost) }}; no {{ usage.cheaper.plan }}, seriam {{ money(usage.cheaper.price) }} por mês.
        <template v-if="!readonly" #action>
            <UiButton variant="ghost" :href="route('settings.plan.payment', { plano: usage.cheaper.plan_id })">Ver o {{ usage.cheaper.plan }}</UiButton>
        </template>
    </UiAlert>
</template>
