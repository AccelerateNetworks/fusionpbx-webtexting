import { emitter, addPreview, QUERY_LIMIT } from './global';
import { normalizeSearchQuery } from './phoneSearch';

let fetching = false;
let currentFetchPromise: Promise<void> | null = null;
let latestSearchRequestId = 0;

type ThreadPreviewResponse = {
    remoteNumber: string,
    displayName: string,
    contactEditLink: string,
    threadUUID?: string,
    groupUUID?: string,
    groupMembers?: string[],
    link: string,
    ownNumber: string,
    timestamp: string,
    bodyPreview: string,
    newMessages: Number
}

// Grab the data we need to create the thread previews from the database
// INPUTS: extensionUUID = the user's extension we want to build previews for
//        queryString = the user's string that they want to search their threads for
// OUTPUT: None (buildPreviews calls addPreviews which constructs the previews map for global state)
export async function searchPreviews(queryString: string, extensionUUID: string) {
    const requestId = ++latestSearchRequestId;
    const normalizedQuery = normalizeSearchQuery(queryString);
    if (!normalizedQuery || !extensionUUID) {
        emitter.emit("previews-done-loading");
        return;
    }

    emitter.emit("previews-loading");
    let temp: ThreadPreviewResponse[] = [];
    try {
        const params = new URLSearchParams({
            query_string: normalizedQuery,
            extension_uuid: extensionUUID,
        });
        const response = await fetch('/app/webtexting/searchpreviews.php?' + params.toString());
        if (response.ok) {
            const parsed = await response.json();
            if (Array.isArray(parsed)) {
                temp = parsed;
            }
        }
    } catch (e) {
        console.log('[backfillPreviews.searchPreviews] Load preview error:', e);
    } finally {
        if (requestId === latestSearchRequestId) {
            buildPreviews(temp);
        }
    }
}


// Grab the data we need to create the thread previews from the database
// INPUTS: extensionUUID = string representation of the user's extension we want to build previews for
//        (optional) older_than = string representation of a timestamp that we want to check if previews are older than (used for loading older previews)
// OUTPUT: None (buildPreviews calls addPreviews which constructs the previews map for global state)
export async function loadPreviews(extensionUUID: string, older_than?: string, forceRefresh = false) {
    console.log("[backfillPreviews.loadPreviews] Loading more previews...", extensionUUID, older_than);
    if (fetching) {
        if (!forceRefresh) {
            return;
        }
        if (currentFetchPromise) {
            await currentFetchPromise;
        }
    }
    fetching = true;
    const run = (async () => {
        emitter.emit("previews-loading");
        let temp: ThreadPreviewResponse[] = [];
        let responseOk = false;
        try {
            const paramsObj: Record<string, string> = { extension_uuid: extensionUUID };
            if (older_than) {
                paramsObj.older_than = older_than;
            }
            const params = new URLSearchParams(paramsObj);
            const response = await fetch('/app/webtexting/loadpreviews.php?' + params.toString());
            if (response.ok) {
                const parsed = await response.json();
                if (Array.isArray(parsed)) {
                    temp = parsed;
                    responseOk = true;
                }
            }
        } catch (e) {
            console.log('[backfillPreviews.loadPreviews] Load preview error:', e);
        } finally {
            emitter.emit('backfill-preview-complete', temp);
            fetching = false;
            currentFetchPromise = null;
            if (responseOk && temp.length < QUERY_LIMIT) {
                emitter.emit("no-more-previews");
            }
            buildPreviews(temp);
        }
    })();
    currentFetchPromise = run;
    await run;
}

// Calls addPreview for each object in a supplied previews array
// INPUTS: previews = array of objects that contain the data needed to construct a valid ThreadPreview component
// OUTPUTS: None (the threadPreviews state object is constructed/updated in addPreview ) 
export const buildPreviews = function buildPreviews(previews: ThreadPreviewResponse[] | null | undefined): void {
    if (Array.isArray(previews) && previews.length > 0) {
        for (let x = 0; x < previews.length; x++) {
            const preview = previews[x];
            if (!preview) {
                continue;
            }
            if (preview.groupUUID) {
                addPreview(preview);
            }
            else if (preview.remoteNumber) {
                addPreview(preview);
            }
            else {
                console.log(("[backfillPreviews.buildPreviews] Contact has no identifier. Missing Group UUID and Phone Number"));
                console.log(preview);
            }
        }
    }
    console.log("[backfillPreviews.buildPreviews] emitting PDL");
    emitter.emit("previews-done-loading");
    return;
}