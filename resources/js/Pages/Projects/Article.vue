<script setup>
import MetadataValidation from '@/Components/MetadataValidation.vue';
import SavePaperButton from '@/Components/SavePaperButton.vue';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { onMounted, ref } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    provider: { type: String, required: true },
    providerId: { type: String, required: true },
    paper: { type: Object, default: null },
    error: { type: String, default: null },
    savedPaperId: { type: Number, default: null },
});

// Validation runs through the JSON endpoint (not the page load) so the
// article page stays fast and the provider calls stay cached server-side.
const validation = ref(null);
const validationLoading = ref(false);
const validationError = ref('');

async function loadValidation() {
    if (!props.paper || validationLoading.value) return;
    validationLoading.value = true;
    try {
        const response = await window.axios.get(
            route('projects.articles.validate', { project: props.project.id }),
            { params: { provider: props.provider, id: props.providerId }, headers: { Accept: 'application/json' } },
        );
        validation.value = response.data.validation;
    } catch (e) {
        validationError.value = e.response?.data?.message || 'Validasi metadata tidak dapat dimuat.';
    } finally {
        validationLoading.value = false;
    }
}

onMounted(loadValidation);

const providerLabels = {
    openalex: 'OpenAlex',
    crossref: 'Crossref',
    semantic_scholar: 'Semantic Scholar',
};

const pdfLabels = {
    available: { text: 'PDF tersedia (akses terbuka)', class: 'bg-emerald-50 text-emerald-700' },
    limited: { text: 'Akses terbatas — tautan ke halaman penerbit', class: 'bg-amber-50 text-amber-700' },
    unavailable: { text: 'PDF tidak tersedia pada metadata', class: 'bg-gray-100 text-gray-600' },
};

function copyCitation() {
    if (!props.paper) return;
    const authors = props.paper.authors?.length ? props.paper.authors.join(', ') : '';
    const text = [authors, `(${props.paper.year ?? 'tanpa tahun'}).`, `${props.paper.title}.`, props.paper.source ?? '', props.paper.doi ? `https://doi.org/${props.paper.doi}` : (props.paper.url ?? '')]
        .filter(Boolean)
        .join(' ');
    navigator.clipboard?.writeText(text);
}
</script>

