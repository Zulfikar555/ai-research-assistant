<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    projects: { type: Object, required: true },
    statuses: { type: Array, required: true },
    flash: { type: Object, default: () => ({}) },
});

function removeProject(project) {
    if (window.confirm(`Hapus proyek “${project.title}”? Tindakan ini tidak dapat dibatalkan.`)) {
        router.delete(route('projects.destroy', project.id));
    }
}

function statusLabel(status) {
    return status === 'archived' ? 'Diarsipkan' : 'Aktif';
}
</script>

<template>
    <Head title="Proyek Riset" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-sm font-medium text-indigo-600">Workspace</p>
                    <h1 class="mt-1 text-2xl font-semibold text-gray-900">Proyek riset</h1>
                </div>
                <Link :href="route('projects.create')" class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700">Buat proyek</Link>
            </div>
        </template>

        <main class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
            <div v-if="flash.success" class="mb-6 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800" role="status">{{ flash.success }}</div>
            <div v-if="projects.data.length" class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                <ul class="divide-y divide-gray-100">
                    <li v-for="project in projects.data" :key="project.id" class="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0">
                            <Link :href="route('projects.show', project.id)" class="text-lg font-semibold text-gray-900 hover:text-indigo-700">{{ project.title }}</Link>
                            <p class="mt-1 line-clamp-2 text-sm text-gray-600">{{ project.description || 'Belum ada deskripsi.' }}</p>
                            <span class="mt-3 inline-flex rounded-full px-2.5 py-1 text-xs font-medium" :class="project.status === 'archived' ? 'bg-gray-100 text-gray-700' : 'bg-emerald-50 text-emerald-700'">{{ statusLabel(project.status) }}</span>
                        </div>
                        <div class="flex shrink-0 items-center gap-3 text-sm">
                            <Link :href="route('projects.edit', project.id)" class="font-medium text-indigo-700 hover:text-indigo-900">Ubah</Link>
                            <button type="button" class="font-medium text-red-600 hover:text-red-800" @click="removeProject(project)">Hapus</button>
                        </div>
                    </li>
                </ul>
                <nav v-if="projects.links.length > 3" class="flex flex-wrap gap-2 border-t border-gray-100 p-4" aria-label="Navigasi halaman">
                    <template v-for="(link, index) in projects.links" :key="index">
                        <span v-if="!link.url" class="rounded-md px-3 py-2 text-sm text-gray-400" v-html="link.label" />
                        <Link v-else :href="link.url" class="rounded-md px-3 py-2 text-sm" :class="link.active ? 'bg-indigo-600 text-white' : 'text-gray-700 hover:bg-gray-100'" v-html="link.label" />
                    </template>
                </nav>
            </div>
            <section v-else class="rounded-xl border border-dashed border-gray-300 bg-white px-6 py-14 text-center">
                <h2 class="text-lg font-semibold text-gray-900">Belum ada proyek riset</h2>
                <p class="mt-2 text-sm text-gray-600">Buat proyek untuk mulai mengatur pekerjaan riset Anda.</p>
                <Link :href="route('projects.create')" class="mt-5 inline-flex rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700">Buat proyek pertama</Link>
            </section>
        </main>
    </AuthenticatedLayout>
</template>
