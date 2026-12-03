<template>
    <AppLayout>
        <template #header>
            <PageHeader>
                <template #title>
                    <h1 class="page-title">Финансы</h1>
                </template>
            </PageHeader>
        </template>

        <!-- Filters -->
        <div class="card py-3 mb-4">
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex items-center gap-1">
                    <button class="btn-secondary btn-sm touch-target" title="Назад" @click="shiftPeriod(-1)">&#8249;</button>
                    <template v-if="mode === 'month'">
                        <input type="month" v-model="month" class="input py-1.5" @change="apply" />
                    </template>
                    <template v-else>
                        <input type="date" v-model="from" class="input py-1.5" @change="apply" />
                        <span class="text-muted">—</span>
                        <input type="date" v-model="to" class="input py-1.5" @change="apply" />
                    </template>
                    <button class="btn-secondary btn-sm touch-target" title="Вперёд" @click="shiftPeriod(1)">&#8250;</button>
                </div>

                <div class="flex flex-wrap items-center gap-1">
                    <button class="btn-secondary btn-sm" @click="preset('this')">Этот месяц</button>
                    <button class="btn-secondary btn-sm" @click="preset('prev')">Прошлый месяц</button>
                    <button class="btn-secondary btn-sm" @click="preset('quarter')">Квартал</button>
                    <button class="btn-secondary btn-sm" @click="preset('year')">Год</button>
                    <button class="btn-secondary btn-sm" :class="mode === 'range' ? 'ring-1 ring-indigo-500' : ''" @click="preset('range')">Свой период</button>
                </div>

                <details class="relative">
                    <summary class="btn-secondary btn-sm cursor-pointer list-none">
                        Категория<span v-if="selCats.length"> ({{ selCats.length }})</span> ▾
                    </summary>
                    <div class="absolute z-20 mt-1 w-56 card p-2 shadow-lg space-y-1">
                        <label v-for="cat in categories" :key="cat" class="flex items-center gap-2 text-sm cursor-pointer">
                            <input type="checkbox" :checked="selCats.includes(cat)" @change="toggleCat(cat)" />
                            {{ cat }}
                        </label>
                    </div>
                </details>

                <input
                    v-model="q"
                    type="search"
                    class="input py-1.5 flex-1 min-w-[160px]"
                    placeholder="Поиск по описанию…"
                    @input="onSearch"
                />

                <button v-if="hasActiveFilters" class="btn-secondary btn-sm" @click="resetFilters">
                    Сбросить ({{ activeCount }})
                </button>
            </div>
            <p v-for="err in filterErrors" :key="err" class="text-xs text-red-600 mt-2">{{ err }}</p>
        </div>

        <!-- Summary cards -->
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4 mb-6">
            <div class="card py-4">
                <p class="stat-label">Доходы</p>
                <p class="text-2xl font-bold text-green-600 dark:text-green-400 mt-1">{{ fmt(totalIncome) }}</p>
            </div>
            <div class="card py-4">
                <p class="stat-label">Расходы</p>
                <p class="text-2xl font-bold text-red-500 dark:text-red-400 mt-1">{{ fmt(totalExpenses) }}</p>
            </div>
            <div class="card py-4 col-span-2 sm:col-span-1">
                <p class="stat-label">Прибыль</p>
                <p class="text-2xl font-bold mt-1" :class="profit >= 0 ? 'text-indigo-600 dark:text-indigo-400' : 'text-red-600 dark:text-red-400'">
                    {{ fmt(profit) }}
                </p>
            </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">

            <!-- ── Expenses ── -->
            <div class="card">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="section-title">Расходы</h2>
                <button v-if="!readOnly" class="btn-primary btn-sm" @click="openExpenseModal()">+ Добавить</button>
                </div>

                <!-- Category summary -->
                <div v-if="Object.keys(byCat).length" class="mb-4 flex flex-wrap gap-2">
                    <button
                        v-for="(sum, cat) in byCat" :key="cat"
                        type="button"
                        class="text-xs rounded-full px-2 py-0.5 transition-colors"
                        :class="selCats.includes(cat)
                            ? 'bg-indigo-600 text-white'
                            : 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300 hover:bg-gray-200 dark:hover:bg-gray-600'"
                        @click="toggleCat(cat)"
                    >
                        {{ cat }}: <strong>{{ fmt(sum) }}</strong>
                    </button>
                </div>

                <div v-if="expenseList.length === 0" class="text-center py-8 text-gray-400 dark:text-gray-500 text-sm">
                    Нет расходов за выбранный период
                </div>
                <ResponsiveList v-else>
                    <template #table>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-gray-200 dark:border-gray-700 text-left">
                                        <th class="pb-2 font-medium text-muted">Дата</th>
                                        <th class="pb-2 font-medium text-muted">Категория</th>
                                        <th class="pb-2 font-medium text-muted">Описание</th>
                                        <th class="pb-2 font-medium text-muted text-right">Сумма</th>
                                        <th class="pb-2 w-8"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr v-for="exp in expenseList" :key="exp.id" class="hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                        <td class="py-2 text-muted whitespace-nowrap">{{ fmtDate(exp.date) }}</td>
                                        <td class="py-2">
                                            <span class="text-xs bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200 rounded px-1.5 py-0.5">{{ exp.category ?? '—' }}</span>
                                        </td>
                                        <td class="py-2 text-gray-600 dark:text-gray-400 max-w-[160px] truncate">{{ exp.description ?? '—' }}</td>
                                        <td class="py-2 text-right font-medium text-red-500 dark:text-red-400">{{ fmt(exp.amount) }}</td>
                                        <td class="py-2 text-right whitespace-nowrap">
                                            <template v-if="!readOnly">
                                                <button
                                                    class="text-gray-300 dark:text-gray-600 hover:text-indigo-500 dark:hover:text-indigo-400 transition-colors mr-2"
                                                    title="Редактировать"
                                                    @click="openExpenseModal(exp)"
                                                >✎</button>
                                                <button
                                                    class="text-gray-300 dark:text-gray-600 hover:text-red-500 dark:hover:text-red-400 transition-colors"
                                                    title="Удалить"
                                                    @click="deleteExpense(exp)"
                                                >✕</button>
                                            </template>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>

                    <template #cards>
                        <ListCard v-for="exp in expenseList" :key="exp.id">
                            <div class="flex items-start justify-between gap-2">
                                <span class="text-xs bg-indigo-50 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-200 rounded px-1.5 py-0.5">
                                    {{ exp.category ?? '—' }}
                                </span>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="font-medium text-red-500 dark:text-red-400">{{ fmt(exp.amount) }}</span>
                                    <template v-if="!readOnly">
                                        <button
                                            class="touch-target text-gray-300 dark:text-gray-600 hover:text-indigo-500 dark:hover:text-indigo-400 transition-colors"
                                            title="Редактировать"
                                            @click="openExpenseModal(exp)"
                                        >✎</button>
                                        <button
                                            class="touch-target ml-2 text-gray-300 dark:text-gray-600 hover:text-red-500 dark:hover:text-red-400 transition-colors"
                                            title="Удалить"
                                            @click="deleteExpense(exp)"
                                        >✕</button>
                                    </template>
                                </div>
                            </div>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400 truncate">{{ exp.description ?? '—' }}</p>
                            <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">{{ fmtDate(exp.date) }}</p>
                        </ListCard>
                    </template>
                </ResponsiveList>
            </div>

            <!-- ── Income ── -->
            <div class="card">
                <div class="flex items-center justify-between mb-4">
                    <h2 class="section-title">Доходы</h2>
                <button v-if="!readOnly" class="btn-primary btn-sm" @click="openIncomeModal()">+ Добавить</button>
                </div>

                <div v-if="incomeListData.length === 0" class="text-center py-8 text-gray-400 dark:text-gray-500 text-sm">
                    Нет доходов за выбранный период
                </div>
                <ResponsiveList v-else>
                    <template #table>
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm">
                                <thead>
                                    <tr class="border-b border-gray-200 dark:border-gray-700 text-left">
                                        <th class="pb-2 font-medium text-muted">Дата</th>
                                        <th class="pb-2 font-medium text-muted">Источник</th>
                                        <th class="pb-2 font-medium text-muted">Описание</th>
                                        <th class="pb-2 font-medium text-muted text-right">Сумма</th>
                                        <th class="pb-2 w-8"></th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                                    <tr v-for="inc in incomeListData" :key="inc.id" class="hover:bg-gray-50 dark:hover:bg-gray-700/50">
                                        <td class="py-2 text-muted whitespace-nowrap">{{ fmtDate(inc.date) }}</td>
                                        <td class="py-2">
                                            <span v-if="inc.source" class="text-xs bg-green-50 text-green-700 dark:bg-green-900/40 dark:text-green-200 rounded px-1.5 py-0.5">{{ inc.source }}</span>
                                            <span v-else class="text-gray-400 dark:text-gray-500">—</span>
                                        </td>
                                        <td class="py-2 text-gray-600 dark:text-gray-400 max-w-[160px] truncate">{{ inc.description ?? '—' }}</td>
                                        <td class="py-2 text-right font-medium text-green-600 dark:text-green-400">{{ fmt(inc.amount) }}</td>
                                        <td class="py-2 text-right whitespace-nowrap">
                                            <a v-if="inc.order_id" :href="`/orders/${inc.order_id}`" class="text-xs text-muted hover:underline">из заказа №{{ inc.order_id }}</a>
                                            <template v-else-if="!readOnly">
                                                <button
                                                    class="text-gray-300 dark:text-gray-600 hover:text-indigo-500 dark:hover:text-indigo-400 transition-colors mr-2"
                                                    title="Редактировать"
                                                    @click="openIncomeModal(inc)"
                                                >✎</button>
                                                <button
                                                    class="text-gray-300 dark:text-gray-600 hover:text-red-500 dark:hover:text-red-400 transition-colors"
                                                    title="Удалить"
                                                    @click="deleteIncome(inc)"
                                                >✕</button>
                                            </template>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </template>

                    <template #cards>
                        <ListCard v-for="inc in incomeListData" :key="inc.id">
                            <div class="flex items-start justify-between gap-2">
                                <span v-if="inc.source" class="text-xs bg-green-50 text-green-700 dark:bg-green-900/40 dark:text-green-200 rounded px-1.5 py-0.5">
                                    {{ inc.source }}
                                </span>
                                <span v-else class="text-xs text-gray-400 dark:text-gray-500">—</span>
                                <div class="flex items-center gap-2 shrink-0">
                                    <span class="font-medium text-green-600 dark:text-green-400">{{ fmt(inc.amount) }}</span>
                                    <a v-if="inc.order_id" :href="`/orders/${inc.order_id}`" class="text-xs text-muted hover:underline">из заказа №{{ inc.order_id }}</a>
                                    <template v-else-if="!readOnly">
                                        <button
                                            class="touch-target text-gray-300 dark:text-gray-600 hover:text-indigo-500 dark:hover:text-indigo-400 transition-colors"
                                            title="Редактировать"
                                            @click="openIncomeModal(inc)"
                                        >✎</button>
                                        <button
                                            class="touch-target ml-2 text-gray-300 dark:text-gray-600 hover:text-red-500 dark:hover:text-red-400 transition-colors"
                                            title="Удалить"
                                            @click="deleteIncome(inc)"
                                        >✕</button>
                                    </template>
                                </div>
                            </div>
                            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400 truncate">{{ inc.description ?? '—' }}</p>
                            <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">{{ fmtDate(inc.date) }}</p>
                        </ListCard>
                    </template>
                </ResponsiveList>
            </div>
        </div>

        <!-- ── Add Expense Modal ── -->
        <div v-if="expenseModal" class="modal-backdrop" @click.self="expenseModal = false">
            <div class="modal-box">
                <h2 class="section-title mb-4">{{ editingExpenseId ? 'Редактировать расход' : 'Добавить расход' }}</h2>
                <div class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="label">Сумма (р.)</label>
                            <input v-model.number="expForm.amount" type="number" min="0.01" step="0.01" class="input" />
                        </div>
                        <div>
                            <label class="label">Дата</label>
                            <input v-model="expForm.date" type="date" class="input" />
                        </div>
                    </div>
                    <div>
                        <label class="label">Категория</label>
                        <select v-model="expForm.category" class="input">
                            <option v-for="cat in categories" :key="cat" :value="cat">{{ cat }}</option>
                        </select>
                    </div>
                    <div>
                        <label class="label">Описание</label>
                        <input v-model="expForm.description" class="input" placeholder="Необязательно" />
                    </div>
                    <p v-if="formError" class="text-xs text-red-600">{{ formError }}</p>
                </div>
                <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 sm:gap-3 mt-5">
                    <button class="btn-secondary justify-center" @click="expenseModal = false">Отмена</button>
                    <button class="btn-primary justify-center" :disabled="saving" @click="saveExpense">
                        {{ saving ? 'Сохраняю…' : (editingExpenseId ? 'Сохранить' : 'Добавить') }}
                    </button>
                </div>
            </div>
        </div>

        <!-- ── Add Income Modal ── -->
        <div v-if="incomeModal" class="modal-backdrop" @click.self="incomeModal = false">
            <div class="modal-box">
                <h2 class="section-title mb-4">{{ editingIncomeId ? 'Редактировать доход' : 'Добавить доход' }}</h2>
                <div class="space-y-3">
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="label">Сумма (р.)</label>
                            <input v-model.number="incForm.amount" type="number" min="0.01" step="0.01" class="input" />
                        </div>
                        <div>
                            <label class="label">Дата</label>
                            <input v-model="incForm.date" type="date" class="input" />
                        </div>
                    </div>
                    <div>
                        <label class="label">Источник</label>
                        <input v-model="incForm.source" class="input" placeholder="Напр. магазин, партнёр…" />
                    </div>
                    <div>
                        <label class="label">Описание</label>
                        <input v-model="incForm.description" class="input" placeholder="Необязательно" />
                    </div>
                    <p v-if="formError" class="text-xs text-red-600">{{ formError }}</p>
                </div>
                <div class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 sm:gap-3 mt-5">
                    <button class="btn-secondary justify-center" @click="incomeModal = false">Отмена</button>
                    <button class="btn-primary justify-center" :disabled="saving" @click="saveIncome">
                        {{ saving ? 'Сохраняю…' : (editingIncomeId ? 'Сохранить' : 'Добавить') }}
                    </button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { confirmDialog } from '@/composables/useConfirm'
