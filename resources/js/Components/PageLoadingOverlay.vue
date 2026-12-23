<script setup>
//General Imports
//...

//Component Imports
import ImportAnimation from "@/Components/ImportAnimation.vue";

//Props
// const props = defineProps({
//     xxx: Object,
// });

//Form
//...

//Shared data
//...

//Variables
//...

//Shared Methods
//...

//Methods
//...

</script>

<template>
    <!-- https://codepen.io/duncanmcclean/pen/GRoRRdR -->
    <div class="fixed top-0 left-0 right-0 bottom-0 w-full h-screen z-50 overflow-hidden bg-gray-700 opacity-75 flex flex-col items-center justify-center">
        <ImportAnimation class="mb-4" />
        <h2 class="text-center text-white text-xl font-semibold" role="status">Loading...</h2>
    </div>
</template>
