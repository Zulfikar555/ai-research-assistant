<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';

const props = defineProps({
    projects: { type: Object, required: true },
    statuses: { type: Array, required: true },
    flash: { type: Object, default: () => ({}) },
});

function removeProject(project) {
    if (window.confirm(`Hapus proyek “${project.title}”? Tindakan ini tidak dapat dibatalkan.`)) {
        router.delete(route('projects.destroy', project.id));
    }
}

function statusLabel(status) {
    return status === 'archived' ? 'Diarsipkan' : 'Aktif';
}
</script>

<template>
    <Head title="Proyek Riset" />
    <AuthenticatedLayout>
        <template #header>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.18em] text-forest">Workspace</p>
                    <h1 class="mt-1 font-serif text-3xl font-medium text-ink">Proyek riset</h1>
                </div>
                <Link :href="route('projects.create')" class="rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep">Buat proyek</Link>
            </div>
        </template>

        <main class="mx-auto max-w-7xl px-4 py-8 sm:px-6 lg:px-8">
            <div v-if="flash.success" class="mb-6 rounded border border-forest/25 bg-forest-soft px-4 py-3 text-sm text-forest" role="status">{{ flash.success }}</div>
            <div v-if="projects.data.length" class="overflow-hidden rounded-sm border border-line bg-surface">
                <ul class="divide-y divide-line">
                    <li v-for="(project, index) in projects.data" :key="project.id" class="anim-fade flex flex-col gap-4 p-5 transition-colors duration-200 hover:bg-paper sm:flex-row sm:items-center sm:justify-between" :style="{ animationDelay: Math.min(index, 5) * 60 + 'ms' }">
                        <div class="min-w-0">
                            <Link :href="route('projects.show', project.id)" class="link-underline font-serif text-xl font-medium text-ink hover:text-forest">{{ project.title }}</Link>
                            <p class="mt-1 line-clamp-2 text-sm text-ink-soft">{{ project.description || 'Belum ada deskripsi.' }}</p>
                            <span class="mt-3 inline-flex rounded-sm px-2.5 py-1 text-xs font-medium" :class="project.status === 'archived' ? 'bg-paper text-ink' : 'bg-forest-soft text-forest'">{{ statusLabel(project.status) }}</span>
                        </div>
                        <div class="flex shrink-0 items-center gap-3 text-sm">
                            <Link :href="route('projects.edit', project.id)" class="font-medium text-forest hover:text-forest-deep">Ubah</Link>
                            <button type="button" class="font-medium text-brick hover:text-brick-deep" @click="removeProject(project)">Hapus</button>
                        </div>
                    </li>
                </ul>
                <nav v-if="projects.links.length > 3" class="flex flex-wrap gap-2 border-t border-line p-4" aria-label="Navigasi halaman">
                    <template v-for="(link, index) in projects.links" :key="index">
                        <span v-if="!link.url" class="rounded-sm px-3 py-2 text-sm text-ink-faint" v-html="link.label" />
                        <Link v-else :href="link.url" class="rounded-sm px-3 py-2 text-sm" :class="link.active ? 'bg-forest text-white' : 'text-ink hover:bg-paper'" v-html="link.label" />
                    </template>
                </nav>
            </div>
            <section v-else class="rounded-sm border border-dashed border-line-dark bg-surface px-6 py-14 text-center">
                <h2 class="font-serif text-2xl font-medium text-ink">Belum ada proyek riset</h2>
                <p class="mt-2 text-sm text-ink-soft">Buat proyek untuk mulai mengatur pekerjaan riset Anda.</p>
                <Link :href="route('projects.create')" class="mt-5 inline-flex rounded bg-forest px-4 py-2.5 text-sm font-semibold text-white hover:bg-forest-deep">Buat proyek pertama</Link>
            </section>
        </main>
    </AuthenticatedLayout>
</template>
