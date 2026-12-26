<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import UiAlert from '@/Components/ui/UiAlert.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiCheckbox from '@/Components/ui/UiCheckbox.vue';
import UiDateInput from '@/Components/ui/UiDateInput.vue';
import UiDrawer from '@/Components/ui/UiDrawer.vue';
import UiInput from '@/Components/ui/UiInput.vue';
import UiSegmented from '@/Components/ui/UiSegmented.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import { todayISO } from '@/lib/format';
import { http } from '@/lib/http';
import WaPreview from './WaPreview.vue';
import { marketingOptions, type WaCampaign, type WaMarketing } from './types';

/**
 * Montar uma campanha (um público, uma vez) ou uma automação (cada pessoa, tantos dias depois de um acontecimento). O número
 * de pessoas é contado no servidor a cada mudança do público.
 */
const props = defineProps<{ kind: 'campaign' | 'automation'; source: WaCampaign | null; duplicate: boolean; marketing: WaMarketing; templateId?: number | null }>();
const open = defineModel<boolean>('open', { default: false });

const form = useForm({
    kind: 'campaign' as 'campaign' | 'automation',
    name: '',
    template_id: null as number | null,
    segment: 'all',
    plan_id: null as number | null,
    admins: false,
    trigger: 'welcome',
    delay_days: 0 as number | string,
    when: 'now' as 'draft' | 'now' | 'schedule',
    date: null as string | null,
    hour: 10,
});
const editing = computed(() => !!props.source && !props.duplicate);
const automation = computed(() => form.kind === 'automation');
const usable = computed(() => props.marketing.templates.filter((t) => !t.issue));

watch(open, (v) => {
    if (!v) return;
    const s = props.source;
    form.defaults({
        kind: s && s.kind !== 'single' ? s.kind : props.kind,
        name: s ? (props.duplicate ? `${s.name} (cópia)`.slice(0, 120) : s.name) : '',
        template_id: usable.value.find((t) => t.id === (s ? s.template_id : props.templateId))?.id ?? (usable.value.length === 1 ? usable.value[0].id : null),
        segment: s?.segment ?? 'all',
        plan_id: s?.plan_id ?? null,
        admins: s?.admins ?? false,
        trigger: s?.trigger ?? 'welcome',
        delay_days: s?.delay_days ?? 0,
        when: editing.value && s?.status === 'scheduled' ? 'schedule' : 'now',
        date: editing.value ? (s?.date ?? null) : null,
        hour: (editing.value ? s?.hour : null) ?? 10,
    });
    form.reset();
    form.clearErrors();
});

const template = computed(() => props.marketing.templates.find((t) => t.id === form.template_id) ?? null);
const hours = computed(() => Array.from({ length: props.marketing.hours[1] - props.marketing.hours[0] }, (_, i) => ({ value: props.marketing.hours[0] + i, label: `${props.marketing.hours[0] + i}h` })));

const total = ref<number | null>(null);
const audience = computed(() => {
    const q = new URLSearchParams({ segment: form.segment, admins: form.admins ? '1' : '0' });
    if (form.plan_id) q.set('plan_id', String(form.plan_id));
    return q.toString();
});
watch(
    [audience, open],
    async ([q, isOpen]) => {
        total.value = null;
        if (!isOpen) return;
        try {
            const r = await http<{ total: number }>(`${route('superadmin.whatsapp.marketing.audience')}?${q}`);
            if (q === audience.value) total.value = r.total;
        } catch {
            // Sem a conta, a campanha pode ser montada do mesmo jeito.
        }
    },
    { flush: 'post' },
);
const people = (n: number) => `${n.toLocaleString('pt-BR')} ${n === 1 ? 'pessoa' : 'pessoas'}`;
const reach = computed(() => {
    if (total.value === null) return 'Contando as pessoas…';
    if (automation.value) return `${people(total.value)} no público hoje. Só entra quem completar o prazo depois de a automação ser ativada.`;
    const days = Math.ceil(total.value / Math.max(1, props.marketing.daily_limit));
    return `${people(total.value)}${days > 1 ? `, em cerca de ${days} dias com o limite de ${props.marketing.daily_limit} por dia` : ''}.`;
});