import { ref, computed, watch } from 'vue'
import { Inertia } from '@inertiajs/inertia'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/PageHeader.vue'
import ResponsiveList from '@/Components/ResponsiveList.vue'
import ListCard from '@/Components/ListCard.vue'
import { useSubscription } from '@/composables/useSubscription'
import { apiFetch } from '@/utils/api'

const { readOnly } = useSubscription()

// ── Props ─────────────────────────────────────────────────────────────────────
const props = defineProps({
    expenses:      { type: Array,  default: () => [] },
    incomeList:    { type: Array,  default: () => [] },
    totalExpenses: { type: Number, default: 0 },
    totalIncome:   { type: Number, default: 0 },
    profit:        { type: Number, default: 0 },
    byCategory:    { type: Object, default: () => ({}) },
    categories:    { type: Array,  default: () => [] },
    month:         { type: String, default: '' },
    filters:       { type: Object, default: () => ({}) },
    filterErrors:  { type: Array,  default: () => [] },
})

// ── State ─────────────────────────────────────────────────────────────────────
const expenseList    = ref([...props.expenses])
const incomeListData = ref([...props.incomeList])
const byCat          = ref({ ...props.byCategory })

watch(() => props.expenses,   v => { expenseList.value = [...v] })
watch(() => props.incomeList, v => { incomeListData.value = [...v] })
watch(() => props.byCategory, v => { byCat.value = { ...v } })

