<template>
    <AppLayout>
        <template #header>
            <PageHeader>
                <template #title>
                    <h1 class="page-title">Белпочта — Партии</h1>
                </template>
                <template #actions>
                    <span class="text-sm text-muted whitespace-nowrap">
                        Заявок «Отправить»: <strong>{{ eligibleOrders.length }}</strong>
                    </span>
                    <template v-if="eligibleOrders.length === 0">
                        <Link href="/orders/create" class="btn-secondary btn-sm">+ Новый заказ</Link>
                        <Link href="/orders" class="text-sm text-indigo-600 dark:text-indigo-400 hover:underline">
                            К заказам
                        </Link>
                    </template>
                </template>
            </PageHeader>
        </template>

        <div
            v-if="!belpostReady"
            class="mb-4 rounded-md px-4 py-3 text-sm border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/30 text-amber-900 dark:text-amber-100"
        >
            Чтобы создать партию, укажите токен и ЭЛС в
            <Link href="/settings" class="underline font-medium">Настройках</Link>.
        </div>

        <PackingChecklist
            :orders="packingOrders"
            :screen="'belpost'"
            :print-url="packingPrintUrl"
        />

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">

            <!-- ── Left column: create batch + history ── -->
            <div class="space-y-6">

                <!-- Create batch card -->
                <div class="card">
                    <h2 class="card-title">Создать новую партию</h2>
                    <div class="space-y-3">
                        <div>
                            <label class="label block mb-1">Тип отправления</label>
                            <div class="flex flex-wrap gap-2 mb-2">
                                <button
                                    v-for="quick in quickTypes"
                                    :key="quick.type"
                                    type="button"
                                    class="btn-sm"
                                    :class="newBatchType === quick.type ? 'btn-primary' : 'btn-secondary'"
                                    :disabled="creating || readOnly || !belpostReady"
                                    @click="setQuickType(quick.type)"
                                >
                                    {{ quick.label }}
                                </button>
                            </div>
                            <select v-model="newBatchType" class="w-full" @change="onTypeChange">
                                <option v-for="(label, code) in deliveryTypes" :key="code" :value="code">{{ label }}</option>
                            </select>
                        </div>
                        <div>
                            <label class="label block mb-1">Кто платит за доставку</label>
                            <select
                                v-model="newBatchWhoPays"
                                class="w-full"
                                :disabled="isSellerOnlyType || !!activeBatch"
                            >
                                <option value="Покупатель">Покупатель</option>
                                <option value="Продавец">Продавец</option>
                            </select>
                            <p v-if="isSellerOnlyType" class="text-xs text-amber-600 mt-1">
                                Для этого типа доставку оплачивает только Продавец.
                            </p>
                            <p v-else-if="activeBatch" class="text-xs text-gray-400 dark:text-gray-500 mt-1">
                                Выберите «Создать партию» без активной партии или дождитесь завершения текущей.
                            </p>
                        </div>
                        <div v-if="showPartialReceiptOption">
                            <label class="flex items-start gap-2 cursor-pointer">
                                <input
                                    v-model="newBatchPartialReceipt"
                                    type="checkbox"
                                    class="mt-1 rounded border-gray-300 dark:border-gray-600"
                                    :disabled="creating || readOnly || !belpostReady || !!activeBatch"
                                />
                                <span class="text-sm">
                                    <span class="font-medium">{{ PARTIAL_RECEIPT_LABEL }}</span>
                                    <span class="block text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                                        Состав заказа (товар, количество, цена) уйдёт в строки вложения бланка.
                                        Только для всей партии.
                                    </span>
                                </span>
                            </label>
                        </div>
                        <button
                            class="btn-primary w-full justify-center"
                            :disabled="creating || !newBatchType || readOnly || !belpostReady"
                            @click="createBatch"
                        >
                            {{ creating ? 'Создаю…' : 'Создать партию на Белпочте' }}
                        </button>
                        <p v-if="createError" class="text-xs text-red-600">{{ createError }}</p>
                    </div>
                </div>

                <!-- Batches history -->
                <div class="card">
                    <h2 class="card-title">История партий</h2>
                    <div v-if="batchList.length === 0" class="text-sm text-gray-400 dark:text-gray-500">
                        <p class="italic">Нет партий</p>
                        <p v-if="showBelpostHints" class="mt-1 not-italic">
                            Создайте партию слева — выберите тип отправления и кто платит.
                        </p>
                    </div>
                    <div v-if="isAdmin && batchList.length > 0" class="flex items-center justify-between mb-2 text-xs">
                        <span class="text-gray-400 dark:text-gray-500">Выбрано: {{ selectedForDelete.length }}</span>
                        <button
                            type="button"
                            class="text-red-600 hover:text-red-700 disabled:opacity-40 disabled:cursor-not-allowed"
                            :disabled="deleting || readOnly || selectedForDelete.length === 0"
                            @click="deleteConfirmOpen = true"
                        >
                            {{ deleting ? 'Удаляю…' : 'Удалить выбранные' }}
                        </button>
                    </div>
                    <p v-if="deleteMessage" :class="['text-xs mb-2 whitespace-pre-line', deleteFailed ? 'text-red-600' : 'text-green-600']">{{ deleteMessage }}</p>
                    <DeleteBatchesModal
                        :open="deleteConfirmOpen"
                        :batches="batchList.filter(b => selectedForDelete.includes(b.id))"
                        :deleting="deleting"
                        @cancel="deleteConfirmOpen = false"
                        @confirm="deleteSelectedBatches"
                    />
                    <ul class="space-y-2">
                        <li
                            v-for="b in batchList"
                            :key="b.id"
                            :class="[
                                'border rounded-lg px-3 py-2 cursor-pointer transition-colors text-sm',
                                activeBatch?.id === b.id ? 'border-indigo-400 dark:border-indigo-700 bg-indigo-50 dark:bg-indigo-900/40' : 'border-gray-200 dark:border-gray-700 hover:border-gray-300 dark:hover:border-gray-600',
                            ]"
                            @click="selectBatch(b)"
                        >
                            <div class="flex items-center justify-between">
                                <span class="flex items-center gap-2">
                                    <input
                                        v-if="isAdmin"
                                        type="checkbox"
                                        class="rounded border-gray-300"
                                        :value="b.id"
                                        v-model="selectedForDelete"
                                        @click.stop
                                    />
                                    <span class="font-mono text-gray-700 dark:text-gray-300">{{ b.batch_id }}</span>
                                </span>
                                <span :class="badgeClass(b.status)" class="inline-flex items-center rounded-full font-medium px-2 py-0.5 text-xs">{{ badgeLabel(b.status) }}</span>
                            </div>
                            <div class="text-xs text-gray-400 dark:text-gray-500 mt-0.5">
                                {{ deliveryTypes[b.type] ?? b.type }} · {{ formatDate(b.created_at) }}
                            </div>
                        </li>
                    </ul>
                </div>
            </div>

            <!-- ── Right columns: active batch workspace ── -->
            <div class="lg:col-span-2 space-y-6">

                <!-- No batch selected -->
                <div v-if="!activeBatch" class="card text-center py-12 text-gray-400 dark:text-gray-500 text-sm">
                    Выберите партию слева или создайте новую
                </div>

                <template v-else>
                    <!-- Active batch header -->
                    <div class="card">
                        <div class="flex items-center justify-between flex-wrap gap-3">
                            <div>
                                <h2 class="section-title">
                                    Партия <span class="font-mono">{{ activeBatch.batch_id }}</span>
                                </h2>
                                <div class="flex items-center flex-wrap gap-2 mt-1">
                                    <p class="text-sm text-muted">
                                        {{ deliveryTypes[activeBatch.type] ?? activeBatch.type }} ·
                                        {{ formatDate(activeBatch.created_at) }}
                                    </p>
                                    <span
                                        v-if="activeBatch.who_pays"
                                        class="inline-flex items-center rounded-full font-medium px-2 py-0.5 text-xs bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300"
                                    >
                                        Оплата: {{ activeBatch.who_pays }}
                                    </span>
                                </div>
                                <p v-if="activeBatch.id_to_download" class="text-xs text-gray-400 dark:text-gray-500 mt-1">
                                    ID для скачивания: <span class="font-mono text-gray-600 dark:text-gray-400">{{ activeBatch.id_to_download }}</span>
                                </p>
                            </div>
                            <span :class="commitBadgeClass(activeBatch)" class="inline-flex items-center rounded-full font-medium px-3 py-1 text-sm">{{ commitBadgeLabel(activeBatch) }}</span>
                        </div>
                    </div>

                    <!-- Draft: payer is fixed at creation -->
                    <div v-if="!activeBatch.belpost_committed" class="card bg-blue-50 dark:bg-blue-900/20 border-blue-200 dark:border-blue-800">
                        <p class="text-sm text-blue-800 dark:text-blue-200">
                            Плательщик за доставку зафиксирован при создании партии
                            (<strong>{{ activeBatch.who_pays ?? '—' }}</strong>) и не меняется.
                        </p>
                    </div>

                    <!-- Orders to process (until batch is committed on Belpost) -->
                    <div v-if="!activeBatch.belpost_committed" class="card">
                        <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
                            <h2 class="card-title mb-0">Заявки для оформления</h2>
                            <button
                                class="btn-primary btn-sm"
                                :disabled="processing || eligibleOrders.length === 0"
                                @click="processAll"
                            >
                                {{ processing ? `Обрабатываю ${processingIndex + 1}/${orderQueue.length}…` : 'Оформить все бланки' }}
                            </button>
                        </div>

                        <div class="flex flex-wrap gap-2 mb-4">
                            <button
                                v-for="chip in queueFilters"
                                :key="chip.id"
                                type="button"
                                class="btn-sm"
                                :class="queueFilter === chip.id ? 'btn-primary' : 'btn-secondary'"
                                @click="queueFilter = chip.id"
                            >
                                {{ chip.label }}
                            </button>
                        </div>

                        <p
                            v-if="queueFilter === 'error' && activeBatch.error_message"
                            class="text-sm text-red-600 dark:text-red-400 mb-3"
                        >
                            {{ activeBatch.error_message }}
                        </p>

                        <div v-if="queueFilter === 'in_batch'" class="text-sm text-muted py-4 text-center">
                            Оформленные бланки выбранной партии — в таблице ниже.
                        </div>

                        <div v-else-if="eligibleOrders.length === 0" class="text-sm text-gray-400 dark:text-gray-500 py-4 text-center space-y-2">
                            <p class="italic">Нет заявок со статусом «Отправить» и доставкой «Белпочта»</p>
                            <p class="not-italic">
                                <Link href="/orders/create" class="text-indigo-600 dark:text-indigo-400 font-medium hover:underline">Создайте заказ</Link>
                                или откройте
                                <Link href="/orders" class="text-indigo-600 dark:text-indigo-400 font-medium hover:underline">список заказов</Link>
                                и переведите в статус «Отправить».
                            </p>
                        </div>

                        <div v-else-if="displayedQueue.length === 0" class="text-sm text-gray-400 dark:text-gray-500 italic py-4 text-center">
                            Нет заявок по этому фильтру
                        </div>

                        <div v-else class="overflow-x-auto -mx-4 px-4 md:mx-0 md:px-0">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-gray-200 dark:border-gray-700 text-left">
                                        <th class="pb-2 font-medium text-muted w-8">#</th>
                                        <th class="pb-2 font-medium text-muted">Клиент</th>
                                        <th class="pb-2 font-medium text-muted">Адрес</th>
                                        <th class="pb-2 font-medium text-muted">Тариф</th>
                                        <th class="pb-2 font-medium text-muted w-32">Результат</th>
                                        <th class="pb-2 w-28"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr v-for="(order, idx) in displayedQueue" :key="order.id">
                                        <td class="py-2 text-gray-400 dark:text-gray-500 text-xs">{{ idx + 1 }}</td>
                                        <td class="py-2">
                                            <div class="font-medium text-gray-800 dark:text-gray-200">{{ order.full_name }}</div>
                                            <div class="text-xs text-gray-400 dark:text-gray-500">{{ order.phone }}</div>
                                        </td>
                                        <td class="py-2 text-xs text-gray-600 dark:text-gray-400">
                                            {{ formatAddress(order) }}
                                        </td>
                                        <td
                                            class="py-2 text-xs text-gray-700 dark:text-gray-300 whitespace-nowrap"
                                            :title="order.weight ? `${order.weight} г` : ''"
                                        >
                                            {{ order.weight_hint?.label ?? '—' }}
                                        </td>
                                        <td class="py-2">
                                            <!-- Processing spinner -->
                                            <span v-if="processing && processingOrderId === order.id" class="text-xs text-indigo-600 dark:text-indigo-400 flex items-center gap-1">
                                                <svg class="w-3 h-3 animate-spin" fill="none" viewBox="0 0 24 24">
                                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
                                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"/>
                                                </svg>
                                                Обработка…
                                            </span>
                                            <!-- Result -->
                                            <template v-else-if="results[order.id]">
                                                <span v-if="results[order.id].success" class="text-xs text-green-600 dark:text-green-400 font-mono font-medium">
                                                    ✓ {{ results[order.id].track_number }}
                                                </span>
                                                <span
                                                    v-if="results[order.id].success && results[order.id].address_warning"
                                                    class="block text-xs text-amber-600 dark:text-amber-400 leading-tight"
                                                >
                                                    ⚠ {{ results[order.id].address_warning }}
                                                </span>
                                                <span v-if="!results[order.id].success" class="text-xs text-red-500 leading-tight">
                                                    {{ errorLabel(results[order.id].error) }}
                                                    <span
                                                        v-if="results[order.id].error_message"
                                                        class="block"
                                                        :class="results[order.id].error === 'api_error'
                                                            ? 'text-red-600 dark:text-red-400 whitespace-normal break-words max-w-xs'
                                                            : 'text-gray-400 dark:text-gray-500 truncate max-w-[160px]'"
                                                        :title="results[order.id].error_message"
                                                    >
                                                        {{ results[order.id].error_message }}
                                                    </span>
                                                </span>
                                            </template>
                                        </td>
                                        <td class="py-2 text-right">
                                            <!-- Fix address button for unresolved -->
                                            <button
                                                v-if="results[order.id]?.error === 'address_not_found'"
                                                class="btn-secondary btn-xs"
                                                @click="openAddressModal(order)"
                                            >
                                                Исправить адрес
                                            </button>
                                            <!-- Retry for api errors -->
                                            <button
                                                v-else-if="results[order.id] && !results[order.id].success"
                                                class="btn-secondary btn-xs"
                                                @click="retrySingle(order)"
                                            >
                                                Повторить
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Processed forms (any batch status) -->
                    <div class="card">
                        <h2 class="card-title mb-1">Оформленные бланки</h2>
                        <p
                            v-if="!activeBatch.belpost_committed && activeBatchOrders.length > 0"
                            class="text-xs text-muted mb-4"
                        >
                            «Убрать» удаляет бланк и в CRM, и в кабинете Белпочты; заказ вернётся в «Отправить».
                        </p>
                        <p v-if="removeError" class="text-xs text-red-600 mb-3">{{ removeError }}</p>

                        <div v-if="activeBatchOrders.length === 0" class="text-sm text-gray-400 dark:text-gray-500 italic py-4 text-center">
                            В этой партии пока нет оформленных бланков
                        </div>

                        <div v-else class="overflow-x-auto -mx-4 px-4 md:mx-0 md:px-0">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-gray-200 dark:border-gray-700 text-left">
                                        <th class="pb-2 font-medium text-muted w-8">#</th>
                                        <th class="pb-2 font-medium text-muted">ФИО / телефон</th>
                                        <th class="pb-2 font-medium text-muted">Адрес</th>
                                        <th class="pb-2 font-medium text-muted">Трек</th>
                                        <th class="pb-2 font-medium text-muted">Дата оформления</th>
                                        <th v-if="!activeBatch.belpost_committed" class="pb-2 w-24"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr
                                        v-for="(order, idx) in activeBatchOrders"
                                        :key="order.id"
                                        class="hover:bg-gray-50 dark:hover:bg-gray-800/50 cursor-pointer"
                                        @click="goToOrder(order.id)"
                                    >
                                        <td class="py-2 text-gray-400 dark:text-gray-500 text-xs">{{ idx + 1 }}</td>
                                        <td class="py-2">
                                            <div class="font-medium text-gray-800 dark:text-gray-200">{{ order.full_name }}</div>
                                            <div class="text-xs text-gray-400 dark:text-gray-500">{{ order.phone }}</div>
                                        </td>
                                        <td class="py-2 text-xs text-gray-600 dark:text-gray-400">
                                            {{ formatAddress(order) }}
                                        </td>
                                        <td class="py-2 text-xs text-green-600 dark:text-green-400 font-mono font-medium">
                                            {{ order.track_number ?? '—' }}
                                            <span
                                                v-if="results[order.id]?.address_warning"
                                                class="block font-sans font-normal text-amber-600 dark:text-amber-400"
                                            >
                                                ⚠ {{ results[order.id].address_warning }}
                                            </span>
                                        </td>
                                        <td class="py-2 text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap">
                                            {{ formatDate(order.status_changed_at) }}
                                        </td>
                                        <td v-if="!activeBatch.belpost_committed" class="py-2 text-right">
                                            <button
                                                type="button"
                                                class="btn-secondary btn-xs"
                                                :disabled="removingId === order.id || readOnly"
                                                @click.stop="removeFromBatch(order)"
                                            >
                                                {{ removingId === order.id ? 'Убираю…' : 'Убрать' }}
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Blanks PDF: download + commit -->
                    <div class="card">
                        <h2 class="card-title mb-4">Бланки PDF</h2>

                        <div class="space-y-4">
                            <div>
                                <label class="label block mb-1">Размер бланка</label>
                                <select
                                    v-model="selectedLabelSize"
                                    class="w-full max-w-xs"
                                    :disabled="downloadingBlanks || readOnly"
                                >
                                    <option v-for="size in labelSizeOptions" :key="size" :value="size">
                                        {{ labelSizeDisplay(size) }}
                                    </option>
                                </select>
                            </div>

                            <div class="flex flex-wrap items-center gap-3">
                                <button
                                    class="btn-primary"
                                    :disabled="downloadingBlanks || trackedOrderCount === 0 || readOnly"
                                    @click="downloadBlanks"
                                >
                                    {{ downloadingBlanks ? 'Готовлю PDF…' : 'Скачать бланки' }}
                                </button>
                                <button
                                    v-if="activeBatch.is_partial_receipt"
                                    class="btn-secondary"
                                    :disabled="downloadingOpis || trackedOrderCount === 0 || readOnly"
                                    @click="downloadPartialReceiptOpis"
                                >
                                    {{ downloadingOpis ? 'Готовлю опись…' : 'Опись вложения' }}
                                </button>
                                <button
                                    class="btn-secondary"
                                    :disabled="committing || activeBatch.belpost_committed || activeBatchOrders.length === 0 || readOnly"
                                    @click="commitBatch"
                                >
                                    {{ committing ? 'Формирую…' : 'Сформировать партию' }}
                                </button>
                            </div>

                            <p v-if="trackedOrderCount === 0" class="text-xs text-muted">сначала оформите бланки</p>
                            <p v-if="downloadError" class="text-xs text-red-600">{{ downloadError }}</p>
                            <p v-if="opisDownloadError" class="text-xs text-red-600">{{ opisDownloadError }}</p>
                            <p v-if="commitError" class="text-xs text-red-600">{{ commitError }}</p>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <!-- Address search modal -->
        <AddressSearchModal
            :open="modalOpen"
            :hint="modalHint"
            :initial-query="modalInitialQuery"
            :initial-building="modalInitialBuilding"
            @close="modalOpen = false"
            @selected="onAddressSelected"
        />
    </AppLayout>
