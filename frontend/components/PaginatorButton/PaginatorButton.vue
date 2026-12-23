<script lang="ts" >

import {emitter,state, updatePageNumber} from '../../lib/global';
export default{
    name:'PaginatorButton',
    props:{
    },
    data(){
        return {
            morePreviewsAvailable: true,
            _onNoMorePreviews: null as null | (() => void),
            _onResetMorePreviews: null as null | (() => void),
        };
    },
    methods:{

    paginatorClickFunction(){
            emitter.emit("load-more-clicked");
            emitter.emit("backfill-previews-requested");
        },
    },
    mounted() {
        this._onNoMorePreviews = () => {
            console.log("all done loading previews");
            this.morePreviewsAvailable = false;
        };
        this._onResetMorePreviews = () => {
            this.morePreviewsAvailable = true;
        };
        emitter.on("no-more-previews", this._onNoMorePreviews);
        emitter.on("reset-more-previews", this._onResetMorePreviews);
    },
    beforeUnmount() {
        if (this._onNoMorePreviews) {
            emitter.off("no-more-previews", this._onNoMorePreviews);
            this._onNoMorePreviews = null;
        }
        if (this._onResetMorePreviews) {
            emitter.off("reset-more-previews", this._onResetMorePreviews);
            this._onResetMorePreviews = null;
        }
    },

}
</script>
<template>
    <div class="paginator_container" >
        
        <a id='MORE-PREVIEWS' class="paginator" role="button" v-if="this.morePreviewsAvailable" @click="paginatorClickFunction" >
            <span class="paginator-link">Load More</span>
        </a>

    </div>
</template>
<style scoped>
.paginator{
    font-size: 1.5rem;
    display:flex;
    justify-content: center;
}
.paginator-link{
    color: #3178B1;
    margin-left:auto;
    margin-right:auto;
}
.paginator-link:hover{
    text-decoration: underline;
}
</style>