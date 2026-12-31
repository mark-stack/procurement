<script setup>
    //General Imports
    import {computed, onMounted, ref, watch} from "vue";
    import {Head, Link, router, useForm, usePage} from "@inertiajs/vue3";
    import axios from "axios";

    //Component Imports
    import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
    import CardButtonBlue from "@/Components/Buttons/CardButtonBlue.vue";
    import CardButtonYellow from "@/Components/Buttons/CardButtonYellow.vue";
    import Dropdown from "@/Components/Dropdown.vue";
    import StagePill from "@/Components/StagePill.vue";
    import RequiredByPill from "@/Components/RequiredByPill.vue";
    import ActionRequiredFooter from "@/Components/ActionRequiredFooter.vue";
    import WaitingToQuoteFooter from "@/Components/WaitingToQuoteFooter.vue";
    import NextStepFooter from "@/Components/NextStepFooter.vue";
    import moment from "moment";
    import PageLoadingOverlay from "@/Components/PageLoadingOverlay.vue";
    import BatchBomModal from "@/Components/Modals/BatchBomModal.vue";
    import BatchCertificatesModal from "@/Components/Modals/BatchCertificatesModal.vue";
    import ConfirmModal from "@/Components/Modals/ConfirmModal.vue";
    import OrderListModal from "@/Components/Modals/OrderListModal.vue";
    import NewProjectModal from "@/Components/Modals/NewProjectModal.vue";

    //Shared methods
    import shared from "@/Shared/shared.js";
    import useConfirm from "@/Shared/useConfirm.js";
    import startQuotingDialog from "@/Shared/startQuotingDialog.js";
    import reNestDialog from "@/Shared/reNestDialog.js";

    //Props
    const props = defineProps({
        batches: Array,
        //What batching has saved this calendar year. Deferred, so null until it arrives
        ytdSavings: {
            type: Object,
            default: null,
        },
        //The colleagues a new project can be created for, for the modal below
        colleagues: {
            type: Array,
            default: () => [],
        },
        /*
         * Whether the open batch card's menu may offer "Start quoting" - the same gate the board
         * draws its own button from, and the one QuoteController::store aborts 403 on. See
         * NestingIndexController.
         */
        prerequisiteStartQuoting: Boolean,
        /*
         * Which plan this page was drawn from, sent back with the press so the server can refuse a
         * nest that has moved since. Deferred, so null until it arrives - and a press before then is
         * simply unchecked. See NestingFingerprint.
         */
        planToken: {
            type: String,
            default: null,
        },
        /*
         * Jobs left half imported, awaiting the user's answer at a price book clarification. Deferred
         * by the server, so it is undefined until a moment after the page draws.
         */
        awaitingClarification: {
            type: Array,
            default: () => [],
        },
    });

    //Forms
    const formQuoteStore = useForm({});
    const formBreakBatch = useForm({});
    //The press that takes the card off the page altogether - see confirmMarkDone()
    const formMarkDone = useForm({});
    const formMarkQuoted = useForm({});
    const formMarkOrdered = useForm({});
    const formMarkDelivered = useForm({});

    //Confirmation
    const {confirmDialog, askToConfirm, confirmDialogAccepted, confirmDialogCancelled} = useConfirm();

    //Variables
    /*
     * Which card's button was pressed, not whether any was. Nesting a batch is the slowest read in
     * the app, so the card that was clicked says "Calculating..." and the rest of the column is left
     * alone - a shared flag would relabel every button on the page at once.
     */
    const loadingBatchId = ref(null);

    /*
     * Held over "Start quoting", which nests everything waiting into one batch - the slowest write in
     * the app, and the one that moves work off this page. A full-page overlay rather than a label on
     * the menu item, the way the board holds the same press: the menu closes on the click, so there
     * is nothing left on screen to say the page is busy.
     */
    const pageLoading = ref(false);

    /*
     * How well each batch nested, keyed by batch id, and the pending card's own figure.
     *
     * Both arrive after the page has drawn, because both are expensive in their own way: the batches
     * mean walking the nest saved against every one of them, and the pending card has no saved nest at
     * all, so its figure comes from running the nesting algorithm - the slowest read in the app. The
     * cards are worth looking at before the percentages land, so they are not held back for them.
     */
    const batchEfficiency = ref(null);
    const pendingUsage = ref(null);
    //What batching saved over nesting each project alone, keyed by cardKey(). Absent until it arrives
    const batchingSavings = ref({});
    //A failed request has to read as failed, not as an endless "calculating..."
    const efficiencyFailed = ref(false);

    //Computed
    /*
     * The open batch, which the server always sends and always sends first - see
     * NestingIndexController. The one card on this page that is not a batch row.
     */
    const openBatch = computed(() => props.batches.find(batch => batch.id === null) ?? null);

    /*
     * Whether the open batch can be closed and quoted from here. The server's gate, and the two
     * things it cannot know: the card has to exist and have something on it.
     */
    const canStartQuoting = computed(() => openBatch.value !== null
        && !isEmptyOpenBatch(openBatch.value)
        && props.prerequisiteStartQuoting);

    /*
     * And why not, when it cannot. A greyed item saying nothing is a dead end somebody hovers twice
     * and then goes to the board to find out about - the gate turns on whose work is waiting, which
     * is a fact this page is otherwise careful to print on every card.
     */
    const startQuotingTitle = computed(() => {
        if (openBatch.value === null || isEmptyOpenBatch(openBatch.value)) {
            return 'Nothing is waiting on the open batch yet';
        }

        if (!props.prerequisiteStartQuoting) {
            return 'None of the projects waiting are yours - their project manager starts quoting them';
        }

        return 'Nest everything waiting into one batch and move it to Quoting';
    });

    //BOM modal
    const showBomModal = ref(false);
    const bomTitle = ref(null);
    const bomData = ref(null);
    const bomLoadFailed = ref(false);
    //Which card the open modal belongs to, so a late answer cannot be drawn into another card's table
    const bomCardKey = ref(null);
    //And the card itself, so the modal can ask for the same batch again after removing a file from it
    const bomBatch = ref(null);

    //Order list modal, which follows the same pattern as the BOM one above
    const showOrderListModal = ref(false);
    const orderListTitle = ref(null);
    const orderListData = ref(null);
    const orderListLoadFailed = ref(false);
    const orderListCardKey = ref(null);
    //And the card itself, so the list can be asked for again after marking a merchant ordered
    const orderListBatch = ref(null);

    /*
     * Mill certificates modal. Two ways in and one modal: "Delivered", where it carries the press
     * that sets the mark, and "+ Certificates" on a batch already delivered, where it is the files
     * alone. The card is handed over whole, the modal reading the gate off it - see openCertificates.
     */
    const showCertificatesModal = ref(false);
    const certificatesBatch = ref(null);

    //New project modal, which is the board's - see addProject()
    const showNewProjectModal = ref(false);
    const newProjectBomData = ref(null);
    const projectAfterUpload = ref(null);
    const refreshNewProject = ref(false);
    /*
     * The project that same modal is editing, or null when it is being used to add one. It is the
     * same switch between the two the board had (it is gone), so both entry points open the same
     * form on the same project - see editProjectMode().
     */
    const editProject = ref(null);

    //Methods
    /*
     * The pending card has no batch row behind it, so it has no id to key on or to print. Keyed on
     * the stage instead, which is unique: there is at most one pending batch - everything waiting is
     * nested into a single batch when quoting starts.
     */
    function cardKey(batch) {
        return batch.id ?? batch.stage;
    }

    /*
     * Whether this card has nothing on it to read.
     *
     * Only ever the open batch, which is drawn whether or not anything is waiting on it. All three of
     * its buttons answer for material - the list, the stock to buy, the nest - so with none waiting
     * there is nothing behind any of them, and they are greyed rather than left to open an empty
     * table. A closed batch is deliberately not tested: every one of them was nested out of projects.
     */
    function isEmptyOpenBatch(batch) {
        return batch.id === null && batch.projects.length === 0;
    }

    /*
     * Whether this card has something outstanding on it, which is what puts a footer under it.
     *
     * Behind its own deadline, and on a step where being behind is somebody's to fix. Those are two
     * different questions, and the second is the one that decides whether a footer is worth drawing.
     *
     * Three steps are late with nothing to be done about it. DELIVERED and CUT have their steel in,
     * so there is no lateness left to act on at all. ORDERED is the one that matters: the material
     * has been bought and the only thing between the batch and its date is a merchant's lorry.
     * Telling somebody to chase it is not an instruction, it is a feeling - there is no press on this
     * page that moves it, and a footer that cannot be cleared by doing what it says is the kind a
     * reader learns to scroll past, taking the ones that can be cleared with it.
     *
     * The pill does not go red on those cards either (it draws grey, see RequiredByPill's actionable
     * prop). Red and amber are reserved for what a press on this page clears; that a bought batch is
     * going to miss its date is still in the pill's tooltip, it is just not a job on this page.
     *
     * One working day behind is enough. The deadline is the last day the step could be finished and
     * still leave time for everything after it, so a card that is past it has already lost time it
     * cannot get back by working normally - which is the point at which somebody should be told.
     */
    function actionRequired(batch) {
        return batch.daysBehindCriticalPath >= 1
            && ! ['ORDERED', 'DELIVERED', 'CUT'].includes(batch.stage);
    }

    /*
     * Whether this card's "Material order" button is the one the footer is asking for.
     *
     * "Action required: Complete quoting" is an instruction at one end of the card and an
     * unremarkable button at the other, and the gap between them is the reader's to close: the
     * prices come in through the Material order list, which is where each merchant on the batch is
     * marked quoted and then ordered. The button glows so the sentence has somewhere to point.
     *
     * Two steps, because both of them are finished in that modal and nowhere else on this page.
     * QUOTING is the prices coming in, "Mark as quoted" a block at a time; QUOTED is "Place the
     * order", which is the "Mark as ordered" on the same blocks once they are priced. That second
     * one used to be left out on the grounds that an order is placed from the card menu - true only
     * of "All ordered", which buys the whole batch in one press and is the shortcut rather than the
     * step. Per-merchant ordering lives in the modal, so that is where the footer points.
     *
     * Not on the other two late steps. Every late card has a footer and every card has these
     * buttons, so a glow on all of them would be a page of pulsing borders saying nothing. NESTING
     * wants the open batch locked, which its own footer now offers a button for. ORDERING is
     * deliberately left alone: some of its material is still unbought, which is work in this modal,
     * but its footer already names the outstanding merchants and a batch that far along is being
     * read rather than searched.
     */
    function orderListOutstanding(batch) {
        return actionRequired(batch) && ['QUOTING', 'QUOTED'].includes(batch.stage);
    }

    /*
     * Whether this card is the open batch with time still in hand, which is what puts the green
     * footer under it.
     *
     * The other thing a card can have outstanding is nothing at all, and on this one card that is
     * worth saying out loud. The open batch is the only batch an upload can join, it gets better the
     * longer it is left - a bigger nest and a bulk price - and the page offers "Start quoting" on it
     * from the moment the first material lands. Somebody who presses that on a card holding one job
     * has not done anything wrong, which is the problem: nothing on the card told them that waiting
     * was free, or until when. The dialog behind the button says so (startQuotingDialog), and saying
     * it only once the button has been pressed is saying it to the people who already decided.
     *
     * Three things, and all three are about this card rather than about batches in general:
     *
     *  - The open batch. Every other card on the page has been nested and cannot take material, so
     *    there is nothing for them to fill up with and no advice to give about waiting.
     *  - Something on it. An empty card already says "Nothing waiting yet" on its face, and advice to
     *    wait for more of nothing is a footer under a card nobody has used.
     *  - Not already behind. That one is the ordering deadline's business and is decided inside the
     *    footer, off the date - see WaitingToQuoteFooter.
     *
     * And not while ActionRequiredFooter is drawn, which is the condition that is here rather than in
     * the component. The two footers measure different days: this one counts calendar days to the day
     * the warning emails fire, that one counts working days past the critical path the business's own
     * lead times set. A business with long lead times can be past the second while still short of the
     * first (FabricationDeadlineQuoting::DAYS_BEFORE_FABRICATION says as much), and a card telling
     * somebody to start quoting today and to sit tight for another three days is a card that has
     * stopped being read. Late wins: it is the one of the two that costs something.
     */
    function waitingToQuote(batch) {
        return batch.id === null
            && !isEmptyOpenBatch(batch)
            && !actionRequired(batch);
    }

    /**
     * Which of the two labels the list is split by belongs above this card, if either.
     *
     * The split is the thing about this page a material list depends on, and nothing on it said so: the
     * pending card is the only batch an upload can still join. Everything waiting is nested into one
     * batch when quoting starts, and from that moment the batch takes no more material - which is why
     * "+ Materials" belongs to the page and not to any card (see addProject()). Two cards that look
     * alike are not where somebody would expect to find that out.
     *
     * The "open batch" label is always drawn, the card below it being always drawn. The closed one is
     * drawn only when a closed batch follows it: the switch can hide every one of them, and that
     * heading over nothing would be labelling the end of the page as something it is not.
     */
    function dividerAbove(index) {
        //The pending card, which the server always sends first - the one batch still taking material
        if (props.batches[index].id === null) {
            return 'OPEN';
        }

        //And the first card below it, pending card or no pending card
        return index === 0 || props.batches[index - 1].id === null ? 'CLOSED' : null;
    }

    /**
     * The card's efficiency, and whether it is still coming.
     *
     * Null for a batch the efficiency request answered nothing for: those are batches with no nest
     * saved against them (see NestingEfficiencyController), which have no figure to wait for - the
     * button loses its second line rather than claiming forever to be calculating one.
     */
    function efficiencyOf(batch) {
        return batch.stage === 'NESTING'
            ? pendingUsage.value?.METERAGE?.efficiency
            : batchEfficiency.value?.[batch.id];
    }

    function efficiencyLoading(batch) {
        if (efficiencyFailed.value) {
            return false;
        }

        if (batch.stage === 'NESTING') {
            //Nothing waiting, so no figure was asked for and none is coming - see onMounted()
            return !isEmptyOpenBatch(batch) && pendingUsage.value === null;
        }

        return batchEfficiency.value === null;
    }

    /**
     * The Nest button's second line.
     *
     * Three states, the way EfficiencyPill draws them on the board: a figure, a figure still coming,
     * and nothing to say - the last for a batch with no nest saved against it, which has no percentage
     * on the way and must not sit there claiming to be calculating one.
     */
    function efficiencyLabel(batch) {
        const efficiency = efficiencyOf(batch);

        if (efficiency > 0) {
            return efficiency + '% usage';
        }

        if (efficiencyFailed.value) {
            return 'usage unavailable';
        }

        return efficiencyLoading(batch) ? 'calculating...' : null;
    }

    /*
     * The BOM button's second line: the steel behind that table, counted as parts.
     *
     * Not the number of rows in it. Each row is a line of demand with a quantity on it, so a dozen
     * rows can be a hundred cuts off the saw - which is the number that says how big the job is.
     */
    function cutLabel(batch) {
        return batch.cutCount.toLocaleString() + (batch.cutCount === 1 ? ' cut' : ' cuts');
    }

    /*
     * The Material order button's second line: how many blocks that list comes in.
     *
     * Supplier categories - steel merchant, fasteners, profile cutting - not the product categories
     * inside them, because each block is a different merchant to send a list to, and that is the work
     * the number is describing.
     */
    function categoryLabel(batch) {
        return batch.categoryCount + (batch.categoryCount === 1 ? ' supplier' : ' suppliers');
    }

    /**
     * The project the card is headed by: the same rule on every card, open or closed.
     *
     * Exactly one project on the batch - its name is the heading, with its pencil if it is yours.
     * Two or more - no name at all, the heading is the "N projects" hover list (see
     * otherProjects()). None - the open batch's own title, see cardTitle().
     */
    function headedProjects(batch) {
        return batch.projects.length === 1 ? batch.projects : [];
    }

    /*
     * What the heading actually prints: one job, however many are headed. Two long names and a pencil
     * each filled the whole card, and a batch can carry five or a dozen of yours. The rest are counted
     * in the "other projects" line under it, with their names and pencils on hover.
     */
    function headingProjects(batch) {
        return headedProjects(batch).slice(0, 1);
    }

    /*
     * The rest of the batch - what the "other projects" label counts and lists. Everything the heading
     * does not already name, which on the pending card is all of it.
     */
    function otherProjects(batch) {
        return batch.projects.length > 1 ? batch.projects : [];
    }

    function projectNames(projects) {
        return projects.map(project => project.name).join(', ');
    }

    function cardTitle(batch) {
        if (batch.projects.length > 1) {
            return projectNames(batch.projects);
        }

        if (batch.id === null) {
            return 'Open batch';
        }

        /*
         * A batch with no job on it at all falls back to its number. Nothing in the app makes one -
         * every batch is nested out of projects - but a card has to say something, and a blank heading
         * on a card carrying BOM and Material order buttons would read as a broken page.
         */
        return projectNames(batch.projects) || ('Batch #' + batch.id);
    }

    /*
     * Whose job the heading is naming, printed only when it is not yours - the board says the owner the
     * same way, because one manager's steel ending up on another's cutting list starts with not knowing
     * whose job you are looking at.
     */
    function headingManager(batch) {
        const headed = headingProjects(batch);

        if (headed.length !== 1 || headed[0].mine) {
            return null;
        }

        return headed[0].manager
            ? shared.capitalizeWords(headed[0].manager)
            : 'Another project manager';
    }

    function otherProjectsLabel(batch) {
        return batch.projects.length + ' projects';
    }

    /*
     * The modals are a whole batch's material and a whole batch's stock to buy, across every job on it,
     * so they are headed by the batch rather than by the one job the card is headed by - see showBom().
     */
    function modalTitle(batch) {
        //Nothing to number until "Start quoting" writes the batch row
        return batch.id ? ('Batch #' + batch.id) : 'Open batch';
    }

    /*
     * Where the Nest button goes.
     *
     * The same destinations the rest of the app uses, so this page is a way into the nesting screens
     * rather than another copy of them:
     *
     *  - NESTING has no batch to ask for yet, so suggested-nesting re-nests everything waiting.
     *  - A live batch opens its own saved nest, closing back to this page.
     *
     * Both the printable sheet, which is the "1" on the end of each: every card on this page is a
     * batch read end to end - its material list, its order list, its nest - and the modal the board
     * opens is a card-sized read of one batch in the middle of a board. The open batch's sheet is
     * stamped DO NOT CUT, its nest being a suggestion until quoting saves one; see
     * SuggestedNestingController.
     *
     * Always "current", there being no finished batch on this page to close back to /past-batches -
     * those are read from /past-batches itself. See NestingIndexController.
     */
    function nestingHref(batch) {
        if (batch.stage === 'NESTING') {
            return route('suggested.nesting', [1]);
        }

        return route('batch.nesting', [batch.id, 'current', 1]);
    }

    //The one press a closed card offers in its footer: certificates while the steel is on order,
    //"Move to done" once it has arrived. Null on every other card.
    function footerAction(batch) {
        if (batch.id === null) {
            return null;
        }
        if (batch.stage === 'ORDERED' && batch.canAttachCertificates) {
            return 'certificates';
        }
        if (batch.stage === 'DELIVERED' && batch.prerequisiteMarkDone !== null) {
            return 'done';
        }
        return null;
    }

    const footerBtn = 'inline-flex items-center gap-1.5 px-2.5 h-8 text-xs font-semibold transition-all duration-150 bg-white border-2 border-[#0e3b4a] text-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8] hover:bg-[#e4efec] hover:shadow-[1px_1px_0_#5aa6b8] hover:translate-x-[2px] hover:translate-y-[2px]';
    //The batch's recommended next step: filled, so it is not read as one more outlined box
    const footerBtnPrimary = 'inline-flex items-center gap-1.5 px-3 h-8 text-xs font-bold transition-all duration-150 bg-[#0e3b4a] border-2 border-[#0e3b4a] text-white shadow-[3px_3px_0_#e8541e] hover:shadow-[1px_1px_0_#e8541e] hover:translate-x-[2px] hover:translate-y-[2px] focus:outline-none focus-visible:ring-2 focus-visible:ring-orange-400 focus-visible:ring-offset-1';
    const footerBtnOff = 'inline-flex items-center gap-1.5 px-2.5 h-8 text-xs font-semibold bg-white border-2 border-gray-300 text-gray-400 cursor-not-allowed';

    /**
     * Unpick a batch and send its projects back to the open one - the board's "Re-nest", pressed
     * from here.
     *
     * The same DELETE to the same place, because it is the same thing, and the most destructive
     * press either screen offers: the batch, its quotes, its draft orders and the offcuts and bars
     * it cut all go, and none of it comes back. It asks first in the words the board asks in - see
     * reNestDialog.
     */
    function confirmReNest(batch) {
        askToConfirm(reNestDialog(
            batch.id,
            batch.projects,
            () => reNest(batch),
        ));
    }

    function reNest(batch) {
        //A queued second click posts again against a batch that is already gone
        if (formBreakBatch.processing) {
            return;
        }

        pageLoading.value = true;

        formBreakBatch.delete(route('batches.destroy', batch.id), {
            preserveScroll: true,
            /*
             * The projects are back on the open batch and the card that held them has gone, so both
             * figures were fetched for a page that no longer exists - see downloadEfficiencies().
             */
            onSuccess: () => {
                downloadEfficiencies();
            },
            /*
             * onFinish, not onSuccess/onError. The prerequisite gate aborts 403 and a second click
             * 404s, and Inertia calls onError for neither - so the overlay would stay up with
             * nothing left to dismiss it.
             */
            onFinish: () => {
                pageLoading.value = false;
            },
        });
    }

    /**
     * "Move to done" - the job is over, and the batch belongs in Past Batches.
     *
     * The board's own button, pressed from here: the same post to the same route, which is all that
     * was left of it once the board was deleted. It is the one press on this page that takes a card
     * off it, and without it nothing did - a batch stayed live however finished it was, this list
     * grew by a card a job, and Past Batches could gain nothing.
     *
     * The last mark left in this menu, the three "All" ones having gone to the order list, where they
     * are asked a merchant at a time. This one never belonged with them: it is not a claim about how
     * the steel was bought, so there is no merchant to say it of.
     *
     * It asks first, and for a stronger reason than those did: nothing in the application re-opens a
     * closed batch. The dialog says where the work goes rather than warning somebody off it - this is
     * the ordinary end of a job, not a destructive press.
     */
    function confirmMarkDone(batch) {
        askToConfirm({
            title: "Move this batch to done?",
            message: `Batch ${batch.id} (${projectNames(batch.projects)}) will come off this page and`
                + ` be read from Past Batches, where its nesting is still printable.`,
            note: "Nothing re-opens a closed batch.",
            confirmLabel: "Move to done",
            onConfirmed: () => markBatch(batch, 'mark.as.past.batch', formMarkDone),
        });
    }

    /**
     * The steps this batch can be moved to from its pill: the card menu's two moves, offered only
     * while the server's gate for each is open. Same confirmations, same posts.
     */
    function stageMoves(batch) {
        const moves = [];

        if (batch.prerequisiteUndoStartQuoting) {
            moves.push({
                label: 'Back to Nesting (re-nest)',
                icon: 'fa-circle-arrow-up',
                title: 'Unpick this batch and send its projects back to nesting',
                run: () => confirmReNest(batch),
            });
        }

        if (batch.prerequisiteMarkQuoted) {
            moves.push({
                label: 'Mark as quoted',
                icon: 'fa-file-invoice-dollar',
                title: 'Every price for this batch is in',
                run: () => markBatch(batch, 'batch.all.quoted', formMarkQuoted),
            });
        }

        if (batch.prerequisiteMarkOrdered) {
            moves.push({
                label: 'Mark as ordered',
                icon: 'fa-cart-shopping',
                title: 'All the material on this batch has been bought',
                run: () => askToConfirm({
                    title: "Mark this batch as ordered?",
                    message: `Batch ${batch.id} (${projectNames(batch.projects)}) will read as bought.`,
                    note: "A batch marked ordered can no longer be re-nested.",
                    confirmLabel: "Mark as ordered",
                    onConfirmed: () => markBatch(batch, 'batch.all.ordered', formMarkOrdered),
                }),
            });
        }

        if (batch.prerequisiteMarkDelivered) {
            moves.push({
                label: 'Mark as delivered',
                icon: 'fa-truck',
                title: 'All the material on this batch has arrived',
                run: () => askToConfirm({
                    title: "Mark this batch as delivered?",
                    message: `Batch ${batch.id} (${projectNames(batch.projects)}) will read as in the rack.`,
                    confirmLabel: "Mark as delivered",
                    onConfirmed: () => markBatch(batch, 'batch.all.delivered', formMarkDelivered),
                }),
            });
        }

        if (batch.prerequisiteMarkDone) {
            moves.push({
                label: 'Move to done',
                icon: 'fa-circle-check',
                title: 'Close this batch and read it from Past Batches',
                run: () => confirmMarkDone(batch),
            });
        }

        return moves;
    }

    function markDoneTitle(batch) {
        return batch.prerequisiteMarkDone
            ? 'Close this batch and read it from Past Batches'
            : 'This batch still has material out for delivery, or it carries no project of yours';
    }

    /**
     * The merchant's paperwork for a batch whose steel has turned up - see BatchCertificatesModal.
     *
     * It used to carry the "Delivered" press as well, the person attaching the PDF being the person
     * standing at the rack. That mark is made on the order list now, a merchant at a time, so this
     * is the files and nothing else.
     */
    function openCertificates(batch) {
        certificatesBatch.value = batch;
        showCertificatesModal.value = true;
    }

    /**
     * The batch, the route and the form holding it. One press uses this now, and it stays a function
     * of three arguments because a queued second click is the thing it exists to drop: the gate would
     * refuse it - the batch is closed by then - and that is a 403 the page cannot explain.
     */
    function markBatch(batch, routeName, form) {
        if (form.processing) {
            return;
        }

        form.post(route(routeName, batch.id), {preserveScroll: true});
    }

    /**
     * Close the open batch and go and buy it - the board's "Start quoting", pressed from here.
     *
     * The same post to the same place, because it is the same thing: everything waiting is nested
     * into one batch under your name, which settles the material grouping, the suppliers and the
     * delivery dates for every job on it, a colleague's included. It asks first for that reason, in
     * the words the board asks in - see startQuotingDialog.
     *
     * It belongs on this card and nowhere else on the page: the open batch is what it sweeps up, and
     * from the moment it runs that batch takes no more material.
     */
    function confirmStartQuoting() {
        const dialog = startQuotingDialog(
            openBatch.value?.projects ?? [],
            () => startQuoting(),
            /*
             * The day this batch has to stop waiting and be quoted, which is what decides whether
             * the dialog's advice to wait for a bigger batch is still worth taking - see
             * startQuotingDialog. Not the required-by date the card's pill prints: that one is when
             * the steel has to be at the workshop, which is days later and a different argument.
             */
            openBatch.value?.orderingTriggerDate ?? null,
        );

        /*
         * The question is only worth a click when it has something to say: a colleague's project is
         * about to be fixed to suppliers and dates, or waiting is still the cheaper choice (the
         * dialog's note). With neither, it asked "Start quoting?" of somebody who had just pressed
         * "Start quoting", and Re-nest is the way back until the batch is ordered.
         */
        const hasWarning = (openBatch.value?.projects ?? []).some(project => !project.mine)
            || dialog.note !== null;

        if (!hasWarning) {
            startQuoting();

            return;
        }

        askToConfirm(dialog);
    }

    function startQuoting() {
        //A queued second click posts again against pieces the first one has already batched
        if (formQuoteStore.processing) {
            return;
        }

        pageLoading.value = true;

        formQuoteStore.transform(data => ({ ...data, plan: props.planToken })).post(route('quotes.store'), {
            preserveScroll: true,
            /*
             * The page redraws either way, so a rolled back "start quoting" would otherwise look
             * exactly like a successful one: the overlay clears, nothing moves off the open batch,
             * no reason given. Worded by the server - it is the one that knows whether the nesting
             * failed or a colleague simply got there first.
             */
            onError: errors => {
                console.error('Error starting quoting:', errors);

                //Set when the refusal is a cut no stock length can hold: the rows that can be taken off the list
                let tooLongRows = [];
                try {
                    tooLongRows = errors.too_long_rows ? JSON.parse(errors.too_long_rows) : [];
                } catch (e) {
                    tooLongRows = [];
                }
                const tooLongRowIds = tooLongRows.map(row => row.id);

                if (tooLongRowIds.length > 0) {
                    askToConfirm({
                        title: "Could not start quoting",
                        message: errors.batch,
                        items: tooLongRows.map(row => row.label + ", " + row.lengths.map(length => shared.mm(length)).join(" / ") + (row.project ? " - " + row.project : "")),
                        confirmLabel: tooLongRowIds.length === 1 ? "Remove that row" : "Remove those " + tooLongRowIds.length + " rows",
                        cancelLabel: "Leave them",
                        tone: "danger",
                        onConfirmed: () => router.post(
                            route('raw.material.quote.bulk.destroy'),
                            {selectedRawMaterialQuoteIds: tooLongRowIds},
                            {preserveScroll: true},
                        ),
                    });

                    return;
                }

                askToConfirm({
                    title: "Could not start quoting",
                    message: errors.batch ?? "Something went wrong and the nesting was not saved, so nothing has changed. Please try again.",
                    confirmLabel: "OK",
                    tone: "danger",
                    acknowledgeOnly: true,
                    onConfirmed: () => {},
                });
            },
            /*
             * The new batch is on the page but none of the percentages are: one card has appeared
             * and the open batch has emptied, and both figures were fetched for a page that no
             * longer exists. Asked again off the props Inertia has already applied by now.
             */
            onSuccess: () => {
                downloadEfficiencies();
            },
            /*
             * onFinish, not onSuccess/onError - the prerequisite gate aborts 403 and Inertia calls
             * neither for that, which would leave the overlay up with nothing to dismiss it.
             */
            onFinish: () => {
                pageLoading.value = false;
            },
        });
    }

    /**
     * The batch's material list, across every project on it.
     *
     * The modal opens straight away on its own spinner rather than behind a full-page overlay - the
     * list of cards stays readable underneath, and the card you picked is still visible while its
     * data arrives. Same shape as the board's quotes modal, for the same reason.
     */
    function showBom(batch) {
        bomCardKey.value = cardKey(batch);
        bomBatch.value = batch;
        bomTitle.value = modalTitle(batch);
        bomData.value = null;
        bomLoadFailed.value = false;
        showBomModal.value = true;

        downloadBom(batch);
    }

    /**
     * Fetch the open modal's batch again, after it has changed something.
     *
     * Removing an uploaded file takes its materials off the batch, so the table it is listed above is
     * now wrong - and the card behind the modal is too, since its second line counts the cuts. The
     * delete itself is an Inertia request, so the page props have already come back with the new
     * count by the time this runs; this is only the modal's own fetch, which Inertia knows nothing
     * about.
     */
    function refreshBom() {
        if (bomBatch.value === null) {
            return;
        }

        bomData.value = null;
        bomLoadFailed.value = false;

        downloadBom(bomBatch.value);
    }

    async function downloadBom(batch) {
        const key = cardKey(batch);

        try {
            //No id on the pending card: the route's batch is optional, and absent means "what is waiting"
            const response = await axios.get(route("download.batch.bom", batch.id ? [batch.id] : []));

            /*
             * Only accept an answer for the card still on screen. Opening one, closing it and opening
             * another leaves the first request in flight, and it would otherwise win the race and draw
             * the wrong batch's materials.
             */
            if (bomCardKey.value !== key) {
                return;
            }

            bomData.value = response.data.batchBom;
        } catch (error) {
            console.error('Error fetching batch BOM:', error);

            if (bomCardKey.value === key) {
                bomLoadFailed.value = true;
            }
        }
    }

    /**
     * What to buy for this batch, a block per supplier group.
     *
     * The same lists the quotes/orders modal writes into a supplier email, read off the nest the
     * batch was bought on. Opens on its own spinner like the BOM above - for the pending card the
     * answer means running the nesting algorithm, which is not a wait to put a blank modal in front
     * of.
     */
    function showOrderList(batch) {
        orderListCardKey.value = cardKey(batch);
        orderListBatch.value = batch;
        orderListTitle.value = modalTitle(batch);
        orderListData.value = null;
        orderListLoadFailed.value = false;
        showOrderListModal.value = true;

        downloadOrderList(batch);
    }

    async function downloadOrderList(batch) {
        const key = cardKey(batch);

        try {
            //No id on the pending card: absent means "what the Nesting column would need"
            const response = await axios.get(route("batch.order.list", batch.id ? [batch.id] : []));

            //Only accept an answer for the card still on screen - see downloadBom() above
            if (orderListCardKey.value !== key) {
                return;
            }

            orderListData.value = response.data.orderList;
        } catch (error) {
            console.error('Error fetching order list:', error);

            if (orderListCardKey.value === key) {
                orderListLoadFailed.value = true;
            }
        }
    }

    /**
     * The same list again, after the modal marked one of its merchants ordered.
     *
     * The list is an axios payload rather than a page prop, so the Inertia visit behind that press
     * redraws the cards and leaves the open modal showing what it fetched. The card it belongs to is
     * the one still on screen - orderListBatch holds it for exactly this.
     */
    function refreshOrderList() {
        if (orderListBatch.value !== null) {
            downloadOrderList(orderListBatch.value);
        }
    }

    function closeOrderList() {
        showOrderListModal.value = false;
        orderListData.value = null;
        orderListTitle.value = null;
        orderListCardKey.value = null;
        orderListBatch.value = null;
        orderListLoadFailed.value = false;
    }

    /*
     * Two requests rather than one, each answering what it alone can: the saved nests of the batches,
     * and - from the endpoint the board's Nesting card already uses - the suggestion for the pending
     * card. Keeping them apart means the cheap half is not held up behind the nesting algorithm, and
     * the pending figure is read off the same place the board reads it.
     *
     * A failure leaves the button saying "calculating" rather than saying something wrong about a
     * nest. The console carries the reason, as it does for the board's own usage request.
     */
    /**
     * Both of those, from a clean slate - what the page asks for when it draws, and again when
     * "Start quoting" has rearranged what is on it.
     *
     * Nulled first, because null is what the buttons read as "calculating" and a stale figure
     * against a card that has just changed is worse than no figure: the open batch's percentage was
     * the suggestion for work that is now a batch of its own.
     */
    function downloadEfficiencies() {
        batchEfficiency.value = null;
        pendingUsage.value = null;
        efficiencyFailed.value = false;

        downloadEfficiency();

        /*
         * Only when there is something to nest - this one runs the nesting algorithm. The open batch
         * is on the page whether or not anything is waiting on it, and an empty one has no nest to
         * ask about.
         */
        if (openBatch.value !== null && !isEmptyOpenBatch(openBatch.value)) {
            downloadPendingUsage();
        }

        downloadBatchingSavings();
    }

    /**
     * What batching saved, a card at a time.
     *
     * One after another rather than together: each answer runs the nesting algorithm once per project
     * on the card, and the cards are worth reading before the figures under them land. Only cards
     * carrying two or more projects - one project has nothing to be batched against.
     */
    async function downloadBatchingSavings() {
        batchingSavings.value = {};

        for (const batch of props.batches) {
            if (batch.projects.length < 2 || isEmptyOpenBatch(batch)) {
                continue;
            }

            try {
                const response = await axios.get(route('batching.saving'), {
                    params: batch.id === null ? {} : { batch: batch.id },
                });

                if (response.data.saving) {
                    batchingSavings.value = { ...batchingSavings.value, [cardKey(batch)]: response.data.saving };
                }
            } catch (error) {
                console.error('Error fetching batching saving:', error);
            }
        }
    }

    /*
     * The line under "N projects": the yield gained by nesting them together, and what that steel is
     * worth at the Steel price on the profile page. Null - and so no line - while it is coming, and
     * where batching gained nothing.
     */
    function batchingLine(batch) {
        const saving = batchingSavings.value[cardKey(batch)];

        if (!saving || saving.steel_saved_mm <= 0) {
            return null;
        }

        const dollars = Math.round(saving.cost_saved).toLocaleString('en-US');
        const kg = saving.steel_saved_kg.toLocaleString('en-US');

        return {
            text: kg + ' kg less steel, save approx $' + dollars,
            title: 'Nested as ' + saving.projects + ' separate projects, this steel would yield '
                + saving.separate_yield + '%; together it yields ' + saving.batched_yield
                + '%. Valued at your Steel price on the profile page ($'
                + Math.round(saving.price_per_tonne).toLocaleString('en-US') + '/tonne). Stock already on the rack is left out of both, so the comparison is only about batching.',
        };
    }

    async function downloadEfficiency() {
        try {
            const response = await axios.get(route("nesting.efficiency"));

            batchEfficiency.value = response.data.efficiency ?? {};
        } catch (error) {
            console.error('Error fetching batch efficiency:', error);
            efficiencyFailed.value = true;
        }
    }

    async function downloadPendingUsage() {
        try {
            const response = await axios.get(route("download.usage.data"));

            pendingUsage.value = response.data.usageData ?? {};
        } catch (error) {
            console.error('Error fetching usage data:', error);
            efficiencyFailed.value = true;
        }
    }

    function closeBom() {
        showBomModal.value = false;
        bomData.value = null;
        bomTitle.value = null;
        bomCardKey.value = null;
        bomBatch.value = null;
        bomLoadFailed.value = false;
    }

    /**
     * A new project and the material list that starts it - the board's own modal, opened from here.
     *
     * It is the same component the board draws because it is the same job, clarifications and custom
     * products included: a second upload form would be a second place for a BOM to half-import. What
     * it creates always lands on the pending card at the top of this page, which is why the button
     * belongs to the page rather than to any one card - a batch that has been quoted cannot take new
     * material.
     *
     * The post goes to projects.store and comes back to this page, so the cards redraw with the new
     * project counted - there is nothing to reload by hand.
     */
    function addProject() {
        newProjectBomData.value = null;
        projectAfterUpload.value = null;
        //Adding, not editing - the modal is the same component in both states
        editProject.value = null;
        showNewProjectModal.value = true;
    }

    /**
     * Rename a job, or move the date its fabrication begins - the board's edit modal, opened here.
     *
     * The same component and the same PUT to projects.update, because it is the same job: a second
     * rename form is a second place for the name rules to be half-applied. The one thing this page
     * adds is where it is opened from, which is the point of the pencil - the fabrication date is what
     * decides when this batch's steel has to be at the workshop (see RequiredByPill) and when it has to stop
     * waiting and be quoted, and until now reading that date here meant going to the board to change it.
     *
     * The card's project is what the modal is handed, which is why those fields are on it - see
     * NestingIndexController::projectCards(). Saving lands back on this page, so the heading, the
     * hover list and the "Required by" date all redraw with the new values; there is nothing to reload.
     */
    /**
     * Reopen the clarify step of a job left at "Decide later".
     *
     * Through the same handshake an upload uses: the modal is handed the job's BOM and shows its
     * clarifications, and closes itself if there turn out to be none left.
     */
    function clarifyProject(project) {
        newProjectBomData.value = null;
        downloadNewProjectBom(project);
    }

    /** What the banner shows depends on the answers, so ask again once the modal is put away */
    function refreshAwaitingClarification() {
        router.reload({only: ["awaitingClarification", "batches", "prerequisiteStartQuoting"], preserveScroll: true, preserveState: true});
    }

    function editProjectMode(project) {
        newProjectBomData.value = null;
        projectAfterUpload.value = null;
        editProject.value = project;
        showNewProjectModal.value = true;
    }

    /**
     * The BOM of the project just created, which the modal asks for by emitting "redownload".
     *
     * That modal freezes itself on "Calculating..." until this answers, so it has to be signalled
     * either way - a failed fetch would otherwise leave it spinning with no way back. Same handshake
     * as the board's own downloadProjectBomData was.
     */
    async function downloadNewProjectBom(project) {
        //Adding materials to an existing job comes through here from its edit step, which has to give way to the clarifications
        editProject.value = null;

        /*
         * The cards behind the modal. A worker does the import now, so the request that carried the
         * file returned before the project existed and the props it brought back were the page as it
         * was - the new materials only showed after a hand refresh. Asked for alongside the BOM, and
         * only these props, so the modal and whatever is typed into it are left alone.
         */
        router.reload({only: ["batches", "prerequisiteStartQuoting"], preserveScroll: true, preserveState: true});

        try {
            const response = await axios.get(route("download.bom", project.id));

            if (response.data.downloadedBomData) {
                newProjectBomData.value = response.data.downloadedBomData;
            }
        } catch (error) {
            console.error('Error fetching data:', error);
        }

        projectAfterUpload.value = project;
        //Toggled rather than set: the modal watches it, and a second upload has to signal again
        refreshNewProject.value = !refreshNewProject.value;
        showNewProjectModal.value = true;
    }

    /*
     * Why the page is being shown, where it was the bell that sent somebody here.
     *
     * Both are flashes rather than query strings, because both are about this one arrival - see
     * HandleInertiaRequests. openOrderList is the batch the green action on a fabrication deadline
     * warning just created; warning is what it says instead when that press could not run.
     */
    const flashOpenOrderList = computed(() => usePage().props.flash?.openOrderList ?? null);
    const flashWarning = computed(() => usePage().props.flash?.warning ?? null);
    //Dismissed by hand, the flash itself living as long as the props do
    const warningDismissed = ref(false);

    //Lifecycle
    onMounted(() => {
        downloadEfficiencies();
    });

    /**
     * The order list of the batch the bell just made, opened on arrival.
     *
     * The green action on a fabrication deadline warning is the press and then this: somebody told
     * their steel has to go out today needs the materials to put in front of a merchant, not the
     * page the button was on. See NotificationBatchReadyToQuoteImplementation::markGreen.
     *
     * A watcher rather than onMounted, which is the thing that does not work here: the bell posts
     * with preserveState, so a press made from this page updates the props of the component already
     * on screen without ever mounting it again - and the press is made from this page most of the
     * time, the bell being in the layout above it. Immediate, so the other way in still works: the
     * bell pressed from /profile arrives here as a fresh mount with the flash already set.
     *
     * The card is looked up rather than built, because showOrderList() reads the batch for its title
     * and holds it for the refresh after a merchant is marked ordered - a stub with an id on it would
     * open a modal headed "Open batch". Nothing happens if it is not there, which is the switch
     * having hidden it: that cannot be the case for a batch you just created yourself, and silence
     * beats opening a modal over a card the reader cannot see.
     */
    watch(flashOpenOrderList, batchId => {
        if (batchId === null) {
            return;
        }

        const batch = props.batches.find(candidate => candidate.id === batchId);

        if (batch) {
            showOrderList(batch);
        }
    }, {immediate: true});

    /*
     * And a fresh refusal is a fresh notice, however the last one was got rid of. Same reason as
     * above: the page is not remounted between two presses, so without this the second warning is
     * hidden by the first one's dismissal.
     */
    watch(flashWarning, () => {
        warningDismissed.value = false;
    });

    /*
     * There is deliberately nothing here that presses "Close batch & start quoting" as the page arrives,
     * and the flash this page reads is only ever about opening a modal rather than about making a
     * write.
     *
     * A fabrication deadline email landed here carrying one for a while and had the page post on
     * arrival. It cannot work: this page is Inertia, its own arrival is a visit, and Inertia runs
     * ordinary visits one at a time and interrupts the one in flight when a new one starts. The POST
     * cancelled the visit that was still settling, so the steel was nested and the answer thrown
     * away - a card still showing an open batch that a refresh revealed had been quoted.
     *
     * The email signs the reader in and leaves them here now, a button away from the press. The one
     * caller that still makes it from outside this page is the bell's green action, which does it on
     * the server before redirecting - see NotificationBatchReadyToQuoteImplementation::markGreen.
     */