</template>

<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/PageHeader.vue'
import AddressSearchModal from '@/Components/AddressSearchModal.vue'
import PackingChecklist from '@/Components/PackingChecklist.vue'
import DeleteBatchesModal from '@/Components/DeleteBatchesModal.vue'
import { useSubscription } from '@/composables/useSubscription'
import { useOnboarding } from '@/composables/useOnboarding'
import { Inertia } from '@inertiajs/inertia'
import { Link, usePage } from '@inertiajs/inertia-vue3'
import { apiFetch, apiDownload } from '@/utils/api'

const { readOnly } = useSubscription()
const page = usePage()
const isAdmin = computed(() => page.props.value.auth?.user?.role === 'admin')
const { belpostReady, currentStep } = useOnboarding()
const showBelpostHints = computed(() => currentStep.value === 'belpost')

const SELLER_ONLY_TYPES = ['ecommerce_light', 'ecommerce_optima']
const PARTIAL_RECEIPT_TYPES = ['ecommerce_standard', 'ecommerce_elite', 'ecommerce_express']
const PARTIAL_RECEIPT_LABEL = 'Получение части вложения'
const QUICK_TYPES = [
    { type: 'ecommerce_light',    label: 'Лайт' },
    { type: 'ecommerce_optima',   label: 'Оптима' },
    { type: 'ecommerce_standard', label: 'Стандарт' },
]
const QUEUE_FILTERS = [
    { id: 'all',      label: 'Все' },
    { id: 'in_batch', label: 'В партии' },
    { id: 'no_track', label: 'Без трека' },
    { id: 'error',    label: 'Ошибка' },
]

