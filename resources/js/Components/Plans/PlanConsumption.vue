<script setup lang="ts">
import { computed } from 'vue';
import { Link2, Send, Sms, Users, WhatsApp } from '@/icons';
import UiButton from '@/Components/ui/UiButton.vue';
import UiCard from '@/Components/ui/UiCard.vue';
import UiProgress from '@/Components/ui/UiProgress.vue';
import { formatDate, money } from '@/lib/format';
import { usageTone } from '@/lib/tones';
import { monthName, type UsageBilling } from './usage';

/**
 * O consumo do mês em Plano e cobrança, num lugar só (30/12/2026): uma linha por recurso, com o usado, o limite (e a barra) e,
 * para quem paga por envelope, quanto cada um custa. Em cima, no Pague pelo uso e no excedente, o valor do mês até agora e
 * quando ele é cobrado; os preços ficam na janela **Ver valores**.
 */
interface Quota {
    used: number;
    limit: number | null;
}
const props = defineProps<{
    usage: Record<'envelopes' | 'users' | 'whatsapp' | 'sms', Quota>;
    links: { links: Quota; custom: Quota } | null;
    billing: UsageBilling | null;
    /** Envios parados: o limite 0 dos envelopes não quer dizer "não incluído". */
    paused: boolean;
    /** Hoje, no horário de Brasília (aaaa-mm-dd). */
    today: string;
}>();
const emit = defineEmits<{ prices: [] }>();

const num = (v: number) => v.toLocaleString('pt-BR', { maximumFractionDigits: 1 });
/** O mês em curso que vira fatura: o do Pague pelo uso ou, num plano com mensalidade, o do excedente. */
const month = computed(() => {
    const b = props.billing;
    return !b ? null : b.on ? b.current : b.overage?.on ? b.overage.current : null;
});
const total = computed(() => (month.value ? month.value.amount + (props.billing?.balance.carried ?? 0) : 0));
const small = computed(() => total.value > 0 && total.value < (props.billing?.price.minimum ?? 0));

const rows = computed(() => {
    const m = month.value;
    const on = !!props.billing?.on;
    const extra = (key: 'link' | 'custom') => m?.extras.find((e) => e.key === key) ?? null;
    const lines = m?.lines ?? [];
    const list = [
        {
            key: 'envelopes',
            label: 'Envelopes',
            icon: Send,
            ...props.usage.envelopes,
            // Só o que é cobrado: "5 grátis · 9 × R$ 1,99"; no excedente, "3 além do limite × R$ 1,99".
            detail: [m?.free ? `${num(m.free)} grátis` : null, ...lines.map((l) => `${num(l.quantity)}${on ? '' : ' além do limite'} × ${money(l.price)}`)].filter(Boolean).join(' · '),
            amount: m ? lines.reduce((sum, l) => sum + l.amount, 0) : null,
        },
        ...(props.links
            ? ([
                  ['link', 'Links curtos', props.links.links],
                  ['custom', 'Finais personalizados', props.links.custom],
              ] as const).map(([key, label, quota]) => {
                  const e = on ? extra(key) : null;
                  return { key, label, icon: Link2, ...quota, detail: e ? `${num(e.quantity)} × ${money(e.price)}` : '', amount: on ? (e?.amount ?? 0) : null };
              })
            : []),
        { key: 'users', label: 'Usuários', icon: Users, ...props.usage.users, detail: '', amount: null },
        { key: 'whatsapp', label: 'WhatsApp', icon: WhatsApp, ...props.usage.whatsapp, detail: '', amount: null },
        { key: 'sms', label: 'SMS', icon: Sms, ...props.usage.sms, detail: '', amount: null },
    ];
    return list.map((r) => {
        // Os finais personalizados são por vez, e não por mês: usar todos é o normal, sem barra nem alerta.
        const pct = r.limit && r.key !== 'custom' ? Math.min(100, Math.round((r.used / r.limit) * 100)) : null;
        const free = on && r.amount === null ? 'Incluído' : 'Ilimitado';
        const note = r.amount !== null ? money(r.amount) : r.limit === null ? free : r.limit === 0 ? (r.key === 'envelopes' && props.paused ? 'Envios parados' : 'Não incluído') : r.key === 'custom' ? 'Por vez' : `${pct}% usado`;
        return { ...r, pct, note };
    });
});
</script>

<template>
    <UiCard :title="`Consumo de ${monthName(today)}`">
        <template v-if="billing?.on" #actions>
            <UiButton variant="secondary" @click="emit('prices')">Ver valores</UiButton>
        </template>
        <div v-if="month && billing" class="mb-4 flex flex-wrap items-end justify-between gap-x-10 gap-y-3 border-b border-outline-variant pb-6">
            <div>
                <p class="text-sm text-on-surface-variant">{{ billing.on ? 'Total até agora' : 'Excedente até agora' }}</p>
                <p class="text-3xl font-semibold tabular-nums">{{ money(total) }}</p>
                <p v-if="billing.balance.carried" class="text-sm text-on-surface-variant">Inclui {{ money(billing.balance.carried) }} de meses anteriores.</p>
            </div>
            <p class="text-sm text-on-surface-variant sm:text-right">
                A fatura fecha em <b class="font-medium text-on-surface">{{ formatDate(billing.closes_on) }}</b>.
                <span class="block">
                    <template v-if="small">Abaixo de {{ money(billing.price.minimum) }}, o valor passa para o mês seguinte.</template>
                    <template v-else>{{ billing.card ? `Cobrança no cartão ${billing.card.label}, no mesmo dia.` : 'Cadastre um cartão em Cobranças.' }}</template>
                </span>
            </p>
        </div>
        <ul class="divide-y divide-outline-variant">
            <li v-for="r in rows" :key="r.key" class="flex items-center gap-4 py-3 first:pt-0 last:pb-0">
                <span class="grid size-10 shrink-0 place-items-center rounded-full bg-surface-container-high text-on-surface-variant" aria-hidden="true"><component :is="r.icon" :size="20" /></span>
                <div class="min-w-0 flex-1">
                    <div class="flex items-center justify-between gap-4 text-sm tabular-nums">
                        <div class="min-w-0">
                            <p class="font-medium">{{ r.label }}</p>
                            <p v-if="r.detail" class="text-on-surface-variant">{{ r.detail }}</p>
                        </div>
                        <div class="shrink-0 text-right">
                            <p class="font-medium">{{ num(r.used) }}<span v-if="r.limit" class="font-normal text-on-surface-variant"> de {{ num(r.limit) }}</span></p>
                            <p :class="r.amount === null && (r.pct ?? 0) >= 90 ? 'font-medium text-danger-600' : 'text-on-surface-variant'">{{ r.note }}</p>
                        </div>
                    </div>
                    <UiProgress v-if="r.pct !== null" class="mt-2" :value="r.pct" :tone="usageTone(r.pct)" />
                </div>
            </li>
        </ul>
        <p v-if="billing?.on && billing.cap !== null" class="mt-4 text-sm text-on-surface-variant">O limite de envelopes vale até você pagar a primeira fatura.</p>
    </UiCard>
</template>
