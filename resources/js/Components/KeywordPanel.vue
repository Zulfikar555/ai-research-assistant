<script setup>
import { Link } from '@inertiajs/vue3';
import { onUnmounted, ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    latestKeywordSet: { type: Object, default: null },
});

const set = ref(props.latestKeywordSet ? { ...props.latestKeywordSet } : null);
const starting = ref(false);
const error = ref('');
let timer = null;

const statusLabels = {
    queued: 'Antre — menunggu giliran di antrean AI',
    running: 'Sedang dibuat…',
    done: 'Kata kunci siap',
    failed: 'Generate kata kunci gagal',
};

function statusUrl(id) {
    return route('projects.keywords.status', {
        project: props.projectId,
        keywordSet: id,
    });
}

async function poll() {
    if (!set.value) return;
    try {
        const response = await window.axios.get(statusUrl(set.value.id), {
            headers: { Accept: 'application/json' },
        });
        set.value = { ...set.value, ...response.data };
        if (['queued', 'running'].includes(response.data.status)) {
            schedulePoll();
        }
    } catch (e) {
        error.value = 'Gagal memeriksa status kata kunci.';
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
            route('projects.keywords.store', { project: props.projectId }),
            {},
            { headers: { Accept: 'application/json' } },
        );
        set.value = {
            id: response.data.keyword_set_id,
            status: response.data.status,
            keywords_id: [],
            keywords_en: [],
            error_message: null,
        };
        schedulePoll();
    } catch (e) {
        if (e.response?.status === 429) {
            error.value = 'Terlalu banyak permintaan. Coba lagi sebentar lagi.';
        } else {
            error.value = e.response?.data?.message || 'Gagal memulai generate kata kunci.';
        }
    } finally {
        starting.value = false;
    }
}

if (set.value && ['queued', 'running'].includes(set.value.status)) {
    schedulePoll();
}

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Kata kunci riset</h3>

        <div v-if="!set" class="mt-3">
            <p class="text-sm text-gray-600">
                Variasi kata kunci pencarian (Bahasa Indonesia + Inggris) dibuat AI dari judul dan deskripsi proyek —
                sinonim, istilah terkait, dan perluasan akronim. Klik satu kata kunci untuk langsung mencari jurnal.
            </p>
            <button
                type="button"
                :disabled="starting"
                class="mt-3 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-60"
                @click="start"
            >
                {{ starting ? 'Memulai…' : 'Generate kata kunci' }}
            </button>
        </div>

        <div v-else class="mt-3 space-y-4">
            <p class="text-sm text-gray-900">
                <span class="font-medium">{{ statusLabels[set.status] || set.status }}</span>
            </p>

            <p v-if="set.status === 'failed' && set.error_message" class="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                {{ set.error_message }}
            </p>

            <div v-if="set.status === 'done'">
                <div v-if="set.keywords_id?.length">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">Bahasa Indonesia</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <Link
                            v-for="keyword in set.keywords_id"
                            :key="'id-' + keyword"
                            :href="route('projects.search', { project: projectId, q: keyword })"
                            class="rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100"
                        >
                            {{ keyword }}
                        </Link>
                    </div>
                </div>
                <div v-if="set.keywords_en?.length" class="mt-3">
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">English</p>
                    <div class="mt-2 flex flex-wrap gap-2">
                        <Link
                            v-for="keyword in set.keywords_en"
                            :key="'en-' + keyword"
                            :href="route('projects.search', { project: projectId, q: keyword })"
                            class="rounded-full border border-indigo-200 bg-indigo-50 px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100"
                        >
                            {{ keyword }}
                        </Link>
                    </div>
                </div>
                <p v-if="!set.keywords_id?.length && !set.keywords_en?.length" class="text-sm italic text-gray-500">
                    Tidak ada kata kunci yang dihasilkan.
                </p>
            </div>

            <div>
                <button
                    v-if="set.status === 'done' || set.status === 'failed'"
                    type="button"
                    :disabled="starting"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50 disabled:opacity-60"
                    @click="start"
                >
                    {{ starting ? 'Memulai…' : 'Generate ulang' }}
                </button>
            </div>
        </div>

        <p v-if="error" class="mt-3 text-sm text-red-600">{{ error }}</p>

        <p class="mt-4 text-xs text-gray-500">
            Kata kunci hanya istilah pencarian dari topik proyek — bukan judul paper, DOI, atau nama penulis.
        </p>
    </section>
</template>
