<script setup>
    /**
     * What happens next on a closed batch that is not behind, under its card.
     *
     * ActionRequiredFooter is the red/amber strip for a batch that has slipped and has something to
     * be done about it; WaitingToQuoteFooter is the green one on the open batch. This is the quiet
     * one for everything else, so that every closed card says what it is waiting for - including the
     * two where the answer is "nothing of yours": steel on a lorry, and steel in the rack.
     *
     * The words are read off the stage the pill shows, which is the last step the batch has passed.
     */
    //Props
    const props = defineProps({
        //QUOTING | QUOTED | ORDERING | ORDERED | DELIVERED | CUT
        stage: String,
    });

    const next = {
        QUOTING: 'Waiting for prices from every supplier',
        QUOTED: 'Every supplier has priced it. Place the orders',
        ORDERING: 'Finish ordering the outstanding material',
        ORDERED: 'Waiting for materials to arrive',
        DELIVERED: 'Materials have arrived. Cut them, then move this batch to done',
        CUT: 'Cutting is done. Move this batch to done when the job is finished',
    };
</script>

<template>
    <div
        v-if="next[stage]"
        class="flex flex-wrap items-center gap-x-2 gap-y-1 px-4 py-2.5 min-h-[3rem] text-sm text-[#0e3b4a] border-t-2 border-[#0e3b4a]/20 bg-gray-50"
    >
        <i class="fa-solid fa-arrow-right text-xs opacity-70"></i>
        <span class="font-semibold">Next: {{ next[stage] }}</span>
        <!-- The card's one action, at the right-hand end -->
        <div class="ml-auto"><slot /></div>
    </div>
</template>
