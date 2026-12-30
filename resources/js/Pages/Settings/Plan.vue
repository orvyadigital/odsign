<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Barcode, Check, Clock, CreditCard, ExternalLink, Package, QrCode } from '@/icons';
import SettingsLayout from '@/Layouts/SettingsLayout.vue';
import PlanCompare from '@/Components/Plans/PlanCompare.vue';
import PlanConsumption from '@/Components/Plans/PlanConsumption.vue';
import PlanIncluded from '@/Components/Plans/PlanIncluded.vue';
import PlanQuotas from '@/Components/Plans/PlanQuotas.vue';
import UsageDialog from '@/Components/Plans/UsageDialog.vue';
import UsageInvoices from '@/Components/Plans/UsageInvoices.vue';
import UsageNotices from '@/Components/Plans/UsageNotices.vue';
import UsagePrices from '@/Components/Plans/UsagePrices.vue';
import type { UsageBilling } from '@/Components/Plans/usage';
import { unlimitedPhrase, type PlanComparison, type PlanIncluded as Included, type PlanQuota, type PlanUnlimited } from '@/Components/Plans/plans';
import UiAlert from '@/Components/ui/UiAlert.vue';
import UiBadge from '@/Components/ui/UiBadge.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiCard from '@/Components/ui/UiCard.vue';
import UiCollapse from '@/Components/ui/UiCollapse.vue';
import UiCollapseHeading from '@/Components/ui/UiCollapseHeading.vue';
import UiDetail from '@/Components/ui/UiDetail.vue';
import UiSegmented from '@/Components/ui/UiSegmented.vue';
import UiModal from '@/Components/ui/UiModal.vue';
import UiPageTabs from '@/Components/ui/UiPageTabs.vue';
import UiSwitch from '@/Components/ui/UiSwitch.vue';
import UiTableScroll from '@/Components/ui/UiTableScroll.vue';
import UiTooltip from '@/Components/ui/UiTooltip.vue';
import { useTabUrl } from '@/composables/useTabUrl';
import { formatDate, money } from '@/lib/format';
import { scrollToElement } from '@/lib/scroll';
import { billingTone } from '@/lib/tones';

/**
 * Configurações › Plano e cobrança, em três abas (30/12/2026): Plano e consumo (o plano atual, o uso do mês e o excedente),
 * Cobranças (as mensalidades, as faturas do uso e o cartão) e Planos (os que estão à venda e o Pague pelo uso). A aba fica no
 * endereço (`?tab=cobrancas`, `?tab=planos`); os avisos que pedem uma ação ficam acima delas, à vista em qualquer uma.
 */

interface Offer {
    key: string;
    name: string;
    description: string | null;
    badge: string | null;
    benefits: string[];
    cta: string;
    free: boolean;
    // Plano gratuito de entrada: vale este número de dias, só no cadastro.
    free_days?: number | null;
    purchasable: boolean;
    // price já com o desconto do plano (list_price = de tabela); trial_days = teste grátis do ciclo (0 = sem teste).
    monthly: { plan_id: number; price: number; list_price: number; discount_pct: number; trial_days: number } | null;
    yearly: { plan_id: number; price: number; list_price: number; discount_pct: number; trial_days: number; per_month: number; savings_pct: number | null; savings_value: number | null; months_free: number | null } | null;
    highlights: string[];
    // Limites do cartão (os ilimitados em destaque) e "Tudo do plano anterior, e mais", sem o que vale em todos os planos.
    quotas: PlanQuota[];
    extras: string[];
    previous: string | null;
}
type Cycle = 'yearly' | 'monthly';

type PayMethod = 'credit_card' | 'pix' | 'boleto';

const props = defineProps<{
    account: { name: string; has_document: boolean };
    plan: { id: number; name: string; cycle: string; price: number; free: boolean } | null;
    // coupon: cupom da contratação (vale em todas as renovações enquanto plano e ciclo forem mantidos).
    subscription: { status: string; status_label: string; value: number; next_due_date: string | null; courtesy: boolean; method: PayMethod | 'other' | null; pix_auto: boolean; coupon: { code: string; pct: number; discount: number } | null } | null;
    pending: { id: number; plan: string | null; cycle: string | null; method: 'credit_card' | 'pix' | 'boleto' | 'other'; value: number; coupon: { code: string; pct: number; discount: number } | null; created_at: string | null; invoice_url: string | null } | null;
    usage: Record<'envelopes' | 'users' | 'whatsapp' | 'sms', { used: number; limit: number | null }>;
    /** Links curtos: os criados no mês e os finais personalizados da conta (null sem eles), e o que muda neles em cada plano. */
    links: { links: { used: number; limit: number | null }; custom: { used: number; limit: number | null } } | null;
    linksAfter: Record<number, string>;
    /** A cobrança vencida mais antiga, com o último dia para pagar antes de os envios pararem (null com a regra desligada) ou se eles já pararam. */
    overdue: { count: number; value: number; due_date: string | null; last_day: string | null; paused: boolean; invoice_url: string | null } | null;
    payments: { id: number; description: string | null; value: number; due_date: string | null; status: string; status_label: string; invoice_url: string | null; debit: boolean; checkout: boolean }[];
    // included/comparison: "Incluído em todos os planos" e o comparativo (só o que muda), os mesmos do site.
    catalog: { offers: Offer[]; max_savings_pct: number | null; comparison?: PlanComparison; included?: Included; unlimited?: PlanUnlimited };
    selected: { plan_id: number; cycle: Cycle } | null;
    // Pague pelo uso e excedente, só nas contas liberadas (UsageScreens); payer: o CPF ou CNPJ e o celular que já vêm no cartão.
    usageBilling: UsageBilling | null;
    payer: { document: string | null; phone: string | null };
    // Cupom vindo de um link (?cupom=): segue para a página de pagamento, que confere e aplica.
    coupon: string | null;
    checkoutAvailable: boolean;
    supportUrl: string | null;
    /** Hoje, no horário de Brasília (aaaa-mm-dd). */
    today: string;
    trial: { plan_id: number; plan: string | null; cycle: string | null; until: string | null; days_left: number | null; fallback: string | null } | null;
    // Plano menor: começa em `on`, o próximo vencimento, sem pagar agora (preço por plano; `open`: abre a confirmação), e a mudança já marcada.
    change: { on: string; plans: Record<number, number>; open: number | null } | null;
    scheduled: { plan_id: number; plan: string; on: string; value: number } | null;
    // Trocar o cartão ou a forma de pagamento; `card_fee`: a mensalidade que se paga com o cartão novo (sem ela, o cartão espera).
    methodChange: { card_fee: { value: number; due_date: string | null } | null } | null;
    trialEnded: { plan: string | null } | null;
    trialAvailable: boolean;
    /** Chegou por uma indicação: no primeiro pagamento de um plano pago, a mensalidade seguinte sai grátis. */
    referralWelcome: boolean;
    freePeriod: { until: string; days_left: number | null; ended: boolean } | null;
    awaitingPlan: { reason: string | null; plan: string | null } | null;
    // Cancelar plano: até quando o plano segue (o vencimento já pago; com a mensalidade vencida, hoje) e o que vem depois.
    // refund: nos 7 dias do arrependimento, até quando pedir o valor de volta, e onde.
    cancellation: { ends_at: string; unpaid: boolean; debiting: boolean; fallback: string | null; links: string | null; pending: string | null; refund: { until: string; url: string } | null } | null;
    // Plano já cancelado, ainda em vigor até `until` (sem renovação); `resumable`: dá para desfazer (até o último dia), com a
    // próxima cobrança de `value` em `resume_due`.
    canceled: { plan: string | null; until: string | null; canceled_at: string | null; fallback: string | null; resumable: boolean; resume_due: string; value: number } | null;
}>();

