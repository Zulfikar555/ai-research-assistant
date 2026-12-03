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

    <main class="min-h-screen bg-slate-950 text-slate-100 flex items-center justify-center p-6">
        <section class="w-full max-w-2xl">
            <p class="text-xs uppercase tracking-[0.2em] text-emerald-400">Fase 0 — Fondasi</p>
            <h1 class="mt-3 text-3xl font-semibold">Riset AI</h1>
            <p class="mt-2 text-slate-400">
                Scaffold Laravel 12 + Vue 3 (Inertia) berjalan. Belum ada modul fungsional —
                fase 1 menambahkan autentikasi.
            </p>

            <dl class="mt-8 grid grid-cols-2 gap-4 text-sm">
                <div class="rounded-lg border border-slate-800 bg-slate-900/60 p-4">
                    <dt class="text-slate-400">Laravel</dt>
                    <dd class="mt-1 font-mono text-emerald-300">{{ laravel }}</dd>
                </div>
                <div class="rounded-lg border border-slate-800 bg-slate-900/60 p-4">
                    <dt class="text-slate-400">PHP</dt>
                    <dd class="mt-1 font-mono text-emerald-300">{{ php }}</dd>
                </div>
                <div class="rounded-lg border border-slate-800 bg-slate-900/60 p-4">
                    <dt class="text-slate-400">Queue</dt>
                    <dd class="mt-1 font-mono text-emerald-300">{{ queue }}</dd>
                </div>
                <div class="rounded-lg border border-slate-800 bg-slate-900/60 p-4">
                    <dt class="text-slate-400">Redis</dt>
                    <dd class="mt-1 font-mono text-emerald-300">{{ redis }}</dd>
                </div>
            </dl>
        </section>
    </main>
</template>