<script setup>
import { ref } from 'vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/Buttons/PrimaryButton.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, useForm } from '@inertiajs/vue3';

const useRecovery = ref(false);

const form = useForm({
    code: '',
    recovery_code: '',
});

const submit = () => {
    form.post(route('two-factor.verify'), {
        onFinish: () => form.reset(),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Two-factor authentication" />

        <div class="mb-4 text-sm text-gray-600">
            <template v-if="!useRecovery">
                Enter the six-digit code from your authenticator app.
            </template>
            <template v-else>
                Enter one of your recovery codes. Each can be used once.
            </template>
        </div>

        <form @submit.prevent="submit">
            <div v-if="!useRecovery">
                <InputLabel for="code" value="Code" />
                <TextInput
                    id="code"
                    type="text"
                    inputmode="numeric"
                    class="mt-1 block w-full"
                    v-model="form.code"
                    required
                    autofocus
                    autocomplete="one-time-code"
                />
            </div>
            <div v-else>
                <InputLabel for="recovery_code" value="Recovery code" />
                <TextInput
                    id="recovery_code"
                    type="text"
                    class="mt-1 block w-full"
                    v-model="form.recovery_code"
                    required
                    autofocus
                    autocomplete="off"
                />
            </div>
            <InputError class="mt-2" :message="form.errors.code" />

            <div class="mt-4 flex items-center justify-between">
                <button
                    type="button"
                    class="text-sm text-gray-600 underline hover:text-gray-900"
                    @click="useRecovery = !useRecovery; form.reset()"
                >
                    {{ useRecovery ? 'Use an authenticator code' : 'Use a recovery code' }}
                </button>

                <PrimaryButton :class="{ 'opacity-25': form.processing }" :disabled="form.processing">
                    Verify
                </PrimaryButton>
            </div>
        </form>
    </GuestLayout>
</template>
