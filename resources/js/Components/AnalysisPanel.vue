<script setup>
import { Link } from '@inertiajs/vue3';
import { onUnmounted, ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    savedPaperId: { type: Number, required: true },
    latestAnalysis: { type: Object, default: null },
    fullTextAvailable: { type: Boolean, default: false },
    fullTextChars: { type: Number, default: 0 },
});

const analysis = ref(props.latestAnalysis ? { ...props.latestAnalysis } : null);
const starting = ref(false);
const error = ref('');
let timer = null;

const statusLabels = {
    queued: 'Antre — menunggu giliran di antrean AI',
    running: 'Sedang dianalisis…',
    done: 'Analisis selesai',
    failed: 'Analisis gagal',
};

const qualityLabels = {
    passed: { text: 'Lolos pemeriksaan kualitas', class: 'bg-forest-soft text-forest' },
    flagged: { text: 'Ditandai — sebagian klaim dibuang karena tidak didukung bukti', class: 'bg-honey-soft text-honey' },
    failed: { text: 'Pemeriksaan kualitas gagal', class: 'bg-brick-soft text-brick' },
};

function statusUrl(id) {
    return route('projects.papers.analyses.status', {
        project: props.projectId,
        savedPaper: props.savedPaperId,
        analysis: id,
    });
}

async function poll() {
    if (!analysis.value) return;
    try {
        const response = await window.axios.get(statusUrl(analysis.value.id), {
            headers: { Accept: 'application/json' },
        });
        analysis.value = { ...analysis.value, ...response.data };
        if (['queued', 'running'].includes(response.data.status)) {
            schedulePoll();
        }
    } catch (e) {
        error.value = 'Gagal memeriksa status analisis.';
    }
}

function schedulePoll() {
    clearTimeout(timer);
    timer = setTimeout(poll, 3000);
}

async function start(fullText = false) {
    starting.value = true;
    error.value = '';
    try {
        const response = await window.axios.post(
            route('projects.papers.analyses.store', {
                project: props.projectId,
                savedPaper: props.savedPaperId,
            }),
            { full_text: fullText },
            { headers: { Accept: 'application/json' } },
        );
        analysis.value = {
            id: response.data.analysis_id,
            status: response.data.status,
            input_scope: response.data.input_scope ?? null,
            quality_status: 'pending',
            relevance_score: null,
            error_message: null,
        };
        schedulePoll();
    } catch (e) {
        if (e.response?.status === 429) {
            error.value = 'Terlalu banyak permintaan analisis. Coba lagi sebentar lagi.';
        } else {
            error.value = e.response?.data?.message || 'Gagal memulai analisis.';
        }
    } finally {
        starting.value = false;
    }
}

if (analysis.value && ['queued', 'running'].includes(analysis.value.status)) {
    schedulePoll();
}

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <section class="rounded-sm border border-line bg-surface p-5 sm:p-6 transition-colors duration-200 hover:border-line-dark">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Analisis AI</h3>

        <div v-if="!analysis" class="mt-3">
            <p class="text-sm text-ink-soft">
                Analisis literatur oleh AI berdasarkan abstrak (atau metadata bila paper tidak punya abstrak).
                Setiap klaim dilengkapi kutipan bukti dari sumbernya.
            </p>
            <p v-if="fullTextAvailable" class="mt-2 text-sm text-forest">
                Full text tersedia ({{ Number(fullTextChars || 0).toLocaleString('id-ID') }} karakter) — analisis full text memakai teks lengkap dari PDF open access.
            </p>
            <div class="mt-3 flex flex-wrap gap-3">
                <button
                    type="button"
                    :disabled="starting"
                    class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60"
                    @click="start(false)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis dengan AI' }}
                </button>
                <button
                    v-if="fullTextAvailable"
                    type="button"
                    :disabled="starting"
                    class="rounded border border-forest bg-surface px-4 py-2 text-sm font-semibold text-forest hover:bg-forest-soft disabled:opacity-60"
                    @click="start(true)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis full text' }}
                </button>
            </div>
        </div>

        <div v-else class="mt-3 space-y-3">
            <p class="text-sm text-ink">
                <span class="font-medium">{{ statusLabels[analysis.status] || analysis.status }}</span>
                <span v-if="analysis.input_scope" class="text-ink-soft">
                    · sumber: {{ analysis.input_scope === 'abstract' ? 'abstrak' : analysis.input_scope === 'full_text' ? 'full text' : 'metadata saja' }}
                </span>
            </p>

            <p v-if="analysis.status === 'done' && analysis.quality_status && qualityLabels[analysis.quality_status]" class="text-xs">
                <span class="rounded-sm px-2.5 py-1 font-medium" :class="qualityLabels[analysis.quality_status].class">
                    {{ qualityLabels[analysis.quality_status].text }}
                </span>
            </p>

            <p v-if="analysis.status === 'done' && analysis.relevance_score !== null && analysis.relevance_score !== undefined" class="text-sm text-ink">
                Relevansi terhadap topik proyek: <span class="font-semibold text-ink">{{ analysis.relevance_score }}/100</span>
            </p>

            <p v-if="analysis.status === 'failed' && analysis.error_message" class="rounded bg-brick-soft px-3 py-2 text-sm text-brick">
                {{ analysis.error_message }}
            </p>

            <div class="flex flex-wrap gap-3">
                <Link
                    v-if="analysis.status === 'done'"
                    :href="route('projects.papers.analyses.show', { project: projectId, savedPaper: savedPaperId, analysis: analysis.id })"
                    class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep"
                >
                    Lihat hasil analisis →
                </Link>
                <button
                    v-if="analysis.status === 'done' || analysis.status === 'failed'"
                    type="button"
                    :disabled="starting"
                    class="rounded border border-line-dark bg-surface px-4 py-2 text-sm font-semibold text-ink hover:bg-paper disabled:opacity-60"
                    @click="start(false)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis ulang' }}
                </button>
                <button
                    v-if="fullTextAvailable && (analysis.status === 'done' || analysis.status === 'failed') && analysis.input_scope !== 'full_text'"
                    type="button"
                    :disabled="starting"
                    class="rounded border border-forest bg-surface px-4 py-2 text-sm font-semibold text-forest hover:bg-forest-soft disabled:opacity-60"
                    @click="start(true)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis full text' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mt-3 text-sm text-brick">{{ error }}</p>

        <p class="mt-4 text-xs text-ink-soft">
            Analisis AI tidak pernah mengarang metadata, judul, atau DOI — klaim tanpa kutipan bukti dari sumber akan dibuang otomatis.
        </p>
    </section>
</template>
