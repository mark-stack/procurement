<script setup>
    //General Imports
    import {Link, Head, usePage, router} from '@inertiajs/vue3';
    import {computed, reactive} from 'vue';
    import moment from 'moment';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
    import ConfirmModal from '@/Components/Modals/ConfirmModal.vue';
    import useConfirm from '@/Shared/useConfirm.js';

    //Props
    const props = defineProps({
        users: Object,
        plans: {type: Array, default: () => []},
    });

    //Mark paid: one small draft per business, opened from the row
    const paidDrafts = reactive({});
    const openPaid = (business) => {
        paidDrafts[business.id] = {plan: props.plans[0]?.key ?? '', until: ''};
    };
    const savePaid = (business) => {
        router.post(route('admin.businesses.paid.store', business.id), {
            plan: paidDrafts[business.id].plan,
            until: paidDrafts[business.id].until || null,
        }, {preserveScroll: true, onSuccess: () => delete paidDrafts[business.id]});
    };
    const {confirmDialog, askToConfirm, confirmDialogAccepted, confirmDialogCancelled} = useConfirm();
    const cancelPaid = (business) => {
        askToConfirm({
            title: 'Cancel paid status?',
            message: `Cancel paid status for ${business.domain}? Everyone in the business loses access once their trial, if any, is over.`,
            confirmLabel: 'Cancel paid',
            cancelLabel: 'Keep paid',
            tone: 'danger',
            onConfirmed: () => router.delete(route('admin.businesses.paid.destroy', business.id), {preserveScroll: true}),
        });
    };

    //Shared data
    //The layout renders flash.success but not flash.warning, and both admin refusals that
    //land back here - impersonating an admin, activating an active business - use warning
    const warning = computed(() => usePage().props.flash?.warning);

    //Form
    //...

    //Shared data
    //...

    //Variables
    //...

    //Shared Methods
    //...

    //Methods
    //The name column is the easiest thing here to mis-click, and a mis-click swaps the
    //account the session is signed in as. Link's onBefore cancels the visit when it returns false,
    //so it always cancels here and the modal's confirmation makes the POST itself.
    const confirmImpersonate = (user) => {
        askToConfirm({
            title: `Sign in as ${user.name}?`,
            message: 'You will see the site exactly as they do until you stop impersonating.',
            confirmLabel: 'Sign in',
            tone: 'primary',
            onConfirmed: () => router.post(route('admin.impersonate', user.id)),
        });
        return false;
    };
</script>

