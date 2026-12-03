<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ProjectForm from '@/Components/ProjectForm.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({ statuses: { type: Array, required: true } });
</script>

<template>
    <Head title="Buat Proyek Riset" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('projects.index')" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Semua proyek</Link>
                <h1 class="mt-2 text-2xl font-semibold text-gray-900">Buat proyek riset</h1>
            </div>
        </template>
        <main class="mx-auto max-w-3xl px-4 py-8 sm:px-6 lg:px-8">
            <ProjectForm :statuses="statuses" />
        </main>
    </AuthenticatedLayout>
</template>
