<template>
    <div v-if="open" class="modal-backdrop" @click.self="close">
        <div class="modal-box max-w-xl w-full">
            <h2 class="section-title mb-1">Печать {{ title }}</h2>
            <p class="text-sm text-muted mb-4">
                {{ copies }} {{ copiesWord }} на каждый заказ, экземпляры идут подряд. Печатайте на бланках строгой отчётности
                в масштабе 100%, без полей.
            </p>

            <p v-if="loading" class="text-sm text-muted">Проверяю заказы…</p>

            <template v-else>
                <div
                    v-if="loadError"
                    class="mb-4 rounded-md border border-red-200 dark:border-red-800 bg-red-50 dark:bg-red-900/30 px-3 py-2 text-sm text-red-800 dark:text-red-200"
                >
                    {{ loadError }}
                </div>

                <div
                    v-if="result && result.errors.length"
                    class="mb-4 rounded-md border border-red-200 dark:border-red-800 bg-red-50 dark:bg-red-900/30 px-3 py-2 text-sm text-red-800 dark:text-red-200 space-y-1"
                >
                    <p v-for="e in result.errors" :key="e">{{ e }}</p>
                    <p v-if="canSettings">
                        <Link href="/settings#settings-tn" class="underline font-medium" @click="close">Открыть настройки ТН/ТТН</Link>
                    </p>
                </div>

                <template v-if="result && !result.errors.length">
                    <p class="text-sm mb-3">
                        К печати: <strong>{{ result.orders.length }}</strong>
                        <span v-if="result.problems.length"> · пропущено: <strong>{{ result.problems.length }}</strong></span>
                    </p>

                    <div v-if="result.problems.length" class="mb-4 text-sm">
                        <p class="font-medium text-red-700 dark:text-red-300 mb-1">Не будут напечатаны:</p>
                        <ul class="list-disc ml-5 space-y-0.5 max-h-32 overflow-y-auto">
                            <li v-for="p in result.problems" :key="p.id">
                                <strong>{{ p.label }}</strong> — {{ p.reasons.join(' ') }}
                            </li>
                        </ul>
                    </div>

                    <div v-if="result.warnings.length" class="mb-4 text-sm text-amber-800 dark:text-amber-200 space-y-0.5">
                        <p v-for="(w, i) in result.warnings" :key="i">⚠ {{ w.text }}</p>
                    </div>

                    <div v-if="alreadyPrinted.length" class="mb-4 rounded-md border border-amber-300 dark:border-amber-700 bg-amber-50 dark:bg-amber-900/30 px-3 py-2 text-sm">
                        <p class="font-medium text-amber-900 dark:text-amber-200 mb-1">
                            {{ title }} по этим заказам уже печатались:
                        </p>
                        <ul class="list-disc ml-5 max-h-28 overflow-y-auto">
                            <li v-for="o in alreadyPrinted" :key="o.id">
                                {{ o.label }} — {{ o.printed.at }}<span v-if="o.printed.by">, {{ o.printed.by }}</span>
                            </li>
                        </ul>
                        <label class="flex items-center gap-2 mt-2">
                            <input v-model="confirmReprint" type="checkbox" />
                            <span>Печатаю повторно (расходуются новые бланки)</span>
                        </label>
                    </div>

                    <div v-if="type === 'ttn' && result.orders.length" class="mb-4 grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="label mb-1">Автомобиль</label>
                            <input v-model="fields.car" class="input w-full" placeholder="марка, рег. знак" />
                        </div>
                        <div>
                            <label class="label mb-1">Прицеп</label>
                            <input v-model="fields.trailer" class="input w-full" placeholder="марка, рег. знак" />
                        </div>
                        <div>
                            <label class="label mb-1">Водитель</label>
                            <input v-model="fields.driver" class="input w-full" placeholder="фамилия и инициалы" />
                        </div>
                        <div>
                            <label class="label mb-1">К путевому листу №</label>
                            <input v-model="fields.waybill" class="input w-full" />
                        </div>
                        <div>
                            <label class="label mb-1">Грузовых мест на заказ</label>
                            <input v-model.number="fields.places" type="number" min="1" class="input w-full" />
                        </div>
                        <div>
                            <label class="label mb-1">Масса, если у товара нет веса, кг</label>
                            <input v-model="fields.weight_kg" class="input w-full" placeholder="например 2,5" />
                        </div>
                    </div>
                </template>
            </template>

            <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 mt-2">
                <button type="button" class="btn-secondary justify-center" @click="close">Закрыть</button>
                <button
                    type="button"
                    class="btn-primary justify-center"
                    :disabled="!canPrint"
                    @click="print"
                >
                    Печатать{{ result && result.orders.length ? ` (${result.orders.length})` : '' }}
                </button>
            </div>
        </div>
    </div>
