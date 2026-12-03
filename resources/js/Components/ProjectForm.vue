<script setup>
import { useForm, Link } from '@inertiajs/vue3';

const props = defineProps({
    project: { type: Object, default: null },
    statuses: { type: Array, required: true },
});

const form = useForm({
    title: props.project?.title ?? '',
    description: props.project?.description ?? '',
    status: props.project?.status ?? 'active',
});

function submit() {
    if (props.project) {
        form.put(route('projects.update', props.project.id));
    } else {
        form.post(route('projects.store'));
    }
}

const labels = { active: 'Aktif', archived: 'Diarsipkan' };
</script>

<template>
    <form class="space-y-6 rounded-xl border border-gray-200 bg-white p-6 shadow-sm" @submit.prevent="submit">
        <div>
            <label for="title" class="block text-sm font-medium text-gray-700">Judul proyek</label>
            <input id="title" v-model="form.title" type="text" maxlength="255" required autofocus class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
            <p v-if="form.errors.title" class="mt-1 text-sm text-red-600">{{ form.errors.title }}</p>
        </div>
        <div>
            <label for="description" class="block text-sm font-medium text-gray-700">Deskripsi <span class="font-normal text-gray-500">(opsional)</span></label>
            <textarea id="description" v-model="form.description" rows="5" class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500" placeholder="Ringkasan tujuan atau ruang lingkup riset" />
            <p v-if="form.errors.description" class="mt-1 text-sm text-red-600">{{ form.errors.description }}</p>
        </div>
        <div>
            <label for="status" class="block text-sm font-medium text-gray-700">Status</label>
            <select id="status" v-model="form.status" class="mt-1 block w-full rounded-lg border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                <option v-for="status in statuses" :key="status" :value="status">{{ labels[status] ?? status }}</option>
            </select>
            <p v-if="form.errors.status" class="mt-1 text-sm text-red-600">{{ form.errors.status }}</p>
        </div>
        <div class="flex items-center justify-end gap-3 border-t border-gray-100 pt-5">
            <Link :href="route('projects.index')" class="rounded-lg px-4 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-100">Batal</Link>
            <button type="submit" :disabled="form.processing" class="rounded-lg bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-indigo-700 disabled:cursor-not-allowed disabled:opacity-60">
                {{ form.processing ? 'Menyimpan…' : (project ? 'Simpan perubahan' : 'Buat proyek') }}
            </button>
        </div>
    </form>
</template>
