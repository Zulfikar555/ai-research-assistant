<script setup>
import SavePaperButton from '@/Components/SavePaperButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    providers: { type: Array, required: true },
    searchId: { type: String, default: null },
    search: { type: Object, default: null },
    savedKeys: { type: Object, default: () => ({ dois: [], titleKeys: [] }) },
    keywordSet: { type: Object, default: null },
    initialQuery: { type: String, default: '' },
});

const form = reactive({
    query: props.initialQuery || props.search?.criteria?.query || '',
    year_from: props.search?.criteria?.year_from ?? '',
    year_to: props.search?.criteria?.year_to ?? '',
    author: props.search?.criteria?.author ?? '',
    doi: props.search?.criteria?.doi ?? '',
    type: props.search?.criteria?.type ?? '',
    source: props.search?.criteria?.source ?? '',
    sources: props.search?.criteria?.sources?.length ? [...props.search.criteria.sources] : props.providers.map((p) => p.key),
});

const run = ref(props.search);
const searchId = ref(props.searchId);
const submitting = ref(false);
const formError = ref('');
const errors = ref({});
const showFilters = ref(false);

// Papers already saved in this project (DOI or normalised title), so the
// save button can show the saved state without another round trip.
const savedDois = ref(new Set((props.savedKeys?.dois ?? []).map((doi) => String(doi).toLowerCase())));
const savedTitleKeys = ref(new Set(props.savedKeys?.titleKeys ?? []));

function paperKey(paper) {
    if (paper.doi) return `doi:${String(paper.doi).toLowerCase()}`;
    const titleKey = String(paper.title ?? '').toLowerCase().replace(/[^a-z0-9]+/g, '');
    return titleKey ? `title:${titleKey}` : '';
}

function isSaved(paper) {
    const key = paperKey(paper);
    if (key.startsWith('doi:')) return savedDois.value.has(key.slice(4));
    if (key.startsWith('title:')) return savedTitleKeys.value.has(key.slice(6));
    return false;
}

function markSaved(paper) {
    const key = paperKey(paper);
    if (key.startsWith('doi:')) savedDois.value.add(key.slice(4));
    if (key.startsWith('title:')) savedTitleKeys.value.add(key.slice(6));
}

let pollTimer = null;

const isPending = computed(() => ['queued', 'running'].includes(run.value?.status));
const results = computed(() => run.value?.results ?? []);
const providerStatus = computed(() => run.value?.providers ?? {});

const statusLabel = {
    queued: 'Menunggu antrean',
    running: 'Mencari di sumber akademik…',
    completed: 'Selesai',
    failed: 'Gagal',
};

function toggleSource(key) {
    const index = form.sources.indexOf(key);
    if (index >= 0) {
        if (form.sources.length > 1) form.sources.splice(index, 1);
    } else {
        form.sources.push(key);
    }
}

function payload() {
    const out = { query: form.query, sources: form.sources };
    ['year_from', 'year_to'].forEach((k) => {
        if (form[k] !== '' && form[k] !== null) out[k] = Number(form[k]);
    });
    ['author', 'doi', 'type', 'source'].forEach((k) => {
        if (form[k]) out[k] = form[k];
    });
    return out;
}

async function submit() {
    formError.value = '';
    errors.value = {};

    if (form.query.trim().length < 2) {
        formError.value = 'Masukkan minimal 2 karakter kata kunci.';
        return;
    }

    submitting.value = true;
    try {
        const response = await window.axios.post(route('projects.search.store', props.project.id), payload(), {
            headers: { Accept: 'application/json' },
        });
        searchId.value = response.data.search_id;
        run.value = { status: 'queued', results: [], errors: {}, providers: {}, total: 0 };
        window.history.replaceState({}, '', route('projects.search', { project: props.project.id, searchId: searchId.value }));
        poll();
    } catch (error) {
        if (error.response?.status === 422) {
            errors.value = error.response.data.errors ?? {};
            formError.value = 'Periksa kembali isian filter pencarian.';
        } else if (error.response?.status === 429) {
            formError.value = 'Terlalu banyak pencarian. Tunggu sebentar sebelum mencoba lagi.';
        } else {
            formError.value = 'Pencarian tidak dapat dijalankan. Coba lagi.';
        }
    } finally {
        submitting.value = false;
    }
}

