<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    comparisons: { type: Object, required: true },
    savedPapers: { type: Array, default: () => [] },
});

const page = usePage();
const selected = ref([]);
const form = useForm({ saved_paper_ids: [] });

const analysable = computed(() => props.savedPapers.filter((paper) => paper.has_analysis));
const statusLabels = {
    queued: 'Antre',
    running: 'Sedang diproses…',
    done: 'Selesai',
    failed: 'Gagal',
};

function createComparison() {
    form.saved_paper_ids = [...selected.value];
    form.post(route('projects.comparisons.store', props.project.id), {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = [];
        },
    });
}

function formatDate(value) {
    return value ? new Date(value).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' }) : '';
}
</script>

<template>
    <Head :title="`Perbandingan literatur — ${project.title}`" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <Link :href="route('projects.papers.index', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Jurnal tersimpan</Link>
                    <h1 class="mt-2 text-2xl font-semibold text-gray-900">Perbandingan literatur</h1>
                    <p class="mt-1 text-sm text-gray-500">Bandingkan 2–8 paper yang sudah punya analisis AI, lalu lihat kandidat research gap-nya.</p>
                </div>
            </div>
        </template>

        <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
                <h2 class="text-sm font-semibold text-gray-900">Buat perbandingan baru</h2>
                <p class="mt-1 text-xs text-gray-500">
                    Hanya paper dengan analisis AI yang selesai yang bisa dibandingkan. Tabel perbandingan dibuat dari hasil analisis yang sudah ada.
                </p>

                <div v-if="analysable.length" class="mt-4 space-y-2">
                    <label v-for="paper in analysable" :key="paper.id" class="flex cursor-pointer items-start gap-3 rounded-lg border border-gray-200 px-3 py-2.5 hover:bg-gray-50">
                        <input v-model="selected" type="checkbox" :value="paper.id" class="mt-0.5 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-medium text-gray-900">{{ paper.title }}</span>
                            <span class="block text-xs text-gray-500">
                                {{ paper.authors?.slice(0, 3).join(', ') }}<span v-if="paper.year"> · {{ paper.year }}</span>
                            </span>
                        </span>
                    </label>
                </div>
                <p v-else class="mt-4 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-600">
                    Belum ada paper dengan analisis AI yang selesai di proyek ini. Analisis dulu paper tersimpan dari halaman detailnya.
                </p>

                <p v-if="page.props.errors?.saved_paper_ids" class="mt-2 text-sm text-red-600">{{ page.props.errors.saved_paper_ids }}</p>
                <p v-if="form.errors.saved_paper_ids" class="mt-2 text-sm text-red-600">{{ form.errors.saved_paper_ids }}</p>

                <button
                    type="button"
                    :disabled="form.processing || selected.length < 2 || selected.length > 8"
                    class="mt-4 rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-60"
                    @click="createComparison"
                >
                    {{ form.processing ? 'Membuat…' : `Bandingkan ${selected.length} paper` }}
                </button>
                <p class="mt-2 text-xs text-gray-500">Pilih 2–8 paper. {{ selected.length }} dipilih.</p>
            </section>

            <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
                <h2 class="text-sm font-semibold text-gray-900">Riwayat perbandingan</h2>
                <div v-if="comparisons.data.length" class="mt-3 divide-y divide-gray-100">
                    <div v-for="comparison in comparisons.data" :key="comparison.id" class="flex flex-wrap items-center justify-between gap-2 py-3">
                        <div class="min-w-0">
                            <Link :href="route('projects.comparisons.show', { project: project.id, comparison: comparison.id })" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">
                                Perbandingan {{ comparison.saved_paper_ids?.length || 0 }} paper
                            </Link>
                            <p class="text-xs text-gray-500">{{ formatDate(comparison.created_at) }} · {{ comparison.gap_candidates?.length || 0 }} kandidat gap</p>
                        </div>
                        <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs font-medium text-gray-700">{{ statusLabels[comparison.status] || comparison.status }}</span>
                    </div>
                </div>
                <p v-else class="mt-3 text-sm text-gray-500">Belum ada perbandingan di proyek ini.</p>

                <nav v-if="comparisons.links?.length > 3" class="mt-4 flex flex-wrap justify-center gap-1" aria-label="Pagination">
                    <Link
                        v-for="link in comparisons.links"
                        :key="link.label"
                        :href="link.url || '#'"
                        :class="['rounded-lg px-3 py-1.5 text-sm', link.active ? 'bg-indigo-600 font-semibold text-white' : 'border border-gray-300 text-gray-700 hover:bg-gray-50', !link.url ? 'pointer-events-none opacity-50' : '']"
                        v-html="link.label"
                    />
                </nav>
            </section>

            <p class="text-xs text-gray-500">
                Kandidat research gap adalah dugaan dari perbandingan sumber, bukan fakta — selalu verifikasi ke paper aslinya sebelum dipakai.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
