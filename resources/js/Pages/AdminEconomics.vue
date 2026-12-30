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
        //{racks: [{label, count}], rows: [{section, kgPerM, cells: [{economic, line, never, value, cost}]}]}
        binLine: Object,
        //{section, kgPerM, racks: [{label, count, line, points: [{length, kg, steel, share, kept, payout, storing, retrieving}]}]}
        scale: Object,
        //[{key, title, intro, groupTitles, factors: [{sign: 'cost'|'credit', title, body, settings: [{key, label, value, unit}]}]}]
        sections: Array,
    });

    //Variables
    //Opens on the tab named in the url hash, so a link can point at one list
    //#remnants was the one remnant tab before it was split into two decisions
    const hash = typeof window !== 'undefined' ? window.location.hash.slice(1) : '';
    const initial = hash === 'remnants' ? 'scrap-or-store' : hash;
    const activeKey = ref(props.sections.some(section => section.key === initial) ? initial : props.sections[0].key);
    const activeSection = computed(() => props.sections.find(section => section.key === activeKey.value));

    //The scales: one section weighed at the length on the slider, under the rack state picked
    const scaleRack = ref(0);
    const scaleLength = ref(2000);
    const scalePoint = computed(() => props.scale.racks[scaleRack.value].points.find(point => point.length === Number(scaleLength.value)));
    const scaleLine = computed(() => props.scale.racks[scaleRack.value].line);
    const scaleKeeping = computed(() => scalePoint.value.kept - scalePoint.value.payout);
    const scaleCost = computed(() => scalePoint.value.storing + scalePoint.value.retrieving);
    const scaleKeeps = computed(() => scaleKeeping.value > scaleCost.value);
    //Heavier pan sinks; tilt eases with how lopsided it is, and stops at 12 degrees. Left down is anticlockwise.
    const scaleTilt = computed(() => {
        const heavier = Math.max(scaleKeeping.value, scaleCost.value, 0.01);

        return Math.max(-12, Math.min(12, -12 * (scaleKeeping.value - scaleCost.value) / heavier));
    });

    //Methods
    //Remnant factors come in groups, titled by the section; the nesting list has none, so it shows no headings
    function groupHeading(section, index){
        const group = section.factors[index].group;

        return group && group !== section.factors[index - 1]?.group ? section.groupTitles?.[group] : null;
    }

    function money(amount){
        return '$' + Number(amount).toFixed(2);
    }

    function mm(length){
        return Number(length).toLocaleString() + 'mm';
    }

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

                <div v-if="activeSection.key === 'scrap-or-store'" class="mb-8">
                    <h2 class="text-lg font-semibold text-gray-900">How the line is worked out</h2>
                    <p class="mt-2 max-w-3xl text-sm leading-relaxed text-gray-700">Compare its <strong>keeping value</strong> (steel value at the steel price, times the length utility factor, the share a remnant of that length keeps, less what the scrap bin would pay for it) with <strong>cost to keep</strong> (storing and later retrieving it, multiplied by how crowded the rack is).</p>
                    <div class="max-w-3xl p-4 mt-4 mb-2 border border-gray-200 rounded-lg bg-gray-50">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h3 class="text-sm font-semibold text-gray-900">{{ scale.section }} ({{ scale.kgPerM }}kg/m), weighed at {{ mm(scaleLength) }}</h3>
                            <div class="flex flex-wrap gap-2" role="group" aria-label="Rack state">
                                <button
                                    v-for="(rack, index) in scale.racks"
                                    :key="rack.label"
                                    type="button"
                                    class="px-3 py-1 text-xs font-semibold border rounded-full"
                                    :class="scaleRack === index ? 'bg-gray-900 text-white border-gray-900' : 'bg-white text-gray-700 border-gray-300'"
                                    :aria-pressed="scaleRack === index"
                                    @click="scaleRack = index"
                                >{{ rack.label }}</button>
                            </div>
                        </div>

                        <div class="relative mx-auto mt-4 h-72 max-w-xl" :style="{'--tilt': scaleTilt + 'deg', '--untilt': -scaleTilt + 'deg'}">
                            <div class="absolute left-1/2 top-9 w-1.5 h-60 -translate-x-1/2 bg-gray-700"></div>
                            <div class="absolute left-1/2 bottom-0 w-24 h-2.5 -translate-x-1/2 rounded bg-gray-700"></div>

                            <div
                                class="absolute left-1/2 top-0 z-10 px-4 py-0.5 text-sm font-bold text-white -translate-x-1/2 rounded-full whitespace-nowrap"
                                :class="scaleKeeps ? 'bg-emerald-700' : 'bg-rose-600'"
                                aria-live="polite"
                            >{{ scaleKeeps ? 'Keep' : 'Bin' }}</div>

                            <div class="absolute top-12 left-[20%] right-[20%] h-1.5 rounded bg-gray-700 transition-transform duration-300" style="transform: rotate(var(--tilt))">
                                <!-- Left pan: keeping value -->
                                <div class="absolute left-0 w-40 sm:w-48 transition-transform duration-300 top-0.5 -translate-x-1/2" style="transform-origin: top center; transform: translateX(-50%) rotate(var(--untilt))">
                                    <div class="w-20 h-8 mx-auto border-x border-t border-gray-500 rounded-t-full"></div>
                                    <div class="p-2.5 text-xs bg-white border-2 border-emerald-700 rounded-b-xl">
                                        <div class="mb-1.5 font-bold tracking-wide text-center text-emerald-800 uppercase">Keeping value</div>
                                        <div class="flex justify-between"><span>Steel value</span><span>{{ money(scalePoint.steel) }}</span></div>
                                        <div class="flex justify-between"><span>× kept ({{ (scalePoint.share * 100).toFixed(1) }}%)</span><span>{{ money(scalePoint.kept) }}</span></div>
                                        <div class="flex justify-between"><span>Less scrap payout</span><span>&minus;{{ money(scalePoint.payout) }}</span></div>
                                        <div class="flex justify-between pt-1.5 mt-1.5 font-bold border-t border-gray-300 text-emerald-800"><span>Total</span><span>{{ money(scaleKeeping) }}</span></div>
                                    </div>
                                </div>
                                <!-- Right pan: cost to keep -->
                                <div class="absolute right-0 w-40 sm:w-48 transition-transform duration-300 top-0.5 translate-x-1/2" style="transform-origin: top center; transform: translateX(50%) rotate(var(--untilt))">
                                    <div class="w-20 h-8 mx-auto border-x border-t border-gray-500 rounded-t-full"></div>
                                    <div class="p-2.5 text-xs bg-white border-2 border-rose-600 rounded-b-xl">
                                        <div class="mb-1.5 font-bold tracking-wide text-center text-rose-700 uppercase">Cost to keep</div>
                                        <div class="flex justify-between"><span>Storing it</span><span>{{ money(scalePoint.storing) }}</span></div>
                                        <div class="flex justify-between"><span>Retrieving it</span><span>{{ money(scalePoint.retrieving) }}</span></div>
                                        <div class="flex justify-between pt-1.5 mt-1.5 font-bold border-t border-gray-300 text-rose-700"><span>Total</span><span>{{ money(scaleCost) }}</span></div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <label class="block mt-3 text-sm text-gray-700">
                            <span class="flex justify-between"><span>Length of leftover</span><strong>{{ mm(scaleLength) }}</strong></span>
                            <input v-model="scaleLength" type="range" min="1000" max="10000" step="100" class="w-full mt-1 accent-gray-800" aria-label="Length of leftover in millimetres">
                        </label>
                        <p class="mt-2 text-xs text-gray-600">
                            The line for this section at this rack state is {{ mm(scaleLine) }}: {{ scaleLength >= scaleLine ? 'a leftover this long goes on the rack.' : 'anything shorter goes in the bin.' }}
                            Crowding is already in the cost to keep.
                        </p>
                    </div>

                    <p class="mt-2 max-w-3xl text-sm leading-relaxed text-gray-600">
                        Heavier steel is worth more per metre but takes longer to shift, and a fuller rack makes every piece dearer to keep, so the line rises with the rack. Each cell is the line a nest applies; the second row shows the two dollar figures at the point they cross.
                    </p>

                    <div class="mt-4 overflow-x-auto">
                        <table class="w-full text-sm text-left border border-gray-200">
                            <thead class="bg-gray-50 text-gray-700">
                                <tr>
                                    <th class="px-3 py-2 font-semibold">Section</th>
                                    <th v-for="rack in binLine.racks" :key="rack.label" class="px-3 py-2 font-semibold">{{ rack.label }}</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y">
                                <tr v-for="row in binLine.rows" :key="row.section" class="align-top">
                                    <th class="px-3 py-2 font-semibold text-gray-900">{{ row.section }}<span class="block text-xs font-normal text-gray-500">{{ row.kgPerM }} kg/m</span></th>
                                    <td v-for="(cell, index) in row.cells" :key="index" class="px-3 py-2">
                                        <template v-if="cell.never">
                                            <strong class="text-gray-900">Never racked</strong>
                                            <span class="block text-xs text-gray-500">No length pays for its keep</span>
                                        </template>
                                        <template v-else>
                                            <strong class="text-gray-900">{{ mm(cell.line) }}</strong>
                                            <span v-if="cell.line > cell.economic" class="block text-xs text-gray-500">Held up by the scrap threshold; the economics alone say {{ mm(cell.economic) }}</span>
                                            <span class="block text-xs text-gray-500">keeping value {{ money(cell.value) }} vs {{ money(cell.cost) }} cost to keep</span>
                                        </template>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <ul class="divide-y">
                    <template v-for="(factor, index) in activeSection.factors" :key="factor.title">
                    <li v-if="groupHeading(activeSection, index)" class="pt-5 pb-1 text-xs font-semibold tracking-wide text-gray-500 uppercase">{{ groupHeading(activeSection, index) }}</li>
                    <li class="flex gap-4 py-4">
                        <span
                            class="flex items-center justify-center w-7 h-7 mt-0.5 text-lg font-bold leading-none text-white rounded-full shrink-0"
                            :class="factor.sign === 'credit' ? 'bg-emerald-700' : factor.sign === 'none' ? 'bg-gray-300' : 'bg-rose-600'"
                            :aria-label="factor.sign === 'credit' ? 'Counts for' : factor.sign === 'none' ? 'Not a direct input' : 'Counts against'"
                        >{{ factor.sign === 'credit' ? '+' : factor.sign === 'none' ? '' : '\u2212' }}</span>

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
                    </template>
                </ul>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