// Anual é sempre o ponto de partida; só começa no mensal quando a pessoa escolheu um plano mensal no site.
const cycle = ref<Cycle>(props.selected?.cycle === 'monthly' ? 'monthly' : 'yearly');
const CYCLES = [
    { value: 'yearly', label: 'Anual' },
    { value: 'monthly', label: 'Mensal' },
];
const offers = computed(() => props.catalog.offers);
// Com cinco planos, quatro colunas deixariam o último sozinho: 3 + 2 nas telas médias e os cinco lado a lado nas largas.
const offerGrid = computed(() => (offers.value.length > 4 ? 'md:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5' : 'md:grid-cols-2 xl:grid-cols-4'));
const hasYearly = computed(() => offers.value.some((o) => o.yearly));

/** Plano (id) que vale para o ciclo escolhido; ofertas sem a periodicidade escolhida caem na outra. */
function planFor(o: Offer): { id: number; cycle: Cycle; price: number; trial_days: number } | null {
    if (o.free && o.monthly) return { id: o.monthly.plan_id, cycle: 'monthly', price: 0, trial_days: 0 };
    if (cycle.value === 'yearly' && o.yearly) return { id: o.yearly.plan_id, cycle: 'yearly', price: o.yearly.price, trial_days: o.yearly.trial_days };
    if (o.monthly) return { id: o.monthly.plan_id, cycle: 'monthly', price: o.monthly.price, trial_days: o.monthly.trial_days };
    if (o.yearly) return { id: o.yearly.plan_id, cycle: 'yearly', price: o.yearly.price, trial_days: o.yearly.trial_days };
    return null;
}
const isCurrent = (o: Offer) => !!props.plan && [o.monthly?.plan_id, o.yearly?.plan_id].includes(props.plan.id);
// No teste grátis (ou com ele encerrado sem assinatura) o plano atual também se contrata: é assim que o teste vira assinatura.
const buysCurrent = computed(() => !!props.trial || !!props.trialEnded);
// Envios pausados até assinar um plano pago (teste grátis ou dias grátis encerrados), antes de a rotina da noite rodar.
const paused = computed(() => !props.awaitingPlan && (!!props.trialEnded || !!props.freePeriod?.ended));
const sendingPaused = computed(() => paused.value || !!props.awaitingPlan || !!props.overdue?.paused);
const isCurrentExact = (o: Offer) => !!props.plan && planFor(o)?.id === props.plan.id && !buysCurrent.value;
const isSelected = (o: Offer) => !!props.selected && [o.monthly?.plan_id, o.yearly?.plan_id].includes(props.selected.plan_id);
const paidNow = computed(() => !!props.plan && !props.plan.free && !buysCurrent.value);
/** Dias de teste grátis que a conta pode usar neste cartão (0 = sem teste ou já usado). */
const trialFor = (o: Offer) => (props.trialAvailable && o.purchasable && !o.free && !isCurrent(o) ? (planFor(o)?.trial_days ?? 0) : 0);
/** Dias em texto; anos inteiros em anos ("1 ano", como no plano gratuito). */
const days = (n: number) => (n >= 365 && n % 365 === 0 ? (n === 365 ? '1 ano' : `${n / 365} anos`) : n === 1 ? '1 dia' : `${n} dias`);

// Teste grátis: confirmação antes de começar (é um por conta).
const trialOffer = ref<Offer | null>(null);
const trialOpen = computed({ get: () => !!trialOffer.value, set: (v) => !v && (trialOffer.value = null) });
const starting = ref(false);
function startTrial() {
    const p = trialOffer.value && planFor(trialOffer.value);
    if (!p) return;
    router.post(route('settings.plan.trial'), { plan_id: p.id }, {
        preserveScroll: true,
        onStart: () => (starting.value = true),
        onFinish: () => ((starting.value = false), (trialOffer.value = null)),
    });
}

/** Contratar leva à página de pagamento do app (cartão, Pix ou boleto), com o plano e o ciclo escolhidos. */
function choose(o: Offer) {
    const p = planFor(o);
    if (p && props.change && p.id in props.change.plans) changeTo.value = { id: p.id, name: o.name };
    else if (p) router.visit(route('settings.plan.payment', props.coupon ? { plano: p.id, cupom: props.coupon } : { plano: p.id }));
}

// Plano menor: a confirmação diz quando ele começa e quanto custa; nada é cobrado agora.
const opened = props.change?.open ? offers.value.find((o) => [o.monthly?.plan_id, o.yearly?.plan_id].includes(props.change!.open!)) : undefined;
const changeTo = ref<{ id: number; name: string } | null>(opened && props.change!.open! in props.change!.plans ? { id: props.change!.open!, name: opened.name } : null);
const changeOpen = computed({ get: () => !!changeTo.value, set: (v) => !v && (changeTo.value = null) });
const changing = ref(false);
const busyChanging = { preserveScroll: true, onStart: () => (changing.value = true), onFinish: () => ((changing.value = false), (changeTo.value = null)) };
const changePlan = () => changeTo.value && router.post(route('settings.plan.change'), { plan_id: changeTo.value.id }, busyChanging);
const keepPlan = () => router.post(route('settings.plan.keep'), {}, busyChanging);
const isScheduled = (o: Offer) => !!props.scheduled && planFor(o)?.id === props.scheduled.plan_id;

// Trocar a forma de pagamento: Pix e boleto valem na hora; o cartão se informa na página do Asaas, ao pagar a próxima cobrança.
const METHODS: { value: PayMethod; label: string; icon: typeof CreditCard }[] = [
    { value: 'credit_card', label: 'Cartão de crédito', icon: CreditCard },
    { value: 'pix', label: 'Pix', icon: QrCode },
    { value: 'boleto', label: 'Boleto', icon: Barcode },
];
const methodLabel = computed(() => (props.subscription?.pix_auto ? 'Pix Automático' : null) ?? METHODS.find((m) => m.value === props.subscription?.method)?.label ?? 'Link de pagamento');
const methodOpen = ref(false);
const method = ref<PayMethod | null>(null);
const savingMethod = ref(false);
function openMethod() {
    method.value = null;
    methodOpen.value = true;
}
const saveMethod = () =>
    router.post(route('settings.plan.method'), { method: method.value }, { preserveScroll: true, onStart: () => (savingMethod.value = true), onSuccess: () => (methodOpen.value = false), onFinish: () => (savingMethod.value = false) });

const cancelingPending = ref(false);
function cancelPending() {
    router.post(route('settings.plan.cancel'), {}, { preserveScroll: true, onStart: () => (cancelingPending.value = true), onFinish: () => (cancelingPending.value = false) });
}

