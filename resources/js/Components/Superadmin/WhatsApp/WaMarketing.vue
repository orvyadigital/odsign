<script setup lang="ts">
import { computed, ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import { Megaphone, MessageSquareText, Plus, Send } from '@/icons';
import StatCard from '@/Components/StatCard.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import StatGrid from '@/Components/Superadmin/StatGrid.vue';
import ViewPills from '@/Components/Superadmin/ViewPills.vue';
import UiAlert from '@/Components/ui/UiAlert.vue';
import UiBadge from '@/Components/ui/UiBadge.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiCard from '@/Components/ui/UiCard.vue';
import UiDataTable from '@/Components/ui/UiDataTable.vue';
import UiDrawer from '@/Components/ui/UiDrawer.vue';
import UiEmptyState from '@/Components/ui/UiEmptyState.vue';
import UiFilterBar from '@/Components/ui/UiFilterBar.vue';
import UiIconAvatar from '@/Components/ui/UiIconAvatar.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiRowMenu from '@/Components/ui/UiRowMenu.vue';
import UiSwitch from '@/Components/ui/UiSwitch.vue';
import { useConfirm } from '@/composables/useConfirm';
import { formatDateTime, relativeTime } from '@/lib/format';
import WaCampaignDrawer from './WaCampaignDrawer.vue';
import WaPreview from './WaPreview.vue';
import WaSingleSend from './WaSingleSend.vue';
import type { WaCampaign, WaMarketing, WaMarketingPerson, WaMarketingTemplate } from './types';

/**
 * Aba Marketing (26/12/2026): campanhas (um público, uma vez), automações (cada pessoa, tantos dias depois de um acontecimento)
 * e envio único, com os modelos da categoria Marketing. Só para quem aceitou receber e confirmou o celular, com cadastro ou depois
 * de assinar: os números que os clientes digitam não entram. Nasce desligado, com teto por dia e intervalo por pessoa.
 */
const props = defineProps<{ marketing: WaMarketing }>();
const emit = defineEmits<{ template: []; recreate: [t: WaMarketingTemplate] }>();

const m = computed(() => props.marketing);
const plural = (n: number, one: string, many: string) => `${n.toLocaleString('pt-BR')} ${n === 1 ? one : many}`;
const pct = (n: number, of: number) => (of ? `${Math.round((n / of) * 100)}%` : '0%');

const settings = useForm({ enabled: props.marketing.enabled, invites: props.marketing.invites, daily_limit: props.marketing.daily_limit as number | string, min_days: props.marketing.min_days as number | string });
const saveSettings = () => settings.put(route('superadmin.whatsapp.marketing.settings'), { preserveScroll: true });

const view = ref('all');
const views = computed(() => [
    { key: 'all', label: 'Tudo' },
    { key: 'campaign', label: 'Campanhas' },
    { key: 'automation', label: 'Automações' },
    { key: 'single', label: 'Envios únicos' },
]);
const rows = computed(() => m.value.campaigns.data.filter((c) => view.value === 'all' || c.kind === view.value));

const drawer = ref(false);
const single = ref(false);
const kind = ref<'campaign' | 'automation'>('campaign');
const source = ref<WaCampaign | null>(null);
const duplicate = ref(false);
/** Modelo com que a campanha ou o envio único abre, quando se parte dele. */
const templateId = ref<number | null>(null);
function build(k: 'campaign' | 'automation', s: WaCampaign | null = null, copy = false, t: number | null = null) {
    templateId.value = t;
    kind.value = k;
    source.value = s;
    duplicate.value = copy;
    drawer.value = true;
}
function sendOne(t: number | null = null) {
    templateId.value = t;
    single.value = true;
}

const viewing = ref<WaMarketingTemplate | null>(null);
const viewOpen = computed({ get: () => !!viewing.value, set: (v) => !v && (viewing.value = null) });
/** O que ainda existe na Meta, sem o botão de saída, ganha uma versão; o que saiu dela se cria de novo. */
const recreateLabel = (t: WaMarketingTemplate) => (t.status === 'DELETED' ? 'Criar de novo' : 'Criar nova versão');
const templateMenu = (t: WaMarketingTemplate) => [
    { label: 'Ver modelo', action: () => (viewing.value = t) },
    { label: 'Nova campanha', hidden: !!t.issue, action: () => build('campaign', null, false, t.id) },
    { label: 'Nova automação', hidden: !!t.issue, action: () => build('automation', null, false, t.id) },
    { label: 'Envio único', hidden: !!t.issue, disabled: !m.value.enabled, action: () => sendOne(t.id) },
    { label: recreateLabel(t), hidden: !t.recreate, action: () => emit('recreate', t) },
];
const TEMPLATE_TONE: Record<string, 'success' | 'info' | 'danger' | 'warning'> = { APPROVED: 'success', PENDING: 'info', IN_APPEAL: 'info', REJECTED: 'danger', DISABLED: 'danger', PAUSED: 'warning' };

const { request: confirmRequest, ask } = useConfirm();
const move = (c: WaCampaign, to: 'pausar' | 'retomar' | 'cancelar', done?: () => void) =>
    router.post(route('superadmin.whatsapp.marketing.move', [c.id, to]), {}, { preserveScroll: true, onFinish: done });
const waiting = (c: WaCampaign) => c.results?.waiting ?? 0;
function cancel(c: WaCampaign) {
    ask({
        title: `Cancelar ${c.name}?`,
        body: waiting(c) ? `${plural(waiting(c), 'pessoa que ainda espera não recebe', 'pessoas que ainda esperam não recebem')}. Não dá para retomar depois.` : 'Nada mais sai, e não dá para retomar depois.',
        confirm: c.kind === 'automation' ? 'Cancelar automação' : 'Cancelar campanha',
        danger: true,
        run: (done) => move(c, 'cancelar', done),
    });
}
function remove(c: WaCampaign) {
    ask({
        title: `Excluir ${c.name}?`,
        body: 'O resultado dela sai da lista e não volta. As mensagens já enviadas não são apagadas do celular de ninguém.',
        confirm: 'Excluir',
        danger: true,
        run: (done) => router.delete(route('superadmin.whatsapp.marketing.destroy', c.id), { preserveScroll: true, onFinish: done }),
    });
}
function drop(p: WaMarketingPerson) {
    ask({
        title: `Tirar ${p.name} da lista?`,
        body: 'Deixa de receber novidades agora. Só a própria pessoa pode voltar, aceitando de novo.',
        confirm: 'Tirar da lista',
        danger: true,
        run: (done) => router.post(route('superadmin.whatsapp.marketing.drop', [p.kind, p.id]), {}, { preserveScroll: true, onFinish: done }),
    });
}
function forget(p: WaMarketingPerson) {
    ask({
        title: `Excluir os dados de ${p.name}?`,
        body: 'O nome, o celular e o aceite saem da lista e do histórico de mensagens, sem volta.',
        confirm: 'Excluir',
        danger: true,
        run: (done) => router.delete(route('superadmin.whatsapp.marketing.forget', p.id), { preserveScroll: true, onFinish: done }),
    });
}
const personMenu = (p: WaMarketingPerson) => [
    { label: 'Tirar da lista', action: () => drop(p) },
    { label: 'Excluir dados', danger: true, hidden: p.kind === 'user', action: () => forget(p) },
];
const running = (c: WaCampaign) => ['scheduled', 'sending', 'active'].includes(c.status);
const menu = (c: WaCampaign) => {
    const k = c.kind === 'automation' ? 'automation' : 'campaign';
    return [
        { label: 'Editar', hidden: !c.editable, action: () => build(k, c) },
        { label: 'Duplicar', hidden: c.kind === 'single', action: () => build(k, c, true) },
        { label: 'Pausar', hidden: !running(c) || c.kind === 'single', action: () => move(c, 'pausar') },
        { label: 'Retomar', hidden: c.status !== 'paused', action: () => move(c, 'retomar') },
        { label: 'Cancelar', hidden: !(running(c) || c.status === 'paused'), action: () => cancel(c) },
        { label: 'Excluir', danger: true, disabled: running(c), action: () => remove(c) },
    ];
};

const TONE = { draft: 'neutral', scheduled: 'info', sending: 'info', active: 'success', paused: 'warning', sent: 'success', canceled: 'neutral' } as const;
function detail(c: WaCampaign) {
    if (c.kind === 'automation') return `${c.trigger_label}: ${plural(c.delay_days, 'dia', 'dias')}`;
    if (c.status === 'scheduled' && c.scheduled_at) return `para ${formatDateTime(c.scheduled_at)}`;
    return c.at ? relativeTime(c.at) : '';
}
function results(c: WaCampaign) {
    const r = c.results;
    if (!r) return '—';
    return [
        r.sent ? `${plural(r.sent, 'enviada', 'enviadas')} · ${pct(r.delivered, r.sent)} entregues · ${pct(r.read, r.sent)} lidas` : null,
        r.waiting ? `${r.waiting} na espera` : null,
        r.failed ? plural(r.failed, 'falha', 'falhas') : null,
        r.skipped ? `${r.skipped} de fora` : null,
    ].filter(Boolean).join(' · ');
}
const acceptedDetail = computed(() => {
    const k = m.value.kpis;
    return [
        `${k.accepted - k.signers} de ${plural(k.people, 'cadastro com celular confirmado', 'cadastros com celular confirmado')}`,
        k.signers ? plural(k.signers, 'que só assinou', 'que só assinaram') : null,
        k.waiting ? `${k.waiting} sem confirmar o celular` : null,
    ].filter(Boolean).join(' · ');
});
const canBuild = computed(() => m.value.templates.some((t) => !t.issue));
const page = (n: number, list: 'campanhas' | 'pessoas' = 'campanhas') =>
    router.get(route('superadmin.whatsapp.index'), { tab: 'marketing', campanhas: m.value.campaigns.meta.current_page, pessoas: m.value.people.meta.current_page, [list]: n }, { preserveScroll: true, preserveState: true });
</script>

<template>
    <div class="space-y-6">
        <UiAlert v-if="!m.enabled" tone="info" title="O marketing está desligado">
            Nada sai, e ninguém vê a opção de receber novidades. Antes de ligar, a Política de privacidade precisa prever estas mensagens.
        </UiAlert>
        <UiAlert v-else-if="m.obstacle" tone="warning" title="Nada sai agora">{{ m.obstacle }}</UiAlert>

        <StatGrid>
            <StatCard label="Aceitaram receber" :value="m.kpis.accepted" :detail="acceptedDetail" />
            <StatCard label="Enviadas em 30 dias" :value="m.kpis.sent" :detail="`${m.sent_today} hoje, de ${m.daily_limit} por dia`" />
            <StatCard label="Lidas" :value="pct(m.kpis.read, m.kpis.sent)" :detail="`${pct(m.kpis.delivered, m.kpis.sent)} entregues`" />
            <StatCard label="Saíram em 30 dias" :value="m.kpis.left" detail="pela mensagem, pelo perfil ou pela equipe" />
        </StatGrid>

        <div>
            <UiFilterBar>
                <ViewPills v-model="view" :views="views" label="Tipo" />
                <div class="ods-filter-actions">
                    <UiButton :disabled="!m.enabled || !canBuild" @click="sendOne()"><Send :size="18" />Envio único</UiButton>
                    <UiButton :disabled="!canBuild" @click="build('automation')"><Plus :size="18" />Nova automação</UiButton>
                    <UiButton variant="primary" :disabled="!canBuild" @click="build('campaign')"><Plus :size="18" />Nova campanha</UiButton>
                </div>
            </UiFilterBar>
            <UiDataTable :meta="m.campaigns.meta.last_page > 1 ? m.campaigns.meta : null" @page="(n) => page(n)">
                <table v-if="rows.length" class="ods-table">
                    <thead><tr><th>Nome</th><th>Situação</th><th class="hidden lg:table-cell">Resultado</th><th class="hidden xl:table-cell">Modelo</th><th class="w-12"><span class="sr-only">Ações</span></th></tr></thead>
                    <tbody>
                        <tr v-for="c in rows" :key="c.id">
                            <td class="w-full max-w-0">
                                <span class="flex items-center gap-3">
                                    <UiIconAvatar :icon="c.kind === 'single' ? Send : Megaphone" :color-index="c.id" size="md" />
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium">{{ c.name }}</span>
                                        <span class="block truncate text-xs text-on-surface-variant">{{ c.kind_label }} · {{ detail(c) }}</span>
                                        <span v-if="c.results" class="block text-xs whitespace-normal text-on-surface-variant lg:hidden">{{ results(c) }}</span>
                                        <span v-if="c.status_detail" class="block text-xs whitespace-normal text-warning-600">{{ c.status_detail }}</span>
                                    </span>
                                </span>
                            </td>
                            <td><UiBadge :tone="TONE[c.status] ?? 'neutral'" class="whitespace-nowrap">{{ c.status_label }}</UiBadge></td>
                            <td class="hidden whitespace-nowrap text-on-surface-variant lg:table-cell">{{ results(c) }}</td>
                            <td class="hidden whitespace-nowrap text-on-surface-variant xl:table-cell">{{ c.template ?? 'excluído' }}</td>
                            <td><UiRowMenu :items="menu(c)" :label="`Ações para ${c.name}`" /></td>
                        </tr>
                    </tbody>
                </table>
                <UiEmptyState
                    v-else
                    :title="canBuild ? 'Nada por aqui ainda' : 'Comece por um modelo de Marketing'"
                    :description="canBuild ? 'Crie uma campanha para um público ou uma automação que sai sozinha.' : 'A Meta precisa aprovar o texto antes do primeiro envio. Costuma levar de minutos a 24 horas.'"
                >
                    <UiButton v-if="!canBuild" variant="primary" @click="emit('template')"><Plus :size="18" />Novo modelo de Marketing</UiButton>
                </UiEmptyState>
            </UiDataTable>
        </div>

        <section aria-labelledby="wa-marketing-people">
            <h2 id="wa-marketing-people" class="mb-3 text-base font-medium">Quem aceitou</h2>
            <UiDataTable :meta="m.people.meta.last_page > 1 ? m.people.meta : null" @page="(n) => page(n, 'pessoas')">
                <table v-if="m.people.data.length" class="ods-table">
                    <thead><tr><th>Pessoa</th><th class="hidden md:table-cell">Onde aceitou</th><th class="hidden lg:table-cell">Quando</th><th class="w-12"><span class="sr-only">Ações</span></th></tr></thead>
                    <tbody>
                        <tr v-for="p in m.people.data" :key="`${p.kind}-${p.id}`">
                            <td class="w-full max-w-0">
                                <span class="block truncate font-medium">{{ p.name }}</span>
                                <span class="block truncate text-xs text-on-surface-variant">{{ p.phone }} · {{ p.kind === 'user' ? 'com cadastro' : 'só assinou' }}</span>
                            </td>
                            <td class="hidden whitespace-nowrap text-on-surface-variant md:table-cell">{{ p.source ?? '—' }}</td>
                            <td class="hidden whitespace-nowrap text-on-surface-variant lg:table-cell">{{ p.at ? formatDateTime(p.at) : '—' }}</td>
                            <td><UiRowMenu :items="personMenu(p)" :label="`Ações para ${p.name}`" /></td>
                        </tr>
                    </tbody>
                </table>
                <UiEmptyState v-else title="Ninguém aceitou ainda" description="Quem aceita entra aqui sozinho: em Meu perfil, na confirmação do celular ou nos convites na tela, quando ligados." />
            </UiDataTable>
        </section>

        <section v-if="m.templates.length" aria-labelledby="wa-marketing-templates">
            <h2 id="wa-marketing-templates" class="mb-3 text-base font-medium">Modelos de Marketing</h2>
            <UiDataTable>
                <table class="ods-table">
                    <thead><tr><th>Modelo</th><th>Situação</th><th class="hidden lg:table-cell"><span class="sr-only">Usar</span></th><th class="w-12"><span class="sr-only">Ações</span></th></tr></thead>
                    <tbody>
                        <tr v-for="t in m.templates" :key="t.id">
                            <td class="w-full max-w-0">
                                <button type="button" class="flex w-full items-center gap-3 text-left" @click="viewing = t">
                                    <UiIconAvatar :icon="MessageSquareText" :color-index="t.id" size="md" />
                                    <span class="min-w-0">
                                        <span class="block truncate font-medium hover:underline">{{ t.name }}</span>
                                        <span class="block truncate text-xs text-on-surface-variant">{{ t.preview.body }}</span>
                                        <span v-if="t.issue && t.status === 'APPROVED'" class="block text-xs whitespace-normal text-warning-600">{{ t.issue }}</span>
                                    </span>
                                </button>
                            </td>
                            <td><UiBadge :tone="TEMPLATE_TONE[t.status] ?? 'neutral'" class="whitespace-nowrap">{{ t.status_label }}</UiBadge></td>
                            <td class="hidden text-right whitespace-nowrap lg:table-cell">
                                <UiButton v-if="!t.issue" size="sm" @click="build('campaign', null, false, t.id)">Nova campanha</UiButton>
                                <UiButton v-else-if="t.recreate" size="sm" @click="emit('recreate', t)">{{ recreateLabel(t) }}</UiButton>
                            </td>
                            <td><UiRowMenu :items="templateMenu(t)" :label="`Ações para ${t.name}`" /></td>
                        </tr>
                    </tbody>
                </table>
            </UiDataTable>
        </section>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            <UiCard title="Ajustes" class="h-full">
                <form id="wa-marketing-settings" class="space-y-6" @submit.prevent="saveSettings">
                    <UiSwitch v-model="settings.enabled" label="Marketing pelo WhatsApp" description="Libera os envios e a opção de receber novidades em Meu perfil e na confirmação do celular." />
                    <UiSwitch v-model="settings.invites" :disabled="!settings.enabled" label="Convites na tela" description="Pergunta no Início, no cadastro e depois de assinar se a pessoa quer receber. Nenhuma mensagem é enviada para isso." />
                    <div class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-2">
                        <UiInput v-model="settings.daily_limit" type="number" min="1" max="10000" label="Mensagens por dia" :error="settings.errors.daily_limit" help="O limite do número na Meta é dividido com os convites." />
                        <UiInput v-model="settings.min_days" type="number" min="1" max="90" label="Dias entre mensagens" :error="settings.errors.min_days" help="Para a mesma pessoa." />
                    </div>
                </form>
                <template #footer><UiButton type="submit" form="wa-marketing-settings" variant="primary" :loading="settings.processing">Salvar</UiButton></template>
            </UiCard>
            <UiCard title="Quem recebe" class="h-full">
                <ul class="list-disc space-y-2 pl-5 text-sm text-on-surface-variant">
                    <li>Só quem aceitou e confirmou o celular: em Meu perfil, na confirmação do celular ou nos convites na tela, quando ligados.</li>
                    <li>Os números que os clientes digitam para os envelopes e os contatos não entram: quem assina dá o próprio número.</li>
                    <li>Toda mensagem leva o botão Não quero receber, que tira a pessoa da lista na hora.</li>
                    <li>Se a Meta acusar problema de qualidade, o envio para sozinho, para proteger os convites e os códigos.</li>
                </ul>
            </UiCard>
        </div>

        <WaCampaignDrawer v-model:open="drawer" :kind="kind" :source="source" :duplicate="duplicate" :marketing="m" :template-id="templateId" />
        <WaSingleSend v-model:open="single" :templates="m.templates" :template-id="templateId" />
        <UiDrawer v-model:open="viewOpen" :title="viewing?.name ?? 'Modelo'">
            <div v-if="viewing" class="space-y-5">
                <UiBadge :tone="TEMPLATE_TONE[viewing.status] ?? 'neutral'">{{ viewing.status_label }}</UiBadge>
                <p v-if="viewing.issue" class="text-sm text-on-surface-variant">{{ viewing.issue }}</p>
                <WaPreview :preview="viewing.preview" />
            </div>
        </UiDrawer>
        <ConfirmDialog v-model:request="confirmRequest" />
    </div>
</template>
