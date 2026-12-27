<script setup>
    //General Imports
    import {Head, Link, router} from '@inertiajs/vue3';
    import moment from 'moment';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

    //Props
    defineProps({
        sizes: Array,
        overdueAfterHours: Number,
        notShown: Number,
        refused: {type: Array, default: () => []},
    });

    //Methods
    const ago = (timestamp) => moment(timestamp).fromNow();

    //Both only record the decision; the rows are live either way. The controller answers with
    //back(), so this page redraws without the line.
    function decide(routeName, size, question){
        if(question && !confirm(question)){
            return;
        }

        //masses: what this page showed, so a row edited since is skipped rather than signed off unseen
        router.post(route(routeName), {ids: size.ids, masses: size.masses}, {preserveScroll: true});
    }
</script>

<template>
    <Head title="Catalogue reviews" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 mt-8">
            <section class="bg-white dark:bg-gray-900 rounded-xl">
                <div class="px-6 pt-8 pb-8 mx-auto">
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100 mb-1">
                        Catalogue reviews
                    </h1>
                    <p class="mb-5 text-sm text-gray-600 dark:text-gray-400">
                        Sizes a customer's upload asked for that the catalogue did not hold. They passed
                        the standards check and are already live &mdash; the upload that asked has imported
                        against them. Check the mass against your supplier guide, then approve. Retire one
                        that should not exist; retiring only stops new matches, so work already cut to it
                        is untouched. Anything past {{ overdueAfterHours }} hours is flagged.
                    </p>

                    <p v-if="notShown > 0" class="mb-4 text-sm text-amber-800">
                        {{ notShown }} more row(s) are waiting and not shown. Decide the ones below and reload.
                    </p>

                    <div v-if="refused.length" class="mb-5 text-sm">
                        <h2 class="font-semibold text-gray-700 dark:text-gray-300">Sizes asked for and not stocked</h2>
                        <p class="mb-2 text-xs text-gray-500">The proposer declined these (last 30 days, newest first). The customer was told the row was not found.</p>
                        <ul class="list-disc pl-5 text-gray-600 dark:text-gray-400">
                            <li v-for="(item, i) in refused" :key="i">
                                {{ item.description }} &mdash; {{ item.reason }} (project #{{ item.project_id }}, {{ ago(item.at) }})
                            </li>
                        </ul>
                    </div>

                    <p v-if="!sizes.length" class="text-sm text-gray-600 dark:text-gray-400">
                        Nothing is waiting.
                    </p>

                    <table v-else class="w-full text-sm text-left">
                        <thead class="text-xs text-gray-500 uppercase">
                            <tr>
                                <th class="py-2 pr-4">Size</th>
                                <th class="py-2 pr-4">Spec</th>
                                <th class="py-2 pr-4">Stock lengths</th>
                                <th class="py-2 pr-4">kg/m</th>
                                <th class="py-2 pr-4">Added</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="size in sizes"
                                :key="size.ids.join('-')"
                                class="border-t border-gray-200 dark:border-gray-700 align-top"
                            >
                                <td class="py-2 pr-4">
                                    <div class="font-medium">{{ size.description }}</div>
                                    <div class="text-xs text-gray-500 max-w-md break-words">{{ size.provenance }}</div>
                                    <div class="text-xs text-gray-500">
                                        {{ size.project_id ? 'Asked for by project #' + size.project_id : 'The project that asked has been deleted' }}
                                    </div>
                                </td>
                                <td class="py-2 pr-4">{{ size.category }} · {{ size.material }} · {{ size.grade }} · {{ size.surface }}</td>
                                <td class="py-2 pr-4">{{ size.lengths.map(l => l / 1000 + 'm').join(', ') }}</td>
                                <td class="py-2 pr-4">
                                    {{ size.kg_per_m }}
                                    <div class="text-xs text-amber-700">Worked out, not looked up</div>
                                    <div v-if="size.reference_kg_per_m" class="text-xs text-gray-500">
                                        Cross-section says {{ size.reference_kg_per_m }} ({{ size.deviation > 0 ? '+' : '' }}{{ size.deviation }}%)
                                    </div>
                                    <div v-if="size.mass_suspect" class="text-xs font-semibold text-red-700">Mass is far from the cross-section. Check before approving.</div>
                                    <div v-if="size.used_by > 0" class="text-xs text-gray-500">{{ size.used_by }} recorded item(s) already use this; retiring will not change them.</div>
                                </td>
                                <td class="py-2 pr-4">
                                    <span :title="size.proposed_at">{{ ago(size.proposed_at) }}</span>
                                    <span
                                        v-if="size.overdue"
                                        class="ml-2 px-2 py-0.5 text-xs font-semibold text-amber-800 bg-amber-100 rounded-full"
                                    >Overdue</span>
                                </td>
                                <td class="py-2 text-right whitespace-nowrap">
                                    <Link
                                        :href="route('admin.materials.index', {search: size.description})"
                                        class="mr-4 text-blue-600 hover:underline"
                                    >Open</Link>
                                    <span
                                        v-if="size.retired"
                                        class="mr-4 px-2 py-0.5 text-xs font-semibold text-gray-700 bg-gray-100 rounded-full"
                                    >Already retired</span>
                                    <button
                                        type="button"
                                        class="mr-4 text-gray-700 hover:underline dark:text-gray-200"
                                        @click="decide('admin.catalogue-reviews.approve', size, size.retired ? 'Close this review without un-retiring the row?' : `Approve ${size.description} at ${size.kg_per_m} kg/m? Check it against your supplier guide first.`)"
                                    >{{ size.retired ? 'Close' : 'Approve' }}</button>
                                    <button
                                        v-if="!size.retired"
                                        type="button"
                                        class="text-red-600 hover:underline"
                                        @click="decide('admin.catalogue-reviews.deprecate', size, 'Retire this size? It stops being matched; nothing already cut to it changes.')"
                                    >Retire</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