</template>

<script setup>
import { ref, reactive, computed, watch } from 'vue'
import { Link, usePage } from '@inertiajs/inertia-vue3'
import { apiFetch } from '@/utils/api'

const props = defineProps({
    open: { type: Boolean, default: false },
    type: { type: String, default: 'tn' },
    ids:  { type: Array, default: () => [] },
})
const emit = defineEmits(['close'])

const page = usePage()
const canSettings = computed(() => page.props.value.auth?.user?.role === 'admin' || page.props.value.auth?.user?.role === 'manager')

const loading = ref(false)
const loadError = ref('')
const result = ref(null)
const confirmReprint = ref(false)
const fields = reactive({ car: '', trailer: '', driver: '', waybill: '', places: 1, weight_kg: '' })

const title = computed(() => (props.type === 'ttn' ? 'ТТН' : 'ТН'))
const copies = computed(() => result.value?.copies ?? (props.type === 'ttn' ? 4 : 2))
const copiesWord = computed(() => {
    const n = copies.value
    if (n % 10 === 1 && n % 100 !== 11) return 'экземпляр'
    if ([2, 3, 4].includes(n % 10) && ![12, 13, 14].includes(n % 100)) return 'экземпляра'
    return 'экземпляров'
})

const alreadyPrinted = computed(() => (result.value?.orders ?? []).filter(o => o.printed))

const canPrint = computed(() =>
    !loading.value
    && result.value
    && !result.value.errors.length
    && result.value.orders.length > 0
    && (alreadyPrinted.value.length === 0 || confirmReprint.value)
    && (props.type !== 'ttn' || Number(fields.places) >= 1)
)

async function load() {
    loading.value = true
    loadError.value = ''
    result.value = null
    confirmReprint.value = false
    try {
        const resp = await apiFetch('/transport-docs/check', 'POST', { type: props.type, ids: props.ids })
        const data = await resp.json().catch(() => ({}))
        if (!resp.ok) {
            loadError.value = data.message || 'Не удалось проверить заказы.'
            return
        }
        result.value = data
        if (props.type === 'ttn') {
            fields.car = data.defaults?.car ?? ''
            fields.trailer = data.defaults?.trailer ?? ''
            fields.driver = data.defaults?.driver ?? ''
            fields.waybill = data.defaults?.waybill ?? ''
            fields.places = data.defaults?.places ?? 1
            fields.weight_kg = ''
        }
    } catch (e) {
        loadError.value = 'Не удалось проверить заказы.'
    } finally {
        loading.value = false
    }
}

watch(() => props.open, (v) => { if (v) load() }, { immediate: true })

function print() {
    if (!canPrint.value) return
    const q = new URLSearchParams()
    q.set('type', props.type)
    q.set('ids', result.value.orders.map(o => o.id).join(','))
    if (props.type === 'ttn') {
        for (const k of ['car', 'trailer', 'driver', 'waybill', 'weight_kg']) {
            q.set(k, fields[k] ?? '')
        }
        q.set('places', String(fields.places || 1))
    }
    window.open('/transport-docs/print.pdf?' + q.toString(), '_blank', 'noopener')
    close()
}

function close() {
    emit('close')
}
</script>
