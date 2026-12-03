<script setup>
import { onUnmounted, ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    mendeley: { type: Object, required: true },
});

const record = ref(props.mendeley.lastImport ? { ...props.mendeley.lastImport } : null);
const connected = ref(props.mendeley.connected ?? false);
const starting = ref(false);
const error = ref('');
let timer = null;

const statusLabels = {
    running: 'Mengimpor dari Mendeley…',
    done: 'Impor selesai',
    partial: 'Impor selesai sebagian',
    failed: 'Impor gagal',
};

function statusUrl() {
    return route('projects.mendeley.import.status', { project: props.projectId });
}

async function poll() {
    try {
        const response = await window.axios.get(statusUrl(), {
            headers: { Accept: 'application/json' },
        });
        if (response.data.status === 'none') return;
        record.value = { ...(record.value || {}), ...response.data };
        if (['running'].includes(response.data.status)) {
            schedulePoll();
        }
    } catch (e) {
        error.value = 'Gagal memeriksa status impor.';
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
        await window.axios.post(
            route('projects.mendeley.import.store', { project: props.projectId }),
            {},
            { headers: { Accept: 'application/json' } },
        );
        record.value = {
            ...(record.value || {}),
            status: 'running',
            imported_count: 0,
            skipped_count: 0,
            failed_count: 0,
            message: null,
        };
        schedulePoll();
    } catch (e) {
        if (e.response?.status === 429) {
            error.value = 'Terlalu banyak permintaan. Coba lagi sebentar lagi.';
        } else if (e.response?.status === 503) {
            error.value = e.response?.data?.message || 'Mendeley tidak tersedia saat ini.';
        } else {
            error.value = e.response?.data?.message || 'Gagal memulai impor dari Mendeley.';
        }
    } finally {
        starting.value = false;
    }
}

if (record.value && record.value.status === 'running') {
    schedulePoll();
}

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <section class="rounded-sm border border-line bg-surface p-5 transition-colors duration-200 hover:border-line-dark">
        <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Impor dari Mendeley</h2>

        <div v-if="!connected" class="mt-2">
            <p class="text-sm text-ink-soft">
                Mendeley belum terhubung — hubungkan dulu dari dashboard untuk mengimpor library Mendeley ke proyek ini.
            </p>
        </div>

        <div v-else class="mt-2 space-y-3">
            <p class="text-sm text-ink-soft">
                Ambil dokumen dari library Mendeley ke workspace proyek ini. Duplikat (DOI sama atau judul + tahun sama) dilewati, bukan dibuat ganda.
            </p>

            <p v-if="record && record.status !== 'running'" class="text-sm text-ink">
                <span class="font-medium">{{ statusLabels[record.status] || record.status }}</span>
                <span v-if="record.message" class="text-ink-soft"> — {{ record.message }}</span>
            </p>
            <p v-else-if="record && record.status === 'running'" class="text-sm font-medium text-ink">
                {{ statusLabels.running }}
            </p>

            <button
                type="button"
                :disabled="starting || record?.status === 'running'"
                class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60"
                @click="start"
            >
                {{ starting || record?.status === 'running' ? 'Mengimpor…' : 'Impor dari Mendeley' }}
            </button>
        </div>

        <p v-if="error" class="mt-3 text-sm text-brick">{{ error }}</p>
    </section>
</template>