// Cancelar o plano: confirmação com o que acontece (a cobrança recorrente para na hora e o plano segue até o vencimento pago).
// No "acessar como", o botão não aparece (cancelar é decisão do próprio cliente; o servidor também recusa).
const cancelOpen = ref(false);
const canceling = ref(false);
function cancelPlan() {
    router.post(route('settings.plan.cancel-subscription'), {}, {
        preserveScroll: true,
        onStart: () => (canceling.value = true),
        onFinish: () => ((canceling.value = false), (cancelOpen.value = false)),
    });
}

// Desfazer o cancelamento (até o último dia): a renovação volta como antes, com a próxima cobrança no vencimento de sempre.
const resumeOpen = ref(false);
const resuming = ref(false);
function resumePlan() {
    router.post(route('settings.plan.resume'), {}, {
        preserveScroll: true,
        onStart: () => (resuming.value = true),
        onFinish: () => ((resuming.value = false), (resumeOpen.value = false)),
    });
}
const blockedReason = (): string | null => (props.checkoutAvailable ? null : 'A contratação online está indisponível no momento. Fale com o suporte.');
const cycleLabel = (c: string | null) => (c === 'yearly' ? 'anual' : 'mensal');
const pctYearly = computed(() => props.catalog.max_savings_pct);

// O que vale em todos os planos (destaque do título e "Incluído em todos os planos") e o comparativo, aberto sob demanda.
const allUnlimited = computed(() => unlimitedPhrase(props.catalog.unlimited));
const included = computed(() => props.catalog.included ?? null);
const hasIncluded = computed(() => !!included.value && (included.value.highlights.length > 0 || Object.keys(included.value.groups).length > 0));
const comparison = computed(() => props.catalog.comparison ?? {});
const hasComparison = computed(() => offers.value.length > 1 && Object.keys(comparison.value).length > 0);
const compareOpen = ref(false);
const comparePlans = computed(() => offers.value.map((o) => ({ key: o.key, name: o.name, badge: o.badge, current: isCurrent(o) })));
// "Incluído em todos os planos" fica recolhido (é igual em todos e não muda a escolha); o link do cartão abre e leva até ele.
const includedOpen = ref(false);
const includedCount = computed(() => (included.value ? included.value.highlights.length + Object.values(included.value.groups).reduce((n, items) => n + items.length, 0) : 0));
const includedText = computed(() => `O que vem em qualquer plano: ${includedCount.value === 1 ? '1 recurso' : `${includedCount.value} recursos`}.`);
function showIncluded() {
    includedOpen.value = true;
    scrollToElement(document.getElementById('incluido-planos'), 'start');
}

// Pague pelo uso: ativar, o cartão e o excedente numa janela; os valores e o cancelamento, cada um na sua.
const impersonating = computed(() => !!usePage().props.auth.impersonating);
const usageMode = ref<'usage' | 'overage' | 'card' | null>(props.usageBilling?.open && !impersonating.value ? 'usage' : null);
const pricesOpen = ref(false);
const leaveOpen = ref(false);
const usageBusy = ref(false);
const trackUsage = { preserveScroll: true, onStart: () => (usageBusy.value = true), onFinish: () => (usageBusy.value = false) };
/** O que vem na próxima fatura: o mês em curso e o que ficou abaixo do mínimo. As já fechadas seguem a pagar na aba Cobranças. */
const nextInvoice = computed(() => (props.usageBilling ? props.usageBilling.balance.current + props.usageBilling.balance.carried : 0));
const leaveUsage = () => router.post(route('settings.plan.usage.leave'), {}, { ...trackUsage, onSuccess: () => (leaveOpen.value = false) });
/** Ligar pede a confirmação do preço; desligar vale na hora. */
const overage = computed({
    get: () => !!props.usageBilling?.overage?.on,
    set: (on) => (on ? (usageMode.value = 'overage') : router.post(route('settings.plan.overage'), { on: false }, trackUsage)),
});
const usageOffered = computed(() => !!props.usageBilling && props.usageBilling.offered && !props.usageBilling.on && !props.usageBilling.starts_on);

// Abas. Quem vem com um plano escolhido, ou com os envios parados, começa em Planos; com uma fatura do uso a pagar, em Cobranças.
const usageBills = computed(() => !!props.usageBilling && (props.usageBilling.on || !!props.usageBilling.card || props.usageBilling.invoices.length > 0));
const billsPending = computed(() => props.payments.some((p) => p.status === 'overdue') || !!props.usageBilling?.invoices.some((i) => i.payable || i.status === 'overdue'));
const tabs = computed(() => [
    { key: 'consumo', label: 'Plano e consumo' },
    ...(props.payments.length || usageBills.value ? [{ key: 'cobrancas', label: 'Cobranças', tone: billsPending.value ? ('danger' as const) : null, toneLabel: 'há cobrança a pagar' }] : []),
    { key: 'planos', label: 'Planos' },
]);
const firstTab = () => {
    if (props.selected || props.usageBilling?.open || props.change?.open || paused.value || props.awaitingPlan) return 'planos';
    return props.usageBilling?.invoices.some((i) => i.payable) ? 'cobrancas' : 'consumo';
};
const tab = useTabUrl(firstTab(), tabs.value.map((t) => t.key));
// Ativado o Pague pelo uso, a pessoa vê o consumo; a aba que deixou de existir (o cartão removido, sem faturas) volta à primeira.
watch(() => props.usageBilling?.on, (on) => on && (tab.value = 'consumo'));
watch(tabs, (list) => !list.some((t) => t.key === tab.value) && (tab.value = 'consumo'));

// Mensalidade vencida: até quando pagar (a data que já passou vira "agora"; os envios estão para parar).
const payBy = computed(() => {
    const day = props.overdue?.last_day;
    if (!day) return null;
    return day > props.today ? `até ${formatDate(day)}` : day === props.today ? 'hoje' : 'agora';
});
const dueLabel = computed(() => ((props.subscription?.next_due_date ?? '') < props.today ? 'Venceu em' : 'Próximo vencimento'));

// Cobranças: as 3 mais recentes e as que esperam pagamento; o resto abre em "Ver todas".
const PAYMENTS_SHOWN = 3;
const allPayments = ref(false);
const visiblePayments = computed(() => (allPayments.value ? props.payments : props.payments.filter((p, i) => i < PAYMENTS_SHOWN || p.status === 'pending' || p.status === 'overdue')));
const morePayments = computed(() => props.payments.length > visiblePayments.value.length || allPayments.value);
// A mesma cor da situação que o Superadmin mostra para a cobrança e a assinatura (lib/tones).
const paymentTone = billingTone;
const subscriptionTone = computed(() => billingTone(props.subscription?.status));
</script>