// ── Props from controller ──────────────────────────────────────────────────
const props = defineProps({
    batches:          { type: Array,  default: () => [] },
    eligibleOrders:   { type: Array,  default: () => [] },
    deliveryTypes:    { type: Object, default: () => ({}) },
    batchOrders:      { type: Object, default: () => ({}) },
    selectedBatchId:  { type: Number, default: null },
    labelSizes:       { type: Array,  default: () => ['210x150', '150x100', '120x80'] },
    defaultLabelSize: { type: String, default: '150x100' },
})

// ── Reactive state ─────────────────────────────────────────────────────────
const batchList       = ref([...props.batches])
const batchOrdersLocal = ref(normalizeBatchOrders(props.batchOrders))
const newBatchType    = ref(Object.keys(props.deliveryTypes)[0] ?? '')
const newBatchWhoPays = ref('Покупатель')
const newBatchPartialReceipt = ref(false)
const creating        = ref(false)
const createError     = ref('')
const quickTypes      = QUICK_TYPES
const queueFilters    = QUEUE_FILTERS
const queueFilter     = ref('all')

// ── Computed ───────────────────────────────────────────────────────────────
const isSellerOnlyType = computed(() => SELLER_ONLY_TYPES.includes(newBatchType.value))

const showPartialReceiptOption = computed(() =>
    PARTIAL_RECEIPT_TYPES.includes(newBatchType.value)
)