<template>
    <Head title="Users" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 mt-8 mb-12">
            <section class="bg-white dark:bg-gray-900 rounded-xl shadow-sm border border-gray-200 dark:border-gray-800">
                <div class="px-6 pt-6 pb-4 border-b border-gray-200 dark:border-gray-800">
                    <h1 class="text-2xl font-semibold text-gray-800 dark:text-gray-100">Users</h1>
                    <p v-if="users.meta" class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{ users.meta.total }} on the platform, newest first
                    </p>
                </div>

                <p
                    v-if="warning"
                    role="alert"
                    class="mx-6 mt-4 px-4 py-3 text-sm border rounded-lg border-red-300 bg-red-50 text-red-900"
                >
                    {{ warning }}
                </p>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm text-gray-700 dark:text-gray-300">
                        <thead class="text-xs uppercase tracking-wide text-gray-500 dark:text-gray-400 bg-gray-50 dark:bg-gray-800/50">
                            <tr>
                                <th scope="col" class="px-6 py-3 font-medium">User</th>
                                <th scope="col" class="px-4 py-3 font-medium">Business</th>
                                <th scope="col" class="px-4 py-3 font-medium text-right">Templates</th>
                                <th scope="col" class="px-4 py-3 font-medium text-right">Emails</th>
                                <th scope="col" class="px-4 py-3 font-medium">Access</th>
                                <th scope="col" class="px-6 py-3 font-medium text-right">Created</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                            <tr v-for="user in users.data" :key="user.id" class="align-top hover:bg-gray-50 dark:hover:bg-gray-800/40">
                                <td class="px-6 py-4">
                                    <!--
                                        POST: impersonating changes who the session is
                                        authenticated as, so it must not be a link a prefetch
                                        or a crawler can follow. It asks first because the
                                        name is the easiest thing on the page to mis-click.
                                    -->
                                    <Link
                                        v-if="!user.isAdmin"
                                        :href="route('admin.impersonate',user.id)"
                                        method="post"
                                        as="button"
                                        type="button"
                                        class="font-medium text-blue-600 hover:underline"
                                        title="Sign in as this user"
                                        :on-before="() => confirmImpersonate(user)"
                                    >
                                        {{user.name}}
                                    </Link>
                                    <Link
                                        v-if="!user.isAdmin"
                                        :href="route(user.isDeactivated ? 'admin.users.reactivate' : 'admin.users.deactivate', user.id)"
                                        method="post"
                                        as="button"
                                        type="button"
                                        class="ml-2 text-xs text-gray-500 hover:underline"
                                        :title="user.isDeactivated ? 'Let this person sign in again' : 'Sign this person out and refuse their login. Their projects stay.'"
                                    >
                                        {{ user.isDeactivated ? 'Reactivate' : 'Deactivate' }}
                                    </Link>
                                    <span v-else class="font-medium text-gray-900 dark:text-gray-100">
                                        {{user.name}}
                                        <span class="ml-1 px-1.5 py-0.5 text-xs rounded bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-300">Admin</span>
                                    </span>
                                    <!--
                                        Impersonating an unverified user lands on the
                                        verification prompt rather than the dashboard, so the
                                        row has to say so before it is clicked
                                    -->
                                    <div class="mt-0.5 text-gray-500 dark:text-gray-400 break-all">
                                        {{user.email}}
                                    </div>
                                </td>

                                <td class="px-4 py-4">
                                    <template v-if="user.business">
                                        <div class="font-medium text-gray-900 dark:text-gray-100">{{user.business.domain}}</div>
                                        <!--
                                            Under the domain rather than in a column of its own
                                            because it is about the business, not this row's user.
                                            No count beside it: a yield percentage is only readable
                                            next to the months either side of it.
                                        -->
                                        <Link
                                            class="text-xs text-blue-600 hover:underline"
                                            :href="route('measures.index',user.business.id)"
                                            title="Yield, scrap and on-time delivery by month for this business"
                                        >
                                            Measures
                                        </Link>
                                    </template>
                                    <span v-else class="text-red-500 font-semibold">No business</span>
                                </td>

                                <td class="px-4 py-4 text-right tabular-nums">
                                    <!--
                                        Two numbers when they disagree: templates that are matched
                                        against uploads, of templates recorded. A bare red "0"
                                        beside a business with three templates recorded reads as
                                        "nobody has recorded one", and it means "none of the three
                                        is active" - a different problem, on a different screen.
                                    -->
                                    <Link
                                        v-if="user.business"
                                        class="hover:underline"
                                        :class="user.templates_count > 0 ? 'text-blue-600' : 'text-red-600 font-semibold'"
                                        :href="route('admin.businesses.templates.index',user.business.id)"
                                        :title="user.templates_total > user.templates_count
                                            ? user.templates_count + ' of ' + user.templates_total + ' recorded templates are active and able to find a table. The rest match no upload.'
                                            : 'Templates this business\'s uploads are matched against'"
                                    >
                                        {{user.templates_count}}<span
                                            v-if="user.templates_total > user.templates_count"
                                            class="font-normal text-gray-500 dark:text-gray-400"
                                        > of {{user.templates_total}}</span>
                                    </Link>
                                    <span v-else class="text-gray-400">&mdash;</span>
                                </td>

                                <td class="px-4 py-4 text-right tabular-nums">
                                    <!--
                                        Every email this person has been sent. Not coloured by its
                                        value: nothing sent is an answer, not a problem. Still a link
                                        at zero, so the log can say so.
                                    -->
                                    <Link
                                        class="text-blue-600 hover:underline"
                                        :href="route('admin.notifications.index',{channel:'mail',user:user.id})"
                                        :title="`Every email sent to ${user.email}`"
                                    >
                                        {{user.emails_count}}
                                    </Link>
                                </td>

                                <td class="px-4 py-4">
                                    <!--
                                        POST throughout: each of these writes, and two of them
                                        send mail, so none must be reachable by a prefetch, a
                                        crawler or the back button.
                                    -->
                                    <template v-if="user.business">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span
                                                class="px-2 py-0.5 text-xs font-medium rounded-full"
                                                :class="user.isVerified
                                                    ? 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-300'
                                                    : 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-300'"
                                            >
                                                {{ user.isVerified ? 'Verified' : 'Unverified' }}
                                            </span>
                                            <span
                                                v-if="user.business.manual_active"
                                                class="px-2 py-0.5 text-xs font-medium rounded-full bg-blue-100 text-blue-800 dark:bg-blue-900/40 dark:text-blue-300"
                                            >
                                                Paid: {{ user.business.manual_plan }}<template v-if="user.business.manual_access_until"> &middot; until {{ moment(user.business.manual_access_until).format('D MMM YYYY') }}</template><template v-else> &middot; no end date</template>
                                            </span>
                                            <span
                                                v-else-if="user.business.manual_plan"
                                                class="px-2 py-0.5 text-xs font-medium rounded-full bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400"
                                            >
                                                Paid grant expired
                                            </span>
                                        </div>

                                        <!-- Paid is per business: the same figure on every user in it. -->
                                        <form
                                            v-if="paidDrafts[user.business.id]"
                                            class="mt-3 p-3 space-y-3 rounded-lg border border-gray-200 bg-gray-50 dark:border-gray-700 dark:bg-gray-800/50"
                                            @submit.prevent="savePaid(user.business)"
                                        >
                                            <p class="text-xs text-gray-600 dark:text-gray-400">
                                                Gives everyone at {{ user.business.domain }} full access without Stripe.
                                            </p>
                                            <div class="flex flex-wrap gap-3">
                                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                                    Plan
                                                    <select v-model="paidDrafts[user.business.id].plan" class="block mt-1 py-1 text-sm rounded-md border-gray-300">
                                                        <option v-for="plan in plans" :key="plan.key" :value="plan.key">{{ plan.name }}</option>
                                                    </select>
                                                </label>
                                                <label class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                                                    Access ends on
                                                    <input
                                                        v-model="paidDrafts[user.business.id].until"
                                                        type="date"
                                                        class="block mt-1 py-1 text-sm rounded-md border-gray-300"
                                                    >
                                                    <span class="block mt-1 font-normal text-gray-500 dark:text-gray-400">
                                                        Optional. Leave blank to keep access until you cancel.
                                                    </span>
                                                </label>
                                            </div>
                                            <div class="flex items-center gap-3">
                                                <button type="submit" class="px-3 py-1 text-xs font-medium text-white bg-blue-600 rounded-md hover:bg-blue-700">
                                                    Save
                                                </button>
                                                <button type="button" class="text-xs text-gray-600 hover:underline" @click="delete paidDrafts[user.business.id]">
                                                    Close
                                                </button>
                                            </div>
                                        </form>

                                        <div v-else class="flex flex-wrap items-center gap-x-3 gap-y-1 mt-2 text-xs">
                                            <button type="button" class="text-blue-600 hover:underline" @click="openPaid(user.business)">
                                                {{ user.business.manual_active ? 'Change plan or end date' : 'Mark as paid' }}
                                            </button>
                                            <button
                                                v-if="user.business.manual_active"
                                                type="button"
                                                class="text-red-600 hover:underline"
                                                @click="cancelPaid(user.business)"
                                            >
                                                Cancel paid
                                            </button>
                                        </div>
                                    </template>
                                    <span v-else class="text-gray-400">&mdash;</span>
                                </td>

                                <td class="px-6 py-4 text-right text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                    {{ moment(user.created_at).fromNow() }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!--
                    The list used to return every user on the platform in one response.
                    Newest first, so page 1 is the one an admin actually wants.
                -->
                <div
                    v-if="users.meta.last_page > 1"
                    class="flex items-center justify-between px-6 py-4 border-t border-gray-200 dark:border-gray-800 text-sm"
                >
                    <Link v-if="users.links.prev" :href="users.links.prev" preserve-scroll class="text-blue-600 hover:underline">Previous</Link>
                    <span v-else class="text-gray-400">Previous</span>

                    <span class="text-gray-600 dark:text-gray-400">
                        {{ users.meta.from }}&ndash;{{ users.meta.to }} of {{ users.meta.total }}
                    </span>

                    <Link v-if="users.links.next" :href="users.links.next" preserve-scroll class="text-blue-600 hover:underline">Next</Link>
                    <span v-else class="text-gray-400">Next</span>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>

    <ConfirmModal
        v-if="confirmDialog"
        :title="confirmDialog.title"
        :message="confirmDialog.message"
        :confirm-label="confirmDialog.confirmLabel"
        :cancel-label="confirmDialog.cancelLabel"
        :tone="confirmDialog.tone"
        @confirm="confirmDialogAccepted"
        @cancel="confirmDialogCancelled"
    />
</template>
