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
    available: { text: 'PDF tersedia (akses terbuka)', class: 'bg-emerald-50 text-emerald-700' },
    limited: { text: 'Akses terbatas — tautan ke halaman penerbit', class: 'bg-amber-50 text-amber-700' },
    unavailable: { text: 'PDF tidak tersedia pada metadata', class: 'bg-gray-100 text-gray-600' },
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
                <Link :href="route('projects.papers.index', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Jurnal tersimpan</Link>
                <h1 class="mt-2 text-2xl font-semibold text-gray-900">Detail jurnal tersimpan</h1>
                <p class="mt-1 text-sm text-gray-500">{{ project.title }} · sumber {{ providerLabels[paper.provider] || paper.provider || '—' }}</p>
            </div>
        </template>

        <main class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <article class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700">{{ providerLabels[paper.provider] || paper.provider || '—' }}</span>
                    <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="pdfLabels[paper.pdf_status]?.class || pdfLabels.unavailable.class">
                        {{ pdfLabels[paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                    </span>
                    <span v-if="paper.open_access" class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">Akses terbuka (open access)</span>
                    <span v-if="fullText?.status === 'ready'" class="rounded-full bg-teal-50 px-2.5 py-1 text-xs font-medium text-teal-700">Full text tersedia ({{ Number(fullText.text_chars || 0).toLocaleString('id-ID') }} karakter)</span>
                </div>

                <h2 class="mt-4 text-xl font-semibold leading-8 text-gray-900">{{ paper.title }}</h2>

                <dl class="mt-6 grid gap-4 border-t border-gray-100 pt-5 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="font-medium text-gray-500">Penulis</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.authors?.length ? paper.authors.join(', ') : 'Tidak tercantum pada metadata sumber' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Tahun</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.year ?? 'Tidak tersedia' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Penerbit / jurnal</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.source || paper.publisher || 'Tidak tersedia' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">DOI</dt>
                        <dd class="mt-1 break-all text-gray-900">
                            <a v-if="paper.doi" :href="`https://doi.org/${paper.doi}`" target="_blank" rel="noopener noreferrer" class="text-indigo-700 hover:text-indigo-900">{{ paper.doi }}</a>
                            <span v-else>Tidak tersedia</span>
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="font-medium text-gray-500">Tautan sumber asli</dt>
                        <dd class="mt-1 break-all">
                            <a v-if="paper.doi" :href="`https://doi.org/${paper.doi}`" target="_blank" rel="noopener noreferrer" class="text-indigo-700 hover:text-indigo-900">https://doi.org/{{ paper.doi }}</a>
                            <span v-else class="text-gray-900">Tidak tersedia</span>
                        </dd>
                    </div>
                </dl>

                <h3 class="mt-8 text-sm font-semibold uppercase tracking-wide text-gray-500">Abstrak</h3>
                <p v-if="paper.abstract" class="mt-2 whitespace-pre-line text-sm leading-7 text-gray-800">{{ paper.abstract }}</p>
                <p v-else class="mt-2 text-sm italic text-gray-500">Abstrak tidak disediakan oleh sumber ini. Aplikasi tidak menulis abstrak sendiri.</p>

                <div class="mt-8 flex flex-wrap gap-3 border-t border-gray-100 pt-5">
                    <a
                        v-if="paper.pdf_url"
                        :href="paper.pdf_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700"
                    >
                        Buka PDF
                    </a>
                    <a
                        v-if="paper.doi || paper.pdf_url"
                        :href="route('projects.papers.download', { project: props.project.id, savedPaper: props.savedPaper.id })"
                        class="rounded-lg border border-indigo-600 bg-white px-4 py-2.5 text-sm font-semibold text-indigo-700 shadow-sm hover:bg-indigo-50"
                    >
                        Download PDF
                    </a>
                    <span v-else class="rounded-lg bg-gray-100 px-4 py-2.5 text-sm font-medium text-gray-600">PDF tidak tersedia</span>
                    <a
                        :href="route('projects.papers.exports.download', { project: props.project.id, savedPaper: props.savedPaper.id, format: 'ris' })"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                    >
                        Ekspor RIS
                    </a>
                    <a
                        :href="route('projects.papers.exports.download', { project: props.project.id, savedPaper: props.savedPaper.id, format: 'bibtex' })"
                        class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50"
                    >
                        Ekspor BibTeX
                    </a>
                    <button type="button" class="rounded-lg border border-red-300 px-4 py-2.5 text-sm font-semibold text-red-700 hover:bg-red-50" @click="removeSaved">
                        Hapus dari workspace
                    </button>
                </div>

                <p class="mt-6 text-xs text-gray-500">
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

            <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
                <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Catatan</h3>
                <form class="mt-3" @submit.prevent="saveNotes">
                    <textarea
                        v-model="notesForm.notes"
                        rows="3"
                        maxlength="2000"
                        placeholder="Catatan pribadi tentang jurnal ini (misalnya: relevan untuk bab 2, metode mirip)…"
                        class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                    />
                    <p v-if="notesForm.errors.notes" class="mt-2 text-sm text-red-600">{{ notesForm.errors.notes }}</p>
                    <div class="mt-3 flex items-center gap-3">
                        <button type="submit" :disabled="notesForm.processing" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-60">
                            Simpan catatan
                        </button>
                        <p v-if="notesForm.recentlySuccessful" class="text-sm font-medium text-emerald-700">Catatan tersimpan.</p>
                    </div>
                </form>
            </section>
        </main>
    </AuthenticatedLayout>
</template>
