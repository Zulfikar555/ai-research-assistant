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
    passed: { text: 'Lolos pemeriksaan kualitas', class: 'bg-emerald-50 text-emerald-700' },
    flagged: { text: 'Ditandai — sebagian klaim dibuang karena tidak didukung bukti', class: 'bg-amber-50 text-amber-700' },
    failed: { text: 'Pemeriksaan kualitas gagal', class: 'bg-red-50 text-red-700' },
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
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Analisis AI</h3>

        <div v-if="!analysis" class="mt-3">
            <p class="text-sm text-gray-600">
                Analisis literatur oleh AI berdasarkan abstrak (atau metadata bila paper tidak punya abstrak).
                Setiap klaim dilengkapi kutipan bukti dari sumbernya.
            </p>
            <p v-if="fullTextAvailable" class="mt-2 text-sm text-emerald-700">
                Full text tersedia ({{ Number(fullTextChars || 0).toLocaleString('id-ID') }} karakter) — analisis full text memakai teks lengkap dari PDF open access.
            </p>
            <div class="mt-3 flex flex-wrap gap-3">
                <button
                    type="button"
                    :disabled="starting"
                    class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-60"
                    @click="start(false)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis dengan AI' }}
                </button>
                <button
                    v-if="fullTextAvailable"
                    type="button"
                    :disabled="starting"
                    class="rounded-lg border border-indigo-300 bg-white px-4 py-2 text-sm font-semibold text-indigo-700 shadow-sm hover:bg-indigo-50 disabled:opacity-60"
                    @click="start(true)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis full text' }}
                </button>
            </div>
        </div>

        <div v-else class="mt-3 space-y-3">
            <p class="text-sm text-gray-900">
                <span class="font-medium">{{ statusLabels[analysis.status] || analysis.status }}</span>
                <span v-if="analysis.input_scope" class="text-gray-500">
                    · sumber: {{ analysis.input_scope === 'abstract' ? 'abstrak' : analysis.input_scope === 'full_text' ? 'full text' : 'metadata saja' }}
                </span>
            </p>

            <p v-if="analysis.status === 'done' && analysis.quality_status && qualityLabels[analysis.quality_status]" class="text-xs">
                <span class="rounded-full px-2.5 py-1 font-medium" :class="qualityLabels[analysis.quality_status].class">
                    {{ qualityLabels[analysis.quality_status].text }}
                </span>
            </p>

            <p v-if="analysis.status === 'done' && analysis.relevance_score !== null && analysis.relevance_score !== undefined" class="text-sm text-gray-700">
                Relevansi terhadap topik proyek: <span class="font-semibold text-gray-900">{{ analysis.relevance_score }}/100</span>
            </p>

            <p v-if="analysis.status === 'failed' && analysis.error_message" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                {{ analysis.error_message }}
            </p>

            <div class="flex flex-wrap gap-3">
                <Link
                    v-if="analysis.status === 'done'"
                    :href="route('projects.papers.analyses.show', { project: projectId, savedPaper: savedPaperId, analysis: analysis.id })"
                    class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700"
                >
                    Lihat hasil analisis →
                </Link>
                <button
                    v-if="analysis.status === 'done' || analysis.status === 'failed'"
                    type="button"
                    :disabled="starting"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 disabled:opacity-60"
                    @click="start(false)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis ulang' }}
                </button>
                <button
                    v-if="fullTextAvailable && (analysis.status === 'done' || analysis.status === 'failed') && analysis.input_scope !== 'full_text'"
                    type="button"
                    :disabled="starting"
                    class="rounded-lg border border-indigo-300 bg-white px-4 py-2 text-sm font-semibold text-indigo-700 shadow-sm hover:bg-indigo-50 disabled:opacity-60"
                    @click="start(true)"
                >
                    {{ starting ? 'Memulai…' : 'Analisis full text' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mt-3 text-sm text-red-600">{{ error }}</p>

        <p class="mt-4 text-xs text-gray-500">
            Analisis AI tidak pernah mengarang metadata, judul, atau DOI — klaim tanpa kutipan bukti dari sumber akan dibuang otomatis.
        </p>
    </section>
</template>
