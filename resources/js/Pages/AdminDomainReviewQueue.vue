<script setup>
    //General Imports
    import {Head, router} from '@inertiajs/vue3';
    import moment from 'moment';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

    //Props
    defineProps({
        businesses: Array,
        notShown: Number,
    });

    //Methods
    const ago = (timestamp) => moment(timestamp).fromNow();

    function decide(routeName, business, question){
        if(question && !confirm(question)){
            return;
        }

        router.post(route(routeName, business.id), {}, {preserveScroll: true});
    }
</script>

<template>
    <Head title="Domain reviews" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 mt-8">
            <section class="bg-white dark:bg-gray-900 rounded-xl">
                <div class="px-6 pt-8 pb-8 mx-auto">
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100 mb-1">
                        Domain reviews
                    </h1>
                    <p class="mb-5 text-sm text-gray-600 dark:text-gray-400">
                        An email domain decides which business an account joins. The first person on a
                        domain is let straight in, but anyone who registers on the same domain afterwards
                        is held out of that business's data until you have checked the domain is a company
                        and not a free mail service the block list missed. Approve a company; reject a
                        public mailbox provider, which also closes the domain to new registrations.
                        Domains with someone held are first.
                    </p>

                    <p v-if="notShown > 0" class="mb-4 text-sm text-amber-800">
                        {{ notShown }} more domain(s) are waiting and not shown. Decide the ones below and reload.
                    </p>

                    <p v-if="!businesses.length" class="text-sm text-gray-600 dark:text-gray-400">
                        Nothing is waiting.
                    </p>

                    <ul v-else class="divide-y divide-gray-200 dark:divide-gray-700">
                        <li v-for="business in businesses" :key="business.id" class="py-4 flex items-start justify-between gap-6">
                            <div>
                                <p class="font-medium text-gray-900 dark:text-gray-100">
                                    {{ business.domain }}
                                    <span v-if="business.held_count" class="ml-2 rounded bg-amber-100 px-2 py-0.5 text-xs text-amber-800">
                                        {{ business.held_count }} held
                                    </span>
                                    <span v-if="business.rejected" class="ml-2 rounded bg-red-100 px-2 py-0.5 text-xs text-red-800">
                                        rejected
                                    </span>
                                </p>
                                <p class="text-xs text-gray-500">first seen {{ ago(business.created_at) }}</p>
                                <ul class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                                    <li v-for="user in business.users" :key="user.id">
                                        {{ user.name }} &lt;{{ user.email }}&gt;
                                        <span v-if="user.held" class="text-amber-700">&mdash; held</span>
                                        <span v-if="!user.verified" class="text-gray-400">&mdash; email not confirmed</span>
                                    </li>
                                </ul>
                            </div>

                            <div class="flex shrink-0 gap-2">
                                <button type="button" class="rounded bg-green-600 px-3 py-1.5 text-sm text-white hover:bg-green-700"
                                        @click="decide('admin.domain-reviews.approve', business)">
                                    Approve
                                </button>
                                <button v-if="!business.rejected" type="button"
                                        class="rounded border border-red-300 px-3 py-1.5 text-sm text-red-700 hover:bg-red-50"
                                        @click="decide('admin.domain-reviews.reject', business, 'Reject ' + business.domain + '? Nobody else will be able to register on it.')">
                                    Reject
                                </button>
                            </div>
                        </li>
                    </ul>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
