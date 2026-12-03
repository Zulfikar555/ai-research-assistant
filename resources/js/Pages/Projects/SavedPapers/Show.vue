<script setup>
import AnalysisPanel from '@/Components/AnalysisPanel.vue';
import FullTextPanel from '@/Components/FullTextPanel.vue';
import MetadataValidation from '@/Components/MetadataValidation.vue';
import SaveToMendeleyPanel from '@/Components/SaveToMendeleyPanel.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';

const props = defineProps({
    project: { type: Object, required: true },
    savedPaper: { type: Object, required: true },
    paper: { type: Object, required: true },
    validation: { type: Object, required: true },
    fullText: { type: Object, default: null },
    latestAnalysis: { type: Object, default: null },
    mendeley: { type: Object, required: true },
});

const providerLabels = {
    openalex: 'OpenAlex',
    crossref: 'Crossref',
    semantic_scholar: 'Semantic Scholar',
};

const pdfLabels = {
    available: { text: 'PDF tersedia (akses terbuka)', class: 'bg-forest-soft text-forest' },
    limited: { text: 'Akses terbatas — tautan ke halaman penerbit', class: 'bg-honey-soft text-honey' },
    unavailable: { text: 'PDF tidak tersedia pada metadata', class: 'bg-paper text-ink-soft' },
};

const notesForm = useForm({ notes: props.savedPaper.notes ?? '' });

function saveNotes() {
    notesForm.patch(route('projects.papers.update', { project: props.project.id, savedPaper: props.savedPaper.id }), {
        preserveScroll: true,
    });
}

function removeSaved() {
    if (!window.confirm('Hapus artikel ini dari workspace proyek?')) return;
    router.delete(route('projects.papers.destroy', { project: props.project.id, savedPaper: props.savedPaper.id }));
}
</script>

