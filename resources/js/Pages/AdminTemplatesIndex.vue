<script setup>
    //General Imports
    import { Head, router, useForm, usePage } from '@inertiajs/vue3';
    import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from "vue";

    //Component Imports
    import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
    import InputLabel from "@/Components/InputLabel.vue";
    import InputError from "@/Components/InputError.vue";
    import Checkbox from "@/Components/Checkbox.vue";
    import ConfirmModal from "@/Components/Modals/ConfirmModal.vue";
    import useConfirm from "@/Shared/useConfirm.js";

    //Props
    /*
     * "business" is two fields, not the model: a Business serializes 23 columns including
     * every cost and pricing setting, and this page reads the id and the domain.
     *
     * Templates belong to a business. An upload is matched against that business's own rows
     * and nothing else, so this list is the whole of what its uploads can import.
     */
    const props = defineProps({
        templates: Array,
        business: Object,
        sources: Array,
        types: Array,
        /*
         * The uploads this business made that matched no template and that writing one automatically
         * could not fix. The only part of setting a customer up that still needs a person, so they are
         * the first thing on this screen when there are any.
         *
         * Each carries the proposal that failed, which is what "Open" below puts into the form: the
         * whole value of keeping a failed attempt is starting from something wrong rather than from
         * nothing.
         */
        attempts: Array,
    });

    //Form
    /*
     * "screenshot" used to default to a 140KB base64 PNG pasted inline here. It shipped
     * in the bundle and, because the old rule was only "min:50", submitting without
     * touching the field silently stored that placeholder as the real screenshot.
     */
    const blankTemplate = {
        name: null,
        source: "TEKLA",
        type: "CAD_BILL_OF_MATERIALS",
        //The two fields detection is made of
        heading_cell: null,
        expected_heading_labels: [""],
        first_description_cell: null,
        first_material_cell: null,
        first_grade_cell: null,
        first_surface_cell: null,
        first_length_required_cell: null,
        first_width_required_cell: null,
        first_sub_qty_cell: null,
        //Advanced
        skip_or_finish_check_cell: null,
        should_skip_row: null,
        is_last_data_row: null,
        compound_description_prefix: null,
        compound_description_suffix: null,
        compound_description_cells: [],
        assembly_mark_rule: "NONE",
        assembly_mark_cell: null,
        screenshot: null,
        length_width_units: "m",
        web_source: null,
        /*
         * Live on create.
         *
         * This was false, and that was right when a template could be recorded without anybody
         * having watched it read a spreadsheet: you wrote the record, then checked it against a real
         * file, then flipped it on. Passing a test is now the only way to create one at all, so the
         * check has already happened by the time this field is read - and leaving it off meant every
         * template was recorded, verified, and dead, with the only sign a red 0 on the admin users
         * list. Untick it to record one without switching it on.
         */
        active: true,
    };
    const formTemplate = useForm({ ...blankTemplate });
    const formTemplateDelete = useForm({});
    //Two writes with no payload: closing a failed attempt, and recording that a template was read
    const formAttempt = useForm({});
    const formReview = useForm({});
    //The sample spreadsheet the form can be read out of, rather than typed out of
    const formSample = useForm({ sample: null });

    /*
     * The seven columns, named once. Each is a cell of the first row of data, and the
     * offset the importer reads is that cell measured against the heading cell.
     */
    const columnFields = [
        { field: "first_description_cell", label: "Description", hint: "What the item is - \"250PFC\"" },
        { field: "first_sub_qty_cell", label: "Sub qty", hint: "How many pieces the row is for" },
        { field: "first_length_required_cell", label: "Length", hint: "Length of each piece" },
        { field: "first_width_required_cell", label: "Width", hint: "Plate and sheet only" },
        { field: "first_material_cell", label: "Material", hint: "Only if it has its own column" },
        { field: "first_grade_cell", label: "Grade", hint: "\"GRADE 300\", \"S355\"" },
        { field: "first_surface_cell", label: "Surface", hint: "Finish or treatment" },
    ];

    /*
     * The fields a test's verdict turns on - everything that changes which cells are read and what
     * comes out of them, and nothing else.
     *
     * This list, and the tidying below it, mirror TemplateTestCertificate on the server: it signs a
     * passing test over exactly these values, so these are the ones whose editing makes a passing test
     * stop describing the form. The name, the screenshot, whether it is live and the documentation link
     * are all deliberately outside it - typing a name after a test has passed must not send an admin
     * back to upload the sample again.
     */
    const testedCellFields = [
        "heading_cell",
        ...columnFields.map((column) => column.field),
        "skip_or_finish_check_cell",
        "assembly_mark_cell",
    ];
    const testedTextFields = [
        "should_skip_row",
        "is_last_data_row",
        "compound_description_prefix",
        "compound_description_suffix",
        "assembly_mark_rule",
        "length_width_units",
    ];
    //Whether each repeater's rows are cell references, which are compared without regard to case
    const testedListFields = {
        expected_heading_labels: false,
        compound_description_cells: true,
    };

    //Every field the parser has an opinion about: everything a spreadsheet can be read for, plus its picture
    const prefillFields = [
        "name",
        "source",
        "type",
        "heading_cell",
        "expected_heading_labels",
        ...columnFields.map((column) => column.field),
        "skip_or_finish_check_cell",
        "should_skip_row",
        "is_last_data_row",
        "compound_description_prefix",
        "compound_description_suffix",
        "compound_description_cells",
        "assembly_mark_rule",
        "assembly_mark_cell",
        "length_width_units",
        //Drawn from the sheet rather than read out of it - see SpreadsheetImage
        "screenshot",
    ];

    //Variables
    const editId = ref(null);
    //Reviewing is its own panel, apart from the edit form: reading a template against its sample changes nothing about it
    const reviewId = ref(null);
    //What the importer kept from the file this template was first used on - fetched when Review opens
    const importedRows = ref(null);
    const openedForReview = (template) => { openReview.value = null; reviewId.value = template.id; };
    const closeReview = () => { reviewId.value = null; };
    //The template whose screenshot is open full size in a modal
    const shotTemplate = ref(null);
    const closeShotOnEscape = (e) => { if (e.key === 'Escape') shotTemplate.value = null; };
    onMounted(() => window.addEventListener('keydown', closeShotOnEscape));
    onUnmounted(() => window.removeEventListener('keydown', closeShotOnEscape));
    const loadImportedRows = async (id) => {
        try {
            const response = await fetch(route('admin.businesses.templates.imported-rows', [props.business.id, id]), { headers: { Accept: 'application/json' } });
            if(reviewId.value === id && response.ok){ importedRows.value = await response.json(); }
        } catch (e) {
            importedRows.value = null;
        }
    };
    watch(reviewId, async (id) => {
        importedRows.value = null;
        autoReview.value = { running: false, message: null, failed: false };
        if(!id){ return; }
        await loadImportedRows(id);
    });
    //Anthropic gives a verdict on every row and column that has none; a person's verdicts are left alone
    const autoReview = ref({ running: false, message: null, failed: false });

    //Re-reads the sample with the current code and judges again what changed; a clean round verifies the template
    const rerun = ref({ running: false, message: null, failed: false });
    async function runRerun(id) {
        rerun.value = { running: true, message: null, failed: false };
        try {
            const { data } = await window.axios.post(route('admin.businesses.templates.rerun', [props.business.id, id]));
            rerun.value = { running: false, failed: !data.clean, message: 'Round ' + data.round + ': ' + data.correct + ' of ' + data.units + ' correct' + (data.incorrect ? ', ' + data.incorrect + ' incorrect' : '') + (data.unjudged ? ', ' + data.unjudged + ' not judged (run again)' : '') + (data.clean ? '. Clean: ready to release.' : '.') };
            router.reload({ only: ['templates'] });
            //The verdicts it gave replace what is on screen
            await loadImportedRows(id);
        } catch (e) {
            rerun.value = { running: false, failed: true, message: e.response?.data?.error ?? 'The re-run could not be run.' };
        }
    }
    const formRelease = useForm({});
    function releaseTemplate(template) {
        if (!confirm('Re-read every customer list this template read, lift the hold on closing batches, and email each customer what changed?')) return;
        formRelease.post(route('admin.businesses.templates.release', [props.business.id, template.id]), { preserveScroll: true });
    }

    //The failing verdicts as a brief to paste into Claude Code
    const briefCopied = ref(false);
    async function copyFixBrief(id) {
        const { data } = await window.axios.get(route('admin.businesses.templates.fix-brief', [props.business.id, id]), { responseType: 'text', transformResponse: r => r });
        await navigator.clipboard.writeText(data);
        briefCopied.value = true;
        setTimeout(() => briefCopied.value = false, 2500);
    }
    const runAutoReview = async () => {
        const id = reviewId.value;
        autoReview.value = { running: true, message: null, failed: false };
        try {
            const { data } = await window.axios.post(route('admin.businesses.templates.auto-review', [props.business.id, id]));
            await loadImportedRows(id);
            autoReview.value = {
                running: false,
                failed: Boolean(data.error),
                message: data.error ?? (data.reviewed === 0 ? 'Nothing to review: every verdict is yours.' : 'Reviewed ' + data.reviewed + (data.remaining ? ', ' + data.remaining + ' left: run it again.' : '. Check them, then mark reviewed.')),
            };
        } catch (e) {
            await loadImportedRows(id);
            autoReview.value = { running: false, failed: true, message: e.response?.data?.error ?? 'The auto review could not be run.' };
        }
    };
    //The sheet row whose review box is open
    const openReview = ref(null);
    const toggleReview = (n) => { openReview.value = openReview.value === n ? null : n; };
    //Header purple, reviewed rows green/red, imported rows light blue, data-position rows the importer skipped light yellow, everything else light grey
    const reviewingTemplate = computed(() => props.templates.find((t) => t.id === reviewId.value) ?? null);
    //Verdicts given out of everything that can be given one; kept in step by counting rather than by the server's figure, which is only as old as the last fetch
    const progress = computed(() => {
        const sheet = importedRows.value?.sheet ?? [];
        const units = sheet.filter((r) => r.parsed.length);
        const columns = importedRows.value?.columns ?? [];
        return {
            //A skipped row is checked twice: should it be skipped, and does it read as the right product
            done: units.reduce((n, r) => n + (r.skipped ? (r.skip_verdict ? 1 : 0) + (r.match_verdict ? 1 : 0) : (r.verdict ? 1 : 0)), 0) + columns.filter((c) => c.verdict).length,
            total: units.reduce((n, r) => n + (r.skipped ? 2 : 1), 0) + columns.length,
            //Reviewed is not right: these are the ones that need a fix
            incorrect: units.reduce((n, r) => n + (r.skipped ? (r.skip_verdict === 'incorrect' ? 1 : 0) + (r.match_verdict === 'incorrect' ? 1 : 0) : (r.verdict === 'incorrect' ? 1 : 0)), 0) + columns.filter((c) => c.verdict === 'incorrect').length,
        };
    });
    const progressPercent = computed(() => progress.value.total ? Math.floor(progress.value.done / progress.value.total * 100) : 0);
    const reviewComplete = computed(() => progress.value.total > 0 && progress.value.done === progress.value.total);
    //The review header shows one step at a time: what is left to do, and the one button that does it
    const reviewSteps = ['Check every row', 'Fix what is wrong', 'Finish'];
    const nextStep = computed(() => {
        const t = reviewingTemplate.value;
        const p = progress.value;
        const left = p.total - p.done;
        if (!reviewComplete.value) return { n: 1, key: 'review', tone: 'border-sky-200 bg-sky-50 dark:border-sky-800 dark:bg-sky-950/30', title: `Step 1: check every row and column (${left} left)`, hint: 'Click a row to mark it right or wrong, or let Auto review give the first verdicts. Your own verdicts are never overwritten.' };
        if (p.incorrect) {
            if (briefCopied.value) return { n: 2, key: 'rerun', tone: 'border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/30', title: 'Step 2: now Re-run', hint: 'Once Claude Code has fixed the importer, this reads the sample again and judges what changed.' };
            return { n: 2, key: 'brief', tone: 'border-red-200 bg-red-50 dark:border-red-800 dark:bg-red-950/30', title: `Step 2: ${p.incorrect} ${p.incorrect === 1 ? 'thing is' : 'things are'} wrong`, hint: 'Copy the fix brief, paste it into Claude Code, then come back and Re-run.' };
        }
        if (t?.awaiting_release) {
            if (t.verified) return { n: 3, key: 'release', tone: 'border-emerald-200 bg-emerald-50 dark:border-emerald-800 dark:bg-emerald-950/30', title: 'Step 3: all correct, release it', hint: 'The customer is emailed and their project is created.' };
            return { n: 2, key: 'rerun', tone: 'border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/30', title: 'Step 2: Re-run to confirm the fix', hint: 'Nothing is marked wrong, but the sample has not been read again since the last change.' };
        }
        if (t?.awaiting_review) return { n: 3, key: 'mark', tone: 'border-emerald-200 bg-emerald-50 dark:border-emerald-800 dark:bg-emerald-950/30', title: 'Step 3: everything is correct, mark it reviewed', hint: 'This closes the review.' };
        return { n: 4, key: 'done', tone: 'border-emerald-200 bg-emerald-50 dark:border-emerald-800 dark:bg-emerald-950/30', title: 'Nothing left to do', hint: 'Every row and column is checked and correct.' };
    });
    //The category is left off when the product label already says it: "360UB51" is a UB
    const categoryShown = (p) => p.product_category && p.matched_label?.toLowerCase().includes(p.product_category.toLowerCase()) ? null : p.product_category;
    const reviewable = (row) => row.parsed.length > 0 || row.skipped || row.n === importedRows.value?.heading_row;
    const cellText = (row) => row.cells.filter((c) => c.trim() !== '').join(' ');
    const rowTone = (row) => {
        if(row.verdict === 'correct'){ return 'bg-green-100 dark:bg-green-900/40'; }
        if(row.verdict === 'incorrect'){ return 'bg-red-100 dark:bg-red-900/40'; }
        if(importedRows.value?.heading_row === row.n){ return 'bg-purple-100 dark:bg-purple-900/40'; }
        if(row.skipped){ return 'bg-yellow-100 dark:bg-yellow-900/30'; }
        if(row.parsed.length){ return 'bg-sky-100 dark:bg-sky-900/40'; }
        return 'bg-gray-100 dark:bg-gray-800';
    };
    //Rows marked incorrect, from the sheet itself so a click updates the list at once
    const incorrectColumns = computed(() => (importedRows.value?.columns ?? []).filter((c) => c.verdict === 'incorrect'));
    const incorrectRows = computed(() => (importedRows.value?.sheet ?? []).filter((r) => r.verdict === 'incorrect').map((r) => ({
        n: r.n,
        description: r.parsed[0]?.description || cellText(r),
        comment: [r.comment, r.skip_comment, r.match_comment].filter(Boolean).join(' / '),
        skipped: r.skipped,
        which: r.skipped ? [r.skip_verdict === 'incorrect' ? 'should not be skipped' : null, r.match_verdict === 'incorrect' ? 'wrong product match' : null].filter(Boolean).join(', ') : '',
        label: r.parsed.map((p) => p.matched_label || 'nothing').join(', '),
    })));
    const columnTone = (row, c) => {
        if(row.n !== importedRows.value?.heading_row){ return ''; }
        const v = importedRows.value.columns.find((col) => col.index === c)?.verdict;
        return v === 'correct' ? 'bg-green-200 dark:bg-green-900/60' : (v === 'incorrect' ? 'bg-red-200 dark:bg-red-900/60' : '');
    };
    //Every verdict is written as it is given; this says so, and says when one did not go through
    const saveState = ref('idle');
    let savedTimer = null;
    const saving = async (request) => {
        saveState.value = 'saving';
        try {
            await request();
            saveState.value = 'saved';
            clearTimeout(savedTimer);
            savedTimer = setTimeout(() => { if(saveState.value === 'saved'){ saveState.value = 'idle'; } }, 2500);
            return true;
        } catch (e) {
            saveState.value = 'failed';
            return false;
        }
    };
    const reviewColumn = async (col, verdict) => {
        const before = col.verdict;
        col.verdict = verdict;
        if(verdict !== 'incorrect'){ col.comment = null; }
        const ok = await saving(async () => {
            await window.axios.post(route('admin.businesses.templates.row-reviews', [props.business.id, reviewId.value]), {
                sheet_row: importedRows.value.heading_row,
                column_index: col.index,
                verdict,
                description: 'Column: ' + col.label,
                matched_label: col.used_for.length ? 'read as ' + col.used_for.join(', ') : 'not read',
            });
        });
        if(!ok){ col.verdict = before; }
    };
    //The reason for an incorrect verdict, saved when the box loses focus. Sent with the verdict it belongs to
    const saveComment = async (target, check = null) => {
        const isColumn = target.index !== undefined && target.label !== undefined;
        const key = check ? check + '_comment' : 'comment';
        const verdict = isColumn ? target.verdict : (check ? target[check + '_verdict'] : target.verdict);
        if(verdict !== 'incorrect'){ return; }
        const first = isColumn ? {} : (target.parsed[0] ?? {});
        const ok = await saving(async () => {
            await window.axios.post(route('admin.businesses.templates.row-reviews', [props.business.id, reviewId.value]), {
                sheet_row: isColumn ? importedRows.value.heading_row : target.n,
                column_index: isColumn ? target.index : undefined,
                check,
                verdict,
                comment: target[key] ?? '',
                description: isColumn ? 'Column: ' + target.label : (first.description || cellText(target)),
                matched_label: isColumn
                    ? (target.used_for.length ? 'read as ' + target.used_for.join(', ') : 'not read')
                    : (target.parsed.map((p) => p.matched_label).filter(Boolean).join(', ') || null),
            });
        });
        if(ok && !isColumn && rowFinished(target)){ goToNext(target); }
    };
    //A skipped row is incorrect if either check is, and correct only once both are
    const rowVerdict = (row) => [row.skip_verdict, row.match_verdict].includes('incorrect') ? 'incorrect' : (row.skip_verdict && row.match_verdict ? 'correct' : null);
    const review = async (row, verdict, check = null) => {
        const first = row.parsed[0] ?? {};
        const before = check ? row[check + '_verdict'] : row.verdict;
        const setVerdict = (value) => {
            if(check){ row[check + '_verdict'] = value; row.verdict = rowVerdict(row); if(value !== 'incorrect'){ row[check + '_comment'] = null; } } else { row.verdict = value; if(value !== 'incorrect'){ row.comment = null; } }
        };
        setVerdict(verdict);
        const ok = await saving(async () => {
            await window.axios.post(route('admin.businesses.templates.row-reviews', [props.business.id, reviewId.value]), {
                sheet_row: row.n,
                verdict,
                check,
                description: first.description || cellText(row),
                matched_label: row.parsed.map((p) => p.matched_label).filter(Boolean).join(', ') || null,
            });
        });
        if(!ok){ setVerdict(before); return; }
        //An incorrect verdict stays open for its comment; the comment moves on
        if(verdict && rowFinished(row) && row.verdict !== 'incorrect'){ goToNext(row); }
    };
    //Both checks of a skipped row have to be given before it is done
    const rowFinished = (row) => row.skipped ? Boolean(row.skip_verdict && row.match_verdict) : Boolean(row.verdict);
    const goToNext = (row) => {
        //On to the next row there is something to decide on, rather than back to the list
        const sheet = importedRows.value.sheet;
        const next = sheet.slice(sheet.indexOf(row) + 1).find((r) => reviewable(r) && r.n !== importedRows.value.heading_row);
        openReview.value = next ? next.n : null;
        if(next){ nextTick(() => document.getElementById('sheet-row-' + next.n)?.scrollIntoView({ block: 'nearest' })); }
    };
    const editSourceFile = computed(() => props.templates.find((t) => t.id === editId.value)?.source_file_name ?? null);
    const editVersion = ref(null);
    /*
     * The name of the row being edited, as it was when Edit was pressed - not formTemplate.name,
     * which is the field being typed into. The bar has to keep saying which record is open while
     * that field is being renamed.
     */
    const editName = ref(null);
    //Which fields the parser filled in, and from where. Cleared when the form is.
    const provenance = ref({});
    const advancedOpen = ref(false);
    //The failed upload whose proposal is loaded in the form, so the form can say what it is showing
    const openedAttempt = ref(null);
    //The form lives in a side panel; it is open for a new template, an edit, or a loaded proposal
    const formOpen = ref(false);
    //Whether the row being edited has a thumbnail, so "leave blank to keep" has something to show
    const editHasScreenshot = ref(false);
    /*
     * Test shares "formTemplate" with Create - it submits the same fields, so its errors belong
     * under the same inputs - which means the form's own "processing" cannot say which of the two
     * is in flight.
     */
    const testing = ref(false);
    //The form as it was when Test ran, so the result can say when it no longer describes the form
    const testedSnapshot = ref(null);
    /*
     * The same reduction, taken when Edit was pressed, so an edit can tell which kind it is.
     *
     * Changing a template's name is not something to make somebody upload a sample for; changing
     * its heading cell re-anchors every column on a template that is already reading a customer's
     * uploads. The server asks exactly this question of the values it is sent - see
     * UpdateTemplateRequest - and this is the half that says so before Save is pressed.
     */
    const editedSnapshot = ref(null);
    /*
     * The last test result, kept here rather than read straight off the flash prop.
     *
     * A template cannot be created until its test has passed, and a refused create - a name already
     * taken, a screenshot that is not an image - is a round trip that consumes the flash. Read from
     * the flash alone, the result and with it the unlocked Create button would vanish every time the
     * form was refused for a reason that has nothing to do with the test.
     */
    const lastTest = ref(null);

    //Shared Methods
    const {confirmDialog, askToConfirm, confirmDialogAccepted, confirmDialogCancelled} = useConfirm();

    //Computed
    /*
     * What the parser made of the last sample uploaded: the values it filled in, where each came
     * from, and every check it ran against the file. Flashed, so it is gone on the next visit -
     * which is right, because it describes one upload and not the form's current contents.
     */
    const proposal = computed(() => usePage().props.flash?.templateProposal ?? null);

    const proposalFindings = computed(() => proposal.value?.findings ?? []);
    const proposalErrors = computed(() => proposalFindings.value.filter((finding) => finding.level === "error"));
    const proposalWarnings = computed(() => proposalFindings.value.filter((finding) => finding.level === "warning"));
    const proposalChecksPassed = computed(() => proposalFindings.value.filter((finding) => finding.level === "ok"));

    /*
     * What the importer made of the last sample it was run over with these values: every row it
     * extracted, what would become of each, and the checks that needed a real extraction to answer.
     * Flashed for the same reason the proposal is - it describes one press of one button.
     */
    const testResult = computed(() => usePage().props.flash?.templateTest ?? null);

    const testFindings = computed(() => lastTest.value?.findings ?? []);
    const testErrors = computed(() => testFindings.value.filter((finding) => finding.level === "error"));
    const testWarnings = computed(() => testFindings.value.filter((finding) => finding.level === "warning"));
    const testChecksPassed = computed(() => testFindings.value.filter((finding) => finding.level === "ok"));

    //The named checks, and how many of them are ticks. Shown as the panel's headline.
    const testChecks = computed(() => lastTest.value?.checks ?? []);
    const testChecksPassedCount = computed(() => testChecks.value.filter((check) => check.status === "pass").length);
    const testChecksFailed = computed(() => testChecks.value.filter((check) => check.status === "fail"));

    /*
     * The result describes the values that were tested. Editing a cell after reading it does not
     * make the result wrong, it makes it about something else, and that has to be visible - and now
     * also unlocks nothing, because the server signs a pass over the values it was given.
     */
    const testIsStale = computed(() => testedSnapshot.value !== null
        && testedSnapshot.value !== extractionSnapshot());

    /*
     * Whether this form may be saved.
     *
     * Recording a template is gated on a passing test. Editing one is gated on the same test only
     * where the edit changes what gets read: a name, a thumbnail, the documentation link and the
     * live switch are all outside it, so correcting any of those stays a single keystroke.
     *
     * Only ever a courtesy: both requests refuse a template whose test did not pass whatever the
     * button is doing, because a disabled button is not a gate. See StoreTemplateRequest and
     * UpdateTemplateRequest.
     */
    const testPassed = computed(() => Boolean(lastTest.value?.ok && lastTest.value?.passed && lastTest.value?.token));
    //An edit that leaves every value the importer reads exactly as it was needs no test
    const editKeepsExtraction = computed(() => Boolean(editId.value)
        && editedSnapshot.value === extractionSnapshot());
    const canSubmit = computed(() => editKeepsExtraction.value || (testPassed.value && !testIsStale.value));

    //Why Create is not available yet, in the order the admin runs into them
    const blockedReason = computed(() => {
        if(canSubmit.value){
            return null;
        }

        /*
         * An edit is only here because it changes what gets read - editKeepsExtraction() lets every
         * other kind straight through - so it is worth saying which change is being gated, and that
         * the template it is being gated on is already live.
         */
        const edit = Boolean(editId.value);
        const because = edit
            ? "This edit changes which cells are read, on a template that is already live, so it has to be tested the way a new one is."
            : "A template can only be created once its test has passed - every check has to be a tick or a warning.";

        if(!lastTest.value){
            return formSample.sample
                ? `Press Test. ${because}`
                : `Choose a sample spreadsheet above and press Test. ${because}`;
        }

        if(!testPassed.value){
            return edit
                ? "This test did not pass. Fix the checks marked with a cross and test again - an edit that would import nothing cannot be saved."
                : "This test did not pass. Fix the checks marked with a cross and test again - a template that would import nothing cannot be created.";
        }

        return edit
            ? "The form has changed since the test that passed, so that test is about different values. Test again to save it."
            : "The form has changed since the test that passed, so that test is about different values. Test again to create it.";
    });

    /*
     * Whether reading the chosen file would throw away work.
     *
     * Reading one replaces every field of the form with what the parser makes of it. On an empty form
     * that is the whole point and the fastest way to start, which is why choosing a file now reads it
     * without being asked twice. It is not something to do behind the back of an admin who has just
     * typed a column of cell references by hand, or who is editing a recorded template and has picked
     * a sample only to test it against - both of those would lose their work to a file chooser.
     *
     * Values that came from a previous read do not count: they are the parser's, and replacing them
     * with the parser's reading of a different file is exactly what choosing that file meant.
     */
    const readingWouldDiscardWork = computed(() => Boolean(editId.value)
        || (formTemplate.isDirty && Object.keys(provenance.value).length === 0));

    //How many of them this business's uploads are actually matched against
    const liveCount = computed(() => props.templates
        .filter((template) => template.detection.detects).length);

    /*
     * Live templates a customer's own upload wrote and nobody here has read.
     *
     * Not a warning. They passed the same checklist an admin's template has to pass, which is why they
     * are live at all. It is a reading list: these are in production, deciding how a customer's bills
     * of materials are read, and the only thing nobody has done is look at one.
     */
    const unreviewedCount = computed(() => props.templates
        .filter((template) => template.awaiting_review).length);

    //Each outcome in words, for the attempts list. See App\Enums\TemplateLearningEnums
    const attemptOutcomes = {
        REFUSED: "Proposed and tested, test failed",
        UNREADABLE: "Could not be read at all",
        THROTTLED: "Too many attempts this hour",
    };

    /*
     * A parsed sample arrives as a flash prop on the response to the upload, so it is applied when
     * the page renders with one rather than in the upload's own callback. "immediate", because the
     * page re-renders after that visit and the watcher would otherwise miss the only value it will
     * ever see.
     */
    watch(proposal, (parsed) => {
        if(!parsed || !parsed.ok){
            return;
        }

        applyPrefill(parsed.prefill);
        provenance.value = parsed.provenance ?? {};

        //The parser fills these in, so an admin who never opens the section cannot see them
        advancedOpen.value = Boolean(
            parsed.prefill.should_skip_row
            || parsed.prefill.is_last_data_row
            || parsed.prefill.assembly_mark_cell
            || (parsed.prefill.compound_description_cells ?? []).length,
        );
    }, { immediate: true });

    /*
     * A test result arrives as a flash prop on the response to pressing Test, and is kept from then on
     * - see lastTest. "immediate" for the same reason the proposal's watcher has it: the page re-renders
     * with the flash, and a watcher without it misses the only value it will ever see.
     */
    watch(testResult, (result) => {
        if(!result){
            return;
        }

        lastTest.value = result;

        /*
         * The screenshot drawn from the sample this test ran over. Applied rather than offered: it is a
         * picture of the file the template was just verified against, which is the whole of what the
         * thumbnail is for. When editing, the stored one is shown beside it with a button to keep it.
         */
        if(result.screenshot){
            formTemplate.screenshot = result.screenshot;
        }
    }, { immediate: true });

    //Methods
    /*
     * The form reduced to the values a test's verdict turns on, tidied the way the server tidies them
     * before it signs them: trimmed, cells upper cased, blank repeater rows dropped. So "b7" becoming
     * "B7" is not a change, and neither is a row an admin added to the labels and left empty.
     */
    function extractionSnapshot(){
        const snapshot = {};

        testedCellFields.forEach((field) => {
            snapshot[field] = canonicalValue(formTemplate[field], true);
        });
        testedTextFields.forEach((field) => {
            snapshot[field] = canonicalValue(formTemplate[field], false);
        });
        Object.entries(testedListFields).forEach(([field, upper]) => {
            snapshot[field] = (formTemplate[field] ?? [])
                .map((value) => canonicalValue(value, upper))
                .filter((value) => value !== null);
        });

        return JSON.stringify(snapshot);
    }
    function canonicalValue(value, upper){
        if(typeof value !== "string" && typeof value !== "number"){
            return null;
        }

        const text = String(value).trim();

        if(!text){
            return null;
        }

        return upper ? text.toUpperCase() : text;
    }
    /*
     * Picking a file in the chooser is the whole of asking for it to be read - see the markup, and
     * readingWouldDiscardWork for the one case where it is offered rather than done.
     *
     * The file is kept either way: it is also the sample Test runs the importer over, which is the
     * reason an admin editing a template picks one at all.
     */
    function chooseSample(file){
        formSample.sample = file ?? null;

        if(file && !readingWouldDiscardWork.value){
            readSample();
        }
    }
    function readSample(){
        formSample.post(route("admin.businesses.templates.propose",props.business.id),{
            preserveScroll: true,
            //forceFormData: an upload cannot travel as JSON
            forceFormData: true,
        });
    }
    /*
     * Run the importer over the chosen sample with the values in the form, without saving them.
     *
     * Submitted as formTemplate so its validation errors land under the fields they are about, which
     * means the sample has to be added on the way out - hence the transform, which every other
     * submission from this form then has to set for itself.
     */
    function runTest(){
        const sample = formSample.sample;
        const tested = extractionSnapshot();

        testing.value = true;

        formTemplate
            //editing_template_id: so a template being edited is not reported as a duplicate of itself
            .transform((data) => ({ ...data, sample, editing_template_id: editId.value }))
            .post(route("admin.businesses.templates.test",props.business.id),{
                preserveScroll: true,
                forceFormData: true,
                onSuccess: () => {
                    testedSnapshot.value = tested;
                },
                onFinish: () => {
                    testing.value = false;
                },
            });
    }
    function toneClasses(tone){
        return {
            ok: "bg-emerald-100/60 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-300",
            warning: "bg-amber-100/60 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300",
            error: "bg-red-100/60 text-red-700 dark:bg-red-900/30 dark:text-red-300",
        }[tone] ?? "";
    }
    /*
     * A check's mark. Only the tick means "asked and answered"; a dash is a check that could not be
     * asked at all, which is a different thing from one that passed and must not look like one.
     */
    function checkMark(status){
        return {
            pass: "✓",
            warning: "⚠",
            fail: "✗",
            skipped: "–",
        }[status] ?? "•";
    }
    function checkClasses(status){
        return {
            pass: "text-emerald-600 dark:text-emerald-400",
            warning: "text-amber-700 dark:text-amber-300",
            fail: "text-red-700 dark:text-red-400",
            skipped: "text-gray-400 dark:text-gray-500",
        }[status] ?? "text-gray-600 dark:text-gray-300";
    }
    /*
     * Everything the parser has an opinion about, the screenshot included - it no longer has to look
     * at a spreadsheet to produce one, it draws the sheet it just read.
     *
     * Not "active", which is a decision about how a template is used rather than a reading of a file.
     */
    function applyPrefill(prefill){
        prefillFields.forEach((field) => {
            if(prefill[field] !== undefined){
                formTemplate[field] = prefill[field];
            }
        });

        //A repeater with no rows shows nothing at all, and the labels are required
        if(!formTemplate.expected_heading_labels?.length){
            formTemplate.expected_heading_labels = [""];
        }

        formTemplate.clearErrors();
    }
    /*
     * Where a field's value came from. Cell references worked out from a matched heading row are
     * arithmetic and the importer will read the same ones; a model's reading of the sheet is a
     * suggestion. Saying which is which is the difference between checking and trusting.
     */
    function provenanceLabel(field){
        return {
            detection: "from a matching template",
            ai: "suggested by AI",
            file: "from the file name",
        }[provenance.value[field]] ?? null;
    }
    function addHeadingLabel(){
        formTemplate.expected_heading_labels.push("");
    }
    function removeHeadingLabel(index){
        formTemplate.expected_heading_labels.splice(index,1);

        if(!formTemplate.expected_heading_labels.length){
            formTemplate.expected_heading_labels.push("");
        }
    }
    function addCompoundCell(){
        formTemplate.compound_description_cells.push("");
    }
    function removeCompoundCell(index){
        formTemplate.compound_description_cells.splice(index,1);
    }
    function screenshotUrl(templateId){
        return route("admin.businesses.templates.screenshot",[props.business.id,templateId]);
    }
    function attemptSampleUrl(attempt){
        return route("admin.businesses.template.attempts.sample",[props.business.id,attempt.id]);
    }
    /*
     * Pick up a failed attempt: put what was proposed for it into the form, and leave the admin to
     * download the same file and test against it.
     *
     * The sample is deliberately not loaded into the Test box. A browser cannot put a file into a file
     * input without the user choosing it, so the honest flow is the two buttons the row shows:
     * download the spreadsheet, then choose it. Reading it again from here would mean a second Anthropic
     * call to produce the proposal that is already in the row.
     */
    function openAttempt(attempt){
        resetForm();
        openedAttempt.value = attempt;

        if(attempt.proposal){
            applyPrefill(attempt.proposal);

            /*
             * Every field in the proposal came from a model's reading of the sheet. Saying so matters
             * more here than anywhere else on the screen: this proposal is known to be wrong, and the
             * badges are what stop it being read as a set of verified cell references.
             */
            provenance.value = Object.fromEntries(
                prefillFields
                    .filter((field) => attempt.proposal[field] !== null && attempt.proposal[field] !== undefined)
                    .map((field) => [field, "ai"]),
            );

            advancedOpen.value = Boolean(
                attempt.proposal.should_skip_row
                || attempt.proposal.is_last_data_row
                || attempt.proposal.assembly_mark_cell
                || (attempt.proposal.compound_description_cells ?? []).length,
            );
        }

        formOpen.value = true;
    }
    /*
     * Close an attempt without a template. The customer's spreadsheet is deleted with it, which is
     * worth a confirmation: it is the only copy, and the row that is left says what failed but holds
     * nothing to reproduce it with.
     */
    function resolveAttempt(attempt){
        askToConfirm({
            title: "Close this attempt?",
            message: attempt.has_sample
                ? "Use this for an upload there is no template to write - a file sent by mistake, a scan saved as a spreadsheet, or a format we have decided not to support. The copy of the customer's spreadsheet is deleted, so the failure cannot be reproduced afterwards."
                : "The copy of this spreadsheet is already gone, so there is nothing left to reproduce. Closing it takes the row off this list.",
            confirmLabel: "Close attempt",
            tone: "danger",
            onConfirmed: () => {
                formAttempt.post(route("admin.businesses.template.attempts.resolve",[props.business.id,attempt.id]),{
                    preserveScroll: true,
                });
            },
        });
    }
    /*
     * Finish the customer's upload: create the project they asked for, import the file as them and
     * email them. The name can be changed first, for when theirs has been taken since.
     */
    const releaseNames = reactive({});
    const releaseErrors = reactive({});

    function releaseAttempt(attempt){
        askToConfirm({
            title: "Release this upload to the customer?",
            message: `This creates "${releaseNames[attempt.id] || attempt.project_name}" in their account, imports ${attempt.file_name} into it as them, and emails them to say it is ready. Only do this once a template that reads the file has been saved.`,
            confirmLabel: "Release",
            tone: "ok",
            onConfirmed: () => {
                releaseErrors[attempt.id] = null;
                formAttempt.transform((data) => ({...data, name: releaseNames[attempt.id] || null}))
                    .post(route("admin.businesses.template.attempts.release",[props.business.id,attempt.id]),{
                        preserveScroll: true,
                        onError: (errors) => { releaseErrors[attempt.id] = errors.release ?? "Could not be released."; },
                        onFinish: () => formAttempt.transform((data) => data),
                    });
            },
        });
    }
    //Records that somebody read a machine-written template. Changes nothing about importing
    function markReviewed(template){
        formReview.post(route("admin.businesses.templates.reviewed",[props.business.id,template.id]),{
            preserveScroll: true,
        });
    }
    function submit(){
        //Edit mode
        if(editId.value){
            submitUpdate();
        }
        //Create mode
        else{
            submitStore();
        }
    }
    function submitStore(){
        let url = route("admin.businesses.templates.store",props.business.id);
        /*
         * Not the test's payload - runTest() leaves a transform behind that adds the sample file - but
         * it does carry the token that test handed back, which is what the store request checks the
         * values being saved against. Nothing is stored from it.
         */
        formTemplate.transform((data) => ({ ...data, template_test_token: lastTest.value?.token ?? null })).post(url, {
            preserveScroll: true,
            onSuccess: () => {
                resetForm();
            },
        });
    }
    function submitDelete(template){
        askToConfirm({
            title: "Delete this template?",
            message: template.detection.detects
                ? "This template is live. Deleting it means uploads of this spreadsheet stop importing for this business."
                : "This template is not matched against uploads, so deleting it changes nothing about importing.",
            confirmLabel: "Delete template",
            tone: "danger",
            onConfirmed: () => {
                let url = route("admin.businesses.templates.destroy",[props.business.id,template.id]);
                formTemplateDelete.delete(url, {
                    preserveScroll: true,
                });
            },
        });
    }
    function submitUpdate(){
        let url = route("admin.businesses.templates.update",[props.business.id,editId.value]);
        /*
         * Same reason as submitStore(): the sample belongs to the test and to nothing else, and the
         * token it handed back goes with the values being saved. The request only asks for one when
         * the edit changes what gets read, and sending it either way costs nothing.
         */
        //version: the row as it was loaded, so the server can refuse a save over somebody else's
        formTemplate.transform((data) => ({ ...data, template_test_token: lastTest.value?.token ?? null, version: editVersion.value })).put(url, {
            preserveScroll: true,
            onSuccess: () => {
                resetForm();
            },
        });
    }
    function initiateUpdate(template){
        editId.value = template.id;
        editVersion.value = template.version ?? null;
        editName.value = template.name;

        /*
         * Every editable field, "active" included. Leaving "active" out meant it fell
         * back to the form default of false, so saving any edit deactivated the template.
         */
        prefillFields.forEach((field) => {
            formTemplate[field] = template[field];
        });

        formTemplate.expected_heading_labels = [...(template.expected_heading_labels ?? [])];
        formTemplate.compound_description_cells = [...(template.compound_description_cells ?? [])];

        if(!formTemplate.expected_heading_labels.length){
            formTemplate.expected_heading_labels = [""];
        }

        /*
         * Not the screenshot. It is not in the index props any more, and re-sending up to
         * 750KB of base64 to change one word was the reason it had to be. Blank means keep
         * the stored one; the request drops the field rather than blanking the column.
         */
        formTemplate.screenshot = null;
        editHasScreenshot.value = template.has_screenshot;
        formTemplate.web_source = template.web_source;
        formTemplate.active = template.active;

        formTemplate.clearErrors();
        //These values came out of the record being edited, not out of a parsed sample
        provenance.value = {};
        //Any test result on screen was run against the values this has just replaced
        testedSnapshot.value = null;
        lastTest.value = null;
        //The record as it stands, so an edit that changes what gets read can be told from a rename
        editedSnapshot.value = extractionSnapshot();
        advancedOpen.value = Boolean(
            template.should_skip_row
            || template.is_last_data_row
            || template.assembly_mark_cell
            || (template.compound_description_cells ?? []).length,
        );

        formOpen.value = true;
    }

    //The review queue links here with ?edit=ID: open that template in the form, as its Edit button would
    onMounted(() => {
        //?review= opens the review panel, which is where the queue sends an admin
        const reviewing = Number(new URLSearchParams(window.location.search).get('review'));
        const toReview = reviewing ? props.templates.find((t) => t.id === reviewing) : null;
        if(toReview){ openedForReview(toReview); return; }

        const id = Number(new URLSearchParams(window.location.search).get('edit'));
        const template = id ? props.templates.find((t) => t.id === id) : null;
        if(template){
            initiateUpdate(template);
            nextTick(() => window.scrollTo({ top: 0 }));
        }
    });
    function startNew(){
        resetForm();
        formOpen.value = true;
    }
    function resetForm(){
        //defaults() first, so reset() does not restore a previously edited template
        formTemplate.defaults({ ...blankTemplate, expected_heading_labels: [""], compound_description_cells: [] });
        formTemplate.reset();
        formTemplate.clearErrors();
        editId.value = null;
        editName.value = null;
        //The badges describe values that are no longer in the form
        provenance.value = {};
        openedAttempt.value = null;
        formOpen.value = false;
        advancedOpen.value = false;
        editHasScreenshot.value = false;
        testedSnapshot.value = null;
        //Nothing is being edited, so there is no record to compare an edit against
        editedSnapshot.value = null;
        //The next template is its own template, and has to pass its own test
        lastTest.value = null;
    }
