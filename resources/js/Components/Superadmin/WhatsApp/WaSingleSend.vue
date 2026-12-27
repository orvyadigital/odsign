<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import UiAutocomplete, { type Suggestion } from '@/Components/ui/UiAutocomplete.vue';
import UiButton from '@/Components/ui/UiButton.vue';
import UiModal from '@/Components/ui/UiModal.vue';
import UiSelect from '@/Components/ui/UiSelect.vue';
import { http } from '@/lib/http';
import WaPreview from './WaPreview.vue';
import { marketingOptions, type WaMarketingTemplate } from './types';

/** Envio único: um modelo de Marketing, na hora, para uma pessoa que aceitou receber. */
type Person = Suggestion & { id: string };
const props = defineProps<{ templates: WaMarketingTemplate[]; templateId?: number | null }>();
const open = defineModel<boolean>('open', { default: false });

const form = useForm({ person: null as string | null, template_id: null as number | null });
const usable = computed(() => props.templates.filter((t) => !t.issue));
const template = computed(() => usable.value.find((t) => t.id === form.template_id) ?? null);
const name = ref<string | null>('');
const picked = ref<Person | null>(null);

watch(open, (v) => {
    if (!v) return;
    form.reset();
    form.clearErrors();
    form.template_id = props.templateId ?? (usable.value.length === 1 ? usable.value[0].id : null);
    name.value = '';
    picked.value = null;
});
// O nome mudou depois da escolha: a pessoa escolhida não vale mais.
watch(name, (v) => {
    if (picked.value && v !== picked.value.name) {
        picked.value = null;
        form.person = null;
    }
});

const search = (q: string) => http<Person[]>(`${route('superadmin.whatsapp.marketing.people')}?q=${encodeURIComponent(q)}`);
function pick(s: Suggestion) {
    picked.value = s as Person;
    form.person = picked.value.id;
    name.value = s.name;
}
const submit = () => form.post(route('superadmin.whatsapp.marketing.single'), { preserveScroll: true, onSuccess: () => (open.value = false) });
</script>

<template>
    <UiModal v-model:open="open" title="Envio único">
        <form id="wa-single-form" class="space-y-6" @submit.prevent="submit">
            <UiAutocomplete v-model="name" label="Pessoa" required :fetcher="search" :error="form.errors.person" :help="picked ? (picked.email ?? 'Assinou um documento, sem cadastro.') : 'Nome, e-mail ou celular. Só aparece quem aceitou receber.'" @select="pick" />
            <UiSelect v-model="form.template_id" label="Modelo" required placeholder="Escolha o modelo" :options="marketingOptions(templates)" :error="form.errors.template_id" />
            <WaPreview v-if="template" :preview="template.preview" />
        </form>
        <template #footer>
            <UiButton variant="ghost" @click="open = false">Cancelar</UiButton>
            <UiButton variant="primary" type="submit" form="wa-single-form" :loading="form.processing" :disabled="!form.person || !form.template_id">Enviar agora</UiButton>
        </template>
    </UiModal>
</template>
