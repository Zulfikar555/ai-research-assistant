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
    passed: { text: 'Lolos pemeriksaan kualitas', class: 'bg-forest-soft text-forest' },
    flagged: { text: 'Ditandai — sebagian klaim dibuang karena tidak didukung bukti', class: 'bg-honey-soft text-honey' },
    failed: { text: 'Pemeriksaan kualitas gagal', class: 'bg-brick-soft text-brick' },
    pending: { text: 'Menunggu pemeriksaan kualitas', class: 'bg-paper text-ink-soft' },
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
                <Link :href="route('projects.papers.show', { project: project.id, savedPaper: savedPaper.id })" class="text-sm font-medium text-forest hover:text-forest-deep">← {{ paper.title }}</Link>
                <h1 class="mt-2 font-serif text-3xl font-medium text-ink">Analisis literatur AI</h1>
                <p class="mt-1 text-sm text-ink-soft">{{ project.title }}</p>
            </div>
        </template>

        <main class="mx-auto max-w-3xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <section class="rounded-sm border border-line bg-surface p-6 sm:p-8">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-sm bg-forest-soft px-2.5 py-1 text-xs font-medium text-forest">
                        {{ scopeLabels[analysis.input_scope]?.text || analysis.input_scope }}
                    </span>
                    <span v-if="qualityLabels[analysis.quality_status]" class="rounded-sm px-2.5 py-1 text-xs font-medium" :class="qualityLabels[analysis.quality_status].class">
                        {{ qualityLabels[analysis.quality_status].text }}
                    </span>
                    <span v-if="analysis.relevance_score !== null && analysis.relevance_score !== undefined" class="rounded-sm bg-paper px-2.5 py-1 text-xs font-medium text-ink">
                        Relevansi {{ analysis.relevance_score }}/100
                    </span>
                </div>

                <p class="mt-4 rounded bg-honey-soft px-3 py-2 text-sm text-honey">
                    {{ scopeLabels[analysis.input_scope]?.note || '' }}
                </p>

                <h2 class="mt-6 text-sm font-semibold uppercase tracking-wide text-ink-soft">Ringkasan</h2>
                <p v-if="analysis.summary" class="mt-2 whitespace-pre-line text-sm leading-7 text-ink">{{ analysis.summary }}</p>
                <p v-else class="mt-2 text-sm italic text-ink-soft">Tidak ada ringkasan yang lolos pemeriksaan kualitas.</p>

                <div v-if="analysis.relevance_reason" class="mt-6">
                    <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Alasan relevansi</h2>
                    <p class="mt-2 text-sm leading-7 text-ink">{{ analysis.relevance_reason }}</p>
                </div>
            </section>

            <section v-for="(label, section) in sectionLabels" :key="section" class="rounded-sm border border-line bg-surface p-6 sm:p-8">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">{{ label }}</h2>
                <ul v-if="evidencesBySection[section].length" class="mt-4 space-y-5">
                    <li v-for="evidence in evidencesBySection[section]" :key="evidence.id">
                        <p class="text-sm leading-7 text-ink">{{ evidence.claim }}</p>
                        <blockquote class="mt-2 rounded bg-paper px-4 py-3 text-sm leading-6 text-ink">
                            “{{ evidence.quote }}”
                            <footer class="mt-1 text-xs text-ink-soft">
                                Bukti · {{ evidence.locator }} · sumber: {{ evidence.source_field === 'abstract' ? 'abstrak' : 'metadata' }}
                            </footer>
                        </blockquote>
                    </li>
                </ul>
                <p v-else-if="claimsOf(section).length" class="mt-4 text-sm text-ink-soft">
                    {{ claimsOf(section).map((c) => c.claim).join(' ') }}
                </p>
                <p v-else class="mt-4 text-sm italic text-ink-soft">
                    Tidak disebutkan pada {{ analysis.input_scope === 'abstract' ? 'abstrak' : (analysis.input_scope === 'full_text' ? 'full text' : 'metadata') }} — dikosongkan, bukan dikarang.
                </p>
            </section>

            <section v-if="analysis.quality_notes?.length" class="rounded-sm border border-honey/25 bg-honey-soft p-5 sm:p-6">
                <h2 class="text-sm font-semibold text-honey">Catatan pemeriksaan kualitas</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-honey">
                    <li v-for="(note, index) in analysis.quality_notes" :key="index">{{ note }}</li>
                </ul>
                <p class="mt-3 text-xs text-honey">
                    Klaim yang tidak didukung kutipan dari sumber dibuang otomatis dan tidak ditampilkan di atas.
                </p>
            </section>

            <p class="text-xs text-ink-soft">
                Analisis dibuat oleh AI dari metadata dan abstrak tersimpan. Periksa selalu kutipan bukti di atas sebelum mengutip hasil ini dalam tulisanmu.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
