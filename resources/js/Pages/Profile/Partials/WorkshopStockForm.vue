<script setup>
    /**
     * Sections the workshop keeps on its own shelves, at the lengths it keeps them.
     *
     * A length listed here is left off the material order - the Order list modal says it is covered
     * from stock instead of asking a merchant for it. Nothing else changes: the nest still cuts that
     * bar and still counts it, so cost, yield and the batching saving are the same either way.
     */
    import InputError from '@/Components/InputError.vue';
    import InputLabel from '@/Components/InputLabel.vue';
    import PrimaryButton from '@/Components/Buttons/PrimaryButton.vue';

    import {computed} from 'vue';
    import {router, useForm} from '@inertiajs/vue3';

    const props = defineProps({
        //[{id, section, length_mm}]
        held: {type: Array, default: () => []},
        //section label => lengths in mm the catalogue sells it at
        options: {type: Object, default: () => ({})},
        canEdit: Boolean,
    });

    const form = useForm({section: '', length_mm: ''});

    const sections = computed(() => Object.keys(props.options));
    const lengths = computed(() => props.options[form.section] ?? []);

    const metres = mm => (mm / 1000).toLocaleString(undefined, {maximumFractionDigits: 3}) + ' m';

    const add = () => form.post(route('workshop.stock.store'), {
        preserveScroll: true,
        onSuccess: () => form.reset('length_mm'),
    });

    const remove = row => router.delete(route('workshop.stock.destroy', row.id), {preserveScroll: true});
</script>

<template>
    <section>
        <header>
            <h2 class="text-lg font-medium text-gray-900">Workshop stock</h2>

            <p class="mt-1 text-sm text-gray-600">
                Sections you keep in the workshop, at the length you keep them. Those lengths are left off the material
                order, so you are not quoted steel you already have. The nest still cuts them, and your batching
                saving is worked out the same.
            </p>

            <p class="mt-1 text-sm text-gray-500">These apply to everyone in your business.</p>
        </header>

        <ul v-if="held.length > 0" class="mt-4 divide-y divide-gray-100 border border-gray-200">
            <li v-for="row in held" :key="row.id" class="flex items-center justify-between px-3 py-2 text-sm">
                <span>{{ row.section }} <span class="text-gray-500">at {{ metres(row.length_mm) }}</span></span>
                <button
                    v-if="canEdit"
                    type="button"
                    class="text-red-600 hover:underline"
                    @click="remove(row)"
                >Remove</button>
            </li>
        </ul>
        <p v-else class="mt-4 text-sm text-gray-500">Nothing held yet.</p>

        <form v-if="canEdit" @submit.prevent="add" class="mt-6 flex flex-wrap items-end gap-3">
            <div>
                <InputLabel for="workshop_section" value="Section" />
                <select
                    id="workshop_section"
                    v-model="form.section"
                    class="block mt-1 border-gray-300 rounded-md shadow-sm"
                    @change="form.length_mm = ''"
                >
                    <option value="" disabled>Choose…</option>
                    <option v-for="section in sections" :key="section" :value="section">{{ section }}</option>
                </select>
                <InputError class="mt-2" :message="form.errors.section" />
            </div>

            <div>
                <InputLabel for="workshop_length" value="Length" />
                <select
                    id="workshop_length"
                    v-model="form.length_mm"
                    :disabled="lengths.length === 0"
                    class="block mt-1 border-gray-300 rounded-md shadow-sm"
                >
                    <option value="" disabled>Choose…</option>
                    <option v-for="mm in lengths" :key="mm" :value="mm">{{ metres(mm) }}</option>
                </select>
                <InputError class="mt-2" :message="form.errors.length_mm" />
            </div>

            <PrimaryButton :disabled="form.processing || !form.section || !form.length_mm">Add</PrimaryButton>
        </form>
    </section>
</template>