const activeBatch = ref(null)

// ── Batch deletion (admin only) ────────────────────────────────────────────
const selectedForDelete = ref([])
const deleting          = ref(false)
const deleteConfirmOpen = ref(false)
const deleteMessage     = ref('')
const deleteFailed      = ref(false)

async function deleteSelectedBatches() {
    if (readOnly.value || deleting.value || selectedForDelete.value.length === 0) return
    deleting.value = true
    deleteMessage.value = ''
    try {
        const resp = await apiFetch('/belpost/batches/delete', 'POST', { ids: selectedForDelete.value })
        const data = await resp.json()
        const results = data.results ?? []
        const doneIds = results.filter(r => r.success).map(r => r.id)

        batchList.value = batchList.value.filter(b => !doneIds.includes(b.id))
        selectedForDelete.value = selectedForDelete.value.filter(id => !doneIds.includes(id))
        if (activeBatch.value && doneIds.includes(activeBatch.value.id)) activeBatch.value = null

        const released = results.reduce((sum, r) => sum + (r.orders_released ?? 0), 0)
        const errors = results.filter(r => !r.success).map(r => r.message)
        deleteFailed.value = errors.length > 0
        deleteMessage.value = [
            doneIds.length ? `Удалено партий: ${doneIds.length}, заказов возвращено в «Отправить»: ${released}` : '',
            ...errors,
        ].filter(Boolean).join('\n') || (data.message ?? 'Ошибка')
        if (doneIds.length) Inertia.reload({ only: ['eligibleOrders', 'batchOrders'], preserveScroll: true })
    } catch (e) {
        deleteFailed.value = true
        deleteMessage.value = e.message
    } finally {
        deleting.value = false
        deleteConfirmOpen.value = false
    }
}