function poll() {
    stopPolling();
    if (!searchId.value) return;

    pollTimer = window.setTimeout(async () => {
        try {
            const response = await window.axios.get(
                route('projects.search.status', { project: props.project.id, searchId: searchId.value }),
                { headers: { Accept: 'application/json' } },
            );
            run.value = response.data;
            if (['queued', 'running'].includes(run.value.status)) {
                poll();
            }
        } catch (error) {
            if (error.response?.status !== 404) {
                formError.value = 'Gagal memuat status pencarian.';
            }
        }
    }, 1500);
}

function stopPolling() {
    if (pollTimer) {
        window.clearTimeout(pollTimer);
        pollTimer = null;
    }
}

function articleUrl(paper) {
    return route('projects.articles.show', {
        project: props.project.id,
        provider: paper.provider,
        id: paper.provider_id,
    });
}

function useKeyword(keyword) {
    form.query = keyword;
    submit();
}

const pdfLabels = {
    available: { text: 'PDF tersedia', class: 'bg-emerald-50 text-emerald-700' },
    limited: { text: 'Akses terbatas', class: 'bg-amber-50 text-amber-700' },
    unavailable: { text: 'PDF tidak tersedia', class: 'bg-gray-100 text-gray-600' },
};

onMounted(() => {
    if (isPending.value) poll();
});

onBeforeUnmount(stopPolling);
</script>

