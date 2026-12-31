<script setup>
    /**
     * The figures this business nests on: steel price, saw kerf, labour, handling times and the rest.
     *
     * Moved here from the admin nesting-algorithm page, which still explains what each one buys and
     * now only reads them. Like the lead times above it, these belong to the business rather than to
     * the person reading the page, and any member may set them - see NestingSettingsController.
     */
    //General Imports
    import {computed, ref} from 'vue';
    import {useForm, usePage} from '@inertiajs/vue3';

    //Props
    const props = defineProps({
        //The dials: [{key, label, value, unit, blurb}] - see AdminNestingAlgorithmController::settings
        settings: Array,
        //Fingerprint of the stored figures, posted back so a stale save is refused
        settingsVersion: String,
        //The dials a merchant may carry its own figure for: [{key, label, unit, yardValue}]
        merchantCoefficients: Array,
        //Every supplier group, with what this business has said about it: [{value, label, overrides, fallbacks}]
        merchants: Array,
        //False for an account with no business behind it
        canEdit: Boolean,
    });

    //Form
    /*
     * The dials, editable.
     *
     * Seeded from the same list that renders them, so a coefficient added to the cost model turns
     * up here without this page being touched - and one the server will not accept cannot be
     * rendered as though it were editable.
     *
     * Saving is safe at any moment, which is the only reason this form can exist. A nest keeps the
     * figures it was run on (Services\NestingSettings), so changing one of these decides the next
     * nest and restates nothing already nested, already scrapped or already measured.
     */
    const settingsForm = useForm({
        //Which stored figures this form was drawn from - the server refuses a save made against stale ones
        settings_version: props.settingsVersion,
        ...Object.fromEntries(props.settings.map(setting => [setting.key, setting.value])),

        /*
         * The per-merchant figures, in the same form as the dials because they are saved by the same
         * press. Every merchant gets every key, filled with "" where it has no figure of its own -
         * a sparse object would mean binding an input to a property that does not exist yet, and
         * Vue cannot track one into existence.
         *
         * Bound as strings rather than numbers (no .number modifier on those inputs), which is what
         * keeps "" distinguishable from 0. v-model.number turns an emptied box into NaN or 0
         * depending on the browser, and 0 is a real answer here - some merchants genuinely pay
         * nothing for offcuts. The server reads "" as "no override" and 0 as nought.
         */
        cost_overrides: Object.fromEntries(props.merchants.map(merchant => [
            merchant.value,
            Object.fromEntries(props.merchantCoefficients.map(coefficient => [
                coefficient.key,
                merchant.overrides[coefficient.key] ?? "",
            ])),
        ])),
    });

    //Shorthand for the template, which reaches into this twice per input
    const overridesForm = computed(() => settingsForm.cost_overrides);

    /*
     * Which merchants are costed differently from the yard, whether because this business said so
     * or because the platform already carries figures for that merchant. Both count: the summary
     * is answering "does anything in here not follow the dials above", and a merchant the platform
     * has priced answers yes before anybody opens it.
     */
    const merchantsWithFigures = computed(() => props.merchants
        .filter(merchant => merchant.hasPlatformFigures
            || Object.values(merchant.overrides).some(value => value !== null))
        .map(merchant => merchant.label));

    /*
     * Open by default when there is something in it. A yard that buys only steel should not have to
     * read past a section that says nothing about it; one that has set a merchant's rate should not
     * have to go looking for it.
     */
    const showMerchants = ref(merchantsWithFigures.value.length > 0);

    /*
     * The errors that belong to the section rather than to one box - an unrecognised merchant, or a
     * coefficient a merchant does not get to decide. Laravel keys those on the parent.
     */
    const overridesError = computed(() => settingsForm.errors.cost_overrides
        ?? Object.entries(settingsForm.errors).find(([key]) => /^cost_overrides\.[A-Z_]+$/.test(key))?.[1]
        ?? null);

    function saveSettings(){
        settingsForm.patch(route('business.nesting.update'), {
            preserveScroll: true,
            /*
             * Re-baseline on what was saved. Without this the form keeps comparing against the
             * values the page loaded with, so a saved change still reads as unsaved and "Put them
             * back" would undo the save rather than the edit.
             */
            onSuccess: () => {
                settingsForm.settings_version = props.settingsVersion;
                settingsForm.defaults();
            },
        });
    }

    //Shared data
    //What the last save said, or what it refused - see NestingSettingsController
    const savedMessage = computed(() => usePage().props.flash?.nesting);