const labelSizeOptions = computed(() => props.labelSizes)

const selectedLabelSize = ref(props.defaultLabelSize)

const activeBatchOrders = computed(() => {
    if (!activeBatch.value) return []
    const id = activeBatch.value.id
    return batchOrdersLocal.value[id] ?? batchOrdersLocal.value[String(id)] ?? []
})

const trackedOrderCount = computed(() =>
    activeBatchOrders.value.filter(o => o.track_number).length
)

const packingOrders = computed(() => {
    if (activeBatch.value) return activeBatchOrders.value
    return props.eligibleOrders
})

const packingPrintUrl = computed(() => {
    if (activeBatch.value) return `/belpost/packing.pdf?batch=${activeBatch.value.id}`
    return '/belpost/packing.pdf'
})

const displayedQueue = computed(() => {
    if (queueFilter.value === 'in_batch') return []
    if (queueFilter.value === 'error') {
        return orderQueue.value.filter(o => results.value[o.id]?.success === false)
    }
    if (queueFilter.value === 'no_track') {
        return orderQueue.value.filter(o => !o.track_number && !results.value[o.id]?.track_number)
    }
    return orderQueue.value
})

// Order processing
const orderQueue    = ref([...props.eligibleOrders])
const processing    = ref(false)
const processingIndex = ref(-1)
const processingOrderId = ref(null)
const results       = ref({})        // { [orderId]: { success, track_number, error, error_message } }

