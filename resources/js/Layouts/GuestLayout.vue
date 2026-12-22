<script setup>
    //General imports
    import { Link } from '@inertiajs/vue3';

    //Component imports
    //...

    //Props
    const props = defineProps({
        wider: Boolean,
    });
</script>

<template>
    <div
        class="guest-paper flex min-h-screen flex-col items-center px-4 pt-6 pb-6 sm:justify-center sm:pt-0"
    >
        <div>
            <Link href="/" aria-label="Company" title="Company" class="inline-flex items-center">
                <svg class="w-7 h-7" viewBox="0 0 20 20" aria-hidden="true"><path d="M2 2V18H18" fill="none" stroke="#0e3b4a" stroke-width="2"/><path d="M2 17C8 17 13 12 18 3" fill="none" stroke="#e8541e" stroke-width="2"/></svg>
                <span class="ml-2 text-2xl font-display font-bold tracking-tight text-[#0e3b4a]">SteelNesting.com.au</span>
            </Link>
        </div>

        <div
            :class="wider ? 'sm:max-w-3xl' : 'sm:max-w-md'"
            class="guest-card mt-6 w-full overflow-hidden bg-white px-6 py-5 border-2 border-[#0e3b4a] shadow-[6px_6px_0_#e8541e]"
        >
            <slot />
        </div>
    </div>
</template>

<style scoped>
    /* Same squared paper as the landing page */
    .guest-paper{
        background-color:#f3f8f3;
        background-image:
            linear-gradient(rgba(90,166,184,.16) 1px,transparent 1px),
            linear-gradient(90deg,rgba(90,166,184,.16) 1px,transparent 1px),
            linear-gradient(rgba(90,166,184,.32) 1.5px,transparent 1.5px),
            linear-gradient(90deg,rgba(90,166,184,.32) 1.5px,transparent 1.5px);
        background-size:24px 24px,24px 24px,120px 120px,120px 120px;
        color:#0e3b4a;
    }

    /* Restyle the shared form controls, only inside this layout */
    .guest-card :deep(label){color:#0e3b4a;font-weight:600;}
    .guest-card :deep(input:not([type=checkbox])){
        border:2px solid #0e3b4a;border-radius:0;box-shadow:none;
    }
    .guest-card :deep(input:not([type=checkbox]):focus){
        border-color:#e8541e;--tw-ring-color:rgba(232,84,30,.35);
    }
    .guest-card :deep(input[type=checkbox]){
        border:2px solid #0e3b4a;border-radius:0;color:#e8541e;
    }
    .guest-card :deep(input[type=checkbox]:focus){--tw-ring-color:rgba(232,84,30,.35);}
    .guest-card :deep(button){
        background:#0e3b4a;border-radius:0;font-family:"IBM Plex Mono",ui-monospace,monospace;
        box-shadow:3px 3px 0 #e8541e;
    }
    .guest-card :deep(button:hover:not(:disabled)),
    .guest-card :deep(button:focus){background:#0e3b4a;box-shadow:none;--tw-ring-color:rgba(232,84,30,.5);}
    .guest-card :deep(a){color:#0e3b4a;border-radius:0;}
    .guest-card :deep(a:hover){color:#e8541e;}
</style>
