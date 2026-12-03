<script setup>
import { onMounted, ref } from 'vue';

const model = defineModel({
    type: String,
    required: true,
});

const input = ref(null);

onMounted(() => {
    if (input.value.hasAttribute('autofocus')) {
        input.value.focus();
    }
});

defineExpose({ focus: () => input.value.focus() });
</script>

<template>
    <input
        class="rounded-sm border-line-dark bg-surface text-ink shadow-none transition-colors duration-200 placeholder:text-ink-faint focus:border-forest focus:ring-forest"
        v-model="model"
        ref="input"
    />
</template>
