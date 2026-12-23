<script>
    import {ref as sharedRef} from "vue";

    /**
     * Every modal currently on screen, oldest first, shared by all instances.
     *
     * Modals stack - a ConfirmModal opens on top of the modal that asked for it -
     * and each instance listens on the document, so without this they would all
     * act on the same escape key and one press would close the lot.
     */
    const openModals = sharedRef([]);

    //The page behind any open modal must not scroll
    function syncBodyScroll(){
        document.body.style.overflow = openModals.value.length > 0 ? 'hidden' : '';
    }
</script>

<script setup>
    //General Imports
    import {computed, nextTick, onBeforeUnmount, onMounted, ref, watch} from "vue";
    import {Link} from "@inertiajs/vue3";

    //Props
    const props = defineProps({
        fakeModal: Boolean,
        redirect: String,
        /**
         * Consumers that render this with v-show stay mounted while hidden, so the
         * escape key and the focus trap have to know when they are actually on
         * screen. Consumers using v-if can leave this alone.
         */
        open: {
            type: Boolean,
            default: true,
        },
        /**
         * Labelling. Pass ariaLabel for a modal whose heading changes between steps,
         * or labelledby pointing at the id of a visible heading.
         */
        ariaLabel: String,
        labelledby: {
            type: String,
            default: "modal-title",
        },
    });

    //Variables
    const emit = defineEmits(['closeModal']);
    const loadingButton = ref(false);
    const panel = ref(null);
    let previouslyFocused = null;
    //This instance's place in the shared stack
    const token = Symbol('modal');

    //Computed
    //An explicit label wins, otherwise point at the heading id
    const labelledBy = computed(() => (props.ariaLabel ? undefined : props.labelledby));

    //A "fake" modal closes by navigating, so there is nothing to dismiss
    const dismissible = computed(() => !props.fakeModal);

    //Only the modal on top of the stack takes the keyboard
    const isTopmost = computed(() => openModals.value[openModals.value.length - 1] === token);

    //Anything below another modal is out of reach, for the pointer and for readers
    const isBuried = computed(() => props.open && !isTopmost.value);

    //Methods
    function enterStack(){
        if(!openModals.value.includes(token)){
            openModals.value.push(token);
            syncBodyScroll();
        }
    }

    function leaveStack(){
        const at = openModals.value.indexOf(token);

        if(at !== -1){
            openModals.value.splice(at,1);
            syncBodyScroll();
        }
    }

    function requestClose(){
        if(dismissible.value){
            emit('closeModal');
        }
    }

    function onBackdropClick(event){
        //Only a click on the backdrop itself, not one bubbling out of the panel
        if(event.target === event.currentTarget){
            requestClose();
        }
    }

    function focusableChildren(){
        if(!panel.value){
            return [];
        }

        return Array.from(panel.value.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter(el => el.offsetParent !== null || el.getClientRects().length > 0);
    }

    function onKeydown(event){
        //Leave the key to whichever modal is on top
        if(!props.open || !isTopmost.value){
            return;
        }

        if(event.key === 'Escape'){
            requestClose();
            return;
        }

        //Keep tabbing inside the dialog
        if(event.key === 'Tab'){
            const focusable = focusableChildren();
            if(focusable.length === 0){
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];

            if(event.shiftKey && document.activeElement === first){
                event.preventDefault();
                last.focus();
            }
            else if(!event.shiftKey && document.activeElement === last){
                event.preventDefault();
                first.focus();
            }
        }
    }

    async function takeFocus(){
        previouslyFocused = document.activeElement;

        await nextTick();

        //A dialog can nominate its own landing spot, otherwise take the first control
        const focusable = focusableChildren();
        const nominated = focusable.find(el => el.hasAttribute('data-modal-autofocus'));

        (nominated ?? focusable[0] ?? panel.value)?.focus();
    }

    async function restoreFocus(){
        const target = previouslyFocused;
        previouslyFocused = null;

        //The modal underneath only drops its inert attribute on the next render,
        //and an inert container refuses focus, so the handover has to wait for it
        await nextTick();
        target?.focus?.();
    }

    /*
    Lifecycle
     */
    onMounted(() => {
        document.addEventListener('keydown', onKeydown);

        if(props.open){
            enterStack();
            takeFocus();
        }
    });

    onBeforeUnmount(() => {
        document.removeEventListener('keydown', onKeydown);
        leaveStack();
        restoreFocus();
    });

    watch(() => props.open, (isOpen) => {
        isOpen ? enterStack() : leaveStack();
        isOpen ? takeFocus() : restoreFocus();
    });
</script>

<template>

    <!-- Modal (https://codepen.io/npmhieu/pen/mdxaEbE?editors=1000) -->
    <div id="basicModal">
        <!--
            Above the nav's z-30, not below it. At z-10 the nav painted over the top of any modal
            tall enough to reach it, clipping the heading off a full-height one. ConfirmModal wraps
            itself higher still, so it keeps sitting on top of whatever opened it.
        -->
        <div
            class="relative z-40"
            role="dialog"
            :aria-label="ariaLabel"
            :aria-labelledby="labelledBy"
            aria-modal="true"
            :aria-hidden="isBuried || undefined"
            :inert="isBuried || undefined"
        >
            <div class="fixed inset-0 bg-[#0e3b4a]/60 transition-opacity"></div>

            <div class="fixed z-10 inset-0 overflow-y-auto">
                <div
                    class="flex items-end sm:items-center justify-center min-h-full p-4 text-center sm:p-0"
                    @click="onBackdropClick"
                >
                    <!-- sm:max-w-3xl sm:w-full  -->
                    <div
                        ref="panel"
                        tabindex="-1"
                        class="relative bg-white dark:bg-gray-900 border-2 border-[#0e3b4a] text-left overflow-hidden shadow-[8px_8px_0_#5aa6b8] transform transition-all sm:my-8 focus:outline-none"
                    >
                        <div class="bg-white dark:bg-gray-900 pt-5 pb-4 sm:pb-4">
                            <!-- content -->
                            <slot/>
                        </div>
                        <div class="bg-[#f3f8f3] dark:bg-gray-800 border-t-2 border-[#0e3b4a]/15 px-4 py-3 sm:px-6 sm:flex sm:flex-row-reverse">
                            <!-- Consumers needing their own buttons replace the footer wholesale -->
                            <slot name="footer">
                                <Link
                                    v-if="fakeModal"
                                    type="button"
                                    class="mt-3 w-full inline-flex justify-center items-center h-9 border-2 border-[#0e3b4a] px-4 bg-white text-sm font-semibold text-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8] transition-all duration-150 hover:bg-[#e4efec] hover:shadow-[1px_1px_0_#5aa6b8] hover:translate-x-[2px] hover:translate-y-[2px] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#e8541e] focus-visible:ring-offset-2 sm:mt-0 sm:ml-3 sm:w-auto"
                                    :href="redirect === 'current' ? route('dashboard') : route('past.batches.index')"
                                    @click="loadingButton = true"
                                >
                                    {{ loadingButton ? 'Closing...' : 'Back to projects'}}
                                </Link>

                                <button
                                    v-else
                                    type="button"
                                    class="mt-3 w-full inline-flex justify-center items-center h-9 border-2 border-[#0e3b4a] px-4 bg-white text-sm font-semibold text-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8] transition-all duration-150 hover:bg-[#e4efec] hover:shadow-[1px_1px_0_#5aa6b8] hover:translate-x-[2px] hover:translate-y-[2px] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#e8541e] focus-visible:ring-offset-2 sm:mt-0 sm:ml-3 sm:w-auto"
                                    @click="$emit('closeModal')"
                                >
                                    Close
                                </button>
                            </slot>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