const mode    = ref(props.filters.mode ?? 'month')
const month   = ref(props.filters.month ?? props.month ?? '')
const from    = ref(props.filters.from ?? '')
const to      = ref(props.filters.to ?? '')
const selCats = ref([...(props.filters.categories ?? [])])
const q       = ref(props.filters.q ?? '')

const expenseModal = ref(false)
const incomeModal  = ref(false)
const saving       = ref(false)
const formError    = ref('')
const editingExpenseId = ref(null)
const editingIncomeId  = ref(null)

function ymd(d) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
function ym(d) {
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
}

const todayStr = ymd(new Date())
const expForm = ref({ amount: '', date: todayStr, category: props.categories[0] ?? '', description: '' })
const incForm = ref({ amount: '', date: todayStr, source: '', description: '' })

// ── Filters ──────────────────────────────────────────────────────────────────
const currentMonthStr = ym(new Date())
const hasActiveFilters = computed(() =>
    mode.value === 'range' || month.value !== currentMonthStr || selCats.value.length > 0 || q.value.trim() !== ''
)
const activeCount = computed(() =>
    (mode.value === 'range' || month.value !== currentMonthStr ? 1 : 0)
    + (selCats.value.length ? 1 : 0)
    + (q.value.trim() ? 1 : 0)
)

