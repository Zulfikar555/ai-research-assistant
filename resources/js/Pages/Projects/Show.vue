<script setup>
import KeywordPanel from '@/Components/KeywordPanel.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    project: { type: Object, required: true },
    latestKeywordSet: { type: Object, default: null },
});

function removeProject() {
    if (window.confirm(`Hapus proyek “${props.project.title}”? Tindakan ini tidak dapat dibatalkan.`)) {
        router.delete(route('projects.destroy', props.project.id));
    }
}
</script>

<template>
    <Head :title="project.title" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <Link :href="route('projects.index')" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Semua proyek</Link>
                    <h1 class="mt-2 text-2xl font-semibold text-gray-900">{{ project.title }}</h1>
                </div>
                <div class="flex items-center gap-3">
                    <Link :href="route('projects.edit', project.id)" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Ubah</Link>
                    <button type="button" class="rounded-lg px-4 py-2.5 text-sm font-semibold text-red-600 hover:bg-red-50" @click="removeProject">Hapus</button>
                </div>
            </div>
        </template>
        <main class="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:px-8">
            <article class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-100 pb-5">
                    <p class="text-sm text-gray-500">Dibuat {{ new Date(project.created_at).toLocaleDateString('id-ID', { dateStyle: 'long' }) }}</p>
                    <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium" :class="project.status === 'archived' ? 'bg-gray-100 text-gray-700' : 'bg-emerald-50 text-emerald-700'">{{ project.status === 'archived' ? 'Diarsipkan' : 'Aktif' }}</span>
                </div>
                <h2 class="mt-6 text-sm font-semibold uppercase tracking-wide text-gray-500">Deskripsi</h2>
                <p class="mt-2 whitespace-pre-line text-base leading-7 text-gray-800">{{ project.description || 'Belum ada deskripsi.' }}</p>
                <div class="mt-6 flex flex-wrap gap-3 border-t border-gray-100 pt-5">
                    <Link :href="route('projects.search', project.id)" class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700">Cari jurnal →</Link>
                    <Link :href="route('projects.papers.index', project.id)" class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">Jurnal tersimpan</Link>
                    <Link :href="route('projects.comparisons.index', project.id)" class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">Perbandingan literatur</Link>
                </div>
            </article>

            <KeywordPanel :project-id="project.id" :latest-keyword-set="latestKeywordSet" class="mt-6" />
        </main>
    </AuthenticatedLayout>
</template>
