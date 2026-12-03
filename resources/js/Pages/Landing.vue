<script setup>
import { Head, Link } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';
</script>

<template>
    <GuestLayout wide>
        <Head title="Riset AI" />

        <div class="mx-auto w-full max-w-6xl px-4 pb-16 pt-8 sm:px-6 lg:px-8 lg:pt-14">
            <div class="grid gap-10 lg:grid-cols-12 lg:gap-12">
                <div class="lg:col-span-7">
                    <p class="anim-fade text-xs font-semibold uppercase tracking-[0.22em] text-forest">Asisten Riset Akademik</p>
                    <h1 class="anim-rise anim-delay-1 mt-4 font-serif text-5xl font-medium leading-[1.05] text-ink sm:text-6xl">
                        AI Research Assistant
                    </h1>
                    <p class="anim-rise anim-delay-2 mt-5 max-w-xl text-lg leading-8 text-ink-soft sm:text-xl">
                        Platform asisten riset akademik untuk mencari, memvalidasi,
                        dan menganalisis jurnal ilmiah.
                    </p>
                    <div class="anim-rise anim-delay-3 mt-8 h-px w-16 bg-line-dark" />
                </div>

                <div class="lg:col-span-4 lg:col-start-9">
                    <div class="anim-rise anim-delay-2 space-y-4 lg:pt-3">
                        <div class="rounded border border-line border-t-2 border-t-forest bg-surface p-6 transition-colors duration-200 hover:border-line-dark">
                            <h3 class="font-serif text-xl font-medium text-ink">Masuk ke akun Anda</h3>
                            <p class="mt-2 text-sm text-ink-soft">
                                Sudah punya akun? Masuk untuk mengelola proyek riset Anda.
                            </p>
                            <Link
                                :href="route('login')"
                                class="mt-4 inline-block rounded-sm bg-forest px-4 py-2 text-sm font-medium text-white hover:bg-forest-deep focus:outline-none focus:ring-2 focus:ring-forest focus:ring-offset-2"
                            >
                                Masuk
                            </Link>
                        </div>

                        <div class="rounded border border-line bg-surface p-6 transition-colors duration-200 hover:border-line-dark">
                            <h3 class="font-serif text-xl font-medium text-ink">Buat akun baru</h3>
                            <p class="mt-2 text-sm text-ink-soft">
                                Belum punya akun? Daftar sekarang dan mulai riset Anda.
                            </p>
                            <Link
                                :href="route('register')"
                                class="mt-4 inline-block rounded-sm bg-forest px-4 py-2 text-sm font-medium text-white hover:bg-forest-deep focus:outline-none focus:ring-2 focus:ring-forest focus:ring-offset-2"
                            >
                                Daftar
                            </Link>
                        </div>
                    </div>
                </div>
            </div>

            <footer class="anim-fade anim-delay-3 mt-16 border-t border-line pt-6 text-sm text-ink-soft">
                AI Research Assistant &middot; Fase 1 — Autentikasi & Landing
            </footer>
        </div>
    </GuestLayout>
</template>
