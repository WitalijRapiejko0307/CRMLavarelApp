<template>
    <div
        v-if="confirmState.open"
        class="modal-backdrop"
        @click.self="resolveConfirm(false)"
        @keydown.esc="resolveConfirm(false)"
    >
        <div class="modal-box" role="dialog" aria-modal="true">
            <h2 class="section-title mb-3">{{ confirmState.title }}</h2>
            <p v-if="confirmState.message" class="text-sm text-body mb-6">{{ confirmState.message }}</p>
            <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <button class="btn-secondary justify-center" @click="resolveConfirm(false)">
                    {{ confirmState.cancelText }}
                </button>
                <button
                    ref="okBtn"
                    :class="[confirmState.danger ? 'btn-danger' : 'btn-primary', 'justify-center']"
                    @click="resolveConfirm(true)"
                >
                    {{ confirmState.confirmText }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, watch, nextTick } from 'vue'
import { confirmState, resolveConfirm } from '@/composables/useConfirm'

const okBtn = ref(null)
watch(() => confirmState.open, async open => {
    if (open) {
        await nextTick()
        okBtn.value?.focus()
    }
})
</script>

<style scoped>
.modal-backdrop {
    @apply fixed inset-0 bg-black/40 dark:bg-black/60 flex items-center justify-center z-[100] p-4;
}
</style>