<template>
    <Head :title="paper ? paper.title : 'Detail artikel'" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('projects.search', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Kembali ke pencarian</Link>
                <h1 class="mt-2 text-2xl font-semibold text-gray-900">Detail artikel</h1>
                <p class="mt-1 text-sm text-gray-500">{{ project.title }} · sumber {{ providerLabels[provider] || provider }}</p>
            </div>
        </template>

        <main class="mx-auto max-w-3xl px-4 py-8 sm:px-6 lg:px-8">
            <div v-if="error" class="rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">
                <p class="font-semibold">Detail artikel tidak dapat ditampilkan.</p>
                <p class="mt-1">{{ error }}</p>
                <p class="mt-2 text-amber-800">Aplikasi tidak menampilkan metadata pengganti karena tidak boleh mengarang data publikasi.</p>
            </div>

            <article v-else-if="paper" class="rounded-xl border border-gray-200 bg-white p-6 shadow-sm sm:p-8">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700">{{ providerLabels[paper.provider] || paper.provider }}</span>
                    <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="pdfLabels[paper.pdf_status]?.class || pdfLabels.unavailable.class">
                        {{ pdfLabels[paper.pdf_status]?.text || pdfLabels.unavailable.text }}
                    </span>
                    <span v-if="paper.open_access" class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-medium text-emerald-700">Akses terbuka (open access)</span>
                </div>

                <h2 class="mt-4 text-xl font-semibold leading-8 text-gray-900">{{ paper.title }}</h2>

                <dl class="mt-6 grid gap-4 border-t border-gray-100 pt-5 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="font-medium text-gray-500">Penulis</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.authors?.length ? paper.authors.join(', ') : 'Tidak tercantum pada metadata sumber' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Tahun</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.year ?? 'Tidak tersedia' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Penerbit / jurnal</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.source || paper.publisher || 'Tidak tersedia' }}</dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-500">Tipe publikasi</dt>
                        <dd class="mt-1 text-gray-900">{{ paper.type || 'Tidak tersedia' }}</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="font-medium text-gray-500">DOI</dt>
                        <dd class="mt-1 break-all text-gray-900">
                            <a v-if="paper.doi" :href="`https://doi.org/${paper.doi}`" target="_blank" rel="noopener noreferrer" class="text-indigo-700 hover:text-indigo-900">{{ paper.doi }}</a>
                            <span v-else>Tidak tersedia</span>
                        </dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="font-medium text-gray-500">Tautan sumber asli</dt>
                        <dd class="mt-1 break-all">
                            <a v-if="paper.url" :href="paper.url" target="_blank" rel="noopener noreferrer" class="text-indigo-700 hover:text-indigo-900">{{ paper.url }}</a>
                            <span v-else class="text-gray-900">Tidak tersedia</span>
                        </dd>
                    </div>
                </dl>

                <h3 class="mt-8 text-sm font-semibold uppercase tracking-wide text-gray-500">Abstrak</h3>
                <p v-if="paper.abstract" class="mt-2 whitespace-pre-line text-sm leading-7 text-gray-800">{{ paper.abstract }}</p>
                <p v-else class="mt-2 text-sm italic text-gray-500">Abstrak tidak disediakan oleh sumber ini. Aplikasi tidak menulis abstrak sendiri.</p>

                <div class="mt-8 flex flex-wrap gap-3 border-t border-gray-100 pt-5">
                    <a
                        v-if="paper.pdf_url"
                        :href="paper.pdf_url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700"
                    >
                        Buka PDF
                    </a>
                    <a
                        v-if="paper.doi || paper.pdf_url"
                        :href="route('projects.articles.download', { project: project.id, provider: provider, id: providerId })"
                        class="rounded-lg border border-indigo-600 bg-white px-4 py-2.5 text-sm font-semibold text-indigo-700 shadow-sm hover:bg-indigo-50"
                    >
                        Download PDF
                    </a>
                    <span v-if="!paper.doi && !paper.pdf_url" class="rounded-lg bg-gray-100 px-4 py-2.5 text-sm font-medium text-gray-600">PDF tidak tersedia</span>
                    <button type="button" class="rounded-lg border border-gray-300 px-4 py-2.5 text-sm font-semibold text-gray-700 hover:bg-gray-50" @click="copyCitation">
                        Salin sitasi
                    </button>
                    <SavePaperButton
                        :project-id="project.id"
                        :provider="paper.provider"
                        :provider-id="paper.provider_id"
                        :saved="savedPaperId !== null"
                    />
                </div>

                <p class="mt-6 text-xs text-gray-500">
                    Metadata diambil langsung dari {{ providerLabels[paper.provider] || paper.provider }} saat halaman ini dibuka. "Download PDF" mengunduh PDF open access dari sumber legal (atau Unpaywall bila tersedia) dan tidak menyimpan salinan di server; bila tidak ada PDF legal, unduhan ditolak dengan alasan yang jelas.
                </p>
            </article>

            <div v-else class="rounded-xl border border-gray-200 bg-white p-6 text-sm text-gray-600 shadow-sm">Memuat detail artikel…</div>

            <div v-if="paper" class="mt-6">
                <p v-if="validationLoading" class="rounded-xl border border-gray-200 bg-white p-5 text-sm text-gray-600 shadow-sm">Memvalidasi metadata terhadap catatan resmi…</p>
                <p v-else-if="validationError" class="rounded-xl border border-amber-200 bg-amber-50 p-5 text-sm text-amber-900">{{ validationError }}</p>
                <MetadataValidation v-else-if="validation" :validation="validation" />
            </div>
        </main>
    </AuthenticatedLayout>
</template>
