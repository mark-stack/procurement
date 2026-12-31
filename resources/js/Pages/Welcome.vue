<script setup>
    //General Imports
    import {Head, Link, usePage} from '@inertiajs/vue3';
    import {computed, onMounted, reactive, ref} from "vue";

    //Component Imports
    import SavingsCalculator from "@/Components/SavingsCalculator.vue";
    import LandingNav from "@/Components/Nav/LandingNav.vue";
    import CadLogosBanner from "@/Components/CadLogosBanner.vue";

    //Shared Imports
    import useSavings from "@/Shared/useSavings.js";

    //Props
    const props = defineProps({
        //config('billing.trial_days') - what a signup will actually be granted
        trialDays: Number,
    });

    //Form
    //...

    //Shared data
    const user = usePage().props.auth.user;
    const loginAvailable = computed(() => usePage().props.loginAvailable);

    //Variables
    /*
     * How the trial is described everywhere on this page, derived from the length the application
     * will actually grant rather than typed in beside it. A whole number of 30-day months reads as
     * months because that is how it is sold; anything else is quoted in days rather than rounded
     * into a claim the app will not honour.
     */
    const trialLabel = computed(() => {
        const days = props.trialDays ?? 60;

        if (days % 30 === 0) {
            const months = days / 30;

            return `${months} Month${months > 1 ? 's' : ''}`;
        }

        return `${days} Day${days > 1 ? 's' : ''}`;
    });

    const savings_period_years = 1;
    const fullPriceMultiYear = 10000;
    /*
     * How many years that up front figure buys. Null until the multi-year plan is a real product
     * with a decided term - a lump sum is not a price until you know what it covers, and useSavings
     * hides the ROI and the monthly comparison rather than print a figure that guessed. Set this at
     * the same time as the price above, never separately.
     */
    const multiYearTermYears = null;
    const fullPriceAnnual = 2900;
    const fullPriceMonthly = 200;
    const fullPriceWeekly = 39;
    const firstYearDiscount = 0;
    const whichPlan = "MONTHLY"; //"MONTHLY","ANNUAL", "WEEKLY", "MULTI_YEAR"

    //Both calculators on the page share these, so the hero figure and the one further down agree
    const calculatorInputs = reactive({
        annualRevenueMillions:5,
        /*
         * How many points of yield nesting adds, as a share of what the shop buys, and the number the
         * hero figure is struck on. Four, in the 3-6 the slider allows: cautious, so the
         * headline is one a shop can beat rather than one it has to hit.
         *
         * THE HEADLINE READS THIS. Every piece of copy that states the claim takes it from here, so
         * dragging the slider moves all of them together and the page cannot end up asserting one
         * figure above a dollar saving worked out from another.
         */
        yieldIncreasePct:4,
    });

    const plan = {
        years: savings_period_years,
        whichPlan,
        fullPriceMultiYear,
        multiYearTermYears,
        fullPriceAnnual,
        fullPriceMonthly,
        fullPriceWeekly,
        firstYearDiscount,
    };


    //Shared Methods
    const {
        nestedYieldPct,
        savingsDisplay,
        termDisplay,
        costPerMonth,
    } = useSavings(calculatorInputs, plan);

    /*
        The cost model section below. Kept as data rather than markup because it is a list that will
        grow - every figure here is a real coefficient out of App\Services\NestingCostModel, and the
        defaults quoted are that class's DEFAULTS, which are also the businesses table column defaults.
    */
    const economicFactors = [
        {
            sign: "-",
            title: "Steel bought",
            body: "Millimetres become kilograms through the section's mass per metre, then dollars through your steel price. The only line you actually pay money out on.",
        },
        {
            sign: "-",
            title: "Steel destroyed",
            body: "Any offcut shorter than your scrap threshold goes in the bin, wherever it came from. The steel is gone, so it is counted against the plan.",
        },
        {
            sign: "+",
            title: "Scrap recovered",
            body: "The merchant weighs the binned steel in, so it is credited back at your scrap recovery rate. Binning a bad remnant costs about seven eighths of the steel, not all of it.",
        },
        {
            sign: "-",
            title: "Saw kerf",
            body: "Costed as material, with no scrap credit. Swarf mixed with coolant is not something anyone buys back.",
        },
        {
            sign: "-",
            title: "Offcut value given up",
            body: "Drawing a length off the rack spends what it was worth. Cutting a 2,000mm stub down to 1,500mm gives up very little; taking the same 500mm off a 9,000mm length gives up a great deal.",
        },
        {
            sign: "+",
            title: "Offcut value banked",
            body: "Whatever the new offcut is worth goes back on the rack and is credited to the plan, which is why leaving a long, useful length behind can beat binning it.",
        },
        {
            sign: "-",
            title: "Every saw cut",
            body: "A base time plus time that scales with mass per metre, how much section the blade has to get through. A cut is a cut whatever the length of the piece.",
        },
        {
            sign: "-",
            title: "Fetching an offcut",
            body: "Finding it in the rack, reading its mark and getting it to the saw. Scales with the weight of the piece being moved. Counted when an offcut goes on the rack and credited back when it is drawn.",
        },
        {
            sign: "-",
            title: "Handling a new bar",
            body: "Off the lift and over to the saw. A 6m angle is carried; a 12m 500UB at over a tonne is a crane, slings and a second person.",
        },
        {
            sign: "-",
            title: "Keeping an offcut on the rack",
            body: "Every offcut you keep has to be shifted out of the way on every future job, and fetched again when it is finally used or scrapped. Charged when an offcut goes on the rack.",
        },
        {
            sign: "+",
            title: "Retiring a stub for good",
            body: "Consuming a stub outright retires its mark, and the storing and retrieval it would have cost is credited back.",
        },
    ];

    /*
     * The balance: a light angle at 1,500mm and a heavy beam at 2,500mm, at the platform defaults
     * ($2,000/t steel, $50/h labour, 13% scrap recovery, 1,000mm scrap threshold, an empty rack). Every
     * dollar figure is read off Services\NestingCostModel - mmToCost(), inventoryValueMm() and
     * offcutRackMinutes() - with kg/m from the catalogue, not typed from memory, so if a default or a
     * catalogue mass moves these have to be re-read:
     *
     *   50x50x3 EA (2.31kg/m)  1,500mm  steel $6.93    banked $0.89    rack labour $3.39  bin pays $0.90   floor 4,060mm
     *   530UB82 (82kg/m)       2,500mm  steel $410.00  banked $90.84   rack labour $6.75  bin pays $53.30  floor 1,700mm
     *
     * The floor is worthRackingFromMm(): the shortest piece of that section worth racking, once what the bin
     * would pay for the same steel is set against the banked value as well as the labour. The angle's piece is
     * under its floor and the beam's is over its own, which is the whole point - opposite verdicts.
     */
    const scaleCases = [
        {
            key: "scrap",
            label: "1,500mm of 50x3 EA",
            decision: "Scrap",
            tilt: -9,
            deductions: [
                {label: "Storing it (3.5kg)", amount: "$0.01"},
                {label: "Retrieving it (3.5kg)", amount: "$3.38"},
                {label: "Bin payout given up", amount: "$0.90"},
            ],
            credits: [{label: "Offcut value banked", detail: "$6.93 of steel × 12.8% kept", amount: "$0.89"}],
            deductionTotal: "$4.29",
            creditTotal: "$0.89",
            note: "1,500mm of 50x50x3 angle is 3.5kg, $6.93 of steel. Banked it is worth $0.89, which doesn't cover the $3.39 of labour to store and later fetch it, let alone the $0.90 the bin would pay. Binned, the rack stays clear.",
        },
        {
            key: "keep",
            label: "2,500mm of 530UB82",
            decision: "Keep",
            tilt: 9,
            deductions: [
                {label: "Storing it (205kg)", amount: "$0.85"},
                {label: "Retrieving it (205kg)", amount: "$5.90"},
                {label: "Bin payout given up", amount: "$53.30"},
            ],
            credits: [{label: "Offcut value banked", detail: "$410.00 of steel × 22.2% kept", amount: "$90.84"}],
            deductionTotal: "$60.05",
            creditTotal: "$90.84",
            note: "2,500mm of 530UB82 is 205kg, $410.00 of steel. Banked, it is worth $90.84 on the rack, against $6.75 of labour to look after it and the $53.30 the bin would pay, so it stays. A piece of light angle goes in the bin at far longer than that.",
        },
    ];

    const activeScale = ref("scrap");
    const scaleSettled = ref(false);
    const scaleCase = computed(() => scaleCases.find(item => item.key === activeScale.value));
    //Starts level and tips once mounted, so the beam visibly settles rather than arriving already tilted
    const scaleTilt = computed(() => scaleSettled.value ? scaleCase.value.tilt : 0);

    onMounted(() => requestAnimationFrame(() => { scaleSettled.value = true; }));

    const costModelRules = [
        {
            title: "A cut you don't get is not a saving",
            body: "A cut that no bar or offcut can hold carries a penalty no amount of material or labour can buy its way past. Every piece gets made first; cost decides between the plans that manage it.",
        },
        {
            title: "No cliff at the scrap threshold",
            body: "Score a banked offcut at full value and a 1,001mm offcut is free while a 999mm one is a write-off. A thousand iterations will find that line every time and fill your rack with metre-long stubs. Value rises on a curve instead, so an offcut that clears the threshold by a millimetre is worth almost nothing.",
        },
        {
            title: "Keep a remnant only while it beats the labour of keeping it",
            body: "On light angle that lands somewhere past two metres — anything shorter costs more to store and fetch than the steel will ever return. On a heavy beam almost anything over the threshold is worth having.",
        },
    ];

    //Methods
    //...
