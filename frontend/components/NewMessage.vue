<script lang="ts">
import SendBox from './SendBox/SendBox.vue';
export default {
    name: 'NewMessage',
    components: { SendBox },
    props:{
        ownNumber: String
    },
    data() {
        return {
            number: '',
            extensionUUID: this.$route.query.extension_uuid,
            _touchHandlers: null as null | { el: Element; start: any; move: any; end: any },
        }
    },
    methods:{
        numberPaste(e: ClipboardEvent) {
            //console.log(e);
        }
    },
    mounted() {
        let touchstartY = 0;
        const refreshElement = document.getElementsByClassName("thread-header")[0];
        if (refreshElement) {
            const onTouchStart = (touchStartEvent: TouchEvent) => {
                touchstartY = touchStartEvent.touches[0].clientY;
            };
            const onTouchMove = (touchmove: TouchEvent) => {
                const touchY = touchmove.touches[0].clientY;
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
    },
    beforeUnmount() {
        if (this._touchHandlers) {
            this._touchHandlers.el.removeEventListener('touchstart', this._touchHandlers.start);
            this._touchHandlers.el.removeEventListener('touchmove', this._touchHandlers.move);
            this._touchHandlers.el.removeEventListener('touchend', this._touchHandlers.end);
            this._touchHandlers = null;
        }
    },
}

</script>
<template>
        <div id="NEW_MESSAGE">
            <div class="new-message-container">
                <div class="thread-header new-message-header">
                    <div class="thread-header-container  d-flex justify-content-between align-items-center">
                        <div>
                            <router-link class="back-link fa fa-arrow-left btn btn-large " :to="`/threadlist.php?extension_uuid=${$route.query.extension_uuid}`" aria="Go Back to threadlist!"></router-link>
                        </div>
                        <div>
                            <div class="new-message-headline"><h6 class="mb-0">New Conversation</h6></div>

                        </div>
                    </div>
                </div>
                <div class="form-group pt-1">
                    <label for="new-thread-number" class='new-thread-message'>Enter Number:</label>
                        <input class='form-control form-control-lg' type="tel" @paste="numberPaste" v-model="number" id="new-thread-number" name="new-thread-number" placeholder="12065551212 or 741741" />
                        <label for="new-thread-number">Enter a 10/11-digit US/Canada number or a 5–6 digit short code.</label>

                    </div>
                <SendBox :remoteNumber="number" :ownNumber="ownNumber" location="New-Message" :extensionUUID="extensionUUID"/>    
            </div>
        </div>
   
</template>

<style>
#NEW_MESSAGE {
    grid-column-start: 2;
    grid-column-end: 2;
    height: 83vh;
    border-radius:0.5rem;   
}
.new-message-header{
    border-radius:0.5rem;
}
.thread-header-container{
    display:flex;
    align-items: center;
}
.new-message-headline{
    align-items: center;
    padding-left: 1rem;
}

.new-message-container{
    border: 2px solid #5f9fd3;
    border-radius: 0.5rem;
    padding: 0.5rem;
}

@media screen and (width <=700px) {
    #NEW_MESSAGE {
        z-index: 5;
        grid-column-start: 1;
        grid-column-end: 1;
        height:94vh;
    }
}
</style>
