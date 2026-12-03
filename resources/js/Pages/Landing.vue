<script setup>
import { Head, Link } from '@inertiajs/vue3';
import GuestLayout from '@/Layouts/GuestLayout.vue';
</script>

<template>
    <GuestLayout>
        <Head title="Riset AI" />

        <div class="mt-10">
            <h1 class="text-3xl font-bold text-gray-900 sm:text-4xl">
                AI Research Assistant
            </h1>
            <p class="mt-4 text-lg text-gray-600 sm:text-xl">
                Platform asisten riset akademik untuk mencari, memvalidasi,
                dan menganalisis jurnal ilmiah.
            </p>
        </div>

        <div class="mt-12 grid grid-cols-1 gap-6 sm:grid-cols-2 lg:max-w-4xl lg:mx-auto">
            <div class="bg-white p-6 rounded-lg shadow-sm border border-gray-200">
                <h3 class="text-lg font-semibold text-gray-900">Masuk ke akun Anda</h3>
                <p class="mt-2 text-sm text-gray-500">
                    Sudah punya akun? Masuk untuk mengelola proyek riset Anda.
                </p>
                <Link
                    :href="route('login')"
                    class="mt-4 inline-block rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    Masuk
                </Link>
            </div>

            <div class="bg-white p-6 rounded-lg shadow-sm border border-gray-200">
                <h3 class="text-lg font-semibold text-gray-900">Buat akun baru</h3>
                <p class="mt-2 text-sm text-gray-500">
                    Belum punya akun? Daftar sekarang dan mulai riset Anda.
                </p>
                <Link
                    :href="route('register')"
                    class="mt-4 inline-block rounded-md bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2"
                >
                    Daftar
                </Link>
            </div>
        </div>

        <footer class="mt-12 pt-8 border-t border-gray-200 text-center text-sm text-gray-500">
            AI Research Assistant &middot; Fase 1 — Autentikasi & Landing
        </footer>
    </GuestLayout>
</template>