</script>

<template>
    <Head title="Templates" />

    <AuthenticatedLayout>
        <div class="py-12">
            <div class="mx-auto max-w-5xl sm:px-6 lg:px-8">
                <header class="flex flex-wrap items-end justify-between gap-4 mb-6">
                    <div>
                        <h1 class="text-2xl font-semibold text-gray-800 dark:text-gray-100">Templates</h1>
                        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                            How spreadsheets from <strong>{{business.domain}}</strong> are recognised and read.
                            Every active template is matched against their uploads.
                        </p>
                    </div>
                    <button
                        type="button"
                        class="px-4 py-2 text-sm font-medium text-white bg-blue-700 rounded-md hover:bg-blue-600 focus:outline-none"
                        @click="startNew()"
                    >
                        New template
                    </button>
                </header>

                <!--
                    Uploads we could not read, and could not teach ourselves to read.

                    First on the screen, above the form, because it is the only thing on this page that
                    is somebody's job. Everything below it either already works or is an admin choosing
                    to do by hand what the upload now does by itself.
                -->
                <section v-if="attempts.length" class="mb-8 overflow-hidden border rounded-lg border-amber-300 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/40">
                    <div class="px-4 py-3 border-b border-amber-300 dark:border-amber-800">
                        <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <h2 class="font-medium text-amber-900 dark:text-amber-100">Uploads waiting on a template</h2>
                            <span class="px-3 py-1 text-xs rounded-full text-amber-900 bg-amber-200 dark:bg-amber-800 dark:text-amber-100">{{attempts.length}}</span>
                        </div>
                        <p class="mt-1 text-sm text-amber-800 dark:text-amber-200">
                            These customers uploaded a spreadsheet that matched no template, and writing one
                            automatically did not get through its test. Load one into the template form to see
                            what was proposed for it, then download the same file and test against it.
                        </p>
                    </div>

                    <ul class="divide-y divide-amber-200 dark:divide-amber-900">
                        <li v-for="attempt in attempts" :key="attempt.id" class="px-4 py-4">
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-3">
                                <div class="min-w-0">
                                    <p class="font-medium text-gray-800 break-all dark:text-gray-100">{{attempt.file_name}}</p>
                                    <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-400">
                                        {{attemptOutcomes[attempt.outcome] ?? attempt.outcome}}
                                        · {{attempt.uploaded_at}}
                                        <template v-if="attempt.uploaded_by"> · {{attempt.uploaded_by}}</template>
                                    </p>

                                    <!-- The first failure in the checklist, which is the one that explains the rest -->
                                    <p v-if="attempt.headline" class="max-w-2xl mt-2 text-sm text-red-700 dark:text-red-400">
                                        &#10007; {{attempt.headline}}
                                    </p>

                                    <!--
                                        Every check the test asked, not just the failures. A list of what WAS
                                        established is how an admin tells "no table was found" from "the table
                                        was found and none of its rows are in the catalogue" - two different jobs.
                                    -->
                                    <details v-if="attempt.checks.length" class="mt-2">
                                        <summary class="text-xs text-gray-600 cursor-pointer dark:text-gray-400">
                                            All {{attempt.checks.length}} checks
                                        </summary>
                                        <ul class="mt-2 space-y-1">
                                            <li v-for="check in attempt.checks" :key="check.key" class="flex gap-x-2">
                                                <span :class="checkClasses(check.status)" class="text-sm leading-5">{{checkMark(check.status)}}</span>
                                                <span class="text-xs text-gray-700 dark:text-gray-300">
                                                    <span class="font-medium">{{check.label}}.</span>
                                                    {{check.detail}}
                                                </span>
                                            </li>
                                        </ul>
                                    </details>
                                </div>

                                <div class="flex items-center shrink-0 gap-x-3">
                                    <button
                                        v-if="attempt.proposal"
                                        type="button"
                                        @click="openAttempt(attempt)"
                                        class="px-3 py-1.5 text-xs font-medium text-white bg-blue-600 rounded hover:bg-blue-500"
                                    >
                                        Load proposal into the form
                                    </button>

                                    <!--
                                        Offered only while the file is there. It is deleted when the attempt is
                                        closed and pruned after the retention window, so a dead download on the
                                        one screen that exists to reproduce a failure is worth avoiding.
                                    -->
                                    <a
                                        v-if="attempt.has_sample"
                                        :href="attemptSampleUrl(attempt)"
                                        class="px-3 py-1.5 text-xs font-medium text-blue-700 underline dark:text-blue-400"
                                    >
                                        Download the file
                                    </a>
                                    <span v-else class="text-xs text-gray-500 dark:text-gray-400">File no longer kept</span>

                                    <button
                                        type="button"
                                        @click="resolveAttempt(attempt)"
                                        class="text-xs text-gray-600 underline dark:text-gray-400"
                                    >
                                        Close
                                    </button>
                                </div>
                            </div>

                                <div v-if="attempt.awaits_release" class="p-3 mt-3 border rounded border-blue-200 bg-blue-50 dark:border-blue-800 dark:bg-blue-950/40">
                                    <p class="text-sm font-medium text-blue-900 dark:text-blue-100">
                                        The customer is waiting on this upload
                                    </p>
                                    <p class="mt-1 text-xs text-blue-800 dark:text-blue-200">
                                        They asked for the project "{{attempt.project_name}}"<template v-if="attempt.fabrication_date">, fabrication from {{attempt.fabrication_date}}</template>, and were told we would finish it and email them.
                                        <template v-if="attempt.answered">A template now reads this file - it is ready to release.</template>
                                        <template v-else>Save a template that reads this file, then release it.</template>
                                    </p>
                                    <label :for="`release-name-${attempt.id}`" class="block mt-2 text-xs font-medium text-blue-900 dark:text-blue-100">
                                        Project name to create for the customer
                                    </label>
                                    <p class="text-xs text-blue-800 dark:text-blue-200">
                                        Optional. Leave blank to use "{{attempt.project_name}}", the name they typed. Fill it in only if that name is now taken in their account.
                                    </p>
                                    <div class="flex flex-wrap items-center mt-1 gap-x-3 gap-y-2">
                                        <input
                                            :id="`release-name-${attempt.id}`"
                                            v-model="releaseNames[attempt.id]"
                                            type="text"
                                            :placeholder="attempt.project_name"
                                            class="px-2 py-1 text-sm border rounded w-72 dark:bg-gray-800 dark:border-gray-600"
                                        />
                                        <button
                                            type="button"
                                            @click="releaseAttempt(attempt)"
                                            :disabled="formAttempt.processing"
                                            class="px-3 py-1.5 text-xs font-medium text-white bg-green-600 rounded hover:bg-green-500 disabled:opacity-50"
                                        >
                                            Release to customer
                                        </button>
                                    </div>
                                    <p v-if="releaseErrors[attempt.id]" class="mt-2 text-xs text-red-700 dark:text-red-400">{{releaseErrors[attempt.id]}}</p>
                                </div>
                        </li>
                    </ul>
                </section>

                <div v-if="formOpen" class="fixed inset-0 z-30 bg-gray-900/50" @click="resetForm()"></div>

                <!-- Review: the sheet this template was first used on, read against what the importer made of it -->
                <section
                    v-show="reviewId"
                    class="fixed inset-y-0 right-0 z-40 w-full lg:w-[80vw] overflow-y-auto bg-white shadow-2xl dark:bg-gray-900"
                >
                    <div class="sticky top-0 z-20 flex items-center justify-between px-4 py-3 bg-white border-b border-gray-200 dark:bg-gray-900 dark:border-gray-700">
                        <p class="font-medium text-gray-800 dark:text-gray-100">Reviewing {{reviewingTemplate?.name}}</p>
                        <button type="button" class="px-3 py-1.5 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50 dark:text-gray-300 dark:border-gray-600 dark:hover:bg-gray-800" @click="closeReview()">Close</button>
                    </div>
                    <p v-if="reviewId && importedRows && !importedRows.file" class="p-4 text-sm text-gray-500 dark:text-gray-400">No sample to review: the spreadsheet this template was first used on is not kept.</p>
                                            <section v-if="importedRows && importedRows.file" class="p-4 space-y-6">
                            <div class="min-w-0 border border-gray-200 rounded-md dark:border-gray-700">
                                <header class="px-4 py-3 text-sm border-b border-gray-200 dark:border-gray-700">
                                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">As uploaded</h3>
                                    <span class="block text-gray-500 dark:text-gray-400">{{importedRows.file}} &middot; <template v-if="importedRows.sheet_total > importedRows.sheet.length">first {{importedRows.sheet.length}} of </template>{{importedRows.sheet_total}} rows &middot; click a blue row to review the product it matched, or a yellow one to confirm it was right to skip it</span>

                                    <!-- One step at a time: what to do now, one obvious button, the rest tucked underneath -->
                                    <div class="p-3 mt-3 border rounded-md" :class="nextStep.tone">
                                        <ol class="flex flex-wrap mb-2 text-xs gap-x-4 gap-y-1">
                                            <li v-for="(s, i) in reviewSteps" :key="s" class="flex items-center gap-1" :class="i + 1 === nextStep.n ? 'font-semibold text-gray-900 dark:text-gray-100' : (i + 1 < nextStep.n ? 'text-emerald-600' : 'text-gray-400')">
                                                <span class="inline-flex items-center justify-center w-5 h-5 text-[10px] rounded-full border" :class="i + 1 === nextStep.n ? 'bg-gray-900 text-white border-gray-900 dark:bg-white dark:text-gray-900' : 'border-current'">{{i + 1 < nextStep.n ? '✓' : i + 1}}</span>{{s}}
                                            </li>
                                        </ol>
                                        <div class="flex flex-wrap items-center justify-between gap-3">
                                            <div class="min-w-0">
                                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{nextStep.title}}</p>
                                                <p class="text-xs text-gray-600 dark:text-gray-300">{{nextStep.hint}}</p>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                <button v-if="nextStep.key === 'review'" type="button" :disabled="autoReview.running" @click="runAutoReview()" class="px-4 py-2 text-sm font-medium text-white rounded-md bg-violet-600 hover:bg-violet-500 disabled:opacity-40" title="Anthropic gives a verdict on each row and column that has none, and redoes its earlier ones. Your own verdicts are kept">{{autoReview.running ? 'Reviewing…' : 'Auto review the rest'}}</button>
                                                <button v-else-if="nextStep.key === 'brief'" type="button" @click="copyFixBrief(reviewingTemplate.id)" class="px-4 py-2 text-sm font-medium text-white bg-gray-800 rounded-md hover:bg-gray-700" title="Copies the failing rows, what the importer read and the reviewer's comments, to paste into Claude Code">{{briefCopied ? 'Copied ✓' : 'Copy fix brief'}}</button>
                                                <button v-else-if="nextStep.key === 'rerun'" type="button" :disabled="rerun.running" @click="runRerun(reviewingTemplate.id)" class="px-4 py-2 text-sm font-medium text-white rounded-md bg-violet-600 hover:bg-violet-500 disabled:opacity-40" title="Reads the sample again with the current code and judges what changed">{{rerun.running ? 'Re-running…' : 'Re-run now'}}</button>
                                                <button v-else-if="nextStep.key === 'release'" type="button" @click="releaseTemplate(reviewingTemplate); closeReview()" class="px-4 py-2 text-sm font-medium text-white rounded-md bg-emerald-600 hover:bg-emerald-500">Release to customers</button>
                                                <button v-else-if="nextStep.key === 'mark'" type="button" @click="markReviewed(reviewingTemplate); closeReview()" class="px-4 py-2 text-sm font-medium text-white rounded-md bg-emerald-600 hover:bg-emerald-500">Mark reviewed</button>
                                            </div>
                                        </div>
                                        <div class="flex flex-wrap items-center gap-3 mt-2 text-xs">
                                            <div class="w-40 h-2 bg-gray-200 rounded-full dark:bg-gray-700"><div class="h-2 rounded-full" :class="reviewComplete ? 'bg-emerald-500' : 'bg-sky-500'" :style="{width: progressPercent + '%'}"></div></div>
                                            <span class="text-gray-600 dark:text-gray-300">Reviewed {{progress.done}} of {{progress.total}} &middot; {{progressPercent}}%</span>
                                            <span v-if="progress.incorrect" class="font-medium text-red-600">{{progress.incorrect}} incorrect</span>
                                            <span v-if="saveState !== 'idle'" :class="saveState === 'failed' ? 'text-red-600' : 'text-gray-400'">{{saveState === 'saving' ? 'Saving…' : (saveState === 'saved' ? 'Saved' : 'Not saved, try again')}}</span>
                                            <span v-if="autoReview.message" :class="autoReview.failed ? 'text-red-600' : 'text-gray-500'">{{autoReview.message}}</span>
                                            <span v-if="rerun.running" class="flex items-center gap-1.5 font-medium text-violet-700 dark:text-violet-300"><span class="inline-block w-3 h-3 border-2 border-current rounded-full animate-spin border-t-transparent"></span>Re-running the sample against the current code. This can take a minute or two.</span>
                                            <span v-if="rerun.message" :class="rerun.failed ? 'text-red-600' : 'text-emerald-600'">{{rerun.message}}</span>
                                            <span class="flex items-center gap-3 ml-auto">
                                                <button v-if="nextStep.key !== 'review' && !reviewComplete" type="button" :disabled="autoReview.running" @click="runAutoReview()" class="underline text-violet-700 dark:text-violet-300">Auto review</button>
                                                <button v-if="nextStep.key !== 'brief' && progress.incorrect" type="button" @click="copyFixBrief(reviewingTemplate.id)" class="text-gray-700 underline dark:text-gray-300">{{briefCopied ? 'Copied ✓' : 'Copy fix brief'}}</button>
                                                <button v-if="nextStep.key !== 'rerun' && reviewingTemplate && (reviewingTemplate.awaiting_release || progress.incorrect)" type="button" :disabled="rerun.running" @click="runRerun(reviewingTemplate.id)" class="underline text-violet-700 dark:text-violet-300 disabled:no-underline disabled:opacity-60">{{rerun.running ? 'Re-running…' : 'Re-run'}}</button>
                                            </span>
                                        </div>
                                    </div>
                                </header>
                                <div class="overflow-auto max-h-[12cm]">
                                    <table class="w-full text-xs text-left whitespace-nowrap">
                                        <tbody>
                                            <template v-for="row in importedRows.sheet" :key="row.n">
                                                <tr
                                                    :id="'sheet-row-' + row.n"
                                                    class="border-t border-gray-100 dark:border-gray-800"
                                                    :class="[rowTone(row), reviewable(row) ? 'cursor-pointer' : '']"
                                                    @click="reviewable(row) && toggleReview(row.n)"
                                                >
                                                    <td class="sticky left-0 px-2 py-1 text-gray-500 bg-inherit">{{row.n}}<span v-if="row.ai" class="ml-1 text-violet-600" title="Verdict given by the auto review: click to confirm or overrule">AI</span></td>
                                                    <td v-for="(cell, c) in row.cells" :key="c" class="px-2 py-1" :class="columnTone(row, c)">{{cell}}</td>
                                                </tr>
                                                <tr v-if="openReview === row.n" class="border-t border-gray-200 dark:border-gray-700">
                                                    <td :colspan="row.cells.length + 1" class="p-0">
                                                        <div class="sticky left-0 w-[min(100%,48rem)] px-4 py-3 space-y-2 text-gray-800 whitespace-normal bg-white dark:bg-gray-900 dark:text-gray-200">
                                                            <table v-if="row.n === importedRows.heading_row" class="w-full">
                                                                <template v-for="col in importedRows.columns" :key="col.index">
                                                                <tr class="border-t border-gray-100 dark:border-gray-800">
                                                                    <td class="py-1 pr-4 font-medium">{{col.label}}<span v-if="col.ai" class="ml-1 text-violet-600" title="Verdict given by the auto review">AI</span></td>
                                                                    <td class="py-1 pr-4 text-gray-500 dark:text-gray-400">{{col.used_for.length ? col.used_for.join(', ') : '-'}}</td>
                                                                    <td class="py-1 text-right whitespace-nowrap">
                                                                        <button type="button" class="px-2 py-0.5 mr-1 border rounded-md" :class="col.verdict === 'correct' ? 'text-white bg-emerald-600 border-emerald-600' : 'border-gray-300 dark:border-gray-600'" @click.stop="reviewColumn(col, col.verdict === 'correct' ? null : 'correct')">Correct</button>
                                                                        <button type="button" class="px-2 py-0.5 border rounded-md" :class="col.verdict === 'incorrect' ? 'text-white bg-red-600 border-red-600' : 'border-gray-300 dark:border-gray-600'" @click.stop="reviewColumn(col, col.verdict === 'incorrect' ? null : 'incorrect')">Incorrect</button>
                                                                    </td>
                                                                </tr>
                                                                <tr v-if="col.verdict === 'incorrect'">
                                                                    <td colspan="3" class="pb-2"><input type="text" v-model="col.comment" @click.stop @change="saveComment(col)" placeholder="What is wrong with this column?" class="w-full px-2 py-1 text-xs border border-red-300 rounded-md dark:bg-gray-800 dark:border-red-800" /></td>
                                                                </tr>
                                                                </template>
                                                            </table>
                                                            <p v-if="row.skipped" class="font-medium text-yellow-800 dark:text-yellow-300">Skipped: {{row.parsed[0]?.skip_reason}}</p>
                                                            <div v-for="p in row.parsed" :key="p.id">
                                                                <p class="font-medium">{{p.matched_label || 'No match: ' + p.description}}</p>
                                                                <ul v-if="p.candidates?.length" class="mt-1 ml-4 list-disc">
                                                                    <li v-for="(c, i) in p.candidates" :key="i">{{c}}</li>
                                                                </ul>
                                                                <p class="text-gray-500 dark:text-gray-400">
                                                                    {{[categoryShown(p), p.material, p.grade].filter(Boolean).join(' · ') || 'No category, material or grade'}}
                                                                    <template v-if="!row.skipped">&middot; Qty {{p.sub_qty}} &middot; Length {{p.length_required}}<template v-if="!p.linear"> &middot; Width {{p.width_required}}</template></template>
                                                                </p>
                                                            </div>
                                                            <div v-if="row.skipped" class="space-y-1">
                                                                <div v-for="check in [{key: 'skip', label: 'Should skip'}, {key: 'match', label: 'Product match'}]" :key="check.key" class="flex items-center gap-3">
                                                                    <span class="w-32 font-medium">{{check.label}}</span>
                                                                    <button type="button" class="px-3 py-1 border rounded-md" :class="row[check.key + '_verdict'] === 'correct' ? 'text-white bg-emerald-600 border-emerald-600' : 'border-gray-300 dark:border-gray-600'" @click.stop="review(row, row[check.key + '_verdict'] === 'correct' ? null : 'correct', check.key)">Correct</button>
                                                                    <button type="button" class="px-3 py-1 border rounded-md" :class="row[check.key + '_verdict'] === 'incorrect' ? 'text-white bg-red-600 border-red-600' : 'border-gray-300 dark:border-gray-600'" @click.stop="review(row, row[check.key + '_verdict'] === 'incorrect' ? null : 'incorrect', check.key)">Incorrect</button>
                                                                    <input v-if="row[check.key + '_verdict'] === 'incorrect'" type="text" v-model="row[check.key + '_comment']" @click.stop @change="saveComment(row, check.key)" placeholder="What is wrong?" class="flex-1 px-2 py-1 text-xs border border-red-300 rounded-md dark:bg-gray-800 dark:border-red-800" />
                                                                </div>
                                                            </div>
                                                            <div v-else-if="row.n !== importedRows.heading_row" class="flex gap-2">
                                                                <button type="button" class="px-3 py-1 text-white bg-emerald-600 rounded-md hover:bg-emerald-700" @click.stop="review(row, 'correct')">Correct</button>
                                                                <button type="button" class="px-3 py-1 text-white bg-red-600 rounded-md hover:bg-red-700" @click.stop="review(row, 'incorrect')">Incorrect</button>
                                                                <button v-if="row.verdict" type="button" class="px-3 py-1 text-gray-600 border border-gray-300 rounded-md dark:text-gray-300 dark:border-gray-600" @click.stop="review(row, null)">Clear</button>
                                                                <input v-if="row.verdict === 'incorrect'" type="text" v-model="row.comment" @click.stop @change="saveComment(row)" placeholder="What is wrong?" class="flex-1 px-2 py-1 text-xs border border-red-300 rounded-md dark:bg-gray-800 dark:border-red-800" />
                                                            </div>
                                                        </div>
                                                    </td>
                                                </tr>
                                            </template>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                            <div v-if="incorrectRows.length || incorrectColumns.length" class="min-w-0 border border-red-200 rounded-md dark:border-red-900">
                                <header class="px-4 py-3 text-sm border-b border-red-200 dark:border-red-900">
                                    <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Marked incorrect</h3>
                                    <span class="text-gray-500 dark:text-gray-400">To fix in the code, then re-review &middot; {{incorrectRows.length}} row{{incorrectRows.length === 1 ? '' : 's'}}<template v-if="incorrectColumns.length"> and {{incorrectColumns.length}} column{{incorrectColumns.length === 1 ? '' : 's'}}</template></span>
                                </header>
                                <ul class="text-xs divide-y divide-gray-100 dark:divide-gray-800">
 <li v-for="c in incorrectColumns" :key="'c' + c.index" class="flex gap-4 px-4 py-2">
                                        <span class="text-gray-400">Column</span>
                                        <span class="font-medium">{{c.label}}</span>
                                        <span class="text-red-700 dark:text-red-400">{{c.used_for.length ? 'read as ' + c.used_for.join(', ') : 'not read'}}</span>
                                        <span v-if="c.comment" class="text-gray-600 dark:text-gray-300">&ldquo;{{c.comment}}&rdquo;</span>
                                    </li>
                                    <li v-for="r in incorrectRows" :key="r.n" class="flex gap-4 px-4 py-2">
                                        <span class="text-gray-400">Row {{r.n}}</span>
                                        <span class="font-medium">{{r.description}}</span>
                                        <span v-if="r.comment" class="text-gray-600 dark:text-gray-300">&ldquo;{{r.comment}}&rdquo;</span>
                                        <span class="text-red-700 dark:text-red-400">{{r.skipped ? r.which + ' (' + r.label + ')' : 'matched ' + r.label}}</span>
                                    </li>
                                </ul>
                            </div>
                        </section>
                </section>

                <section
                    v-show="formOpen"
                    class="fixed inset-y-0 right-0 z-40 w-full lg:w-[80vw] overflow-y-auto bg-white shadow-2xl dark:bg-gray-900"
                >
                    <!--
                        The form is a panel over the list rather than a section above it. It is several
                        screens long, and above the list it pushed the list - the thing an admin comes
                        here to look at - off the bottom of the page and made every Edit a scroll.
                        The bar below stays on screen for the length of the form, which is also why
                        Save is on it.
                    -->
                    <div
                        v-if="!editId"
                        class="sticky top-0 z-20 flex items-center justify-between px-4 py-3 bg-white border-b border-gray-200 dark:bg-gray-900 dark:border-gray-700"
                    >
                        <p class="font-medium text-gray-800 dark:text-gray-100">New template for {{business.domain}}</p>
                        <button type="button" class="px-3 py-1.5 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50 dark:text-gray-300 dark:border-gray-600 dark:hover:bg-gray-800" @click="resetForm()">
                            Close
                        </button>
                    </div>
                    <!--
                        Edit mode used to be a wash of yellow over the whole section and a heading
                        that changed one word. Both scrolled away, and neither said which of the
                        rows below was open. This bar does, and it stays on screen for the length
                        of a form that is several screens long - which is also why Save is on it.
                    -->
                    <div
                        v-if="editId"
                        class="sticky top-0 z-20 flex flex-wrap items-center justify-between px-4 py-3 border-b shadow-sm gap-x-4 gap-y-2 border-amber-300 bg-amber-50/95 backdrop-blur dark:border-amber-700 dark:bg-amber-950/90"
                    >
                        <div class="flex items-center min-w-0 gap-x-3">
                            <span class="px-2 py-0.5 text-xs font-semibold tracking-wide uppercase rounded-full shrink-0 text-amber-900 bg-amber-200 dark:bg-amber-800 dark:text-amber-100">
                                Editing
                            </span>
                            <p class="text-sm font-medium truncate text-amber-900 dark:text-amber-100">
                                {{editName}}
                            </p>
                            <a
                                v-if="editSourceFile"
                                :href="route('admin.businesses.templates.source-file', [business.id, editId])"
                                class="text-sm font-medium underline shrink-0 text-amber-900 hover:text-amber-700 dark:text-amber-100"
                                :title="editSourceFile"
                            >Download uploaded file</a>
                        </div>

                        <div class="flex items-center gap-x-2">
                            <button
                                type="button"
                                class="px-3 py-1.5 text-sm font-medium transition-colors duration-200 border rounded-md border-amber-400 text-amber-900 hover:bg-amber-100 focus:outline-none dark:border-amber-700 dark:text-amber-100 dark:hover:bg-amber-900/40"
                                @click="resetForm()"
                            >
                                Close
                            </button>
                            <!-- The same submit as the one at the foot of the form, within reach of the top of it -->
                            <button
                                type="button"
                                :disabled="formTemplate.processing"
                                class="px-3 py-1.5 text-sm font-medium text-white transition-colors duration-200 bg-blue-700 rounded-md hover:bg-blue-600 focus:outline-none disabled:opacity-50"
                                @click="submit()"
                            >
                                {{formTemplate.processing && !testing ? 'Saving…' : 'Save changes'}}
                            </button>
                        </div>
                    </div>

                    <div class="px-6 py-10 mx-auto">
                        <p v-if="!editId" class="text-gray-500 dark:text-gray-400">
                            Describe an Excel template so uploads of it import. Start by choosing a sample spreadsheet.
                        </p>

                        <!--
                            This used to say the opposite - "reference only", because detection was
                            driven by config/TableTemplates.php and a row here changed nothing. The
                            rows are the detection now, so the warning that mattered is the other
                            one: saving this is a live change to what real uploads do.
                        -->
                        <p class="px-4 py-3 mt-6 text-sm border rounded-md text-emerald-800 bg-emerald-50 border-emerald-200 dark:bg-emerald-900/20 dark:text-emerald-300 dark:border-emerald-800">
                            <strong>Saving is live.</strong>
                            A new template is active from the moment it is saved, because it cannot be
                            saved until its test has passed. Untick &ldquo;Active&rdquo; to record one
                            without switching it on.
                        </p>


                        <!--
                            Recorded, tested, and switched off - which looks like nothing is wrong
                            from this screen, because every row is a row somebody finished. The only
                            place it showed was a red 0 in the Templates column of the admin users
                            list, which reads as "no templates recorded" and is a different problem.
                        -->
                        <p
                            v-if="templates.length && !liveCount"
                            class="px-4 py-3 mt-3 text-sm border rounded-md text-amber-800 bg-amber-50 border-amber-200 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-800"
                        >
                            &#9888; <strong>None of these {{templates.length}} templates is active</strong>, so uploads
                            from this business still import nothing. Edit one, tick
                            &ldquo;Active&rdquo; and save it to switch it on.
                        </p>

                        <!--
                            Reading the form out of a sample spreadsheet, rather than typing a
                            column of cell references out of one by eye. Writes nothing: it fills
                            the fields below, and the form underneath still has to be submitted.
                        -->
                        <div class="mt-6 border border-gray-200 rounded-lg dark:border-gray-700">
                            <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                                <h2 class="font-medium text-gray-800 dark:text-gray-100">Fill this in from a sample</h2>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    Choose one of this business's spreadsheets and it is read straight
                                    away. If a template already matches it, its columns are placed
                                    exactly; anything else is read by AI and marked as a suggestion.
                                    The file's contents are sent to Anthropic.
                                </p>
                            </div>

                            <div class="flex flex-wrap items-center gap-3 px-4 py-3">
                                <!--
                                    Choosing the file is the whole gesture. There was a "Read
                                    spreadsheet" button next to this, and nobody ever chose a sample
                                    and then decided against reading it - it was a second click to
                                    confirm the first one.
                                -->
                                <input
                                    type="file"
                                    accept=".xls,.xlsx,.csv"
                                    class="text-sm text-gray-600 dark:text-gray-300"
                                    :disabled="formSample.processing"
                                    @input="chooseSample($event.target.files[0])"
                                />

                                <span v-if="formSample.processing" class="text-sm text-emerald-700 dark:text-emerald-400">
                                    Reading&hellip;
                                </span>

                                <!--
                                    Reading by hand, which is now the exception rather than the
                                    button. Two of them:

                                    - it was not read automatically, because reading replaces every
                                      field and there is something here worth keeping. Said out loud
                                      and offered, rather than done quietly or not mentioned;
                                    - it was, and this is the way back - a read that failed at Anthropic
                                      would otherwise need a different file chosen before this one
                                      could be tried again, because choosing the same file twice is
                                      not something a file chooser reports.
                                -->
                                <span v-else-if="formSample.sample" class="flex flex-wrap items-center text-sm gap-x-2">
                                    <span v-if="readingWouldDiscardWork" class="text-gray-500 dark:text-gray-400">
                                        Not read &mdash; it would replace
                                        {{editId ? 'the template you are editing' : 'the values already in the form'}}.
                                    </span>
                                    <button type="button" class="text-blue-500 underline" @click="readSample()">
                                        {{readingWouldDiscardWork ? 'Read it anyway' : 'Read again'}}
                                    </button>
                                </span>

                                <InputError :message="formSample.errors.sample"/>
                                <!-- The same file both buttons use: read the form out of it, then test the form against it -->
                                <small class="w-full text-xs text-gray-500 dark:text-gray-400">
                                    The file chosen here is also what <strong>Test</strong> below runs the
                                    importer over, and a passing test is what lets a template be created.
                                    The rows it extracts are sent to Anthropic to be read as a materials list.
                                </small>
                            </div>

                            <!-- What came back: the values, where each came from, and every check run on the file -->
                            <div v-if="proposal" class="px-4 py-3 border-t border-gray-200 dark:border-gray-700">
                                <p v-if="!proposal.ok" class="text-sm text-red-600 dark:text-red-400">
                                    {{proposal.message}}
                                </p>

                                <template v-else>
                                    <p class="text-sm text-gray-700 dark:text-gray-300">
                                        Read <strong>{{proposal.file}}</strong>.
                                        <span v-if="proposal.detection">
                                            It already matches <strong>{{proposal.detection.name}}</strong>,
                                            whose heading row is row {{proposal.detection.heading_row}} starting at column
                                            {{proposal.detection.heading_column}}, so the cells below are the ones the
                                            importer itself reads.
                                        </span>
                                        <span v-else>
                                            No template matches it yet, so the cells below are suggestions &mdash;
                                            and saving them is what makes this spreadsheet import.
                                        </span>
                                    </p>

                                    <!-- The model, its confidence and what it says it did - or why it was not asked -->
                                    <p v-if="proposal.ai.used" class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                                        <span class="inline-flex px-2 py-0.5 text-xs rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">
                                            {{proposal.ai.model}} &middot; {{proposal.ai.confidence}} confidence
                                        </span>
                                        <span class="block mt-1">{{proposal.ai.notes}}</span>
                                    </p>
                                    <p v-else-if="proposal.ai.error" class="mt-2 text-sm text-amber-700 dark:text-amber-300">
                                        {{proposal.ai.error}}
                                    </p>

                                    <!-- Refused on save: a record that could not import anything -->
                                    <ul v-if="proposalErrors.length" class="mt-3 space-y-1 text-sm text-red-700 dark:text-red-400">
                                        <li v-for="(finding,index) in proposalErrors" :key="'error-'+index">&#10007; {{finding.message}}</li>
                                    </ul>

                                    <!-- Saved anyway, on purpose - a real spreadsheet is allowed to be odd -->
                                    <ul v-if="proposalWarnings.length" class="mt-3 space-y-1 text-sm text-amber-700 dark:text-amber-300">
                                        <li v-for="(finding,index) in proposalWarnings" :key="'warning-'+index">&#9888; {{finding.message}}</li>
                                    </ul>

                                    <ul v-if="proposalChecksPassed.length" class="mt-3 space-y-1 text-sm text-emerald-700 dark:text-emerald-400">
                                        <li v-for="(finding,index) in proposalChecksPassed" :key="'ok-'+index">&#10003; {{finding.message}}</li>
                                    </ul>
                                </template>
                            </div>
                        </div>

                        <div class="mt-4">
                            <div
                                v-if="openedAttempt"
                                class="p-3 mb-3 text-sm text-blue-900 bg-blue-50 border border-blue-300 rounded-md dark:bg-blue-950 dark:text-blue-100 dark:border-blue-800"
                            >
                                Loaded the proposal for <strong class="break-all">{{openedAttempt.file_name}}</strong>.
                                It failed its test, so treat every field as a guess. Download the file, choose it in
                                the Test box below, and adjust until it passes.
                                <a :href="attemptSampleUrl(openedAttempt)" class="ml-1 underline">Download the file</a>
                            </div>
                            <form @submit.prevent="submit()">
                                <div class="grid grid-cols-3 gap-3 mt-4">
                                    <!-- name -->
                                    <div>
                                        <InputLabel value="Name*"/>
                                        <input
                                            v-model="formTemplate.name"
                                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            type="text"
                                            placeholder="Tekla Assembly List"
                                            maxlength="255"
                                        />
                                        <InputError :message="formTemplate.errors.name"/>
                                        <small v-if="provenanceLabel('name')" class="block text-xs text-gray-500 dark:text-gray-400">{{provenanceLabel('name')}}</small>
                                    </div>

                                    <!-- source -->
                                    <div>
                                        <InputLabel value="Produced by*"/>
                                        <select
                                            v-model="formTemplate.source"
                                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option v-for="source in sources" :key="source" :value="source">{{source}}</option>
                                        </select>
                                        <InputError :message="formTemplate.errors.source"/>
                                    </div>

                                    <!-- type -->
                                    <div>
                                        <InputLabel value="Kind of document*"/>
                                        <select
                                            v-model="formTemplate.type"
                                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option v-for="type in types" :key="type" :value="type">{{type}}</option>
                                        </select>
                                        <InputError :message="formTemplate.errors.type"/>
                                    </div>
                                </div>

                                <!--
                                    Detection. These two fields are the whole of it, which is why
                                    they sit in their own box rather than in the grid above: the
                                    labels find the table anywhere in a sheet, and the heading cell
                                    is the origin every column below is measured from.
                                -->
                                <div class="p-4 mt-4 border border-indigo-200 rounded-lg bg-indigo-50/40 dark:border-indigo-800 dark:bg-indigo-900/10">
                                    <h3 class="font-medium text-gray-800 dark:text-gray-100">How an upload is recognised</h3>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                        A file matches when one of its rows carries these labels, in this order.
                                        They are compared exactly, so copy them as written &mdash; &ldquo;Length (mm)&rdquo;
                                        and &ldquo;Length[mm]&rdquo; are different labels.
                                    </p>

                                    <div class="grid grid-cols-1 gap-3 mt-3 sm:grid-cols-3">
                                        <div class="sm:col-span-2">
                                            <InputLabel value="Heading labels, in order*"/>
                                            <div
                                                v-for="(label,index) in formTemplate.expected_heading_labels"
                                                :key="'label-'+index"
                                                class="flex items-center mt-1 gap-x-2"
                                            >
                                                <input
                                                    v-model="formTemplate.expected_heading_labels[index]"
                                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                    type="text"
                                                    :placeholder="'Label ' + (index + 1)"
                                                    maxlength="255"
                                                />
                                                <button
                                                    type="button"
                                                    class="px-2 py-1 text-sm text-gray-500 hover:text-red-500"
                                                    @click="removeHeadingLabel(index)"
                                                >
                                                    &times;
                                                </button>
                                            </div>
                                            <button
                                                type="button"
                                                class="mt-2 text-sm text-blue-500 underline"
                                                @click="addHeadingLabel()"
                                            >
                                                Add a label
                                            </button>
                                            <InputError :message="formTemplate.errors.expected_heading_labels"/>
                                            <small v-if="provenanceLabel('expected_heading_labels')" class="block text-xs text-gray-500 dark:text-gray-400">{{provenanceLabel('expected_heading_labels')}}</small>
                                        </div>

                                        <div>
                                            <InputLabel value="Heading cell*"/>
                                            <input
                                                v-model="formTemplate.heading_cell"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                type="text"
                                                placeholder="e.g A6"
                                                maxlength="7"
                                            />
                                            <InputError :message="formTemplate.errors.heading_cell"/>
                                            <small class="block mt-1 text-xs text-gray-500 dark:text-gray-400">
                                                The cell the first label above sits in. Every column
                                                is measured from it, so the template still works when
                                                the table moves down the page.
                                            </small>
                                            <small v-if="provenanceLabel('heading_cell')" class="block text-xs text-gray-500 dark:text-gray-400">{{provenanceLabel('heading_cell')}}</small>
                                        </div>
                                    </div>
                                </div>

                                <!--
                                    The columns, as cells of the FIRST ROW OF DATA. All on one row:
                                    a record naming three different rows describes no table, and is
                                    refused.
                                -->
                                <div class="p-4 mt-4 border border-gray-200 rounded-lg dark:border-gray-700">
                                    <h3 class="font-medium text-gray-800 dark:text-gray-100">Which column is which</h3>
                                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                        A cell from the <strong>first row of data</strong> for each column the
                                        spreadsheet has. Leave a column blank if there is no such column.
                                    </p>

                                    <div class="grid grid-cols-2 gap-3 mt-3 sm:grid-cols-4">
                                        <div v-for="column in columnFields" :key="column.field">
                                            <InputLabel :value="column.label"/>
                                            <input
                                                v-model="formTemplate[column.field]"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                type="text"
                                                placeholder="e.g B7"
                                                maxlength="7"
                                            />
                                            <InputError :message="formTemplate.errors[column.field]"/>
                                            <small class="block text-xs text-gray-500 dark:text-gray-400">{{column.hint}}</small>
                                            <small v-if="provenanceLabel(column.field)" class="block text-xs text-gray-500 dark:text-gray-400">{{provenanceLabel(column.field)}}</small>
                                        </div>
                                    </div>
                                </div>

                                <!--
                                    Everything a spreadsheet only occasionally needs. Collapsed, and
                                    opened by the parser when it has something to put in it - an
                                    admin who never opens it would otherwise not see what it read.
                                -->
                                <details :open="advancedOpen" class="p-4 mt-4 border border-gray-200 rounded-lg dark:border-gray-700">
                                    <summary class="font-medium text-gray-800 cursor-pointer dark:text-gray-100">
                                        Advanced &mdash; where the table stops, marks, built-up descriptions
                                    </summary>

                                    <div class="grid grid-cols-1 gap-3 mt-4 sm:grid-cols-3">
                                        <div>
                                            <InputLabel value="Skip / end check cell"/>
                                            <input
                                                v-model="formTemplate.skip_or_finish_check_cell"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                type="text"
                                                placeholder="e.g B7"
                                                maxlength="7"
                                            />
                                            <InputError :message="formTemplate.errors.skip_or_finish_check_cell"/>
                                            <small class="block text-xs text-gray-500 dark:text-gray-400">
                                                The column the two rules below watch. Blank follows the description column.
                                            </small>
                                        </div>

                                        <div>
                                            <InputLabel value="Skip rows whose check cell reads"/>
                                            <input
                                                v-model="formTemplate.should_skip_row"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                type="text"
                                                placeholder="e.g Subtotal"
                                                maxlength="255"
                                            />
                                            <InputError :message="formTemplate.errors.should_skip_row"/>
                                            <small class="block text-xs text-gray-500 dark:text-gray-400">
                                                Blank skips rows whose check cell is empty.
                                            </small>
                                        </div>

                                        <div>
                                            <InputLabel value="Stop when the check cell reads"/>
                                            <input
                                                v-model="formTemplate.is_last_data_row"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                type="text"
                                                placeholder="e.g Total"
                                                maxlength="255"
                                            />
                                            <InputError :message="formTemplate.errors.is_last_data_row"/>
                                            <small class="block text-xs text-gray-500 dark:text-gray-400">
                                                Blank stops at two blank check cells in a row.
                                            </small>
                                        </div>

                                        <div>
                                            <InputLabel value="Assembly mark"/>
                                            <select
                                                v-model="formTemplate.assembly_mark_rule"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            >
                                                <option value="NONE">No mark</option>
                                                <option value="COLUMN">From a column, per row</option>
                                                <option value="FIXED">From one cell, for every row</option>
                                            </select>
                                            <InputError :message="formTemplate.errors.assembly_mark_rule"/>
                                        </div>

                                        <div v-if="formTemplate.assembly_mark_rule !== 'NONE'">
                                            <InputLabel :value="formTemplate.assembly_mark_rule === 'COLUMN' ? 'Mark cell (first data row)' : 'Mark cell (the one cell)'"/>
                                            <input
                                                v-model="formTemplate.assembly_mark_cell"
                                                class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                type="text"
                                                placeholder="e.g A7"
                                                maxlength="7"
                                            />
                                            <InputError :message="formTemplate.errors.assembly_mark_cell"/>
                                        </div>
                                    </div>

                                    <!--
                                        For tables with no description column at all. The bolt
                                        summaries are the example: "M" + diameter + grade + length
                                        + "mm" is the only thing that says what the row is.
                                    -->
                                    <div class="pt-4 mt-4 border-t border-gray-200 dark:border-gray-700">
                                        <InputLabel value="Description built from other columns"/>
                                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                                            Only for a table with no description column. The cells are joined
                                            with spaces, in order, between the prefix and the suffix.
                                        </p>

                                        <div class="flex flex-wrap items-end gap-2 mt-2">
                                            <div class="w-24">
                                                <InputLabel value="Prefix"/>
                                                <input
                                                    v-model="formTemplate.compound_description_prefix"
                                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                    type="text"
                                                    placeholder="M"
                                                    maxlength="50"
                                                />
                                            </div>

                                            <div
                                                v-for="(cell,index) in formTemplate.compound_description_cells"
                                                :key="'compound-'+index"
                                                class="w-24"
                                            >
                                                <InputLabel :value="'Cell ' + (index + 1)"/>
                                                <div class="flex items-center gap-x-1">
                                                    <input
                                                        v-model="formTemplate.compound_description_cells[index]"
                                                        class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                        type="text"
                                                        placeholder="A8"
                                                        maxlength="7"
                                                    />
                                                    <button
                                                        type="button"
                                                        class="text-sm text-gray-500 hover:text-red-500"
                                                        @click="removeCompoundCell(index)"
                                                    >
                                                        &times;
                                                    </button>
                                                </div>
                                            </div>

                                            <div class="w-24">
                                                <InputLabel value="Suffix"/>
                                                <input
                                                    v-model="formTemplate.compound_description_suffix"
                                                    class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                                    type="text"
                                                    placeholder="mm"
                                                    maxlength="50"
                                                />
                                            </div>

                                            <button
                                                type="button"
                                                class="pb-2 text-sm text-blue-500 underline"
                                                @click="addCompoundCell()"
                                            >
                                                Add a cell
                                            </button>
                                        </div>
                                        <InputError :message="formTemplate.errors.compound_description_cells"/>
                                    </div>
                                </details>

                                <div class="grid grid-cols-3 gap-3 mt-4">
                                    <!--
                                        screenshot

                                        Drawn, not pasted. This used to be a single-line input asking
                                        for 750KB of base64 and a link to somebody's CodePen for
                                        converting a screenshot into one, per template. Reading or
                                        testing a sample now draws the picture from the sheet itself,
                                        so there is nothing here to fill in - only something to look at.
                                    -->
                                    <div class="col-span-2">
                                        <InputLabel value="Screenshot"/>
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            Drawn from the sample spreadsheet, with the heading row and the
                                            first row of data marked and every recorded column tagged.
                                        </p>

                                        <div class="flex flex-wrap items-start mt-2 gap-x-6 gap-y-3">
                                            <!-- The one this save would store -->
                                            <figure v-if="formTemplate.screenshot" class="flex items-center gap-x-2">
                                                <img
                                                    class="object-contain w-32 h-20 border rounded bg-gray-50 border-emerald-300 dark:border-emerald-700 dark:bg-gray-800"
                                                    :src="formTemplate.screenshot"
                                                    alt="Screenshot drawn from the sample spreadsheet"
                                                />
                                                <figcaption class="text-xs text-gray-500 dark:text-gray-400">
                                                    <span class="block">{{editId ? 'New, from the sample just read' : 'Stored with this template'}}</span>
                                                    <!-- Replacing a curated screenshot is a decision, so it stays undoable -->
                                                    <button
                                                        v-if="editId && editHasScreenshot"
                                                        type="button"
                                                        class="mt-1 text-blue-500 underline"
                                                        @click="formTemplate.screenshot = null"
                                                    >
                                                        Keep the stored one instead
                                                    </button>
                                                </figcaption>
                                            </figure>

                                            <!-- What is stored today, so "keep the stored one" means something -->
                                            <figure v-if="editId && editHasScreenshot" class="flex items-center gap-x-2">
                                                <img
                                                    class="object-contain w-32 h-20 border border-gray-200 rounded bg-gray-50 dark:border-gray-700 dark:bg-gray-800"
                                                    :src="screenshotUrl(editId)"
                                                    alt="Current screenshot"
                                                />
                                                <figcaption class="text-xs text-gray-500 dark:text-gray-400">Currently stored</figcaption>
                                            </figure>

                                            <p
                                                v-if="!formTemplate.screenshot && !(editId && editHasScreenshot)"
                                                class="text-xs text-gray-500 dark:text-gray-400"
                                            >
                                                None yet &mdash; read or test a sample spreadsheet above and one is drawn from it.
                                                A template with no screenshot is listed without a thumbnail, and nothing else changes.
                                            </p>
                                        </div>

                                        <InputError :message="formTemplate.errors.screenshot"/>
                                    </div>

                                    <!-- length_width_units -->
                                    <div>
                                        <InputLabel value="Length/width units*"/>
                                        <select
                                            v-model="formTemplate.length_width_units"
                                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="m">Meters (m)</option>
                                            <option value="mm">Millimeters (mm)</option>
                                        </select>
                                        <InputError :message="formTemplate.errors.length_width_units"/>

                                        <!--
                                            Recorded, not applied. CsvService::normaliseLengthWidthRequired()
                                            ignores the template's units on purpose, and normalisedLength()
                                            applies "below 20 must be meters" whatever they say. Saying so
                                            here, because the field otherwise reads as a setting.
                                        -->
                                        <small class="block mt-1 text-gray-500 dark:text-gray-400">
                                            Recorded for reference. The importer does not read this: lengths
                                            are converted by the &ldquo;below 20 must be meters&rdquo; rule
                                            in <code>normalisedLength()</code> regardless.
                                        </small>
                                    </div>

                                    <!-- web_source -->
                                    <div class="col-span-3">
                                        <InputLabel value="Where this report format is documented"/>
                                        <input
                                            v-model="formTemplate.web_source"
                                            class="w-full rounded-md border-gray-300 shadow-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            type="text"
                                            placeholder="https://…"
                                        />
                                        <InputError :message="formTemplate.errors.web_source"/>
                                    </div>

                                    <!--
                                        The two decisions a spreadsheet cannot be read for. Active
                                        used to decide nothing at all; it is now what puts the
                                        template in front of real uploads.
                                    -->
                                    <div class="col-span-3 flex flex-wrap items-center gap-x-6 gap-y-2">
                                        <div class="flex items-center gap-x-2">
                                            <Checkbox
                                                :checked="formTemplate.active"
                                                @update:checked="formTemplate.active = $event"
                                            />
                                            <InputLabel value="Active — match uploads against this"/>
                                            <InputError :message="formTemplate.errors.active"/>
                                        </div>

                                    </div>
                                </div>

                                <!--
                                    Test before Create, and now Test *or no* Create: a record can pass
                                    every check on this page and still import no steel, so the only
                                    thing that says it works is running the importer over a real
                                    spreadsheet and seeing materials come out. It saves nothing either
                                    way. Editing a recorded template is not gated - the gate is on
                                    recording one - so Update is always available.
                                -->
                                <div class="flex flex-wrap items-center gap-3 mt-4">
                                    <button
                                        type="button"
                                        :disabled="formTemplate.processing || !formSample.sample"
                                        class="px-4 py-2 text-sm font-medium tracking-wide transition-colors duration-300 transform border rounded-md text-emerald-800 border-emerald-700 hover:bg-emerald-50 focus:outline-none disabled:opacity-50 dark:text-emerald-300 dark:hover:bg-emerald-900/20"
                                        @click="runTest()"
                                    >
                                        {{testing ? 'Testing…' : (editId ? 'Test' : 'Test (required)')}}
                                    </button>

                                    <button
                                        type="submit"
                                        :disabled="formTemplate.processing || !canSubmit"
                                        class="flex-1 px-4 py-2 text-sm font-medium tracking-wide text-white capitalize transition-colors duration-300 transform bg-blue-700 rounded-md hover:bg-blue-600 focus:outline-none focus:bg-blue-600 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        <span v-if="editId">Updat{{formTemplate.processing && !testing ? 'ing...' : 'e'}}</span>
                                        <span v-else>Creat{{formTemplate.processing && !testing ? 'ing...' : 'e'}}</span>
                                    </button>
                                </div>

                                <!-- Why Create is not available, which is the whole of what the gate owes an admin -->
                                <p v-if="blockedReason" class="mt-2 text-xs text-amber-700 dark:text-amber-300">
                                    &#9888; {{blockedReason}}
                                </p>
                                <p v-else-if="!formSample.sample" class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                                    Choose a sample spreadsheet above to test this template against one.
                                </p>
                                <p v-else-if="!editId" class="mt-2 text-xs text-emerald-700 dark:text-emerald-400">
                                    &#10003; Every check passed for these values, so this template can be created.
                                    <template v-if="formTemplate.active">
                                        It goes live on save &mdash; uploads of this spreadsheet start importing.
                                    </template>
                                    <template v-else>
                                        &ldquo;Active&rdquo; is unticked, so it is recorded without being matched against uploads.
                                    </template>
                                </p>
                                <InputError :message="formTemplate.errors.sample"/>
                                <InputError :message="formTemplate.errors.template_test_token"/>
                                <InputError :message="formTemplate.errors.version"/>
                            </form>

                            <!--
                                What the importer did with these values. Not a rehearsal of it: the
                                rows below came out of CsvService itself, and the verdict on each one
                                is the gate it would fall at in a real import.
                            -->
                            <div v-if="lastTest" class="mt-6 border border-gray-200 rounded-lg dark:border-gray-700">
                                <div class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <h2 class="font-medium text-gray-800 dark:text-gray-100">
                                            What this template imports
                                        </h2>

                                        <!-- The verdict, in one word, because it is what Create turns on -->
                                        <span
                                            :class="testPassed && !testIsStale ? toneClasses('ok') : toneClasses('error')"
                                            class="px-3 py-1 text-xs font-semibold rounded-full"
                                        >
                                            {{testPassed && !testIsStale ? 'Test passed' : 'Test not passed'}}
                                        </span>
                                    </div>

                                    <p v-if="!lastTest.ok" class="mt-1 text-sm text-red-600 dark:text-red-400">
                                        {{lastTest.message}}
                                    </p>

                                    <template v-else>
                                        <p class="mt-1 text-sm text-gray-700 dark:text-gray-300">
                                            <strong>{{lastTest.headline}}</strong>
                                            Read from {{lastTest.file}}, saving nothing.
                                        </p>

                                        <!--
                                            The values have moved on since this was run, so the rows
                                            below describe a template that is no longer in the form.
                                        -->
                                        <p v-if="testIsStale" class="mt-2 text-sm text-amber-700 dark:text-amber-300">
                                            &#9888; The form has changed since this test ran. Test again to see what the current values extract.
                                        </p>

                                        <div v-if="lastTest.summary.counts.length" class="flex flex-wrap gap-2 mt-3">
                                            <span
                                                v-for="count in lastTest.summary.counts"
                                                :key="count.status"
                                                :class="toneClasses(count.tone)"
                                                class="px-3 py-1 text-xs rounded-full"
                                            >
                                                {{count.count}} {{count.label.toLowerCase()}}
                                            </span>
                                        </div>
                                    </template>
                                </div>

                                <!--
                                    The checks, every one named and answered. This is the gate made
                                    visible: a cross is a template that cannot be created, a warning is
                                    something odd that is allowed to be odd, and a dash is a check that
                                    could not be asked at all - which is not the same as one that passed.
                                -->
                                <div v-if="testChecks.length" class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <h3 class="text-sm font-semibold text-gray-800 dark:text-gray-100">Checks performed</h3>
                                        <span class="text-xs text-gray-500 dark:text-gray-400">
                                            {{testChecksPassedCount}} of {{testChecks.length}} passed<span v-if="testChecksFailed.length">, {{testChecksFailed.length}} blocking</span>
                                        </span>
                                    </div>

                                    <ul class="mt-3 space-y-2">
                                        <li v-for="check in testChecks" :key="check.key" class="flex text-sm gap-x-2">
                                            <span :class="checkClasses(check.status)" class="w-4 font-semibold text-center shrink-0">
                                                {{checkMark(check.status)}}
                                            </span>
                                            <span class="min-w-0">
                                                <span :class="checkClasses(check.status)">{{check.label}}</span>
                                                <small class="block text-xs text-gray-500 dark:text-gray-400">{{check.detail}}</small>
                                            </span>
                                        </li>
                                    </ul>
                                </div>

                                <!--
                                    What a reader who knows steel made of the rows themselves. The
                                    checks above carry its answers; this is its own words, and the
                                    specific rows it objected to.
                                -->
                                <div v-if="lastTest.review" class="px-4 py-3 border-b border-gray-200 dark:border-gray-700">
                                    <h3 class="text-sm font-semibold text-gray-800 dark:text-gray-100">What AI made of the extracted rows</h3>

                                    <template v-if="lastTest.review.used">
                                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                                            <span class="inline-flex px-2 py-0.5 text-xs rounded-full bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">
                                                {{lastTest.review.model}} &middot; {{lastTest.review.verdict}} &middot; {{lastTest.review.confidence}} confidence
                                            </span>
                                            <span class="block mt-1">{{lastTest.review.summary}}</span>
                                        </p>

                                        <ul v-if="lastTest.review.issues.length" class="mt-2 space-y-1 text-sm text-amber-700 dark:text-amber-300">
                                            <li v-for="(issue,index) in lastTest.review.issues" :key="'review-issue-'+index">&#9888; {{issue}}</li>
                                        </ul>
                                    </template>

                                    <!-- Unreachable, which is not evidence against a template and blocks nothing -->
                                    <p v-else class="mt-2 text-sm text-gray-500 dark:text-gray-400">
                                        {{lastTest.review.error}}
                                    </p>
                                </div>

                                <template v-if="lastTest.ok">
                                    <!--
                                        The same three lists the parser shows, answered by a real
                                        extraction. Cell by cell rather than check by check: the list
                                        above says whether the lengths came off every row, and this one
                                        says that D7 holds 9000.
                                    -->
                                    <div
                                        v-if="testFindings.length"
                                        class="px-4 py-3 border-b border-gray-200 dark:border-gray-700"
                                    >
                                        <h3 class="mb-2 text-sm font-semibold text-gray-800 dark:text-gray-100">Cell by cell</h3>

                                        <ul v-if="testErrors.length" class="space-y-1 text-sm text-red-700 dark:text-red-400">
                                            <li v-for="(finding,index) in testErrors" :key="'test-error-'+index">&#10007; {{finding.message}}</li>
                                        </ul>

                                        <ul v-if="testWarnings.length" class="mt-2 space-y-1 text-sm text-amber-700 dark:text-amber-300">
                                            <li v-for="(finding,index) in testWarnings" :key="'test-warning-'+index">&#9888; {{finding.message}}</li>
                                        </ul>

                                        <ul v-if="testChecksPassed.length" class="mt-2 space-y-1 text-sm text-emerald-700 dark:text-emerald-400">
                                            <li v-for="(finding,index) in testChecksPassed" :key="'test-ok-'+index">&#10003; {{finding.message}}</li>
                                        </ul>
                                    </div>

                                    <!-- The materials themselves, row by row, as the importer read them -->
                                    <div v-if="lastTest.rows.length" class="overflow-auto max-h-96">
                                        <table class="min-w-full text-sm divide-y divide-gray-200 dark:divide-gray-700">
                                            <thead class="bg-gray-50 dark:bg-gray-800">
                                                <tr>
                                                    <th scope="col" class="px-3 py-2 font-normal text-left text-gray-500 dark:text-gray-400">Row</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-left text-gray-500 dark:text-gray-400">Description</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-left text-gray-500 dark:text-gray-400">Read as</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-right text-gray-500 dark:text-gray-400">Qty</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-right text-gray-500 dark:text-gray-400">Length</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-right text-gray-500 dark:text-gray-400">Width</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-left text-gray-500 dark:text-gray-400">Mark</th>
                                                    <th scope="col" class="px-3 py-2 font-normal text-left text-gray-500 dark:text-gray-400">Verdict</th>
                                                </tr>
                                            </thead>
                                            <tbody class="bg-white divide-y divide-gray-200 dark:divide-gray-700 dark:bg-gray-900">
                                                <tr v-for="(row,index) in lastTest.rows" :key="'test-row-'+index">
                                                    <td class="px-3 py-2 text-gray-500 align-top whitespace-nowrap dark:text-gray-400">
                                                        {{row.sheet_row}}
                                                        <!-- Which of the tables in the file this row came out of -->
                                                        <small v-if="lastTest.tables.length > 1" class="block text-xs">table {{row.table}}</small>
                                                    </td>
                                                    <td class="px-3 py-2 align-top">
                                                        <span class="font-medium text-gray-800 dark:text-gray-100">{{row.description}}</span>
                                                        <!--
                                                            The columns that are not critical but are
                                                            read: an empty one here is a column that
                                                            is either absent or in the wrong place.
                                                        -->
                                                        <small v-if="row.material || row.grade || row.surface" class="block text-xs text-gray-500 dark:text-gray-400">
                                                            {{[row.material,row.grade,row.surface].filter((value) => value).join(' · ')}}
                                                        </small>
                                                    </td>
                                                    <td class="px-3 py-2 text-gray-600 align-top whitespace-nowrap dark:text-gray-300">
                                                        {{row.product_category ?? '—'}}
                                                        <!-- More than one is what the customer has to clarify before nesting -->
                                                        <small v-if="row.matches > 1" class="block text-xs">{{row.matches}} matches</small>
                                                    </td>
                                                    <td class="px-3 py-2 text-right text-gray-600 align-top whitespace-nowrap dark:text-gray-300">
                                                        {{row.sub_qty ?? '—'}}
                                                    </td>
                                                    <td class="px-3 py-2 text-right text-gray-600 align-top whitespace-nowrap dark:text-gray-300">
                                                        {{row.length_required ?? '—'}}
                                                        <!--
                                                            What the importer stores, after the
                                                            "below 20 must be meters" rule. Shown
                                                            when it differs, because a 9 becoming
                                                            9000 is the conversion most worth seeing.
                                                        -->
                                                        <small v-if="row.length_mm !== null && row.length_mm !== row.length_required" class="block text-xs">
                                                            &rarr; {{row.length_mm}}mm
                                                        </small>
                                                    </td>
                                                    <td class="px-3 py-2 text-right text-gray-600 align-top whitespace-nowrap dark:text-gray-300">
                                                        {{row.width_required ?? '—'}}
                                                    </td>
                                                    <td class="px-3 py-2 text-gray-600 align-top dark:text-gray-300">
                                                        {{row.assembly_mark ?? '—'}}
                                                    </td>
                                                    <td class="px-3 py-2 align-top">
                                                        <span :class="toneClasses(row.tone)" class="inline-flex px-2 py-0.5 text-xs rounded-full whitespace-nowrap">
                                                            {{row.status_label}}
                                                        </span>
                                                        <small v-if="row.note" class="block max-w-sm mt-1 text-xs text-gray-500 whitespace-normal dark:text-gray-400">
                                                            {{row.note}}
                                                        </small>
                                                    </td>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>

                                    <p
                                        v-if="lastTest.summary.extracted > lastTest.summary.checked"
                                        class="px-4 py-3 text-xs text-gray-500 border-t border-gray-200 dark:border-gray-700 dark:text-gray-400"
                                    >
                                        Showing the first {{lastTest.summary.checked}} of {{lastTest.summary.extracted}} extracted rows.
                                    </p>
                                </template>
                            </div>
                        </div>
                    </div>
                </section>


                <section class="mt-5">
                    <div class="flex items-center gap-x-3">
                        <h2 class="text-lg font-medium text-gray-800 dark:text-white">Templates</h2>

                        <span class="px-3 py-1 text-xs text-blue-600 bg-blue-100 rounded-full dark:bg-gray-800 dark:text-blue-400">{{templates.length}} recorded</span>
                        <span class="px-3 py-1 text-xs text-emerald-600 bg-emerald-100 rounded-full dark:bg-gray-800 dark:text-emerald-400">{{liveCount}} matched against uploads</span>
                        <!--
                            Written by a customer's upload and never read by anybody here. Not a warning -
                            they passed the same checklist a typed one has to pass, which is why they are
                            live. A reading list.
                        -->
                        <span
                            v-if="unreviewedCount"
                            class="px-3 py-1 text-xs rounded-full text-amber-700 bg-amber-100 dark:bg-gray-800 dark:text-amber-300"
                        >{{unreviewedCount}} not reviewed</span>
                    </div>

                    <div class="flex flex-col mt-6">
                        <div class="-mx-4 -my-2 overflow-x-auto sm:-mx-6 lg:-mx-8">
                            <div class="inline-block min-w-full py-2 align-middle md:px-6 lg:px-8">
                                <div class="overflow-hidden border border-gray-200 dark:border-gray-700 md:rounded-lg">
                                    <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700">
                                        <thead class="bg-gray-50 dark:bg-gray-800">
                                            <tr>
                                                <th scope="col" class="py-3.5 px-4 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                    Name
                                                </th>

                                                

                                                <th scope="col" class="px-4 py-3.5 text-sm font-normal text-left rtl:text-right text-gray-500 dark:text-gray-400">
                                                    Status
                                                </th>


                                                <th scope="col" class="relative py-3.5 px-4">
                                                    <span class="sr-only">Edit</span>
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody class="bg-white divide-y divide-gray-200 dark:divide-gray-700 dark:bg-gray-900">
                                            <tr v-for="template in templates" :key="template.id" :id="`template-${template.id}`" class="target:bg-amber-50">
                                                    <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                        <div class="flex items-center gap-x-3">
                                                            <!--
                                                                The screenshot is how an admin recognises a template, so show it at a
                                                                readable size. It comes from its own cacheable endpoint rather than
                                                                inline in the props - 750KB of base64 per template, on every visit.

                                                                "contain", and a link to the full size: a drawn screenshot is as wide as
                                                                the sheet it draws, and a Tekla report reaching column S is six times
                                                                wider than it is tall. Cropped to a 128x80 box it showed column A.
                                                            -->
                                                            <button v-if="template.has_screenshot"
                                                               type="button"
                                                               @click="shotTemplate = template"
                                                               title="View the screenshot">
                                                                <img class="object-contain w-32 h-20 border border-gray-200 rounded cursor-zoom-in bg-gray-50 dark:border-gray-700 dark:bg-gray-800"
                                                                     :src="screenshotUrl(template.id)"
                                                                     loading="lazy"
                                                                     :alt="template.name">
                                                            </button>
                                                            <!--
                                                                No screenshot to ask for. The seeded templates have none -
                                                                they are ours, not photographs of a customer's file - and
                                                                an <img> pointed at the endpoint would 404 for each.
                                                            -->
                                                            <div v-else class="flex items-center justify-center w-32 h-20 text-xs text-gray-400 border border-gray-200 border-dashed rounded dark:border-gray-700">
                                                                No screenshot
                                                            </div>
                                                            <div>
                                                                <h2 class="font-medium text-gray-800 dark:text-white">
                                                                    {{ template.name }}
                                                                </h2>
                                                                <small class="block text-gray-500 dark:text-gray-400">{{template.source}}</small>
                                                                <!--
                                                                    A customer's own upload wrote this one, and nobody here has
                                                                    read it since. Worth saying where the name is, because every
                                                                    other row on this screen was typed by one of us.
                                                                -->
                                                                <small
                                                                    v-if="template.awaiting_review"
                                                                    class="inline-block mt-1 px-2 py-0.5 text-xs rounded-full text-amber-800 bg-amber-100 dark:bg-amber-900/40 dark:text-amber-300"
                                                                >
                                                                    Needs review
                                                                </small>
                                                                <!-- Why this row cannot detect, or reads oddly: kept from the old Detects column -->
                                                                <!--
                                                            Recorded before templates drove detection, so it describes a
                                                            spreadsheet without being able to find one. Worth keeping and
                                                            worth saying, or an admin wonders why the file never imports.
                                                        -->
                                                        <small
                                                            v-for="(reason,index) in template.detection.blocked_by"
                                                            :key="'blocked-'+index"
                                                            class="block max-w-xs text-red-700 whitespace-normal dark:text-red-400"
                                                        >
                                                            &#10007; {{reason}}
                                                        </small>

                                                        <!--
                                                            Everything odd about the row that is not bad enough to refuse.
                                                            None of it stops the row being saved, so this list is the only
                                                            place the disagreement is ever seen.
                                                        -->
                                                        <small
                                                            v-for="(warning,index) in template.detection.warnings"
                                                            :key="'warning-'+index"
                                                            class="block max-w-xs text-amber-700 whitespace-normal dark:text-amber-300"
                                                        >
                                                            &#9888; {{warning}}
                                                        </small>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    
                                                    <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                                        <div
                                                            :class="template.detection.detects ? 'bg-emerald-100/60' : 'bg-yellow-100/60'"
                                                            class="inline-flex items-center px-3 py-1 rounded-full gap-x-2 dark:bg-gray-800"
                                                        >
                                                            <span
                                                                :class="template.detection.detects ? 'bg-emerald-500' : 'bg-yellow-500'"
                                                                class="h-1.5 w-1.5 rounded-full"
                                                            ></span>

                                                            <h2
                                                                :class="template.detection.detects ? 'text-emerald-500' : 'text-yellow-500'"
                                                                class="text-sm font-normal "
                                                            >
                                                                {{template.detection.detects ? 'Live' : (template.active ? 'Cannot detect' : 'Switched off')}}
                                                            </h2>
                                                        </div>
                                                    </td>
                                                    <td class="px-4 py-4 text-sm whitespace-nowrap">
                                                        <div class="flex items-center gap-x-6">
                                                            <!-- Fixed width so Edit and Delete stay in their columns when there is nothing to review -->
                                                            <span class="inline-block w-14">
                                                                <button
                                                                    v-if="template.awaiting_review || template.awaiting_release"
                                                                    type="button"
                                                                    @click="openedForReview(template)"
                                                                    class="text-sm font-medium text-emerald-700 hover:text-emerald-600 dark:text-emerald-400 focus:outline-none">Review</button>
                                                            </span>

                                                            <button
                                                                type="button"
                                                                @click="initiateUpdate(template)"
                                                                class="text-sm font-medium text-blue-600 hover:text-blue-500 dark:text-blue-400 focus:outline-none">Edit</button>

                                                            <button
                                                                type="button"
                                                                @click="submitDelete(template)"
                                                                class="text-sm font-medium text-red-600 hover:text-red-500 dark:text-red-400 focus:outline-none">Delete</button>
                                                        </div>
                                                    </td>
                                                </tr>

                                            <tr v-if="templates.length === 0">
                                                <td colspan="4" class="px-4 py-6 text-sm text-center text-gray-500 dark:text-gray-400">
                                                    No templates recorded yet, so no upload will import.
                                                </td>
                                            </tr>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>


            </div>
        </div>
    </AuthenticatedLayout>

    <ConfirmModal
        v-if="confirmDialog"
        :title="confirmDialog.title"
        :message="confirmDialog.message"
        :confirmLabel="confirmDialog.confirmLabel"
        :tone="confirmDialog.tone"
        @confirm="confirmDialogAccepted()"
        @cancel="confirmDialogCancelled()"
    />
    <!-- Screenshot, full size. Click anywhere or press Escape to close -->
    <div v-if="shotTemplate" class="fixed inset-0 z-50 flex items-center justify-center p-6 bg-black/70" @click="shotTemplate = null">
        <div class="max-w-[95vw] max-h-[92vh] overflow-auto bg-white rounded-lg shadow-2xl dark:bg-gray-900" @click.stop>
            <div class="sticky top-0 flex items-center justify-between px-4 py-2 bg-white border-b border-gray-200 dark:bg-gray-900 dark:border-gray-700">
                <p class="text-sm font-medium text-gray-800 dark:text-gray-100">{{shotTemplate.name}}</p>
                <button type="button" class="px-3 py-1 text-sm text-gray-600 border border-gray-300 rounded-md hover:bg-gray-50 dark:text-gray-300 dark:border-gray-600" @click="shotTemplate = null">Close</button>
            </div>
            <img :src="screenshotUrl(shotTemplate.id)" :alt="shotTemplate.name" class="block max-w-none">
        </div>
    </div>
</template>
