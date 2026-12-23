<script lang="ts" >
import ThreadSearch from '../ThreadSearch/ThreadSearch.vue';
import ThreadPreview from '../ThreadPreview/ThreadPreview.vue';
import PaginatorButton from '../PaginatorButton/PaginatorButton.vue';
import {emitter, state, ThreadChangePayload, ThreadPreviewData} from '../../lib/global';
import { previewMatchesFilter } from '../../lib/phoneSearch';
import { compareTimestampsDesc } from '../../lib/timestamps';
import { ThreadView } from '../../lib/threadActions';

export default {
    name: 'ThreadList',

    props: {
        displayName: String,
        ownNumber: String,
        threads: Array<Object>,
        threadPreviews: Map<String, ThreadPreviewData>,
        selectedConvo: Boolean,
        newThreadView: Boolean,
        previewsLoaded: Boolean,
        multipleWebTextingExtensions: Boolean,
        extensionUUID: String,

    },
    components: { ThreadPreview, ThreadSearch, PaginatorButton },
    data() {
        return {
            state: state,
            activeThread: '',
            filterString: '',
            displaySearch: false,
            loaded: false,
            backfillPreviewAvailable: true,
            pendingManualLoadMoreScroll: false,
            prevPreviewCount: 0,
            _handlers: {} as Record<string, any>,
            _touchHandlers: null as null | { el: Element; start: any; move: any; end: any },
            _loadMoreObserver: null as IntersectionObserver | null,
        };
    },
    computed: {
        activeView(): ThreadView {
            return this.state.activeView || 'active';
        },
        filteredPreviews(): Map<String, ThreadPreviewData> {
            return this.filteredAndSortedPreviews();
        },
        showNotFound(): boolean {
            return Boolean(this.loaded && this.filterString.trim().length > 0 && this.filteredPreviews.size === 0);
        },
        showEmptyArchived(): boolean {
            return Boolean(this.loaded && this.activeView === 'archived' && !this.filterString.trim() && this.filteredPreviews.size === 0);
        },
    },
    watch:{
        threadPreviews:{
            handler(oldPreviews,newPreviews){
        },
            deep:true,
        }
        
    },
    async created(){
        if (this.threadPreviews && this.threadPreviews.size > 0){
            this.loaded = true;
        }
        
    },
    methods:{
        dumpSelectedThread(){
            const newThread = {key:'', editLink:null}
            emitter.emit('thread-change',newThread);
        },
        selectView(view: ThreadView) {
            if (this.activeView === view) {
                return;
            }
            this.backfillPreviewAvailable = true;
            emitter.emit('thread-view-change', { view, filterString: this.filterString.trim() });
        },
        filteredAndSortedPreviews() {
            // Keep already-loaded previews rendered while fetching more so scroll position is preserved (#78)
            // Also isolate Inbox vs Archived threads cleanly (#59)
            const wantArchived = this.activeView === 'archived';
            if (this.threadPreviews) {
                return new Map<String, ThreadPreviewData>(
                    [...this.threadPreviews]
                        .filter(([key, value]) => Boolean(value?.archived) === wantArchived && previewMatchesFilter(String(key), value, this.filterString))
                        .sort((a, b) => compareTimestampsDesc(a[1]?.timestamp, b[1]?.timestamp)),
                );
            }
            return new Map<string, ThreadPreviewData>();
        },
    },
    mounted(){
        let touchstartY: any = 0;
        const refreshElement = document.getElementsByClassName("threadlist-header")[0];
        if (refreshElement) {
            const onTouchStart = (e: any) => {
                touchstartY = e.touches[0].clientY;
            };
            const onTouchMove = (e: any) => {
                const touchY = e.touches[0].clientY;
                const touchDiff = touchY - touchstartY;
                const pullToRefresh = document.querySelector('.pull-to-refresh');
                if (touchDiff > 0 && window.scrollY === 0 && pullToRefresh) {
                    pullToRefresh.classList.add('visible');
                }
            };
            const onTouchEnd = () => {
                const pullToRefresh = document.querySelector('.pull-to-refresh');
                if (pullToRefresh && pullToRefresh.classList.contains('visible')) {
                    pullToRefresh.classList.remove('visible');
                    location.reload();
                }
            };
            refreshElement.addEventListener('touchstart', onTouchStart);
            refreshElement.addEventListener('touchmove', onTouchMove);
            refreshElement.addEventListener('touchend', onTouchEnd);
            this._touchHandlers = { el: refreshElement, start: onTouchStart, move: onTouchMove, end: onTouchEnd };
        }

        const onThreadChange = (threadChangeObject: ThreadChangePayload) => {
            this.activeThread = threadChangeObject.key;
        };
        const onUpdateLastMessage = () => {
            const temp = this.activeThread;
            this.activeThread = "";
            this.activeThread = temp;
        };
        const onUpdateFilterString = (filterString: string) => {
            this.filterString = filterString || '';
        };
        const onPreviewsLoading = () => {
            this.loaded = false;
        };
        const onPreviewsDoneLoading = () => {
            this.loaded = true;
            if (this.pendingManualLoadMoreScroll) {
                this.pendingManualLoadMoreScroll = false;
                const currentCount = this.threadPreviews ? this.threadPreviews.size : 0;
                if (currentCount > this.prevPreviewCount) {
                    this.$nextTick(() => {
                        const container = this.$refs.threadlist_table as HTMLElement | undefined;
                        if (container && typeof container.scrollBy === 'function') {
                            container.scrollBy({ top: 180, behavior: 'smooth' });
                        }
                    });
                }
            }
        };
        const onLoadMoreClicked = () => {
            this.prevPreviewCount = this.threadPreviews ? this.threadPreviews.size : 0;
            this.pendingManualLoadMoreScroll = true;
        };
        const onNoMorePreviews = () => {
            this.backfillPreviewAvailable = false;
        };
        const onResetMorePreviews = () => {
            this.backfillPreviewAvailable = true;
        };

        this._handlers = {
            'thread-change': onThreadChange,
            'update-last-message': onUpdateLastMessage,
            'update-filter-string': onUpdateFilterString,
            'previews-loading': onPreviewsLoading,
            'previews-done-loading': onPreviewsDoneLoading,
            'load-more-clicked': onLoadMoreClicked,
            'no-more-previews': onNoMorePreviews,
            'reset-more-previews': onResetMorePreviews,
        };
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.on(evt, fn);
        }

        // Auto-trigger Load More when the bottom of the thread list is reached (#79)
        if (typeof IntersectionObserver !== 'undefined' && this.$refs.load_more_sentinel && this.$refs.threadlist_table) {
            this._loadMoreObserver = new IntersectionObserver(
                (entries) => {
                    for (const entry of entries) {
                        if (
                            entry.isIntersecting &&
                            this.loaded &&
                            this.backfillPreviewAvailable &&
                            !this.filterString.trim() &&
                            this.threadPreviews &&
                            this.threadPreviews.size > 0
                        ) {
                            emitter.emit("backfill-previews-requested");
                        }
                    }
                },
                {
                    root: this.$refs.threadlist_table as Element,
                    rootMargin: '100px',
                    threshold: 0.1,
                },
            );
            this._loadMoreObserver.observe(this.$refs.load_more_sentinel as Element);
        }

        // Sync notification bell icon & dataset.state when returning from MenuList (#71)
        if (typeof window !== 'undefined' && typeof (window as any).syncNotificationButtonState === 'function') {
            (window as any).syncNotificationButtonState();
        }
    },
    beforeUnmount() {
        if (this._loadMoreObserver) {
            this._loadMoreObserver.disconnect();
            this._loadMoreObserver = null;
        }
        if (this._touchHandlers) {
            this._touchHandlers.el.removeEventListener('touchstart', this._touchHandlers.start);
            this._touchHandlers.el.removeEventListener('touchmove', this._touchHandlers.move);
            this._touchHandlers.el.removeEventListener('touchend', this._touchHandlers.end);
            this._touchHandlers = null;
        }
        for (const [evt, fn] of Object.entries(this._handlers)) {
            emitter.off(evt, fn);
        }
    },
    
}



