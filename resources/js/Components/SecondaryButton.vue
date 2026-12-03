<script setup>
defineProps({
    type: {
        type: String,
        default: 'button',
    },
});
</script>

<template>
    <button
        :type="type"
        class="inline-flex items-center rounded-sm border border-line-dark bg-surface px-4 py-2 text-xs font-semibold uppercase tracking-widest text-ink transition duration-200 ease-in-out active:scale-[0.98] hover:bg-paper focus:outline-none focus:ring-2 focus:ring-forest focus:ring-offset-2 focus:ring-offset-paper disabled:opacity-25"
    >
        <slot />
    </button>
</template>
