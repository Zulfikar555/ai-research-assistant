<script setup>
const props = defineProps({
    status: { type: Object, required: true },
});

const botLink = `https://t.me/${props.status.bot_username || 'amoeba_agentbot'}`;
</script>

<template>
    <section class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">Telegram Bot</h3>

        <div class="mt-3 space-y-3">
            <p class="text-sm text-gray-900">
                <span
                    class="rounded-full px-2.5 py-1 text-xs font-medium"
                    :class="status.bot?.ok ? 'bg-emerald-50 text-emerald-700' : 'bg-amber-50 text-amber-800'"
                >
                    {{ status.bot?.ok ? 'Bot aktif' : 'Bot tidak terjangkau' }}
                </span>
                <a
                    :href="botLink"
                    target="_blank"
                    rel="noopener"
                    class="ml-2 font-medium text-indigo-600 hover:underline"
                >
                    @{{ status.bot?.username || status.bot_username }}
                </a>
                <span v-if="status.bot?.first_name" class="text-gray-500"> · {{ status.bot.first_name }}</span>
            </p>

            <p v-if="status.bot?.error" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                {{ status.bot.error }}
            </p>

            <p v-if="status.bound && status.chat" class="text-sm text-gray-600">
                Terhubung ke chat
                <span class="font-medium text-gray-900">{{ status.chat.first_name || 'pemilik' }}</span>
                <span v-if="status.chat.username" class="text-gray-500"> (@{{ status.chat.username }})</span>
                sejak {{ status.chat.bound_at }}.
            </p>
            <p v-else class="text-sm text-gray-600">
                Belum ada chat yang terhubung. Buka bot di atas dan kirim <code class="rounded bg-gray-100 px-1">/start</code> — chat pertama yang mengirim /start menjadi pemilik bot.
            </p>

            <p class="text-sm text-gray-600">
                Polling Telegram terakhir:
                <span class="font-medium text-gray-900">{{ status.last_poll_at || 'belum pernah' }}</span>
                <span v-if="status.webhook_configured" class="text-gray-500"> · webhook terdaftar (mode webhook)</span>
                <span v-else class="text-gray-500"> · mode polling (VM ini tidak punya port publik untuk webhook)</span>
            </p>
            <p v-if="status.last_poll_error" class="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                Error polling terakhir: {{ status.last_poll_error }}
            </p>

            <p class="text-sm text-gray-600">
                Perintah: <code class="rounded bg-gray-100 px-1">/search &lt;topik&gt;</code>,
                <code class="rounded bg-gray-100 px-1">/analyze &lt;DOI&gt;</code>,
                <code class="rounded bg-gray-100 px-1">/status</code>,
                <code class="rounded bg-gray-100 px-1">/help</code>.
                Hasil panjang dikirim sebagai tautan ke workspace — bot tidak pernah mengirim PDF.
            </p>
        </div>

        <p class="mt-4 text-xs text-gray-500">
            Token bot disimpan terenkripsi di vault Muse (bukan di aplikasi ini). Bot hanya menjawab chat pemilik yang terhubung; chat lain ditolak tanpa data apa pun.
        </p>
    </section>
</template>