</script>
<template>

    <div class="threadlist_container active" id="THREADLIST" v-bind:class="(selectedConvo || newThreadView) ? 'hide-if-small': 'no-convo-selected'">
        <div class="threadlist-header d-flex justify-content-between align-middle"> 
            <!-- <div class="m-auto">
                <a class="fas fa-info-circle fa-fw menu-icon btn btn-large" aria-label="Accelerate Networks support page" role="link" target="_blank" href="https://acceleratenetworks.com/support/"></a>
            </div> -->
            <div v-if='this.multipleWebTextingExtensions' class="d-flex justify-content-between align-middle">
                <a  href="/app/webtexting/index.php" id="EXIT-BTN" role="button" class="fa fa-arrow-left btn btn-large"> </a>
                <div class="d-flex justify-content-between align-middle"><h6 class="m-auto">Conversations</h6> </div>
            </div>
            <div v-else class="ml-05 d-flex justify-content-between align-middle">
                <div class="d-flex justify-content-between align-middle"><h6 class="m-auto">Conversations</h6> </div>
            </div>
            <div class="mr-05 d-flex justify-content-between align-middle">
                <router-link to="/menu.php" id="SETTINGS-BTN" role="button" class="fas fa-cog f btn btn-large"> </router-link>
                <a id="notification-btn" role="button" class="fas fa-bell-slash fa-fw f btn btn-large" onclick="toggleNotifications()" aria-label="toggle notifications"></a>
            </div>
        </div>
        <div class="threadlist-view-tabs" role="tablist" aria-label="Conversation folders">
            <button
                type="button"
                role="tab"
                class="threadlist-view-tab"
                :class="{ 'is-active': activeView === 'active' }"
                :aria-selected="activeView === 'active' ? 'true' : 'false'"
                @click="selectView('active')"
            >
                Inbox
            </button>
            <button
                type="button"
                role="tab"
                class="threadlist-view-tab"
                :class="{ 'is-active': activeView === 'archived' }"
                :aria-selected="activeView === 'archived' ? 'true' : 'false'"
                @click="selectView('archived')"
            >
                Archived
            </button>
        </div>
        <ThreadSearch v-if='true'></ThreadSearch>
        <div class='threadlist-table' ref="threadlist_table">
            <div class="preview_list_container">

                <div class="conditional_container"  ref="conditional_container">
                    <ThreadPreview v-for="[key,value] in filteredPreviews" :key="key"
                    v-bind="value" :activeThread="this.activeThread"  />
                    
                </div>
                <div v-if="showNotFound" class="search-not-found" role="status">
                    No conversations found for "{{ filterString }}"
                </div>
                <div v-else-if="showEmptyArchived" class="search-not-found" role="status">
                    No archived conversations
                </div>
                <div v-if="!loaded" class="load-animation-container" >
                    <img src="../../../loading-spinner.svg" alt="loading animation" width="75" height="75"/>
                </div>
                <PaginatorButton v-show="!filterString.trim()" />
                <div ref="load_more_sentinel" class="load-more-sentinel" aria-hidden="true"></div>
            </div>
        </div>
        <div class="link-container-container">
            <div class="link-container">
                <router-link :to="`/createthread.php?extension_uuid=${this.$route.query.extension_uuid}`" class="thread-link dot-center dot bgc-none fa fa-plus" aria-label="new contact" @click="dumpSelectedThread()"></router-link>
            </div>
        </div>
        
    </div>
