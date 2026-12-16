<template>
    <PopUpPage
        :show="popUpStore.activePopUp.isVisible"
        :title="popUpStore.activePopUp.title"
        :sub-title="popUpStore.activePopUp.subTitle"
        :size="popUpStore.activePopUp.size"
        :component="popUpStore.activePopUp.component"
        :component-key="popUpStore.activePopUp.instanceKey"
        :component-props="popUpStore.activePopUp.props"
        :component-events="popUpStore.activePopUp.events"
        :status="popUpStore.activePopUp.status"
        :skeleton="popUpStore.activePopUp.skeleton"
        :error-title="popUpStore.activePopUp.errorTitle"
        :error-message="popUpStore.activePopUp.errorMessage"
        @retry="popUpStore.retry()"
        @close="popUpStore.close()"
    />
</template>

<script setup>
import PopUpPage from '@/Components/UI/PopUpPage.vue'
import { usePopUpStore } from '@/store/popup'

const popUpStore = usePopUpStore()
</script>