<template>
    <Head title="Plano e cobrança" />
    <SettingsLayout title="Plano e cobrança">
        <div class="mb-6 grid grid-cols-1 gap-6 empty:hidden">
            <UiAlert v-if="overdue" tone="danger" :title="overdue.count === 1 ? 'Cobrança vencida' : `${overdue.count.toLocaleString('pt-BR')} cobranças vencidas`">
                {{ overdue.count === 1 ? 'A cobrança' : 'A mais antiga' }} de <b>{{ money(overdue.value) }}</b> venceu em {{ formatDate(overdue.due_date) }}.
                <template v-if="overdue.paused">O envio de envelopes está parado e volta assim que {{ overdue.count === 1 ? 'ela for paga' : 'todas forem pagas' }}. Os documentos continuam disponíveis.</template>
                <template v-else-if="payBy">Pague <b>{{ payBy }}</b> para o envio de envelopes não parar.</template>
                <template v-if="!overdue.invoice_url"> Para pagar, fale com o suporte.</template>
                <template v-if="overdue.invoice_url || supportUrl" #action>
                    <UiButton v-if="overdue.invoice_url" variant="ghost" external :href="overdue.invoice_url" target="_blank" rel="noopener">Pagar agora<span class="sr-only"> (abre em outra aba)</span></UiButton>
                    <UiButton v-else variant="ghost" external :href="supportUrl!" target="_blank" rel="noopener">Falar com o suporte<span class="sr-only"> (abre em outra aba)</span></UiButton>
                </template>
            </UiAlert>

            <UiAlert v-if="pending" tone="warning" title="Aguardando pagamento">
                Pedido do plano <b>{{ pending.plan }}</b> ({{ cycleLabel(pending.cycle) }}) de <b>{{ money(pending.value) }}</b><template v-if="pending.coupon">, com o cupom {{ pending.coupon.code }}</template>. O novo plano é ativado assim que o pagamento for confirmado; até lá
                seu plano atual continua valendo.<template v-if="pending.method === 'boleto'"> Se você já pagou o boleto, aguarde: o banco leva até 3 dias úteis para confirmar.</template>
                <template #action>
                    <UiButton variant="ghost" :loading="cancelingPending" @click="cancelPending">Cancelar pedido</UiButton>
                    <UiButton variant="ghost" :href="route('settings.plan.payment')">Pagar agora</UiButton>
                </template>
            </UiAlert>

            <UiAlert v-if="canceled" tone="warning" title="Plano cancelado">
                <p>
                    Você continua com o plano <b>{{ canceled.plan }}</b>, com todos os recursos, até <b>{{ formatDate(canceled.until) }}</b>. A cobrança recorrente já foi cancelada:
                    nenhuma nova cobrança será feita.
                    {{ canceled.fallback ? `Depois dessa data, a conta vai para o plano ${canceled.fallback}.` : 'Depois dessa data, o envio de envelopes para até você contratar um plano; seus envelopes, documentos e modelos continuam disponíveis.' }}
                </p>
                <p v-if="canceled.resumable && !impersonating" class="mt-2">Mudou de ideia? Desfaça o cancelamento até {{ formatDate(canceled.until) }}: a renovação volta como antes, sem perder nenhum dia.</p>
                <template v-if="canceled.resumable && !impersonating" #action>
                    <UiButton variant="ghost" @click="resumeOpen = true">Desfazer cancelamento</UiButton>
                </template>
            </UiAlert>

            <UiAlert v-if="scheduled" tone="info" title="Mudança de plano marcada">
                O plano <b>{{ scheduled.plan }}</b> começa em <b>{{ formatDate(scheduled.on) }}</b>, por {{ money(scheduled.value) }}. Até lá, você continua com o {{ plan?.name }}, com todos os recursos.
                <template v-if="!impersonating" #action>
                    <UiButton variant="ghost" :loading="changing" @click="keepPlan">Continuar no {{ plan?.name }}</UiButton>
                </template>
            </UiAlert>

            <UiAlert v-if="trial" tone="info" :title="`Teste grátis do plano ${trial.plan}`">
                <p>
                    <template v-if="trial.days_left === 1">Hoje é o último dia do teste.</template>
                    <template v-else>Faltam <b>{{ trial.days_left }} dias</b> (vai até {{ formatDate(trial.until) }}).</template>
                    Assine para continuar com o plano sem interrupção; sem assinatura, a conta
                    {{ trial.fallback ? `volta ao plano ${trial.fallback}` : 'para de enviar envelopes' }} no fim do teste. Ao assinar, a cobrança começa no dia e o teste termina.
                </p>
                <template v-if="checkoutAvailable" #action>
                    <UiButton variant="ghost" :href="route('settings.plan.payment', { plano: trial.plan_id })">Assinar agora</UiButton>
                </template>
            </UiAlert>
            <UiAlert v-else-if="awaitingPlan" tone="danger" title="Envios parados">
                <p>
                    {{
                        awaitingPlan.reason === 'trial'
                            ? 'O teste grátis terminou sem um plano pago.'
                            : awaitingPlan.reason === 'refunded'
                              ? `O pagamento do plano ${awaitingPlan.plan ?? ''} foi estornado, e ele terminou.`
                              : awaitingPlan.reason === 'usage'
                                ? 'O Pague pelo uso foi cancelado.'
                              : awaitingPlan.reason === 'canceled'
                                ? `O plano ${awaitingPlan.plan ?? ''} foi cancelado e o período pago terminou.`
                                : `Os dias grátis do plano ${awaitingPlan.plan ?? 'gratuito'} terminaram.`
                    }}
                    Para voltar a enviar envelopes, contrate um plano pago. Tudo o que você já enviou continua disponível, e quem recebeu um envelope ainda pode
                    assinar.
                </p>
                <template v-if="tab !== 'planos'" #action><UiButton variant="ghost" @click="tab = 'planos'">Ver planos</UiButton></template>
            </UiAlert>
            <UiAlert v-else-if="paused" tone="warning" :title="trialEnded ? 'Seu teste grátis terminou' : 'Seus dias grátis terminaram'">
                <p>
                    Para voltar a enviar envelopes, contrate um plano pago. Tudo o que você já enviou continua disponível, e quem recebeu um envelope ainda pode
                    assinar.
                </p>
                <template v-if="tab !== 'planos'" #action><UiButton variant="ghost" @click="tab = 'planos'">Ver planos</UiButton></template>
            </UiAlert>
            <UiAlert v-else-if="freePeriod && (freePeriod.days_left ?? 99) <= 7" tone="info" title="Seus dias grátis estão acabando">
                <p>
                    O plano {{ plan?.name }} é grátis até <b>{{ formatDate(freePeriod.until) }}</b><template v-if="freePeriod.days_left === 1"> (hoje é o último dia)</template> e
                    não é renovado. Contrate um plano para continuar: sem ele, o envio de envelopes para no dia seguinte.
                </p>
                <template v-if="tab !== 'planos'" #action><UiButton variant="ghost" @click="tab = 'planos'">Ver planos</UiButton></template>
            </UiAlert>

            <UiAlert v-if="referralWelcome" tone="accent" title="Você chegou por uma indicação">
                <p>Ao fazer o primeiro pagamento de um plano pago, você e quem indicou ganham 1 mês grátis, na mensalidade seguinte.</p>
            </UiAlert>

        </div>

        <UiPageTabs v-model="tab" :tabs="tabs" label="Seções de Plano e cobrança" />

        <section v-show="tab === 'consumo'" aria-label="Plano e consumo" class="grid grid-cols-1 gap-6">
            <UsageNotices v-if="usageBilling" :usage="usageBilling" :plan-name="plan?.name ?? null" :readonly="impersonating" />

            <UiCard title="Seu plano">
                <template #actions>
                    <UiButton v-if="usageBilling?.on && !impersonating" variant="secondary" @click="leaveOpen = true">Cancelar plano</UiButton>
                    <UiButton v-else-if="cancellation && !impersonating" variant="secondary" @click="cancelOpen = true">Cancelar plano</UiButton>
                    <UiButton variant="secondary" @click="tab = 'planos'">{{ paidNow ? 'Mudar de plano' : 'Ver planos' }}</UiButton>
                </template>
                <div class="flex flex-wrap items-center gap-x-10 gap-y-4">
                    <!-- O plano atual: um bloco branco, com o ícone e os textos em cinza e o nome grande no primary (24/12/2026). -->
                    <div class="ods-plan-tile max-sm:w-full">
                        <span class="ods-plan-tile-icon" aria-hidden="true"><Package :size="24" /></span>
                        <div class="min-w-0">
                            <p class="ods-plan-tile-label">Plano atual</p>
                            <p class="ods-plan-tile-name">{{ plan?.name ?? 'Sem plano' }}</p>
                            <p v-if="plan" class="ods-plan-tile-detail">
                                <template v-if="awaitingPlan">Envios parados até contratar um plano pago</template>
                                <template v-else-if="plan.free && freePeriod?.ended">Dias grátis encerrados: contrate um plano para continuar</template>
                                <template v-else-if="plan.free && freePeriod">Grátis até {{ formatDate(freePeriod.until) }}<template v-if="freePeriod.days_left"> ({{ freePeriod.days_left === 1 ? 'último dia' : `${freePeriod.days_left} dias restantes` }})</template></template>
                                <template v-else-if="plan.free">Gratuito</template>
                                <template v-else-if="usageBilling?.on">Sem mensalidade: paga só o que usar</template>
                                <template v-else>{{ money(plan.price) }} por {{ plan.cycle === 'yearly' ? 'ano' : 'mês' }}</template>
                            </p>
                        </div>
                    </div>
                    <dl v-if="subscription" class="flex flex-wrap gap-x-10 gap-y-3 text-sm">
                        <UiDetail stacked label="Assinatura">
                            <UiBadge v-if="canceled" tone="warning">Cancelada</UiBadge>
                            <UiBadge v-else :tone="subscriptionTone">{{ subscription.status_label }}</UiBadge>
                        </UiDetail>
                        <UiDetail v-if="trial" stacked label="Teste grátis até"><span class="font-medium">{{ formatDate(trial.until) }}</span></UiDetail>
                        <UiDetail v-else-if="canceled" stacked label="Acesso até"><span class="font-medium">{{ formatDate(canceled.until) }}</span></UiDetail>
                        <UiDetail v-else-if="subscription.next_due_date && !subscription.courtesy" stacked :label="dueLabel"><span class="font-medium">{{ formatDate(subscription.next_due_date) }}</span></UiDetail>
                        <UiDetail v-if="methodChange && subscription.method" stacked label="Pagamento">
                            <span class="font-medium">{{ methodLabel }}</span>
                            <UiButton v-if="!impersonating" variant="link" class="ml-2" @click="openMethod">Trocar<span class="sr-only"> forma de pagamento</span></UiButton>
                            <span v-if="subscription.pix_auto" class="block text-xs text-on-surface-variant">Debitado sozinho no vencimento. Para desligar, use o app do seu banco.</span>
                        </UiDetail>
                        <UiDetail v-if="subscription.coupon && !trial" stacked label="Cupom">
                            <span class="font-medium">{{ subscription.coupon.code }} ({{ subscription.coupon.pct }}% de desconto)</span>
                            <span class="block text-xs text-on-surface-variant">Vale em todas as renovações deste plano e ciclo.</span>
                        </UiDetail>
                    </dl>
                    <p v-else-if="trialEnded" class="text-sm text-on-surface-variant">Teste grátis encerrado: envio de envelopes pausado até assinar.</p>
                </div>

            </UiCard>

            <PlanConsumption :usage="usage" :links="links" :billing="usageBilling" :paused="sendingPaused" :today="today" @prices="pricesOpen = true" />

            <UiCard v-if="usageBilling?.overage && !usageBilling.on" title="Excedente">
                <UiSwitch v-model="overage" :disabled="impersonating || usageBusy || (!usageBilling.overage.on && !!usageBilling.overage.blocker)" label="Continuar enviando depois do limite do plano" :description="`Cada envelope além do limite custa ${money(usageBilling.price.overage)}, numa fatura separada da mensalidade.`" />
                <p v-if="usageBilling.overage.blocker && !usageBilling.overage.on" class="mt-4 text-sm text-on-surface-variant">{{ usageBilling.overage.blocker }}</p>
            </UiCard>
        </section>

        <section v-show="tab === 'cobrancas'" aria-label="Cobranças" class="grid grid-cols-1 gap-6">
            <UsageInvoices v-if="usageBilling && usageBills" :usage="usageBilling" :readonly="impersonating" @card="usageMode = 'card'" />

            <!-- As mensalidades: as recentes e as que esperam pagamento à vista, o resto em "Ver todas". -->
            <UiCard v-if="payments.length" :title="usageBills ? 'Mensalidades' : 'Cobranças'" :padded="false">
                <UiTableScroll label="Cobranças">
                    <table class="ods-table">
                        <thead>
                            <tr>
                                <th>Descrição</th>
                                <th class="hidden sm:table-cell">Vencimento</th>
                                <th class="text-right">Valor</th>
                                <th class="hidden md:table-cell">Situação</th>
                                <th class="w-0"><span class="sr-only">Pagamento</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in visiblePayments" :key="p.id">
                                <td class="w-full max-w-0">
                                    <p v-tooltip.truncated="p.description ?? ''" class="truncate sm:break-words sm:whitespace-normal">{{ p.description ?? '—' }}</p>
                                    <!-- Celular e tablet: vencimento e situação abaixo da descrição (as colunas ficam escondidas). -->
                                    <p class="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-on-surface-variant md:hidden">
                                        <span class="sm:hidden">Vence em {{ formatDate(p.due_date) }}</span>
                                        <UiBadge :tone="paymentTone(p.status)">{{ p.status_label }}</UiBadge>
                                    </p>
                                    <p v-if="p.debit" class="mt-1 text-xs text-on-surface-variant">Débito pelo Pix Automático no vencimento</p>
                                </td>
                                <td class="hidden whitespace-nowrap sm:table-cell">{{ formatDate(p.due_date) }}</td>
                                <td class="text-right whitespace-nowrap tabular-nums">{{ money(p.value) }}</td>
                                <td class="hidden md:table-cell"><UiBadge :tone="paymentTone(p.status)">{{ p.status_label }}</UiBadge></td>
                                <td class="text-right whitespace-nowrap">
                                    <UiButton v-if="p.checkout" variant="link" :href="route('settings.plan.payment')">Pagar<span class="sr-only"> {{ p.description ?? '' }}</span></UiButton>
                                    <UiButton v-else-if="p.invoice_url" variant="link" external :href="p.invoice_url" target="_blank" rel="noopener"
                                        >Pagar<ExternalLink :size="18" aria-hidden="true" /><span class="sr-only"> {{ p.description ?? '' }} (abre em outra aba)</span></UiButton
                                    >
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </UiTableScroll>
                <template v-if="morePayments" #footer>
                    <UiButton variant="ghost" :aria-expanded="allPayments" @click="allPayments = !allPayments">{{ allPayments ? 'Mostrar menos' : `Ver todas as ${payments.length.toLocaleString('pt-BR')} cobranças` }}</UiButton>
                </template>
            </UiCard>
        </section>

        <section v-show="tab === 'planos'" aria-label="Planos" class="grid grid-cols-1 gap-6">
            <UiCard v-if="usageBilling && usageOffered" title="Pague pelo uso">
                <template #actions>
                    <UiButton variant="secondary" @click="pricesOpen = true">Ver valores</UiButton>
                    <UiButton v-if="!usageBilling.blocker && !impersonating" variant="primary" @click="usageMode = 'usage'">Ativar</UiButton>
                </template>
                <div class="space-y-2 text-sm">
                    <p class="text-base font-medium">Sem mensalidade. Você usa no mês e paga depois, no cartão.</p>
                    <p class="text-on-surface-variant">Todos os recursos, usuários e WhatsApp sem limite, e a fatura só do que você usar.</p>
                    <p v-if="usageBilling.blocker" class="text-on-surface-variant">{{ usageBilling.blocker }}</p>
                </div>
            </UiCard>

            <section aria-labelledby="planos-titulo">
                <div class="mb-4 flex flex-wrap items-end justify-between gap-x-4 gap-y-3">
                    <div class="min-w-[12rem] flex-1">
                        <h2 id="planos-titulo" class="text-xl font-semibold">Escolha um plano</h2>
                        <p class="text-sm text-on-surface-variant">
                            <b v-if="allUnlimited" class="font-semibold text-accent-600">{{ allUnlimited }} em todos os planos. </b>Preços em reais. A renovação é automática no fim de cada ciclo.
                        </p>
                    </div>
                    <div v-if="hasYearly" class="flex w-full flex-col gap-1 sm:w-auto sm:items-end">
                        <UiBadge v-if="pctYearly" tone="success" class="self-start sm:self-end">Economize até {{ pctYearly }}% no plano anual</UiBadge>
                        <UiSegmented v-model="cycle" class="sm:w-56" :options="CYCLES" label="Periodicidade da cobrança" />
                    </div>
                </div>

                <UiAlert v-if="!checkoutAvailable" tone="info" class="mb-4">
                    A contratação online está indisponível no momento.
                    <template v-if="supportUrl"><a :href="supportUrl" target="_blank" rel="noopener">Fale com o suporte<span class="sr-only"> (abre em outra aba)</span></a> para mudar de plano.</template>
                    <template v-else>Fale com o suporte para mudar de plano.</template>
                </UiAlert>

                <div class="grid grid-cols-1 gap-4" :class="offerGrid">
                    <article
                        v-for="o in offers"
                        :key="o.key"
                        class="relative flex flex-col rounded-lg border bg-surface p-5"
                        :class="o.badge || isSelected(o) ? 'border-accent-600 ring-1 ring-accent-600' : 'border-outline-variant'"
                    >
                        <span v-if="o.badge" class="absolute -top-3 left-5 rounded-full bg-primary px-3 py-0.5 text-xs font-semibold text-primary-foreground">{{ o.badge }}</span>
                        <div class="flex items-start justify-between gap-2">
                            <h3 class="text-lg font-semibold">{{ o.name }}</h3>
                            <UiBadge v-if="isCurrent(o)" tone="success">Seu plano</UiBadge>
                        </div>
                        <p v-if="o.description" class="mt-1 min-h-10 text-sm text-on-surface-variant">{{ o.description }}</p>

                        <div class="mt-4 min-h-24">
                            <template v-if="o.free">
                                <p class="text-2xl font-semibold xl:text-3xl">Grátis</p>
                                <p class="text-xs text-on-surface-variant">por {{ days(o.free_days ?? 365) }}, só no cadastro</p>
                            </template>
                            <template v-else-if="cycle === 'yearly' && o.yearly">
                                <p v-if="o.yearly.discount_pct" class="mb-1"><UiBadge tone="success">{{ o.yearly.discount_pct }}% de desconto</UiBadge></p>
                                <p v-if="o.monthly" class="text-sm text-on-surface-variant"><s>{{ money(o.monthly.price) }}/mês</s> no mensal</p>
                                <p class="flex flex-wrap items-baseline gap-x-1">
                                    <span class="text-2xl font-semibold xl:text-3xl">{{ money(o.yearly.per_month) }}</span><span class="text-sm text-on-surface-variant">/mês</span>
                                </p>
                                <p class="text-xs text-on-surface-variant">
                                    {{ money(o.yearly.price) }} cobrados por ano<template v-if="o.yearly.discount_pct"> (de <s>{{ money(o.yearly.list_price) }}</s>)</template>
                                </p>
                                <p v-if="o.yearly.savings_pct" class="mt-1 text-xs font-semibold text-success-600">
                                    Economize {{ o.yearly.savings_pct }}% ({{ money(o.yearly.savings_value) }} por ano)<template v-if="o.yearly.months_free"> · {{ o.yearly.months_free }} {{ o.yearly.months_free === 1 ? 'mês grátis' : 'meses grátis' }}</template>
                                </p>
                            </template>
                            <template v-else-if="o.monthly">
                                <p v-if="o.monthly.discount_pct" class="mb-1"><UiBadge tone="success">{{ o.monthly.discount_pct }}% de desconto</UiBadge></p>
                                <p class="flex flex-wrap items-baseline gap-x-1"><span class="text-2xl font-semibold xl:text-3xl">{{ money(o.monthly.price) }}</span><span class="text-sm text-on-surface-variant">/mês</span></p>
                                <p class="text-xs text-on-surface-variant"><template v-if="o.monthly.discount_pct"><s>{{ money(o.monthly.list_price) }}/mês</s> · </template>cobrança mensal</p>
                                <p v-if="o.yearly?.savings_pct" class="mt-1 text-xs text-success-600">No anual: {{ money(o.yearly.per_month) }}/mês (economize {{ o.yearly.savings_pct }}%)</p>
                            </template>
                            <template v-else-if="o.yearly">
                                <p v-if="o.yearly.discount_pct" class="mb-1"><UiBadge tone="success">{{ o.yearly.discount_pct }}% de desconto</UiBadge></p>
                                <p class="flex flex-wrap items-baseline gap-x-1"><span class="text-2xl font-semibold xl:text-3xl">{{ money(o.yearly.per_month) }}</span><span class="text-sm text-on-surface-variant">/mês</span></p>
                                <p class="text-xs text-on-surface-variant">
                                    {{ money(o.yearly.price) }} cobrados por ano<template v-if="o.yearly.discount_pct"> (de <s>{{ money(o.yearly.list_price) }}</s>)</template> · só anual
                                </p>
                            </template>
                            <p v-if="trialFor(o)" class="mt-2 flex items-center gap-1 text-xs font-semibold text-accent-600"><Clock :size="16" />{{ days(trialFor(o)) }} grátis, sem cartão</p>
                        </div>

                        <div class="mt-4">
                            <UiButton v-if="isCurrentExact(o)" block disabled>Plano atual</UiButton>
                            <UiButton v-else-if="isScheduled(o)" block disabled>Começa em {{ formatDate(scheduled!.on) }}</UiButton>
                            <UiButton v-else-if="o.free" block disabled>Só no cadastro</UiButton>
                            <UiButton v-else-if="!o.purchasable && supportUrl" block :href="supportUrl" external target="_blank" rel="noopener">Fale com a gente<span class="sr-only"> (abre em outra aba)</span></UiButton>
                            <UiButton v-else-if="!o.purchasable" block disabled>Fale com a gente</UiButton>
                            <template v-else-if="trialFor(o)">
                                <UiButton block variant="primary" @click="trialOffer = o">Testar grátis por {{ days(trialFor(o)) }}</UiButton>
                                <UiButton v-if="!blockedReason()" variant="link" block class="mt-2" @click="choose(o)">ou contratar agora</UiButton>
                            </template>
                            <!-- w-full: o envoltório da dica é inline-flex; sem a largura, o botão desabilitado não ocupa o cartão. -->
                            <UiTooltip v-else-if="blockedReason()" :text="blockedReason()" class="w-full">
                                <UiButton block variant="primary" disabled>{{ buysCurrent && isCurrent(o) ? 'Assinar este plano' : paidNow ? 'Mudar para este plano' : 'Contratar' }}</UiButton>
                            </UiTooltip>
                            <UiButton v-else block variant="primary" @click="choose(o)">{{ buysCurrent && isCurrent(o) ? 'Assinar este plano' : paidNow || isCurrent(o) ? 'Mudar para este plano' : 'Contratar' }}</UiButton>
                        </div>

                        <PlanQuotas :quotas="o.quotas ?? []" class="mt-5 border-t border-outline-variant pt-4" />
                        <template v-if="!o.previous || o.extras.length || o.benefits.length">
                            <p class="mt-4 text-xs font-semibold text-on-surface-variant">{{ o.previous ? `Tudo do ${o.previous}, e mais:` : 'Inclui:' }}</p>
                            <ul class="mt-2 space-y-2 text-sm">
                                <li v-if="!o.previous && hasIncluded" class="flex gap-2">
                                    <Check :size="18" class="shrink-0 text-accent-600" /><UiButton variant="link" class="justify-start text-left" aria-controls="incluido-conteudo" @click="showIncluded">Tudo o que vem em todos os planos</UiButton>
                                </li>
                                <li v-for="x in [...o.extras, ...o.benefits]" :key="x" class="flex gap-2"><Check :size="18" class="shrink-0 text-accent-600" />{{ x }}</li>
                            </ul>
                        </template>
                    </article>
                </div>
                <p class="mt-3 text-xs text-on-surface-variant">
                    Pague por cartão de crédito, Pix ou boleto, pelo Asaas. O novo plano começa quando o pagamento é confirmado.
                </p>

                <!-- O que é igual em todos os planos e o comparativo: recolhidos, cada um abre no próprio cabeçalho. -->
                <div v-if="(hasIncluded && included) || hasComparison" class="mt-6 grid grid-cols-1 gap-4">
                    <UiCard v-if="hasIncluded && included" id="incluido-planos" class="scroll-mt-24" :padded="false">
                        <UiCollapseHeading
                            v-model:open="includedOpen"
                            as="h3"
                            variant="card"
                            title="Incluído em todos os planos"
                            :description="includedText"
                            controls="incluido-conteudo"
                        />
                        <UiCollapse id="incluido-conteudo" :open="includedOpen">
                            <div class="border-t border-outline-variant p-4 sm:p-6"><PlanIncluded :included="included" /></div>
                        </UiCollapse>
                    </UiCard>

                    <UiCard v-if="hasComparison" :padded="false">
                        <UiCollapseHeading v-model:open="compareOpen" as="h3" variant="card" title="Compare os planos" description="Só o que muda de um plano para outro." controls="comparativo-planos" />
                        <UiCollapse id="comparativo-planos" :open="compareOpen">
                            <div class="border-t border-outline-variant"><PlanCompare :plans="comparePlans" :comparison="comparison" /></div>
                        </UiCollapse>
                    </UiCard>
                </div>
            </section>
        </section>

        <template v-if="usageBilling">
            <UsageDialog :mode="usageMode" :usage="usageBilling" :plan-name="plan?.name ?? null" :document="payer.document" :phone="payer.phone" @close="usageMode = null" />

            <UiModal v-model:open="pricesOpen" title="Valores do Pague pelo uso" size="md">
                <div class="space-y-4 text-sm">
                    <UsagePrices :usage="usageBilling" />
                    <p class="text-on-surface-variant">Cada faixa vale só para os envelopes dela. Usuários, WhatsApp e SMS estão incluídos.</p>
                </div>
                <template #footer>
                    <UiButton variant="ghost" @click="pricesOpen = false">Fechar</UiButton>
                </template>
            </UiModal>

            <UiModal v-model:open="leaveOpen" title="Cancelar o plano Pague pelo uso?" size="md">
                <div class="space-y-3 text-sm">
                    <p v-if="usageBilling.balance.open">Falta pagar <b>{{ money(usageBilling.balance.open) }}</b> de faturas já fechadas, na aba Cobranças.</p>
                    <p v-if="nextInvoice">O que você já usou<template v-if="usageBilling.balance.open"> depois delas</template>, <b>{{ money(nextInvoice) }}</b> até agora, vem na fatura de {{ formatDate(usageBilling.closes_on) }}.</p>
                    <p v-if="!usageBilling.balance.total">Não há nada a pagar.</p>
                    <p class="text-on-surface-variant">
                        {{ usageBilling.fallback ? `A conta vai agora para o plano ${usageBilling.fallback}, com os envelopes grátis que restarem neste mês.` : 'O envio de envelopes para agora, até você contratar um plano ou voltar ao Pague pelo uso. Seus envelopes, documentos e modelos continuam disponíveis.' }}
                    </p>
                    <p v-if="usageBilling.links_after">{{ usageBilling.links_after }}</p>
                </div>
                <template #footer>
                    <UiButton variant="ghost" :disabled="usageBusy" @click="leaveOpen = false">Manter o plano</UiButton>
                    <UiButton variant="danger" :loading="usageBusy" @click="leaveUsage">Cancelar plano</UiButton>
                </template>
            </UiModal>
        </template>

        <UiModal v-model:open="cancelOpen" :title="`Cancelar o plano ${plan?.name ?? ''}?`" size="md">
            <div v-if="cancellation" class="space-y-3 text-sm">
                <p v-if="cancellation.unpaid">
                    A mensalidade em aberto não foi paga. Ao cancelar, a cobrança recorrente e essa mensalidade são canceladas, e o acesso ao plano {{ plan?.name }} vai até
                    hoje, <b>{{ formatDate(cancellation.ends_at) }}</b>.
                </p>
                <p v-else>
                    A cobrança recorrente é cancelada agora e nenhuma nova cobrança será feita. Você continua com o plano {{ plan?.name }}, com todos os recursos, até
                    <b>{{ formatDate(cancellation.ends_at) }}</b>, o vencimento do período já pago.
                </p>
                <p class="text-on-surface-variant">
                    {{ cancellation.fallback ? `Depois dessa data, a conta vai para o plano ${cancellation.fallback}.` : 'Depois dessa data, o envio de envelopes para até você contratar um plano. Seus envelopes, documentos e modelos continuam disponíveis.' }}
                </p>
                <p v-if="cancellation.links">{{ cancellation.links }}</p>
                <p v-if="subscription?.pix_auto">O <b>Pix Automático</b> é desligado agora e não volta se você desfizer o cancelamento.</p>
                <p v-if="cancellation.debiting">A mensalidade deste vencimento já está com o banco e ainda pode ser debitada.</p>
                <p v-if="cancellation.refund">
                    Contratou há menos de 7 dias e se arrependeu? Você tem direito ao valor de volta: peça até {{ formatDate(cancellation.refund.until) }} no
                    <UiButton variant="link" external :href="cancellation.refund.url" target="_blank" rel="noopener">Fale conosco<span class="sr-only"> (abre em outra aba)</span></UiButton>.
                </p>
                <p v-if="scheduled" class="text-on-surface-variant">A mudança marcada para o plano {{ scheduled.plan }} também é cancelada.</p>
                <p v-if="cancellation.pending" class="text-on-surface-variant">O pedido do plano {{ cancellation.pending }} que aguarda pagamento também é cancelado.</p>
            </div>
            <template #footer>
                <UiButton variant="ghost" :disabled="canceling" @click="cancelOpen = false">Manter o plano</UiButton>
                <UiButton variant="danger" :loading="canceling" @click="cancelPlan">Cancelar plano</UiButton>
            </template>
        </UiModal>

        <UiModal v-model:open="changeOpen" :title="`Mudar para o plano ${changeTo?.name ?? ''}?`" size="md">
            <div v-if="changeTo && change" class="space-y-3 text-sm">
                <p>
                    O plano {{ changeTo.name }} começa em <b>{{ formatDate(change.on) }}</b>, o seu próximo vencimento, por <b>{{ money(change.plans[changeTo.id]) }}</b> por {{ plan?.cycle === 'yearly' ? 'ano' : 'mês' }}. Nada é cobrado agora.
                </p>
                <p v-if="linksAfter[changeTo.id]">{{ linksAfter[changeTo.id] }}</p>
                <p v-if="subscription?.pix_auto">O <b>Pix Automático</b> é desligado com esta mudança: depois dela, você paga cada cobrança pelo link, em Cobranças.</p>
                <p class="text-on-surface-variant">Até lá, você continua com o {{ plan?.name }}, que já está pago, e pode desistir da mudança quando quiser.</p>
            </div>
            <template #footer>
                <UiButton variant="ghost" :disabled="changing" @click="changeTo = null">Voltar</UiButton>
                <UiButton variant="primary" :loading="changing" @click="changePlan">Mudar de plano</UiButton>
            </template>
        </UiModal>

        <UiModal v-model:open="methodOpen" title="Trocar forma de pagamento" size="md">
            <div v-if="methodChange" class="space-y-4 text-sm">
                <div class="grid grid-cols-1 gap-3" role="radiogroup" aria-label="Forma de pagamento">
                    <label v-for="m in METHODS" :key="m.value" class="ods-choice-card">
                        <input v-model="method" type="radio" name="method" :value="m.value" class="ods-radio-input" :disabled="m.value === 'credit_card' && !methodChange.card_fee" />
                        <span class="ods-choice-card-icon" aria-hidden="true"><component :is="m.icon" :size="24" /></span>
                        <span class="ods-choice-card-text">
                            <span class="ods-choice-card-title">{{ m.value === 'credit_card' && subscription?.method === 'credit_card' ? 'Outro cartão de crédito' : m.label }}</span>
                            <span v-if="m.value === 'credit_card' && !methodChange.card_fee" class="ods-choice-card-detail">Disponível quando a próxima cobrança for gerada, até 40 dias antes do vencimento</span>
                        </span>
                    </label>
                </div>
                <p v-if="method === 'pix' && subscription?.pix_auto" class="text-on-surface-variant">Já é a sua forma de pagamento, com o Pix Automático ligado.</p>
                <p v-else-if="method === 'credit_card' && methodChange.card_fee" class="text-on-surface-variant">
                    Você informa o cartão na página segura do Asaas, ao pagar a cobrança de {{ money(methodChange.card_fee.value) }} que vence em {{ formatDate(methodChange.card_fee.due_date) }}. As seguintes saem nele.
                </p>
                <p v-else-if="method" class="text-on-surface-variant">Vale para as próximas cobranças, com o mesmo valor e o mesmo vencimento. Você paga cada uma pelo link, em Cobranças.</p>
                <p v-if="method && method !== 'pix' && subscription?.pix_auto">O <b>Pix Automático</b> é desligado com esta troca.</p>
            </div>
            <template #footer>
                <UiButton variant="ghost" :disabled="savingMethod" @click="methodOpen = false">Voltar</UiButton>
                <UiButton variant="primary" :disabled="!method || (method === 'pix' && !!subscription?.pix_auto)" :loading="savingMethod" @click="saveMethod">{{ method === 'credit_card' ? 'Ir para o Asaas' : 'Trocar' }}</UiButton>
            </template>
        </UiModal>

        <UiModal v-model:open="resumeOpen" title="Desfazer o cancelamento?" size="md">
            <div v-if="canceled" class="space-y-3 text-sm">
                <p>
                    O plano {{ canceled.plan }} volta a renovar automaticamente, como antes: a próxima cobrança, de <b>{{ money(canceled.value) }}</b>, vence em
                    <b>{{ formatDate(canceled.resume_due) }}</b>.
                </p>
                <p class="text-on-surface-variant">Nada muda até lá: você continua com o plano e os recursos dele.</p>
            </div>
            <template #footer>
                <UiButton variant="ghost" :disabled="resuming" @click="resumeOpen = false">Voltar</UiButton>
                <UiButton variant="primary" :loading="resuming" @click="resumePlan">Desfazer cancelamento</UiButton>
            </template>
        </UiModal>

        <UiModal v-model:open="trialOpen" :title="trialOffer ? `Testar o plano ${trialOffer.name} grátis` : 'Teste grátis'" size="md">
            <div v-if="trialOffer" class="space-y-3 text-sm">
                <p>
                    Por {{ days(planFor(trialOffer)?.trial_days ?? 0) }} sua conta usa o plano {{ trialOffer.name }}, com os limites e os recursos dele, sem cartão e sem cobrança. Para continuar
                    depois, é só assinar.
                </p>
                <p class="text-on-surface-variant">
                    O teste grátis vale uma vez por conta. Sem assinatura, no fim do teste a conta volta ao plano gratuito, se os seus dias grátis ainda estiverem valendo; senão,
                    para de enviar envelopes até contratar um plano.
                </p>
                <p v-if="linksAfter[planFor(trialOffer)?.id ?? 0]">{{ linksAfter[planFor(trialOffer)?.id ?? 0] }}</p>
            </div>
            <template #footer>
                <UiButton variant="ghost" @click="trialOffer = null">Cancelar</UiButton>
                <UiButton variant="primary" :loading="starting" @click="startTrial">Começar o teste</UiButton>
            </template>
        </UiModal>
    </SettingsLayout>
</template>