// Commit
const committing    = ref(false)
const commitError   = ref('')

// Download blanks
const downloadingBlanks = ref(false)
const downloadingOpis   = ref(false)
const downloadError     = ref('')
const opisDownloadError = ref('')

// Remove from draft batch
const removingId    = ref(null)
const removeError   = ref('')

// Address modal
const modalOpen            = ref(false)
const modalHint            = ref('')
const modalInitialQuery    = ref('')
const modalInitialBuilding = ref('')
const pendingOrderForModal = ref(null)

// ── Methods ────────────────────────────────────────────────────────────────

function onTypeChange() {
    if (SELLER_ONLY_TYPES.includes(newBatchType.value)) {
        newBatchWhoPays.value = 'Продавец'
    }
    if (!PARTIAL_RECEIPT_TYPES.includes(newBatchType.value)) {
        newBatchPartialReceipt.value = false
    }
}

function setQuickType(code) {
    newBatchType.value = code
    onTypeChange()
}

function selectBatch(b) {
    activeBatch.value = b
    selectedLabelSize.value = b.label_size ?? props.defaultLabelSize
    downloadError.value = ''
    commitError.value = ''
    removeError.value = ''
}

// Create batch
async function createBatch() {
    if (readOnly.value || !belpostReady.value) return
    creating.value    = true
    createError.value = ''

    try {
        const resp = await apiFetch('/belpost/batches', 'POST', {
            type: newBatchType.value,
            who_pays: newBatchWhoPays.value,
            is_partial_receipt: newBatchPartialReceipt.value,
        })
        const data = await resp.json()

        if (data.success) {
            batchList.value.unshift(data.batch)
            selectBatch(data.batch)
        } else {
            createError.value = data.message ?? 'Ошибка'
        }
    } catch (e) {
        createError.value = e.message
    } finally {
        creating.value = false
    }
}

