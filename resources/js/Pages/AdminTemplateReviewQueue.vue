<script setup>
    //General Imports
    import {Head, router} from '@inertiajs/vue3';
    import moment from 'moment';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

    //Props
    defineProps({
        templates: Array,
        overdueAfterHours: Number,
        usageDays: Number,
        total: Number,
    });

    //Methods
    const ago = (timestamp) => moment(timestamp).fromNow();

    //Marking reviewed only records who looked; the template is live either way. The controller
    //answers with back(), so this page redraws without the row.
    function markReviewed(template){
        //A review is only worth having if somebody did the reading, so the button asks
        if (!window.confirm(`Mark "${template.name}" as reviewed?\n\nOnly do this once you have checked its cells against the customer's sheet and run Test.`)) {
            return;
        }

        router.post(route('admin.businesses.templates.reviewed', [template.business_id, template.id]), {}, {
            preserveScroll: true,
        });
    }
</script>

<template>
    <Head title="Template reviews" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 mt-8">
            <section class="bg-white dark:bg-gray-900 rounded-xl">
                <div class="px-6 pt-8 pb-8 mx-auto">
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100 mb-1">
                        Template reviews
                    </h1>
                    <p class="mb-5 text-sm text-gray-600 dark:text-gray-400">
                        Templates written by a customer's upload that nobody here has read. They are
                        already live, so the customer is not waiting &mdash; open one to check the cells
                        against the sheet and run Test, then mark it reviewed. Anything past
                        {{ overdueAfterHours }} hours is flagged.
                    </p>

                    <p v-if="total > templates.length" class="mb-3 text-sm text-amber-700">
                        {{ total }} are waiting; the oldest {{ templates.length }} are shown.
                    </p>

                    <p v-if="!templates.length" class="text-sm text-gray-600 dark:text-gray-400">
                        Nothing is waiting.
                    </p>

                    <table v-else class="w-full text-sm text-left">
                        <thead class="text-xs text-gray-500 uppercase">
                            <tr>
                                <th class="py-2 pr-4">Business</th>
                                <th class="py-2 pr-4">Template</th>
                                <th class="py-2 pr-4">Written</th>
                                <th class="py-2 pr-4">Imports ({{ usageDays }}d)</th>
                                <th class="py-2"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="template in templates"
                                :key="template.id"
                                class="border-t border-gray-200 dark:border-gray-700"
                            >
                                <td class="py-2 pr-4">{{ template.business }}</td>
                                <td class="py-2 pr-4">{{ template.name }}</td>
                                <td class="py-2 pr-4">
                                    <span :title="template.created_at">{{ ago(template.created_at) }}</span>
                                    <span
                                        v-if="template.overdue"
                                        class="ml-2 px-2 py-0.5 text-xs font-semibold text-amber-800 bg-amber-100 rounded-full"
                                    >Overdue</span>
                                </td>
                                <td class="py-2 pr-4">{{ template.imports }}</td>
                                <td class="py-2 text-right whitespace-nowrap">
                                    <!-- A plain anchor, not Link: a full load, so the edit drawer opens from ?edit= on mount -->
                                    <a
                                        :href="route('admin.businesses.templates.index', {business: template.business_id, edit: template.id})"
                                        class="mr-4 text-blue-600 hover:underline"
                                    >Open</a>
                                    <button
                                        type="button"
                                        class="text-gray-700 hover:underline dark:text-gray-200"
                                        @click="markReviewed(template)"
                                    >Mark reviewed</button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
