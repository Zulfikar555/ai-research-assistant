<script setup>
import ApplicationLogo from '@/Components/ApplicationLogo.vue';
import { Link } from '@inertiajs/vue3';

defineProps({
    wide: {
        type: Boolean,
        default: false,
    },
});
</script>

<template>
    <div
        class="flex min-h-screen flex-col items-center bg-paper pt-6 sm:justify-center sm:pt-0"
    >
        <div class="flex flex-col items-center">
            <Link href="/" class="anim-fade">
                <ApplicationLogo class="h-16 w-16 fill-current text-ink" />
            </Link>
            <Link href="/" class="anim-rise anim-delay-1 mt-4 text-center">
                <span class="block font-serif text-2xl leading-none text-ink">Riset AI</span>
                <span class="mt-2 block text-[11px] font-semibold uppercase tracking-[0.22em] text-ink-faint">Asisten Riset Akademik</span>
            </Link>
        </div>

        <div
            v-if="!wide"
            class="anim-rise anim-delay-2 mt-6 w-full overflow-hidden border border-line bg-surface px-6 py-4 sm:max-w-md sm:rounded"
        >
            <slot />
        </div>
        <div v-else class="anim-rise anim-delay-2 mt-6 w-full">
            <slot />
        </div>
    </div>
</template>
