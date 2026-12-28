<script setup>
    //General Imports
    import {computed, ref} from "vue";
    import { useVueToPrint } from "vue-to-print";

    //Component Imports
    import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
    import VisualNestingOffcuts from "@/Components/VisualNestingOffcuts.vue";
    import VisualNestingWithBars from "@/Components/VisualNestingWithBars.vue";
    import PrintingSpec from "@/Components/Nesting/PrintingSpec.vue";
    import PrintingHeader from "@/Components/Nesting/PrintingHeader.vue";
    import NestingWatermark from "@/Components/Nesting/NestingWatermark.vue";

    //Shared Methods
    import shared from "@/Shared/shared.js";
    import { groupSmallCuts, smallCutsExtraHeight, ROW_BASE_HEIGHT, HEADING_HEIGHT } from "@/Shared/printLayout.js";

    //Props
    const props = defineProps({
        pieces: Object,
        projectsReadyForBatching: Object,
        piecesGroupedBySupplierGroup: Object,
        usage: Object,
        type: String,
        width: Number,
        lettersProjectArray: Object,
        redirect: String,
        /*
            Null on the open batch, which has no batch row behind it - nothing has been quoted, so
            there is no number to print, nobody generated it, and nothing has been bought against it.
            See SuggestedNestingController.
         */
        batch: {
            type: Object,
            default: null,
        },
        newStockOrdersWithCertificates: {
            type: Array,
            default: () => [],
        },
        offcutOrdersWithCertificates: {
            type: Object,
            default: null,
        },
        //Stamped across every page when this nest is not one anybody may cut to - see NestingWatermark
        watermark: {
            type: String,
            default: null,
        },
    });

    //Form
    //...

    //Shared data
    //...

    //Variables
    const pageHeightPixels = getPageHeightPixels();

    //A nest with no meterage in it (bolts only, say) has nothing to report here
    const meterageUsage = computed(() => props.usage?.METERAGE ?? {
        totalPurchasedMaterial: 0,
        totalOffcutMaterial: 0,
        totalUsedMaterial: 0,
        totalReusable: 0,
        totalKerf: 0,
        totalScrap: 0,
        efficiency: 0,
        effectiveEfficiency: 0,
    });

    //Shared Methods
    //...

    //Methods
    const componentRef = ref();
    const { handlePrint } = useVueToPrint({
        content: componentRef,
        //The name "Save as PDF" offers
        documentTitle: props.batch ? "Batch " + props.batch.id + " cutting sheet" : "Open batch cutting sheet",
    });

    /*
        What is left on a sheet for drawings, under the page padding, the header and the spec box.

        The spec box is as tall as the taller of its two columns: the material spec (heading, label,
        four lines) or the order list (heading, then a line per stock length). The old fixed 112 let a
        material that is bought in several lengths push the drawings off the foot of the sheet.
     */
    function availableNestingHeight(item){
        let pageMargin = 15;
        let pageBottomPadding = 15;
        let header = 56;
        let specPadding = 40;
        let specColumn = Math.max(112, 24 + (item.nested?.orderList?.length ?? 0) * 24);

        return pageHeightPixels - (pageMargin + pageBottomPadding + header + specPadding + specColumn);
    }

    function getPageHeightPixels() {
        const div = document.createElement("div");
        div.style.width = "1in";
        div.style.height = "1in";
        div.style.position = "absolute";
        div.style.top = "-100%"; // Hide it off-screen
        document.body.appendChild(div);

        const dpi = {
            x: div.offsetWidth,
            y: div.offsetHeight
        };

        document.body.removeChild(div);

        let height;
        switch (dpi.x) {
            case 72:
                height = 842;
                break;
            case 96:
                height = 1123;
                break;
            case 150:
                height = 1754;
                break;
            case 300:
                height = 3508;
                break;
            case 600:
                height = 7016;
                break;
            default:
                console.warn("Unsupported DPI. Using default formula.");
                height = Math.round(11.69 * dpi.y); //A4 is 11.69in tall
        }

        return height;
    }

    /*
        A consolidated "3 off" bar that produced several offcuts is drawn as one bar per mark (see
        VisualNestingWithBars), so it takes that many rows. Paginating on the consolidated count let a
        page that looked ten rows long draw thirty. The split happens here, once, and each part is
        handed on carrying its own single mark so the drawing does not split it again.
     */
    function splitByMark(bar){
        let marks = bar.result?.unique_marks;

        if(!Array.isArray(marks) || marks.length <= 1){
            return [bar];
        }

        return marks.map(mark => ({
            ...bar,
            count: 1,
            result: {...bar.result, unique_marks: [mark]},
        }));
    }

    //Height of one drawn row: the base row, plus any extra lines its small-cuts list needs
    function rowHeightOf(entry){
        let pieces = entry.type === 'offcut'
            ? Object.values(entry.row.sourceOffcut.cuts ?? {}).map(cut => ({
                lengthPercentage: cut.length / entry.row.sourceOffcut.offcutLength * 100,
                length: cut.length,
                letter: cut.letter,
            }))
            : Object.values(entry.row.result?.pieces ?? {}).map(piece => ({
                lengthPercentage: piece.cutLength / entry.row.result['bar_length'] * 100,
                length: piece.cutLength,
                letter: piece.letter,
            }));

        return ROW_BASE_HEIGHT + smallCutsExtraHeight(groupSmallCuts(pieces));
    }

    function pagePlanning(item){
        /*
            Only meterage is cut from bars, so only meterage has drawings to paginate.
            Bundle and area materials have no 'bestResultOffcuts' at all.
         */
        if(item.algo !== 'METERAGE' || !item.nested || !item.nested.bestResultOffcuts){
            return [];
        }

        /*
            One flat list of rows, filled a page at a time by height.
            Paginating offcuts and new stock separately dropped every offcut page but the last, because
            each pass wrote over page one instead of starting a new page.
         */
        let rows = [
            ...Object.values(item.nested.bestResultOffcuts.utilisedOffcutBars ?? {}).map(row => ({type:'offcut', row})),
            ...Object.values(item.nested.utilisedBars ?? {}).flatMap(bar => splitByMark(bar)).map(row => ({type:'newStock', row})),
        ];

        let budget = availableNestingHeight(item);
        let pages = [];
        let current = [];
        let used = 0;
        let seenTypes = new Set();

        rows.forEach(entry => {
            //A heading is paid for by the first row of its kind on a page
            let height = rowHeightOf(entry) + (seenTypes.has(entry.type) ? 0 : HEADING_HEIGHT);

            //Never leave a page empty: a row taller than the budget still gets a page of its own
            if(current.length > 0 && used + height > budget){
                pages.push(current);
                current = [];
                used = 0;
                seenTypes = new Set();
                height = rowHeightOf(entry) + HEADING_HEIGHT;
            }

            current.push(entry);
            used += height;
            seenTypes.add(entry.type);
        });

        if(current.length > 0){
            pages.push(current);
        }

        return pages.map(thisPage => ({
            offcuts: thisPage.filter(entry => entry.type === 'offcut').map(entry => entry.row),
            newStock: thisPage.filter(entry => entry.type === 'newStock').map(entry => entry.row),
        }));
    }

    /*
        Every page to print, worked out once.
        The template used to call pagePlanning() twice for every page it drew.
     */
    const printPages = computed(() => {
        let pages = [];

        for(const batchGroup of Object.values(props.piecesGroupedBySupplierGroup.assigned)){
            for(const item of Object.values(batchGroup)){
                let itemPages = pagePlanning(item);

                itemPages.forEach((page, index) => {
                    pages.push({
                        item: item,
                        page: page,
                        index: index,
                        qty: itemPages.length,
                    });
                });
            }
        }

        return pages;
    });

    /*
        Materials with no cutting diagram: bolts and the like, plus anything that falls outside every
        supplier group this business buys from. They are on the order either way, so they are listed
        rather than left off the sheet.
     */
    const materialsWithoutDiagrams = computed(() => {
        let assigned = Object.values(props.piecesGroupedBySupplierGroup.assigned)
            .flatMap(batchGroup => Object.values(batchGroup))
            .filter(item => item.algo !== 'METERAGE');

        return [
            ...assigned,
            ...Object.values(props.piecesGroupedBySupplierGroup.unassigned ?? {}),
        ];
    });
