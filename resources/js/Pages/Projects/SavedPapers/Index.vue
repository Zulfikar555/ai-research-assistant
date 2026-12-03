<script setup>
import MendeleyImportPanel from '@/Components/MendeleyImportPanel.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    project: { type: Object, required: true },
    savedPapers: { type: Object, required: true },
    exportHistories: { type: Array, default: () => [] },
    mendeley: { type: Object, required: true },
});

const pdfLabels = {
    available: { text: 'PDF tersedia', class: 'bg-emerald-50 text-emerald-700' },
    limited: { text: 'Akses terbatas', class: 'bg-amber-50 text-amber-700' },
    unavailable: { text: 'PDF tidak tersedia', class: 'bg-gray-100 text-gray-600' },
};

function removeSaved(savedPaper) {
    if (!window.confirm('Hapus artikel ini dari workspace proyek?')) return;
    router.delete(route('projects.papers.destroy', { project: props.project.id, savedPaper: savedPaper.id }));
}

function formatDate(value) {
    return value ? new Date(value).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
}
</script>

<template>
    <Head :title="`Jurnal tersimpan — ${project.title}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <Link :href="route('projects.show', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← {{ project.title }}</Link>
                    <h1 class="mt-2 text-2xl font-semibold text-gray-900">Jurnal tersimpan</h1>
                    <p class="mt-1 text-sm text-gray-500">Workspace jurnal untuk proyek ini. Metadata berasal dari sumber akademik asli, bukan karangan.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('projects.search', project.id)" class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700">Cari jurnal lagi</Link>
                    <Link :href="route('projects.comparisons.index', project.id)" class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">Perbandingan literatur</Link>
                    <a v-if="savedPapers.data.length" :href="route('projects.exports.download', { project: project.id, format: 'ris' })" class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">Ekspor RIS</a>
                    <a v-if="savedPapers.data.length" :href="route('projects.exports.download', { project: project.id, format: 'bibtex' })" class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">Ekspor BibTeX</a>
                </div>
            </div>
        </template>

        <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <MendeleyImportPanel :project-id="project.id" :mendeley="mendeley" />

            <div v-if="savedPapers.data.length" class="space-y-3">
                <article v-for="saved in savedPapers.data" :key="saved.id" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <Link :href="route('projects.papers.show', { project: project.id, savedPaper: saved.id })" class="text-base font-semibold text-gray-900 hover:text-indigo-700">{{ saved.paper.title }}</Link>
                            <p class="mt-1 text-sm text-gray-600">
                                <span v-if="saved.paper.authors?.length">{{ saved.paper.authors.slice(0, 4).join(', ') }}<span v-if="saved.paper.authors.length > 4">, dkk.</span></span>
                                <span v-else class="italic">Penulis tidak tercantum pada metadata sumber</span>
                                <span v-if="saved.paper.year"> · {{ saved.paper.year }}</span>
                            </p>
                            <p class="mt-1 text-sm text-gray-500">
                                <span v-if="saved.paper.source">{{ saved.paper.source }}</span>
                                <span v-if="saved.paper.publisher && saved.paper.publisher !== saved.paper.source"> · {{ saved.paper.publisher }}</span>
                            </p>
                            <p v-if="saved.paper.doi" class="mt-1 break-all text-xs text-gray-500">DOI: {{ saved.paper.doi }}</p>
                            <p v-if="saved.notes" class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">{{ saved.notes }}</p>
                        </div>
                        <div class="flex flex-col items-end gap-2">
                            <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="pdfLabels[saved.paper.pdf_status]?.class || pdfLabels.unavailable.class">
                                {{ pdfLabels[saved.paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                            </span>
                            <span v-if="saved.paper.open_access" class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">Akses terbuka</span>
                            <span class="text-xs text-gray-500">Disimpan {{ formatDate(saved.created_at) }}</span>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-3 border-t border-gray-100 pt-3">
                        <Link :href="route('projects.papers.show', { project: project.id, savedPaper: saved.id })" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">Lihat detail →</Link>
                        <a :href="route('projects.papers.exports.download', { project: project.id, savedPaper: saved.id, format: 'ris' })" class="text-sm font-medium text-gray-700 hover:text-gray-900">RIS</a>
                        <a :href="route('projects.papers.exports.download', { project: project.id, savedPaper: saved.id, format: 'bibtex' })" class="text-sm font-medium text-gray-700 hover:text-gray-900">BibTeX</a>
                        <button type="button" class="text-sm font-medium text-red-600 hover:text-red-800" @click="removeSaved(saved)">Hapus dari workspace</button>
                    </div>
                </article>
            </div>

            <div v-else class="rounded-xl border border-gray-200 bg-white p-8 text-center shadow-sm">
                <p class="text-sm font-medium text-gray-900">Belum ada jurnal tersimpan.</p>
                <p class="mt-1 text-sm text-gray-500">Cari jurnal, lalu simpan hasil yang relevan ke workspace proyek ini.</p>
                <Link :href="route('projects.search', project.id)" class="mt-4 inline-flex rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700">Cari jurnal</Link>
            </div>

            <nav v-if="savedPapers.links?.length > 3" class="mt-6 flex flex-wrap justify-center gap-1" aria-label="Pagination">
                <Link
                    v-for="link in savedPapers.links"
                    :key="link.label"
                    :href="link.url || '#'"
                    :class="['rounded-lg px-3 py-1.5 text-sm', link.active ? 'bg-indigo-600 font-semibold text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50', !link.url ? 'pointer-events-none opacity-50' : '']"
                    v-html="link.label"
                />
            </nav>

            <section v-if="exportHistories.length" class="mt-8 rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                <h2 class="text-sm font-semibold text-gray-900">Riwayat ekspor</h2>
                <p class="mt-1 text-xs text-gray-500">Setiap unduhan RIS/BibTeX dari proyek ini tercatat di sini.</p>
                <ul class="mt-3 divide-y divide-gray-100 text-sm">
                    <li v-for="entry in exportHistories" :key="entry.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span class="font-medium text-gray-900">{{ entry.format === 'ris' ? 'RIS (.ris)' : 'BibTeX (.bib)' }}</span>
                        <span class="text-gray-600">{{ entry.paper_count }} paper · {{ formatDate(entry.exported_at) }}</span>
                    </li>
                </ul>
            </section>

            <p class="mt-8 text-xs text-gray-500">
                Menghapus jurnal dari workspace tidak menghapus metadata paper itu sendiri; paper yang sama masih bisa disimpan lagi atau di proyek lain.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
