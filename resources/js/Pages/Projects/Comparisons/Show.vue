<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link } from '@inertiajs/vue3';
import { computed, onUnmounted, ref } from 'vue';

const props = defineProps({
    project: { type: Object, required: true },
    comparison: { type: Object, required: true },
});

const comparison = ref({ ...props.comparison });
const error = ref('');
let timer = null;

const statusLabels = {
    queued: 'Antre — menunggu giliran di antrean AI',
    running: 'Sedang diproses…',
    done: 'Selesai',
    failed: 'Gagal',
};

const qualityLabels = {
    passed: { text: 'Lolos pemeriksaan kualitas', class: 'bg-emerald-50 text-emerald-700' },
    flagged: { text: 'Ditandai — sebagian kandidat gap dibuang', class: 'bg-amber-50 text-amber-700' },
    failed: { text: 'Pemeriksaan kualitas gagal', class: 'bg-red-50 text-red-700' },
    pending: { text: 'Menunggu pemeriksaan kualitas', class: 'bg-gray-100 text-gray-600' },
};

const table = computed(() => comparison.value.comparison_table || { papers: [], rows: [] });

function paperTitle(savedPaperId) {
    const paper = table.value.papers.find((item) => item.saved_paper_id === savedPaperId);
    return paper ? paper.title : `Paper #${savedPaperId}`;
}

async function poll() {
    try {
        const response = await window.axios.get(
            route('projects.comparisons.status', { project: props.project.id, comparison: comparison.value.id }),
            { headers: { Accept: 'application/json' } },
        );
        comparison.value = { ...comparison.value, ...response.data };
        if (['queued', 'running'].includes(response.data.status)) {
            timer = setTimeout(poll, 3000);
        } else if (response.data.status === 'done') {
            window.location.reload();
        }
    } catch (e) {
        error.value = 'Gagal memeriksa status perbandingan.';
    }
}

if (['queued', 'running'].includes(comparison.value.status)) {
    timer = setTimeout(poll, 3000);
}

onUnmounted(() => clearTimeout(timer));
</script>

<template>
    <Head :title="`Perbandingan literatur — ${project.title}`" />
    <AuthenticatedLayout>
        <template #header>
            <div>
                <Link :href="route('projects.comparisons.index', project.id)" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">← Perbandingan literatur</Link>
                <h1 class="mt-2 text-2xl font-semibold text-gray-900">Hasil perbandingan</h1>
                <p class="mt-1 text-sm text-gray-500">{{ project.title }} · {{ comparison.saved_paper_ids?.length || 0 }} paper dibandingkan</p>
            </div>
        </template>

        <main class="mx-auto max-w-5xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
            <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
                <p class="text-sm text-gray-900">
                    <span class="font-medium">{{ statusLabels[comparison.status] || comparison.status }}</span>
                    <span v-if="comparison.quality_status && qualityLabels[comparison.quality_status]" class="ml-2 rounded-full px-2.5 py-1 text-xs font-medium" :class="qualityLabels[comparison.quality_status].class">
                        {{ qualityLabels[comparison.quality_status].text }}
                    </span>
                </p>
                <p v-if="comparison.status === 'failed' && comparison.error_message" class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">
                    {{ comparison.error_message }}
                </p>
                <p v-if="error" class="mt-3 text-sm text-red-600">{{ error }}</p>

                <div v-if="comparison.status === 'done'">
                    <h2 class="mt-5 text-sm font-semibold uppercase tracking-wide text-gray-500">Ringkasan perbandingan</h2>
                    <p v-if="comparison.summary" class="mt-2 whitespace-pre-line text-sm leading-7 text-gray-800">{{ comparison.summary }}</p>
                    <p v-else class="mt-2 text-sm italic text-gray-500">Tidak ada ringkasan yang lolos pemeriksaan kualitas.</p>
                </div>
            </section>

            <section v-if="comparison.status === 'done' && table.papers.length" class="overflow-x-auto rounded-xl border border-gray-200 bg-white shadow-sm">
                <table class="w-full min-w-[640px] text-left text-sm">
                    <thead>
                        <tr class="border-b border-gray-200 bg-gray-50">
                            <th class="px-4 py-3 font-semibold text-gray-900">Aspek</th>
                            <th v-for="paper in table.papers" :key="paper.saved_paper_id" class="px-4 py-3 font-semibold text-gray-900">
                                <span class="block max-w-56 truncate" :title="paper.title">{{ paper.title }}</span>
                                <span class="block text-xs font-normal text-gray-500">
                                    {{ paper.year || '—' }}<span v-if="paper.relevance_score !== null && paper.relevance_score !== undefined"> · relevansi {{ paper.relevance_score }}/100</span>
                                </span>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in table.rows" :key="row.key" class="border-b border-gray-100 align-top last:border-0">
                            <th class="px-4 py-3 font-medium text-gray-700">{{ row.aspect }}</th>
                            <td v-for="paper in table.papers" :key="paper.saved_paper_id" class="px-4 py-3 leading-6 text-gray-800">
                                {{ row.cells[String(paper.saved_paper_id)] || '—' }}
                            </td>
                        </tr>
                    </tbody>
                </table>
                <p class="border-t border-gray-100 px-4 py-3 text-xs text-gray-500">
                    Tabel dibuat dari hasil analisis AI tiap paper — bukan dari LLM yang membandingkan bebas.
                </p>
            </section>

            <section v-if="comparison.status === 'done'" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
                <h2 class="text-sm font-semibold text-gray-900">Kandidat research gap</h2>
                <p class="mt-1 text-xs text-gray-500">
                    Ini KANDIDAT — dugaan dari perbandingan sumber, bukan fakta. Verifikasi ke paper aslinya sebelum dipakai sebagai dasar riset.
                </p>
                <ul v-if="comparison.gap_candidates?.length" class="mt-4 space-y-4">
                    <li v-for="(gap, index) in comparison.gap_candidates" :key="index" class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3">
                        <p class="text-sm font-semibold text-gray-900">
                            <span class="mr-2 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-800">KANDIDAT</span>
                            {{ gap.title }}
                        </p>
                        <p class="mt-2 text-sm leading-6 text-gray-800">{{ gap.description }}</p>
                        <p class="mt-2 text-xs text-gray-600">
                            Dasar: {{ (gap.basis_paper_ids || []).map((id) => paperTitle(id)).join('; ') || '—' }}
                        </p>
                    </li>
                </ul>
                <p v-else class="mt-4 text-sm italic text-gray-500">
                    Tidak ada kandidat gap yang jelas dari perbandingan ini — dikosongkan, bukan dikarang.
                </p>
            </section>

            <section v-if="comparison.quality_notes?.length" class="rounded-xl border border-amber-200 bg-amber-50 p-5 shadow-sm sm:p-6">
                <h2 class="text-sm font-semibold text-amber-900">Catatan pemeriksaan kualitas</h2>
                <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-amber-900">
                    <li v-for="(note, index) in comparison.quality_notes" :key="index">{{ note }}</li>
                </ul>
            </section>
        </main>
    </AuthenticatedLayout>
</template>
