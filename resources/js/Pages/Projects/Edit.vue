<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import ProjectForm from '@/Components/ProjectForm.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({ project: { type: Object, required: true }, statuses: { type: Array, required: true } });
</script>

<template>
    <Head :title="`Ubah ${project.title}`" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('projects.show', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Kembali ke proyek</Link>
                <h1 class="mt-2 text-2xl font-semibold text-gray-900">Ubah proyek riset</h1>
            </div>
        </template>
        <main class="mx-auto max-w-3xl px-4 py-8 sm:px-6 lg:px-8">
            <ProjectForm :project="project" :statuses="statuses" />
        </main>
    </AuthenticatedLayout>
</template>
