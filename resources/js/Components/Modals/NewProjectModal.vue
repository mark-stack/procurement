<script setup>
    //General Imports
    import {router, useForm, usePage} from "@inertiajs/vue3";

    //Component Imports
    import Modal from "@/Layouts/Modal.vue";
    import ConfirmModal from "@/Components/Modals/ConfirmModal.vue";
    import useConfirm from "@/Shared/useConfirm.js";
    import shared from "@/Shared/shared.js";
    import waitForUploadImport from "@/Shared/waitForUploadImport.js";
    import useImportProgress from "@/Shared/useImportProgress.js";
    import ImportProgress from "@/Components/ImportProgress.vue";
    import ImportAnimation from "@/Components/ImportAnimation.vue";
    import {computed, ref, toRefs, watch} from "vue";

    //Props
    const props = defineProps({
        width: String,
        editProject: Object,
        bomData: Object,
        refreshNewProject: Boolean,
        projectAfterUpload: Object,
        /**
         * The business's other staff, so a new project can be created for the colleague whose job it
         * is - the draftsman uploading a material list for a project manager. See
         * User::colleagueOptions. Empty on a one-person business, and then nothing is asked.
         */
        colleagues: {
            type: Array,
            default: () => [],
        },
        /**
         * The parent keeps this mounted with v-show, so the component has to be told
         * when it is reopened - otherwise the previous attempt's name, files, errors
         * and loading state are still sitting there.
         */
        show: Boolean,
    });

    /**
     * Limits. Kept in step with App\Http\Requests\StoreProjectRequest, which is
     * where they are actually enforced.
     */
    const MAX_FILES = 5;
    const MAX_FILE_BYTES = 1024 * 1024;

    //Matches Project::MAX_NAME_CHARACTERS, which is where it is actually enforced
    const MAX_NAME_CHARACTERS = 120;

    //Forms
    const formProjectCreate = useForm({
        name: "",
        //Who the job is for. Free text, matched to the business's clients on the server
        client: "",
        reference: null,
        date_materials_required: null,
        /*
         * When the shop starts fabricating. Required on the way in - see StoreProjectRequest, which
         * is where it is actually enforced - because it is the fixed point the materials have to beat,
         * and the one date the project manager knows on the day the BOM arrives.
         */
        date_fabrication_begins: null,
        tentative: false,
        excel: [],
        /*
         * Which colleague the job is for. Null is "me", and the edit step never sends it - the
         * project manager of an existing project is not changed from here (UpdateProjectRequest does
         * not accept it), because handing a live job to somebody else is a different decision to
         * saying whose it was in the first place.
         */
        project_manager_id: null,
    });
    let formClarifications = thisDownloadedBomData(props.bomData)
        ? (useForm(Object.assign({}, thisDownloadedBomData(props.bomData).partialProductMatches, {deletedIds:[]})))
        : null;
    let formCustomisations = thisDownloadedBomData(props.bomData)
        ? (useForm(Object.assign({}, thisDownloadedBomData(props.bomData).requiresCustom, {deletedIds:[]})))
        : null;

    //Shared data
    const projectFlashed = computed(() => usePage().props.flash?.project);
    const flashedWarning = computed(() => usePage().props.flash?.warning);
    const supportEmail = computed(() => usePage().props.adminEmail);

    //Variables
    const emit = defineEmits(['closeModal','closeModalOnSuccess','redownload']);
    const showClarifications = ref(hasClarifications());
    const showUserCustomProducts = ref(hasUserCustomProducts());
    const business = usePage().props.auth.business;
    const freezeView = ref(false);
    const fileInput = ref(null);
    //A flash survives in the page props, so it has to be dismissable by hand
    const warningDismissed = ref(false);
    /**
     * The files the last attempt came back unable to read, by name.
     *
     * Held separately from errors.invalid_template because that error is cleared by
     * "Ok, got it" and by touching the file picker, while the file itself stays
     * attached - and a file the user has been told to remove, in a list that gives no
     * sign of which one it is, is worse than no list at all.
     */
    const unreadableFileNames = ref([]);

    //Shared Methods
    const {confirmDialog, askToConfirm, confirmDialogAccepted, confirmDialogCancelled} = useConfirm();

    //Computed
    //What a worker said about an upload it finished after the request that carried it had returned
    const importWarning = ref(null);
    const importing = ref(false);
    //Why the last extra material list was refused before it left the browser, or came back refused
    const addMaterialsError = ref(null);

    /**
     * Whether the upload makes a new project or adds to one that exists.
     *
     * The existing jobs are not sent with the page - they are asked for when the modal opens, see
     * loadAddableProjects - so a page that never opens this modal never pays for the list.
     */
    const mode = ref("new");
    const existingProjectId = ref(null);
    const addableProjects = computed(() => usePage().props.addableProjects ?? []);
    const loadingProjects = ref(false);
    const projectListOpen = ref(false);

    //The business's clients, every project manager's, offered as the user types
    const clientNames = computed(() => usePage().props.clientNames ?? []);
    const clientListOpen = ref(false);
    const clientMatches = computed(() => {
        const typed = (formProjectCreate.client ?? "").trim().toLowerCase();

        //Nothing is offered until two letters are typed
        if (typed.length < 2) return [];

        return clientNames.value
            .filter(name => name.toLowerCase().includes(typed))
            //Typed in full already: offering it back is noise
            .filter(name => name.toLowerCase() !== typed)
            .slice(0, 8);
    });

    /*
     * What the form can work out for itself, so it is not typed afresh on every upload.
     *
     * The last fabrication date and project manager are remembered in this browser and offered again;
     * the name is taken from the first file attached, until somebody types one of their own. All three
     * are only defaults - they are in the fields to be changed.
     */
    const REMEMBERED_KEY = "newProjectDefaults";

    function rememberedDefaults(){
        try{
            return JSON.parse(window.localStorage.getItem(REMEMBERED_KEY)) ?? {};
        }catch(error){
            return {};
        }
    }

    function applyRememberedDefaults(){
        const remembered = rememberedDefaults();
        const today = new Date().toISOString().slice(0, 10);

        //A date already gone is no use as the next job's start
        if(remembered.date && remembered.date >= today){
            formProjectCreate.date_fabrication_begins = remembered.date;
        }

        if(remembered.projectManagerId && props.colleagues.some(colleague => colleague.id === remembered.projectManagerId)){
            formProjectCreate.project_manager_id = remembered.projectManagerId;
        }
    }

    function rememberDefaults(){
        try{
            window.localStorage.setItem(REMEMBERED_KEY, JSON.stringify({
                date: formProjectCreate.date_fabrication_begins,
                projectManagerId: formProjectCreate.project_manager_id,
            }));
        }catch(error){
            //Private mode or a full store: the defaults are a convenience, so losing them is fine
        }
    }

    //"ABC_123_BOM_revB.xlsx" -> "ABC 123 BOM revB"
    function nameFromFile(fileName){
        return fileName
            .replace(/\.(xlsx|xls)$/i, "")
            .replace(/[_]+/g, " ")
            .replace(/\s+/g, " ")
            .trim()
            .slice(0, MAX_NAME_CHARACTERS);
    }

    function pickClient(name){
        formProjectCreate.client = name;
        clientListOpen.value = false;
    }

    function onClientFocusOut(event){
        if(!event.currentTarget.contains(event.relatedTarget)){
            clientListOpen.value = false;
        }
    }

    //Close the list when focus leaves the whole control, not just the button
    function onProjectListFocusOut(event){
        if(!event.currentTarget.contains(event.relatedTarget)){
            projectListOpen.value = false;
        }
    }
    const chosenExistingProject = computed(
        () => addableProjects.value.find(project => project.id === existingProjectId.value) ?? null
    );
    const addingToExisting = computed(() => mode.value === "existing");

    //A new job typed under the name of one that is already live: the same job, which is not a new one
    const matchingExistingProject = computed(() => {
        const typed = (formProjectCreate.name ?? "").trim().toLowerCase();

        if(addingToExisting.value || props.editProject || typed === ""){
            return null;
        }

        return addableProjects.value.find(project => project.name.trim().toLowerCase() === typed) ?? null;
    });

    function addToMatchingProject(){
        existingProjectId.value = matchingExistingProject.value.id;
        mode.value = "existing";
    }
    //Nothing to add to: the tab is disabled rather than opening onto an empty list
    const noProjectsYet = computed(() => !loadingProjects.value && addableProjects.value.length === 0);

    function loadAddableProjects(){
        loadingProjects.value = true;

        router.reload({
            only: ["addableProjects", "clientNames"],
            preserveScroll: true,
            preserveState: true,
            onFinish: () => {
                loadingProjects.value = false;
            },
        });
    }

    //Where the worker has got to
    const {progress: importProgress, reset: resetImportProgress, onProgress: onImportProgress} = useImportProgress();

    const warning = computed(() => (warningDismissed.value ? null : (importWarning.value ?? flashedWarning.value)));

    const oversizedFiles = computed(
        () => formProjectCreate.excel.filter(file => file.size > MAX_FILE_BYTES)
    );

    const tooManyFiles = computed(() => formProjectCreate.excel.length > MAX_FILES);

    const unreadableFiles = computed(
        () => formProjectCreate.excel.filter(file => unreadableFileNames.value.includes(file.name))
    );

    /**
     * Every per-file rule reports under its own key ("excel.0"), which the single
     * errors.excel lookup used to swallow.
     */
    const excelErrors = computed(() => Object.entries(formProjectCreate.errors)
        .filter(([key]) => key === 'excel' || key.startsWith('excel.'))
        .map(([, message]) => message));

    const projectName = computed(() => (formProjectCreate.name ?? "").trim());

    //Who the job is being created for, and whose name to offer as the default
    const authUserName = computed(() => usePage().props.auth?.user?.name ?? "me");

    const chosenProjectManager = computed(
        () => props.colleagues.find(colleague => colleague.id === formProjectCreate.project_manager_id) ?? null
    );

    /**
     * The heading used to read from the input, so clearing the field left the user
     * looking at "Edit " with no clue which project they had opened.
     */
    const editProjectName = computed(() => props.editProject?.name ?? "");

    /**
     * Only the name is rendered in edit mode, so anything else the server rejects
     * has to be surfaced on its own. Filtering here rather than in the template
     * stops the grid reserving a gap-6 row for each error it then hides.
     */
    const otherEditErrors = computed(() => Object.entries(formProjectCreate.errors)
        //The fields the edit form draws report under their own inputs, so they are not "other"
        .filter(([key]) => key !== 'name' && key !== 'date_fabrication_begins')
        .map(([, message]) => message));

    /**
     * The date joins the name in holding the save, but only for a project that already has one.
     *
     * Emptying the field is not a correction - it is what silences the required-by pill, the critical
     * path the card is coloured against, and the warning that chases the Nesting column. The server
     * refuses it (UpdateProjectRequest); this says so before the round trip, and says nothing at all
     * for the older projects that carry no date and are free to be given one or left alone.
     */
    const editDateCleared = computed(() =>
        !!props.editProject?.date_fabrication_begins
        && !formProjectCreate.date_fabrication_begins
    );

    const editSaveDisabled = computed(() =>
        formProjectCreate.processing
        || freezeView.value
        || projectName.value === ""
        || editDateCleared.value
    );

    const editDisabledReason = computed(() => {
        if(formProjectCreate.processing || freezeView.value){
            return null;
        }
        if(projectName.value === ""){
            return "Enter a project name to continue.";
        }
        if(editDateCleared.value){
            return "Every deadline on this job is counted back from its fabrication date. Move it if it is wrong - it can't be left empty.";
        }

        return null;
    });

    /**
     * One label for every step, so a screen reader announced "Add new project" while
     * the dialog was showing the edit form.
     */
    const modalLabel = computed(() => {
        if(isEdit()){
            return "Edit project";
        }
        if(addingToExisting.value && !isClarify() && !isCustomProducts()){
            return "Add materials to a project";
        }
        if(isClarify()){
            return "Clarify project materials";
        }
        if(isCustomProducts()){
            return "Custom products";
        }

        return "Add new project";
    });

    /**
     * Was a manually maintained ref that three call sites had to remember to
     * refresh, and that never saw a change to processing or freezeView at all.
     */
    const saveButtonDisabled = computed(() =>
        formProjectCreate.processing
        || freezeView.value
        || formProjectCreate.excel.length === 0
        || (addingToExisting.value
            ? chosenExistingProject.value === null
            : (projectName.value === "" || !formProjectCreate.date_fabrication_begins))
        || tooManyFiles.value
        || oversizedFiles.value.length > 0
        //Re-posting a file the server has already said it cannot read only fails again
        || unreadableFiles.value.length > 0
    );

    /**
     * A disabled button with no explanation is just a dead end.
     */
    const disabledReason = computed(() => {
        if(formProjectCreate.processing || freezeView.value){
            return null;
        }
        if(addingToExisting.value && chosenExistingProject.value === null){
            return "Choose the project to add to.";
        }
        if(!addingToExisting.value && projectName.value === ""){
            return "Enter a project name to continue.";
        }
        if(!addingToExisting.value && !formProjectCreate.date_fabrication_begins){
            return "Tell us when fabrication begins to continue.";
        }
        if(formProjectCreate.excel.length === 0){
            return "Attach at least one Excel material list to continue.";
        }
        if(tooManyFiles.value){
            return `Remove ${formProjectCreate.excel.length - MAX_FILES} file(s) - a maximum of ${MAX_FILES} can be uploaded at once.`;
        }
        if(oversizedFiles.value.length > 0){
            return "Remove the file(s) over the 1Mb limit to continue.";
        }
        if(unreadableFiles.value.length > 0){
            return "Remove the file(s) we couldn't read to continue - the rest will still be extracted.";
        }

        return null;
    });

    /**
     * Why a file's row is marked, or null if nothing is wrong with it.
     *
     * The size rule is checked here; "couldn't be read" comes back from the server and
     * is kept so the row stays marked once the message above the list is dismissed.
     */
    function fileProblem(file){
        if(file.size > MAX_FILE_BYTES){
            return "Exceeds 1Mb limit - please remove";
        }
        if(unreadableFileNames.value.includes(file.name)){
            return "We couldn't read this one - please remove";
        }

        return null;
    }

    //Shared Methods
    //

    //Methods
    function hasClarifications(){
        return thisDownloadedBomData(props.bomData)
            ? (thisDownloadedBomData(props.bomData).partialProductMatches.length > 0)
            : false;
    }

    function hasUserCustomProducts(){
        return thisDownloadedBomData(props.bomData)
            ? (thisDownloadedBomData(props.bomData).requiresCustom.length > 0)
            : false;
    }

    /**
     * An option's label split into words, each flagged when some other option of the same item
     * lacks it - so "GR250 GALV" against "GR350 BLACK" shows the grade and the finish in bold and
     * leaves the shared "CHS 80nb (Ø88.9x3.2)" plain.
     */
    function optionLabelParts(options, option){
        const split = (o) => String(o.product_derived_label ?? '').split(' ').filter(Boolean);
        const others = options.filter((o) => o !== option).map(split);
        return split(option).map((text) => ({
            text,
            differs: others.length > 0 && others.some((words) => !words.includes(text)),
        }));
    }

    /**
     * The first item still asking, so the modal opens on a choice rather than on the first item's
     * remove button, which is what focus lands on by default - the one control here that discards work.
     */
    function firstOpenClarificationIndex(){
        return Object.keys(formClarifications)
            .filter((key) => isNumeric(key))
            .find((key) => !isDeletedClarification(formClarifications[key].data.id));
    }

    function isDeletedClarification(id){
        let isDeleted = false;

        if(formClarifications.deletedIds !== undefined){
            isDeleted = formClarifications.deletedIds.includes(id);
        }

        return isDeleted;
    }

    function submit(){
        //A new attempt: don't keep showing the last one's warning
        warningDismissed.value = true;

        //...or the last one's verdict on the files, which this attempt is about to replace
        unreadableFileNames.value = [];
        importWarning.value = null;

        /**
         * "required" counts a field of spaces as filled, so without this a project
         * could be saved under a name that is blank everywhere it is displayed.
         */
        formProjectCreate.name = projectName.value;

        //Adding to a project that exists: its own route, one file at a time
        if(!props.editProject && addingToExisting.value){
            submitToExisting();
            return;
        }

        //Edit mode
        if(props.editProject){
            let url = route("projects.update",props.editProject.id);

            /*
             * Only the four fields the edit form is actually about. The form object is shared with
             * create, so without this an edit also posted the attached spreadsheets, the colleague
             * the job is for and the tentative flag - none of which UpdateProjectRequest accepts, and
             * the last of which the edit screen does not even draw. A field that is posted and
             * silently dropped is a field somebody will one day expect to have saved.
             *
             * transform() rather than a hand-built payload, so the form keeps its own errors and
             * processing state against the inputs on screen.
             */
            formProjectCreate
                .transform((data) => ({
                    name: data.name,
                    reference: data.reference,
                    date_materials_required: data.date_materials_required,
                    date_fabrication_begins: data.date_fabrication_begins,
                }))
                .put(url, {
                    preserveScroll: true,
                    onSuccess: () => {
                        //Close modal
                        freezeView.value = false;
                        emit('closeModalOnSuccess');
                    },
                    /*
                     * The transform is sticky, and this same form object is what "add project" posts
                     * next - so it has to be put back or the following create would post four fields
                     * and no spreadsheet.
                     */
                    onFinish: () => formProjectCreate.transform((data) => data),
                });
        }
        /**
         Create mode:
         At this stage there's no project object created.
         This will create the project, extract BOM, then return Project model.
         */
        else{
            //Freeze
            freezeView.value = true;

            let url = route("projects.store");

            formProjectCreate.post(url, {
                preserveScroll: true,
                onSuccess: () => {
                    //A fresh warning from this attempt should be visible
                    warningDismissed.value = false;

                    //Before the reset below: this is what the next upload starts from
                    rememberDefaults();

                    //Read before the reset below, which can clear what the page was handed
                    const uploadId = usePage().props.flash?.upload;

                    /*
                     * The form is cleared only once the upload has worked, and in neither of the
                     * other branches. It used to be cleared here unconditionally, so a file that
                     * then failed in the worker came back to a blank name, a blank date and no
                     * files - the user retyped everything to retry. Nothing is created when the
                     * import fails (the empty project is deleted), so what is held is still
                     * exactly what the next attempt should post.
                     */

                    //Accepted, and being imported by a worker: stay on the spinner until it says
                    if(uploadId){
                        followImport(uploadId);
                    }
                    //Excel upload was valid and successful
                    else if(projectFlashed.value){
                        formProjectCreate.reset();

                        //Download BOM data
                        reloadAndDownloadModal(projectFlashed.value);
                    }
                    //Excel was invalid (prompt to get support help)
                    else{
                        //Hide loader
                        freezeView.value = false;
                    }
                },
                /**
                 * The attached files are deliberately left alone.
                 *
                 * They used to be emptied here, so a duplicate project name - a rejection
                 * that has nothing to do with the spreadsheets, and is fixed by typing in
                 * the field right above them - made the user find and attach every file
                 * again. Nothing is created when the store fails (an unreadable file is
                 * refused before the project is), so what is held here is still exactly
                 * what should be posted on the next attempt.
                 *
                 * A file the server did object to is named in the error above the list -
                 * the 1Mb and 5-file rules mark their own rows, and an unreadable one is
                 * listed by name in the invalid_template box - so the user removes that
                 * one rather than starting over.
                 */
                onError: (errors) => {
                    //Hide loader
                    freezeView.value = false;

                    /*
                     * Which files the server could not read, kept past the dismissal of the
                     * message naming them. The rule reports one message holding every
                     * filename - see ProjectController::store.
                     */
                    unreadableFileNames.value = Array.isArray(errors.invalid_template)
                        ? errors.invalid_template
                        : [];
                },
            });
        }
    }

    /**
     * Put the attached material lists on the project that was chosen, one post per file.
     *
     * ProductController::store takes a single file, so they are sent in turn, each waiting for the
     * worker before the next goes - the same order they were attached in. The first one that is
     * refused stops the rest and says why, rather than half-importing a set and burying the reason.
     */
    async function submitToExisting(){
        const project = chosenExistingProject.value;
        const files = [...formProjectCreate.excel];

        if(!project || files.length === 0){
            return;
        }

        freezeView.value = true;
        addMaterialsError.value = null;

        for(const file of files){
            const outcome = await postOneToExisting(project, file);

            if(!outcome.ok){
                importWarning.value = outcome.message;
                warningDismissed.value = false;
                freezeView.value = false;
                return;
            }

            //A file that went through is no longer waiting to be sent, whatever the next one does
            removeFile(file.name);
        }

        reloadAndDownloadModal({id: project.id, name: project.name});
    }

    function postOneToExisting(project, file){
        return new Promise(resolve => {
            useForm({excel: file}).post(route("projects.products.store", project.id), {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: async () => {
                    const uploadId = usePage().props.flash?.upload;

                    if(!uploadId){
                        const refusal = usePage().props.flash?.warning;
                        resolve(refusal ? {ok: false, message: refusal} : {ok: true});
                        return;
                    }

                    const result = await waitForUploadImport(uploadId, {onProgress: onImportProgress});
                    importing.value = false;
                    resolve(result.succeeded ? {ok: true} : {ok: false, message: result.message});
                },
                onError: errors => resolve({ok: false, message: errors.excel ?? "The upload failed. Please try again."}),
            });

            importing.value = true;
            resetImportProgress();
        });
    }

    /**
     * Wait for a worker to finish reading the files this attempt posted, then do what the request
     * used to do the moment it returned: open the BOM, or say why there is none.
     */
    async function followImport(uploadId){
        importing.value = true;
        resetImportProgress();

        const result = await waitForUploadImport(uploadId, {onProgress: onImportProgress});

        importing.value = false;

        if(result.succeeded && result.project){
            formProjectCreate.reset();
            reloadAndDownloadModal(result.project);
        }
        else{
            importWarning.value = result.message;
            warningDismissed.value = false;
            freezeView.value = false;
        }
    }

    function thisDownloadedBomData(bomData){
        /**
            Get just the data component from payload
         */
        let data = null;

        if(bomData && props.projectAfterUpload){
            if(bomData.project_id === props.projectAfterUpload.id){
                data = bomData.data;
            }
        }

        return data;
    }

    function editMode(){
        //Populate form
        formProjectCreate.name = props.editProject.name;
        formProjectCreate.date_materials_required = props.editProject.date_materials_required;
        //Already trimmed to Y-m-d by ProjectResource - a date input shows nothing for anything else
        formProjectCreate.date_fabrication_begins = props.editProject.date_fabrication_begins;
        formProjectCreate.reference = props.editProject.reference;
        formProjectCreate.tentative = props.editProject.tentative;
    }

    /**
     * Reopening the modal has to start from a clean slate. The editProject watcher
     * only fires when that prop actually changes, so a second "add project" (null
     * to null) left the last attempt's state on screen.
     */
    function resetToInitialState(){
        formProjectCreate.reset();
        formProjectCreate.clearErrors();
        formProjectCreate.excel = [];
        unreadableFileNames.value = [];
        mode.value = "new";
        existingProjectId.value = null;
        projectListOpen.value = false;
        clientListOpen.value = false;
        importWarning.value = null;

        //A close mid-upload used to leave this stuck on the processing screen
        freezeView.value = false;
        warningDismissed.value = true;

        if(props.editProject){
            editMode();
        }
        else{
            applyRememberedDefaults();
            loadAddableProjects();
        }
    }

    function onClose(){
        //Picks and removals that were never saved are lost on close: ask first
        if(isClarify() && hasUnsavedClarifications() && !freezeView.value){
            askToConfirm({
                title: "Discard your choices?",
                message: "You haven't saved your choices for this project's materials. They'll be lost, and the project stays out of batching until you clarify it.",
                confirmLabel: "Discard",
                tone: "danger",
                onConfirmed: closeNow,
            });

            return;
        }

        closeNow();
    }

    function closeNow(){
        //Don't come back to a frozen modal
        freezeView.value = false;

        emit('closeModal');
    }

    function hasUnsavedClarifications(){
        if(!formClarifications){
            return false;
        }

        if(formClarifications.deletedIds.length > 0){
            return true;
        }

        return Object.keys(formClarifications)
            .filter((key) => isNumeric(key))
            .some((key) => formClarifications[key].selected !== null
                && formClarifications[key].selected !== undefined
                //A choice the server pre-ticked from last time is not work that would be lost
                && formClarifications[key].selected !== formClarifications[key].suggested);
    }

    function removeFile(fileName){
        formProjectCreate.excel = formProjectCreate.excel.filter(file => file.name !== fileName);

        /*
         * Forget the verdict along with the file. Names are deduped on the way in, so
         * removing one is the only way the same name comes back - and when it does it is
         * a corrected spreadsheet, which must not arrive already marked unreadable and
         * holding the submit button down.
         */
        unreadableFileNames.value = unreadableFileNames.value.filter(name => name !== fileName);
    }

    function addFiles(files){
        //Add files where unique names
        Object.values(files).forEach(file => {
            //Unique items added
            let exists = formProjectCreate.excel.find(uploadedFile => uploadedFile.name === file.name);
            if(!exists){
                //Add to list (might exceed limit, but user can remove)
                formProjectCreate.excel.push(file);
            }
        });

        //A new job with no name yet is named for its first file, which somebody can type over
        if(!props.editProject && !addingToExisting.value && projectName.value === "" && formProjectCreate.excel.length > 0){
            formProjectCreate.name = nameFromFile(formProjectCreate.excel[0].name);
        }

        //Clear cache
        if(fileInput.value){
            fileInput.value.value = "";
        }
    }

    /**
     * Put another material list on the job being edited, instead of making a new job to hold it.
     *
     * The BOM for a job rarely arrives in one file, and until now the only way to add the rest was a
     * second project - which splits one job across two names, two fabrication dates and two lines on
     * the batch. This posts to the route the old BOM modal used (ProductController::store), which
     * already refuses anything but the manager's own job that is still waiting on the open batch,
     * and then does exactly what a new project does next: waits for the worker, redownloads the BOM
     * and opens the clarifications for whatever the new file added. The edit step has to give way for
     * that, which the parent does by clearing editProject when it answers "redownload".
     *
     * Posts its own one-field form, so a half-typed rename above is left alone and is not sent.
     */
    function addMaterials(file){
        if(!file){
            return;
        }

        addMaterialsError.value = null;
        warningDismissed.value = true;
        importWarning.value = null;

        if(!/\.(xlsx|xls)$/i.test(file.name)){
            addMaterialsError.value = "That doesn't look like a spreadsheet. Please upload a .xlsx or .xls material list.";
            return;
        }

        if(file.size > MAX_FILE_BYTES){
            addMaterialsError.value = "That file is over 1Mb. Please upload a smaller material list.";
            return;
        }

        const form = useForm({excel: file});

        freezeView.value = true;

        form.post(route("projects.products.store", props.editProject.id), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                warningDismissed.value = false;

                const uploadId = usePage().props.flash?.upload;

                if(uploadId){
                    followImport(uploadId);
                }
                else if(projectFlashed.value){
                    reloadAndDownloadModal(projectFlashed.value);
                }
                else{
                    //Refused with a reason, which is the page's warning flash
                    freezeView.value = false;
                }
            },
            onError: errors => {
                freezeView.value = false;
                addMaterialsError.value = errors.excel ?? "The upload failed. Please try again.";
            },
        });
    }

    function onAddMaterialsPicked(event){
        addMaterials(event.target.files?.[0]);
        event.target.value = "";
    }

    function reloadAndDownloadModal(projectFlashed){
        /**
         * Download BOM data like partialProductMatches, nesting, quotes, etc
         */

        freezeView.value = true;

        emit("redownload",projectFlashed);
    }

    function isNumeric(value) {
        return !isNaN(value) && !isNaN(parseFloat(value));
    }

    function submitClarifications(){
        //Freeze
        freezeView.value = true;

        let url = route("raw.material.quote.clarifications");
        formClarifications.post(url, {
            preserveScroll: true,
            onSuccess: () => {
                reloadAndDownloadModal(props.projectAfterUpload);
            },
            onError: () => {
                freezeView.value = false;
            },
        });
    }

    function isAdd(){
        return !editProject.value && !hasClarifications();
    }

    /**
     * Edit wins over every other step. It used to also require !hasClarifications(),
     * so a project still carrying partial matches from an earlier upload opened on
     * the clarifications screen - or, once those had been dismissed, on nothing at
     * all, because no branch of the chain matched.
     */
    function isEdit(){
        return !!editProject.value;
    }

    function isClarify(){
        return showClarifications.value && hasClarifications();
    }

    function isCustomProducts(){
        return showUserCustomProducts.value && hasUserCustomProducts();
    }

    function deleteOneClarification(rawMaterialQuoteId){
        askToConfirm({
            title: "Delete this item?",
            message: "It will be dropped from this project's material list when you save.",
            confirmLabel: "Delete item",
            tone: "danger",
            onConfirmed: () => {
                //Add to list of "promise to delete" to actually delete after submitting form
                formClarifications.deletedIds.push(rawMaterialQuoteId);

            },
        });
    }

    /*
    Watchers
     */
    const { editProject } = toRefs(props);
    watch(editProject, (newVal) => {
        //Edit mode
        if(newVal){
            editMode();
        }
        //New mode
        else{
            formProjectCreate.reset();
            formProjectCreate.clearErrors();
        }
    });

    const { show } = toRefs(props);
    watch(show, (isOpen) => {
        if(isOpen){
            resetToInitialState();
        }
    });

    const { refreshNewProject } = toRefs(props);
    watch(refreshNewProject, () => {
        showClarifications.value = hasClarifications();
        showUserCustomProducts.value = hasUserCustomProducts();

        if(thisDownloadedBomData(props.bomData)){
            /*
              Clarifications
             */
            let partialProductMatches = thisDownloadedBomData(props.bomData).partialProductMatches;
            formClarifications = useForm(Object.assign({}, partialProductMatches, {deletedIds:[]}));
            if(partialProductMatches.length === 0){
               //Close if no clarifications
               freezeView.value = false;
               emit("closeModalOnSuccess")
            }
            else{
                freezeView.value = false;
            }

            /*
              Custom
             */
            let requiresCustom = thisDownloadedBomData(props.bomData).requiresCustom;
            formCustomisations = useForm(Object.assign({}, requiresCustom, {deletedIds:[]}));
            if(requiresCustom.length > 0){
                freezeView.value = false;
            }
        }
        else{
            //The redownload failed or came back for another project - do not sit on "Calculating..."
            freezeView.value = false;
        }
    });
