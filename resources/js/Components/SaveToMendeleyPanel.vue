<script setup>
import { onUnmounted, ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    savedPaperId: { type: Number, required: true },
    mendeley: { type: Object, required: true },
});

const documentId = ref(props.mendeley.document_id ?? null);
const connected = ref(props.mendeley.connected ?? false);
const status = ref(documentId.value ? 'saved' : 'none');
const error = ref('');
const starting = ref(false);
let timer = null;

const statusLabels = {
    queued: 'Menyimpan ke Mendeley…',
    saved: 'Tersimpan di Mendeley',
    failed: 'Gagal menyimpan ke Mendeley',
};

function statusUrl() {
    return route('projects.papers.mendeley.status', {
        project: props.projectId,
        savedPaper: props.savedPaperId,
    });
}

async function poll() {
    try {
        const response = await window.axios.get(statusUrl(), {
            headers: { Accept: 'application/json' },
        });
        if (response.data.status === 'saved') {
            status.value = 'saved';
            documentId.value = response.data.mendeley_document_id;
            return;
        }
        if (response.data.status === 'failed') {
            status.value = 'failed';
            error.value = response.data.message || 'Gagal menyimpan ke Mendeley.';
            return;
        }
        if (['queued', 'running'].includes(response.data.status)) {
            status.value = 'queued';
            schedulePoll();
        }
    } catch (e) {
        error.value = 'Gagal memeriksa status Mendeley.';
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
            route('projects.papers.mendeley.store', {
                project: props.projectId,
                savedPaper: props.savedPaperId,
            }),
            {},
            { headers: { Accept: 'application/json' } },
        );
        if (response.data.status === 'saved') {
            status.value = 'saved';
            documentId.value = response.data.mendeley_document_id;
        } else {
            status.value = 'queued';
            schedulePoll();
        }
    } catch (e) {
        if (e.response?.status === 429) {
            error.value = 'Terlalu banyak permintaan. Coba lagi sebentar lagi.';
        } else if (e.response?.status === 503) {
            status.value = 'failed';
            error.value = e.response?.data?.message || 'Mendeley tidak tersedia saat ini.';
        } else {
            error.value = e.response?.data?.message || 'Gagal menyimpan ke Mendeley.';
        }
    } finally {
        starting.value = false;
    }
}

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Mendeley</h3>

        <div v-if="!connected" class="mt-3">
            <p class="text-sm text-gray-600">
                Mendeley belum terhubung — hubungkan dulu dari dashboard untuk menyimpan paper ini ke library Mendeley.
                Sementara itu, ekspor RIS/BibTeX di atas tetap bisa dipakai.
            </p>
        </div>

        <div v-else-if="status === 'saved'" class="mt-3">
            <p class="text-sm text-gray-900">
                <span class="font-medium">{{ statusLabels.saved }}</span>
                <span v-if="documentId" class="block break-all text-xs text-gray-500">ID Mendeley: {{ documentId }}</span>
            </p>
        </div>

        <div v-else class="mt-3 space-y-3">
            <p class="text-sm text-gray-600">
                Simpan paper ini ke library Mendeley. Kalau paper yang sama sudah tersimpan (di proyek ini atau proyek lain), tidak dibuat duplikat.
            </p>
            <p v-if="status === 'queued'" class="text-sm font-medium text-gray-900">{{ statusLabels.queued }}</p>
            <button
                type="button"
                :disabled="starting || status === 'queued'"
                class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-60"
                @click="start"
            >
                {{ starting || status === 'queued' ? 'Memproses…' : status === 'failed' ? 'Coba lagi' : 'Simpan ke Mendeley' }}
            </button>
        </div>

        <p v-if="status === 'failed' && error" class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">{{ error }}</p>
        <p v-else-if="error" class="mt-3 text-sm text-red-600">{{ error }}</p>

        <p class="mt-4 text-xs text-gray-500">
            Kalau Mendeley sedang tidak tersedia, penyimpanan gagal dengan jujur dan paper tetap aman di workspace — gunakan ekspor RIS/BibTeX sebagai gantinya.
        </p>
    </section>
</template>
