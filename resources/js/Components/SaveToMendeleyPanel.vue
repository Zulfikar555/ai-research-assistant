<script setup>
import { onMounted, onUnmounted, ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    savedPaperId: { type: Number, required: true },
    mendeley: { type: Object, required: true },
});

const documentId = ref(props.mendeley.document_id ?? null);
const connected = ref(props.mendeley.connected ?? false);
const status = ref(documentId.value ? 'saved' : 'none');
// PDF upload state (Fase 11): null = metadata only (upload not
// attempted on this path), pending | uploaded | unavailable | failed.
const pdfStatus = ref(props.mendeley.pdf_status ?? null);
const fileId = ref(props.mendeley.mendeley_file_id ?? null);
const error = ref('');
const starting = ref(false);
let timer = null;

const statusLabels = {
    queued: 'Menyimpan ke Mendeley…',
    saved: 'Tersimpan di Mendeley',
    failed: 'Gagal menyimpan ke Mendeley',
};

const pdfLabels = {
    pending: 'PDF sedang diunggah ke Mendeley…',
    uploaded: 'PDF terlampir di Mendeley.',
    unavailable: 'Tidak ada PDF open access untuk paper ini — metadata tetap tersimpan.',
    failed: 'PDF gagal diunggah ke Mendeley.',
    metadata: 'Metadata tersimpan. PDF tidak diunggah otomatis dari jalur ini.',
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
            pdfStatus.value = response.data.pdf_status ?? null;
            fileId.value = response.data.mendeley_file_id ?? null;
            // Keep watching while the PDF upload is in flight.
            if (pdfStatus.value === 'pending') {
                schedulePoll();
            }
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
    // A "Coba lagi" click while the metadata is saved and the PDF
    // failed is a PDF-only retry — the controller re-dispatches the
    // upload job and nothing else.
    const pdfRetry = status.value === 'saved' && pdfStatus.value === 'failed';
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
            pdfStatus.value = response.data.pdf_status ?? null;
            fileId.value = response.data.mendeley_file_id ?? null;
            if (pdfRetry) {
                // The job has just been re-dispatched; watch it live.
                pdfStatus.value = 'pending';
                schedulePoll();
            } else if (pdfStatus.value === 'pending') {
                schedulePoll();
            }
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

onMounted(() => {
    // Page reloaded while the PDF upload was in flight: resume watching.
    if (status.value === 'saved' && pdfStatus.value === 'pending') {
        schedulePoll();
    }
});

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <section class="rounded-sm border border-line bg-surface p-5 sm:p-6 transition-colors duration-200 hover:border-line-dark">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Mendeley</h3>

        <div v-if="!connected" class="mt-3">
            <p class="text-sm text-ink-soft">
                Mendeley belum terhubung — hubungkan dulu dari dashboard untuk menyimpan paper ini ke library Mendeley.
                Sementara itu, ekspor RIS/BibTeX di atas tetap bisa dipakai.
            </p>
        </div>

        <div v-else-if="status === 'saved'" class="mt-3">
            <p class="text-sm text-ink">
                <span class="font-medium">{{ statusLabels.saved }}</span>
                <span v-if="documentId" class="block break-all text-xs text-ink-soft">ID Mendeley: {{ documentId }}</span>
            </p>

            <p v-if="pdfStatus === 'pending'" class="mt-2 text-sm font-medium text-ink">{{ pdfLabels.pending }}</p>
            <p v-else-if="pdfStatus === 'uploaded'" class="mt-2 text-sm text-ink">{{ pdfLabels.uploaded }}</p>
            <p v-else-if="pdfStatus === 'unavailable'" class="mt-2 text-sm text-ink-soft">{{ pdfLabels.unavailable }}</p>
            <div v-else-if="pdfStatus === 'failed'" class="mt-2 space-y-2">
                <p class="text-sm text-brick">{{ pdfLabels.failed }}</p>
                <button
                    type="button"
                    :disabled="starting"
                    class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60"
                    @click="start"
                >
                    {{ starting ? 'Memproses…' : 'Coba lagi unggah PDF' }}
                </button>
            </div>
            <p v-else class="mt-2 text-sm text-ink-soft">{{ pdfLabels.metadata }}</p>
        </div>

        <div v-else class="mt-3 space-y-3">
            <p class="text-sm text-ink-soft">
                Simpan paper ini ke library Mendeley. Kalau paper yang sama sudah tersimpan (di proyek ini atau proyek lain), tidak dibuat duplikat.
            </p>
            <p v-if="status === 'queued'" class="text-sm font-medium text-ink">{{ statusLabels.queued }}</p>
            <button
                type="button"
                :disabled="starting || status === 'queued'"
                class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60"
                @click="start"
            >
                {{ starting || status === 'queued' ? 'Memproses…' : status === 'failed' ? 'Coba lagi' : 'Simpan ke Mendeley' }}
            </button>
        </div>

        <p v-if="status === 'failed' && error" class="mt-3 rounded bg-brick-soft px-3 py-2 text-sm text-brick">{{ error }}</p>
        <p v-else-if="error" class="mt-3 text-sm text-brick">{{ error }}</p>

        <p class="mt-4 text-xs text-ink-soft">
            Kalau Mendeley sedang tidak tersedia, penyimpanan gagal dengan jujur dan paper tetap aman di workspace — gunakan ekspor RIS/BibTeX sebagai gantinya.
        </p>
    </section>
</template>
