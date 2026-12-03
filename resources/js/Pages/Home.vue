<script setup>
import { Head } from '@inertiajs/vue3';

defineProps({
    laravel: { type: String, default: '' },
    php: { type: String, default: '' },
    queue: { type: String, default: '' },
    redis: { type: String, default: '' },
});
</script>

<template>
    <Head title="Fase 0" />

    <main class="min-h-screen bg-paper text-ink flex items-center justify-center p-6">
        <section class="w-full max-w-2xl">
            <p class="anim-fade text-xs uppercase tracking-[0.2em] text-forest">Fase 0 — Fondasi</p>
            <h1 class="anim-rise anim-delay-1 mt-3 font-serif text-5xl font-medium">Riset AI</h1>
            <p class="anim-rise anim-delay-2 mt-2 text-ink-soft">
                Scaffold Laravel 12 + Vue 3 (Inertia) berjalan. Belum ada modul fungsional —
                fase 1 menambahkan autentikasi.
            </p>

            <dl class="anim-rise anim-delay-3 mt-8 grid grid-cols-2 gap-4 border-t border-line pt-8 text-sm sm:grid-cols-4">
                <div class="rounded border border-line bg-surface p-4 transition-colors duration-200 hover:border-line-dark">
                    <dt class="text-ink-soft">Laravel</dt>
                    <dd class="mt-1 font-mono text-forest">{{ laravel }}</dd>
                </div>
                <div class="rounded border border-line bg-surface p-4 transition-colors duration-200 hover:border-line-dark">
                    <dt class="text-ink-soft">PHP</dt>
                    <dd class="mt-1 font-mono text-forest">{{ php }}</dd>
                </div>
                <div class="rounded border border-line bg-surface p-4 transition-colors duration-200 hover:border-line-dark">
                    <dt class="text-ink-soft">Queue</dt>
                    <dd class="mt-1 font-mono text-forest">{{ queue }}</dd>
                </div>
                <div class="rounded border border-line bg-surface p-4 transition-colors duration-200 hover:border-line-dark">
                    <dt class="text-ink-soft">Redis</dt>
                    <dd class="mt-1 font-mono text-forest">{{ redis }}</dd>
                </div>
            </dl>
        </section>
    </main>
</template>