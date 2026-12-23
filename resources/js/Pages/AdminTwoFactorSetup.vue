<script setup>
    import {Head, useForm, router} from '@inertiajs/vue3';
    import {ref, watchEffect} from 'vue';
    import QRCode from 'qrcode';
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
    import InputError from '@/Components/InputError.vue';
    import InputLabel from '@/Components/InputLabel.vue';
    import PrimaryButton from '@/Components/Buttons/PrimaryButton.vue';
    import TextInput from '@/Components/TextInput.vue';

    const props = defineProps({
        enabled: Boolean,
        //Only while setting up. The key to type into an authenticator app, and the same thing as a link
        secret: String,
        uri: String,
        //Only on the one response after they were made - they are not kept anywhere readable
        recoveryCodes: Array,
        recoveryCodesLeft: Number,
    });

    const form = useForm({code: ''});

    /*
     * Drawn in the browser from the link already on the page, as an SVG data URL, so nothing about
     * the secret goes anywhere it was not already going. If drawing fails the typed key beneath it
     * still works.
     */
    const qr = ref(null);
    watchEffect(async () => {
        qr.value = null;
        if (props.uri) {
            try {
                qr.value = await QRCode.toDataURL(props.uri, {margin: 1, width: 192, errorCorrectionLevel: 'M'});
            } catch (e) {
                qr.value = null;
            }
        }
    });

    const confirm = () => form.post(route('admin.two-factor.confirm'), {onFinish: () => form.reset()});

    const regenerate = () => {
        if (window.confirm('Replace your recovery codes? The old ones stop working.')) {
            router.post(route('admin.two-factor.recovery-codes'));
        }
    };
</script>

<template>
    <Head title="Two-factor authentication" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-2xl p-6">
            <h1 class="mb-4 text-xl font-bold">Two-factor authentication</h1>

            <div v-if="recoveryCodes" class="mb-6 border-2 border-gray-800 bg-yellow-50 p-4">
                <p class="mb-2 text-sm font-semibold">Save these recovery codes now. They are shown once.</p>
                <p class="mb-3 text-sm text-gray-700">
                    Each works once, in place of a code from the app, if you lose your phone.
                </p>
                <ul class="font-mono text-sm">
                    <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                </ul>
            </div>

            <template v-if="!enabled">
                <p class="mb-4 text-sm text-gray-700">
                    The admin area needs a code from an authenticator app as well as your password.
                    In your authenticator app (1Password, Google Authenticator, Authy), add an account by
                    scanning this code, or by entering the key below it:
                </p>

                <img
                    v-if="qr"
                    :src="qr"
                    alt="QR code for your authenticator app"
                    class="mb-4 h-48 w-48 border-2 border-gray-800"
                />

                <p class="mb-2 break-all border-2 border-gray-800 bg-gray-50 p-3 font-mono text-lg">{{ secret }}</p>
                <p class="mb-6 text-xs text-gray-500">
                    Time-based, six digits. Or open
                    <a :href="uri" class="underline">the setup link</a> on a device that has the app.
                </p>

                <form @submit.prevent="confirm">
                    <InputLabel for="code" value="Then enter the code the app shows" />
                    <TextInput
                        id="code"
                        type="text"
                        inputmode="numeric"
                        class="mt-1 block w-full"
                        v-model="form.code"
                        required
                        autocomplete="one-time-code"
                    />
                    <InputError class="mt-2" :message="form.errors.code" />

                    <div class="mt-4 flex justify-end">
                        <PrimaryButton :disabled="form.processing">Turn on two-factor</PrimaryButton>
                    </div>
                </form>
            </template>

            <template v-else>
                <p class="mb-4 text-sm text-gray-700">
                    Two-factor is on. You have {{ recoveryCodesLeft }} recovery
                    {{ recoveryCodesLeft === 1 ? 'code' : 'codes' }} left.
                </p>
                <button type="button" class="text-sm underline" @click="regenerate">Replace recovery codes</button>
            </template>
        </div>
    </AuthenticatedLayout>
</template>
