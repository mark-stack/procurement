<script setup>
    //General Imports
    import {Link, Head, usePage, router} from '@inertiajs/vue3';
    import {computed, reactive} from 'vue';
    import moment from 'moment';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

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
    const cancelPaid = (business) => {
        if (!window.confirm(`Cancel paid status for ${business.domain}? Everyone in the business loses access once their trial, if any, is over.`)) {
            return;
        }
        router.delete(route('admin.businesses.paid.destroy', business.id), {preserveScroll: true});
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
    /*
     * Both of these are Link's onBefore, which cancels the visit when it returns false. They were
     * @click handlers calling event.preventDefault(), which cannot work: Link's own click handler
     * is registered first - its render spreads attrs and then overwrites onClick with its own, and
     * Vue's attribute fallthrough re-merges ours after it - so router.visit() had already fired by
     * the time the dialog opened, and shouldIntercept had already read defaultPrevented as false.
     * Cancel activated the business and emailed everyone in it anyway.
     */

    //The name column is the easiest thing here to mis-click, and a mis-click swaps the
    //account the session is signed in as
    const confirmImpersonate = () =>
        window.confirm('Sign in as this user? You will see the site exactly as they do until you stop impersonating.');

    /*
     * Activate and Deactivate stood here, with their own confirmations - activating emailed every user
     * in the business that their setup was complete, which could not be taken back, and deactivating
     * put all of them back on onboarding.
     *
     * Both are gone. A business can import from its first upload, so there is nothing to switch on and
     * nothing an admin is holding up. What is left is the one email that is still worth sending by
     * hand: a login link for somebody who cannot get in.
     */
    const confirmResend = (user) =>
        window.confirm(`Email a fresh welcome and login link to ${user.email}? It signs them in and confirms their address.`);
</script>

<template>
    <Head title="Users" />

    <AuthenticatedLayout>
        <div class="">
            <div class="mx-auto max-w-7xl sm:px-6 lg:px-8 mt-8">
                <section class="bg-white dark:bg-gray-900 rounded-xl">
                    <div class="px-6 pt-8 pb-8 mx-auto">
                        <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100 mb-3">
                            Users
                        </h1>
                        <p
                            v-if="warning"
                            role="alert"
                            class="px-4 py-3 mb-3 text-sm border rounded-lg border-red-300 bg-red-50 text-red-900"
                        >
                            {{ warning }}
                        </p>
                        <table class="w-full text-left">
                            <thead>
                                <tr>
                                    <th scope="col">Name</th>
                                    <th scope="col">Email</th>
                                    <th scope="col">Business</th>
                                    <th scope="col">Templates</th>
                                    <th scope="col">Emails</th>
                                    <th scope="col">Access</th>
                                    <th scope="col">Created</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="user in users.data" :key="user.id">
                                    <td>
                                        <!--
                                            POST: impersonating changes who the session is
                                            authenticated as, so it must not be a link a prefetch
                                            or a crawler can follow. It asks first because the
                                            name column is the easiest thing on the page to
                                            mis-click.
                                        -->
                                        <Link
                                            v-if="!user.isAdmin"
                                            :href="route('admin.impersonate',user.id)"
                                            method="post"
                                            as="button"
                                            type="button"
                                            class="underline text-blue-500"
                                            :on-before="confirmImpersonate"
                                        >
                                            {{user.name}}
                                        </Link>
                                        <span v-else>{{user.name}}</span>
                                    </td>
                                    <td>
                                        {{user.email}}
                                        <!--
                                            Impersonating an unverified user lands on the
                                            verification prompt rather than the dashboard, so the
                                            row has to say so before it is clicked
                                        -->
                                        <span
                                            v-if="!user.isVerified"
                                            class="ml-1 text-xs text-red-500 font-bold"
                                        >
                                            unverified
                                        </span>
                                    </td>
                                    <td>
                                        <template v-if="user.business">
                                            <div>{{user.business.domain}}</div>
                                            <!--
                                                Measures: what this yard's steel and deliveries came
                                                to, month by month. Under the domain rather than in
                                                a column of its own because it is about the business
                                                and not about this row's user - two people in the
                                                same business both link to the same figures.

                                                No number beside it, unlike Templates and Emails: a
                                                yield percentage is only readable next to the months
                                                either side of it, and a business with nothing
                                                nested yet is not a problem to go and fix.
                                            -->
                                            <Link
                                                class="text-xs underline text-blue-500"
                                                :href="route('measures.index',user.business.id)"
                                                title="Yield, scrap and on-time delivery by month for this business"
                                            >
                                                Measures
                                            </Link>
                                        </template>
                                        <span v-else class="text-red-500 font-bold">No business</span>
                                    </td>
                                    <td>
                                        <!--
                                            Two numbers when they disagree: templates that are matched
                                            against uploads, of templates recorded. A bare red "0"
                                            beside a business with three templates recorded reads as
                                            "nobody has recorded one", and it means "none of the three
                                            is active" - a different problem, on a different screen.
                                        -->
                                        <Link
                                            v-if="user.business"
                                            class="underline"
                                            :class="user.templates_count > 0 ? 'text-blue-500' : 'text-red-500 font-bold'"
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
                                        <span v-else>&mdash;</span>
                                    </td>
                                    <td>
                                        <!--
                                            Every email this person has been sent. Links to the
                                            notifications log filtered to the mail channel, where
                                            the pills widen it to the bell as well.

                                            Not coloured by its value, unlike Templates: a user
                                            who has needed nothing sent to them
                                            is not a problem to go and fix, so a red 0 here would
                                            be an alarm with nothing behind it. It is a link at
                                            zero all the same - "nothing was sent" is an answer,
                                            and the page says so where a missing link could not.
                                        -->
                                        <Link
                                            class="underline text-blue-500"
                                            :href="route('admin.notifications.index',{channel:'mail',user:user.id})"
                                            :title="`Every email sent to ${user.email}`"
                                        >
                                            {{user.emails_count}}
                                        </Link>
                                    </td>
                                    <td>
                                        <!--
                                            POST throughout: each of these writes, and two of them
                                            send mail, so none must be reachable by a prefetch, a
                                            crawler or the back button.
                                        -->
                                        <!--
                                            There is nothing to switch on any more, so this column says
                                            what it can still say: whether the address is confirmed,
                                            which is the one thing between a signup and the board - and
                                            offers the link that fixes it when it is not.
                                        -->
                                        <template v-if="user.business">
                                            <div class="flex flex-wrap items-baseline gap-x-3">
                                                <span :class="user.isVerified ? '' : 'text-amber-600 dark:text-amber-400'">
                                                    {{ user.isVerified ? 'Verified' : 'Unverified' }}
                                                </span>

                                                <Link
                                                    :href="route('admin.resend.welcome',user.id)"
                                                    method="post"
                                                    as="button"
                                                    type="button"
                                                    class="text-xs underline text-blue-500"
                                                    :on-before="() => confirmResend(user)"
                                                >
                                                    Send login link
                                                </Link>
                                            </div>

                                            <!--
                                                Paid: the manual grant, per business. The same figure on
                                                every user in it, because access belongs to the business.
                                            -->
                                            <div class="mt-1 text-xs">
                                                <template v-if="user.business.manual_active">
                                                    <span class="font-semibold text-green-700 dark:text-green-400">
                                                        Paid ({{ user.business.manual_plan }}<template v-if="user.business.manual_access_until">, until {{ moment(user.business.manual_access_until).format('D MMM YYYY') }}</template>)
                                                    </span>
                                                    <button type="button" class="ml-2 underline text-red-600" @click="cancelPaid(user.business)">
                                                        Cancel
                                                    </button>
                                                </template>
                                                <span v-else-if="user.business.manual_plan" class="text-gray-500">Paid grant expired</span>

                                                <form
                                                    v-if="paidDrafts[user.business.id]"
                                                    class="flex flex-wrap items-center gap-2 mt-1"
                                                    @submit.prevent="savePaid(user.business)"
                                                >
                                                    <select v-model="paidDrafts[user.business.id].plan" class="text-xs py-0.5" aria-label="Plan">
                                                        <option v-for="plan in plans" :key="plan.key" :value="plan.key">{{ plan.name }}</option>
                                                    </select>
                                                    <input
                                                        v-model="paidDrafts[user.business.id].until"
                                                        type="date"
                                                        class="text-xs py-0.5"
                                                        aria-label="Paid until (blank for no end date)"
                                                        title="Paid until. Blank means no end date."
                                                    >
                                                    <button type="submit" class="underline text-blue-500">Save</button>
                                                    <button type="button" class="underline text-gray-500" @click="delete paidDrafts[user.business.id]">Close</button>
                                                </form>
                                                <button
                                                    v-else
                                                    type="button"
                                                    class="underline text-blue-500"
                                                    :class="{'ml-2': user.business.manual_active}"
                                                    @click="openPaid(user.business)"
                                                >
                                                    {{ user.business.manual_active ? 'Change' : 'Mark paid' }}
                                                </button>
                                            </div>
                                        </template>
                                        <span v-else>&mdash;</span>
                                    </td>
                                    <td>{{ moment(user.created_at).fromNow() }}</td>
                                </tr>
                            </tbody>
                        </table>

                        <!--
                            The list used to return every user on the platform in one response.
                            Newest first, so page 1 is the one an admin actually wants.
                        -->
                        <div
                            v-if="users.meta.last_page > 1"
                            class="flex items-center justify-between mt-6"
                        >
                            <Link
                                v-if="users.links.prev"
                                :href="users.links.prev"
                                preserve-scroll
                                class="underline text-blue-500"
                            >
                                Previous
                            </Link>
                            <span v-else class="text-gray-400">Previous</span>

                            <span class="text-sm text-gray-600 dark:text-gray-400">
                                {{ users.meta.from }}&ndash;{{ users.meta.to }} of {{ users.meta.total }}
                            </span>

                            <Link
                                v-if="users.links.next"
                                :href="users.links.next"
                                preserve-scroll
                                class="underline text-blue-500"
                            >
                                Next
                            </Link>
                            <span v-else class="text-gray-400">Next</span>
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
