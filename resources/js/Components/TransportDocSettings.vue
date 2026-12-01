<template>
    <form class="space-y-6" @submit.prevent="save">
        <div
            v-for="doc in docs"
            :id="'settings-' + doc.key"
            :key="doc.key"
            class="card scroll-mt-28"
        >
            <button
                type="button"
                class="w-full flex items-center justify-between text-left"
                :aria-expanded="openSection === doc.key"
                @click="$emit('toggle', doc.key)"
            >
                <h2 class="section-title">{{ doc.title }}</h2>
                <span class="text-muted text-sm">{{ openSection === doc.key ? '▾' : '▸' }}</span>
            </button>

            <div
                v-show="openSection === doc.key"
                class="space-y-4 mt-4 pt-4 border-t border-gray-100 dark:border-gray-700"
            >
                <p class="text-sm text-muted">{{ doc.hint }}</p>

                <div v-for="f in fieldsFor(doc.key)" :key="f.k" class="setting-row">
                    <label class="label mb-1" :for="doc.key + '-' + f.k">{{ f.label }}</label>

                    <select
                        v-if="f.type === 'vat'"
                        :id="doc.key + '-' + f.k"
                        v-model="form[doc.key][f.k]"
                        class="input w-full max-w-xs"
                        :disabled="!canEdit || readOnly"
                    >
                        <option v-for="o in VAT_OPTIONS" :key="o[0]" :value="o[0]">{{ o[1] }}</option>
                    </select>

                    <input
                        v-else
                        :id="doc.key + '-' + f.k"
                        v-model="form[doc.key][f.k]"
                        :type="f.type === 'number' ? 'number' : 'text'"
                        :step="f.type === 'number' ? 'any' : undefined"
                        :min="f.min"
                        :max="f.max"
                        class="input w-full"
                        :class="f.type === 'number' ? 'max-w-xs' : ''"
                        :placeholder="f.ph || ''"
                        :disabled="!canEdit || readOnly"
                        autocomplete="off"
                    />

                    <p v-if="f.hint" class="text-xs text-muted mt-1">{{ f.hint }}</p>
                    <p v-if="errorFor(doc.key, f.k)" class="text-xs text-red-600 dark:text-red-400 mt-1">
                        {{ errorFor(doc.key, f.k) }}
                    </p>
                </div>

                <div class="rounded-md border border-gray-200 dark:border-gray-700 p-3 space-y-2">
                    <p class="text-sm font-medium">Проверка совмещения с бланком</p>
                    <p class="text-xs text-muted">
                        Распечатайте образец на обычном листе формата A4 (масштаб 100%, без полей) и приложите к бланку
                        на просвет. Подберите сдвиг и растяжение выше, сохраните и повторите.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <a
                            class="btn-secondary btn-sm"
                            :href="`/transport-docs/sample.pdf?type=${doc.key}&frames=1`"
                            target="_blank"
                            rel="noopener"
                        >Образец с рамками полей</a>
                        <a
                            class="btn-secondary btn-sm"
                            :href="`/transport-docs/sample.pdf?type=${doc.key}`"
                            target="_blank"
                            rel="noopener"
                        >Образец (как на бланк)</a>
                        <button
                            v-if="doc.key === 'ttn' && canEdit"
                            type="button"
                            class="btn-secondary btn-sm"
                            @click="copyFromTn"
                        >Скопировать данные из ТН</button>
                    </div>
                </div>
            </div>
        </div>

        <div v-if="canEdit" class="flex justify-end gap-3">
            <button type="submit" class="btn-primary" :disabled="saving || readOnly">
                {{ saving ? 'Сохраняю…' : 'Сохранить ТН и ТТН' }}
            </button>
        </div>
    </form>
</template>

<script setup>
import { reactive, ref, computed } from 'vue'
import { Inertia } from '@inertiajs/inertia'
import { usePage } from '@inertiajs/inertia-vue3'

const props = defineProps({
    values:      { type: Object, required: true },
    canEdit:     { type: Boolean, default: false },
    readOnly:    { type: Boolean, default: false },
    openSection: { type: String, default: null },
})
defineEmits(['toggle'])

const page = usePage()
const saving = ref(false)

const VAT_OPTIONS = [
    ['none', 'Без НДС'], ['0', '0%'], ['10', '10%'], ['20', '20%'], ['25', '25%'],
]