// Process all eligible orders sequentially
async function processAll() {
    if (readOnly.value) return
    if (processing.value) return
    processing.value  = true
    processingIndex.value = 0
    processingOrderId.value = null

    const queue = orderQueue.value.filter(o => !results.value[o.id]?.success)

    for (let i = 0; i < queue.length; i++) {
        processingIndex.value = i
        const order = queue[i]
        processingOrderId.value = order.id

        // Skip if already successfully processed
        if (results.value[order.id]?.success) continue

        await processOne(order, null)

        // If address not found stop loop — user must fix manually
        if (results.value[order.id]?.error === 'address_not_found') {
            openAddressModal(order)
            break
        }
    }

    processing.value      = false
    processingIndex.value = -1
    processingOrderId.value = null
}

async function processOne(order, belpostAddressId) {
    if (readOnly.value) return
    try {
        const resp = await apiFetch(`/belpost/batches/${activeBatch.value.id}/items`, 'POST', {
            order_id:           order.id,
            belpost_address_id: belpostAddressId ?? undefined,
        })
        const data = await resp.json()
        results.value[order.id] = data

        if (data.success) {
            appendToBatchOrders(order, data.track_number)
            Inertia.reload({ only: ['batchOrders', 'eligibleOrders'], preserveScroll: true })
        }
    } catch (e) {
        results.value[order.id] = { success: false, error: 'exception', error_message: e.message }
    }
}

async function retrySingle(order) {
    await processOne(order, null)
}

function saveBlob(blob, filename) {
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = filename
    document.body.appendChild(a)
    a.click()
    a.remove()
    URL.revokeObjectURL(url)
}

async function downloadBlanks() {
    if (readOnly.value) return
    if (downloadingBlanks.value || !activeBatch.value) return
    if (trackedOrderCount.value === 0) return
    downloadingBlanks.value = true
    downloadError.value     = ''

    try {
        const res = await apiDownload(
            `/belpost/batches/${activeBatch.value.id}/download-blanks`,
            'POST',
            { label_size: selectedLabelSize.value },
            ['application/pdf'],
            `belpost-${activeBatch.value.batch_id}-labels.pdf`
        )
        if (!res.ok) {
            downloadError.value = res.message
            return
        }
        saveBlob(res.blob, res.filename)
        activeBatch.value.label_size = selectedLabelSize.value
        syncBatchInList(activeBatch.value)
    } finally {
        downloadingBlanks.value = false
    }
}

async function downloadPartialReceiptOpis() {
    if (readOnly.value) return
    if (downloadingOpis.value || !activeBatch.value) return
    if (trackedOrderCount.value === 0) return
    downloadingOpis.value = true
    opisDownloadError.value = ''

    try {
        const res = await apiDownload(
            `/belpost/batches/${activeBatch.value.id}/download-partial-receipt-opis`,
            'POST',
            {},
            ['application/vnd.openxmlformats', 'application/zip'],
            `${activeBatch.value.batch_id}_Opis_vlozheniya.docx`
        )
        if (!res.ok) {
            opisDownloadError.value = res.message
            return
        }
        saveBlob(res.blob, res.filename)
    } finally {
        downloadingOpis.value = false
    }
}

// Commit
async function commitBatch() {
    if (readOnly.value) return
    if (committing.value) return
    committing.value = true
    commitError.value = ''

    try {
        const resp = await apiFetch(`/belpost/batches/${activeBatch.value.id}/commit`, 'POST')
        const data = await resp.json()

        if (data.success) {
            activeBatch.value.belpost_committed = true
            activeBatch.value.status            = 'committed'
            syncBatchInList(activeBatch.value)
        } else {
            commitError.value = data.message ?? 'Ошибка'
        }
    } catch (e) {
        commitError.value = e.message
    } finally {
        committing.value = false
    }
}

function openAddressModal(order) {
    pendingOrderForModal.value = order
    modalHint.value            = `Заказ #${order.id} — ${order.full_name}`
    modalInitialQuery.value    = [order.city, order.street].filter(Boolean).join(' ')
    modalInitialBuilding.value = order.building ?? ''
    modalOpen.value            = true
}

async function onAddressSelected({ id, building, city, street }) {
    modalOpen.value = false
    const order = pendingOrderForModal.value
    if (!order) return

    // Persist resolved address + belpost_address_id on the order so
    // BelpostService can reuse it without autoResolve on retry
    try {
        await apiFetch(`/orders/${order.id}`, 'PUT', {
            city,
            street,
            building,
            belpost_address_id: String(id),
        })
        // Update local order reference so retries have correct data
        order.city     = city
        order.street   = street
        order.building = building
    } catch {
        // Non-fatal: processOne will still pass the id explicitly
    }

    await processOne(order, String(id))
}