function apply() {
    const params = {}
    if (mode.value === 'range') {
        if (from.value) params.from = from.value
        if (to.value) params.to = to.value
    } else if (month.value) {
        params.month = month.value
    }
    if (selCats.value.length) params.category = selCats.value
    if (q.value.trim()) params.q = q.value.trim()
    Inertia.get('/finances', params, { preserveState: true, preserveScroll: true, replace: true })
}

function preset(kind) {
    const now = new Date()
    if (kind === 'range') {
        mode.value = 'range'
        if (!from.value) from.value = ymd(new Date(now.getFullYear(), now.getMonth(), 1))
        if (!to.value) to.value = todayStr
    } else if (kind === 'this' || kind === 'prev') {
        mode.value = 'month'
        month.value = ym(kind === 'this' ? now : new Date(now.getFullYear(), now.getMonth() - 1, 1))
    } else if (kind === 'quarter') {
        const qs = Math.floor(now.getMonth() / 3) * 3
        mode.value = 'range'
        from.value = ymd(new Date(now.getFullYear(), qs, 1))
        to.value = ymd(new Date(now.getFullYear(), qs + 3, 0))
    } else if (kind === 'year') {
        mode.value = 'range'
        from.value = `${now.getFullYear()}-01-01`
        to.value = `${now.getFullYear()}-12-31`
    }
    apply()
}