const docs = [
    {
        key: 'tn',
        title: 'ТН (товарная накладная)',
        hint: 'Постоянные данные для печати ТН-2 на бланке. Печатается 2 экземпляра.',
    },
    {
        key: 'ttn',
        title: 'ТТН (товарно-транспортная накладная)',
        hint: 'Постоянные данные для печати ТТН-1 на бланке. Печатается 4 экземпляра. Автомобиль, водитель и т. п. можно изменить в окне перед печатью.',
    },
]

const COMMON = [
    { k: 'shipper_name', label: 'Грузоотправитель — наименование', ph: 'ООО «Ромашка»' },
    { k: 'shipper_address', label: 'Грузоотправитель — адрес', ph: '230000, г. Гродно, ул. Мира, 1' },
    { k: 'shipper_unp', label: 'УНП грузоотправителя', ph: '123456789' },
    { k: 'basis', label: 'Основание отпуска', hint: 'Например: договор, номер и дата. Можно оставить пустым.' },
    { k: 'vat', label: 'Ставка НДС', type: 'vat', hint: 'Цена в заказе считается с НДС; НДС выделяется из неё.' },
    { k: 'unit', label: 'Единица измерения', ph: 'шт.' },
    { k: 'release_by', label: 'Отпуск разрешил', hint: 'Должность и ФИО.' },
]

const TN_ONLY = [
    { k: 'handed_by', label: 'Сдал грузоотправитель', hint: 'Должность и ФИО.' },
    { k: 'docs_attached', label: 'С товаром переданы документы' },
]

const TTN_ONLY = [
    { k: 'payer', label: 'Заказчик перевозки (плательщик)', hint: 'Наименование, адрес.' },
    { k: 'payer_unp', label: 'УНП плательщика' },
    { k: 'car', label: 'Автомобиль', hint: 'Марка, регистрационный знак.' },
    { k: 'trailer', label: 'Прицеп', hint: 'Марка, регистрационный знак.' },
    { k: 'driver', label: 'Водитель', hint: 'Фамилия и инициалы.' },
    { k: 'waybill', label: 'К путевому листу №' },
    { k: 'load_point', label: 'Пункт погрузки', hint: 'Адрес.' },
    { k: 'unload_point', label: 'Пункт разгрузки', hint: 'Адрес.' },
]

const CALIBRATION = [
    { k: 'appendix_sheets', label: 'Листов «Приложение» на один экземпляр', type: 'number', min: 0, max: 20,
      hint: 'Сколько листов приложения хватает при большом числе позиций (ТН: 3 строки на листе, ТТН: 1 строка). Печатается столько листов, сколько нужно заказу; если не хватает — заказ не печатается.' },
    { k: 'dx', label: 'Сдвиг по горизонтали, мм', type: 'number', min: -30, max: 30, hint: 'Положительное значение сдвигает печать вправо.' },
    { k: 'dy', label: 'Сдвиг по вертикали, мм', type: 'number', min: -30, max: 30, hint: 'Положительное значение сдвигает печать вниз.' },
    { k: 'xscale', label: 'Растяжение по горизонтали, %', type: 'number', min: 80, max: 120, hint: '100 — как в исходном файле. Подбирается по тестовой печати.' },
    { k: 'scale', label: 'Масштаб, %', type: 'number', min: 50, max: 120, hint: 'Пусто — по исходному файлу (ТН 100%, ТТН подгоняется под страницу).' },
]

function fieldsFor(doc) {
    return [...COMMON, ...(doc === 'ttn' ? TTN_ONLY : TN_ONLY), ...CALIBRATION]
}

const form = reactive({
    tn:  { ...props.values.tn },
    ttn: { ...props.values.ttn },
})

function errorFor(doc, field) {
    return page.props.value.errors?.[`${doc}.${field}`] || ''
}

function copyFromTn() {
    for (const f of ['shipper_name', 'shipper_address', 'shipper_unp', 'basis', 'vat', 'unit', 'release_by']) {
        form.ttn[f] = form.tn[f]
    }
}

function save() {
    if (!props.canEdit || props.readOnly || saving.value) return
    saving.value = true
    Inertia.post('/settings/transport-docs', { tn: form.tn, ttn: form.ttn }, {
        preserveScroll: true,
        preserveState: true,
        onFinish: () => { saving.value = false },
    })
}
</script>
