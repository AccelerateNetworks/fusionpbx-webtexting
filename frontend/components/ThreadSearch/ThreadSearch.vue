<script lang="ts">
import { emitter } from '../../lib/global';
import { normalizeSearchQuery } from '../../lib/phoneSearch';

const SEARCH_DEBOUNCE_MS = 250;

export default {
    name: "ThreadSearch",
    props: {
        searchingThreads: Boolean,
    },
    methods: {
        threadSearch(rawSearch: string) {
            if (this.debounceTimer) {
                clearTimeout(this.debounceTimer);
                this.debounceTimer = null;
            }
            const normalized = normalizeSearchQuery(rawSearch);
            if (normalized.length > 2) {
                // Enter loading state immediately so "No conversations found" does not flash during the 250ms debounce
                emitter.emit("previews-loading");
                this.debounceTimer = setTimeout(() => {
                    this.debounceTimer = null;
                    emitter.emit("thread-search-request", normalized);
                }, SEARCH_DEBOUNCE_MS);
            } else {
                emitter.emit("previews-done-loading");
            }
        },
        clearSearch() {
            this.searchString = '';
        },
    },
    data() {
        return {
            searchString: '',
            debounceTimer: null as ReturnType<typeof setTimeout> | null,
        };
    },
    watch: {
        searchString(newString: string) {
            const trimmed = newString.trim();
            emitter.emit("update-filter-string", trimmed);
            this.threadSearch(trimmed);
        },
    },
    beforeUnmount() {
        if (this.debounceTimer) {
            clearTimeout(this.debounceTimer);
            this.debounceTimer = null;
        }
    },
};
</script>
<template>
    <div id="THREAD_SEARCH">
        <div class="thread-search-container">
            <div class="input-icons">
                <i class="fa fa-search icon"></i>
                <input
                    class="input"
                    type="text"
                    v-model="searchString"
                    id="thread-search-number"
                    name="thread-search-number"
                    placeholder="Search contacts or numbers"
                />
                <button
                    v-if="searchString.length > 0"
                    type="button"
                    class="clear-search-btn"
                    aria-label="Clear search"
                    @click="clearSearch"
                >&times;</button>
            </div>
        </div>
    </div>
</template>
<style scoped>
#THREAD_SEARCH{
    background-color:#5f9fd3;
    padding-bottom: 0.5rem;
}
.thread-search-container{
    width:90%;
    margin: 0 auto;
    
}
.input{
    border-width:2px;
    border-radius:0.5rem;
    width:100%;
    margin-right:0;
    padding-left:1.5rem;
    padding-right:1.5rem;
    border:none;
}
.input-icons {
    position: relative;
    width: 100%;
    margin-bottom: 5px;
}

.input-icons i {
    position: absolute;
}

.clear-search-btn {
    position: absolute;
    right: 0.35rem;
    top: 50%;
    transform: translateY(-50%);
    border: none;
    background: transparent;
    color: grey;
    font-size: 1rem;
    line-height: 1;
    cursor: pointer;
    padding: 0 0.25rem;
}

.clear-search-btn:hover {
    color: #333;
}

.icon {
    padding: 5px;
    color: grey;
    min-width: 25px;
    /*text-align: center;*/
}
@media screen and (width <=700px) {
    
}
</style>