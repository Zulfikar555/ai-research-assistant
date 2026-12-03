<script setup>
const props = defineProps({
    status: { type: Object, required: true },
});

const botLink = `https://t.me/${props.status.bot_username || 'amoeba_agentbot'}`;
</script>

<template>
    <section class="rounded-sm border border-line bg-surface p-5 sm:p-6 transition-colors duration-200 hover:border-line-dark">
        <h3 class="text-sm font-semibold uppercase tracking-wide text-ink-soft">Telegram Bot</h3>

        <div class="mt-3 space-y-3">
            <p class="text-sm text-ink">
                <span
                    class="rounded-sm px-2.5 py-1 text-xs font-medium"
                    :class="status.bot?.ok ? 'bg-forest-soft text-forest' : 'bg-honey-soft text-honey'"
                >
                    {{ status.bot?.ok ? 'Bot aktif' : 'Bot tidak terjangkau' }}
                </span>
                <a
                    :href="botLink"
                    target="_blank"
                    rel="noopener"
                    class="ml-2 font-medium text-forest hover:underline"
                >
                    @{{ status.bot?.username || status.bot_username }}
                </a>
                <span v-if="status.bot?.first_name" class="text-ink-soft"> · {{ status.bot.first_name }}</span>
            </p>

            <p v-if="status.bot?.error" class="rounded bg-honey-soft px-3 py-2 text-sm text-honey">
                {{ status.bot.error }}
            </p>

            <p v-if="status.bound && status.chat" class="text-sm text-ink-soft">
                Terhubung ke chat
                <span class="font-medium text-ink">{{ status.chat.first_name || 'pemilik' }}</span>
                <span v-if="status.chat.username" class="text-ink-soft"> (@{{ status.chat.username }})</span>
                sejak {{ status.chat.bound_at }}.
            </p>
            <p v-else class="text-sm text-ink-soft">
                Belum ada chat yang terhubung. Buka bot di atas dan kirim <code class="rounded bg-paper px-1">/start</code> — chat pertama yang mengirim /start menjadi pemilik bot.
            </p>

            <p class="text-sm text-ink-soft">
                Polling Telegram terakhir:
                <span class="font-medium text-ink">{{ status.last_poll_at || 'belum pernah' }}</span>
                <span v-if="status.webhook_configured" class="text-ink-soft"> · webhook terdaftar (mode webhook)</span>
                <span v-else class="text-ink-soft"> · mode polling (VM ini tidak punya port publik untuk webhook)</span>
            </p>
            <p v-if="status.last_poll_error" class="rounded bg-honey-soft px-3 py-2 text-sm text-honey">
                Error polling terakhir: {{ status.last_poll_error }}
            </p>

            <p class="text-sm text-ink-soft">
                Perintah: <code class="rounded bg-paper px-1">/search &lt;topik&gt;</code>,
                <code class="rounded bg-paper px-1">/analyze &lt;DOI&gt;</code>,
                <code class="rounded bg-paper px-1">/status</code>,
                <code class="rounded bg-paper px-1">/help</code>.
                Hasil panjang dikirim sebagai tautan ke workspace — bot tidak pernah mengirim PDF.
            </p>
        </div>

        <p class="mt-4 text-xs text-ink-soft">
            Token bot disimpan terenkripsi di vault Muse (bukan di aplikasi ini). Bot hanya menjawab chat pemilik yang terhubung; chat lain ditolak tanpa data apa pun.
        </p>
    </section>
</template>
