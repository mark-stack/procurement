<script setup>
    //Props
    const props = defineProps({
        label: String,
        fullWidth: Boolean,
        /*
         * Editing a project is the owner's call, so this button greys out on a colleague's
         * project the way CardButtonRed does for Done beside it - the two sit in the same row
         * and used to disagree about who the card belonged to.
         */
        disabled: Boolean,
        //Optional - lets a disabled button say why it is disabled
        title: String,
        /**
         * A second line under the label, in smaller type - what this button is about to show you,
         * rather than what it does. Optional: without one the button keeps its single-line height,
         * which is what every board card draws.
         */
        sublabel: String,
        /**
         * Pulse the border, for a button the card above it is telling somebody to press.
         *
         * The Nesting page turns it on for "Material order" while a batch is late at the quoting or
         * at the ordering - the footer says "Complete quoting" or "Place the order" and both of them
         * get done in the modal behind that button. Off by default, and worth keeping that way: two
         * glowing buttons on one card is a card with nothing marked out on it.
         *
         * Ignored on a disabled button. A greyed button that pulses is pointing at something that
         * cannot be pressed, which is the one thing worse than not pointing at all.
         */
        attention: Boolean,
    });

    //Methods
    function getClass(){
        let getClass = "inline-flex items-center justify-center border-2 px-2.5 text-xs font-semibold transition-colors duration-150 focus:outline-none focus-visible:ring-2 focus-visible:ring-offset-1";

        //Height: a second line needs the room, a single one keeps the row height the board sets
        getClass = getClass + (props.sublabel ? " py-1" : " h-8");

        //Width
        if(props.fullWidth){
            getClass = getClass + " w-full";
        }

        //Disabled
        if(props.disabled){
            getClass = getClass + " cursor-not-allowed border-gray-200 bg-gray-50 text-gray-400";
        }
        else{
            getClass = getClass + " border-[#0e3b4a] bg-white text-[#0e3b4a] shadow-[3px_3px_0_#5aa6b8] hover:bg-orange-50 hover:text-[#e8541e] hover:shadow-[1px_1px_0_#5aa6b8] hover:translate-x-[2px] hover:translate-y-[2px] focus-visible:ring-orange-400";

            /*
             * The glow, over the resting border above it rather than instead of it: the animation
             * drives border-colour, so the class it overrides has to stay for the frame before it
             * starts and for a reader whose browser is not running it. motion-reduce leaves them on
             * that resting colour, with the orange one named here so the button is still picked out
             * of the row - a reduced-motion reader loses the movement, not the mark.
             */
            if(props.attention){
                getClass = getClass + " animate-border-glow motion-reduce:animate-none motion-reduce:border-orange-400";
            }
        }

        return getClass;
    }
</script>

<template>
    <button
        type="button"
        :disabled="disabled"
        :title="title"
        :class="getClass()"
    >
        <span class="min-w-0">
            <span class="block truncate">{{label}}</span>
            <span v-if="sublabel" class="block truncate text-[10px] font-medium opacity-70">
                {{sublabel}}
            </span>
        </span>
        <!-- Says the tile opens something, which a bare outlined box does not -->
        <i v-if="sublabel && !disabled" class="ml-1.5 text-[9px] opacity-40 fa-solid fa-chevron-right"></i>
    </button>
</template>
