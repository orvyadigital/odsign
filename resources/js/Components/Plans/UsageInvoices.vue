<script setup lang="ts">
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import UsageInvoiceDialog from '@/Components/Plans/UsageInvoiceDialog.vue';
import UiBadge from '@/Components/ui/UiBadge.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiCard from '@/Components/ui/UiCard.vue';
import UiTableScroll from '@/Components/ui/UiTableScroll.vue';
import { formatDate, money } from '@/lib/format';
import { invoiceNote, monthName, type UsageBilling } from './usage';

/** Faturas do Pague pelo uso e do excedente em Cobranças: o cartão, as faturas e a janela de cada uma. No "acessar como", só leitura. */
const props = defineProps<{ usage: UsageBilling; readonly: boolean }>();
const emit = defineEmits<{ card: [] }>();

const cardLabel = computed(() => props.usage.card?.label ?? null);
const closes = computed(() => formatDate(props.usage.closes_on));
const busy = ref(false);
const removeCard = () => router.delete(route('settings.plan.card.remove'), { preserveScroll: true, onStart: () => (busy.value = true), onFinish: () => (busy.value = false) });

const invoiceId = ref<number | null>(null);
const invoice = computed(() => props.usage.invoices.find((i) => i.id === invoiceId.value) ?? null);
const SHOWN = 3;
const all = ref(false);
const invoices = computed(() => (all.value ? props.usage.invoices : props.usage.invoices.filter((i, n) => n < SHOWN || i.payable)));
const TONES = { open: 'warning', overdue: 'danger', paid: 'success', carried: 'neutral', free: 'neutral', waived: 'neutral' } as const;
</script>

<template>
    <UiCard title="Faturas do uso" :padded="false">
        <template v-if="!readonly" #actions>
            <UiButton v-if="usage.card && !usage.card.needed" variant="ghost" :loading="busy" @click="removeCard">Remover cartão</UiButton>
            <UiButton variant="secondary" @click="emit('card')">{{ usage.card ? 'Trocar cartão' : 'Cadastrar cartão' }}</UiButton>
        </template>
        <p class="px-4 pb-4 text-sm text-on-surface-variant sm:px-6">{{ usage.card ? `Cobradas no cartão ${usage.card.label}.` : 'Nenhum cartão cadastrado.' }}<template v-if="!usage.invoices.length"> A primeira fatura fecha em {{ closes }}.</template></p>
        <UiTableScroll v-if="usage.invoices.length" label="Faturas do uso">
            <table class="ods-table">
                <thead>
                    <tr>
                        <th>Mês</th>
                        <th class="hidden text-right sm:table-cell">Envelopes</th>
                        <th class="text-right">Total</th>
                        <th class="hidden md:table-cell">Situação</th>
                        <th class="w-0"><span class="sr-only">Detalhes</span></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="i in invoices" :key="i.id">
                        <td class="w-full max-w-0">
                            <p class="first-letter:uppercase">{{ monthName(i.month) }}<template v-if="i.kind === 'overage'"> (excedente)</template></p>
                            <p class="mt-1 md:hidden"><UiBadge :tone="TONES[i.status]">{{ i.status_label }}</UiBadge></p>
                        </td>
                        <td class="hidden text-right tabular-nums sm:table-cell">{{ i.envelopes.toLocaleString('pt-BR') }}</td>
                        <td class="text-right whitespace-nowrap tabular-nums">{{ money(i.total) }}</td>
                        <td class="hidden whitespace-nowrap md:table-cell"><UiBadge v-tooltip="invoiceNote(i, cardLabel)" :tone="TONES[i.status]">{{ i.status_label }}</UiBadge></td>
                        <td class="text-right whitespace-nowrap">
                            <UiButton variant="link" @click="invoiceId = i.id">{{ i.payable && !readonly ? 'Pagar' : 'Ver' }}<span class="sr-only"> a fatura de {{ monthName(i.month) }}</span></UiButton>
                        </td>
                    </tr>
                </tbody>
            </table>
        </UiTableScroll>
        <template v-if="usage.invoices.length > invoices.length || all" #footer>
            <UiButton variant="ghost" :aria-expanded="all" @click="all = !all">{{ all ? 'Mostrar menos' : `Ver todas as ${usage.invoices.length} faturas` }}</UiButton>
        </template>
    </UiCard>
    <UsageInvoiceDialog :invoice="invoice" :card="cardLabel" :readonly="readonly" @close="invoiceId = null" @card="((invoiceId = null), emit('card'))" />
</template>
