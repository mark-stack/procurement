<script setup>
    //General Imports
    import {Head, Link} from '@inertiajs/vue3';
    import moment from 'moment';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

    //Props
    defineProps({
        tasks: Array,
        totals: Object,
        recent: Array,
        links: Array,
    });

    //Methods
    const ago = (timestamp) => moment(timestamp).fromNow();
</script>

<template>
    <Head title="Admin" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 mt-8">
            <section class="bg-white dark:bg-gray-900 rounded-xl">
                <div class="px-6 pt-8 pb-8 mx-auto">
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100 mb-1">Admin</h1>
                    <p class="mb-6 text-sm text-gray-600 dark:text-gray-400">
                        What is waiting for a person. Red means a customer is affected by the wait.
                    </p>

                    <!-- Work queues -->
                    <div class="grid gap-4 sm:grid-cols-2">
                        <div v-for="task in tasks" :key="task.key"
                             class="rounded-lg border p-4 flex flex-col justify-between"
                             :class="task.urgent ? 'border-red-300 bg-red-50' : 'border-gray-200 dark:border-gray-700'">
                            <div>
                                <p class="text-3xl font-semibold" :class="task.urgent ? 'text-red-700' : 'text-gray-800 dark:text-gray-100'">
                                    {{ task.count }}
                                </p>
                                <p class="font-medium text-gray-900 dark:text-gray-100">{{ task.title }}</p>
                                <p class="text-sm text-gray-600 dark:text-gray-400">{{ task.detail }}</p>
                                <p class="mt-1 text-xs text-gray-500">{{ task.sub }}</p>
                            </div>
                            <Link :href="task.href" class="mt-3 self-start rounded bg-indigo-600 px-3 py-1.5 text-sm text-white hover:bg-indigo-700">
                                {{ task.cta }}
                            </Link>
                        </div>
                    </div>

                    <!-- Figures -->
                    <div class="mt-8 grid gap-4 grid-cols-2 sm:grid-cols-4">
                        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
                            <p class="text-2xl font-semibold">{{ totals.signups_week }}</p>
                            <p class="text-xs text-gray-500">signups in the last 7 days</p>
                        </div>
                        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
                            <p class="text-2xl font-semibold">{{ totals.unverified }}</p>
                            <p class="text-xs text-gray-500">emails not confirmed</p>
                        </div>
                        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
                            <p class="text-2xl font-semibold">{{ totals.trials_ending }}</p>
                            <p class="text-xs text-gray-500">trials ending within {{ totals.trialWarningDays }} days</p>
                        </div>
                        <div class="rounded-lg border border-gray-200 dark:border-gray-700 p-3">
                            <p class="text-2xl font-semibold">{{ totals.businesses }}</p>
                            <p class="text-xs text-gray-500">businesses, {{ totals.users }} users</p>
                        </div>
                    </div>

                    <div class="mt-8 grid gap-8 lg:grid-cols-3">
                        <!-- Recent signups -->
                        <div class="lg:col-span-2">
                            <h2 class="font-semibold text-gray-800 dark:text-gray-100 mb-2">Newest signups</h2>
                            <ul class="divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                                <li v-for="user in recent" :key="user.id" class="py-2 flex justify-between gap-4">
                                    <span>
                                        {{ user.name }}
                                        <span class="text-gray-500">&lt;{{ user.email }}&gt;</span>
                                        <span v-if="!user.verified" class="ml-1 text-amber-700">&mdash; not confirmed</span>
                                    </span>
                                    <span class="shrink-0 text-xs text-gray-500">{{ ago(user.created_at) }}</span>
                                </li>
                            </ul>
                        </div>

                        <!-- Everything else -->
                        <div>
                            <h2 class="font-semibold text-gray-800 dark:text-gray-100 mb-2">Tools</h2>
                            <ul class="space-y-1 text-sm">
                                <li v-for="link in links" :key="link.href">
                                    <Link :href="link.href" class="text-indigo-700 hover:underline">{{ link.label }}</Link>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