function submit(when: 'draft' | 'go') {
    form.transform((d) => ({ ...d, when: when === 'draft' ? 'draft' : automation.value ? 'now' : d.when }));
    const options = { preserveScroll: true, onSuccess: () => (open.value = false) };
    if (editing.value && props.source) form.put(route('superadmin.whatsapp.marketing.update', props.source.id), options);
    else form.post(route('superadmin.whatsapp.marketing.store'), options);
}
const title = computed(() => `${editing.value ? 'Editar' : 'Nova'} ${automation.value ? 'automação' : 'campanha'}`);
</script>

<template>
    <UiDrawer v-model:open="open" :title="title" wide>
        <form id="wa-campaign-form" class="space-y-6" @submit.prevent="submit('go')">
            <UiAlert v-if="!usable.length" tone="warning">Nenhum modelo de Marketing aprovado pela Meta. Crie um e espere a aprovação para enviar.</UiAlert>
            <UiInput v-model="form.name" label="Nome" required maxlength="120" :error="form.errors.name" help="Só a equipe vê." />

            <div v-if="automation" class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-3">
                <div class="sm:col-span-2"><UiSelect v-model="form.trigger" label="Quando enviar" :options="marketing.triggers" :error="form.errors.trigger" /></div>
                <UiInput v-model="form.delay_days" type="number" min="0" max="365" label="Dias depois" required :error="form.errors.delay_days" />
            </div>

            <div class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-2">
                <UiSelect v-model="form.segment" label="Público" :options="marketing.segments" :error="form.errors.segment" />
                <UiSelect v-model="form.plan_id" label="Plano" placeholder="Todos os planos" :options="marketing.plans" :error="form.errors.plan_id" />
            </div>
            <UiCheckbox v-model="form.admins" label="Só os administradores das contas" />
            <p class="text-sm text-on-surface-variant" aria-live="polite">{{ reach }}</p>

            <UiSelect v-model="form.template_id" label="Modelo" required placeholder="Escolha o modelo" :options="marketingOptions(marketing.templates)" :error="form.errors.template_id" />
            <WaPreview v-if="template" :preview="template.preview" />

            <template v-if="!automation">
                <div>
                    <p id="wa-when" class="ods-label">Envio</p>
                    <UiSegmented v-model="form.when" labelledby="wa-when" :options="[{ value: 'now', label: 'Agora' }, { value: 'schedule', label: 'Agendar' }]" />
                </div>
                <div v-if="form.when === 'schedule'" class="grid grid-cols-1 gap-x-4 gap-y-6 sm:grid-cols-2">
                    <UiDateInput v-model="form.date" label="Data" required :min="todayISO()" :error="form.errors.date" />
                    <UiSelect v-model="form.hour" label="Hora (Brasília)" :options="hours" :error="form.errors.hour" />
                </div>
            </template>
            <p class="text-xs text-on-surface-variant">As mensagens saem aos poucos, das {{ marketing.hours[0] }}h às {{ marketing.hours[1] }}h de Brasília. Quem recebeu outra há menos de {{ marketing.min_days }} dias fica de fora.</p>
        </form>
        <template #footer>
            <UiButton variant="ghost" @click="open = false">Cancelar</UiButton>
            <UiButton :disabled="form.processing || !form.template_id" @click="submit('draft')">Salvar rascunho</UiButton>
            <UiButton variant="primary" type="submit" form="wa-campaign-form" :loading="form.processing" :disabled="!form.template_id">{{ automation ? 'Ativar' : form.when === 'schedule' ? 'Agendar' : 'Enviar' }}</UiButton>
        </template>
    </UiDrawer>
</template>
