<script setup>
    //General Imports
    //...

    //Component Imports
    //...

    //Props
    const props = defineProps({
        stockLength: Number,
        qty: Number,
    });

    //Form
    //...

    //Shared data
    //...

    //Variables
    //...

    //Shared Methods
    import shared from "@/Shared/shared.js";

    //Methods
    //(none: the unit of a length is shared.mm's to write)

</script>

<template>
    <div class="text-sm">
        {{qty}} off {{ shared.mm(stockLength) }}
    </div>
</template>
