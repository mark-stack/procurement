<script setup>
    //General Imports
    import {computed, ref, shallowRef, toRefs, watch} from "vue";
    import {useForm, usePage} from "@inertiajs/vue3";

    //Component Imports
    import Modal from "@/Layouts/Modal.vue";
    import ConfirmModal from "@/Components/Modals/ConfirmModal.vue";
    import CustomProductForm from "@/Components/CustomProductForm.vue";
    import useConfirm from "@/Shared/useConfirm.js";

    //Props
    const props = defineProps({
        width: String,
        project: Object,
        bomData: Object,
        refreshModalBom: Boolean,
        modalCanUpload: Boolean,
        /**
         * The payload is fetched before this opens. Say so when that fetch failed,
         * rather than showing the same empty state as a project with no BOM yet.
         */
        loadFailed: Boolean,
    });

    /**
     * Just the data component of the payload, and only when it belongs to this project.
     * Everything below reads through here, so a payload for another project - or none
     * at all - degrades to an empty modal instead of a null dereference.
     */
    const bom = computed(() => {
        const payload = props.bomData;

        return (payload && props.project && payload.project_id === props.project.id)
            ? payload.data
            : null;
    });

    //Derived state
    const hasClarifications = computed(() => (bom.value?.partialProductMatches?.length ?? 0) > 0);
    const hasUserCustomProducts = computed(() => (bom.value?.requiresCustom?.length ?? 0) > 0);
    const hasMaterialList = computed(() => (bom.value?.materialListRows?.length ?? 0) > 0);
    const materialListRows = computed(() => bom.value?.materialListRows ?? []);
    const unimportedItems = computed(() => bom.value?.unimportedItems ?? {notRecognised: [], otherPlan: [], couldNotBeRead: [], unclassified: [], possiblyMissed: [], noDescription: [], suggested: [], extended: [], assumedUnits: [], zeroQuantity: [], implausible: []});

    //Forms
    const formStore = useForm({
        excel: null,
    });
    /**
     * These are rebuilt from scratch on every redownload, so they are held in a ref -
     * reassigning a bare "let" leaves the template rendering the form it started with.
     */
    const formClarifications = shallowRef(buildForm(bom.value?.partialProductMatches));
    const formCustomisations = shallowRef(buildForm(bom.value?.requiresCustom));
    const formBulkActions = useForm({
        selectedRawMaterialQuoteIds: [],
    });

    //Shared data
    const warning = computed(() => usePage().props.flash?.warning);

    //Variables
    const emit = defineEmits(['redownload']);
    const isDragging = ref(false);
    const uploading = ref(false);
    const fileInput = ref(null);
    const uploadError = ref(null);
    const showClarifications = ref(hasClarifications.value);
    const showUserCustomProducts = ref(hasUserCustomProducts.value);
    const business = usePage().props.auth.business;
    const freezeView = ref(false);

    //Shared Methods
    import shared from "@/Shared/shared.js";
    import waitForUploadImport from "@/Shared/waitForUploadImport.js";
    import useImportProgress from "@/Shared/useImportProgress.js";
    import ImportProgress from "@/Components/ImportProgress.vue";
    const {progress: importProgress, reset: resetImportProgress, onProgress: onImportProgress} = useImportProgress();
    const {confirmDialog, askToConfirm, confirmDialogAccepted, confirmDialogCancelled} = useConfirm();

    //Selection
    const selectableRowIds = computed(() => materialListRows.value
        .filter(row => !row.status)
        .map(row => row.id));

    //Derived from the selection itself, so ticking rows one by one keeps the header honest
    const allChecked = computed(() => selectableRowIds.value.length > 0
        && selectableRowIds.value.every(id => formBulkActions.selectedRawMaterialQuoteIds.includes(id)));

    const someChecked = computed(() => formBulkActions.selectedRawMaterialQuoteIds.length > 0 && !allChecked.value);

    //Methods
    const triggerFileInput = () => {
        fileInput.value.click();
    };

    const handleDragOver = () => {
        isDragging.value = true;
    };

    const handleDragLeave = () => {
        isDragging.value = false;
    };

    const handleDrop = (event) => {
        isDragging.value = false;
        const file = event.dataTransfer.files[0];
        if(file){
            formStore.excel = file;
            processFile(file);
        }
    };

    function buildForm(rows){
        return useForm(Object.assign({}, rows ?? [], {deletedIds:[]}));
    }

    function processFile(file){
        /**
         * Match the server's rule (mimes:xlsx,xls|max:2048). Browsers report .xls under
         * several MIME types and sometimes none at all, so go by the extension - the old
         * MIME allow-list rejected valid .xls files the server would have accepted.
         */
        if(!/\.(xlsx|xls)$/i.test(file.name)){
            failUpload("That doesn't look like a spreadsheet. Please upload a .xlsx or .xls material list.");
            return;
        }

        if(file.size > 2048 * 1024){
            failUpload("That file is over 2MB. Please upload a smaller material list.");
            return;
        }

        uploadError.value = null;

        let url = route("projects.products.store",props.project.id);

        formStore.post(url, {
            preserveScroll: true,
            onSuccess: async () => {
                clearFileInput();

                //Accepted, and being imported by a worker: stay on the spinner until it says
                const uploadId = usePage().props.flash?.upload;

                if(uploadId){
                    const result = await waitForUploadImport(uploadId, {onProgress: onImportProgress});

                    if(!result.succeeded){
                        uploading.value = false;
                        freezeView.value = false;
                        uploadError.value = result.message ?? "The upload failed. Please try again.";

                        return;
                    }
                }

                uploading.value = false;

                //Re-download
                reloadAndDownloadModal();
            },
            onError: errors => {
                uploading.value = false;
                //Nothing is being recalculated any more, so stop showing that it is
                freezeView.value = false;
                uploadError.value = errors.excel ?? "The upload failed. Please try again.";
                clearFileInput();
            },
        });

        resetImportProgress();
        uploading.value = true;
        freezeView.value = true;
    }

    function failUpload(message){
        uploadError.value = message;
        formStore.excel = null;
        clearFileInput();
    }

    function clearFileInput() {
        const fileInput = document.getElementById("dropzone-file");
        if(fileInput){
            fileInput.value = ""; // Clear the file input
        }
    }

    function handleFileSelect(){
        const file = formStore.excel;
        if(file){
            processFile(file);
        }
    }

    function submitCustomisations(){
        let url = route("raw.material.quote.customisations");
        formCustomisations.value.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                //Hide customisations
                showUserCustomProducts.value = false;

                //Re-download
                reloadAndDownloadModal();
            },
        });
    }

    function submitClarifications(){
        let url = route("raw.material.quote.clarifications");
        formClarifications.value.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                reloadAndDownloadModal();
            },
        });
    }

    function reloadAndDownloadModal(){
        freezeView.value = true;

        emit("redownload",props.project);
    }

    function isNumeric(value) {
        return !isNaN(value) && !isNaN(parseFloat(value));
    }

    function deleteOneClarification(rawMaterialQuoteId){
        askToConfirm({
            title: "Delete this item?",
            message: "It will be dropped from this project's material list when you save.",
            confirmLabel: "Delete item",
            tone: "danger",
            onConfirmed: () => {
                //Add to list of "promise to delete" to actually delete after submitting form
                formClarifications.value.deletedIds.push(rawMaterialQuoteId);

                //If delete all the items, then auto submit the form
                if((bom.value?.partialProductMatches?.length ?? 0) === formClarifications.value.deletedIds.length){
                    submitClarifications();
                }
            },
        });
    }

    function isDeletedCustomisation(id){
        return formCustomisations.value.deletedIds?.includes(id) ?? false;
    }

    function deleteOneCustomisation(rawMaterialQuoteId){
        askToConfirm({
            title: "Delete this item?",
            message: "It will be dropped from this project's material list when you save.",
            confirmLabel: "Delete item",
            tone: "danger",
            onConfirmed: () => {
                //Add to list of "promise to delete" to actually delete after submitting form
                formCustomisations.value.deletedIds.push(rawMaterialQuoteId);

                //If delete all the items, then auto submit the form
                if((bom.value?.requiresCustom?.length ?? 0) === formCustomisations.value.deletedIds.length){
                    submitCustomisations();
                }
            },
        });
    }

    function showTable(){
        /*
         * A colleague is never shown the clarification or custom-product forms, so for them the
         * table is the whole modal. Without this branch, opening somebody else's half-finished
         * import gave an empty box: the forms were suppressed and the table was suppressed behind
         * them too.
         */
        if(!canEditRows.value){
            return hasMaterialList.value;
        }

        return !hasClarifications.value && !hasUserCustomProducts.value && hasMaterialList.value;
    }

    function isDeletedClarification(id){
        return formClarifications.value.deletedIds?.includes(id) ?? false;
    }

    function submitBulkDelete(){
        let url = route("raw.material.quote.bulk.destroy");
        formBulkActions.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                formBulkActions.selectedRawMaterialQuoteIds = [];
                clearFileInput();

                //Re-download
                reloadAndDownloadModal();
            },
            onError: () => {
                uploading.value = false;
                freezeView.value = false;
                formBulkActions.selectedRawMaterialQuoteIds = [];
                clearFileInput();
            },
        });
    }

    function toggleMasterCheckbox(){
        //Uncheck all
        if(allChecked.value){
            formBulkActions.selectedRawMaterialQuoteIds = [];
        }
        //Check all
        else{
            formBulkActions.selectedRawMaterialQuoteIds = [...selectableRowIds.value];
        }
    }

    function toggleCheckbox(id){
        const index = formBulkActions.selectedRawMaterialQuoteIds.indexOf(id);
        if (index > -1) {
            // If the number exists, remove it
            formBulkActions.selectedRawMaterialQuoteIds.splice(index, 1);
        }
        else {
            // If the number doesn't exist, add it
            formBulkActions.selectedRawMaterialQuoteIds.push(id);
        }
    }

    function displayLength(row){
        let displayLength = "";

        //Bundle
        if(row.nesting_algo !== "BUNDLE"){
            displayLength = parseFloat(row.length_required).toLocaleString();
        }

        return displayLength;
    }

    function displayQuantity(row){
        /**
         * Bundled items are counted, not measured, so they read as whole numbers.
         */
        const quantity = parseFloat(row.sub_qty);

        return Number.isInteger(quantity) ? quantity.toLocaleString() : quantity.toFixed(2);
    }

    function displayProductMatches(row){
        /**
         * A row with no matched product is either awaiting a custom product or sits
         * outside the current plan. Either way "user-custom" is an internal token, not
         * something to print at the user.
         */
        return row['product']
            ? row.product.product_derived_label
            : "no matching product yet";
    }

    function getUnitDisplay(row,slash){
        let unitDisplay = "";

        if(row.nesting_algo === "METERAGE"){
            unitDisplay =  slash ? "/mm" : "mm";
        }
        if(row.nesting_algo === "AREA"){
            unitDisplay =  slash ? "/mm" : "mm";
        }
        if(row.nesting_algo === "BUNDLE"){
            unitDisplay =  slash ? "/each" : "";
        }

        return unitDisplay;
    }

    function canUpload(){
        /**
         * 1) Nesting stage only (nesting card).
         * 2) Don't show whilst clarifying or doing custom products
         */
        return props.modalCanUpload && !hasClarifications.value && !hasUserCustomProducts.value;
    }

    function canDelete(){
        /**
         * Nesting stage only (nesting card).
         */
        return props.modalCanUpload;
    }

    /**
     * Whether this modal may change the material list at all.
     *
     * modalCanUpload is the owner test (PrerequisiteConditions::uploadMaterials), and it used to
     * govern only the dropzone and the row-delete checkboxes. The clarification and custom-product
     * forms below rendered for anyone who could open the modal - which is everyone, because the
     * Nesting column is shared - and their endpoints scoped to the business rather than the owner.
     * So the one thing a colleague could not do to your BOM was add to it, while committing your
     * product choices and deleting rows outright went through. The server refuses those now, and
     * a form that can only answer 403 has no business being drawn.
     */
    const canEditRows = computed(() => props.modalCanUpload);

    //Whose project this is, for a modal that opens on every colleague's work as readily as your own
    const isMine = computed(() => props.project?.user_id === usePage().props.auth.user?.id);

    const ownerName = computed(() => {
        /*
         * Two shapes reach this modal: a kanban card, where ProjectResource carries the whole user
         * object as "projectManager", and the unfinished-imports list, where
         * UnfinishedImportResource carries just the name.
         */
        const projectManager = props.project?.projectManager?.name ?? props.project?.projectManagerName;

        return projectManager ? shared.capitalizeWords(projectManager) : "another project manager";
    });

    /**
     * Who uploaded this material list, when that was not the manager it belongs to - a draftsman
     * detailing the job for a colleague. Both resources that reach this modal carry the name.
     *
     * It changes two sentences below, because it changes who may act: the uploader can add to the
     * list and finish its clarifications as well as the manager can (see
     * PrerequisiteConditions::uploadMaterials), so "only they can change it" would be untrue, and a
     * colleague reading it would go and ask the one person who has never seen the spreadsheet.
     */
    const uploaderName = computed(() => {
        const uploader = props.project?.uploadedByName;

        return uploader ? shared.capitalizeWords(uploader) : null;
    });

    //Uploaded by this user, for a project that belongs to somebody else
    const uploadedByMe = computed(
        () => !!props.project?.created_by_user_id
            && props.project.created_by_user_id === usePage().props.auth.user?.id
    );

    //Watcher
    const { refreshModalBom } = toRefs(props);
    watch(refreshModalBom, () => {
        //The redownload has landed (or failed) - either way nothing is calculating now
        freezeView.value = false;

        showClarifications.value = hasClarifications.value;
        showUserCustomProducts.value = hasUserCustomProducts.value;

        formClarifications.value = buildForm(bom.value?.partialProductMatches);
        formCustomisations.value = buildForm(bom.value?.requiresCustom);
    });