</script>

<template>
    <Head title="Current batches" />

    <AuthenticatedLayout>
        <!-- Held over "Start quoting" alone, which is the one press on this page that writes - see startQuoting() -->
        <PageLoadingOverlay v-if="pageLoading" />

        <section class="container max-w-4xl px-4 mx-auto py-6">
            <!-- What batching has saved this year, recorded as each batch was nested. Absent until there is something to say -->
            <p
                v-if="ytdSavings && ytdSavings.cost > 0"
                class="mb-4 text-sm font-semibold text-right text-emerald-800"
                title="Steel not bought because projects were nested together rather than one at a time, valued at the Steel price when each batch was nested"
            >
                <i class="mr-1 fa-solid fa-layer-group"></i>
                YTD savings approx ${{ Math.round(ytdSavings.cost).toLocaleString('en-US') }}
            </p>

            <!--
                What the bell's green action could not do, where it could not do it.

                That button presses "Close batch & start quoting" and lands here, so a press that was refused
                has to say so on the page it lands on - otherwise a colleague having got to the column
                first looks exactly like a successful one: the bell row goes, the page redraws, and
                nothing anybody can see explains why there is no new batch. The two refusals are both
                answered by reading this page rather than by pressing again, which is why this is a
                notice to dismiss and not an action. See markGreen().
            -->
            <div
                v-if="flashWarning && !warningDismissed"
                class="flex items-start gap-2 px-4 py-3 mb-4 text-sm border rounded-lg bg-amber-50 border-amber-200 text-amber-900"
            >
                <i class="fa-solid fa-triangle-exclamation text-[13px] mt-0.5 opacity-80"></i>
                <p class="flex-1">{{ flashWarning }}</p>
                <button
                    type="button"
                    title="Dismiss"
                    aria-label="Dismiss"
                    @click="warningDismissed = true"
                    class="transition-colors duration-150 text-amber-700 hover:text-amber-900"
                >
                    <i class="fa-solid fa-xmark text-xs"></i>
                </button>
            </div>

            <!--
                Jobs left at "Decide later". They are held out of batching until answered, and nothing
                else says so - this is the way back in to the clarify step.
            -->
            <div
                v-if="awaitingClarification.length > 0"
                role="status"
                class="mb-3 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900"
            >
                <p class="font-semibold">
                    {{ awaitingClarification.length === 1 ? '1 project needs' : awaitingClarification.length + ' projects need' }}
                    a material choice before it can be batched
                </p>
                <ul class="mt-1 space-y-1">
                    <li v-for="project in awaitingClarification" :key="project.id" class="flex items-center justify-between gap-3">
                        <span class="truncate">{{ project.name }}</span>
                        <button
                            type="button"
                            @click="clarifyProject(project)"
                            class="shrink-0 rounded border border-amber-400 bg-white px-3 py-1 text-xs font-medium text-amber-900 hover:bg-amber-100 focus:outline-none focus:ring-2 focus:ring-amber-400"
                        >
                            Clarify materials
                        </button>
                    </li>
                </ul>
            </div>

            <!-- Wraps rather than squeezes: the switch and the button do not fit a phone beside the title -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h1 class="font-display text-xl font-bold tracking-wide text-[#0e3b4a] uppercase">
                    Current batches
                </h1>

            </div>

            <!-- One card per batch, full width, stacked in the order the board's columns run -->
            <div class="flex flex-col gap-3 mt-4">
                <template v-for="(batch, index) in batches" :key="cardKey(batch)">
                    <!--
                        The two halves of the list, labelled - see dividerAbove(). The rule runs out to the
                        right of the words so the label reads as a line drawn across the page rather than as
                        another card.
                    -->
                    <!--
                        A short label, with what it means said once in plain sentence case beside it: the
                        whole sentence in tracked capitals was slow to read and as loud as the page title.
                        mr-1.5 matches the card's, so the rule and the button end where the cards end.
                    -->
                    <div v-if="dividerAbove(index) === 'OPEN'" class="flex items-center gap-2 mr-1.5">
                        <i class="fa-solid fa-lock-open text-[11px] text-[#e8541e]"></i>
                        <span class="text-xs font-bold tracking-widest text-[#0e3b4a] uppercase">
                            Open batch
                        </span>
                        <span class="hidden text-xs text-gray-600 sm:inline">New materials lists join this batch</span>
                        <span class="flex-1 h-0.5 bg-[#0e3b4a]/15"></span>

                        <!--
                            The upload button lives on the open batch's own label row, not in the page
                            header: whatever it creates joins this batch, and a batch that has been quoted
                            cannot take new material (see addProject()). The row is there whether the batch
                            is empty or full, so the button never moves. It pulses only while the batch is
                            empty - the "fill this bucket" cue.
                        -->
                        <button
                            type="button"
                            @click="addProject()"
                            class="inline-flex items-center gap-2 px-5 h-11 text-sm font-bold tracking-wide text-white uppercase transition duration-200 bg-[#0e3b4a] shadow-[4px_4px_0_#e8541e] hover:translate-x-[2px] hover:translate-y-[2px] hover:shadow-[2px_2px_0_#e8541e] focus:outline-none focus:ring-4 focus:ring-orange-500/50"
                            :class="{ 'upload-pulse': isEmptyOpenBatch(batch) }"
                        >
                            <i class="fa-solid fa-plus text-xs"></i>
                            Upload materials list
                        </button>
                    </div>

                    <div v-if="dividerAbove(index) === 'CLOSED'" class="flex items-center gap-2 pt-6 mr-1.5">
                        <i class="fa-solid fa-lock text-[11px] text-[#5aa6b8]"></i>
                        <span class="text-xs font-bold tracking-widest text-[#0e3b4a] uppercase">
                            In progress
                        </span>
                        <span class="hidden text-xs text-gray-600 sm:inline">Closed to new materials once sent for quoting</span>
                        <span class="flex-1 h-0.5 bg-[#0e3b4a]/15"></span>
                    </div>

                    <!--
                        The card is the box, and what was the card is now its top row - so that a batch
                        which is behind can carry a footer saying what to do about it without that strip
                        sitting inside the padding of the row above it or squaring off the bottom corners.
                        See ActionRequiredFooter.

                        Deliberately NOT overflow-hidden, which is the obvious way to keep the footer's
                        background inside the card's rounded corners and the wrong one: the card menu
                        hangs out of this box, and an ancestor that clips its overflow clips the menu
                        with it however high the menu's z-index is. It came off the bottom of the page
                        on the cards near the top. The footer rounds its own two corners instead -
                        see the rounded-b-xl in ActionRequiredFooter.

                        Squared, hard-bordered, with an offset shadow like the landing page's pricing
                        cards: orange under the open batch (the one taking material), teal under the
                        rest. The shadow is a box-shadow so it does not clip the menu either.
                    -->
                    <div
                        class="mb-1.5 mr-1.5 border-2 border-[#0e3b4a]"
                        :class="isEmptyOpenBatch(batch)
                            ? 'border-dashed empty-slot'
                            : ['bg-white', batch.id === null ? 'shadow-[6px_6px_0_#e8541e]' : 'shadow-[6px_6px_0_#5aa6b8]']"
                    >
                        <div
                            class="flex items-center justify-between gap-4 px-4 py-3"
                        >
                            <!--
                                The whole left half of the card: the job names, and under them the two pills
                                that say where the batch is and when its steel is due. One column rather than
                                the wrapping row this was, which held the heading and the date side by side -
                                the date moved under the heading, and a flex row around a single child was
                                left doing nothing but passing min-w-0 down to it.
                            -->
                            <div class="min-w-0">
                                <!--
                                    The jobs on the batch, not its number - see headedProjects(). The
                                    full heading is on hover, because several of your own projects on
                                    one batch is a heading too long for the card.

                                    A job at a time rather than one run of text, so each of them can
                                    carry its own pencil. The commas are drawn between them, which is
                                    what cardTitle() reads as on a card carrying several of yours.
                                -->
                                <span
                                    v-if="batch.projects.length < 2 && !isEmptyOpenBatch(batch)"
                                    :title="cardTitle(batch)"
                                    class="flex flex-wrap items-center min-w-0 text-sm font-semibold gap-x-2 text-[#0e3b4a]"
                                >
                                    <template v-if="headingProjects(batch).length">
                                        <span
                                            v-for="project in headingProjects(batch)"
                                            :key="project.id"
                                            class="flex items-center max-w-full min-w-0"
                                        >
                                            <span class="truncate">{{ project.name }}</span>

                                            <!--
                                                Rename it, or move the fabrication date that decides
                                                when this batch buys - the board's own modal, opened on
                                                this project. Only on your own work: the server lets
                                                nobody but the project manager past
                                                (PrerequisiteConditions::editProject), so a pencil on a
                                                colleague's job could only ever answer 403. Drawn as
                                                nothing at all rather than greyed, because a card can
                                                name a dozen jobs and a row of dead pencils is noise.
                                            -->
                                            <button
                                                v-if="project.mine"
                                                type="button"
                                                :title="'Edit ' + project.name"
                                                :aria-label="'Edit ' + project.name"
                                                @click="editProjectMode(project)"
                                                class="ml-1.5 shrink-0 text-gray-400 transition-colors duration-150 hover:text-blue-700"
                                            >
                                                <i class="fa-solid fa-pencil text-[11px]"></i>
                                            </button>
                                        </span>
                                    </template>

                                    <!-- The open batch, and a batch with no job on it at all -->
                                    <span v-else class="truncate">{{ cardTitle(batch) }}</span>
                                </span>

                                <!-- Whose job that is, when it is not yours - see headingManager() -->
                                <span
                                    v-if="headingManager(batch)"
                                    class="block text-xs text-gray-500 truncate"
                                >
                                    {{ headingManager(batch) }}'s
                                </span>

                                <!--
                                    Or, on an open batch with nothing waiting on it, what it is for.
                                    The card is drawn empty (see NestingIndexController), and a
                                    heading with nothing under it reads as a card that failed to
                                    load rather than as a batch waiting to be filled.
                                -->