</script>

<template>
  <div class="graph-paper min-h-screen">
    <Head title="Halve your steel cutting waste | SteelNesting.com.au" />

    <!-- Nav -->
    <LandingNav/>

    <!-- Hero -->
    <div class="relative flex flex-col justify-center min-h-screen border-b-2 border-[#0e3b4a]">
        <div class="relative w-full px-5 py-10 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl lg:px-8 lg:py-12">
            <div class="flex flex-col items-center justify-between gap-10 lg:flex-row lg:gap-16">
                <div class="lg:max-w-2xl">
                    <h1 class="mb-5 text-4xl leading-tight tracking-tight text-[#0e3b4a] sm:text-5xl sm:leading-tight lg:text-[3.25rem] lg:leading-[1.15]">
                        Multi-project nesting can save you <span class="inline-block text-[#e8541e]">${{savingsDisplay}}/mo</span>
                    </h1>
                    <div class="w-32 h-1 mb-5 bg-[#e8541e]" aria-hidden="true"></div>
                    <ul class="grid grid-cols-1 mb-7 text-base font-semibold text-gray-700 gap-y-2">
                        <li class="flex items-start gap-3">
                            <span>Single project nesting <span class="text-[#e8541e]">&rarr;</span> Multi-project nesting</span>
                        </li>
                        <li class="flex items-start gap-3">
                            <span>No off-cut tracking <span class="text-[#e8541e]">&rarr;</span> Comprehensive offcut tracking</span>
                        </li>
                        <li class="flex items-start gap-3">
                            <span>Excessive deliveries <span class="text-[#e8541e]">&rarr;</span> Fewer, consolidated deliveries</span>
                        </li>
                    </ul>
                    <div class="flex flex-col items-start gap-5 sm:flex-row sm:items-center">
                        <Link v-if="loginAvailable" :href="route('register')" class="inline-flex items-center justify-center w-full h-14 px-8 font-bold tracking-wide text-white uppercase transition duration-200 sm:w-auto bg-[#0e3b4a] shadow-[5px_5px_0_#e8541e] hover:translate-x-[2px] hover:translate-y-[2px] hover:shadow-[3px_3px_0_#e8541e] focus:outline-none focus:ring-4 focus:ring-orange-500/50">
                            {{trialLabel}} free trial
                        </Link>
                        <Link v-else :href="route('guest.onboarding')" class="inline-flex items-center justify-center w-full h-14 px-8 font-bold tracking-wide text-white uppercase transition duration-200 sm:w-auto bg-[#0e3b4a] shadow-[5px_5px_0_#e8541e] hover:translate-x-[2px] hover:translate-y-[2px] hover:shadow-[3px_3px_0_#e8541e] focus:outline-none focus:ring-4 focus:ring-orange-500/50">
                            {{trialLabel}} free trial
                        </Link>
                    </div>
                </div>
                <div class="w-full max-w-md lg:w-5/12">
                    <div class="p-4 bg-white border-2 border-[#0e3b4a] shadow-[8px_8px_0_#5aa6b8]">
                        <!-- Pricing slider -->
                        <SavingsCalculator
                            :inputs="calculatorInputs"
                            :plan="plan"
                        />
                    </div>
                </div>
            </div>
            <div class="mt-12">
                <p class="mb-4 text-xs font-bold tracking-widest text-center text-gray-600 uppercase">Import materials from</p>
                <CadLogosBanner bare/>
            </div>
        </div>
    </div>

    <div class="px-4 py-16 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
        <div class="mb-16 md:mx-auto sm:text-center">
            <h2 class="text-center max-w-3xl mb-6 font-sans text-3xl sm:text-4xl leading-tight tracking-tight text-[#0e3b4a] md:mx-auto">
                How to boost nesting efficiency
            </h2>
        </div>
        <div class="grid gap-8 row-gap-0 lg:grid-cols-3">
            <div class="relative text-center">
                <div class="flex items-center justify-center w-16 h-16 mx-auto mb-4 rounded-full bg-white border-2 border-[#0e3b4a] sm:w-20 sm:h-20">
                    <svg class="w-12 h-12 text-[#0e3b4a] sm:w-16 sm:h-16" stroke="currentColor" viewBox="0 0 52 52">
                        <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                    </svg>
                </div>
                <h6 class="mb-2 text-2xl font-extrabold">Multi-project nesting</h6>
                <p class="max-w-md mb-3 text-sm text-gray-700 sm:mx-auto">
                    Multiple concurrent projects drive up material yield with no extra effort. The tool manages crystal clear distinction between cuts.
                </p>
                <div class="top-0 right-0 flex items-center justify-center h-24 lg:-mr-8 lg:absolute">
                    <svg class="w-8 text-gray-700 transform rotate-90 lg:rotate-0" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                        <line fill="none" stroke-miterlimit="10" x1="2" y1="12" x2="22" y2="12"></line>
                        <polyline fill="none" stroke-miterlimit="10" points="15,5 22,12 15,19 "></polyline>
                    </svg>
                </div>
            </div>
            <div class="relative text-center">
                <div class="flex items-center justify-center w-16 h-16 mx-auto mb-4 rounded-full bg-white border-2 border-[#0e3b4a] sm:w-20 sm:h-20">
                    <svg class="w-12 h-12 text-[#0e3b4a] sm:w-16 sm:h-16" stroke="currentColor" viewBox="0 0 52 52">
                        <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                    </svg>
                </div>
                <h6 class="mb-2 text-2xl font-extrabold">Offcut tracking</h6>
                <p class="max-w-md mb-3 text-sm text-gray-700 sm:mx-auto">
                    Real time offcut tracking & placement. No stocktaking necessary as the tool knows it's own history so knows exactly what offcuts you have in stock.
                </p>
                <div class="top-0 right-0 flex items-center justify-center h-24 lg:-mr-8 lg:absolute">
                    <svg class="w-8 text-gray-700 transform rotate-90 lg:rotate-0" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                        <line fill="none" stroke-miterlimit="10" x1="2" y1="12" x2="22" y2="12"></line>
                        <polyline fill="none" stroke-miterlimit="10" points="15,5 22,12 15,19 "></polyline>
                    </svg>
                </div>
            </div>
            <div class="relative text-center">
                <div class="flex items-center justify-center w-16 h-16 mx-auto mb-4 rounded-full bg-white border-2 border-[#0e3b4a] sm:w-20 sm:h-20">
                    <svg class="w-12 h-12 text-[#0e3b4a] sm:w-16 sm:h-16" stroke="currentColor" viewBox="0 0 52 52">
                        <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                    </svg>
                </div>
                <h6 class="mb-2 text-2xl font-extrabold">100% traceability</h6>
                <p class="max-w-md mb-3 text-sm text-gray-700 sm:mx-auto">
                    Every part is traced back to the bar and mill certificates it was cut from, including parts cut from offcuts.
                </p>
            </div>
        </div>
    </div>

    <!-- Cost model -->
    <div class="bg-[#e4efec] border-y-2 border-[#0e3b4a]">
        <div class="px-4 py-16 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
            <div class="max-w-4xl mb-12 md:mx-auto sm:text-center">
                <h2 class="max-w-4xl mb-6 font-sans text-3xl sm:text-4xl leading-tight tracking-tight text-[#0e3b4a] md:mx-auto">
                    Keep vs scrap economics
                </h2>
                <p class="text-base text-gray-700 md:text-lg">
                    Waste is not millimetres, it is money, and the two do not move together. Saving 500mm of
                    65x65 angle is worth about <strong>$6</strong>. Saving 500mm of 500UB is worth about
                    <strong>$90</strong>. Software that ranks plans on yield alone counts those as the same
                    win — which is how a shop ends up reading {{nestedYieldPct}}% on paper with a rack
                    full of metre-long stubs nobody will ever cut, and no less steel going out the door.
                </p>
                <p class="mt-4 text-base text-gray-700 md:text-lg">
                    So every candidate nest here is scored in <strong>dollars</strong>. Each factor below either
                    <strong>deducts</strong> from a plan or <strong>credits</strong> it, and the best of a thousand
                    combinations is the cheapest to actually produce.
                </p>
            </div>

            <!-- The balance: deductions weigh down the left pan, credits the right, and the beam shows the verdict -->
            <div class="max-w-screen-lg mx-auto mb-12 text-center">
                <div class="flex flex-wrap justify-center gap-2 mb-6" role="group" aria-label="Example offcut">
                    <button
                        v-for="item in scaleCases"
                        :key="item.key"
                        type="button"
                        class="px-4 py-2 text-sm font-semibold border-2 border-[#0e3b4a] rounded-full"
                        :class="activeScale === item.key ? 'bg-[#0e3b4a] text-white' : 'bg-white text-[#0e3b4a]'"
                        :aria-pressed="activeScale === item.key"
                        @click="activeScale = item.key"
                    >{{ item.label }}</button>
                </div>

                <div class="relative mx-auto h-[21rem] max-w-2xl" :style="{ '--tilt': scaleTilt + 'deg' }">
                    <!-- Pivot post and base -->
                    <div class="absolute left-1/2 top-8 w-2 h-[18.25rem] -translate-x-1/2 bg-[#0e3b4a]"></div>
                    <div class="absolute left-1/2 bottom-0 w-32 h-3 -translate-x-1/2 rounded bg-[#0e3b4a]"></div>

                    <!-- The decision, sat on top of the pivot -->
                    <div
                        class="absolute left-1/2 top-0 z-10 px-5 py-1 text-lg font-extrabold text-white -translate-x-1/2 rounded-full whitespace-nowrap scale-decision"
                        :class="activeScale === 'keep' ? 'bg-[#0e3b4a]' : 'bg-[#e8541e]'"
                        aria-live="polite"
                    >{{ scaleCase.decision }}</div>

                    <!-- Beam -->
                    <div class="absolute top-[3.25rem] left-[22%] right-[22%] h-2 rounded bg-[#0e3b4a] scale-beam">
                        <!-- Left pan: deductions -->
                        <div class="absolute left-0 top-1 w-36 sm:w-52 scale-pan">
                            <div class="mx-auto w-24 h-10 border-x-2 border-t-2 border-[#0e3b4a] rounded-t-full opacity-60"></div>
                            <div class="p-3 text-left bg-white border-2 border-[#0e3b4a] rounded-b-2xl">
                                <div class="mb-2 text-xs font-bold tracking-wide text-center uppercase text-[#e8541e]">Cost to keep</div>
                                <ul class="space-y-2">
                                    <li v-for="item in scaleCase.deductions" :key="item.label" class="flex items-start gap-2 text-xs text-[#0e3b4a]">
                                        <span class="flex items-center justify-center w-5 h-5 text-sm font-bold leading-none text-white rounded-full bg-[#e8541e] shrink-0" aria-hidden="true">&minus;</span>
                                        <span class="grow">{{ item.label }}</span>
                                        <strong class="whitespace-nowrap">&minus;{{ item.amount }}</strong>
                                    </li>
                                </ul>
                                <div class="flex justify-between pt-2 mt-2 text-xs font-bold border-t border-[#0e3b4a]/30 text-[#e8541e]"><span>Total</span><span>&minus;{{ scaleCase.deductionTotal }}</span></div>
                            </div>
                        </div>
                        <!-- Right pan: credits -->
                        <div class="absolute right-0 top-1 w-36 sm:w-52 scale-pan scale-pan-right">
                            <div class="mx-auto w-24 h-10 border-x-2 border-t-2 border-[#0e3b4a] rounded-t-full opacity-60"></div>
                            <div class="p-3 text-left bg-white border-2 border-[#0e3b4a] rounded-b-2xl">
                                <div class="mb-2 text-xs font-bold tracking-wide text-center uppercase text-[#0e3b4a]">Value of keeping</div>
                                <ul class="space-y-2">
                                    <li v-for="item in scaleCase.credits" :key="item.label" class="flex items-start gap-2 text-xs text-[#0e3b4a]">
                                        <span class="flex items-center justify-center w-5 h-5 text-sm font-bold leading-none text-white rounded-full bg-[#0e3b4a] shrink-0" aria-hidden="true">+</span>
                                        <span class="grow">{{ item.label }}<span v-if="item.detail" class="block text-[0.7rem] text-gray-500">{{ item.detail }}</span></span>
                                        <strong class="whitespace-nowrap">+{{ item.amount }}</strong>
                                    </li>
                                </ul>
                                <div class="flex justify-between pt-2 mt-2 text-xs font-bold border-t border-[#0e3b4a]/30 text-[#0e3b4a]"><span>Total</span><span>+{{ scaleCase.creditTotal }}</span></div>
                            </div>
                        </div>
                    </div>
                </div>

                <p class="max-w-xl mx-auto mt-2 text-sm text-gray-700 min-h-[5rem]">{{ scaleCase.note }}</p>
                <p class="mt-1 text-xs text-gray-500">Empty rack, default settings: $2,000/t steel, $50/h labour, 1,000mm scrap threshold. Every figure is yours to set.</p>
            </div>

            <div class="max-w-screen-lg mx-auto p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#0e3b4a] sm:p-8">
                <div class="flex justify-end gap-6 pb-4 mb-2 text-sm font-semibold text-[#0e3b4a] border-b">
                    <span class="flex items-center gap-2"><span class="flex items-center justify-center w-6 h-6 rounded-full bg-[#e8541e] text-white" aria-hidden="true">&minus;</span>Deduction</span>
                    <span class="flex items-center gap-2"><span class="flex items-center justify-center w-6 h-6 rounded-full bg-[#0e3b4a] text-white" aria-hidden="true">+</span>Credit</span>
                </div>
                <ul class="divide-y">
                    <li v-for="factor in economicFactors" :key="factor.title" class="flex py-4">
                        <span
                            class="flex items-center justify-center w-8 h-8 mr-4 text-xl font-bold leading-none text-white rounded-full shrink-0"
                            :class="factor.sign === '+' ? 'bg-[#0e3b4a]' : 'bg-[#e8541e]'"
                            aria-hidden="true"
                        >{{ factor.sign === '+' ? '+' : '\u2212' }}</span>
                        <div>
                            <h6 class="mb-1 text-lg font-bold leading-6">
                                <span class="sr-only">{{ factor.sign === '+' ? 'Credit: ' : 'Deduction: ' }}</span>{{ factor.title }}
                            </h6>
                            <p class="text-sm text-gray-700">{{ factor.body }}</p>
                        </div>
                    </li>
                </ul>
            </div>

            <p class="max-w-screen-lg mx-auto mt-6 text-sm text-center text-gray-600">
                Cutting time scales with mass per metre. Handling time scales with the weight of the piece being
                moved. Both are per-business settings, along with your labour rate, steel price, scrap recovery
                rate, kerf and scrap threshold — so the nest is priced for your shop, not a generic one.
            </p>

            <!-- Rules that override the arithmetic -->
            <div class="max-w-screen-lg mx-auto mt-16">
                <h3 class="mb-8 text-2xl font-extrabold text-center text-[#0e3b4a]">
                    Three rules the arithmetic never gets to overrule
                </h3>
                <div class="grid gap-8 md:grid-cols-3">
                    <div v-for="rule in costModelRules" :key="rule.title">
                        <h6 class="mb-2 text-lg font-bold leading-6 text-[#0e3b4a]">{{ rule.title }}</h6>
                        <p class="text-sm text-gray-700">{{ rule.body }}</p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="px-4 mx-auto sm:max-w-6xl md:px-24 lg:px-8">
        <div class="overflow-x-auto px-4 py-8">
            <table class="min-w-full table-fixed border-collapse border border-gray-300 text-sm text-left">
                <thead>
                    <tr>
                        <th class="w-48 font-semibold text-gray-700"></th><!--row labels-->
                        <th class="px-2 py-3 text-center text-white bg-[#0e3b4a]">SteelNesting<small>.com.au</small></th>
                        <th class="text-center">StruMIS<small>.com</small></th>
                        <th class="text-center">Tekla PowerFab</th>
                        <th class="text-center">1d-solutions<small>.com</small></th>
                        <th class="text-center">smartcut<small>.pro</small></th>
                        <th class="text-center">astrokettle<small>.com</small></th>
                        <th class="text-center">opticutter<small>.com</small></th>

                        <!--https://optimalprograms.com/realcut1d.htm#Price_Buy-->
                        <!--http://www.nirvanatec.com/order.html-->
                        <!--https://apps.autodesk.com/INVNTOR/en/Detail/Index?id=4775763541516569961&appLang=en&os=Win64-->
                    </tr>
                </thead>
                <!--
                    EVERY ROW IS IN HEADER ORDER: SteelNesting, StruMIS, Tekla, 1d-solutions, smartcut,
                    astrokettle, opticutter. The rows below used to run 1d-solutions, astrokettle,
                    opticutter, smartcut instead - invisible on the rows where those four share a value,
                    and wrong on the two where they do not. The price row published astrokettle's $48
                    under smartcut's heading, opticutter's $34 under astrokettle's and smartcut's $26
                    under opticutter's. Keep the trailing comments on every cell: they are what makes a
                    mis-ordered row show up while it is being edited rather than after it ships.
                -->
                <tbody class="divide-y divide-gray-200 [&_td+td]:border-l [&_td+td]:border-gray-200/70 [&_td:nth-child(2)]:bg-[#0e3b4a]/10 [&_td:nth-child(2)]:border-x-2 [&_td:nth-child(2)]:border-x-[#0e3b4a]/40 [&_td:nth-child(2)]:font-bold [&_tr:last-child_td:nth-child(2)]:border-b-2 [&_tr:last-child_td:nth-child(2)]:border-b-[#0e3b4a]/40">
                    <tr class="bg-white">
                        <td class="py-3 pl-4 font-medium text-gray-800">Multi-project nesting</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center text-xs">❌</td><!--1d-solutions-->
                        <td class="text-center text-xs">❌</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center text-xs">❌</td><!--opticutter-->
                    </tr>
                    <tr class="bg-gray-50">
                        <td class="py-3 pl-4 font-medium text-gray-800">Offcut Inventory</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center text-xs">❌</td><!--1d-solutions-->
                        <td class="text-center text-xs">❌</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center text-xs">❌</td><!--opticutter-->
                    </tr>

                    <tr class="bg-white">
                        <td class="py-3 pl-4 font-medium text-gray-800">Material traceability</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center text-xs">❌</td><!--1d-solutions-->
                        <td class="text-center text-xs">❌</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center text-xs">❌</td><!--opticutter-->
                    </tr>
                    <tr class="bg-gray-50">
                        <td class="py-3 pl-4 font-medium text-gray-800">Range of stock lengths</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center">✅</td><!--1d-solutions-->
                        <td class="text-center">✅</td><!--smartcut-->
                        <td class="text-center">✅</td><!--astrokettle-->
                        <td class="text-center">✅</td><!--opticutter-->
                    </tr>
                    <tr class="bg-white">
                        <td class="py-3 pl-4 font-medium text-gray-800">FIFO (First in first out)</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center text-xs">❌</td><!--1d-solutions-->
                        <td class="text-center text-xs">❌</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center text-xs">❌</td><!--opticutter-->
                    </tr>
                    <tr class="bg-gray-50">
                        <td class="py-3 pl-4 font-medium text-gray-800">Mitre cuts</td>
                        <td class="text-center text-xs">❌</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center text-xs">❌</td><!--1d-solutions-->
                        <td class="text-center text-xs">❌</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center text-xs">❌</td><!--opticutter-->
                    </tr>
                    <tr class="bg-white">
                        <td class="py-3 pl-4 font-medium text-gray-800">Multiple CAD</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">❌</td><!--Tekla PowerFab-->
                        <td class="text-center">✅</td><!--1d-solutions-->
                        <td class="text-center">✅</td><!--smartcut-->
                        <td class="text-center">✅</td><!--astrokettle-->
                        <td class="text-center">✅</td><!--opticutter-->
                    </tr>
                    <tr class="bg-gray-50">
                        <td class="py-3 pl-4 font-medium text-gray-800">Bulk Import</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center">✅<br><small>Tedious</small></td><!--1d-solutions-->
                        <td class="text-center">✅<br><small>Tedious</small></td><!--smartcut-->
                        <td class="text-center">✅<br><small>Tedious</small></td><!--astrokettle-->
                        <td class="text-center">✅<br><small>Tedious</small></td><!--opticutter-->
                    </tr>
                    <tr class="bg-white">
                        <td class="py-3 pl-4 font-medium text-gray-800">A4 print formatted</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center">✅</td><!--StruMIS-->
                        <td class="text-center">✅</td><!--Tekla PowerFab-->
                        <td class="text-center">✅</td><!--1d-solutions-->
                        <td class="text-center">✅</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center">✅</td><!--opticutter-->
                    </tr>
                    <tr class="bg-gray-50">
                        <td class="py-3 pl-4 font-medium text-gray-800">Designed for<br>Australian Standards</td>
                        <td class="text-center">✅</td><!--SteelNesting.com.au-->
                        <td class="text-center text-xs">❌</td><!--StruMIS-->
                        <td class="text-center text-xs">❌</td><!--Tekla PowerFab-->
                        <td class="text-center text-xs">❌</td><!--1d-solutions-->
                        <td class="text-center text-xs">❌</td><!--smartcut-->
                        <td class="text-center text-xs">❌</td><!--astrokettle-->
                        <td class="text-center text-xs">❌</td><!--opticutter-->
                    </tr>
                    <tr class="bg-white">
                        <!--
                            No green/red on this row: at $169/month we sit above four of these,
                            so colouring ours green and theirs green too said nothing, and claiming
                            the cheap end would not survive a reader checking the numbers.
                        -->
                        <td class="py-3 pl-4 font-medium text-gray-800">$AUD/month</td>
                        <td class="text-center text-[#0e3b4a] font-bold">{{ costPerMonth === null ? '—' : '$' + costPerMonth }}</td><!--SteelNesting.com.au-->
                        <td class="text-center text-[#0e3b4a] font-bold">$2,000+</td><!--StruMIS-->
                        <td class="text-center text-[#0e3b4a] font-bold">$2,000+</td><!--Tekla PowerFab-->
                        <td class="text-center text-[#0e3b4a] font-bold">$88</td><!--1d-solutions-->
                        <td class="text-center text-[#0e3b4a] font-bold">$26</td><!--smartcut-->
                        <td class="text-center text-[#0e3b4a] font-bold">$48</td><!--astrokettle-->
                        <td class="text-center text-[#0e3b4a] font-bold">$34</td><!--opticutter-->
                    </tr>
                </tbody>
            </table>
        </div>
    </div>


    <div class="bg-white border-y-2 border-[#0e3b4a]">
    <div class="px-4 py-16 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
        <div class="mb-16 md:mx-auto sm:text-center">
            <h2 class="text-center max-w-4xl mb-6 font-sans text-3xl sm:text-4xl leading-tight tracking-tight text-[#0e3b4a] md:mx-auto">
                Easy enough for grandma to use
            </h2>
        </div>
        <div class="grid max-w-screen-lg mx-auto space-y-6 lg:grid-cols-2 lg:space-y-0 lg:divide-x">
            <div class="space-y-6 sm:px-16">
                <div class="flex flex-col max-w-md sm:flex-row">
                    <div class="mb-4 mr-4">
                        <div class="flex items-center justify-center w-12 h-12 rounded-full bg-white border-2 border-[#0e3b4a]">
                            <svg class="w-8 h-8 text-[#0e3b4a] sm:w-10 sm:h-10" stroke="currentColor" viewBox="0 0 52 52">
                                <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                            </svg>
                        </div>
                    </div>
                    <div>
                        <h6 class="mb-3 text-xl font-bold leading-5">
                            Automatically import cut lists from any source
                        </h6>
                        <p class="text-sm text-[#0e3b4a]">
                            Import BOMs from Tekla, Inventor, Advance Steel, or any CAD that exports to Excel — manual spreadsheets supported too.
                        </p>
                    </div>
                </div>
                <div class="flex flex-col max-w-md sm:flex-row">
                    <div class="mb-4 mr-4">
                        <div class="flex items-center justify-center w-12 h-12 rounded-full bg-white border-2 border-[#0e3b4a]">
                            <svg class="w-8 h-8 text-[#0e3b4a] sm:w-10 sm:h-10" stroke="currentColor" viewBox="0 0 52 52">
                                <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                            </svg>
                        </div>
                    </div>
                    <div>
                        <h6 class="mb-3 text-xl font-bold leading-5">
                            The catalogue is already loaded
                        </h6>
                        <p class="text-sm text-[#0e3b4a]">
                            Standard sections and stock lengths are built in, so you never type in a material list before you can nest.
                        </p>
                    </div>
                </div>
            </div>
            <!--
                "Simple order tracking - a clear Kanban view of active orders" was here until the board
                was deleted. There is no Kanban view to show anybody now: the screen, its route and its
                gate all went, and /nesting carries the workflow. A promise on the landing page outlives
                the feature behind it unless it is taken down with it.
            -->
            <div class="space-y-6 sm:px-16">
                <div class="flex flex-col max-w-md sm:flex-row">
                    <div class="mb-4 mr-4">
                        <div class="flex items-center justify-center w-12 h-12 rounded-full bg-white border-2 border-[#0e3b4a]">
                            <svg class="w-8 h-8 text-[#0e3b4a] sm:w-10 sm:h-10" stroke="currentColor" viewBox="0 0 52 52">
                                <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                            </svg>
                        </div>
                    </div>
                    <div>
                        <h6 class="mb-3 text-xl font-bold leading-5">
                           1-click BOM to Email
                        </h6>
                        <p class="text-sm text-[#0e3b4a]">
                            Instantly launch an email with table of materials ready to send for quoting and ordering.
                        </p>
                    </div>
                </div>
                <div class="flex flex-col max-w-md sm:flex-row">
                    <div class="mb-4 mr-4">
                        <div class="flex items-center justify-center w-12 h-12 rounded-full bg-white border-2 border-[#0e3b4a]">
                            <svg class="w-8 h-8 text-[#0e3b4a] sm:w-10 sm:h-10" stroke="currentColor" viewBox="0 0 52 52">
                                <polygon stroke-width="3" stroke-linecap="round" stroke-linejoin="round" fill="none" points="29 13 14 29 25 29 23 39 38 23 27 23"></polygon>
                            </svg>
                        </div>
                    </div>
                    <div>
                        <h6 class="mb-3 text-xl font-bold leading-5">
                            It's all on one screen
                        </h6>
                        <p class="text-sm text-[#0e3b4a]">
                            Upload, nest and send from a single page. There are no menus to hunt through and nothing to learn.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    </div>

    <!--
        How offcut tracking works and what it prioritises. Every claim has to stay true of the code:
        marks come from Formatters\UniqueLetterIDGenerator, value decays by NestingCostModel::ageFactor()
        (half-life, 30-day blocks), the shelf life is config/offcuts.php, and nothing is ever removed
        without a person's say-so - see Services\OffcutCleanout and OffcutRemovalEnums.
    -->
    <div class="px-4 py-16 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
        <div class="mb-12 md:mx-auto sm:text-center">
            <h2 class="text-center max-w-4xl mb-6 font-sans text-3xl sm:text-4xl leading-tight tracking-tight text-[#0e3b4a] md:mx-auto">
                Offcut tracking that keeps the rack minimal, young, valuable, and traceable
            </h2>
            <p class="max-w-3xl mx-auto text-base text-[#0e3b4a] md:text-lg">
                Every leftover is recorded the moment it is cut and followed until it is used or weighed in. Two things
                decide what the nest does with it: don't let offcuts pile up, and don't let any of them sit for years.
            </p>
        </div>

        <div class="grid max-w-screen-lg gap-8 mx-auto mb-14 sm:grid-cols-2 lg:grid-cols-4">
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b">Minimal</h3>
                <p class="text-sm text-[#0e3b4a]">
                    Offcuts don't accumulate. The nest uses up what's on the rack before adding to it, and stubs that
                    wouldn't repay the effort of keeping them are never stocked in the first place.
                </p>
            </div>
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b">Young</h3>
                <p class="text-sm text-[#0e3b4a]">
                    The oldest stock is used first. Value fades the longer a piece sits, so the nest gives up least by
                    reaching for the old offcuts, and nothing gets walked past for years.
                </p>
            </div>
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b">Valuable</h3>
                <p class="text-sm text-[#0e3b4a]">
                    Every offcut is valued in dollars: the steel and its freight, less the labour of marking, finding and moving it.
                    What you keep is worth more than it costs to keep, and what isn't is weighed in.
                </p>
            </div>
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b">Traceable</h3>
                <p class="text-sm text-[#0e3b4a]">
                    An offcut carries the mill certificate of the bar it came from, however many times it has been re-cut.
                    So it can always be used on certified work, and nobody buys a new bar "to be safe".
                </p>
            </div>
        </div>

        <h3 class="max-w-screen-lg mx-auto mb-6 text-2xl font-extrabold text-center text-[#0e3b4a]">How it's managed</h3>
        <div class="grid max-w-screen-lg gap-8 mx-auto mb-12 md:grid-cols-3">
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="flex items-center gap-3 pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b"><span class="flex items-center justify-center w-8 h-8 shrink-0 rounded-full bg-[#0e3b4a] text-sm text-white">1</span>Marking offcuts</h3>
                <p class="text-sm text-[#0e3b4a]">
                    Mark each offcut with the 3-letter reference shown on the nesting diagram, like "XYZ".
                </p>
            </div>
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="flex items-center gap-3 pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b"><span class="flex items-center justify-center w-8 h-8 shrink-0 rounded-full bg-[#0e3b4a] text-sm text-white">2</span>Retrieve offcut</h3>
                <p class="text-sm text-[#0e3b4a]">
                    When a nest uses an offcut, the nesting diagram shows its section type, length and 3-letter reference, so you can pick
                    it off the rack without a search or a stocktake.
                </p>
            </div>
            <div class="p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <h3 class="flex items-center gap-3 pb-3 mb-3 text-xl font-bold text-[#0e3b4a] border-b"><span class="flex items-center justify-center w-8 h-8 shrink-0 rounded-full bg-[#0e3b4a] text-sm text-white">3</span>Making exceptions</h3>
                <p class="text-sm text-[#0e3b4a]">
                    When someone takes a length, cuts it up off the books, damages it or can't find it, say so and give the reason.
                    The nest stops promising steel nobody can put a hand on, and you can see which of those keeps happening.
                </p>
            </div>
        </div>
    </div>

    <div class="mb-5 mt-12 mx-auto text-center">
        <h2 class="max-w-4xl font-sans text-3xl font-bold leading-none tracking-tight text-[#0e3b4a] md:mx-auto">
            Auto Import BOM lists from:
        </h2>
    </div>
    <div class="max-w-5xl mx-auto">
        <CadLogosBanner/>
    </div>



    <div class="px-4 pb-16 pt-28 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8">
        <div class="max-w-5xl mb-10 md:mx-auto sm:text-center md:mb-12">
            <h2 class="max-w-5xl mb-6 font-sans text-2xl leading-tight tracking-tight text-[#0e3b4a] sm:text-3xl md:mx-auto">
                See what fixing nesting inefficiency is worth
            </h2>
        </div>

        <div>
            <div class="w-full max-w-md p-4 mx-auto bg-white border-2 border-[#0e3b4a] shadow-[8px_8px_0_#5aa6b8]">
                <!-- Pricing slider -->
                <SavingsCalculator
                    :inputs="calculatorInputs"
                    :plan="plan"
                />
            </div>
        </div>
    </div>


    <div class="px-4 py-16 mx-auto sm:max-w-xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
        <div class="max-w-5xl mb-10 md:mx-auto sm:text-center md:mb-12">
            <h2 class="max-w-5xl mb-6 font-sans text-2xl leading-tight tracking-tight text-[#0e3b4a] sm:text-3xl md:mx-auto">
                A4 Printer friendly cutting lists
            </h2>
        </div>
        <img
            src="/nesting.png"
            class="mx-auto"
            style="width:100%; max-width:700px; box-shadow: -6px -6px 6px rgba(0,0,0,0.1), 6px -6px 6px rgba(0,0,0,0.1);"
        >
    </div>

    <!--
        "Example nesting 200PFC across 2 projects" was here: the real algorithm run live, with its
        checks. It was removed, along with the /try-nesting page it later moved to, so the landing page
        no longer runs a nest to draw itself.
    -->
    <div class="px-4 py-16 mx-auto sm:max-w-7xl md:max-w-full lg:max-w-screen-xl md:px-24 lg:px-8 lg:py-20">
        <div class="max-w-7xl mb-10 md:mx-auto sm:text-center lg:max-w-7xl md:mb-12">
            <h2 id="pricing" class="max-w-7xl mb-6 font-sans text-2xl leading-tight tracking-tight text-[#0e3b4a] sm:text-3xl md:mx-auto">
                Start reducing monthly spend on steel...
            </h2>
        </div>
        <div class="grid max-w-md gap-10 row-gap-5 sm:row-gap-10 lg:max-w-screen-md lg:grid-cols-2 sm:mx-auto">
            <div class="flex flex-col justify-between p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]">
                <div class="mb-6">
                    <div class="flex items-center justify-between pb-6 mb-6 border-b">
                        <div>
                            <p class="text-sm font-bold tracking-wider uppercase">
                                {{trialLabel}} Trial
                            </p>
                            <p class="text-5xl font-extrabold">Free</p>
                        </div>
                    </div>
                    <div>
                        <p class="mb-2 font-bold tracking-wide">Features</p>
                        <ul class="space-y-2">
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">Unlimited import sources</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">Unlimited staff</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">Unlimited nesting</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">White glove support</p>
                            </li>
                        </ul>
                    </div>
                </div>
                <div>
                    <Link
                        v-if="loginAvailable"
                        :href="route('register')"
                        class="inline-flex items-center justify-center w-full h-12 px-6 mb-4 font-bold tracking-wide text-white uppercase transition duration-200 bg-[#0e3b4a] shadow-[4px_4px_0_#e8541e] hover:shadow-none focus:outline-none focus:ring-4 focus:ring-orange-500/50"
                    >
                        Start {{trialLabel}} Free Trial
                    </Link>
                    <Link
                        v-else
                        :href="route('guest.onboarding')"
                        class="inline-flex items-center justify-center w-full h-12 px-6 mb-4 font-bold tracking-wide text-white uppercase transition duration-200 bg-[#0e3b4a] shadow-[4px_4px_0_#e8541e] hover:shadow-none focus:outline-none focus:ring-4 focus:ring-orange-500/50"
                    >
                        Start {{trialLabel}} Free Trial
                    </Link>
                </div>
            </div>
            <div class="flex flex-col justify-between p-6 bg-white border-2 border-[#0e3b4a] shadow-[6px_6px_0_#5aa6b8]">
                <div class="mb-6">
                    <div class="flex items-center justify-between pb-6 mb-6 border-b">
                        <!-- Multi year -->
                        <div v-if="whichPlan === 'MULTI_YEAR'">
                            <p class="text-sm font-bold tracking-wider uppercase">
                                {{savings_period_years}} year{{savings_period_years > 1 ? 's' : ''}} licence
                            </p>
                            <p class="text-5xl font-extrabold">
                                A${{ fullPriceMultiYear.toLocaleString('en-US') }}<span class="font-light text-lg"> (ex GST)</span>
                            </p>
                        </div>

                        <!-- Annual plan -->
                        <div v-if="whichPlan === 'ANNUAL'">
                            <p class="text-sm font-bold tracking-wider uppercase">
                                Unlimited plan
                            </p>

                            <div v-if="firstYearDiscount > 0" class="mt-4 flex items-baseline justify-start">
                                <p class="text-3xl font-extrabold">
                                    <s class="font-medium">${{ fullPriceAnnual.toLocaleString('en-US') }}</s><span class="font-bold text-xl">/year</span><span class="font-light text-lg"> (ex GST)</span>
                                </p>
                            </div>
                            <p class="text-5xl font-extrabold">
                                A${{ (fullPriceAnnual*((100-firstYearDiscount)/100)).toLocaleString('en-US') }}<span class="text-xl">/year</span><span class="font-light text-lg"> (ex GST)</span>
                            </p>
                        </div>

                        <!-- Monthly plan -->
                        <div v-if="whichPlan === 'MONTHLY'">
                            <p class="text-sm font-bold tracking-wider uppercase">
                                Unlimited plan
                            </p>

                            <div v-if="firstYearDiscount > 0" class="mt-4 flex items-baseline justify-start">
                                <p class="text-3xl font-extrabold">
                                    <s class="font-medium">${{ fullPriceMonthly.toLocaleString('en-US') }}</s><span class="font-bold text-xl">/month</span><span class="font-light text-lg"> (ex GST)</span>
                                </p>
                            </div>
                            <p class="text-5xl font-extrabold">
                                A${{ (fullPriceMonthly*((100-firstYearDiscount)/100)).toLocaleString('en-US') }}<span class="text-xl">/month</span><span class="font-light text-lg"> (ex GST)</span>
                            </p>
                        </div>

                        <!-- Weekly plan -->
                        <div v-if="whichPlan === 'WEEKLY'">
                            <p class="text-sm font-bold tracking-wider uppercase">
                                Unlimited plan
                            </p>

                            <div v-if="firstYearDiscount > 0" class="mt-4 flex items-baseline justify-start">
                                <p class="text-3xl font-extrabold">
                                    <s class="font-medium">${{ fullPriceWeekly.toLocaleString('en-US') }}</s><span class="font-bold text-xl">/week</span><span class="font-light text-lg"> (ex GST)</span>
                                </p>
                            </div>
                            <p class="text-5xl font-extrabold">
                                A${{ (fullPriceWeekly*((100-firstYearDiscount)/100)).toLocaleString('en-US') }}<span class="text-xl">/week</span><span class="font-light text-lg"> (ex GST)</span>
                            </p>
                        </div>
                    </div>
                    <div>
                        <p class="mb-2 font-bold tracking-wide">Features</p>
                        <ul class="space-y-2">
                            <li v-if="firstYearDiscount > 0" class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-green-500" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-bold text-green-500">{{firstYearDiscount}}% first year discount</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">Unlimited import sources</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">Unlimited staff</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">Unlimited nesting</p>
                            </li>
                            <li class="flex items-center">
                                <div class="mr-2">
                                    <svg class="w-4 h-4 text-[#0e3b4a]" viewBox="0 0 24 24" stroke-linecap="round" stroke-width="2">
                                        <polyline fill="none" stroke="currentColor" points="6,12 10,16 18,8"></polyline>
                                        <circle cx="12" cy="12" fill="none" r="11" stroke="currentColor"></circle>
                                    </svg>
                                </div>
                                <p class="font-medium text-gray-800">White glove support</p>
                            </li>
                        </ul>
                    </div>
                </div>
                <div v-if="user">
                    <a
                        href="mailto:mark@steelnesting.com.au?subject=Request%20an%20invoice%20for%20SteelNesting.com.au"
                        class="inline-flex items-center justify-center w-full h-12 px-6 mb-4 font-medium tracking-wide text-white uppercase transition duration-200 bg-[#0e3b4a] shadow-[4px_4px_0_#e8541e] hover:shadow-none focus:outline-none focus:ring-4 focus:ring-orange-500/50"
                    >
                        Request invoice by email
                    </a>
                </div>
            </div>
        </div>
    </div>

  </div>
</template>

<style scoped>
    /* "Graph paper": squared paper, ink-teal lines, one orange for the plotted line. */
    .graph-paper{
        background-color:#f3f8f3;
        background-image:
            linear-gradient(rgba(90,166,184,.08) 1px,transparent 1px),
            linear-gradient(90deg,rgba(90,166,184,.08) 1px,transparent 1px),
            linear-gradient(rgba(90,166,184,.16) 1.5px,transparent 1.5px),
            linear-gradient(90deg,rgba(90,166,184,.16) 1.5px,transparent 1.5px);
        background-size:24px 24px,24px 24px,120px 120px,120px 120px;
    }
    h1,h2{font-family:"IBM Plex Mono",ui-monospace,monospace;font-weight:700;letter-spacing:-.02em;text-wrap:balance;}
    h2:not(.text-white){display:inline-block;background:#f3f8f3;padding:.35em .7em;}
    /* The balance. The beam turns about its middle; each pan turns back by the same angle so it hangs level. */
    .scale-beam{transform:rotate(var(--tilt,0deg));transform-origin:center;transition:transform 1.1s cubic-bezier(.34,1.4,.5,1);}
    .scale-pan{transform:translateX(-50%) rotate(calc(var(--tilt,0deg) * -1));transform-origin:top center;transition:transform 1.1s cubic-bezier(.34,1.4,.5,1);}
    .scale-pan-right{transform:translateX(50%) rotate(calc(var(--tilt,0deg) * -1));}
    @media (prefers-reduced-motion:reduce){.scale-beam,.scale-pan{transition:none;}}
    s, strike{text-decoration:none;position:relative;}
    s::before, strike::before {
        top: 50%; /*tweak this to adjust the vertical position if it's off a bit due to your font family */
        background:red; /*this is the color of the line*/
        opacity:.7;
        content: '';
        width: 110%;
        position: absolute;
        height:.1em;
        border-radius:.1em;
        left: -5%;
        white-space:nowrap;
        display: block;
        transform: rotate(-15deg);
    }
    s.straight::before, strike.straight::before{transform: rotate(0deg);left:-1%;width:102%;}
</style>