function shiftPeriod(dir) {
    if (mode.value === 'month') {
        const [y, m] = month.value.split('-').map(Number)
        month.value = ym(new Date(y, m - 1 + dir, 1))
    } else {
        if (!from.value || !to.value) return
        const f = new Date(from.value + 'T00:00:00')
        const t = new Date(to.value + 'T00:00:00')
        const days = Math.round((t - f) / 86400000) + 1
        f.setDate(f.getDate() + dir * days)
        t.setDate(t.getDate() + dir * days)
        from.value = ymd(f)
        to.value = ymd(t)
    }
    apply()
}

function toggleCat(cat) {
    selCats.value = selCats.value.includes(cat)
        ? selCats.value.filter(c => c !== cat)
        : [...selCats.value, cat]
    apply()
}

let searchTimer = null
function onSearch() {
    clearTimeout(searchTimer)
    searchTimer = setTimeout(apply, 400)
}

function resetFilters() {
    mode.value = 'month'
    month.value = currentMonthStr
    from.value = ''
    to.value = ''
    selCats.value = []
    q.value = ''
    apply()
}

// ── Expense CRUD ──────────────────────────────────────────────────────────────
function openExpenseModal(exp = null) {
    editingExpenseId.value = exp?.id ?? null
    expForm.value = exp
        ? {
            amount: Number(exp.amount),
            date: String(exp.date).slice(0, 10),
            category: exp.category ?? props.categories[0] ?? '',
            description: exp.description ?? '',
        }
        : { amount: '', date: todayStr, category: props.categories[0] ?? '', description: '' }
    formError.value = ''
    expenseModal.value = true
}

