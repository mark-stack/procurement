<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import ImpersonationBanner from '@/Components/ImpersonationBanner.vue';
import { Head, Link } from '@inertiajs/vue3';

defineProps({
    domain: String,
    rejected: Boolean,
});
</script>

<template>
    <ImpersonationBanner/>

    <GuestLayout>
        <Head title="Waiting for approval" />

        <div v-if="!rejected" class="mb-4 text-sm text-gray-600">
            Your email is confirmed. Someone from your company already uses this application, so before
            you are added to their account we check that <strong>{{ domain }}</strong> is your company's
            own email domain. That is a quick manual check and nothing you need to do &mdash; sign in
            again later and you will be taken straight in once it is done.
        </div>

        <div v-else class="mb-4 text-sm text-gray-600">
            We could not confirm that <strong>{{ domain }}</strong> is a company email domain, so your
            account has not been added to anyone's business. If that is wrong, reply to the email we sent
            you, or register again with your work email address.
        </div>

        <div class="mt-4 flex items-center justify-end">
            <Link :href="route('logout')" method="post" as="button"
                  class="rounded-md text-sm text-gray-600 underline hover:text-gray-900">
                Log Out
            </Link>
        </div>
    </GuestLayout>
</template>