</script>

<template>
    <section class="mb-6 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
        <header class="border-b border-gray-200 bg-gray-50 px-4 py-3">
            <h2 class="text-sm font-semibold uppercase tracking-wide text-gray-700">
                The dials
            </h2>
            <p class="mt-1 text-xs leading-relaxed text-gray-600">
                Per business, and shared by everybody in it. Only the scrap threshold changes what physically happens in the yard &mdash;
                the rest change which plan gets chosen.
            </p>
            <!--
                Said on the page, not just in the code. The reason an admin can edit these at
                all is that a nest keeps the figures it was run on, so nothing already
                decided moves underneath them - and that is exactly the thing somebody about
                to change a steel price needs to be told before they change it.
            -->
            <p class="mt-1 text-xs leading-relaxed text-gray-600">
                Changing one decides the next nest. Everything already nested keeps the figures it
                was run on, so no past batch, scrap row or measurement is restated.
            </p>
        </header>

        <!-- Nothing to save to: the page fell back to an unsaved business carrying the defaults -->
        <p v-if="!canEdit" class="border-b border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800">
            These are the documented defaults, shown because this account has no business behind it.
            There is nothing to save them against.
        </p>

        <form @submit.prevent="saveSettings">
            <ul class="divide-y divide-gray-100">
                <li v-for="setting in settings" :key="setting.key" class="px-4 py-3 sm:flex sm:gap-4">
                    <div class="sm:w-56 sm:flex-none">
                        <label :for="'setting-' + setting.key" class="text-sm font-semibold text-gray-900">
                            {{ setting.label }}
                        </label>
                        <p class="mt-0.5 flex items-baseline gap-1">
                            <input
                                :id="'setting-' + setting.key"
                                v-model.number="settingsForm[setting.key]"
                                type="number"
                                step="any"
                                :disabled="!canEdit || settingsForm.processing"
                                class="w-28 rounded-md border-gray-300 text-lg font-bold tabular-nums text-gray-900 shadow-sm focus:border-blue-500 focus:ring-blue-500 disabled:bg-gray-100 disabled:text-gray-500"
                                :class="settingsForm.errors[setting.key] ? 'border-red-400' : ''"
                            />
                            <span v-if="setting.unit" class="text-xs text-gray-500">{{ setting.unit }}</span>
                        </p>
                        <code class="mt-0.5 block text-[11px] text-gray-400">{{ setting.key }}</code>
                        <p v-if="settingsForm.errors[setting.key]" class="mt-1 text-xs font-medium text-red-600">
                            {{ settingsForm.errors[setting.key] }}
                        </p>
                    </div>
                    <p class="mt-1 text-xs leading-relaxed text-gray-600 sm:mt-0">{{ setting.blurb }}</p>
                </li>
            </ul>

            <!--
                Where the yard's figures are not the whole story.

                Everything above is one number for the business, which is right for a yard
                that buys everything from one merchant. It was written for the timber the
                catalogue used to hold - bought from a timber merchant, nested by the metre
                exactly like a section, and priced at the steel rate with a scrap-merchant
                rebate on every drop that nobody ever paid. The timber went in October 2026;
                the same gap is open for purlins, and for anything else bought elsewhere.
            -->
            <section class="border-t border-gray-200">
                <button
                    type="button"
                    class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left hover:bg-gray-50"
                    @click="showMerchants = !showMerchants"
                >
                    <span>
                        <span class="text-sm font-semibold text-gray-900">What each merchant charges</span>
                        <span class="mt-0.5 block text-xs text-gray-600">
                            Five of the dials above can differ by supplier. An empty box uses
                            whatever its placeholder shows &mdash; the yard figure for most
                            merchants, something else where the material is not steel.
                        </span>
                    </span>

                    <span class="flex items-center gap-2 whitespace-nowrap">
                        <span
                            v-if="merchantsWithFigures.length"
                            class="rounded-full bg-blue-100 px-2 py-0.5 text-xs font-semibold text-blue-800"
                        >
                            {{ merchantsWithFigures.join(', ') }}
                        </span>
                        <span class="text-xs text-gray-400">{{ showMerchants ? 'Hide' : 'Show' }}</span>
                    </span>
                </button>

                <div v-if="showMerchants" class="border-t border-gray-100 px-4 py-3">
                    <p v-if="overridesError" class="mb-3 text-xs font-medium text-red-600">
                        {{ overridesError }}
                    </p>

                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead>
                                <tr class="text-left text-xs text-gray-500">
                                    <th scope="col" class="py-2 pr-4 font-normal">Merchant</th>
                                    <th
                                        v-for="coefficient in merchantCoefficients"
                                        :key="coefficient.key"
                                        scope="col"
                                        class="px-2 py-2 font-normal"
                                    >
                                        {{ coefficient.label }}
                                        <span class="block text-[11px] text-gray-400">{{ coefficient.unit }}</span>
                                    </th>
                                </tr>
                            </thead>

                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="merchant in merchants" :key="merchant.value">
                                    <th scope="row" class="py-2 pr-4 text-left text-sm font-medium text-gray-800">
                                        {{ merchant.label }}
                                        <!--
                                            This merchant already costs differently without
                                            anybody here typing anything. Said on the row,
                                            because an empty box that falls back to
                                            something other than the dial above would
                                            otherwise read as "same as steel".
                                        -->
                                        <span
                                            v-if="merchant.hasPlatformFigures"
                                            class="mt-0.5 block text-[11px] font-normal text-gray-500"
                                        >
                                            carries its own figures already
                                        </span>
                                    </th>

                                    <td
                                        v-for="coefficient in merchantCoefficients"
                                        :key="coefficient.key"
                                        class="px-2 py-2"
                                    >
                                        <!--
                                            The yard's own figure as the placeholder, because
                                            an empty box only means something if you can see
                                            what it falls back to. A typed 0 is a real answer
                                            and is kept - some merchants pay nothing for
                                            offcuts, and that has to beat the yard's rate
                                            rather than read as "not set".
                                        -->
                                        <input
                                            v-model="overridesForm[merchant.value][coefficient.key]"
                                            type="number"
                                            step="any"
                                            :placeholder="String(merchant.fallbacks[coefficient.key] ?? coefficient.yardValue)"
                                            :title="merchant.fallbacks[coefficient.key] === null
                                                ? 'Empty uses the yard figure, ' + coefficient.yardValue
                                                : 'Empty uses the platform figure for this merchant, ' + merchant.fallbacks[coefficient.key]"
                                            :disabled="!canEdit || settingsForm.processing"
                                            class="w-24 rounded-md border-gray-300 text-sm tabular-nums shadow-sm focus:border-blue-500 focus:ring-blue-500 disabled:bg-gray-100"
                                            :class="settingsForm.errors['cost_overrides.' + merchant.value + '.' + coefficient.key] ? 'border-red-400' : ''"
                                        />
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <p class="mt-3 text-xs leading-relaxed text-gray-600">
                        The labour rate and every handling duration are deliberately absent.
                        Those are the yard's - one crew, one wage - and a bundle of plate
                        is carried by the same people who carry a beam.
                    </p>
                </div>
            </section>

            <div v-if="canEdit" class="flex flex-wrap items-center gap-3 border-t border-gray-200 bg-gray-50 px-4 py-3">
                <button
                    type="submit"
                    :disabled="settingsForm.processing || !settingsForm.isDirty"
                    class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white transition-colors duration-200 hover:bg-blue-700 disabled:cursor-not-allowed disabled:bg-gray-300"
                >
                    {{ settingsForm.processing ? 'Saving…' : 'Save the dials' }}
                </button>

                <button
                    v-if="settingsForm.isDirty"
                    type="button"
                    class="text-sm font-medium text-gray-600 hover:text-gray-900"
                    @click="settingsForm.reset()"
                >
                    Put them back
                </button>

                <p v-if="settingsForm.errors.settings_version" class="text-xs font-medium text-red-700">
                    {{ settingsForm.errors.settings_version }}
                </p>

                <p v-if="savedMessage" class="text-xs font-medium text-emerald-700">
                    {{ savedMessage.message }}
                </p>
            </div>
        </form>
    </section>
</template>
