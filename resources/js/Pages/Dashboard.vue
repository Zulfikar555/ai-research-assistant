<script setup>
import MendeleyConnectionPanel from '@/Components/MendeleyConnectionPanel.vue';
import TelegramPanel from '@/Components/TelegramPanel.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head } from '@inertiajs/vue3';

const props = defineProps({
    mendeley: { type: Object, required: true },
    telegram: { type: Object, required: true },
});
</script>

<template>
    <Head title="Dashboard" />

    <AuthenticatedLayout>
        <template #header>
            <h2
                class="font-serif text-2xl font-medium leading-tight text-ink"
            >
                Dashboard
            </h2>
        </template>

        <div class="py-12">
            <div class="mx-auto max-w-7xl space-y-8 sm:px-6 lg:px-8">
                <div class="anim-fade border-b border-line pb-6">
                    <p class="font-serif text-2xl font-medium text-ink sm:text-3xl">
                        You're logged in!
                    </p>
                </div>

                <div class="grid gap-6 lg:grid-cols-5">
                    <MendeleyConnectionPanel :connection="mendeley" class="anim-rise anim-delay-1 lg:col-span-3" />

                    <TelegramPanel :status="telegram" class="anim-rise anim-delay-2 lg:col-span-2" />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