<div v-if="isEmptyOpenBatch(batch)" class="flex items-center gap-3">
                                    <i class="fa-solid fa-inbox text-2xl text-[#0e3b4a]/70 empty-bob"></i>
                                    <div>
                                        <div class="text-sm font-semibold text-[#0e3b4a]">
                                            Empty: upload a materials list to start this batch
                                        </div>
                                        <div class="text-xs text-gray-600">
                                            Jobs nested together share bars and offcuts, so each costs less in material.
                                        </div>
                                    </div>
                                </div>

                                <!--
                                    And the rest of the batch. A count rather than the names, because a
                                    batch is bought as one and can carry a dozen jobs - with the names
                                    on hover, so finding out which they are is not a page away.
                                -->
                                <span
                                    v-if="otherProjects(batch).length"
                                    class="relative block w-fit group"
                                >
                                    <!--
                                        A chevron rather than the dotted underline, which read as a
                                        spellcheck squiggle. Focusable, so the list is reachable by keyboard.
                                    -->
                                    <span tabindex="0" class="inline-flex items-center gap-1.5 text-sm font-semibold text-[#0e3b4a] cursor-pointer focus:outline-none focus-visible:ring-2 focus-visible:ring-orange-400">
                                        {{ otherProjectsLabel(batch) }}
                                        <i class="text-[9px] opacity-60 fa-solid fa-chevron-down"></i>
                                    </span>

                                    <!--
                                        Hoverable, not just readable: your own jobs in here carry the
                                        same pencil the heading does, and on the open batch card this
                                        list is the only place they are named at all. Padded rather
                                        than margined off the label, so the pointer crosses into it
                                        without passing over a gap that would close it.
                                    -->
                                    <span class="absolute left-0 z-20 hidden pt-1 top-full w-max max-w-xs group-hover:block group-focus-within:block">
                                        <span class="block p-2 bg-white border border-gray-200 shadow-lg rounded-lg">
                                            <span
                                                v-for="project in otherProjects(batch)"
                                                :key="project.id"
                                                class="flex items-center text-xs text-gray-700"
                                            >
                                                <span class="truncate">{{ project.name }}</span>
                                                <!-- Named like the heading above: yours says so, a colleague's says who -->
                                                <span class="ml-1 text-gray-400 shrink-0">
                                                    ·
                                                    {{ project.mine
                                                        ? 'you'
                                                        : (project.manager
                                                            ? shared.capitalizeWords(project.manager)
                                                            : 'another project manager') }}
                                                </span>

                                                <button
                                                    v-if="project.mine"
                                                    type="button"
                                                    :title="'Edit ' + project.name"
                                                    :aria-label="'Edit ' + project.name"
                                                    @click="editProjectMode(project)"
                                                    class="ml-1.5 shrink-0 text-gray-400 transition-colors duration-150 hover:text-blue-700"
                                                >
                                                    <i class="fa-solid fa-pencil text-[11px]"></i>
                                                </button>
                                            </span>
                                        </span>
                                    </span>
                                </span>

                                <!--
                                    What putting these projects together bought: the yield against nesting
                                    each on its own, and that steel at the profile's Steel price. Arrives
                                    after the page does, and is simply absent until it has.
                                -->
                                <p
                                    v-if="batchingLine(batch)"
                                    class="mt-1 text-xs text-emerald-800"
                                    :title="batchingLine(batch).title"
                                >
                                    <i class="mr-1 fa-solid fa-layer-group"></i>
                                    {{ batchingLine(batch).text }}
                                </p>

                                <!--
                                    Where this batch has got to, and whether it is going to make its
                                    date - the two facts about the batch itself, under the names of the
                                    jobs they are about.

                                    Beneath the heading rather than across the card from it, because
                                    they are read together: "Quoting" is only good or bad news next to
                                    the day the steel is wanted, and a column of cards is scanned down
                                    this left edge. The step comes first and the date second, which is
                                    the order the sentence goes in.

                                    Wraps on a narrow card, the two pills being a phone's width between
                                    them once the step is a long word.

                                    Drawn only when there is a pill to put in it. The open batch with
                                    nothing waiting on it has neither - no step behind it, and no job
                                    naming a fabrication date to want steel by - and an empty row would
                                    still spend its top margin, leaving a gap under the heading of the
                                    one card the page always draws.
                                -->
                                <div
                                    v-if="batch.id !== null || batch.materialsRequiredDate"
                                    class="flex flex-wrap items-center gap-2 mt-2"
                                >
                                    <!--
                                        The last step the batch has passed, not the column it is sitting
                                        in. Coloured as the board and the dashboard colour that step -
                                        see StagePill and NestingIndexController::milestoneOf().

                                        Not on the open batch: the rule above it already says what it
                                        is, and a batch that has not been quoted has no step behind it
                                        to report. Nothing holds its place now that the buttons no
                                        longer line up against it - the row simply starts at the date.
                                    -->
                                    <!--
                                        Where the batch can be moved to, as a shortcut to the same presses
                                        the three-dot menu carries: only the steps the server's gates
                                        say are open right now (never the greyed ones), so a pill with
                                        nowhere to go is a plain pill rather than a dead dropdown.
                                    -->
                                    <span
                                        v-if="batch.id !== null && batch.closesOn"
                                        class="text-xs text-gray-600"
                                        title="A delivered batch moves to Past Batches by itself on this date, unless you move it first"
                                    >Auto-closes {{ moment(batch.closesOn).format('D MMM YYYY') }}</span>
                                    <span
                                        v-else-if="batch.id !== null && batch.daysOnPage >= 21"
                                        class="text-xs font-medium text-amber-700"
                                        title="This batch has been on the page a while - move it on or close it if it is finished"
                                    >On the page {{ batch.daysOnPage }} days</span>
                                    <Dropdown v-if="batch.id !== null && stageMoves(batch).length" align="left" width="60">
                                        <template #trigger>
                                            <button type="button" title="Move this batch to another step" class="rounded-full cursor-pointer hover:opacity-80">
                                                <StagePill :stage="batch.stage" labelled menu />
                                            </button>
                                        </template>
                                        <template #content>
                                            <button
                                                v-for="move in stageMoves(batch)"
                                                :key="move.label"
                                                type="button"
                                                :title="move.title"
                                                @click="move.run()"
                                                class="flex items-center w-full gap-2 px-4 py-2 text-sm font-semibold text-left text-gray-700 transition-colors duration-150 hover:bg-gray-100"
                                            >
                                                <i class="text-xs fa-solid" :class="move.icon"></i>
                                                {{ move.label }}
                                            </button>
                                        </template>
                                    </Dropdown>
                                    <StagePill v-else-if="batch.id !== null" :stage="batch.stage" labelled />

                                    <!--
                                        The day this card's steel has to be at the workshop - one working
                                        day before the earliest fabrication date on it. Every card carries
                                        one, the open batch included.

                                        Its colour is the other half: whether this batch, where it has got
                                        to, is still going to make that date. The deadline it is held to
                                        depends on how much of the critical path it has left to spend - the
                                        server works that out off the business's lead times and sends it
                                        alongside. Green on track, amber a day behind, red two or more.
                                        See RequiredByPill.

                                        A batch whose steel is in does not carry one at all. Delivered and
                                        Cut both drew an on-time pill until now, on the reading that the
                                        date was still what the job worked to - which put a run of green
                                        down the bottom of the column saying nothing anybody had to act
                                        on. The date is history on those cards rather than a deadline, and
                                        the step pill beside it is already the whole of the news.
                                    -->
                                    <!--
                                        The open batch's own deadline, beside the steel's: the day it
                                        has to stop filling. Same date the green footer prints in
                                        prose, put where the other dates are.
                                    -->
                                    <span
                                        v-if="waitingToQuote(batch) && batch.orderingTriggerDate"
                                        class="inline-flex items-center gap-1.5 px-2.5 py-0.5 text-xs font-semibold rounded-full ring-1 shrink-0 bg-emerald-50 ring-emerald-200 text-emerald-800"
                                        title="The day this batch has to stop filling and be quoted"
                                    >
                                        <i class="fa-solid fa-hourglass-half text-[11px]"></i>
                                        Quote by {{ moment(batch.orderingTriggerDate).format('D MMM') }}
                                    </span>
                                    <RequiredByPill
                                        v-if="! ['DELIVERED', 'CUT'].includes(batch.stage)"
                                        :date="batch.materialsRequiredDate"
                                        :days-behind="batch.daysBehindCriticalPath"
                                        :actionable="batch.daysBehindCriticalPath < 1 || actionRequired(batch)"
                                        class="shrink-0"
                                    />
                                </div>
                            </div>

                            <!--
                                Wraps rather than squeezes, like the heading beside it: the three buttons
                                have fixed widths, which on a phone is more than fits on one line.
                                Right-aligned so what wraps stays against the card's edge.

                                Buttons only now. The stage pill used to sit at this end, in a slot of its
                                own width so that "Nesting" and "Delivered" being a dozen pixels apart did
                                not walk all three buttons sideways from card to card. It reads under the
                                job names instead, beside the date it is only meaningful next to, and the
                                slot that was holding its place went with it.

                                Everything on the right of the card is in here, the menu included - the card
                                is a justify-between of two halves, and a third child would leave this one
                                floating in the middle of the gap rather than against the edge.
                            -->
                            <div class="flex flex-wrap items-center justify-end gap-2 shrink-0">
                                <!--
                                    Everything on the batch, read-only and across all of its projects.
                                    CardButtonYellow is itself the button, so the click goes straight on it.
                                -->
                                <CardButtonYellow
                                    v-if="!isEmptyOpenBatch(batch)"
                                    label="BOM"
                                    :sublabel="cutLabel(batch)"
                                    :disabled="isEmptyOpenBatch(batch)"
                                    :title="isEmptyOpenBatch(batch)
                                        ? 'Nothing is waiting on the open batch yet'
                                        : 'The material list for every project on this batch'"
                                    class="w-28"
                                    @click="showBom(batch)"
                                />

                                <!--
                                    What to buy, the way the supplier emails word it - and how each
                                    order is going.

                                    It pulses while this batch is late at the quoting or at the
                                    ordering, the two steps the footer under the card asks for that
                                    this modal is where they get done - see orderListOutstanding().
                                -->
                                <CardButtonYellow
                                    v-if="!isEmptyOpenBatch(batch)"
                                    label="Material order"
                                    :sublabel="categoryLabel(batch)"
                                    :attention="orderListOutstanding(batch)"
                                    :disabled="isEmptyOpenBatch(batch)"
                                    :title="isEmptyOpenBatch(batch)
                                        ? 'Nothing is waiting on the open batch yet'
                                        : 'What this batch\'s nest needs from each merchant, with their certificates and deliveries'"
                                    class="w-32"
                                    @click="showOrderList(batch)"
                                />

                                <!--
                                    How well it nested goes under the Nest button rather than beside it: it is
                                    the result of pressing that button, not another label for the batch. It
                                    arrives after the page does, so it says "calculating" to begin with, and
                                    nothing at all for a batch nested before the nest was saved against it.
                                -->
                                <Link
                                    v-if="!isEmptyOpenBatch(batch)"
                                    :href="nestingHref(batch)"
                                    class="w-28"
                                    @click="loadingBatchId = cardKey(batch)"
                                >
                                    <CardButtonBlue
                                        :label="loadingBatchId === cardKey(batch) ? 'Calculating...' : 'Nest'"
                                        :sublabel="efficiencyLabel(batch)"
                                        :highlight="false"
                                    />
                                </Link>

                                <!--
                                    What this card can have done to it, past the three things its
                                    buttons read. Kept out of the row of buttons because those are reads
                                    - a list, an order list, a nest - and what is in here changes the
                                    batch.

                                    The space is held on every card and the dots are drawn only where
                                    there is something behind them (see hasMenu), so a closed batch does
                                    not open an empty box and the buttons still line up down the page.
                                -->
                                <div v-if="batch.id === null" class="flex justify-end w-8 shrink-0">
                                    <!-- Wide enough for "Close batch & start quoting" to stay on one line -->
                                    <Dropdown v-if="batch.id === null && !isEmptyOpenBatch(batch)" align="right" width="60">
                                        <template #trigger>
                                            <button
                                                type="button"
                                                title="More actions for this batch"
                                                aria-label="More actions for this batch"
                                                class="inline-flex items-center justify-center w-8 h-8 text-gray-400 transition-colors duration-150 rounded-lg hover:bg-gray-100 hover:text-gray-700"
                                            >
                                                <i class="fa-solid fa-ellipsis-vertical"></i>
                                            </button>
                                        </template>

                                        <template #content>
                                            <!-- The open batch: what can be put on it, and the press that closes it -->
                                            <template v-if="true">
                                                <!--
                                                    The board's own "Start quoting", pressed from the
                                                    card it acts on - see confirmStartQuoting(). Greyed
                                                    rather than dropped when it cannot run, so the menu
                                                    says why instead of being empty.
                                                -->
                                                <button
                                                    type="button"
                                                    :disabled="!canStartQuoting"
                                                    :title="startQuotingTitle"
                                                    @click="confirmStartQuoting()"
                                                    class="flex items-center w-full gap-2 px-4 py-2 text-sm text-left transition-colors duration-150"
                                                    :class="canStartQuoting
                                                        ? 'font-semibold text-green-800 hover:bg-green-50'
                                                        : 'text-gray-400 cursor-not-allowed'"
                                                >
                                                    <i class="fa-solid fa-circle-arrow-down text-xs"></i>
                                                    Close batch & start quoting
                                                </button>
                                            </template>

                                        </template>
                                    </Dropdown>
                                </div>
                            </div>
                        </div>

                        <!--
                            And, on a card that is behind, what to go and do about it.

                            Only when the batch has actually slipped - see actionRequired(). A footer
                            under every card would be a list of instructions to carry on as normal,
                            and the two or three that need doing today would be lost in it.

                            The step is what says which action it is: a batch that is late and still
                            being priced is late at the quoting, whatever is due after that. See
                            ActionRequiredFooter.
                        -->
                        <ActionRequiredFooter
                            v-if="actionRequired(batch)"
                            :stage="batch.stage"
                            :days-behind="batch.daysBehindCriticalPath"
                            :deadline="batch.criticalPathDeadline"
                        >
                            <!--
                                "Action required: start quoting this batch" with the press that
                                starts it, at the other end of the same strip. The only step whose
                                instruction is carried out by one press on this page: the footer
                                named the job and then left it in the three-dot menu, which is the
                                one part of the card nobody opens unless they already know what is
                                in it. Same confirmStartQuoting(), same gate, same reason when it
                                is greyed - see the menu item it repeats.
                            -->
                            <template v-if="['QUOTING', 'QUOTED', 'ORDERING'].includes(batch.stage)" #action>
                                <button
                                    type="button"
                                    @click="showOrderList(batch)"
                                    class="inline-flex items-center gap-1.5 px-2.5 h-8 text-xs font-semibold transition-all duration-150 bg-white border-2 border-[#0e3b4a] text-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8] hover:bg-[#e4efec] hover:shadow-[1px_1px_0_#5aa6b8] hover:translate-x-[2px] hover:translate-y-[2px]"
                                >
                                    Open material order
                                    <i class="fa-solid fa-arrow-right text-[10px]"></i>
                                </button>
                            </template>
                            <template v-else-if="footerAction(batch)" #action>
                                <template v-if="footerAction(batch) === 'certificates'">
                                    <button type="button" title="Attach the mill certificates that came in with this batch" @click="openCertificates(batch)" :class="footerBtn">
                                        <i class="fa-solid fa-plus text-[11px]"></i>
                                        Add certificates
                                    </button>
                                </template>
                                <template v-else-if="footerAction(batch) === 'done'">
                                    <button type="button" :disabled="!batch.prerequisiteMarkDone" :title="markDoneTitle(batch)" @click="confirmMarkDone(batch)" :class="batch.prerequisiteMarkDone ? footerBtn : footerBtnOff">
                                        <i class="fa-solid fa-circle-check text-[11px]"></i>
                                        Move to done
                                    </button>
                                </template>
                            </template>
                            <template v-else-if="batch.id === null" #action>
                                <button
                                    type="button"
                                    :disabled="!canStartQuoting"
                                    :title="startQuotingTitle"
                                    @click="confirmStartQuoting()"
                                    class="inline-flex items-center gap-1.5 px-2.5 h-8 text-xs font-semibold transition-all duration-150 bg-white border-2"
                                    :class="canStartQuoting
                                        ? 'border-green-800 text-green-800 shadow-[3px_3px_0_#4ade80] hover:bg-green-50 hover:shadow-[1px_1px_0_#4ade80] hover:translate-x-[2px] hover:translate-y-[2px]'
                                        : 'border-gray-300 text-gray-400 cursor-not-allowed'"
                                >
                                    <i class="fa-solid fa-circle-arrow-down text-[11px]"></i>
                                    Close batch & start quoting
                                </button>
                            </template>
                        </ActionRequiredFooter>

                        <!--
                            Or, on the open batch, that there is nothing to do about it yet and why
                            leaving it to fill is the cheaper choice - see waitingToQuote() for the
                            card it belongs to, and WaitingToQuoteFooter for the deadline that decides
                            whether the advice is still true. The two footers are exclusive: the green
                            one is suppressed on a card the amber one has already claimed.
                        -->
                        <!--
                            And on every other closed batch that is not behind, what it is waiting
                            for. A late one has the strip above instead, so the two never stack.
                        -->
                        <NextStepFooter
                            v-if="batch.id !== null && !actionRequired(batch)"
                            :stage="batch.stage"
                        >
                            <template v-if="footerAction(batch) === 'certificates'">
                                <button type="button" title="Attach the mill certificates that came in with this batch" @click="openCertificates(batch)" :class="footerBtn">
                                    <i class="fa-solid fa-plus text-[11px]"></i>
                                    Add certificates
                                </button>
                            </template>
                            <template v-else-if="footerAction(batch) === 'done'">
                                <button type="button" :disabled="!batch.prerequisiteMarkDone" :title="markDoneTitle(batch)" @click="confirmMarkDone(batch)" :class="batch.prerequisiteMarkDone ? footerBtnPrimary : footerBtnOff">
                                    <i class="fa-solid fa-circle-check text-[11px]"></i>
                                    Move to done
                                </button>
                            </template>
                        </NextStepFooter>

                        <WaitingToQuoteFooter
                            v-if="waitingToQuote(batch)"
                            :deadline="batch.orderingTriggerDate"
                            :business-days="batch.businessDaysToOrderingTrigger"
                        />
                    </div>
                </template>

            </div>

        </section>
    </AuthenticatedLayout>

    <!-- What "Start quoting" is about to take, and whose - see confirmStartQuoting() -->
    <ConfirmModal
        v-if="confirmDialog"
        :title="confirmDialog.title"
        :message="confirmDialog.message"
        :note="confirmDialog.note"
        :items="confirmDialog.items ?? []"
        :confirmLabel="confirmDialog.confirmLabel"
        :cancelLabel="confirmDialog.cancelLabel ?? 'Cancel'"
        :tone="confirmDialog.tone"
        :acknowledgeOnly="confirmDialog.acknowledgeOnly ?? false"
        @confirm="confirmDialogAccepted()"
        @cancel="confirmDialogCancelled()"
    />

    <BatchBomModal
        v-if="showBomModal"
        :title="bomTitle"
        :bom="bomData"
        :loadFailed="bomLoadFailed"
        @closeModal="closeBom()"
        @refresh="refreshBom()"
    />

    <OrderListModal
        v-if="showOrderListModal"
        :title="orderListTitle"
        :orderList="orderListData"
        :loadFailed="orderListLoadFailed"
        @closeModal="closeOrderList()"
        @refresh="refreshOrderList()"
    />

    <BatchCertificatesModal
        :show="showCertificatesModal"
        :batch="certificatesBatch"
        @closeModal="showCertificatesModal = false; certificatesBatch = null;"
    />

    <!--
        v-show, not v-if: this modal carries the upload through clarifications and custom products,
        and unmounting it between those steps would throw away the attempt. The board keeps it
        mounted for the same reason, and tells it when it is reopened through "show".
    -->
    <NewProjectModal
        v-show="showNewProjectModal"
        :show="showNewProjectModal"
        width="550"
        :editProject="editProject"
        :bomData="newProjectBomData"
        :refreshNewProject="refreshNewProject"
        :projectAfterUpload="projectAfterUpload"
        :colleagues="colleagues"
        @closeModal="showNewProjectModal = false; newProjectBomData = null; refreshAwaitingClarification();"
        @closeModalOnSuccess="showNewProjectModal = false; refreshAwaitingClarification();"
        @redownload="project => downloadNewProjectBom(project)"
    />
</template>

<style scoped>
.empty-slot {
    background-color: #fbfdfb;
    background-image: repeating-linear-gradient(135deg, rgba(14, 59, 74, 0.025) 0 10px, transparent 10px 20px);
}
.upload-pulse { animation: upload-ring 2.2s ease-out infinite; }
.empty-bob { animation: empty-bob 1.6s ease-in-out infinite; }
@keyframes upload-ring {
    0% { box-shadow: 4px 4px 0 #e8541e, 0 0 0 0 rgba(232, 84, 30, 0.55); }
    70% { box-shadow: 4px 4px 0 #e8541e, 0 0 0 12px rgba(232, 84, 30, 0); }
    100% { box-shadow: 4px 4px 0 #e8541e, 0 0 0 0 rgba(232, 84, 30, 0); }
}
@keyframes empty-bob { 0%, 100% { transform: translateY(0); } 50% { transform: translateY(-4px); } }
@media (prefers-reduced-motion: reduce) {
    .upload-pulse, .empty-bob { animation: none; }
}
</style>
