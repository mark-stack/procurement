<script setup>
    import {computed} from "vue";

    const props = defineProps({
        //From useImportProgress()
        progress: {type: Object, required: true},
    });

    const STAGES = [
        {key: "reading", label: "Reading your spreadsheet"},
        {key: "learning", label: "Learning this new layout"},
        {key: "importing", label: "Importing materials"},
        {key: "finishing", label: "Finishing up"},
    ];

    const learning = computed(() => props.progress.seen.includes("learning"));

    //Learning only shows if it happened
    const visible = computed(() => STAGES.filter(stage => stage.key !== "learning" || learning.value));

    function stateOf(key){
        const order = STAGES.map(stage => stage.key);
        const current = order.indexOf(props.progress.stage ?? "reading");
        const index = order.indexOf(key);

        return index < current ? "done" : (index === current ? "active" : "pending");
    }
</script>

<template>
    <ul class="text-left text-base space-y-1.5" aria-label="Import progress">
        <li
            v-for="stage in visible"
            :key="stage.key"
            class="flex items-center gap-2"
            :class="stateOf(stage.key) === 'pending' ? 'text-gray-400' : (stateOf(stage.key) === 'active' ? 'text-gray-900 dark:text-gray-100 font-medium' : 'text-gray-500')"
        >
            <span class="inline-flex w-5 justify-center" aria-hidden="true">
                <span v-if="stateOf(stage.key) === 'done'" class="text-green-600">&#10003;</span>
                <span v-else-if="stateOf(stage.key) === 'active'" class="w-2.5 h-2.5 rounded-full bg-blue-500 animate-pulse"></span>
                <span v-else class="w-2 h-2 rounded-full bg-gray-300"></span>
            </span>
            <span>
                {{ stage.label }}<span v-if="stateOf(stage.key) === 'active' && progress.detail" class="text-sm text-gray-500"> &middot; {{ progress.detail }}</span>
            </span>
        </li>
    </ul>
    <span class="block text-sm text-gray-500">
        {{ learning ? "Learning a new layout can take a minute or two." : "Most lists take a few seconds." }}
        You can leave this open.
    </span>
</template>