</script>

<template>
    <Modal :fakeModal="false" redirect="current" ariaLabel="Bill of Materials">
        <!-- A hard pixel width would overflow a phone, so it is only ever a ceiling -->
        <div class="w-full" :style="'max-width:'+width+'px'">

            <div class="dark:bg-gray-900 rounded-xl">
                <div class="pt-4 pb-4 mx-auto text-center">
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100">
                        Bill of Materials
                    </h1>

                    <!--
                        Whose list this is. The modal opens on any colleague's project from the
                        shared Nesting column and named neither the project nor its owner, so a
                        read-only one was indistinguishable from your own with the upload missing.
                    -->
                    <p v-if="project" class="mt-1 text-sm text-gray-500">
                        {{ shared.capitalizeWords(project.name) }}
                        <span v-if="!isMine">
                            · {{ ownerName }}'s project<template v-if="uploadedByMe">, uploaded by you</template>
                        </span>
                    </p>

                    <!--
                        And why there is nothing to press on it. Said once, here, rather than left
                        as an absence for the reader to interpret.
                    -->
                    <div
                        v-if="project && !canEditRows"
                        class="mx-5 mt-3 flex gap-2 rounded-lg border border-gray-200 bg-gray-50 px-4 py-2.5 text-left text-xs leading-relaxed text-gray-600"
                    >
                        <i class="fa-solid fa-circle-info mt-0.5 flex-none text-gray-400"></i>
                        <span v-if="!isMine">
                            You can read {{ ownerName }}'s material list here, but only they<template
                                v-if="uploaderName"
                            > and {{ uploaderName }}, who uploaded it,</template> can add to it or
                            change it.
                            <template v-if="hasClarifications || hasUserCustomProducts">
                                Some rows are still waiting on
                                {{ uploaderName ? 'one of them' : 'them' }} to confirm the exact product.
                            </template>
                        </span>
                        <span v-else>
                            This material list can no longer be changed - the project has been nested, or
                            marked done. Re-nest its batch first if you need to edit it.
                        </span>
                    </div>

                    <div
                        v-if="freezeView"
                        class="min-h-[300px] p-20 text-gray-700"
                        :class="uploading ? 'flex flex-col items-center justify-center gap-3 text-center' : 'italic'"
                    >
                        <template v-if="uploading">
                            <div class="w-12 h-12 rounded-full animate-spin border-4 border-solid border-blue-500 border-t-transparent"></div>
                            <span class="block font-bold text-xl">Reading your material list...</span>
                            <ImportProgress :progress="importProgress" />
                        </template>
                        <template v-else>
                            <span class="block font-bold text-xl">Calculating...</span>
                            <span class="block text-lg">“Patience is bitter, but its fruit is sweet.”</span>
                        </template>
                    </div>
                    <div v-else class="pt-5">
                        <!-- Drag n drop  -->
                        <div
                            v-if="canUpload()"
                            class="px-5"
                        >
                            <!-- Rectangle -->
                            <div>
                                <div
                                    id="dropzone"
                                    @click="triggerFileInput"
                                    @dragover.prevent="handleDragOver"
                                    @dragleave="handleDragLeave"
                                    @drop.prevent="handleDrop"
                                    class="border-2 text-gray-600 hover:text-gray-700 bg-gray-50 hover:bg-gray-100 border-gray-400 hover:border-gray-500 border-dashed font-semibold text-lg"
                                    :class="isDragging ? 'bg-gray-100' : 'bg-gray-50'"
                                    :style="(formStore.processing ? 'pointer-events: none;' : '')"
                                >
                                    <div class="w-full mx-auto text-center">
                                        <div v-if="uploading" class="text-green-500">
                                            <div class="flex gap-x-2 justify-center load-6">
                                                <div class="letter-holder">
                                                    <div class="l-1 letter">I</div>
                                                    <div class="l-2 letter">m</div>
                                                    <div class="l-3 letter">p</div>
                                                    <div class="l-4 letter">o</div>
                                                    <div class="l-5 letter">r</div>
                                                    <div class="l-6 letter">t</div>
                                                    <div class="l-7 letter">i</div>
                                                    <div class="l-8 letter">n</div>
                                                    <div class="l-9 letter">g</div>
                                                    <div class="l-10 letter">.</div>
                                                    <div class="l-11 letter">.</div>
                                                    <div class="l-12 letter">.</div>
                                                </div>
                                                <div>
                                                    it can take 10 seconds or so
                                                </div>
                                            </div>
                                        </div>
                                        <div v-else class="text-gray-700">
                                            {{isDragging ? 'Drop it here!' : 'Material list in Excel format: Click to upload, or drag & drop here'}}
                                        </div>
                                    </div>
                                </div>
                                <input
                                    id="dropzone-file"
                                    type="file"
                                    ref="fileInput"
                                    accept=".xlsx,.xls"
                                    @input="formStore.excel = $event.target.files[0]; handleFileSelect()"
                                    hidden
                                />
                            </div>

                            <!-- Upload problems: a rejected file, or what the server said -->
                            <div v-if="uploadError || warning" class="text-center text-orange-500 mt-2">
                                {{uploadError || warning}}
                            </div>
                        </div>

                        <!-- The fetch behind this modal failed -->
                        <div
                            v-if="loadFailed"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-red-50 text-red-700 text-left"
                        >
                            <p class="font-sans text-sm">
                                This project's material list couldn't be loaded. Please close the modal and try again.
                            </p>
                        </div>

                        <!--
                            Items the import could not use. Kept above the section switch: they
                            matter most when nothing imported at all, and that is exactly when
                            the table below is not rendered.
                        -->
                        <div
                            v-if="unimportedItems.notRecognised.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff2b2] text-[#7c620c] text-left"
                        >
                            <p class="font-sans text-xs">
                                Items from your uploaded BOM's for this project that are not recognised as linear stock:
                                <br><span class="text-sm">{{unimportedItems.notRecognised.join(", ")}}</span>
                            </p>
                        </div>

                        <div
                            v-if="unimportedItems.otherPlan.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff2b2] text-[#7c620c] text-left"
                        >
                            <p class="font-sans text-xs">
                                Items recognised but not covered by your current plan:
                                <br><span class="text-sm">{{unimportedItems.otherPlan.join(", ")}}</span>
                            </p>
                        </div>

                        <!--
                            Recognised, but something on the row could not be read - most often a
                            length cell holding a dash, an "N/A" or a broken formula. These used to
                            end the import at that row and be reported as a template failure.
                        -->
                        <div
                            v-if="unimportedItems.couldNotBeRead.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff2b2] text-[#7c620c] text-left"
                        >
                            <p class="font-sans text-xs">
                                We couldn't read these - most often a length cell holding a dash, an "N/A" or a broken formula:
                                <br><span class="text-sm">{{unimportedItems.couldNotBeRead.join(", ")}}</span>
                            </p>
                        </div>

                        <!--
                            Lines inside the table that read as no kind of steel. Most are headings
                            and notes; one that is not is a real part we could not read, which used
                            to vanish without a word.
                        -->
                        <div
                            v-if="unimportedItems.unclassified.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff2b2] text-[#7c620c] text-left"
                        >
                            <p class="font-sans text-xs">
                                {{unimportedItems.unclassified.length}} line(s) in your BOM were not recognised as steel and were left out. If any of these is a part you need, please check it:
                                <br><span class="text-sm">{{unimportedItems.unclassified.join(", ")}}</span>
                            </p>
                        </div>

                        <!--
                            Below where the table ended, and reading as a material. The end-of-table
                            rule may have stopped short of these.
                        -->
                        <div
                            v-if="unimportedItems.possiblyMissed.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff2b2] text-[#7c620c] text-left"
                        >
                            <p class="font-sans text-xs">
                                These lines sit below the end of the table we read and look like steel, so they may have been missed:
                                <br><span class="text-sm">{{unimportedItems.possiblyMissed.join(", ")}}</span>
                            </p>
                        </div>

                        <!--
                            Inside the table, with a length and nothing where the description goes.
                            A column that is out of line looks like this.
                        -->
                        <div
                            v-if="unimportedItems.noDescription.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff2b2] text-[#7c620c] text-left"
                        >
                            <p class="font-sans text-xs">
                                These lines have a length but no description, so they were left out:
                                <br><span class="text-sm">{{unimportedItems.noDescription.join(", ")}}</span>
                            </p>
                        </div>

                        <!--
                            What the lines that were left out may have meant, checked against the
                            catalogue. Suggestions only: nothing here has been imported.
                        -->
                        <div
                            v-if="unimportedItems.suggested.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#e8f1ff] text-[#1d3f72] text-left"
                        >
                            <p class="font-sans text-xs">
                                Suggested readings of lines we left out - fix them in your sheet and upload again if they are right:
                                <br><span class="text-sm">{{unimportedItems.suggested.join("; ")}}</span>
                            </p>
                        </div>

                        <!--
                            Information rather than a fault: the list carried on below a gap and was
                            read on, which the end-of-table rule alone would have stopped at.
                        -->
                        <div
                            v-if="unimportedItems.extended.length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#e8f1ff] text-[#1d3f72] text-left"
                        >
                            <p class="font-sans text-xs">
                                {{unimportedItems.extended.join("; ")}} - worth a glance that nothing below it was left out.
                            </p>
                        </div>

                        <!-- The sheet itself says 0 of these, so none was imported -->
                        <div
                            v-if="(unimportedItems.zeroQuantity ?? []).length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#e8f1ff] text-[#1d3f72] text-left"
                        >
                            <p class="font-sans text-xs">
                                The sheet gives a quantity of 0 for these, so none were imported: {{unimportedItems.zeroQuantity.join(", ")}}
                            </p>
                        </div>

                        <!-- Imported, but asking for something that is more likely a typo than a real order -->
                        <div
                            v-if="(unimportedItems.implausible ?? []).length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff4e0] text-[#6b4a10] text-left"
                        >
                            <p class="font-sans text-xs">
                                These were imported, but the size or quantity looks unusually large - check them against your sheet before ordering: {{unimportedItems.implausible.join("; ")}}
                            </p>
                        </div>

                        <!-- A bare length under 20 was read as metres: right nearly always, a thousand times out when not -->
                        <div
                            v-if="(unimportedItems.assumedUnits ?? []).length > 0"
                            class="mx-5 mt-2 rounded-lg py-2 px-4 bg-[#fff4e0] text-[#6b4a10] text-left"
                        >
                            <p class="font-sans text-xs">
                                {{unimportedItems.assumedUnits.join("; ")}} - the sheet gave no unit, so these were read as metres. If any are millimetres, fix the sheet and upload again.
                            </p>
                        </div>

                        <!-- Clarifications / User custom products / Table-->
                        <!-- Each section owns its own scrolling, so there is never a scrollbar inside a scrollbar -->
                        <div class="pl-5 pr-1">
                            <!-- Clarifications  -->
                            <section
                                v-if="showClarifications && hasClarifications && canEditRows"
                                class="min-h-[300px] max-h-[50vh] overflow-y-auto pl-5"
                            >
                                <h2 class="font-bold text-lg">Exact product clarifications</h2>
                                <form @submit.prevent="submitClarifications()">
                                    <template v-for="(item,index) in formClarifications" :key="'clarification-'+index">
                                        <div v-if="isNumeric(index) && !isDeletedClarification(item.data.id)" class="mt-5">
                                            <p class="italic font-bold text-left">"{{item.data.description}}" <span class="text-red-500 ml-2" style="cursor: pointer;" @click="deleteOneClarification(item.data.id)"><i class="fa-solid fa-xmark"></i></span></p>
                                            <div class="grid grid-cols-1 sm:grid-cols-3 text-left">
                                                <div v-for="(option,option_index) in item.options" :key="'option-'+index+'-'+option_index">
                                                    <label>
                                                        <input
                                                            v-model="formClarifications[index]['selected']"
                                                            type="radio"
                                                            :name="index"
                                                            :value="option_index"
                                                            required
                                                        >
                                                        {{ option.product_derived_label }}
                                                    </label>
                                                </div>
                                                <label v-if="business.allow_custom_products">
                                                    <input
                                                        v-model="formClarifications[index]['selected']"
                                                        type="radio"
                                                        :name="index"
                                                        value="customise"
                                                        required
                                                    >
                                                    Custom (next step)
                                                </label>
                                            </div>
                                        </div>
                                    </template>

                                    <button
                                        type="submit"
                                        class="bg-green-500 rounded px-2 py-1"
                                        :disabled="formClarifications.processing"
                                    >
                                        {{formClarifications.processing ? 'Saving..' : 'Save all'}}
                                    </button>
                                </form>
                            </section>

                            <!-- User custom products -->
                            <section
                                v-else-if="showUserCustomProducts && hasUserCustomProducts && canEditRows"
                                class="min-h-[300px] max-h-[50vh] overflow-y-auto"
                            >
                                <h2 class="font-bold text-lg">Custom products (add to price book)</h2>
                                <p class="mb-3 text-gray-600">
                                    This action is just required once. It will be added to the price book for you and other members in your company.
                                </p>

                                <form @submit.prevent="submitCustomisations()">
                                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                                        <template v-for="(item,index) in formCustomisations" :key="'custom-product-form-'+index">
                                            <CustomProductForm
                                                v-if="isNumeric(index) && !isDeletedCustomisation(item.data.id)"
                                                class="mt-3 text-left"
                                                :item="item"
                                                :index="index"
                                                :form="formCustomisations"
                                                :allMeasurements="bom.allMeasurements"
                                                :formDependentData="bom.formDependentData"
                                                :allGrades="bom.allGrades"
                                                :nestingGroups="bom.nestingGroups"
                                                @deleteOneCustomisation="id => deleteOneCustomisation(id)"
                                            />
                                        </template>
                                    </div>

                                    <button
                                        type="submit"
                                        class="bg-green-500 rounded px-2 py-1"
                                        :disabled="formCustomisations.processing"
                                    >
                                        {{ formCustomisations.processing ? 'Saving...' : 'Save all' }}
                                    </button>
                                </form>
                            </section>

                            <!-- table -->
                            <section
                                v-else-if="showTable()"
                                class="min-h-[300px] text-left"
                            >
                                <button
                                    v-if="canDelete()"
                                    :disabled="formBulkActions.selectedRawMaterialQuoteIds.length === 0"
                                    @click="submitBulkDelete()"
                                    :class="formBulkActions.selectedRawMaterialQuoteIds.length === 0 ? 'text-gray-500' : ''"
                                    class="text-sm bg-red-200 px-2 py-1 rounded"
                                >
                                    Delete Selected ({{formBulkActions.selectedRawMaterialQuoteIds.length}})
                                </button>

                                <div class="flex flex-col">
                                    <div class="inline-block min-w-full py-2 align-middle">
                                        <div class="overflow-hidden border border-gray-200 dark:border-gray-700 md:rounded-lg">
                                            <div class="relative overflow-auto max-h-[45vh]">
                                                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-left">
                                                    <thead class="sticky top-0 bg-gray-50 dark:bg-gray-800">
                                                    <tr>
                                                        <th scope="col" class=" py-3.5 px-4 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                            <div class="flex items-center gap-x-3">
                                                                <input
                                                                    v-if="canDelete()"
                                                                    id="masterCheckbox"
                                                                    @change="toggleMasterCheckbox()"
                                                                    type="checkbox"
                                                                    :checked="allChecked"
                                                                    :indeterminate="someChecked"
                                                                    aria-label="Select all deletable rows"
                                                                    class="text-blue-500 border-gray-300 rounded dark:bg-gray-900 dark:ring-offset-gray-900 dark:border-gray-700"
                                                                >
                                                                <span>Description</span>
                                                            </div>
                                                        </th>

                                                        <th scope="col" class="sticky top-0 py-3.5 px-4 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                            <div class="flex items-center gap-x-3">
                                                                <span>Length</span>
                                                            </div>
                                                        </th>

                                                        <th scope="col" class="sticky top-0 py-3.5 px-4 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                            <div class="flex items-center gap-x-3">
                                                                <span>Quantity</span>
                                                            </div>
                                                        </th>

                                                        <th scope="col" class="sticky top-0 py-3.5 px-4 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                            <div class="flex items-center gap-x-3">
                                                                <span>Reference</span>
                                                            </div>
                                                        </th>

                                                        <th scope="col" class="sticky top-0 py-3.5 px-4 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                            <div class="flex items-center gap-x-3">
                                                                <span>Status</span>
                                                            </div>
                                                        </th>
                                                    </tr>
                                                    </thead>
                                                    <tbody class="bg-white divide-y divide-gray-200 dark:divide-gray-700 dark:bg-gray-900">
                                                    <tr v-for="row in materialListRows" :key="row.id">
                                                        <!-- description -->
                                                        <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                            <div class="inline-flex items-center gap-x-3">
                                                                <input
                                                                    v-if="canDelete() && !row.status"
                                                                    :id="'check'+row.id"
                                                                    type="checkbox"
                                                                    :checked="formBulkActions.selectedRawMaterialQuoteIds.includes(row.id)"
                                                                    class="text-blue-500 border-gray-300 rounded dark:bg-gray-900 dark:ring-offset-gray-900 dark:border-gray-700"
                                                                    @change="toggleCheckbox(row.id)"
                                                                >

                                                                <div :class="row.status ? 'ml-7': ''">
                                                                    <div>
                                                                        <!-- Cropped for the column, so the whole description stays available on hover -->
                                                                        <label
                                                                            v-if="canDelete() && !row.status"
                                                                            :for="'check'+row.id"
                                                                            :title="row.description"
                                                                            class="font-medium text-gray-800 dark:text-white"
                                                                        >
                                                                            {{ shared.cropText(row.description) }}
                                                                        </label>
                                                                        <span
                                                                            v-else
                                                                            :title="row.description"
                                                                            class="font-medium text-gray-800 dark:text-white"
                                                                        >
                                                                            {{ shared.cropText(row.description) }}
                                                                        </span>
                                                                        <span class="block text-gray-500">({{ displayProductMatches(row) }})</span>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </td>
                                                        <!-- length -->
                                                        <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                            <div class="inline-flex items-center gap-x-3">
                                                                <div class="flex items-center gap-x-2">
                                                                    <div>
                                                                        <h2 class="font-medium text-gray-800 dark:text-white ">
                                                                            <span v-if="row.nesting_algo === 'AREA'">L: </span>{{ displayLength(row) }}<span class="text-xs">{{getUnitDisplay(row,false)}}</span>
                                                                        </h2>
                                                                        <h2 v-if="row.nesting_algo === 'AREA'" class="font-medium text-gray-800 dark:text-white ">
                                                                            W: {{ parseFloat(row.width_required).toLocaleString() }}<span class="text-xs">{{getUnitDisplay(row,false)}}</span>
                                                                        </h2>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </td>

                                                        <!-- sub qty -->
                                                        <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                            <div class="inline-flex items-center gap-x-3">
                                                                <div class="flex items-center gap-x-2">
                                                                    <div>
                                                                        <h2 class="font-medium text-gray-800 dark:text-white ">
                                                                            {{ displayQuantity(row) }}
                                                                        </h2>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </td>

                                                        <!-- Assembly ref -->
                                                        <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                            <div class="inline-flex items-center gap-x-3">
                                                                <div class="flex items-center gap-x-2">
                                                                    <div>
                                                                        <h2 class="font-medium text-gray-800 dark:text-white italic">
                                                                            {{row.assembly_mark ? ('"'+row.assembly_mark+'"') : ''}}
                                                                        </h2>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </td>

                                                        <!-- Status -->
                                                        <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                            <div class="inline-flex items-center gap-x-3">
                                                                <div class="flex items-center gap-x-2">
                                                                    <div>
                                                                        <h2 class="font-medium text-gray-800 dark:text-white italic">
                                                                            {{ row.status }}
                                                                        </h2>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                    </tbody>
                                                </table>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </section>

                            <!-- Nothing imported yet -->
                            <div
                                v-else-if="!loadFailed"
                                class="min-h-[200px] pt-20 text-gray-600 text-lg"
                            >
                                <template v-if="canUpload()">
                                    Upload your first Bill of Materials above <i class="fa-regular fa-hand-point-up"></i> <i class="fa-regular fa-hand-point-up"></i>
                                </template>
                                <template v-else>
                                    There are no materials on this project yet.
                                </template>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Teleports itself out, so it is only nested here to keep a single root -->
        <ConfirmModal
            v-if="confirmDialog"
            :title="confirmDialog.title"
            :message="confirmDialog.message"
            :confirmLabel="confirmDialog.confirmLabel"
            :tone="confirmDialog.tone"
            @confirm="confirmDialogAccepted()"
            @cancel="confirmDialogCancelled()"
        />
    </Modal>
