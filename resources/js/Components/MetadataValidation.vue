<script setup>
import { computed } from 'vue';

const props = defineProps({
    validation: { type: Object, required: true },
});

const statusMeta = {
    verified: { text: 'Metadata terverifikasi', class: 'bg-emerald-50 text-emerald-700' },
    partial: { text: 'Terverifikasi sebagian', class: 'bg-amber-50 text-amber-700' },
    unverified: { text: 'Belum terverifikasi', class: 'bg-gray-100 text-gray-600' },
};

const fieldLabels = {
    doi: 'DOI',
    title: 'Judul',
    authors: 'Penulis',
    year: 'Tahun',
    publisher: 'Penerbit',
};

const fieldStatusMeta = {
    match: { text: 'Cocok', class: 'bg-emerald-50 text-emerald-700' },
    mismatch: { text: 'Tidak cocok', class: 'bg-red-50 text-red-700' },
    unverifiable: { text: 'Tidak dapat dicek', class: 'bg-gray-100 text-gray-600' },
};

const status = computed(() => props.validation?.status ?? 'unverified');
const isRateLimited = computed(() => props.validation?.rate_limited === true);
const fields = computed(() => props.validation?.fields ?? {});

function displayValue(value) {
    if (value === null || value === undefined || value === '') return '—';
    if (Array.isArray(value)) return value.length ? value.join(', ') : '—';
    return String(value);
}
</script>

<template>
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Validasi metadata</h3>
            <span class="rounded-full px-2.5 py-1 text-xs font-medium" :class="isRateLimited ? 'bg-amber-50 text-amber-800' : (statusMeta[status]?.class || statusMeta.unverified.class)">
                {{ isRateLimited ? 'Validasi tertunda — rate limit' : (statusMeta[status]?.text || statusMeta.unverified.text) }}
            </span>
        </div>

        <p v-if="isRateLimited" class="mt-3 text-sm text-amber-900">
            Penyedia akademik sedang membatasi permintaan (rate limit). Validasi tidak dapat diselesaikan saat ini; coba lagi beberapa saat lagi. Tidak ada metadata yang ditebak.
        </p>
        <p v-else-if="validation.error" class="mt-3 text-sm text-amber-900">{{ validation.error }}</p>

        <dl v-if="Object.keys(fields).length" class="mt-4 divide-y divide-gray-100 border-t border-gray-100">
            <div v-for="(field, key) in fields" :key="key" class="grid gap-1 py-3 text-sm sm:grid-cols-[140px_1fr_auto] sm:items-start">
                <dt class="font-medium text-gray-500">{{ fieldLabels[key] || key }}</dt>
                <dd class="text-gray-900">
                    <span class="block break-words">{{ displayValue(field.claimed) }}</span>
                    <span v-if="field.authoritative !== null && field.authoritative !== undefined && String(field.authoritative) !== String(field.claimed)" class="mt-1 block break-words text-xs text-gray-500">
                        Catatan resmi: {{ displayValue(field.authoritative) }}
                    </span>
                </dd>
                <dd>
                    <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="fieldStatusMeta[field.status]?.class || fieldStatusMeta.unverifiable.class">
                        {{ fieldStatusMeta[field.status]?.text || fieldStatusMeta.unverifiable.text }}
                    </span>
                </dd>
            </div>
        </dl>

        <p class="mt-4 text-xs text-gray-500">
            Diverifikasi terhadap {{ validation.source === 'openalex' ? 'OpenAlex' : validation.source === 'crossref' ? 'Crossref' : 'catatan resmi' }}
            <span v-if="validation.checked_at">· {{ new Date(validation.checked_at).toLocaleString('id-ID') }}</span>
            <span v-if="validation.cached">· hasil dari cache</span>.
            Status "Terverifikasi" berarti DOI dan judul cocok dengan catatan resmi dan tidak ada field yang bertentangan.
        </p>
    </section>
</template>
