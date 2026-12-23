<script setup>
    //General Imports
    import {Head} from '@inertiajs/vue3';
    import {computed} from "vue";
    import LandingNav from "@/Components/Nav/LandingNav.vue";
    import Nesting from "@/Components/Nesting/Nesting.vue";

    //Component Imports
    //

    //Props
    const props = defineProps({
        sampleNestingData: Object,
    });

    //Form


    //Shared data
    //...

    //Variables
    //The example's own first supplier group, or null when there is nothing nested to show
    const firstSupplierGroup = computed(() => Object.keys(props.sampleNestingData?.piecesGroupedBySupplierGroup?.assigned ?? {})[0] ?? null);

    //Read off the nest so the heading can only describe what is drawn under it
    const projectCount = computed(() => props.sampleNestingData?.projectsReadyForBatching?.data?.length ?? 0);
    const materialLabels = computed(() => {
        const labels = Object.values(props.sampleNestingData?.piecesGroupedBySupplierGroup?.assigned ?? {})
            .flat()
            .filter(piece => piece.algo === "METERAGE")
            .map(piece => piece.product_derived_label);

        return [...new Set(labels)].join(", ");
    });
    //Shared Methods
    //...

    //Methods
    //
</script>

<template>
    <Head title="Steel Nesting">
        <meta head-key="description" name="description" content="See the nesting algorithm work on a real example: one steel section nested across several projects and the offcuts already on the rack, with every integrity check shown." />
    </Head>

    <!-- Nav -->
    <LandingNav/>

    <div class="px-4 py-16 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
        <div class="max-w-5xl mb-10 md:mx-auto sm:text-center md:mb-12">
            <h2 class="max-w-5xl mb-6 font-sans text-3xl font-bold leading-none tracking-tight text-gray-900 sm:text-4xl md:mx-auto">
                <template v-if="sampleNestingData && firstSupplierGroup">
                    Example nesting {{materialLabels}} across {{projectCount}} {{projectCount === 1 ? 'project' : 'projects'}}
                </template>
                <template v-else>Example nesting</template>
            </h2>
        </div>



        <p v-if="!sampleNestingData || !firstSupplierGroup" class="text-center text-gray-600">
            The worked example is not available right now. Please check back shortly.
        </p>

        <template v-else>
            <div class="px-4 py-8 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8">
                <div class="grid gap-3 grid-cols-2">

                    <div
                        v-for="check in sampleNestingData.checks ?? []"
                        :key="check.description"
                        class="flex gap-x-2"
                    >
                        <i
                            :class="check.result ? 'fa-solid fa-check bg-teal-accent-400' : 'fa-solid fa-xmark bg-orange-400'"
                            class="flex items-center justify-center text-lg rounded-full w-6 h-6"
                        ></i>
                        <span class="font-semibold">{{check.description}}{{check.number !== null ? (' ('+check.number+check.suffix+')') : ''}}</span>
                    </div>
                </div>
            </div>
            <Nesting
                :width="900"
                :projectsReadyForBatching="sampleNestingData.projectsReadyForBatching"
                :lettersProjectArray="sampleNestingData.lettersProjectArray"
                :usage="sampleNestingData.usage"
                :piecesGroupedBySupplierGroup="sampleNestingData.piecesGroupedBySupplierGroup"
                :currentSupplierGroup="firstSupplierGroup"
            />
        </template>
    </div>
</template>

<style scoped>

</style>