</script>

<template>
    <AuthenticatedLayout>
        <div class="h-10"></div>

        <!--
            No way to print a stamped sheet. The watermark is there because this nest is not one
            anybody may cut to, and a Print button under it would be offering exactly the thing the
            stamp is warning against - the sheet is on screen to be read, not carried to the saw.
        -->
        <div v-if="!watermark" class="text-center p-3">
            <button
                @click="handlePrint"
                class="bg-green-50 px-3 py-2 rounded border-2 border-green-200"
            >
                Print <i class="fa-solid fa-print"></i>
            </button>
            <p class="text-xs text-gray-700">
                Set printer to A4
            </p>
        </div>

        <div
            ref="componentRef"
            style="width: 21cm;"
            class="mx-auto mb-5"
        >
            <!-- The cover grows with its content instead of spilling off a fixed sheet; the next sheet starts on a new page either way -->
            <div class="pagePrint coverPage" size="A4">
                <NestingWatermark v-if="watermark" :text="watermark" />

                <!-- Header -->
                <div class="grid grid-cols-3 pt-4 pb-5 pr-6 pl-6">
                    <div class="font-bold"></div>
                    <!-- No number until "Start quoting" writes the batch row - see the batch prop -->
                    <div class="text-center">
                        {{ batch ? 'Batch: ' + batch.id : 'Open batch - not yet quoted' }}
                    </div>
                    <div class="text-right">
                        SteelNesting.com.au
                    </div>
                </div>

                <!-- Nesting summary -->
                <div class="text-center mt-3 pr-6 pl-6">
                    <h1 class="text-2xl font-bold">Nesting Summary</h1>
                </div>


                <!--
                    batch created by - nobody, on the open batch: this nest is worked out again on
                    every load and no one person made it, so the line is left off rather than
                    crediting whoever happened to open the page.
                -->
                <div v-if="batch" class="col-span-2 mt-5 pr-6 pl-6">
                    <h2><b>Batch generated by:</b> {{batch.user.name}} ({{batch.user.email}})</h2>
                </div>

                <!-- included projects -->
                <div class="col-span-2 mt-5 pr-6 pl-6">
                    <h2 class="font-bold">Included Projects:</h2>
                    <ul>
                        <li v-for="(project,index) in projectsReadyForBatching.data">
                            - Project '<b>{{lettersProjectArray[project.id]}}</b>': <i>{{project.name}}</i> ({{project.projectManager.name}}'s project)
                        </li>
                    </ul>
                </div>
                <!-- Usage stats-->
                <div class="col-span-3 mt-5 text-left pr-6 pl-6">
                    <table class="w-full">
                        <tr>
                            <th>Bought</th>
                            <th>From Offcuts</th>
                            <th>Used</th>
                            <th>Reusable</th>
                            <th>Scrap</th>
                            <th>Saw Kerf</th>
                            <th>Efficiency</th>
                        </tr>
                        <tr>
                            <td>{{ (meterageUsage.totalPurchasedMaterial/1000).toLocaleString() }}m</td>
                            <td>{{ (meterageUsage.totalOffcutMaterial/1000).toLocaleString() }}m</td>
                            <td>{{ (meterageUsage.totalUsedMaterial/1000).toLocaleString() }}m</td>
                            <td>{{ (meterageUsage.totalReusable/1000).toLocaleString() }}m</td>
                            <td>{{ (meterageUsage.totalScrap/1000).toLocaleString() }}m</td>
                            <td>{{ (meterageUsage.totalKerf/1000).toLocaleString() }}m</td>
                            <td>{{ meterageUsage.efficiency }}%</td>
                        </tr>
                    </table>
                </div>

                <!--
                    certs - only once there is a batch to have bought anything. Nothing on the open
                    batch has been ordered, so "No certificates yet" would be reporting a gap in the
                    paperwork rather than a batch that has not been bought.
                -->
                <div v-if="batch" class="mt-5 grid grid-cols-2 pr-6 pl-6">
                    <div>
                        <h2 class="font-bold">Material Certificates from new stock:</h2>
                        <ul v-if="newStockOrdersWithCertificates.length > 0">
                            <li v-for="certificate in newStockOrdersWithCertificates">
                                {{shared.supplierGroupLabel(certificate.supplier_group)}}: {{shared.certificateDetail(certificate)}}
                            </li>
                        </ul>
                        <p v-else>
                            No certificates yet
                        </p>
                    </div>
                    <div>
                        <h2 class="font-bold">Material Certificates from reused offcuts:</h2>
                        <template v-if="!offcutOrdersWithCertificates.used_offcuts">
                            This batch used no offcuts
                        </template>
                        <template v-else>
                            <ul v-if="offcutOrdersWithCertificates.certificates.length > 0">
                                <li v-for="certificate in offcutOrdersWithCertificates.certificates">
                                    {{shared.supplierGroupLabel(certificate.supplier_group)}}: {{shared.certificateDetail(certificate)}}
                                </li>
                            </ul>
                            <p v-else class="text-orange-700">
                                Offcuts are not traceable!
                            </p>
                        </template>
                    </div>
                </div>

                <!-- materials with no cutting diagram -->
                <div v-if="materialsWithoutDiagrams.length > 0" class="mt-5 pr-6 pl-6">
                    <h2 class="font-bold">Also on this batch (no cutting required):</h2>
                    <ul>
                        <li v-for="item in materialsWithoutDiagrams">
                            - {{item.product_derived_label ?? item.product_category}}
                            <span v-if="item.nested && item.nested.totalBought">
                                &mdash; {{item.nested.totalBought.toLocaleString()}} off
                            </span>
                        </li>
                    </ul>
                </div>

                <!-- see below -->
                <div class="text-center p-10">
                    <p class="text-xl mb-3">
                        Cutting diagrams below
                    </p>
                    <i class="fa-regular fa-hand-point-down text-5xl"></i>
                </div>
            </div>

            <!-- 1 page per material. e.g 200PFC -->
            <div
                v-for="entry in printPages"
                class="pagePrint"
                size="A4"
            >
                <NestingWatermark v-if="watermark" :text="watermark" />

                <PrintingHeader
                    :item="entry.item"
                    :batch="batch"
                    :index="entry.index"
                    :qty="entry.qty"
                />

                <PrintingSpec
                    :item="entry.item"
                />

                <!--
                    Deliberately no fixed height on this box, though availableNestingHeight() still
                    decides how many rows go on the page (see rowsPerPage).

                    That figure is an estimate of what is left under the header and the spec, and it
                    is a little generous - a page is 29.7cm including its padding, and the header and
                    spec above take more than the 188px the estimate allows them. Held to that height
                    the box finished below the foot of the sheet, and being bg-white it painted a
                    white strip across the page edge onto the background. The rows themselves fit
                    either way; the overhang was the empty tail of the box.
                -->
                <div class="bg-white pl-4 pr-4">
                    <!-- Nesting -->
                    <div class="col-span-4">
                        <!--
                            offcuts on this page. "batched" is what prints the mark stamped on each
                            offcut the cut leaves behind, and those marks are written when quoting
                            saves the nest (Actions/Bar/CreateBarsAndOffcuts) - so on the open batch
                            there are none, and the drawings say "Reuse" rather than naming a blank.
                        -->
                        <div v-if="entry.page.offcuts.length > 0">
                            <h2 class="font-bold text-xl">Offcut usage</h2>
                            <VisualNestingOffcuts
                                v-for="offcut in entry.page.offcuts"
                                :offcut="offcut"
                                :measurementUnit="entry.item.nominal_units"
                                :batched="batch !== null"
                            />
                        </div>

                        <!-- new stock on this page -->
                        <template v-if="entry.page.newStock.length > 0">
                            <h2 class="font-bold text-xl">New stock usage</h2>
                            <VisualNestingWithBars
                                :utilisedBars="entry.page.newStock"
                                :measurementUnit="entry.item.nominal_units"
                                :batched="batch !== null"
                            />
                        </template>
                    </div>
                </div>
            </div>
        </div>

        <!-- The same button at the foot of a long sheet, and gone for the same reason - see above -->
        <div v-if="!watermark" class="text-center p-3 mb-10">
            <button
                @click="handlePrint"
                class="bg-green-50 px-3 py-2 rounded border-2 border-green-200"
            >
                Print <i class="fa-solid fa-print"></i>
            </button>
            <p class="text-xs text-gray-700">
                Set printer to A4
            </p>
        </div>

        <!-- The foot of the page, which the button above was also providing -->
        <div v-else class="h-10"></div>
    </AuthenticatedLayout>
</template>

<style scoped>
    /* position: relative, because the watermark is stamped across the page it sits in */
    .pagePrint {
        position: relative;
        background: white;
        display: block;
        margin: 0 0 0.5cm 0;
        box-shadow: 0 0 0.5cm rgba(0,0,0,0.5);
        width: 21cm;
        height: 29.7cm;
        padding: 15px;
        break-after: page;
        page-break-after: always;
    }
    .coverPage {
        height: auto;
        min-height: 29.7cm;
    }
    .pagePrint:last-child {
        break-after: auto;
        page-break-after: auto;
    }

    /*
        A sheet exactly as tall as the paper leaves a sliver over the edge after rounding and prints a
        blank page behind every real one. Each sheet now ends in an explicit page break, so a hair
        under A4 is enough.
     */
    @media print {
        .pagePrint {
            margin: 0;
            box-shadow: none;
            height: 29.6cm;
        }
        .coverPage {
            height: auto;
            min-height: 29.6cm;
        }
    }
</style>