</script>

<template>
    <Modal
        :fakeModal="false"
        redirect="current"
        :open="show"
        :ariaLabel="modalLabel"
        @closeModal="onClose"
    >
        <!-- Fits the viewport on a phone instead of overflowing a fixed 550px -->
        <div :style="{ width: 'min(' + width + 'px, calc(100vw - 2rem))' }">

            <div class="dark:bg-gray-900 rounded-xl">
                <!-- Loading -->
                <div
                    v-if="freezeView"
                    class="flex flex-col items-center justify-center gap-3 text-center text-xl dark:text-gray-100"
                    style="min-height:300px"
                    role="status"
                    aria-live="polite"
                >
                    <ImportAnimation v-if="importing" class="mb-2" />
                    <div v-else class="w-12 h-12 rounded-full animate-spin border-4 border-solid border-blue-500 border-t-transparent"></div>
                    <span>{{ importing ? "Reading your material list..." : "Processing..." }}</span>
                    <ImportProgress v-if="importing" :progress="importProgress" />
                </div>

                <!-- Edit project -->
                <div
                    v-else-if="isEdit()"
                    class="px-6 pt-4 pb-4 mx-auto text-center"
                >
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100">
                        Edit {{ editProjectName }}
                    </h1>

                    <div class="pb-2">
                        <form @submit.prevent="submit()" class="text-left">
                            <div class="grid grid-cols-1 gap-6 mt-4">
                                <!-- Name -->
                                <div>
                                    <label for="edit-project-name" class="text-gray-700 dark:text-gray-200 ml-1">Project Name *</label>
                                    <input
                                        id="edit-project-name"
                                        v-model="formProjectCreate.name"
                                        type="text"
                                        :maxlength="MAX_NAME_CHARACTERS"
                                        class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"
                                        placeholder="Name"
                                        required
                                        :disabled="formProjectCreate.processing || freezeView"
                                    >
                                    <div v-if="formProjectCreate.errors.name" class="text-sm text-red-500">{{ formProjectCreate.errors.name }}</div>

                                    <!--
                                        Every other field is posted back without being shown, so a
                                        rejection on one of those used to fail completely silently.
                                    -->
                                    <p
                                        v-for="(message,index) in otherEditErrors"
                                        :key="'edit-error-'+index"
                                        class="text-sm text-red-500"
                                    >
                                        {{ message }}
                                    </p>
                                </div>

                                <!--
                                    When fabrication begins.

                                    Shown here as well as on the way in, because a date that is
                                    required and then unchangeable is a typo nobody can fix. Required
                                    only for a project that already has one - projects created before
                                    the question was asked carry no date, and the owner must still be
                                    able to rename one without being made to invent a fabrication date
                                    for it. Emptying a date the job does have is the one edit the
                                    server refuses; see editDateCleared.
                                -->
                                <div>
                                    <label for="edit-project-fabrication-date" class="text-gray-700 dark:text-gray-200 ml-1">
                                        When does fabrication begin?{{ editProject?.date_fabrication_begins ? ' *' : '' }}
                                    </label>
                                    <input
                                        id="edit-project-fabrication-date"
                                        v-model="formProjectCreate.date_fabrication_begins"
                                        type="date"
                                        class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"
                                        :required="!! editProject?.date_fabrication_begins"
                                        :disabled="formProjectCreate.processing || freezeView"
                                    >
                                    <div v-if="formProjectCreate.errors.date_fabrication_begins" class="text-sm text-red-500">
                                        {{ formProjectCreate.errors.date_fabrication_begins }}
                                    </div>
                                </div>


                                <!-- submit button -->
                                <div>
                                    <button
                                        type="submit"
                                        :disabled="editSaveDisabled"
                                        style="height:40px"
                                        :class="editSaveDisabled ? 'bg-blue-300 cursor-not-allowed' : 'bg-blue-700 hover:bg-blue-600 focus:outline-none focus:bg-blue-600'"
                                        class="w-full px-4 py-2 text-sm font-medium tracking-wide text-white capitalize transition-colors duration-300 transform rounded-md"
                                    >
                                        Updat{{ (formProjectCreate.processing || freezeView) ? 'ing...' : 'e' }}
                                    </button>
                                    <!-- Say why the button is dead rather than leaving the user guessing -->
                                    <p
                                        v-if="editDisabledReason"
                                        class="text-sm text-gray-500 dark:text-gray-400 mt-2 text-center"
                                    >
                                        {{ editDisabledReason }}
                                    </p>
                                </div>

                                <!--
                                    More material for this job, in place of a second project.

                                    Only where the server says the job can still take it - see
                                    can_add_materials in NestingIndexController::projectCards().
                                -->
                                <div v-if="editProject?.can_add_materials" class="pt-6 mt-2 border-t border-gray-200 dark:border-gray-700">
                                    <p class="ml-1 font-semibold text-gray-700 dark:text-gray-200">Add more materials</p>
                                    <p class="ml-1 mt-1 text-sm text-gray-500 dark:text-gray-400">
                                        Upload another Excel material list to add to this project.
                                    </p>
                                    <label
                                        for="edit-project-add-materials"
                                        class="flex items-center justify-center w-full gap-2 px-3 py-3 mt-3 text-sm font-semibold text-gray-700 transition-colors duration-150 bg-white border-2 border-gray-400 border-dashed cursor-pointer rounded-xl hover:border-blue-400 hover:bg-blue-50 hover:text-blue-800"
                                    >
                                        <i class="fa-solid fa-plus text-xs"></i>
                                        Upload material list
                                    </label>
                                    <input
                                        id="edit-project-add-materials"
                                        type="file"
                                        accept=".xlsx,.xls"
                                        class="sr-only"
                                        :disabled="formProjectCreate.processing || freezeView"
                                        @change="onAddMaterialsPicked"
                                    >
                                    <p v-if="addMaterialsError" class="mt-1 ml-1 text-sm text-red-500">{{ addMaterialsError }}</p>
                                    <p v-else-if="warning" class="mt-1 ml-1 text-sm text-red-500">{{ warning }}</p>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Add project -->
                <div
                    v-else-if="isAdd()"

                    class="px-6 pt-4 pb-4 mx-auto text-center"
                >
                    <h1 class="text-3xl font-semibold text-gray-800 dark:text-gray-100">
                        {{ addingToExisting ? 'Add Materials' : 'Add New Project' }}
                    </h1>

                    <div class="pb-2">
                        <form @submit.prevent="submit()" class="text-left">
                            <!-- New job, or more steel for one that exists -->
                            <div
                                class="grid grid-cols-2 gap-1 p-1 mt-4 text-sm font-semibold bg-gray-100 rounded-lg dark:bg-gray-800"
                                role="group"
                                aria-label="What are you adding?"
                            >
                                <button
                                    type="button"
                                    class="px-3 py-2 transition-colors rounded-md focus:outline-none focus:ring-2 focus:ring-blue-400"
                                    :class="!addingToExisting ? 'bg-white text-blue-700 shadow dark:bg-gray-700 dark:text-blue-300' : 'text-gray-600 dark:text-gray-300'"
                                    :aria-pressed="!addingToExisting"
                                    :disabled="formProjectCreate.processing || freezeView"
                                    @click="mode = 'new'"
                                >
                                    New project
                                </button>
                                <span :title="noProjectsYet ? 'There\'s no projects yet' : null" class="block">
                                    <button
                                        type="button"
                                        class="w-full px-3 py-2 transition-colors rounded-md focus:outline-none focus:ring-2 focus:ring-blue-400 disabled:cursor-not-allowed disabled:opacity-50"
                                        :class="addingToExisting ? 'bg-white text-blue-700 shadow dark:bg-gray-700 dark:text-blue-300' : 'text-gray-600 dark:text-gray-300'"
                                        :aria-pressed="addingToExisting"
                                        :disabled="formProjectCreate.processing || freezeView || noProjectsYet"
                                        @click="mode = 'existing'"
                                    >
                                        Existing project
                                    </button>
                                </span>
                            </div>

                            <div class="grid grid-cols-1 gap-6 mt-4">
                                <!--
                                    Which job the steel is for.

                                    A job whose earlier materials have gone to quoting or ordering
                                    cannot take the new steel into that batch - what is added waits for
                                    the next one - and that is said here, before the file is chosen,
                                    rather than discovered on the cards afterwards.
                                -->
                                <div v-if="addingToExisting">
                                    <label for="existing-project" class="text-gray-700 dark:text-gray-200 ml-1">Project *</label>
                                    <!--
                                        A listbox of our own rather than a <select>: a native one
                                        draws a single line per option, and each row here is a name on
                                        the left and who runs the job on the right.
                                    -->
                                    <div class="relative" @focusout="onProjectListFocusOut">
                                        <button
                                            id="existing-project"
                                            type="button"
                                            class="flex items-center justify-between w-full gap-3 px-4 py-2 text-left bg-white border rounded-md dark:bg-gray-900 dark:border-gray-600 focus:border-blue-400 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40 disabled:opacity-60"
                                            aria-haspopup="listbox"
                                            :aria-expanded="projectListOpen"
                                            :disabled="formProjectCreate.processing || freezeView || loadingProjects"
                                            @click="projectListOpen = !projectListOpen"
                                            @keydown.esc="projectListOpen = false"
                                        >
                                            <span v-if="chosenExistingProject" class="truncate text-gray-700 dark:text-gray-300">
                                                {{ chosenExistingProject.name }}
                                            </span>
                                            <span v-else class="text-gray-400">
                                                {{ loadingProjects ? 'Loading projects...' : 'Choose a project' }}
                                            </span>
                                            <span class="flex items-center gap-3 shrink-0">
                                                <span v-if="chosenExistingProject?.manager" class="text-sm text-gray-500 dark:text-gray-400">
                                                    {{ shared.capitalizeWords(chosenExistingProject.manager) }}
                                                </span>
                                                <i class="fa-solid fa-chevron-down text-xs text-gray-400"></i>
                                            </span>
                                        </button>
                                        <ul
                                            v-if="projectListOpen"
                                            role="listbox"
                                            aria-label="Projects"
                                            class="absolute left-0 right-0 z-20 mt-1 overflow-y-auto bg-white border border-gray-200 rounded-md shadow-lg dark:bg-gray-900 dark:border-gray-700"
                                            style="max-height:240px"
                                            @keydown.esc="projectListOpen = false"
                                        >
                                            <li v-for="project in addableProjects" :key="project.id" role="presentation">
                                                <button
                                                    type="button"
                                                    role="option"
                                                    :aria-selected="project.id === existingProjectId"
                                                    class="flex items-center justify-between w-full gap-3 px-4 py-2 text-left hover:bg-blue-50 focus:bg-blue-50 focus:outline-none dark:hover:bg-gray-800 dark:focus:bg-gray-800"
                                                    :class="project.id === existingProjectId ? 'font-semibold text-blue-700 dark:text-blue-300' : 'text-gray-700 dark:text-gray-300'"
                                                    @click="existingProjectId = project.id; projectListOpen = false"
                                                >
                                                    <span class="min-w-0">
                                                        <span class="block truncate">{{ project.name }}</span>
                                                        <span v-if="project.client" class="block text-xs font-normal text-gray-500 truncate dark:text-gray-400">{{ project.client }}</span>
                                                    </span>
                                                    <span v-if="project.manager" class="text-sm font-normal text-gray-500 shrink-0 dark:text-gray-400">
                                                        {{ shared.capitalizeWords(project.manager) }}
                                                    </span>
                                                </button>
                                            </li>
                                        </ul>
                                    </div>
                                    <p
                                        v-if="!loadingProjects && addableProjects.length === 0"
                                        class="mt-1 text-xs text-gray-500 dark:text-gray-400"
                                    >
                                        You have no live projects to add to yet - create a new one instead.
                                    </p>
                                    <p
                                        v-else-if="chosenExistingProject?.onBatch"
                                        class="p-3 mt-2 text-sm text-blue-900 bg-blue-50 border border-blue-200 rounded-lg dark:bg-blue-950 dark:text-blue-100 dark:border-blue-800"
                                    >
                                        <b>This will be a separate batch.</b>
                                        {{ chosenExistingProject.name }}'s earlier materials are already at the quoting
                                        or ordering stage, so they stay as they were priced. These new materials
                                        go into the next batch and are quoted and ordered on their own.
                                    </p>
                                    <p
                                        v-else-if="chosenExistingProject"
                                        class="mt-1 text-xs text-gray-500 dark:text-gray-400"
                                    >
                                        {{ chosenExistingProject.name }}'s materials are still waiting to be quoted,
                                        so these join them in the same batch.
                                    </p>
                                </div>

                                <!-- Name -->
                                <div v-if="!addingToExisting">
                                    <label for="new-project-name" class="text-gray-700 dark:text-gray-200 ml-1">Project Name *</label>
                                    <input
                                        id="new-project-name"
                                        v-model="formProjectCreate.name"
                                        type="text"
                                        :maxlength="MAX_NAME_CHARACTERS"
                                        class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"
                                        placeholder="Name"
                                        required
                                        :disabled="formProjectCreate.processing || freezeView"
                                    >
                                    <div v-if="formProjectCreate.errors.name" class="text-sm text-red-500">{{ formProjectCreate.errors.name }}</div>
                                    <p v-if="matchingExistingProject" class="mt-1 text-sm text-blue-900">
                                        That is already a live project.
                                        <button type="button" class="font-semibold underline" @click="addToMatchingProject()">
                                            Add these materials to it
                                        </button>
                                    </p>

                                    <!--
                                        No "mark it done and use the name" press here any more: a
                                        finished project no longer holds its name at all, so the
                                        only names left to reject are live ones. See
                                        StoreProjectRequest::finishedProjectHoldingTheName.
                                    -->
                                </div>

                                <!--
                                    Whose job this is.

                                    Only for a business with somebody else on it. A material list is
                                    often uploaded by the draftsman who detailed the job, for the
                                    project manager running it - and the manager is who the board
                                    names, who may rename or retire it, and who every materials
                                    deadline reminder goes to. Defaults to the uploader.
                                -->
                                <div v-if="!addingToExisting && colleagues.length > 0">
                                    <label for="new-project-manager" class="text-gray-700 dark:text-gray-200 ml-1">Project manager</label>
                                    <select
                                        id="new-project-manager"
                                        v-model="formProjectCreate.project_manager_id"
                                        class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"
                                        :disabled="formProjectCreate.processing || freezeView"
                                    >
                                        <!-- null, not your own id - the server reads "nobody else" from it -->
                                        <option :value="null">{{ shared.capitalizeWords(authUserName) }} (me)</option>
                                        <option
                                            v-for="colleague in colleagues"
                                            :key="colleague.id"
                                            :value="colleague.id"
                                        >
                                            {{ shared.capitalizeWords(colleague.name) }}
                                        </option>
                                    </select>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        <template v-if="chosenProjectManager">
                                            The project will be {{ shared.capitalizeWords(chosenProjectManager.name) }}'s
                                            on the board, and their materials deadline to watch. You keep the
                                            upload, so you can add the rest of the materials yourself.
                                        </template>
                                        <template v-else>
                                            Uploading for a colleague? Pick them here and the project is theirs.
                                        </template>
                                    </p>
                                    <div v-if="formProjectCreate.errors.project_manager_id" class="text-sm text-red-500">
                                        {{ formProjectCreate.errors.project_manager_id }}
                                    </div>
                                </div>

                                <!--
                                    When fabrication begins.

                                    Required, unlike every other date this app has ever asked for. The
                                    materials have to be quoted, ordered and delivered before the first
                                    cut, so this is what the whole critical path is measured back from -
                                    and it is the one date the project manager can answer on the day
                                    the material list arrives.
                                -->
                                <div v-if="!addingToExisting">
                                    <div class="grid grid-cols-2 gap-4">
                                        <!-- Client: type to search the business's clients, or enter a new one -->
                                        <div class="relative" @focusout="onClientFocusOut">
                                            <label for="new-project-client" class="text-gray-700 dark:text-gray-200 ml-1">Client</label>
                                            <input
                                                id="new-project-client"
                                                v-model="formProjectCreate.client"
                                                type="text"
                                                autocomplete="off"
                                                role="combobox"
                                                aria-autocomplete="list"
                                                :aria-expanded="clientListOpen && clientMatches.length > 0"
                                                :maxlength="120"
                                                class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"
                                                placeholder="Client name"
                                                :disabled="formProjectCreate.processing || freezeView"
                                                @focus="clientListOpen = true"
                                                @input="clientListOpen = true"
                                                @keydown.esc="clientListOpen = false"
                                            >
                                            <ul
                                                v-if="clientListOpen && clientMatches.length > 0"
                                                role="listbox"
                                                aria-label="Matching clients"
                                                class="absolute left-0 right-0 z-20 mt-1 overflow-y-auto bg-white border border-gray-200 rounded-md shadow-lg dark:bg-gray-900 dark:border-gray-700"
                                                style="max-height:200px"
                                            >
                                                <li v-for="name in clientMatches" :key="name" role="presentation">
                                                    <button
                                                        type="button"
                                                        role="option"
                                                        class="w-full px-4 py-2 text-left text-gray-700 truncate hover:bg-blue-50 focus:bg-blue-50 focus:outline-none dark:text-gray-300 dark:hover:bg-gray-800 dark:focus:bg-gray-800"
                                                        @click="pickClient(name)"
                                                    >
                                                        {{ name }}
                                                    </button>
                                                </li>
                                            </ul>
                                            <div v-if="formProjectCreate.errors.client" class="text-sm text-red-500">
                                                {{ formProjectCreate.errors.client }}
                                            </div>
                                        </div>

                                        <div>
                                            <label for="new-project-fabrication-date" class="text-gray-700 dark:text-gray-200 ml-1">When does fabrication begin? *</label>
                                            <input
                                                id="new-project-fabrication-date"
                                                v-model="formProjectCreate.date_fabrication_begins"
                                                type="date"
                                                class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"
                                                required
                                                :disabled="formProjectCreate.processing || freezeView"
                                            >
                                            <div v-if="formProjectCreate.errors.date_fabrication_begins" class="text-sm text-red-500">
                                                {{ formProjectCreate.errors.date_fabrication_begins }}
                                            </div>
                                        </div>
                                    </div>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        The day the job hits the shop floor. Quoting and delivery are
                                        planned backwards from it.
                                    </p>
                                </div>

                                <!-- Project reference -->
                                <!--                                <div>-->
                                <!--                                    <label class="text-gray-700 dark:text-gray-200 ml-1">Project reference</label>-->
                                <!--                                    <input-->
                                <!--                                        v-model="formProjectCreate.reference"-->
                                <!--                                        type="text"-->
                                <!--                                        class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"-->
                                <!--                                        placeholder="Reference ID"-->
                                <!--                                        required-->
                                <!--                                    >-->
                                <!--                                    <div v-if="formProjectCreate.errors.reference" class="text-sm text-red-500">{{ formProjectCreate.errors.reference }}</div>-->
                                <!--                                </div>-->

                                <!-- Date materials required -->
                                <!--                                <div>-->
                                <!--                                    <label class="text-gray-700 dark:text-gray-200 ml-1">Materials required by</label>-->
                                <!--                                    <input-->
                                <!--                                        v-model="formProjectCreate.date_materials_required"-->
                                <!--                                        type="date"-->
                                <!--                                        class="w-full px-4 py-2 text-gray-700 bg-white border rounded-md dark:bg-gray-900 dark:text-gray-300 dark:border-gray-600 focus:border-blue-400 dark:focus:border-blue-300 focus:outline-none focus:ring focus:ring-blue-300 focus:ring-opacity-40"-->
                                <!--                                        required-->
                                <!--                                    >-->
                                <!--                                    <div v-if="formProjectCreate.errors.date_materials_required" class="text-sm text-red-500">{{ formProjectCreate.errors.date_materials_required }}</div>-->
                                <!--                                </div>-->

                                <!-- BOM upload -->
                                <div class="overflow-y-auto" style="max-height:200px">
                                    <!-- invalid template (ref to admin support)-->
                                    <template v-if="formProjectCreate.errors.invalid_template">
                                        <div class="text-orange-700 dark:text-orange-300 text-sm border-2 border-orange-300 rounded-2xl p-3">
                                            <!-- one file -->
                                            <div v-if="Object.keys(formProjectCreate.errors.invalid_template).length === 1">
                                                <b><i>"{{formProjectCreate.errors.invalid_template[0]}}"</i></b> didn't auto-detect properly. Did this template change?
                                                Please email the file to <a :href="'mailto:'+supportEmail" class="text-orange-700 dark:text-orange-300 font-semibold underline">{{ supportEmail }}</a> to have it re-calibrated quickly.
                                            </div>
                                            <!-- multiple files -->
                                            <div v-else-if="Object.keys(formProjectCreate.errors.invalid_template).length > 1">
                                                The following files didn't auto-detect properly. Did the templates change?
                                                Please email them to <a :href="'mailto:'+supportEmail" class="text-orange-700 dark:text-orange-300 font-semibold underline">{{ supportEmail }}</a> to have them re-calibrated quickly.
                                                <br>
                                                <ul>
                                                    <li v-for="file in formProjectCreate.errors.invalid_template" :key="file">
                                                        - {{file}}
                                                    </li>
                                                </ul>
                                            </div>
                                        </div>
                                        <button
                                            type="button"
                                            class="block mx-auto text-center font-semibold underline mt-2 text-sm dark:text-gray-200"
                                            @click="formProjectCreate.clearErrors('invalid_template')"
                                        >
                                            Ok, got it
                                        </button>
                                    </template>


                                    <template v-if="!formProjectCreate.errors.invalid_template">
                                        <!--
                                            sr-only rather than hidden: display:none takes the input out of
                                            the tab order, which left keyboard and screen reader users with
                                            no way at all to attach a file.
                                        -->
                                        <label
                                            class="inline-block text-blue-700 dark:text-blue-400 font-semibold hover:text-blue-900 dark:hover:text-blue-300 cursor-pointer rounded focus-within:outline-none focus-within:ring-2 focus-within:ring-blue-400 focus-within:ring-offset-2"
                                        >
                                            + add Excel Material Lists
                                            <input
                                                ref="fileInput"
                                                type="file"
                                                class="sr-only"
                                                multiple
                                                accept=".xls,.xlsx,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                                @input="addFiles($event.target.files)"
                                                :disabled="formProjectCreate.processing || freezeView"
                                                @click="formProjectCreate.clearErrors('invalid_template')"
                                            />
                                        </label>
                                        <div
                                            v-for="(message,index) in excelErrors"
                                            :key="'excel-error-'+index"
                                            class="text-sm text-red-500 mt-2"
                                        >
                                            {{ message }}
                                        </div>
                                        <div
                                            v-if="tooManyFiles"
                                            class="text-sm text-red-500 mt-2 font-semibold"
                                        >
                                            Maximum {{ MAX_FILES }} BOM files can be uploaded. Click the "X" to remove.
                                        </div>
                                        <p class="text-xs text-gray-500 mt-2">
                                            Material lists are read by software that uses an AI service (Anthropic) to help understand layouts and unusual descriptions. Parts of the sheet may be sent to it for that purpose.
                                        </p>
                                        <!-- nothing extracted / template didn't auto-detect -->
                                        <div
                                            v-if="warning"
                                            class="text-sm text-orange-500 mt-2"
                                        >
                                            {{warning}}
                                        </div>
                                    </template>



                                    <div
                                        v-if="formProjectCreate.excel.length > 0"
                                        class="pl-1 pt-3 pb-3 font-semibold"
                                    >
                                        <div
                                            v-for="(file,index) in formProjectCreate.excel"
                                            class="grid grid-cols-5 p-2 items-center"
                                            :class="index > 0 ? 'border-t-[1px] border-gray-300 dark:border-gray-700' : ''"
                                            :key="file.name"
                                        >
                                            <p
                                                :class="fileProblem(file) ? 'text-red-500' : 'dark:text-gray-200'"
                                                class="col-span-4 break-all"
                                            >
                                                {{file.name}} <span class="block text-xs" v-if="fileProblem(file)">({{ fileProblem(file) }})</span>
                                            </p>
                                            <button
                                                type="button"
                                                class="text-right rounded focus:outline-none focus:ring-2 focus:ring-red-400"
                                                :aria-label="'Remove ' + file.name"
                                                :disabled="formProjectCreate.processing || freezeView"
                                                @click="removeFile(file.name)"
                                            >
                                                <i class="fa-solid fa-xmark text-red-500"></i>
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                <!-- submit button -->
                                <div v-if="!formProjectCreate.errors.invalid_template">
                                    <button
                                        type="submit"
                                        :disabled="saveButtonDisabled"
                                        style="height:40px"
                                        :class="saveButtonDisabled ? 'bg-blue-300 cursor-not-allowed' : 'bg-blue-700 hover:bg-blue-600 focus:outline-none focus:bg-blue-600'"
                                        class="w-full px-4 py-2 text-sm font-medium tracking-wide text-white capitalize transition-colors duration-300 transform rounded-md "
                                    >
                                        {{ (formProjectCreate.processing || freezeView) ? 'Extracting...' : (addingToExisting ? 'Add materials' : 'Extract materials') }}
                                    </button>
                                    <!-- Say why the button is dead rather than leaving the user guessing -->
                                    <p
                                        v-if="disabledReason"
                                        class="text-sm text-gray-500 dark:text-gray-400 mt-2 text-center"
                                    >
                                        {{ disabledReason }}
                                    </p>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Clarifications  -->
                <section
                    v-else-if="isClarify()"
                    class="pl-5 pr-3 flex flex-col dark:text-gray-100"
                    style="max-height:460px"
                >
                    <h2 class="font-bold text-lg">Clarify {{ thisDownloadedBomData(bomData).project.name }} materials</h2>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-1">
                        Pick a product for each item. Close to decide later: the project stays out of batching, and shows on the Nesting page until you do.
                    </p>
                    <form id="clarify-form" @submit.prevent="submitClarifications()" class="flex flex-col min-h-0 flex-1">
                        <p v-if="formClarifications.errors.clarifications || flashedWarning" role="alert" class="text-sm text-red-600 mt-2">
                            {{ formClarifications.errors.clarifications || flashedWarning }}
                        </p>
                        <div class="overflow-y-auto flex-1 min-h-0">
                            <template v-for="(item,index) in formClarifications" :key="'clarification-'+index">
                                <fieldset v-if="isNumeric(index) && !isDeletedClarification(item.data.id)" class="mt-4 pb-3 border-b border-gray-100 dark:border-gray-800 last:border-0">
                                    <legend class="italic font-bold text-left w-full">
                                        "{{item.data.description}}"
                                        <button
                                            type="button"
                                            class="text-red-500 ml-2 rounded focus:outline-none focus:ring-2 focus:ring-red-400"
                                            :aria-label="'Remove ' + item.data.description"
                                            @click="deleteOneClarification(item.data.id)"
                                        >
                                            <i class="fa-solid fa-xmark"></i>
                                        </button>
                                    </legend>
                                    <p class="text-xs text-gray-500 dark:text-gray-400 text-left not-italic font-normal mt-0.5">
                                        <template v-if="item.data.sub_qty">Qty {{ item.data.sub_qty }}</template>
                                        <template v-if="item.data.length_required"> · {{ item.data.length_required }} long</template>
                                        <template v-if="item.custom"> · Not in your price book yet</template>
                                    </p>
                                    <div class="grid grid-cols-1 gap-2 mt-2 text-left text-sm">
                                        <div v-for="(option,option_index) in item.options" :key="'option-'+option_index">
                                            <label class="flex items-start gap-3 rounded-md border border-gray-200 dark:border-gray-700 px-3 py-2 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-800 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50 dark:has-[:checked]:bg-gray-800">
                                                <input
                                                    class="mt-1 shrink-0"
                                                    v-model="formClarifications[index]['selected']"
                                                    type="radio"
                                                    :name="'clarification-'+index"
                                                    :value="option_index"
                                                    :data-modal-autofocus="option_index === 0 && index === firstOpenClarificationIndex() ? '' : null"
                                                    required
                                                >
                                                <template v-for="(part,part_index) in optionLabelParts(item.options, option)" :key="part_index">
                                                    <span :class="part.differs ? 'font-bold' : ''">{{ part.text }}</span>
                                                </template>
                                            </label>
                                        </div>
                                        <label v-if="business.allow_custom_products" class="flex items-start gap-3 rounded-md border border-gray-200 dark:border-gray-700 px-3 py-2 cursor-pointer hover:bg-gray-50 dark:hover:bg-gray-800 has-[:checked]:border-blue-500 has-[:checked]:bg-blue-50 dark:has-[:checked]:bg-gray-800">
                                            <input
                                                class="mt-1 shrink-0"
                                                v-model="formClarifications[index]['selected']"
                                                type="radio"
                                                :name="'clarification-'+index"
                                                value="customise"
                                                required
                                            >
                                            Custom (next step)
                                        </label>
                                    </div>
                                </fieldset>
                            </template>
                        </div>

                    </form>
                </section>

                <!-- Custom products -->
                <section
                    v-else-if="isCustomProducts()"
                    style="height:380px"
                    class="px-6 py-4 dark:text-gray-100"
                >
                    <h2 class="font-bold text-lg">Custom products</h2>
                    <p class="mb-3 text-gray-600 dark:text-gray-400">
                        Some materials need to be added to your price book by hand. We'll be in touch at
                        <a :href="'mailto:'+supportEmail" class="font-semibold underline">{{ supportEmail }}</a>
                        to get these set up.
                    </p>

                    <!--                        <h2 class="font-bold text-lg">Custom products (add to price book)</h2>-->
                    <!--                        <p class="mb-3 text-gray-600">-->
                    <!--                            This action is just required once. It will be added to the price book for you and other members in your company.-->
                    <!--                        </p>-->

                    <!--                        <form @submit.prevent="submitCustomisations()">-->
                    <!--                            <div class="grid grid-cols-3 gap-6">-->
                    <!--                                <template v-for="(item,index) in formCustomisations">-->
                    <!--                                    <CustomProductForm-->
                    <!--                                        v-if="isNumeric(index) && !isDeletedCustomisation(item.data.id)"-->
                    <!--                                        class="mt-3 text-left"-->
                    <!--                                        :item="item"-->
                    <!--                                        :index="index"-->
                    <!--                                        :form="formCustomisations"-->
                    <!--                                        :allMeasurements="thisDownloadedBomData(bomData).allMeasurements"-->
                    <!--                                        :formDependentData="thisDownloadedBomData(bomData).formDependentData"-->
                    <!--                                        :allGrades="thisDownloadedBomData(bomData).allGrades"-->
                    <!--                                        :nestingGroups="thisDownloadedBomData(bomData).nestingGroups"-->
                    <!--                                        @deleteOneCustomisation="id => deleteOneCustomisation(id)"-->
                    <!--                                        :key="'custom-product-form-'+index"-->
                    <!--                                    />-->
                    <!--                                </template>-->
                    <!--                            </div>-->

                    <!--                            <button-->
                    <!--                                type="submit"-->
                    <!--                                class="bg-green-500 rounded px-2 py-1"-->
                    <!--                                :disabled="formCustomisations.processing"-->
                    <!--                            >-->
                    <!--                                {{ formCustomisations.processing ? 'Saving...' : 'Save all' }}-->
                    <!--                            </button>-->
                    <!--                        </form>-->
                </section>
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

        <!--
            The footer is replaced wholesale, so Close has to be restated. Save sits in it on the
            clarify step - first, because the footer runs right to left - and submits the form above
            through its id, being outside it.
        -->
        <template #footer>
            <button
                v-if="isClarify()"
                type="submit"
                form="clarify-form"
                :disabled="(formProjectCreate.processing || formClarifications.processing || freezeView)"
                class="inline-flex justify-center w-full px-4 py-2 text-base font-medium text-white bg-blue-500 border border-transparent rounded-md shadow-sm hover:bg-blue-600 disabled:opacity-50 sm:ml-3 sm:w-auto sm:text-sm"
            >
                {{(formProjectCreate.processing || formClarifications.processing || freezeView) ? 'Saving..' : 'Save clarifications'}}
            </button>

            <button
                type="button"
                class="mt-3 w-full inline-flex justify-center rounded-md border border-gray-300 dark:border-gray-600 shadow-sm px-4 py-2 bg-white dark:bg-gray-900 text-base font-medium text-gray-700 dark:text-gray-200 hover:bg-gray-50 dark:hover:bg-gray-700 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500 sm:mt-0 sm:w-auto sm:text-sm"
                @click="onClose()"
            >
                Close
            </button>
        </template>
    </Modal>
</template>
