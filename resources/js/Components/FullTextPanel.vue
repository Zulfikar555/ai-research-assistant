<script setup>
import { onUnmounted, ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    savedPaperId: { type: Number, required: true },
    fullText: { type: Object, default: null },
});

const record = ref(props.fullText ? { ...props.fullText } : null);
const starting = ref(false);
const error = ref('');
let timer = null;

const statusLabels = {
    pending: 'Antre — menunggu giliran di antrean',
    running: 'Mengunduh + mengekstrak PDF…',
    ready: 'Full text tersedia',
    failed: 'Pengambilan full text gagal',
    unavailable: 'Tidak ada PDF open access',
};

const sourceLabels = {
    provider: 'tautan PDF dari metadata sumber',
    unpaywall: 'Unpaywall (open access)',
};

function statusUrl() {
    return route('projects.papers.fulltext.status', {
        project: props.projectId,
        savedPaper: props.savedPaperId,
    });
}

async function poll() {
    try {
        const response = await window.axios.get(statusUrl(), {
            headers: { Accept: 'application/json' },
        });
        if (response.data.status === 'none') return;
        record.value = { ...(record.value || {}), ...response.data };
        if (['pending', 'running'].includes(response.data.status)) {
            schedulePoll();
        }
    } catch (e) {
        error.value = 'Gagal memeriksa status full text.';
    }
}

function schedulePoll() {
    clearTimeout(timer);
    timer = setTimeout(poll, 3000);
}

async function start() {
    starting.value = true;
    error.value = '';
    try {
        const response = await window.axios.post(
            route('projects.papers.fulltext.store', {
                project: props.projectId,
                savedPaper: props.savedPaperId,
            }),
            {},
            { headers: { Accept: 'application/json' } },
        );
        record.value = {
            ...(record.value || {}),
            id: response.data.full_text_id,
            status: response.data.status,
            text_chars: response.data.text_chars ?? record.value?.text_chars ?? 0,
            source: response.data.source ?? record.value?.source ?? null,
            error_message: null,
        };
        if (['pending', 'running'].includes(response.data.status)) {
            schedulePoll();
        }
    } catch (e) {
        if (e.response?.status === 429) {
            error.value = 'Terlalu banyak permintaan. Coba lagi sebentar lagi.';
        } else {
            error.value = e.response?.data?.message || 'Gagal memulai pengambilan full text.';
        }
    } finally {
        starting.value = false;
    }
}

if (record.value && ['pending', 'running'].includes(record.value.status)) {
    schedulePoll();
}

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Full text (open access)</h3>

        <div v-if="!record" class="mt-3">
            <p class="text-sm text-gray-600">
                Ambil teks lengkap paper ini dari PDF open access yang legal (tautan dari metadata sumber atau Unpaywall).
                Setelah tersedia, analisis AI bisa memakai full text, bukan hanya abstrak.
            </p>
            <button
                type="button"
                :disabled="starting"
                class="mt-3 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-60"
                @click="start"
            >
                {{ starting ? 'Memulai…' : 'Ambil full text' }}
            </button>
        </div>

        <div v-else class="mt-3 space-y-3">
            <p class="text-sm text-gray-900">
                <span class="font-medium">{{ statusLabels[record.status] || record.status }}</span>
                <span v-if="record.status === 'ready'" class="text-gray-500">
                    · {{ Number(record.text_chars || 0).toLocaleString('id-ID') }} karakter
                    <span v-if="record.source"> · sumber: {{ sourceLabels[record.source] || record.source }}</span>
                </span>
            </p>

            <p v-if="record.status === 'failed' && record.error_message" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                {{ record.error_message }}
            </p>

            <p v-if="record.status === 'unavailable'" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                {{ record.error_message || 'Paper ini tidak punya PDF open access. Analisis tetap bisa memakai abstrak/metadata.' }}
            </p>

            <div>
                <button
                    v-if="['failed', 'unavailable', 'ready'].includes(record.status)"
                    type="button"
                    :disabled="starting"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 disabled:opacity-60"
                    @click="start"
                >
                    {{ starting ? 'Memulai…' : record.status === 'ready' ? 'Ambil ulang full text' : 'Coba lagi' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mt-3 text-sm text-red-600">{{ error }}</p>

        <p class="mt-4 text-xs text-gray-500">
            PDF hanya diunduh dari lokasi open access yang legal. Aplikasi tidak mengunduh dari sumber berbayar atau bajakan, dan tidak menyimpan salinan PDF — hanya teks hasil ekstraksi.
        </p>
    </section>
</template>
