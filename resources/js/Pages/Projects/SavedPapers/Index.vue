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
    available: { text: 'PDF tersedia', class: 'bg-forest-soft text-forest' },
    limited: { text: 'Akses terbatas', class: 'bg-honey-soft text-honey' },
    unavailable: { text: 'PDF tidak tersedia', class: 'bg-paper text-ink-soft' },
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
                    <Link :href="route('projects.show', project.id)" class="text-sm font-medium text-forest hover:text-forest-deep">← {{ project.title }}</Link>
                    <h1 class="mt-2 font-serif text-3xl font-medium text-ink">Jurnal tersimpan</h1>
                    <p class="mt-1 text-sm text-ink-soft">Workspace jurnal untuk proyek ini. Metadata berasal dari sumber akademik asli, bukan karangan.</p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <Link :href="route('projects.search', project.id)" class="rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep">Cari jurnal lagi</Link>
                    <Link :href="route('projects.comparisons.index', project.id)" class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Perbandingan literatur</Link>
                    <a v-if="savedPapers.data.length" :href="route('projects.exports.download', { project: project.id, format: 'ris' })" class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Ekspor RIS</a>
                    <a v-if="savedPapers.data.length" :href="route('projects.exports.download', { project: project.id, format: 'bibtex' })" class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Ekspor BibTeX</a>
                </div>
            </div>
        </template>

        <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <MendeleyImportPanel :project-id="project.id" :mendeley="mendeley" />

            <div v-if="savedPapers.data.length" class="space-y-3">
                <article v-for="(saved, index) in savedPapers.data" :key="saved.id" class="anim-fade rounded-sm border border-line bg-surface p-5 transition-colors duration-200 hover:border-line-dark" :style="{ animationDelay: Math.min(index, 5) * 60 + 'ms' }">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div class="min-w-0 flex-1">
                            <Link :href="route('projects.papers.show', { project: project.id, savedPaper: saved.id })" class="link-underline font-serif text-lg font-medium text-ink hover:text-forest">{{ saved.paper.title }}</Link>
                            <p class="mt-1 text-sm text-ink-soft">
                                <span v-if="saved.paper.authors?.length">{{ saved.paper.authors.slice(0, 4).join(', ') }}<span v-if="saved.paper.authors.length > 4">, dkk.</span></span>
                                <span v-else class="italic">Penulis tidak tercantum pada metadata sumber</span>
                                <span v-if="saved.paper.year"> · {{ saved.paper.year }}</span>
                            </p>
                            <p class="mt-1 text-sm text-ink-soft">
                                <span v-if="saved.paper.source">{{ saved.paper.source }}</span>
                                <span v-if="saved.paper.publisher && saved.paper.publisher !== saved.paper.source"> · {{ saved.paper.publisher }}</span>
                            </p>
                            <p v-if="saved.paper.doi" class="mt-1 break-all text-xs text-ink-soft">DOI: {{ saved.paper.doi }}</p>
                            <p v-if="saved.notes" class="mt-3 rounded bg-honey-soft px-3 py-2 text-sm text-honey">{{ saved.notes }}</p>
                        </div>
                        <div class="flex flex-col items-end gap-2">
                            <span class="rounded-sm px-2.5 py-1 text-xs font-medium" :class="pdfLabels[saved.paper.pdf_status]?.class || pdfLabels.unavailable.class">
                                {{ pdfLabels[saved.paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                            </span>
                            <span v-if="saved.paper.open_access" class="rounded-sm bg-forest-soft px-2.5 py-1 text-xs font-medium text-forest">Akses terbuka</span>
                            <span class="text-xs text-ink-soft">Disimpan {{ formatDate(saved.created_at) }}</span>
                        </div>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-3 border-t border-line pt-3">
                        <Link :href="route('projects.papers.show', { project: project.id, savedPaper: saved.id })" class="text-sm font-medium text-forest hover:text-forest-deep">Lihat detail →</Link>
                        <a :href="route('projects.papers.exports.download', { project: project.id, savedPaper: saved.id, format: 'ris' })" class="text-sm font-medium text-ink hover:text-forest">RIS</a>
                        <a :href="route('projects.papers.exports.download', { project: project.id, savedPaper: saved.id, format: 'bibtex' })" class="text-sm font-medium text-ink hover:text-forest">BibTeX</a>
                        <button type="button" class="text-sm font-medium text-brick hover:text-brick-deep" @click="removeSaved(saved)">Hapus dari workspace</button>
                    </div>
                </article>
            </div>

            <div v-else class="rounded-sm border border-line bg-surface p-8 text-center">
                <p class="text-sm font-medium text-ink">Belum ada jurnal tersimpan.</p>
                <p class="mt-1 text-sm text-ink-soft">Cari jurnal, lalu simpan hasil yang relevan ke workspace proyek ini.</p>
                <Link :href="route('projects.search', project.id)" class="mt-4 inline-flex rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep">Cari jurnal</Link>
            </div>

            <nav v-if="savedPapers.links?.length > 3" class="mt-6 flex flex-wrap justify-center gap-1" aria-label="Pagination">
                <Link
                    v-for="link in savedPapers.links"
                    :key="link.label"
                    :href="link.url || '#'"
                    :class="['rounded px-3 py-1.5 text-sm', link.active ? 'bg-forest font-semibold text-white' : 'border border-line-dark text-ink hover:bg-paper', !link.url ? 'pointer-events-none opacity-50' : '']"
                    v-html="link.label"
                />
            </nav>

            <section v-if="exportHistories.length" class="mt-8 rounded-sm border border-line bg-surface p-5">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Riwayat ekspor</h2>
                <p class="mt-1 text-xs text-ink-soft">Setiap unduhan RIS/BibTeX dari proyek ini tercatat di sini.</p>
                <ul class="mt-3 divide-y divide-line text-sm">
                    <li v-for="entry in exportHistories" :key="entry.id" class="flex flex-wrap items-center justify-between gap-2 py-2">
                        <span class="font-medium text-ink">{{ entry.format === 'ris' ? 'RIS (.ris)' : 'BibTeX (.bib)' }}</span>
                        <span class="text-ink-soft">{{ entry.paper_count }} paper · {{ formatDate(entry.exported_at) }}</span>
                    </li>
                </ul>
            </section>

            <p class="mt-8 text-xs text-ink-soft">
                Menghapus jurnal dari workspace tidak menghapus metadata paper itu sendiri; paper yang sama masih bisa disimpan lagi atau di proyek lain.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