</template>

<style scoped>
#dropzone {
    width: 100%;
    height: 100px;
    border: 2px dashed #ccc;
    border-radius: 10px;
    text-align: center;
    line-height: 100px;
    /*color: #aaa;*/
    cursor: pointer;
    transition: border-color 0.3s;
}

/*
#dropzone.drop-active {
    border-color: #00f;
    color: #00f;
}
*/

button {
    margin-top: 10px;
}


/* -----------------------------------------
  Loader
-------------------------------------------- */

.load-wrapp p {
    padding: 0 0 20px;
}

.letter {
    float: left;
    font-size: 16px;
}

.load-6 .letter {
    animation-name: loadingF;
    animation-duration: 1.6s;
    animation-iteration-count: infinite;
    animation-direction: linear;
}

.l-1 {
    animation-delay: 0.48s;
}
.l-2 {
    animation-delay: 0.6s;
}
.l-3 {
    animation-delay: 0.72s;
}
.l-4 {
    animation-delay: 0.84s;
}
.l-5 {
    animation-delay: 0.96s;
}
.l-6 {
    animation-delay: 1.08s;
}
.l-7 {
    animation-delay: 1.2s;
}
.l-8 {
    animation-delay: 1.32s;
}
.l-9 {
    animation-delay: 1.44s;
}
.l-10 {
    animation-delay: 1.56s;
}
.l-11 {
    animation-delay: 1.56s;
}
.l-12 {
    animation-delay: 1.56s;
}

