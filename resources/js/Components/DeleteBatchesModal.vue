<template>
    <div v-if="open" class="modal-backdrop" @click.self="!deleting && emit('cancel')">
        <div class="modal-box">
            <h2 class="section-title mb-3">
                {{ batches.length === 1 ? 'Удалить партию?' : `Удалить партии (${batches.length})?` }}
            </h2>
            <p class="text-sm text-body mb-2">
                Партии будут удалены на Белпочте и скрыты в CRM.
            </p>
            <ul v-if="batches.length" class="text-sm text-muted font-mono mb-3 max-h-32 overflow-y-auto">
                <li v-for="b in batches" :key="b.id">{{ b.batch_id }}</li>
            </ul>
            <p class="text-sm text-muted mb-6">
                Заказы из этих партий вернутся в очередь «Отправить» без трек-номеров.
            </p>
            <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2">
                <button class="btn-secondary justify-center" :disabled="deleting" @click="emit('cancel')">
                    Отмена
                </button>
                <button
                    class="btn-secondary text-red-500 justify-center"
                    :disabled="deleting"
                    @click="emit('confirm')"
                >
                    {{ deleting ? 'Удаляю…' : 'Удалить' }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
defineProps({
    open:     { type: Boolean, default: false },
    batches:  { type: Array, default: () => [] },
    deleting: { type: Boolean, default: false },
})

const emit = defineEmits(['cancel', 'confirm'])
</script>

<style scoped>
.modal-backdrop {
    @apply fixed inset-0 bg-black/40 dark:bg-black/60 flex items-center justify-center z-50 p-4;
}
</style>
