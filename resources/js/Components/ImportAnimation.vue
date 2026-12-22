<script setup>
    /**
     * Stock bars being filled with cut lengths, over and over - the job the app is doing for the
     * user, in miniature. Pure CSS; stands still for anyone who has asked for less motion.
     */
    const BARS = [
        [34, 22, 28, 16],
        [18, 30, 14, 26, 12],
        [26, 12, 32, 20],
    ];
    const COLOURS = ["bg-blue-500", "bg-blue-400", "bg-sky-500", "bg-indigo-400", "bg-blue-300"];
</script>

<template>
    <div class="import-anim w-48 space-y-2.5" aria-hidden="true">
        <div
            v-for="(bar, row) in BARS"
            :key="row"
            class="flex gap-[2px] h-4 p-[2px] rounded-sm bg-gray-100 dark:bg-gray-800 ring-1 ring-gray-200 dark:ring-gray-700"
        >
            <span
                v-for="(width, i) in bar"
                :key="i"
                class="import-anim-piece rounded-[1px]"
                :class="COLOURS[(row + i) % COLOURS.length]"
                :style="{ flexBasis: width + '%', animationDelay: (row * 0.45 + i * 0.3) + 's' }"
            ></span>
        </div>
    </div>
</template>

<style scoped>
    .import-anim-piece {
        transform-origin: left center;
        animation: import-anim-fill 3.6s cubic-bezier(.3,.7,.3,1) infinite both;
    }

    @keyframes import-anim-fill {
        0%   { transform: scaleX(0); opacity: 0; }
        12%  { transform: scaleX(1); opacity: 1; }
        78%  { transform: scaleX(1); opacity: 1; }
        92%  { transform: scaleX(1); opacity: 0; }
        100% { transform: scaleX(0); opacity: 0; }
    }

    @media (prefers-reduced-motion: reduce) {
        .import-anim-piece { animation: none; }
    }
</style>
