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
    available: { text: 'PDF tersedia', class: 'bg-forest-soft text-forest' },
    limited: { text: 'Akses terbatas', class: 'bg-honey-soft text-honey' },
    unavailable: { text: 'PDF tidak tersedia', class: 'bg-paper text-ink-soft' },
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
                    <Link :href="route('projects.show', project.id)" class="text-sm font-medium text-forest hover:text-forest-deep">← {{ project.title }}</Link>
                    <h1 class="mt-2 font-serif text-3xl font-medium text-ink">Pencarian jurnal</h1>
                    <p class="mt-1 text-sm text-ink-soft">Topik, judul, atau kata kunci. Hasil diambil langsung dari OpenAlex, Crossref, dan Semantic Scholar.</p>
                </div>
                <Link :href="route('projects.papers.index', project.id)" class="rounded border border-line-dark bg-surface px-4 py-2.5 text-sm font-semibold text-ink hover:bg-paper">Jurnal tersimpan</Link>
            </div>
        </template>

        <main class="mx-auto max-w-5xl px-4 py-8 sm:px-6 lg:px-8">
            <section v-if="keywordSet?.status === 'done' && (keywordSet.keywords_id?.length || keywordSet.keywords_en?.length)" class="mb-5 rounded-sm border border-forest/20 bg-forest-soft/60 p-4">
                <p class="text-sm font-semibold text-forest">Kata kunci riset — klik untuk mencari</p>
                <div v-if="keywordSet.keywords_id?.length" class="mt-2 flex flex-wrap gap-2">
                    <button
                        v-for="keyword in keywordSet.keywords_id"
                        :key="'id-' + keyword"
                        type="button"
                        class="rounded-sm border border-forest/30 bg-surface px-3 py-1.5 text-sm font-medium text-forest hover:bg-forest/10"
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
                        class="rounded-sm border border-forest/30 bg-surface px-3 py-1.5 text-sm font-medium text-forest hover:bg-forest/10"
                        @click="useKeyword(keyword)"
                    >
                        {{ keyword }}
                    </button>
                </div>
            </section>

            <form class="rounded-sm border border-line bg-surface p-5 sm:p-6" @submit.prevent="submit">
                <div class="flex flex-col gap-3 sm:flex-row">
                    <input
                        v-model="form.query"
                        type="search"
                        placeholder="contoh: machine learning deteksi plagiarisme"
                        class="w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest"
                        aria-label="Kata kunci pencarian"
                    />
                    <button
                        type="submit"
                        :disabled="submitting || isPending"
                        class="inline-flex shrink-0 items-center justify-center rounded bg-forest px-5 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep disabled:cursor-not-allowed disabled:opacity-60"
                    >
                        {{ submitting ? 'Mengirim…' : 'Cari jurnal' }}
                    </button>
                </div>

                <p v-if="formError" class="mt-3 text-sm font-medium text-brick">{{ formError }}</p>
                <p v-for="(message, field) in errors" :key="field" class="mt-2 text-sm text-brick">{{ message[0] }}</p>

                <button
                    type="button"
                    class="mt-4 inline-flex items-center gap-1 text-sm font-medium text-forest hover:text-forest-deep"
                    @click="showFilters = !showFilters"
                >
                    {{ showFilters ? 'Sembunyikan filter' : 'Filter lanjutan' }}
                </button>

                <div v-show="showFilters" class="mt-4 grid gap-4 border-t border-line pt-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <label class="block text-sm font-medium text-ink" for="year_from">Tahun dari</label>
                        <input id="year_from" v-model="form.year_from" type="number" min="1800" :max="new Date().getFullYear() + 1" class="mt-1 w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink" for="year_to">Tahun sampai</label>
                        <input id="year_to" v-model="form.year_to" type="number" min="1800" :max="new Date().getFullYear() + 1" class="mt-1 w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink" for="author">Penulis</label>
                        <input id="author" v-model="form.author" type="text" placeholder="Nama penulis" class="mt-1 w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink" for="doi">DOI</label>
                        <input id="doi" v-model="form.doi" type="text" placeholder="10.xxxx/xxxxx" class="mt-1 w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink" for="type">Tipe publikasi</label>
                        <input id="type" v-model="form.type" type="text" placeholder="article, journal-article…" class="mt-1 w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest" />
                    </div>
                    <div>
                        <label class="block text-sm font-medium text-ink" for="source">Sumber / jurnal</label>
                        <input id="source" v-model="form.source" type="text" placeholder="Nama jurnal atau penerbit" class="mt-1 w-full rounded border-line-dark text-sm focus:border-forest focus:ring-forest" />
                    </div>
                    <div class="sm:col-span-2 lg:col-span-3">
                        <span class="block text-sm font-medium text-ink">Sumber data</span>
                        <div class="mt-2 flex flex-wrap gap-2">
                            <button
                                v-for="provider in providers"
                                :key="provider.key"
                                type="button"
                                class="rounded-sm border px-3 py-1.5 text-sm font-medium"
                                :class="form.sources.includes(provider.key) ? 'border-forest bg-forest-soft text-forest' : 'border-line-dark text-ink-soft hover:bg-paper'"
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
                    <p class="text-sm font-medium text-ink">
                        {{ statusLabel[run.status] ?? run.status }}
                        <span v-if="run.status === 'completed'">— {{ run.total ?? results.length }} artikel ditemukan</span>
                    </p>
                    <div v-if="run.status === 'completed'" class="flex flex-wrap gap-2">
                        <span
                            v-for="(info, key) in providerStatus"
                            :key="key"
                            class="rounded-sm px-2.5 py-1 text-xs font-medium"
                            :class="{
                                'bg-forest-soft text-forest': info.status === 'ok' && info.count > 0,
                                'bg-paper text-ink-soft': info.status === 'ok' && !info.count,
                                'bg-honey-soft text-honey': info.status === 'rate_limited',
                                'bg-brick-soft text-brick': info.status === 'error',
                                'bg-paper text-ink-soft': info.status === 'disabled',
                            }"
                            :title="info.message || ''"
                        >
                            {{ key }}: {{ info.status === 'rate_limited' ? 'rate limit' : info.status === 'error' ? 'error' : info.count }}
                        </span>
                    </div>
                </div>

                <div v-if="isPending" class="mt-4 rounded-sm border border-line bg-surface p-6 text-sm text-ink-soft">
                    Pencarian dijalankan di latar belakang melalui queue. Hasil akan muncul otomatis di halaman ini.
                </div>

                <div v-else-if="run.status === 'failed'" class="mt-4 rounded-sm border border-brick/25 bg-brick-soft p-4 text-sm text-brick">
                    Pencarian gagal: {{ run.errors?.search || 'kesalahan tidak diketahui' }}
                </div>

                <div v-if="run.status === 'completed' && Object.keys(run.errors || {}).length" class="mt-4 rounded-sm border border-honey/25 bg-honey-soft p-4 text-sm text-honey">
                    <p class="font-semibold">Sebagian sumber tidak dapat dihubungi:</p>
                    <ul class="mt-1 list-inside list-disc">
                        <li v-for="(message, key) in run.errors" :key="key"><span class="font-medium">{{ key }}</span> — {{ message }}</li>
                    </ul>
                </div>

                <ul v-if="results.length" class="mt-4 space-y-3">
                    <li v-for="(paper, index) in results" :key="paper.key + paper.provider" class="anim-fade rounded-sm border border-line bg-surface p-5 transition-colors duration-200 hover:border-line-dark" :style="{ animationDelay: Math.min(index, 5) * 60 + 'ms' }">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div class="min-w-0 flex-1">
                                <Link :href="articleUrl(paper)" class="link-underline font-serif text-lg font-medium text-ink hover:text-forest">{{ paper.title }}</Link>
                                <p class="mt-1 text-sm text-ink-soft">
                                    <span v-if="paper.authors?.length">{{ paper.authors.slice(0, 4).join(', ') }}<span v-if="paper.authors.length > 4">, dkk.</span></span>
                                    <span v-else class="italic">Penulis tidak tercantum pada metadata sumber</span>
                                    <span v-if="paper.year"> · {{ paper.year }}</span>
                                </p>
                                <p class="mt-1 text-sm text-ink-soft">
                                    <span v-if="paper.source">{{ paper.source }}</span>
                                    <span v-if="paper.source && paper.type"> · </span>
                                    <span v-if="paper.type">{{ paper.type }}</span>
                                </p>
                                <p v-if="paper.doi" class="mt-1 break-all text-xs text-ink-soft">DOI: {{ paper.doi }}</p>
                            </div>
                            <div class="flex flex-col items-end gap-2">
                                <span class="rounded-sm px-2.5 py-1 text-xs font-medium" :class="pdfLabels[paper.pdf_status]?.class || pdfLabels.unavailable.class">
                                    {{ pdfLabels[paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                                </span>
                                <span class="text-xs text-ink-soft">{{ (paper.sources || []).join(' · ') }}</span>
                            </div>
                        </div>
                        <p v-if="paper.abstract" class="mt-3 line-clamp-3 text-sm leading-6 text-ink">{{ paper.abstract }}</p>
                        <p v-else class="mt-3 text-xs italic text-ink-faint">Abstrak tidak tersedia pada metadata sumber.</p>
                        <div class="mt-3 flex flex-wrap items-center gap-3">
                            <Link :href="articleUrl(paper)" class="inline-flex text-sm font-medium text-forest hover:text-forest-deep">Lihat detail artikel →</Link>
                            <a
                                v-if="paper.doi || paper.pdf_url"
                                :href="route('projects.articles.download', { project: project.id, provider: paper.provider, id: paper.provider_id })"
                                class="inline-flex text-sm font-medium text-forest hover:text-forest-deep"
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

                <div v-else-if="run.status === 'completed'" class="mt-4 rounded-sm border border-line bg-surface p-6 text-sm text-ink-soft">
                    Tidak ada artikel yang cocok dengan pencarian dan filter ini.
                </div>
            </section>

            <p class="mt-8 text-xs text-ink-soft">
                Metadata ditampilkan apa adanya dari API sumber; aplikasi tidak mengarang judul, penulis, atau DOI. Jurnal dapat disimpan ke workspace proyek dari tombol di setiap hasil. Kata kunci riset dapat dibuat di halaman proyek.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
