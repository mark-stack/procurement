<script setup>
    //General Imports
    import {Head, Link} from '@inertiajs/vue3';
    import {computed, ref} from 'vue';

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

    //Props
    const props = defineProps({
        business: Object,
        //$/hour, which every duration is priced at
        labourRate: Number,
        //[{key, title, intro, factors: [{sign: 'cost'|'credit', title, body, settings: [{key, label, value, unit}]}]}]
        sections: Array,
    });

    //Variables
    //Opens on the tab named in the url hash, so a link can point at one list
    const initial = typeof window !== 'undefined' ? window.location.hash.slice(1) : '';
    const activeKey = ref(props.sections.some(section => section.key === initial) ? initial : props.sections[0].key);
    const activeSection = computed(() => props.sections.find(section => section.key === activeKey.value));

    //Methods
    function formatRate(rate){
        return '$' + (Number.isInteger(rate) ? rate : rate.toFixed(2)) + '/hr';
    }

    function selectTab(key){
        activeKey.value = key;
        window.history.replaceState(null, '', '#' + key);
    }

    //Left and right move between tabs, as they do in a native tab list
    function moveTab(event, index){
        const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;

        if(step === 0){
            return;
        }

        event.preventDefault();
        const next = props.sections[(index + step + props.sections.length) % props.sections.length];
        selectTab(next.key);
        document.getElementById('tab-' + next.key)?.focus();
    }

    //A dollar unit leads the figure, anything else trails it: "$50/hour" reads better than "50 $/hour"
    function formatSetting(setting){
        const value = Number(setting.value);
        const shown = Number.isInteger(value) ? value.toLocaleString() : String(value);

        if(!setting.unit){
            return shown;
        }

        if(setting.unit.startsWith('$')){
            return `$${shown}${setting.unit.slice(1)}`;
        }

        //A duration says what it is priced at, so the money behind a minute is never a second lookup
        if(setting.unit.startsWith('min')){
            return `${shown} ${setting.unit} @ ${formatRate(props.labourRate)}`;
        }

        return `${shown} ${setting.unit}`;
    }
</script>

<template>
    <Head title="Economics" />

    <AuthenticatedLayout>
        <div class="mx-auto max-w-5xl px-4 pb-16 mt-8 sm:px-6 lg:px-8">
            <h1 class="text-3xl font-semibold text-gray-800">Economics</h1>
            <p class="mt-1 mb-8 max-w-3xl text-sm leading-relaxed text-gray-600">
                Every economic factor the nest weighs, and the setting each is priced by
                <template v-if="business.isUnsaved">(platform defaults).</template>
                <template v-else>for {{ business.name }}.</template>
                To see them drawn as curves and turn the dials, open the
                <Link :href="route('admin.nesting.algorithm', business.id ?? undefined)" class="font-semibold text-blue-700 underline">Nesting Algorithm</Link>
                page.
            </p>

            <div role="tablist" aria-label="Economics" class="flex gap-1 border-b border-gray-200">
                <button
                    v-for="(section, index) in sections"
                    :id="'tab-' + section.key"
                    :key="section.key"
                    type="button"
                    role="tab"
                    :aria-selected="activeKey === section.key"
                    :aria-controls="'panel-' + section.key"
                    :tabindex="activeKey === section.key ? 0 : -1"
                    class="px-4 py-2 -mb-px text-sm font-semibold border-b-2 transition-colors"
                    :class="activeKey === section.key ? 'border-blue-700 text-blue-800' : 'border-transparent text-gray-600 hover:text-gray-900 hover:border-gray-300'"
                    @click="selectTab(section.key)"
                    @keydown="moveTab($event, index)"
                >{{ section.title }}</button>
            </div>

            <section v-if="activeSection" :id="'panel-' + activeSection.key" role="tabpanel" :aria-labelledby="'tab-' + activeSection.key" tabindex="0">
                <p class="mt-4 mb-4 max-w-3xl text-sm leading-relaxed text-gray-600">{{ activeSection.intro }}</p>

                <div class="flex gap-6 pb-3 mb-1 text-sm font-semibold text-gray-700 border-b">
                    <span class="flex items-center gap-2">
                        <span class="flex items-center justify-center w-5 h-5 text-sm font-bold leading-none text-white bg-rose-600 rounded-full" aria-hidden="true">&minus;</span>
                        Counts against
                    </span>
                    <span class="flex items-center gap-2">
                        <span class="flex items-center justify-center w-5 h-5 text-sm font-bold leading-none text-white bg-emerald-700 rounded-full" aria-hidden="true">+</span>
                        Counts for
                    </span>
                </div>

                <ul class="divide-y">
                    <li v-for="factor in activeSection.factors" :key="factor.title" class="flex gap-4 py-4">
                        <span
                            class="flex items-center justify-center w-7 h-7 mt-0.5 text-lg font-bold leading-none text-white rounded-full shrink-0"
                            :class="factor.sign === 'credit' ? 'bg-emerald-700' : 'bg-rose-600'"
                            :aria-label="factor.sign === 'credit' ? 'Counts for' : 'Counts against'"
                        >{{ factor.sign === 'credit' ? '+' : '\u2212' }}</span>

                        <div class="min-w-0">
                            <h3 class="font-semibold text-gray-900">{{ factor.title }}</h3>
                            <p class="mt-1 max-w-3xl text-sm leading-relaxed text-gray-700">{{ factor.body }}</p>

                            <ul v-if="factor.settings.length" class="flex flex-wrap gap-2 mt-2">
                                <li
                                    v-for="setting in factor.settings"
                                    :key="setting.key"
                                    class="px-2 py-0.5 text-xs text-gray-700 bg-gray-100 border border-gray-200 rounded-full"
                                >
                                    {{ setting.label }}: <strong class="font-semibold text-gray-900">{{ formatSetting(setting) }}</strong>
                                </li>
                            </ul>
                        </div>
                    </li>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
