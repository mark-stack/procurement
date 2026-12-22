/**
 * Asks the server what came of an upload until it can say.
 *
 * Importing a material list is done by a worker, not by the request that carried the file - reading
 * a spreadsheet nobody has a template for is two calls to a model and a full extraction, and no
 * web server waits that long. The upload route answers at once with the id of what it accepted, and
 * this follows it to the end.
 *
 * It never rejects: a page that is waiting on this has a spinner up, and the one thing that cannot be
 * allowed is a promise that never settles. A network blip is retried, and a server that has gone quiet
 * for longer than the ceiling is reported as a failure with a sentence rather than waited on forever.
 *
 * @param {number} uploadId what the upload route flashed
 * @param {{onProgress?: function({stage: string|null, detail: string|null}): void}} [options] onProgress hears each poll's stage
 * @returns {Promise<{succeeded: boolean, message: string|null, project: {id: number, name: string}|null}>}
 */
export default function waitForUploadImport(uploadId, {intervalMs = 1500, timeoutMs = 20 * 60 * 1000, onProgress = null} = {}) {
    const gaveUpAt = Date.now() + timeoutMs;

    return new Promise(resolve => {
        const ask = async () => {
            try {
                const {data} = await window.axios.get(route("uploads.show", uploadId));

                if (data.status === "finished") {
                    resolve({
                        succeeded: !!data.succeeded,
                        message: data.message ?? null,
                        project: data.project ?? null,
                    });

                    return;
                }

                onProgress?.({stage: data.stage ?? null, detail: data.detail ?? null});
            } catch (error) {
                //A 403 or 404 is an answer, and not one a retry will change. Anything else may be a blip
                const status = error?.response?.status;

                if (status === 403 || status === 404) {
                    resolve({succeeded: false, message: "We could not find that upload. Please try again.", project: null});

                    return;
                }
            }

            if (Date.now() > gaveUpAt) {
                resolve({
                    succeeded: false,
                    message: "This is taking longer than expected. Your file is still being read - reload the page in a few minutes to see it.",
                    project: null,
                });

                return;
            }

            setTimeout(ask, intervalMs);
        };

        ask();
    });
}