<template>
    <Head :title="`Cari jurnal — ${project.title}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <Link :href="route('projects.show', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← {{ project.title }}</Link>
                    <h1 class="mt-2 text-2xl font-semibold text-gray-900">Pencarian jurnal</h1>
                    <p class="mt-1 text-sm text-gray-500">Topik, judul, atau kata kunci. Hasil diambil langsung dari OpenAlex, Crossref, dan Semantic Scholar.</p>
                </div>
                <Link :href="route('projects.papers.index', project.id)" class="rounded-lg border border-gray-300 bg-white px-4 py-2.5 text-sm font-semibold text-gray-700 shadow-sm hover:bg-gray-50">Jurnal tersimpan</Link>
            </div>
        </template>

        <main class="mx-auto max-w-5xl px-4 py-8 sm:px-6 lg:px-8">
            <section v-if="keywordSet?.status === 'done' && (keywordSet.keywords_id?.length || keywordSet.keywords_en?.length)" class="mb-5 rounded-xl border border-indigo-100 bg-indigo-50/60 p-4 shadow-sm">
                <p class="text-sm font-semibold text-indigo-900">Kata kunci riset — klik untuk mencari</p>
                <div v-if="keywordSet.keywords_id?.length" class="mt-2 flex flex-wrap gap-2">
                    <button
                        v-for="keyword in keywordSet.keywords_id"
                        :key="'id-' + keyword"
                        type="button"
                        class="rounded-full border border-indigo-200 bg-white px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100"
                        @click="useKeyword(keyword)"
                    >
                        {{ keyword }}
                    </button>
                </div>
                <div v-if="keywordSet.keywords_en?.length" class="mt-2 flex flex-wrap gap-2">
                    <button
                        v-for="keyword in keywordSet.keywords_en"
                        :key="'en-' + keyword"
                        type="button"
                        class="rounded-full border border-indigo-200 bg-white px-3 py-1.5 text-sm font-medium text-indigo-700 hover:bg-indigo-100"
                        @click="useKeyword(keyword)"
                    >
                        {{ keyword }}
                    </button>
                </div>
            </section>

            <form class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6" @submit.prevent="submit">
                <div class="flex flex-col gap-3 sm:flex-row">
                    <input
                        v-model="form.query"
                        type="search"
                        placeholder="contoh: machine learning deteksi plagiarisme"
                        class="w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                        aria-label="Kata kunci pencarian"
                    />
                    <button
                        type="submit"
                        :disabled="submitting || isPending"
                        class="inline-flex shrink-0 items-center justify-center rounded-lg bg-indigo-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {{ submitting ? 'Mengirim…' : 'Cari jurnal' }}
                    </button>
                </div>

                <p v-if="formError" class="mt-3 text-sm font-medium text-red-600">{{ formError }}</p>
                <p v-for="(message, field) in errors" :key="field" class="mt-2 text-sm text-red-600">{{ message[0] }}</p>

                <button
                    type="button"
                    class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-indigo-700 hover:text-indigo-900"
                    @click="showFilters = !showFilters"
                >
                    {{ showFilters ? 'Sembunyikan filter' : 'Filter lanjutan' }}
                </button>

                <div v-show="showFilters" class="mt-4 grid gap-4 border-t border-gray-100 pt-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="year_from">Tahun dari</label>
                        <input id="year_from" v-model="form.year_from" type="number" min="1800" :max="new Date().getFullYear() + 1" class="mt-1 w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="year_to">Tahun sampai</label>
                        <input id="year_to" v-model="form.year_to" type="number" min="1800" :max="new Date().getFullYear() + 1" class="mt-1 w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="author">Penulis</label>
                        <input id="author" v-model="form.author" type="text" placeholder="Nama penulis" class="mt-1 w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="doi">DOI</label>
                        <input id="doi" v-model="form.doi" type="text" placeholder="10.xxxx/xxxxx" class="mt-1 w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="type">Tipe publikasi</label>
                        <input id="type" v-model="form.type" type="text" placeholder="article, journal-article…" class="mt-1 w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-gray-700" for="source">Sumber / jurnal</label>
                        <input id="source" v-model="form.source" type="text" placeholder="Nama jurnal atau penerbit" class="mt-1 w-full rounded-lg border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500" />
                    </div>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <span class="block text-sm font-medium text-gray-700">Sumber data</span>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button
                                v-for="provider in providers"
                                :key="provider.key"
                                type="button"
                                class="rounded-full border px-3 py-1.5 text-sm font-medium"
                                :class="form.sources.includes(provider.key) ? 'border-indigo-600 bg-indigo-50 text-indigo-700' : 'border-gray-300 text-gray-600 hover:bg-gray-50'"
                                @click="toggleSource(provider.key)"
                            >
                                {{ provider.label }}
                            </button>
                        </div>
                    </div>
                </div>
            </form>

            <section v-if="run" class="mt-6">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm font-medium text-gray-700">
                        {{ statusLabel[run.status] ?? run.status }}
                        <span v-if="run.status === 'completed'">— {{ run.total ?? results.length }} artikel ditemukan</span>
                    </p>
                    <div v-if="run.status === 'completed'" class="flex flex-wrap gap-2">
                        <span
                            v-for="(info, key) in providerStatus"
                            :key="key"
                            class="rounded-full px-2.5 py-1 text-xs font-medium"
                            :class="{
                                'bg-emerald-50 text-emerald-700': info.status === 'ok' && info.count > 0,
                                'bg-gray-100 text-gray-600': info.status === 'ok' && !info.count,
                                'bg-amber-50 text-amber-800': info.status === 'rate_limited',
                                'bg-red-50 text-red-700': info.status === 'error',
                                'bg-gray-100 text-gray-500': info.status === 'disabled',
                            }"
                            :title="info.message || ''"
                        >
                            {{ key }}: {{ info.status === 'rate_limited' ? 'rate limit' : info.status === 'error' ? 'error' : info.count }}
                        </span>
                    </div>
                </div>

                <div v-if="isPending" class="mt-4 rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 shadow-sm">
                    Pencarian dijalankan di latar belakang melalui queue. Hasil akan muncul otomatis di halaman ini.
                </div>

                <div v-else-if="run.status === 'failed'" class="mt-4 rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
                    Pencarian gagal: {{ run.errors?.search || 'kesalahan tidak diketahui' }}
                </div>

                <div v-if="run.status === 'completed' && Object.keys(run.errors || {}).length" class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
                    <p class="font-semibold">Sebagian sumber tidak dapat dihubungi:</p>
                    <ul class="mt-1 list-inside list-disc">
                        <li v-for="(message, key) in run.errors" :key="key"><span class="font-medium">{{ key }}</span> — {{ message }}</li>
                    </ul>
                </div>

                <ul v-if="results.length" class="mt-4 space-y-3">
                    <li v-for="paper in results" :key="paper.key + paper.provider" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <Link :href="articleUrl(paper)" class="text-base font-semibold text-gray-900 hover:text-indigo-700">{{ paper.title }}</Link>
                                <p class="mt-1 text-sm text-gray-600">
                                    <span v-if="paper.authors?.length">{{ paper.authors.slice(0, 4).join(', ') }}<span v-if="paper.authors.length > 4">, dkk.</span></span>
                                    <span v-else class="italic">Penulis tidak tercantum pada metadata sumber</span>
                                    <span v-if="paper.year"> · {{ paper.year }}</span>
                                </p>
                                <p class="mt-1 text-sm text-gray-500">
                                    <span v-if="paper.source">{{ paper.source }}</span>
                                    <span v-if="paper.source && paper.type"> · </span>
                                    <span v-if="paper.type">{{ paper.type }}</span>
                                </p>
                                <p v-if="paper.doi" class="mt-1 break-all text-xs text-gray-500">DOI: {{ paper.doi }}</p>
                            </div>
                            <div class="flex flex-col items-end gap-2">
                                <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="pdfLabels[paper.pdf_status]?.class || pdfLabels.unavailable.class">
                                    {{ pdfLabels[paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                                </span>
                                <span class="text-xs text-gray-500">{{ (paper.sources || []).join(' · ') }}</span>
                            </div>
                        </div>
                        <p v-if="paper.abstract" class="mt-3 line-clamp-3 text-sm leading-6 text-gray-700">{{ paper.abstract }}</p>
                        <p v-else class="mt-3 text-xs italic text-gray-400">Abstrak tidak tersedia pada metadata sumber.</p>
                        <div class="mt-3 flex flex-wrap items-center gap-3">
                            <Link :href="articleUrl(paper)" class="inline-flex text-sm font-medium text-indigo-700 hover:text-indigo-900">Lihat detail artikel →</Link>
                            <a
                                v-if="paper.doi || paper.pdf_url"
                                :href="route('projects.articles.download', { project: project.id, provider: paper.provider, id: paper.provider_id })"
                                class="inline-flex text-sm font-medium text-indigo-700 hover:text-indigo-900"
                            >Download PDF</a>
                            <SavePaperButton
                                :project-id="project.id"
                                :provider="paper.provider"
                                :provider-id="paper.provider_id"
                                :saved="isSaved(paper)"
                                @saved="markSaved(paper)"
                            />
                        </div>
                    </li>
                </ul>

                <div v-else-if="run.status === 'completed'" class="mt-4 rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 shadow-sm">
                    Tidak ada artikel yang cocok dengan pencarian dan filter ini.
                </div>
            </section>

            <p class="mt-8 text-xs text-gray-500">
                Metadata ditampilkan apa adanya dari API sumber; aplikasi tidak mengarang judul, penulis, atau DOI. Jurnal dapat disimpan ke workspace proyek dari tombol di setiap hasil. Kata kunci riset dapat dibuat di halaman proyek.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
