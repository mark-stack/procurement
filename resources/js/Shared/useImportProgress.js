import {ref} from "vue";

/**
 * What an upload's worker has told the page so far, for <ImportProgress>.
 *
 * Pass `onProgress` to waitForUploadImport and `progress` to the component. `seen` is every stage
 * heard of, because the learning step is only shown if it happened.
 */
export default function useImportProgress() {
    const progress = ref({stage: null, detail: null, seen: []});

    const reset = () => {
        progress.value = {stage: null, detail: null, seen: []};
    };

    const onProgress = ({stage, detail}) => {
        const seen = stage && !progress.value.seen.includes(stage)
            ? [...progress.value.seen, stage]
            : progress.value.seen;

        progress.value = {stage, detail, seen};
    };

    return {progress, reset, onProgress};
}