@keyframes loadingA {
0% {
    height: 15px;
}
50% {
    height: 35px;
}
100% {
    height: 15px;
}
}

@keyframes loadingB {
0% {
    width: 15px;
}
50% {
    width: 35px;
}
100% {
    width: 15px;
}
}

@keyframes loadingC {
0% {
    transform: translate(0, 0);
}
50% {
    transform: translate(0, 15px);
}
100% {
    transform: translate(0, 0);
}
}

@keyframes loadingD {
0% {
    transform: rotate(0deg);
}
50% {
    transform: rotate(180deg);
}
100% {
    transform: rotate(360deg);
}
}

@keyframes loadingE {
0% {
    transform: rotate(0deg);
}
100% {
    transform: rotate(360deg);
}
}

@keyframes loadingF {
    0% {
        opacity: 0;
    }
    100% {
        opacity: 1;
    }
}

@keyframes loadingG {
    0% {
        transform: translate(0, 0) rotate(0deg);
    }
    50% {
        transform: translate(70px, 0) rotate(360deg);
    }
    100% {
        transform: translate(0, 0) rotate(0deg);
    }
}

@keyframes loadingH {
    0% {
        width: 15px;
    }
    50% {
        width: 35px;
        padding: 4px;
    }
    100% {
        width: 15px;
    }
}

@keyframes loadingI {
    100% {
        transform: rotate(360deg);
    }
}

@keyframes bounce {
    0%,
    100% {
        transform: scale(0);
    }
    50% {
        transform: scale(1);
    }
}

@keyframes loadingJ {
    0%,
    100% {
        transform: translate(0, 0);
    }

    50% {
        transform: translate(80px, 0);
        background-color: #f5634a;
        width: 25px;
    }
}
</style>
