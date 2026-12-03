<script setup>
import { Link } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    projectId: { type: Number, required: true },
    provider: { type: String, required: true },
    providerId: { type: String, required: true },
    saved: { type: Boolean, default: false },
});

const emit = defineEmits(['saved']);

const isSaved = ref(props.saved);
const saving = ref(false);
const error = ref('');

async function save() {
    if (isSaved.value || saving.value) return;

    saving.value = true;
    error.value = '';
    try {
        await window.axios.post(
            route('projects.papers.store', props.projectId),
            { provider: props.provider, provider_id: props.providerId },
            { headers: { Accept: 'application/json' } },
        );
        isSaved.value = true;
        emit('saved');
    } catch (e) {
        if (e.response?.status === 429) {
            error.value = 'Rate limit: penyedia sedang membatasi permintaan. Coba lagi nanti.';
        } else if (e.response?.status === 404) {
            error.value = 'Artikel tidak ditemukan pada sumber aslinya, jadi tidak disimpan.';
        } else {
            error.value = e.response?.data?.message || 'Gagal menyimpan artikel.';
        }
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <span class="inline-flex flex-col items-start gap-1">
        <button
            v-if="!isSaved"
            type="button"
            :disabled="saving"
            class="rounded-sm border border-forest px-3 py-1.5 text-sm font-semibold text-forest hover:bg-forest-soft disabled:cursor-not-allowed disabled:opacity-60"
            @click="save"
        >
            {{ saving ? 'Menyimpan…' : 'Simpan ke workspace' }}
        </button>
        <Link
            v-else
            :href="route('projects.papers.index', projectId)"
            class="rounded-sm bg-forest-soft px-3 py-1.5 text-sm font-semibold text-forest hover:bg-forest/10"
        >
            Tersimpan di workspace
        </Link>
        <span v-if="error" class="max-w-56 text-xs text-brick">{{ error }}</span>
    </span>
</template>
