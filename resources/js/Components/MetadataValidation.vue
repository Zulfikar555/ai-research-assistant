<script setup>
import { computed } from 'vue';

const props = defineProps({
    validation: { type: Object, required: true },
});

const statusMeta = {
    verified: { text: 'Metadata terverifikasi', class: 'bg-forest-soft text-forest' },
    partial: { text: 'Terverifikasi sebagian', class: 'bg-honey-soft text-honey' },
    unverified: { text: 'Belum terverifikasi', class: 'bg-paper text-ink-soft' },
};

const fieldLabels = {
    doi: 'DOI',
    title: 'Judul',
    authors: 'Penulis',
    year: 'Tahun',
    publisher: 'Penerbit',
};

const fieldStatusMeta = {
    match: { text: 'Cocok', class: 'bg-forest-soft text-forest' },
    mismatch: { text: 'Tidak cocok', class: 'bg-brick-soft text-brick' },
    unverifiable: { text: 'Tidak dapat dicek', class: 'bg-paper text-ink-soft' },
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
    <section class="rounded-sm border border-line bg-surface p-5 sm:p-6 transition-colors duration-200 hover:border-line-dark">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Validasi metadata</h3>
            <span class="rounded-sm px-2.5 py-1 text-xs font-medium" :class="isRateLimited ? 'bg-honey-soft text-honey' : (statusMeta[status]?.class || statusMeta.unverified.class)">
                {{ isRateLimited ? 'Validasi tertunda — rate limit' : (statusMeta[status]?.text || statusMeta.unverified.text) }}
            </span>
        </div>

        <p v-if="isRateLimited" class="mt-3 text-sm text-honey">
            Penyedia akademik sedang membatasi permintaan (rate limit). Validasi tidak dapat diselesaikan saat ini; coba lagi beberapa saat lagi. Tidak ada metadata yang ditebak.
        </p>
        <p v-else-if="validation.error" class="mt-3 text-sm text-honey">{{ validation.error }}</p>

        <dl v-if="Object.keys(fields).length" class="mt-4 divide-y divide-line border-t border-line">
            <div v-for="(field, key) in fields" :key="key" class="grid gap-1 py-3 text-sm sm:grid-cols-[140px_1fr_auto] sm:items-start">
                <dt class="font-medium text-ink-soft">{{ fieldLabels[key] || key }}</dt>
                <dd class="text-ink">
                    <span class="block break-words">{{ displayValue(field.claimed) }}</span>
                    <span v-if="field.authoritative !== null && field.authoritative !== undefined && String(field.authoritative) !== String(field.claimed)" class="mt-1 block break-words text-xs text-ink-soft">
                        Catatan resmi: {{ displayValue(field.authoritative) }}
                    </span>
                </dd>
                <dd>
                    <span class="rounded-sm px-2 py-0.5 text-xs font-medium" :class="fieldStatusMeta[field.status]?.class || fieldStatusMeta.unverifiable.class">
                        {{ fieldStatusMeta[field.status]?.text || fieldStatusMeta.unverifiable.text }}
                    </span>
                </dd>
            </div>
        </dl>

        <p class="mt-4 text-xs text-ink-soft">
            Diverifikasi terhadap {{ validation.source === 'openalex' ? 'OpenAlex' : validation.source === 'crossref' ? 'Crossref' : 'catatan resmi' }}
            <span v-if="validation.checked_at">· {{ new Date(validation.checked_at).toLocaleString('id-ID') }}</span>
            <span v-if="validation.cached">· hasil dari cache</span>.
            Status "Terverifikasi" berarti DOI dan judul cocok dengan catatan resmi dan tidak ada field yang bertentangan.
        </p>
    </section>
</template>
