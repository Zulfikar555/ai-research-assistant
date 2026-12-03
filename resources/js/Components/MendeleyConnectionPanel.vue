<script setup>
import { ref } from 'vue';

const props = defineProps({
    connection: { type: Object, required: true },
});

const summary = ref({ ...props.connection });
const working = ref(false);
const error = ref('');
const notice = ref('');

const statusLabels = {
    connected: 'Terhubung',
    disconnected: 'Diputus (lokal)',
    unavailable: 'Tidak tersedia',
    not_configured: 'Tidak dikonfigurasi',
};

const statusClasses = {
    connected: 'bg-forest-soft text-forest',
    disconnected: 'bg-paper text-ink-soft',
    unavailable: 'bg-honey-soft text-honey',
    not_configured: 'bg-paper text-ink-soft',
};

async function call(method, url) {
    working.value = true;
    error.value = '';
    notice.value = '';
    try {
        const response = await window.axios[method](url, {}, { headers: { Accept: 'application/json' } });
        if (response.data.status) {
            summary.value = { ...summary.value, ...response.data };
        }
        if (response.data.message) {
            notice.value = response.data.message;
        }
    } catch (e) {
        error.value = e.response?.data?.message || 'Gagal menghubungi Mendeley.';
    } finally {
        working.value = false;
    }
}

function refresh() {
    return call('get', route('mendeley.status'));
}

function reconnect() {
    return call('post', route('mendeley.reconnect'));
}

async function toggleAutoSync(event) {
    const enabled = event.target.checked;
    working.value = true;
    error.value = '';
    notice.value = '';
    try {
        const response = await window.axios.post(route('mendeley.auto-sync'), { enabled }, { headers: { Accept: 'application/json' } });
        summary.value.auto_sync = response.data.auto_sync;
        notice.value = response.data.message || '';
    } catch (e) {
        error.value = e.response?.data?.message || 'Gagal mengubah sinkronisasi otomatis.';
        event.target.checked = !enabled;
    } finally {
        working.value = false;
    }
}

function disconnect() {
    const message = summary.source === 'oauth'
        ? 'Putuskan Mendeley? Token akses kamu akan dihapus dari aplikasi dan sinkronisasi berhenti. Kamu bisa menghubungkan lagi kapan saja.'
        : 'Putuskan Mendeley secara lokal? Sinkronisasi berhenti, tapi kredensial di vault TIDAK dicabut — kamu bisa menghubungkan lagi kapan saja.';
    if (!window.confirm(message)) return;
    return call('post', route('mendeley.disconnect'));
}
</script>

<template>
    <section class="rounded-sm border border-line bg-surface p-5 sm:p-6 transition-colors duration-200 hover:border-line-dark">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Mendeley</h3>

        <div class="mt-3 space-y-3">
            <p class="text-sm text-ink">
                <span class="rounded-sm px-2.5 py-1 text-xs font-medium" :class="statusClasses[summary.status] || statusClasses.unavailable">
                    {{ statusLabels[summary.status] || summary.status }}
                </span>
                <span v-if="summary.profile_name" class="ml-2 font-medium">{{ summary.profile_name }}</span>
                <span v-if="summary.profile_email" class="text-ink-soft"> · {{ summary.profile_email }}</span>
            </p>

            <p v-if="summary.status === 'connected'" class="text-sm text-ink-soft">
                {{ Number(summary.library_count || 0).toLocaleString('id-ID') }} dokumen di library Mendeley.
                <span v-if="summary.last_sync_at" class="text-ink-soft"> · sinkron terakhir {{ summary.last_sync_at }}</span>
            </p>

            <p v-if="summary.status === 'unavailable' && summary.last_error" class="rounded bg-honey-soft px-3 py-2 text-sm text-honey">
                {{ summary.last_error }}
            </p>

            <p v-if="summary.status === 'disconnected'" class="text-sm text-ink-soft">
                <span v-if="summary.source === 'oauth'">Mendeley diputus — token akses sudah dihapus dari aplikasi. Hubungkan lagi dengan akun Mendeley kamu.</span>
                <span v-else>Mendeley diputus secara lokal — sinkronisasi berhenti. Kredensial di vault tidak dicabut, jadi kamu bisa menghubungkan lagi tanpa mendaftar ulang.</span>
            </p>

            <p v-if="summary.status === 'not_configured'" class="rounded bg-paper px-3 py-2 text-sm text-ink">
                Mendeley tidak dikonfigurasi di deployment ini — sinkronisasi Mendeley hanya berjalan di lingkungan lokal. Gunakan ekspor RIS/BibTeX dari halaman jurnal tersimpan.
            </p>

            <label v-if="summary.status === 'connected'" class="flex cursor-pointer items-start gap-2 text-sm text-ink">
                <input
                    type="checkbox"
                    :checked="summary.auto_sync !== false"
                    :disabled="working"
                    class="mt-0.5 h-4 w-4 rounded border-line-dark text-forest focus:ring-forest disabled:opacity-60"
                    @change="toggleAutoSync"
                />
                <span>
                    <span class="font-medium">Sinkronisasi otomatis ke Mendeley</span>
                    <span class="block text-xs text-ink-soft">Paper yang kamu simpan langsung dikirim ke library Mendeley kamu tanpa klik tombol.</span>
                </span>
            </label>

            <div class="flex flex-wrap gap-2">
                <a
                    v-if="summary.oauth_configured && summary.status !== 'connected'"
                    :href="route('mendeley.connect')"
                    class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep"
                >
                    Hubungkan Mendeley
                </a>
                <button
                    v-if="!summary.oauth_configured && summary.status === 'disconnected'"
                    type="button"
                    :disabled="working"
                    class="rounded bg-forest px-4 py-2 text-sm font-semibold text-white hover:bg-forest-deep disabled:opacity-60"
                    @click="reconnect"
                >
                    {{ working ? 'Memeriksa…' : 'Hubungkan Mendeley' }}
                </button>
                <button
                    v-if="summary.status === 'connected'"
                    type="button"
                    :disabled="working"
                    class="rounded border border-line-dark bg-surface px-4 py-2 text-sm font-semibold text-ink hover:bg-paper disabled:opacity-60"
                    @click="refresh"
                >
                    {{ working ? 'Memeriksa…' : 'Periksa koneksi' }}
                </button>
                <button
                    v-if="summary.status === 'connected'"
                    type="button"
                    :disabled="working"
                    class="rounded border border-brick/40 bg-surface px-4 py-2 text-sm font-semibold text-brick hover:bg-brick-soft disabled:opacity-60"
                    @click="disconnect"
                >
                    Putuskan Mendeley
                </button>
            </div>

            <p v-if="notice" class="rounded bg-forest-soft px-3 py-2 text-sm text-forest">{{ notice }}</p>
            <p v-if="error" class="text-sm text-brick">{{ error }}</p>
        </div>

        <p class="mt-4 text-xs text-ink-soft">
            <span v-if="summary.source === 'oauth'">Kamu terhubung dengan akun Mendeley kamu sendiri; token disimpan terenkripsi di aplikasi ini dan bisa dicabut kapan saja lewat tombol Putuskan.</span>
            <span v-else>Kredensial Mendeley disimpan terenkripsi di vault Muse (bukan di aplikasi ini). Kalau Mendeley tidak tersedia, tetap bisa ekspor RIS/BibTeX dari halaman jurnal tersimpan.</span>
        </p>
    </section>
</template>