function syncBatchInList(updated) {
    const idx = batchList.value.findIndex(b => b.id === updated.id)
    if (idx !== -1) {
        batchList.value[idx] = { ...batchList.value[idx], ...updated }
    }
}

watch(() => props.batchOrders, (val) => {
    batchOrdersLocal.value = normalizeBatchOrders(val)
}, { deep: true })

watch(() => props.eligibleOrders, (val) => {
    orderQueue.value = [...val]
})

onMounted(() => {
    if (props.selectedBatchId) {
        const b = batchList.value.find(b => b.id === props.selectedBatchId)
        if (b) selectBatch(b)
    }
})

// ── Helpers ────────────────────────────────────────────────────────────────
function normalizeBatchOrders(raw) {
    const out = {}
    for (const [key, orders] of Object.entries(raw ?? {})) {
        out[key] = Array.isArray(orders) ? [...orders] : Object.values(orders)
    }
    return out
}

function appendToBatchOrders(order, trackNumber) {
    if (!activeBatch.value) return
    const batchId = activeBatch.value.id
    const key = batchOrdersLocal.value[batchId] ? batchId : String(batchId)
    const entry = {
        id: order.id,
        mail_batch_id: batchId,
        full_name: order.full_name,
        phone: order.phone,
        city: order.city,
        street: order.street,
        building: order.building,
        track_number: trackNumber,
        status_changed_at: new Date().toISOString(),
    }
    const existing = batchOrdersLocal.value[key] ?? []
    if (existing.some(o => o.id === order.id)) return
    batchOrdersLocal.value = {
        ...batchOrdersLocal.value,
        [key]: [...existing, entry],
    }
}

function dropFromBatchOrders(orderId) {
    if (!activeBatch.value) return
    const batchId = activeBatch.value.id
    const key = batchOrdersLocal.value[batchId] ? batchId : String(batchId)
    const existing = batchOrdersLocal.value[key] ?? []
    batchOrdersLocal.value = {
        ...batchOrdersLocal.value,
        [key]: existing.filter(o => o.id !== orderId),
    }
}

async function removeFromBatch(order) {
    if (readOnly.value || !activeBatch.value) return
    removingId.value = order.id
    removeError.value = ''

    try {
        const resp = await apiFetch(`/belpost/batches/${activeBatch.value.id}/items/${order.id}/remove`, 'POST')
        const data = await resp.json()

        if (data.success) {
            // Forget the old processing result (track, warning): the order is back in the queue and must be processable again
            const { [order.id]: _removed, ...restResults } = results.value
            results.value = restResults
            dropFromBatchOrders(order.id)
            Inertia.reload({ only: ['eligibleOrders', 'batchOrders'], preserveScroll: true })
        } else {
            removeError.value = data.message ?? 'Ошибка'
        }
    } catch (e) {
        removeError.value = e.message
    } finally {
        removingId.value = null
    }
}

function goToOrder(id) {
    Inertia.visit(`/orders/${id}`)
}
function formatDate(value) {
    if (!value) return '—'
    const d = new Date(value)
    return d.toLocaleDateString('ru-RU', { day: '2-digit', month: '2-digit', year: '2-digit', hour: '2-digit', minute: '2-digit' })
}

function formatAddress(order) {
    const parts = [order.city, order.street, order.building].filter(Boolean)
    return parts.join(', ') || '—'
}

function errorLabel(code) {
    const map = {
        address_not_found: '⚠ Адрес не найден',
        address_mismatch:  '⚠ Адрес не совпал',
        api_error:         '✕ Ошибка API',
        invalid_response:  '✕ Неверный ответ',
        exception:         '✕ Исключение',
    }
    return map[code] ?? code
}

function labelSizeDisplay(size) {
    return (size ?? '').replace('x', '×')
}

function commitBadgeClass(batch) {
    return batch.belpost_committed
        ? 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200'
        : 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300'
}

function commitBadgeLabel(batch) {
    return batch.belpost_committed ? 'Сформирована' : 'Черновик'
}

function badgeClass(status) {
    return {
        'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300':         status === 'draft',
        'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200':     status === 'committed',
    }
}

function badgeLabel(status) {
    const labels = {
        draft:     'Черновик',
        committed: 'Сформирована',
    }
    return labels[status] ?? status
}
</script>

<style scoped>
.card-title {
    @apply section-title mb-3;
}
.btn-xs {
    @apply text-xs px-2 py-1;
}
</style>