</template>
<style>
.ml-05{
    margin-left:5%;
}
.mr-05{
    margin-right:5%;
}
/*body{
    cursor:pointer;
} */
.menu-icon{
    color:white;
}
.menu-icon:hover{
    color:#BB6025;
}
.float-right{
    position:absolute;
    top: 50%;
    float:right;
}

.active{
    grid-column-start: 1;
}
.preview_list_container {
    direction: ltr;
}
.threadlist_container {
    height: 100%;
    grid-column-start: 1;
    grid-column-end: 1;
    padding-right: 0.25rem;
    border-radius: 0.5rem;
    border-color: none;
    max-width: 320px;
}
.hide-if-small{
    display:block;
}

.threadlist-header{
    box-shadow: 0 4px 4px -2px white;
    margin: 0 auto 0px auto;
    padding-top: 0.75rem;
    padding-bottom: 0.25rem;
    background-color: #5f9fd3;
    color: #fff;
    border-top-left-radius: 0.5em;
    border-top-right-radius: 0.5em;
    font-weight: bold;
    border: solid #5f9fd3 2px;
}

.threadlist-table {
    /*border-spacing: 1em; */
    direction: rtl;
    overflow-y: auto;
    height: 69dvh;
    width: 100%;
    table-layout: fixed;
}
.link-container{
    font-size: 2rem;
    line-height: 2rem;
    height: 3rem;
    width: 3rem;
    background-color: #5f9fd3;
    border-radius: 50%;
    position:relative;
    float: center;
    margin-top: 0.5rem;
}

.dot-center{
    text-align:center;
     margin: 0;
     position: absolute;               
     top: 50%;                         
     left: 50%;
     transform: translate(-50%, -50%) ; 
}
.dot {    
     
         border-radius: 50%;
         -moz-border-radius: 50%;
         -webkit-border-radius: 50%;
         color: #ffffff;
         display: inline-block;
         font-weight: bold;
         line-height: 22px;
         margin-right: 5px;
         text-align: center;
 
 }
 .dot:hover{
     color:#BB6025;
 }

 .link-container-container{
    justify-content: center;
    display:flex;
}
.load-animation-container{
    display: flex;
    justify-content: center;
    align-items: center;
}
.search-not-found{
    padding: 1.5rem 1rem;
    text-align: center;
    color: #666;
    font-size: 0.95rem;
}
.threadlist-view-tabs{
    display: flex;
    border-bottom: 1px solid #d7e3ee;
    background-color: #f4f8fc;
}
.threadlist-view-tab{
    flex: 1 1 50%;
    border: none;
    background: transparent;
    padding: 0.45rem 0.5rem;
    font-size: 0.85rem;
    font-weight: 600;
    color: #496780;
    cursor: pointer;
    border-bottom: 2px solid transparent;
}
.threadlist-view-tab:hover{
    background-color: #e9f2fa;
}
.threadlist-view-tab.is-active{
    color: #1f5c8f;
    border-bottom-color: #3178B1;
    background-color: #ffffff;
}



    @media screen and (width <=700px) {    
    div.action_bar {
        top: 0px;
    }
    .active{
        z-index:7;
    }
    .table {
        height: 79dvh;
    }
    .hide-if-small{
        display:none;
    }
    .threadlist_container{
        max-width: none;
    }
}
</style>