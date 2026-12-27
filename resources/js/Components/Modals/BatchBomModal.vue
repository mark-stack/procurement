<script setup>
    /**
     * The bill of materials for a whole batch - every project on it, in one table.
     *
     * The table is read-only on purpose, and so this is not a second BomEditModal: that modal is
     * where a material list is uploaded, clarified, customised and deleted a row at a time, and every
     * one of those is a per-project job that only the project's owner may do. This answers a
     * different question - what steel is on this batch - which is why it has a Project column.
     *
     * The one thing it does change is the uploads behind that steel, and for the reason the row-level
     * editing stays where it is: taking a wrong revision off the open batch means recognising one
     * spreadsheet's rows by eye in a table carrying several projects', which is not a thing anybody
     * should be asked to do. Removing the file is one decision about one upload, and the server
     * refuses it the moment that steel is on a batch or has been quoted - see
     * MaterialListFile::isDeletable.
     */
    //General Imports
    import {computed, ref} from "vue";
    import {router, usePage} from "@inertiajs/vue3";

    //Component Imports
    import Modal from "@/Layouts/Modal.vue";
    import ConfirmModal from "@/Components/Modals/ConfirmModal.vue";

    //Shared methods
    import shared from "@/Shared/shared.js";
    import useConfirm from "@/Shared/useConfirm.js";

    //Props
    const props = defineProps({
        //What the card is called, for the heading: "Batch 12", or "Open batch" for the pending one
        title: String,
        /**
         * The payload is fetched when the modal opens. Null while it is in flight, so the table can
         * say it is loading rather than showing the same empty state as a batch with no materials.
         */
        bom: Object,
        //Say so when that fetch failed, which is not the same as an empty batch either
        loadFailed: Boolean,
    });

    //Variables
    //Asks the page to fetch the batch again - the table, the file list and the card's cut count
    const emit = defineEmits(['closeModal', 'refresh']);
    //Which file's delete is in flight, so only that row's button says so
    const deletingId = ref(null);

    //Shared methods
    const {confirmDialog, askToConfirm, confirmDialogAccepted, confirmDialogCancelled} = useConfirm();

    //Derived state
    const rows = computed(() => props.bom?.rows ?? []);
    const loading = computed(() => !props.bom && !props.loadFailed);
    const files = computed(() => props.bom?.files ?? []);
    //null until the person toggles it: up to 3 files show, a long list starts folded away
    const filesToggled = ref(null);
    const filesOpen = computed(() => filesToggled.value ?? files.value.length <= 3);
    /*
     * Sorting and filtering are done here, on the rows already fetched: the whole batch arrives in
     * one payload, so a round trip per keystroke would only be slower.
     */
    const search = ref('');
    const projectFilter = ref('');
    const managerFilter = ref('');
    const sourceFilter = ref('');
    //null sortKey is the server's order, which is how the batch was assembled
    const sortKey = ref(null);
    const sortDir = ref('asc');

    //Heading, and the value each column is sorted on. Quantity x Length sorts on the length alone.
    const columns = [
        {key: 'project', label: 'Project', value: row => row.project ?? ''},
        {key: 'description', label: 'Description', value: row => row.description ?? ''},
        {key: 'length', label: 'Quantity x Length', value: row => row.nesting_algo === 'BUNDLE' ? null : (parseFloat(row.length_required) || 0)},
        {key: 'manager', label: 'Project Manager', value: row => row.project_manager ?? ''},
        {key: 'source', label: 'Source', value: row => row.source ?? ''},
    ];

    //Each dropdown offers only what is on this batch
    function distinct(pick){
        return [...new Set(rows.value.map(pick).filter(Boolean))].sort((a, b) => a.localeCompare(b));
    }

    const projectOptions = computed(() => distinct(row => row.project));
    const managerOptions = computed(() => distinct(row => row.project_manager));
    const sourceOptions = computed(() => distinct(row => row.source));

    const filtersActive = computed(() =>
        search.value.trim() !== '' || projectFilter.value || managerFilter.value || sourceFilter.value
    );

    const visibleRows = computed(() => {
        const needle = search.value.trim().toLowerCase();

        let result = rows.value.filter(row =>
            (!projectFilter.value || row.project === projectFilter.value)
            && (!managerFilter.value || row.project_manager === managerFilter.value)
            && (!sourceFilter.value || row.source === sourceFilter.value)
            && (!needle || [row.project, row.client, row.description, row.product_label, row.project_manager, row.source]
                .some(text => (text ?? '').toLowerCase().includes(needle)))
        );

        const column = columns.find(candidate => candidate.key === sortKey.value);

        if(column){
            const direction = sortDir.value === 'asc' ? 1 : -1;

            result = [...result].sort((a, b) => {
                const left = column.value(a);
                const right = column.value(b);

                //Rows with no length to show (bundles) go last whichever way it is sorted
                if(left === null || right === null){
                    return left === right ? 0 : (left === null ? 1 : -1);
                }

                return (typeof left === 'number'
                    ? left - right
                    : String(left).localeCompare(String(right), undefined, {numeric: true, sensitivity: 'base'})
                ) * direction;
            });
        }

        return result;
    });

    //First press ascending, second descending, third back to the server's order
    function sortBy(key){
        if(sortKey.value !== key){
            sortKey.value = key;
            sortDir.value = 'asc';
        }else if(sortDir.value === 'asc'){
            sortDir.value = 'desc';
        }else{
            sortKey.value = null;
        }
    }

    function clearFilters(){
        search.value = '';
        projectFilter.value = '';
        managerFilter.value = '';
        sourceFilter.value = '';
    }

    //Rows no file accounts for: imported before uploads were kept, or from an example list
    const rowsWithoutFile = computed(() => props.bom?.rowsWithoutFile ?? 0);

    /*
     * The server's refusal, where it refused. It answers back() with an error rather than a 403
     * because the button is drawn from the same three rules - a mismatch between them is a thing the
     * person pressing it should be told about, not a thing the browser should swallow.
     */
    const deleteError = computed(() => usePage().props.errors?.materialListFile);

    //Methods
    /*
     * The three below are BomEditModal's, to the letter: the same row drawn two different ways on two
     * screens would read as two different material lists.
     */
    function displayLength(row){
        //Bundled items are counted, not measured, so they have no length to print
        return row.nesting_algo !== "BUNDLE"
            ? parseFloat(row.length_required).toLocaleString()
            : "";
    }

    function displayQuantity(row){
        const quantity = parseFloat(row.sub_qty);

        return Number.isInteger(quantity) ? quantity.toLocaleString() : quantity.toFixed(2);
    }

    //First 15 characters and "..." after, for the Source column
    function sourceLabel(source){
        if(!source){
            return '';
        }

        return source.length > 15 ? source.substring(0, 15) + '...' : source;
    }

    function unitDisplay(row){
        return (row.nesting_algo === "METERAGE" || row.nesting_algo === "AREA") ? "mm" : "";
    }

    /*
     * A row with no matched product is either awaiting a custom product or waiting on a clarification
     * its owner has to answer. Both are jobs for the per-project BOM, so this says what it knows.
     */
    function productLabel(row){
        return row.product_label ?? "no matching product yet";
    }

    /*
     * The file list's own three.
     */
    function readableSize(bytes){
        if(!bytes){
            return '';
        }

        return bytes < 1024 * 1024
            ? Math.max(1, Math.round(bytes / 1024)) + ' KB'
            : (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function rowLabel(file){
        return file.rowCount.toLocaleString() + (file.rowCount === 1 ? ' material' : ' materials');
    }

    //The day it was uploaded, not the hour: this is a list of revisions, not an audit log
    function uploadedLabel(file){
        const parts = [];

        if(file.uploadedBy){
            parts.push(shared.capitalizeWords(file.uploadedBy));
        }

        if(file.uploadedAt){
            parts.push(new Date(file.uploadedAt).toLocaleDateString(undefined, {
                day: 'numeric',
                month: 'short',
                year: 'numeric',
            }));
        }

        return parts.join(' · ');
    }

    //A new tab rather than a fetch: this is a streamed download off the private disk
    function downloadFile(file){
        window.open(route('material.list.file.download', file.id), '_blank');
    }

    /**
     * Take the upload, and everything that came out of it, off the job.
     *
     * Confirmed first and with the count in the question, because this is the one button on an
     * otherwise read-only screen and what it removes is not the file - it is that many lengths of
     * steel off the batch. The server refuses it again on its own terms; see the controller.
     */
    function removeFile(file){
        askToConfirm({
            title: 'Remove ' + file.filename + '?',
            message: 'This takes the file and the ' + rowLabel(file) + ' it imported off '
                + file.project + '. Nothing of it stays on the batch.',
            note: 'You can upload the file again afterwards.',
            confirmLabel: 'Remove file',
            tone: 'danger',
            onConfirmed: () => {
                deletingId.value = file.id;

                router.delete(route('material.list.file.destroy', file.id), {
                    preserveScroll: true,
                    //The table, the file list and the card's cut count all move together
                    onSuccess: () => emit('refresh'),
                    onFinish: () => deletingId.value = null,
                });
            },
        });
    }
</script>

<template>
    <Modal @closeModal="$emit('closeModal')">
        <div class="flex flex-col px-4 sm:px-6 w-[90vw] max-w-5xl max-h-[calc(100dvh-14rem)]">
            <h3 id="modal-title" class="text-2xl font-bold text-center text-[#0e3b4a]">
                Bill of Materials
            </h3>
            <p class="mt-1 text-sm font-semibold tracking-wide text-center text-[#0e3b4a]/60 uppercase">
                {{ title }}
                <template v-if="bom?.projectCount">
                    ·
                    {{ bom.projectCount }}
                    {{ bom.projectCount === 1 ? 'project' : 'projects' }}
                </template>
            </p>

            <p v-if="loading" class="py-16 text-center text-gray-500">
                <i class="fa-solid fa-circle-notch fa-spin"></i>
                Loading the material list...
            </p>

            <p v-else-if="loadFailed" class="py-16 text-center text-gray-600">
                We could not load this batch's material list. Close this and try again.
            </p>

            <!--
                Everything the fetch brought back, in one branch: the files and the table are two
                halves of the same answer, and each has its own empty state inside here.
            -->
            <template v-else>

            <!--
                The uploads behind the table below.
                Above it rather than under it, because this is the half somebody can act on, and a
                row of buttons found by scrolling past two hundred lengths of steel is a row of
                buttons nobody finds. Drawn whenever the fetch landed - a batch with files and no
                materials left is exactly the state a half-finished delete leaves behind, and it
                should be visible.
            -->
            <section v-if="files.length > 0" class="mt-5">
                <button
                    type="button"
                    @click="filesToggled = !filesOpen"
                    :aria-expanded="filesOpen"
                    class="flex items-center gap-2 text-xs font-bold tracking-widest text-[#0e3b4a] uppercase hover:text-[#e8541e]"
                >
                    <i class="fa-solid" :class="filesOpen ? 'fa-chevron-down' : 'fa-chevron-right'"></i>
                    Uploaded files ({{ files.length }})
                </button>

                <!--
                    Two to three across, because a batch gathers a file per job and this list sits above the
                    table it explains - a dozen uploads stacked one per row push the materials off
                    the screen. One column on a narrow window, where the name and the line under it
                    need the width.
                -->
                <ul v-show="filesOpen" class="grid gap-3 mt-3 mb-1 pr-1 pb-1 overflow-y-auto sm:grid-cols-2 lg:grid-cols-3 max-h-[30vh]">
                    <li
                        v-for="file in files"
                        :key="file.id"
                        class="p-2 bg-white border-2 border-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8]"
                    >
                        <div class="flex items-center gap-2">
                            <i class="flex-none text-[#5aa6b8] fa-regular fa-file-excel"></i>

                            <!--
                                The name, and under it which job it was uploaded against - a batch
                                carries several, and "beams.xlsx" means nothing without that.
                            -->
                            <div class="flex-1 min-w-0">
                                <button
                                    v-if="file.downloadable"
                                    type="button"
                                    @click="downloadFile(file)"
                                    class="block w-full text-sm text-left text-[#0e3b4a] underline decoration-[#5aa6b8] decoration-2 underline-offset-2 truncate hover:text-[#e8541e]"
                                    :title="'Download ' + file.filename"
                                >
                                    {{ file.filename }}
                                </button>
                                <!--
                                    A row can outlive its file: the disk refused it on upload, or was
                                    cleared out from under it. Still listed, because its materials are
                                    on the batch and removing them is still the thing to offer.
                                -->
                                <span
                                    v-else
                                    :title="file.filename + ' is no longer stored, so it cannot be opened'"
                                    class="block text-sm text-gray-700 truncate"
                                >
                                    {{ file.filename }}
                                </span>

                                <span class="block text-xs text-gray-500 truncate">
                                    {{ file.project }} · {{ rowLabel(file) }}
                                    <template v-if="uploadedLabel(file)">
                                        · {{ uploadedLabel(file) }}
                                    </template>
                                    <template v-if="readableSize(file.size_bytes)">
                                        · {{ readableSize(file.size_bytes) }}
                                    </template>
                                </span>
                            </div>

                            <button
                                v-if="file.deletable"
                                type="button"
                                @click="removeFile(file)"
                                :disabled="deletingId === file.id"
                                class="flex-none px-2 py-1 text-sm text-[#e8541e] hover:bg-[#e8541e]/10 disabled:cursor-not-allowed disabled:text-gray-400"
                                :title="'Remove ' + file.filename + ' and its materials'"
                                :aria-label="'Remove ' + file.filename"
                            >
                                <i
                                    class="fa-solid"
                                    :class="deletingId === file.id ? 'fa-circle-notch fa-spin' : 'fa-xmark'"
                                ></i>
                            </button>
                        </div>

                        <!--
                            And when it cannot go, why - in place of the button rather than beside a
                            disabled one, because "already on order" is the answer to the question
                            somebody is about to ask and a greyed-out button is not.
                        -->
                        <p v-if="!file.deletable" class="mt-1 text-xs italic text-gray-500">
                            {{ file.undeletableReason }}
                        </p>
                    </li>
                </ul>

                <!--
                    The table is the whole batch and this list is only what came off a spreadsheet, so
                    say when the two do not add up. Everything imported before uploads started being
                    kept is in here, and so are the example lists.
                -->
                <p v-if="filesOpen && rowsWithoutFile > 0" class="mt-2 text-xs text-gray-500">
                    {{ rowsWithoutFile.toLocaleString() }}
                    {{ rowsWithoutFile === 1 ? 'material was' : 'materials were' }}
                    imported before uploaded files were kept, so
                    {{ rowsWithoutFile === 1 ? 'it has' : 'they have' }}
                    no file here. Remove
                    {{ rowsWithoutFile === 1 ? 'it' : 'them' }}
                    from the project's own Bill of Materials.
                </p>

                <p v-if="deleteError" class="mt-2 text-xs font-medium text-red-600">
                    {{ deleteError }}
                </p>
            </section>

            <p v-if="rows.length === 0" class="py-16 text-center text-gray-600">
                There are no materials on this batch.
            </p>

            <div v-else class="flex flex-col flex-1 min-h-[160px] mt-5 overflow-hidden bg-white border-2 border-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8]">
                <div class="flex flex-wrap items-center gap-2 p-2 border-b-2 border-[#0e3b4a] bg-white">
                    <input
                        v-model="search"
                        type="search"
                        placeholder="Search materials..."
                        aria-label="Search materials"
                        class="flex-1 min-w-[10rem] px-2 py-1 text-sm border-2 border-[#0e3b4a]"
                    >
                    <select v-model="projectFilter" aria-label="Filter by project" class="px-2 py-1 text-sm bg-white border-2 border-[#0e3b4a] max-w-[11rem]">
                        <option value="">All projects</option>
                        <option v-for="option in projectOptions" :key="option" :value="option">{{ option }}</option>
                    </select>
                    <select v-model="managerFilter" aria-label="Filter by project manager" class="px-2 py-1 text-sm bg-white border-2 border-[#0e3b4a] max-w-[11rem]">
                        <option value="">All managers</option>
                        <option v-for="option in managerOptions" :key="option" :value="option">{{ shared.capitalizeWords(option) }}</option>
                    </select>
                    <select v-model="sourceFilter" aria-label="Filter by source file" class="px-2 py-1 text-sm bg-white border-2 border-[#0e3b4a] max-w-[11rem]">
                        <option value="">All sources</option>
                        <option v-for="option in sourceOptions" :key="option" :value="option">{{ option }}</option>
                    </select>
                    <button
                        v-if="filtersActive"
                        type="button"
                        @click="clearFilters"
                        class="px-2 py-1 text-sm text-[#e8541e] hover:bg-[#e8541e]/10"
                    >
                        Clear
                    </button>
                    <span v-if="filtersActive" class="text-xs text-gray-500">
                        {{ visibleRows.length.toLocaleString() }} of {{ rows.length.toLocaleString() }}
                    </span>
                </div>
                <div class="relative flex-1 min-h-0 overflow-auto">
                    <table class="min-w-full text-left">
                        <thead class="sticky top-0 bg-[#e4efec] border-b-2 border-[#0e3b4a]">
                            <!--
                                Project is the column this table exists for: a batch is several jobs
                                bought as one, so a row nobody can trace back to a project is
                                unreadable. Project Manager says whose job it is, which the project
                                name alone does not on a batch carrying four colleagues' work. It
                                replaced the assembly mark, a drawing reference that is unplaceable
                                here without first knowing the job; the per-project BOM still prints it.
                            -->
                            <tr>
                                <th
                                    v-for="column in columns"
                                    :key="column.key"
                                    scope="col"
                                    :aria-sort="sortKey === column.key ? (sortDir === 'asc' ? 'ascending' : 'descending') : 'none'"
                                    class="px-4 py-3 text-xs font-bold tracking-widest text-left text-[#0e3b4a] uppercase"
                                >
                                    <button type="button" @click="sortBy(column.key)" class="flex items-center gap-2 text-left uppercase tracking-widest hover:text-[#e8541e]">
                                        {{ column.label }}
                                        <i
                                            class="fa-solid"
                                            :class="sortKey !== column.key ? 'fa-sort opacity-30' : (sortDir === 'asc' ? 'fa-sort-up' : 'fa-sort-down')"
                                        ></i>
                                    </button>
                                </th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-[#0e3b4a]/15">
                            <tr v-for="row in visibleRows" :key="row.id">
                                <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                    <span :title="row.project" class="text-gray-800">
                                        {{ shared.cropText(row.project) }}
                                    </span>
                                    <span
                                        v-if="row.client"
                                        :title="row.client"
                                        class="block text-xs font-normal text-gray-400"
                                    >
                                        {{ shared.cropText(row.client) }}
                                    </span>
                                </td>
                                <td class="px-4 py-4 text-sm font-medium text-gray-700 whitespace-nowrap">
                                    <!-- Cropped for the column, so the whole description stays on hover -->
                                    <span :title="row.description" class="font-medium text-gray-800">
                                        {{ shared.cropText(row.description) }}
                                    </span>
                                    <span class="block text-gray-500">({{ productLabel(row) }})</span>
                                </td>
                                <td class="px-4 py-4 text-sm font-medium text-gray-800 whitespace-nowrap">
                                    {{ displayQuantity(row) }}x <span v-if="row.nesting_algo === 'AREA'">L: </span>{{ displayLength(row) }}<span class="text-xs">{{ unitDisplay(row) }}</span>
                                    <span v-if="row.nesting_algo === 'AREA'" class="block">
                                        W: {{ parseFloat(row.width_required).toLocaleString() }}<span class="text-xs">{{ unitDisplay(row) }}</span>
                                    </span>
                                </td>
                                <!--
                                    Capitalised the way the uploader's name is in the files list
                                    above, those being the same kind of fact about the same people -
                                    names are typed in at registration and arrive however they were
                                    typed. Empty where that account has since been deleted.
                                -->
                                <td class="px-4 py-4 text-sm font-medium text-gray-800 whitespace-nowrap">
                                    {{ row.project_manager ? shared.capitalizeWords(row.project_manager) : '' }}
                                </td>
                                <!-- The file the row came off, cropped for the column; whole name on hover -->
                                <td class="px-4 py-4 text-sm font-medium text-gray-800 whitespace-nowrap">
                                    <span :title="row.source ?? ''">{{ sourceLabel(row.source) }}</span>
                                </td>
                            </tr>
                            <tr v-if="visibleRows.length === 0">
                                <td colspan="5" class="px-4 py-10 text-sm text-center text-gray-500">
                                    No materials match these filters.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            </template>
        </div>

        <!-- Teleported out from under this modal - see ConfirmModal -->
        <ConfirmModal
            v-if="confirmDialog"
            :title="confirmDialog.title"
            :message="confirmDialog.message"
            :note="confirmDialog.note"
            :confirmLabel="confirmDialog.confirmLabel"
            :tone="confirmDialog.tone"
            @confirm="confirmDialogAccepted()"
            @cancel="confirmDialogCancelled()"
        />
    </Modal>
</template>
