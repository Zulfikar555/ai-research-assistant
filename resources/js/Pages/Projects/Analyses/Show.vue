<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    savedPaper: { type: Object, required: true },
    paper: { type: Object, required: true },
    analysis: { type: Object, required: true },
    evidences: { type: Array, default: () => [] },
});

const sectionLabels = {
    methods: 'Metode',
    sample: 'Sampel',
    results: 'Hasil',
    limitations: 'Keterbatasan',
};

const qualityLabels = {
    passed: { text: 'Lolos pemeriksaan kualitas', class: 'bg-emerald-50 text-emerald-700' },
    flagged: { text: 'Ditandai — sebagian klaim dibuang karena tidak didukung bukti', class: 'bg-amber-50 text-amber-700' },
    failed: { text: 'Pemeriksaan kualitas gagal', class: 'bg-red-50 text-red-700' },
    pending: { text: 'Menunggu pemeriksaan kualitas', class: 'bg-gray-100 text-gray-600' },
};

const scopeLabels = {
    abstract: {
        text: 'Berdasarkan abstrak',
        note: 'Analisis ini HANYA berdasarkan abstrak paper — bukan full text. Jangan anggap analisis ini mencakup keseluruhan isi paper.',
    },
    metadata: {
        text: 'Berdasarkan metadata saja',
        note: 'Paper ini tidak punya abstrak tersimpan, jadi analisis hanya berdasarkan metadata (judul, penulis, tahun, jurnal, DOI). Bagian yang tidak disebutkan metadata dikosongkan, bukan dikarang.',
    },
    full_text: {
        text: 'Berdasarkan full text',
        note: 'Analisis ini berdasarkan teks lengkap paper dari sumber legal.',
    },
};

const evidencesBySection = computed(() => {
    const grouped = { methods: [], sample: [], results: [], limitations: [] };
    for (const evidence of props.evidences) {
        if (grouped[evidence.section]) {
            grouped[evidence.section].push(evidence);
        }
    }
    return grouped;
});

function claimsOf(section) {
    const stored = props.analysis[section];
    return Array.isArray(stored) ? stored : [];
}
</script>

<template>
    <Head :title="`Analisis AI — ${paper.title}`" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('projects.papers.show', { project: project.id, savedPaper: savedPaper.id })" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← {{ paper.title }}</Link>
                <h1 class="mt-2 text-2xl font-semibold text-gray-900">Analisis literatur AI</h1>
                <p class="mt-1 text-sm text-gray-500">{{ project.title }}</p>
            </div>
        </template>

        <main class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <section class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700">
                        {{ scopeLabels[analysis.input_scope]?.text || analysis.input_scope }}
                    </span>
                    <span v-if="qualityLabels[analysis.quality_status]" class="rounded-full px-2.5 py-1 text-xs font-medium" :class="qualityLabels[analysis.quality_status].class">
                        {{ qualityLabels[analysis.quality_status].text }}
                    </span>
                    <span v-if="analysis.relevance_score !== null && analysis.relevance_score !== undefined" class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-700">
                        Relevansi {{ analysis.relevance_score }}/100
                    </span>
                </div>

                <p class="mt-4 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                    {{ scopeLabels[analysis.input_scope]?.note || '' }}
                </p>

                <h2 class="mt-6 text-sm font-semibold uppercase tracking-wide text-gray-500">Ringkasan</h2>
                <p v-if="analysis.summary" class="mt-2 whitespace-pre-line text-sm leading-7 text-gray-800">{{ analysis.summary }}</p>
                <p v-else class="mt-2 text-sm italic text-gray-500">Tidak ada ringkasan yang lolos pemeriksaan kualitas.</p>

                <div v-if="analysis.relevance_reason" class="mt-6">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Alasan relevansi</h2>
                    <p class="mt-2 text-sm leading-7 text-gray-800">{{ analysis.relevance_reason }}</p>
                </div>
            </section>

            <section v-for="(label, section) in sectionLabels" :key="section" class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-500">{{ label }}</h2>
                <ul v-if="evidencesBySection[section].length" class="mt-4 space-y-5">
                    <li v-for="evidence in evidencesBySection[section]" :key="evidence.id">
                        <p class="text-sm leading-7 text-gray-900">{{ evidence.claim }}</p>
                        <blockquote class="mt-2 rounded-lg bg-gray-50 px-4 py-3 text-sm leading-6 text-gray-700">
                            “{{ evidence.quote }}”
                            <footer class="mt-1 text-xs text-gray-500">
                                Bukti · {{ evidence.locator }} · sumber: {{ evidence.source_field === 'abstract' ? 'abstrak' : 'metadata' }}
                            </footer>
                        </blockquote>
                    </li>
                </ul>
                <p v-else-if="claimsOf(section).length" class="mt-4 text-sm text-gray-500">
                    {{ claimsOf(section).map((c) => c.claim).join(' ') }}
                </p>
                <p v-else class="mt-4 text-sm italic text-gray-500">
                    Tidak disebutkan pada {{ analysis.input_scope === 'abstract' ? 'abstrak' : (analysis.input_scope === 'full_text' ? 'full text' : 'metadata') }} — dikosongkan, bukan dikarang.
                </p>
            </section>

            <section v-if="analysis.quality_notes?.length" class="rounded-xl border border-amber-200 bg-amber-50 p-5 shadow-sm sm:p-6">
                <h2 class="text-sm font-semibold text-amber-900">Catatan pemeriksaan kualitas</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-amber-900">
                    <li v-for="(note, index) in analysis.quality_notes" :key="index">{{ note }}</li>
                </ul>
                <p class="mt-3 text-xs text-amber-800">
                    Klaim yang tidak didukung kutipan dari sumber dibuang otomatis dan tidak ditampilkan di atas.
                </p>
            </section>

            <p class="text-xs text-gray-500">
                Analisis dibuat oleh AI dari metadata dan abstrak tersimpan. Periksa selalu kutipan bukti di atas sebelum mengutip hasil ini dalam tulisanmu.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