<template>
    <Head :title="paper.title" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('projects.papers.index', project.id)" class="text-sm font-medium text-forest hover:text-forest-deep">← Jurnal tersimpan</Link>
                <h1 class="mt-2 font-serif text-3xl font-medium text-ink">Detail jurnal tersimpan</h1>
                <p class="mt-1 text-sm text-ink-soft">{{ project.title }} · sumber {{ providerLabels[paper.provider] || paper.provider || '—' }}</p>
            </div>
        </template>

        <main class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <article class="rounded-sm border border-line bg-surface p-6 transition-colors duration-200 hover:border-line-dark sm:p-8">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-sm bg-forest-soft px-2.5 py-1 text-xs font-medium text-forest">{{ providerLabels[paper.provider] || paper.provider || '—' }}</span>
                    <span class="rounded-sm px-2.5 py-1 text-xs font-medium" :class="pdfLabels[paper.pdf_status]?.class || pdfLabels.unavailable.class">
                        {{ pdfLabels[paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                    </span>
                    <span v-if="paper.open_access" class="rounded-sm bg-forest-soft px-2.5 py-1 text-xs font-medium text-forest">Akses terbuka (open access)</span>
                    <span v-if="fullText?.status === 'ready'" class="rounded-sm bg-forest-soft px-2.5 py-1 text-xs font-medium text-forest">Full text tersedia ({{ Number(fullText.text_chars || 0).toLocaleString('id-ID') }} karakter)</span>
                </div>

                <h2 class="mt-4 font-serif text-2xl font-medium leading-snug text-ink">{{ paper.title }}</h2>

                <dl class="mt-6 grid gap-4 border-t border-line pt-5 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="font-medium text-ink-soft">Penulis</dt>
                        <dd class="mt-1 text-ink">{{ paper.authors?.length ? paper.authors.join(', ') : 'Tidak tercantum pada metadata sumber' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-ink-soft">Tahun</dt>
                        <dd class="mt-1 text-ink">{{ paper.year ?? 'Tidak tersedia' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-ink-soft">Penerbit / jurnal</dt>
                        <dd class="mt-1 text-ink">{{ paper.source || paper.publisher || 'Tidak tersedia' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-ink-soft">DOI</dt>
                        <dd class="mt-1 break-all text-ink">
                            <a v-if="paper.doi" :href="`https://doi.org/${paper.doi}`" target="_blank" rel="noopener noreferrer" class="text-forest hover:text-forest-deep">{{ paper.doi }}</a>
                            <span v-else>Tidak tersedia</span>
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="font-medium text-ink-soft">Tautan sumber asli</dt>
                        <dd class="mt-1 break-all">
                            <a v-if="paper.doi" :href="`https://doi.org/${paper.doi}`" target="_blank" rel="noopener noreferrer" class="text-forest hover:text-forest-deep">https://doi.org/{{ paper.doi }}</a>
                            <span v-else class="text-ink">Tidak tersedia</span>
                        </dd>
                    </div>
                </dl>

                <h3 class="mt-8 text-sm font-semibold uppercase tracking-wide text-ink-soft">Abstrak</h3>
                <p v-if="paper.abstract" class="mt-2 whitespace-pre-line text-sm leading-7 text-ink">{{ paper.abstract }}</p>
                <p v-else class="mt-2 text-sm italic text-ink-soft">Abstrak tidak disediakan oleh sumber ini. Aplikasi tidak menulis abstrak sendiri.</p>

                <div class="mt-8 flex flex-wrap gap-3 border-t border-line pt-5">
                    <a
                        v-if="paper.pdf_url"
                        :href="paper.pdf_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep"
                    >
                        Buka PDF
                    </a>
                    <a
                        v-if="paper.doi || paper.pdf_url"
                        :href="route('projects.papers.download', { project: props.project.id, savedPaper: props.savedPaper.id })"
                        class="rounded border border-forest bg-surface px-4 py-2.5 text-sm font-semibold text-forest hover:bg-forest-soft"
                    >
                        Download PDF
                    </a>
                    <span v-else class="rounded bg-paper px-4 py-2.5 text-sm font-medium text-ink-soft">PDF tidak tersedia</span>
                    <a
                        :href="route('projects.papers.exports.download', { project: props.project.id, savedPaper: props.savedPaper.id, format: 'ris' })"
                        class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper"
                    >
                        Ekspor RIS
                    </a>
                    <a
                        :href="route('projects.papers.exports.download', { project: props.project.id, savedPaper: props.savedPaper.id, format: 'bibtex' })"
                        class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper"
                    >
                        Ekspor BibTeX
                    </a>
                    <button type="button" class="rounded border border-brick/40 px-4 py-2.5 text-sm font-semibold text-brick hover:bg-brick-soft" @click="removeSaved">
                        Hapus dari workspace
                    </button>
                </div>

                <p class="mt-6 text-xs text-ink-soft">
                    "Download PDF" mengunduh PDF open access dari sumber legal (atau Unpaywall bila tersedia) dan tidak menyimpan salinan di server; bila tidak ada PDF legal, unduhan ditolak dengan alasan yang jelas.
                </p>
            </article>

            <MetadataValidation :validation="validation" />

            <FullTextPanel :project-id="project.id" :saved-paper-id="savedPaper.id" :full-text="fullText" />

            <SaveToMendeleyPanel :project-id="project.id" :saved-paper-id="savedPaper.id" :mendeley="mendeley" />

            <AnalysisPanel
                :project-id="project.id"
                :saved-paper-id="savedPaper.id"
                :latest-analysis="latestAnalysis"
                :full-text-available="fullText?.status === 'ready'"
                :full-text-chars="fullText?.text_chars ?? 0"
            />

            <section class="rounded-sm border border-line bg-surface p-5 sm:p-6">
                <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Catatan</h3>
                <form class="mt-3" @submit.prevent="saveNotes">
                    <textarea
                        v-model="notesForm.notes"
                        rows="3"
                        maxlength="2000"
                        placeholder="Catatan pribadi tentang jurnal ini (misalnya: relevan untuk bab 2, metode mirip)…"
                        class="w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest"
                    />
                    <p v-if="notesForm.errors.notes" class="mt-2 text-sm text-brick">{{ notesForm.errors.notes }}</p>
                    <div class="mt-3 flex items-center gap-3">
                        <button type="submit" :disabled="notesForm.processing" class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60">
                            Simpan catatan
                        </button>
                        <p v-if="notesForm.recentlySuccessful" class="text-sm font-medium text-forest">Catatan tersimpan.</p>
                    </div>
                </form>
            </section>
        </main>
    </AuthenticatedLayout>
</template>
