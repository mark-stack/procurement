<script setup>
    /**
     * Asked once of every business before it can use the app: which sections does the workshop hold,
     * and at what lengths. Those lengths are left off the material order. A workshop that holds nothing
     * says so with its own button, so an empty list is never mistaken for an unanswered question.
     */
    import {Head, useForm} from '@inertiajs/vue3';
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
    import WorkshopStockForm from '@/Pages/Profile/Partials/WorkshopStockForm.vue';
    import InputError from '@/Components/InputError.vue';
    import PrimaryButton from '@/Components/Buttons/PrimaryButton.vue';

    const props = defineProps({
        workshopStock: {type: Object, required: true},
    });

    const form = useForm({none: false});

    const hasStock = () => props.workshopStock.held.length > 0;

    const finish = none => {
        form.none = none;
        form.post(route('workshop.stock.complete'));
    };
</script>

<template>
    <Head title="Workshop stock" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="max-w-3xl mx-auto space-y-6 sm:px-6 lg:px-8">
                <div class="bg-white p-4 shadow sm:rounded-lg sm:p-8">
                    <h1 class="text-xl font-semibold text-gray-900">Before you start: what does your workshop stock?</h1>
                    <p class="mt-2 text-sm text-gray-600">
                        If you keep lengths of steel on your own shelves, add them here and they will be left off your
                        material orders. If you run lean and buy everything for each job, say so below. You can change
                        this any time from your profile.
                    </p>

                    <WorkshopStockForm
                        class="mt-6"
                        :held="workshopStock.held"
                        :options="workshopStock.options"
                        :can-edit="true"
                    />

                    <div class="mt-8 flex flex-wrap items-center gap-3 border-t border-gray-200 pt-6">
                        <PrimaryButton v-if="hasStock()" :disabled="form.processing" @click="finish(false)">
                            Continue with these
                        </PrimaryButton>
                        <PrimaryButton v-else :disabled="form.processing" @click="finish(true)">
                            We stock nothing — continue
                        </PrimaryButton>
                    </div>
                    <InputError class="mt-2" :message="form.errors.none" />
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
