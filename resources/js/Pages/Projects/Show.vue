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
                    <Link :href="route('projects.index')" class="text-sm font-medium text-forest hover:text-forest-deep">← Semua proyek</Link>
                    <h1 class="mt-2 font-serif text-3xl font-medium text-ink">{{ project.title }}</h1>
                </div>
                <div class="flex items-center gap-3">
                    <Link :href="route('projects.edit', project.id)" class="rounded border border-line-dark px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Ubah</Link>
                    <button type="button" class="rounded px-4 py-2.5 text-sm font-semibold text-brick hover:bg-brick-soft" @click="removeProject">Hapus</button>
                </div>
            </div>
        </template>
        <main class="mx-auto max-w-4xl px-4 py-8 sm:px-6 lg:px-8">
            <article class="rounded-sm border border-line bg-surface p-6 sm:p-8">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b border-line pb-5">
                    <p class="text-sm text-ink-soft">Dibuat {{ new Date(project.created_at).toLocaleDateString('id-ID', { dateStyle: 'long' }) }}</p>
                    <span class="inline-flex rounded-sm px-2.5 py-1 text-xs font-medium" :class="project.status === 'archived' ? 'bg-paper text-ink' : 'bg-forest-soft text-forest'">{{ project.status === 'archived' ? 'Diarsipkan' : 'Aktif' }}</span>
                </div>
                <h2 class="mt-6 text-sm font-semibold uppercase tracking-wide text-ink-soft">Deskripsi</h2>
                <p class="mt-2 whitespace-pre-line text-base leading-7 text-ink">{{ project.description || 'Belum ada deskripsi.' }}</p>
                <div class="mt-6 flex flex-wrap gap-3 border-t border-line pt-5">
                    <Link :href="route('projects.search', project.id)" class="rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep">Cari jurnal →</Link>
                    <Link :href="route('projects.papers.index', project.id)" class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Jurnal tersimpan</Link>
                    <Link :href="route('projects.comparisons.index', project.id)" class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Perbandingan literatur</Link>
                </div>
            </article>

            <KeywordPanel :project-id="project.id" :latest-keyword-set="latestKeywordSet" class="mt-6" />
        </main>
    </AuthenticatedLayout>
</template>