async function saveExpense() {
    formError.value = ''
    if (!expForm.value.amount || expForm.value.amount <= 0) {
        formError.value = 'Введите сумму'
        return
    }
    saving.value = true
    try {
        const id = editingExpenseId.value
        const resp = await apiFetch(id ? `/finances/expenses/${id}` : '/finances/expenses', id ? 'PUT' : 'POST', expForm.value)
        const data = await resp.json()
        if (data.success) {
            expenseModal.value = false
            editingExpenseId.value = null
            apply()
        } else {
            formError.value = data.message ?? 'Ошибка'
        }
    } finally {
        saving.value = false
    }
}

async function deleteExpense(exp) {
    if (!(await confirmDialog({ title: 'Удалить расход?', confirmText: 'Удалить', danger: true }))) return
    const resp = await apiFetch(`/finances/expenses/${exp.id}`, 'DELETE')
    const data = await resp.json()
    if (data.success) apply()
}

// ── Income CRUD ────────────────────────────────────────────────────────────────
function openIncomeModal(inc = null) {
    editingIncomeId.value = inc?.id ?? null
    incForm.value = inc
        ? {
            amount: Number(inc.amount),
            date: String(inc.date).slice(0, 10),
            source: inc.source ?? '',
            description: inc.description ?? '',
        }
        : { amount: '', date: todayStr, source: '', description: '' }
    formError.value = ''
    incomeModal.value = true
}

async function saveIncome() {
    formError.value = ''
    if (!incForm.value.amount || incForm.value.amount <= 0) {
        formError.value = 'Введите сумму'
        return
    }
    saving.value = true
    try {
        const id = editingIncomeId.value
        const resp = await apiFetch(id ? `/finances/income/${id}` : '/finances/income', id ? 'PUT' : 'POST', incForm.value)
        const data = await resp.json()
        if (data.success) {
            incomeModal.value = false
            editingIncomeId.value = null
            apply()
        } else {
            formError.value = data.message ?? 'Ошибка'
        }
    } finally {
        saving.value = false
    }
}

async function deleteIncome(inc) {
    if (!(await confirmDialog({ title: 'Удалить запись о доходе?', confirmText: 'Удалить', danger: true }))) return
    const resp = await apiFetch(`/finances/income/${inc.id}`, 'DELETE')
    const data = await resp.json()
    if (data.success) apply()
}

// ── Helpers ───────────────────────────────────────────────────────────────────
function fmt(value) {
    return Number(value ?? 0).toLocaleString('ru-RU', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
}

function fmtDate(dateStr) {
    if (!dateStr) return '—'
    const [, m, d] = String(dateStr).slice(0, 10).split('-')
    return `${d}.${m}`
}
</script>

<style scoped>
.modal-backdrop {
    @apply fixed inset-0 bg-black/40 dark:bg-black/60 flex items-center justify-center z-50 p-4;
}
</style>
