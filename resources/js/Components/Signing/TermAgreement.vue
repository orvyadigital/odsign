<script setup lang="ts">
import UiCheckbox from '@/Components/ui/UiCheckbox.vue';

/**
 * A caixa que libera o Assinar (26/12/2026): um aceite só, do termo de uso de assinatura eletrônica e da Política de privacidade.
 * Vem sempre desmarcada. Fica ao lado do botão, na barra de baixo, ou no aviso do topo enquanto há campos a preencher.
 */
defineProps<{ privacyUrl?: string | null }>();
defineEmits<{ term: [] }>();
const model = defineModel<boolean>({ required: true });
</script>

<template>
    <UiCheckbox v-model="model" data-agreement>
        Li e aceito o <button type="button" class="ods-hit text-accent-600 underline" @click="$emit('term')">termo de uso de assinatura eletrônica</button><template v-if="privacyUrl">
            e a <a :href="privacyUrl" target="_blank" rel="noopener" class="ods-hit text-accent-600 underline">Política de privacidade<span class="sr-only"> (abre em outra aba)</span></a></template>.
    </UiCheckbox>
</template>
