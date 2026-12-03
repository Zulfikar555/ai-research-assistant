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
                    <Link :href="route('projects.papers.index', project.id)" class="text-sm font-medium text-forest hover:text-forest-deep">← Jurnal tersimpan</Link>
                    <h1 class="mt-2 font-serif text-3xl font-medium text-ink">Perbandingan literatur</h1>
                    <p class="mt-1 text-sm text-ink-soft">Bandingkan 2–8 paper yang sudah punya analisis AI, lalu lihat kandidat research gap-nya.</p>
                </div>
            </div>
        </template>

        <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <section class="rounded-sm border border-line bg-surface p-5 sm:p-6">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Buat perbandingan baru</h2>
                <p class="mt-1 text-xs text-ink-soft">
                    Hanya paper dengan analisis AI yang selesai yang bisa dibandingkan. Tabel perbandingan dibuat dari hasil analisis yang sudah ada.
                </p>

                <div v-if="analysable.length" class="mt-4 space-y-2">
                    <label v-for="paper in analysable" :key="paper.id" class="flex cursor-pointer items-start gap-3 rounded border border-line px-3 py-2.5 hover:bg-paper">
                        <input v-model="selected" type="checkbox" :value="paper.id" class="mt-0.5 rounded border-line-dark text-forest focus:ring-forest" />
                        <span class="min-w-0">
                            <span class="block truncate text-sm font-medium text-ink">{{ paper.title }}</span>
                            <span class="block text-xs text-ink-soft">
                                {{ paper.authors?.slice(0, 3).join(', ') }}<span v-if="paper.year"> · {{ paper.year }}</span>
                            </span>
                        </span>
                    </label>
                </div>
                <p v-else class="mt-4 rounded bg-paper px-3 py-2 text-sm text-ink-soft">
                    Belum ada paper dengan analisis AI yang selesai di proyek ini. Analisis dulu paper tersimpan dari halaman detailnya.
                </p>

                <p v-if="page.props.errors?.saved_paper_ids" class="mt-2 text-sm text-brick">{{ page.props.errors.saved_paper_ids }}</p>
                <p v-if="form.errors.saved_paper_ids" class="mt-2 text-sm text-brick">{{ form.errors.saved_paper_ids }}</p>

                <button
                    type="button"
                    :disabled="form.processing || selected.length < 2 || selected.length > 8"
                    class="mt-4 rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60"
                    @click="createComparison"
                >
                    {{ form.processing ? 'Membuat…' : `Bandingkan ${selected.length} paper` }}
                </button>
                <p class="mt-2 text-xs text-ink-soft">Pilih 2–8 paper. {{ selected.length }} dipilih.</p>
            </section>

            <section class="rounded-sm border border-line bg-surface p-5 sm:p-6">
                <h2 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Riwayat perbandingan</h2>
                <div v-if="comparisons.data.length" class="mt-3 divide-y divide-line">
                    <div v-for="comparison in comparisons.data" :key="comparison.id" class="flex flex-wrap items-center justify-between gap-2 py-3">
                        <div class="min-w-0">
                            <Link :href="route('projects.comparisons.show', { project: project.id, comparison: comparison.id })" class="text-sm font-medium text-forest hover:text-forest-deep">
                                Perbandingan {{ comparison.saved_paper_ids?.length || 0 }} paper
                            </Link>
                            <p class="text-xs text-ink-soft">{{ formatDate(comparison.created_at) }} · {{ comparison.gap_candidates?.length || 0 }} kandidat gap</p>
                        </div>
                        <span class="rounded-sm bg-paper px-2.5 py-1 text-xs font-medium text-ink">{{ statusLabels[comparison.status] || comparison.status }}</span>
                    </div>
                </div>
                <p v-else class="mt-3 text-sm text-ink-soft">Belum ada perbandingan di proyek ini.</p>

                <nav v-if="comparisons.links?.length > 3" class="mt-4 flex flex-wrap justify-center gap-1" aria-label="Pagination">
                    <Link
                        v-for="link in comparisons.links"
                        :key="link.label"
                        :href="link.url || '#'"
                        :class="['rounded px-3 py-1.5 text-sm', link.active ? 'bg-forest font-semibold text-white' : 'border border-line-dark text-ink hover:bg-paper', !link.url ? 'pointer-events-none opacity-50' : '']"
                        v-html="link.label"
                    />
                </nav>
            </section>

            <p class="text-xs text-ink-soft">
                Kandidat research gap adalah dugaan dari perbandingan sumber, bukan fakta — selalu verifikasi ke paper aslinya sebelum dipakai.
            </p>
        </main>
    </AuthenticatedLayout>
</template>
