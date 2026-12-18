<template>
    <AppLayout>
        <template #header>
            <PageHeader>
                <template #title>
                    <div class="flex items-center gap-3 flex-wrap">
                        <button class="btn-secondary btn-sm shrink-0" @click="back">← Назад</button>
                        <h1 class="page-title">
                            Заказ #{{ order.id }}
                            <span v-if="order.external_id" class="text-sm font-normal text-gray-400 dark:text-gray-500">
                                ({{ order.external_id }})
                            </span>
                        </h1>
                        <OrderStatusBadge :status="order.status" />
                        <span
                            v-if="updatedByCallCenter"
                            class="text-xs font-medium text-indigo-700 dark:text-indigo-300 bg-indigo-50 dark:bg-indigo-900/30 px-2 py-0.5 rounded-full"
                        >
                            Обновлено колл-центром
                        </span>
                        <span v-if="isCallCenter && order.tenant?.name" class="text-sm text-muted">
                            {{ order.tenant.name }}
                        </span>
                    </div>
                </template>
                <template #actions>
                    <button
                        v-if="isAdmin && !readOnly && !isCallCenter && orderIsDeletable"
                        type="button"
                        class="text-red-500 hover:text-red-700 p-2 touch-target"
                        title="Удалить заказ"
                        @click="deleteModalOpen = true"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                        </svg>
                    </button>
                    <template v-if="canPrintDocs && !editing">
                        <button type="button" class="btn-secondary" title="Товарная накладная, 2 экземпляра" @click="openDocs('tn')">Печать ТН</button>
                        <button type="button" class="btn-secondary" title="Товарно-транспортная накладная, 4 экземпляра" @click="openDocs('ttn')">Печать ТТН</button>
                    </template>
                    <button v-if="!editing && !readOnly" class="btn-secondary" @click="startEdit">Редактировать</button>
                    <template v-else>
                        <button class="btn-secondary" @click="cancelEdit">Отмена</button>
                        <button class="btn-primary" :disabled="form.processing || readOnly" @click="saveEdit">
                            {{ form.processing ? 'Сохраняю…' : 'Сохранить' }}
                        </button>
                    </template>
                </template>
            </PageHeader>
        </template>

        <FormAlert v-if="editing && formAlert" :message="formAlert" class="mb-4" />

        <CustomerPrefillNotice :prefill="customerPrefill" :order-id="order.id" />

        <SrPushStatus v-if="!isCallCenter && srPush" :order-id="order.id" :info="srPush" />

        <div v-if="canPrintDocs && docHistory.length" class="mb-4 text-sm text-muted">
            <span v-for="(h, i) in docHistory" :key="i" class="mr-4">
                {{ h.label }} напечатана {{ h.at }}<span v-if="h.by">, {{ h.by }}</span> ({{ h.copies }} экз.)
            </span>
        </div>

        <TransportDocPrintModal
            v-if="canPrintDocs"
            :open="docsModal.open"
            :type="docsModal.type"
            :ids="[order.id]"
            @close="closeDocs"
        />

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
            <!-- Left: Main info -->
            <div class="lg:col-span-2 space-y-6">
                <!-- Customer info -->
                <div class="card">
                    <h2 class="section-title mb-4 flex items-center gap-2">
                        <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"/>
                        </svg>
                        Клиент
                    </h2>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label class="label">ФИО</label>
                            <div v-if="!editing" class="mt-1 flex items-center gap-2 flex-wrap">
                                <span class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ order.full_name }}</span>
                                <span
                                    v-if="!isFullNameComplete(order.full_name)"
                                    class="inline-flex items-center text-xs font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/30 px-2 py-0.5 rounded-full"
                                >
                                    ФИО неполное
                                </span>
                            </div>
                            <template v-else>
                                <input
                                    v-model="form.full_name"
                                    type="text"
                                    class="w-full mt-1"
                                    :class="{ 'border-red-400 focus:ring-red-300': fieldErrors.full_name }"
                                    placeholder="Иванов Иван"
                                />
                                <p class="mt-1 text-xs text-gray-400 dark:text-gray-500">
                                    Обязательно введите Фамилию и Имя, отчество необязательно.
                                </p>
                            </template>
                        </div>
                        <div>
                            <label class="label">Телефон</label>
                            <div v-if="!editing" class="mt-1 flex items-center gap-2 flex-wrap">
                                <a :href="`tel:${order.phone}`" class="text-sm text-indigo-600 hover:underline dark:text-indigo-400">
                                    {{ formatPhone(order.phone) || order.phone || '—' }}
                                </a>
                                <a
                                    v-if="order.is_phone_duplicate && order.duplicate_of_order_id"
                                    :href="`/orders/${order.duplicate_of_order_id}`"
                                    class="inline-flex items-center text-xs font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/30 px-2 py-0.5 rounded-full hover:underline"
                                    title="Есть другая активная заявка с этим номером"
                                >
                                    Дубль
                                </a>
                                <span
                                    v-else-if="order.is_phone_duplicate"
                                    class="inline-flex items-center text-xs font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/30 px-2 py-0.5 rounded-full"
                                >
                                    Дубль
                                </span>
                            </div>
                            <input
                                v-else
                                v-model="form.phone"
                                type="tel"
                                class="w-full mt-1"
                                :class="{ 'border-red-400 focus:ring-red-300': fieldErrors.phone }"
                                placeholder="375291234567"
                            />
                        </div>
                        <div>
                            <label class="label">Источник</label>
                            <div class="mt-1 text-sm text-muted capitalize">{{ order.source ?? '—' }}</div>
                        </div>
                        <div>
                            <label class="label">Дата создания</label>
                            <div class="mt-1 text-sm text-muted">{{ formatDate(order.created_at) }}</div>
                        </div>
                    </div>
                </div>

                <!-- Customer base: history warnings + lookup for a changed phone -->
                <CustomerLookupNotice
                    :info="lookup.info.value"
                    :delivery-types="deliveryTypes"
                    :applied="appliedFields"
                    :can-apply="editing"
                    @apply="applyLookup"
                />

                <!-- Notes -->
                <div class="card">
                    <h2 class="section-title mb-4 flex items-center gap-2">
                        <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                        </svg>
                        Заметки
                    </h2>

                    <div v-if="!editing" class="space-y-4">
                        <div>
                            <label class="label">Комментарий</label>
                            <p class="mt-1 text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap">{{ order.comment || '—' }}</p>
                        </div>
                        <div>
                            <label class="label">Апсейл</label>
                            <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ order.upsell || '—' }}</p>
                        </div>
                        <div>
                            <label class="label">Кроссейл</label>
                            <p class="mt-1 text-sm text-gray-800 dark:text-gray-200">{{ order.cross_sell || '—' }}</p>
                        </div>
                        <div v-if="order.sms_log" class="pt-3 border-t border-gray-200 dark:border-gray-700">
                            <label class="label text-gray-400 dark:text-gray-500">SMS-события</label>
                            <p class="mt-1 text-xs text-gray-400 dark:text-gray-500 whitespace-pre-wrap">{{ order.sms_log }}</p>
                        </div>
                    </div>

                    <div v-else class="space-y-4">
                        <div>
                            <label class="label">Комментарий</label>
                            <textarea
                                v-model="form.comment"
                                rows="2"
                                class="w-full mt-1 resize-none"
                                placeholder="Заметки, пожелания клиента…"
                            />
                        </div>
                        <div>
                            <label class="label">Апсейл</label>
                            <input
                                v-model="form.upsell"
                                type="text"
                                class="w-full mt-1"
                                placeholder="Предложение доп. товара"
                            />
                        </div>
                        <div>
                            <label class="label">Кроссейл</label>
                            <input
                                v-model="form.cross_sell"
                                type="text"
                                class="w-full mt-1"
                                placeholder="Сопутствующий товар"
                            />
                        </div>
                        <div v-if="order.sms_log" class="pt-3 border-t border-gray-200 dark:border-gray-700">
                            <label class="label text-gray-400 dark:text-gray-500">SMS-события</label>
                            <p class="mt-1 text-xs text-gray-400 dark:text-gray-500 whitespace-pre-wrap">{{ order.sms_log }}</p>
                        </div>
                    </div>
                </div>

                <!-- Address -->
                <div class="card">
                    <h2 class="section-title mb-4 flex items-center gap-2">
                        <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17.657 16.657L13.414 20.9a1.998 1.998 0 01-2.827 0l-4.244-4.243a8 8 0 1111.314 0z"/>
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 11a3 3 0 11-6 0 3 3 0 016 0z"/>
                        </svg>
                        Адрес
                        <span
                            v-if="order.delivery_type === 'belpost' && order.belpost_address_id"
                            class="inline-flex items-center gap-1 ml-1 text-xs font-normal text-green-600 dark:text-green-200 bg-green-50 dark:bg-green-900/30 px-2 py-0.5 rounded-full"
                        >
                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                            </svg>
                            Белпочта
                        </span>
                        <span
                            v-else-if="order.delivery_type === 'europochta' && order.ops_id"
                            class="inline-flex items-center gap-1 ml-1 text-xs font-normal text-indigo-700 dark:text-indigo-300 bg-indigo-50 dark:bg-indigo-900/30 px-2 py-0.5 rounded-full"
                        >
                            ОПС №{{ order.ops_id }}
                        </span>
                    </h2>

                    <!-- View mode: structured display -->
                    <div v-if="!editing" class="text-sm text-body space-y-0.5">
                        <span
                            v-if="order.poste_restante"
                            class="inline-flex items-center text-xs font-medium text-indigo-700 dark:text-indigo-300 bg-indigo-50 dark:bg-indigo-900/30 px-2 py-0.5 rounded-full mb-1"
                        >
                            До востребования
                        </span>
                        <template v-if="fullAddress">
                            <div v-if="order.city" class="text-gray-800 dark:text-gray-200">{{ order.city }}</div>
                            <div v-if="order.street" class="text-gray-600 dark:text-gray-400">{{ order.street }}</div>
                            <div v-if="order.building || order.housing || order.apartment" class="text-gray-600 dark:text-gray-400">
                                <span v-if="order.building">Дом {{ order.building }}</span>
                                <span v-if="order.housing"> · корп. {{ order.housing }}</span>
                                <span v-if="order.apartment"> · кв. {{ order.apartment }}</span>
                            </div>
                        </template>
                        <div
                            v-if="order.delivery_type === 'europochta' && order.ops_id"
                            class="text-gray-600 dark:text-gray-400"
                        >
                            ОПС получателя №{{ order.ops_id }}
                        </div>
                        <span v-else-if="!fullAddress && !order.poste_restante" class="text-gray-400 dark:text-gray-500">—</span>
                        <div
                            v-if="order.delivery_type === 'europochta' && (order.europochta_store_start_label || order.europochta_store_start_id)"
                            class="text-gray-600 dark:text-gray-400"
                        >
                            ОПС отправки: {{ order.europochta_store_start_label || ('ОПС ' + order.europochta_store_start_id) }}
                        </div>
                    </div>

                    <!-- Edit mode: belpost → picker, new EP → OPS picker, others → plain fields -->
                    <div v-else>
                        <!-- Belpost: inline picker -->
                        <template v-if="order.delivery_type === 'belpost'">
                            <label class="flex items-center gap-2 mb-3 cursor-pointer">
                                <input
                                    v-model="form.poste_restante"
                                    type="checkbox"
                                    class="h-4 w-4 rounded border-gray-300 dark:border-gray-600 text-indigo-600 dark:bg-gray-700"
                                />
                                <span class="text-sm text-gray-700 dark:text-gray-300">До востребования</span>
                            </label>
                            <AddressInlinePicker
                                ref="pickerRef"
                                v-model:city="form.city"
                                v-model:street="form.street"
                                v-model:building="form.building"
                                v-model:belpostAddressId="form.belpost_address_id"
                                :initial-query="pickerInitialQuery"
                                :poste-restante="form.poste_restante"
                            />
                            <!-- Housing + apartment remain plain inputs -->
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-3">
                                <div>
                                    <label class="label">Корпус</label>
                                    <input v-model="form.housing" type="text" class="w-full mt-1" />
                                </div>
                                <div>
                                    <label class="label">Квартира</label>
                                    <input v-model="form.apartment" type="text" class="w-full mt-1" />
                                </div>
                            </div>
                        </template>

                        <template v-else-if="useEvropostPicker">
                            <div class="space-y-4">
                                <div>
                                    <label class="label">ОПС отправки</label>
                                    <EvropostStorePicker
                                        class="mt-1"
                                        placeholder="Номер отделения или адрес (мин. 2 символа)"
                                        v-model:id="form.europochta_store_start_id"
                                        v-model:label="form.europochta_store_start_label"
                                    />
                                    <p class="text-xs text-gray-400 dark:text-gray-500 mt-1">
                                        Подставляется из настроек. Изменение действует только для этой заявки.
                                    </p>
                                </div>
                                <div>
                                    <label class="label">ОПС получателя</label>
                                    <EvropostOfficePicker
                                        v-model:city="form.city"
                                        v-model:street="form.street"
                                        v-model:building="form.building"
                                        v-model:opsId="form.ops_id"
                                        v-model:europochtaStoreId="form.europochta_store_id"
                                    />
                                </div>
                            </div>
                        </template>

                        <!-- Non-belpost / legacy EP: plain text fields -->
                        <div v-else class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                            <div class="sm:col-span-3">
                                <label class="label">Город</label>
                                <input v-model="form.city" type="text" class="w-full mt-1" placeholder="Минск" />
                            </div>
                            <div class="sm:col-span-2">
                                <label class="label">Улица</label>
                                <input v-model="form.street" type="text" class="w-full mt-1" />
                            </div>
                            <div>
                                <label class="label">Дом</label>
                                <input v-model="form.building" type="text" class="w-full mt-1" />
                            </div>
                            <div>
                                <label class="label">Корпус</label>
                                <input v-model="form.housing" type="text" class="w-full mt-1" />
                            </div>
                            <div>
                                <label class="label">Квартира</label>
                                <input v-model="form.apartment" type="text" class="w-full mt-1" />
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Goods -->
                <div class="card">
                    <h2 class="section-title mb-4 flex items-center gap-2">
                        <svg class="w-4 h-4 text-muted" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
                        </svg>
                        Товары
                    </h2>

                    <div v-if="!editing">
                        <table class="w-full text-sm">
                            <thead>
                                <tr class="border-b border-gray-200 dark:border-gray-700">
                                    <th class="text-left py-2 font-medium text-gray-600 dark:text-gray-400">Товар</th>
                                    <th class="text-right py-2 font-medium text-gray-600 dark:text-gray-400 w-20">Кол-во</th>
                                    <th class="text-right py-2 font-medium text-gray-600 dark:text-gray-400 w-28">Цена, руб.</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(good, i) in order.goods" :key="i" class="border-b border-gray-100 dark:border-gray-700">
                                    <td class="py-2 text-gray-800 dark:text-gray-200">
                                        <span class="inline-flex items-center gap-2 flex-wrap">
                                            {{ good }}
                                            <span
                                                v-if="variationLabel(i)"
                                                class="inline-flex items-center text-xs font-medium text-indigo-700 dark:text-indigo-300 bg-indigo-50 dark:bg-indigo-900/30 px-2 py-0.5 rounded-full"
                                            >
                                                {{ variationLabel(i) }}
                                            </span>
                                            <a
                                                v-if="productLinks[good]"
                                                :href="productLinks[good]"
                                                target="_blank"
                                                rel="noopener"
                                                :title="productLinks[good]"
                                                class="text-xs text-indigo-600 hover:underline inline-flex items-center gap-1 dark:text-indigo-400"
                                            >
                                                <svg class="w-3.5 h-3.5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.5 6H5.25A2.25 2.25 0 003 8.25v10.5A2.25 2.25 0 005.25 21h10.5A2.25 2.25 0 0018 18.75V10.5M21 3l-9 9m0 0h5.25M12 12V3"/>
                                                </svg>
                                                {{ truncateLinkDisplay(productLinks[good]) }}
                                            </a>
                                            <span
                                                v-if="isUnknownGood(good)"
                                                class="inline-flex items-center text-xs font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/30 px-2 py-0.5 rounded-full"
                                            >
                                                Не на складе
                                            </span>
                                        </span>
                                    </td>
                                    <td class="py-2 text-right text-gray-600 dark:text-gray-400">{{ order.quantities?.[i] ?? 1 }}</td>
                                    <td class="py-2 text-right text-gray-600 dark:text-gray-400">{{ formatPrice(order.prices?.[i]) }}</td>
                                </tr>
                                <tr v-if="!order.goods?.length">
                                    <td colspan="3" class="py-4 text-center text-gray-400 dark:text-gray-500">Нет товаров</td>
                                </tr>
                                <tr v-if="order.goods?.length" class="font-semibold">
                                    <td colspan="2" class="pt-3 text-right text-gray-700 dark:text-gray-300">Итого:</td>
                                    <td class="pt-3 text-right text-gray-900 dark:text-gray-100">{{ formatPrice(totalPrice) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <!-- Edit mode: simple rows -->
                    <div v-else class="space-y-3">
                        <div
                            v-for="(good, i) in form.goods"
                            :key="i"
                            class="space-y-1"
                        >
                            <div class="flex items-center gap-2 min-w-0">
                                <select
                                    v-model="form.goods[i]"
                                    class="flex-1 min-w-0 truncate"
                                    @change="onGoodChange(i, $event.target.value)"
                                    :class="{ 'border-red-400': fieldErrors.goods }"
                                >
                                    <option value="">— выберите товар —</option>
                                    <option
                                        v-if="form.goods[i] && !isInCatalog(form.goods[i])"
                                        :value="form.goods[i]"
                                    >
                                        {{ form.goods[i] }} (нет на складе)
                                    </option>
                                    <option v-for="p in products" :key="p.id" :value="p.name">{{ p.name }}</option>
                                </select>
                                <input
                                    v-model.number="form.quantities[i]"
                                    type="number"
                                    min="1"
                                    class="w-20 shrink-0 text-center"
                                    placeholder="шт."
                                />
                                <input
                                    v-model.number="form.prices[i]"
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    class="w-24 shrink-0 text-right"
                                    placeholder="цена"
                                />
                                <button class="touch-target text-red-400 hover:text-red-600 p-1 shrink-0" @click="removeGood(i)">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                    </svg>
                                </button>
                            </div>
                            <div v-if="selectableVariations(i).length" class="flex items-center gap-2 text-sm">
                                <span class="text-xs text-gray-500 dark:text-gray-400 shrink-0">Вариация</span>
                                <select
                                    :value="variationNumber(i)"
                                    class="flex-1 min-w-0 truncate"
                                    @change="setVariation(i, $event.target.value)"
                                >
                                    <option v-for="v in selectableVariations(i)" :key="v.id" :value="v.number">
                                        №{{ v.number }} {{ v.name || '' }}{{ v.archived_at ? ' (архив)' : '' }} · {{ v.stock }} шт
                                    </option>
                                </select>
                            </div>
                            <div
                                v-if="form.goods[i] && !isInCatalog(form.goods[i]) && !isCallCenter"
                                class="flex items-center gap-3 flex-wrap text-xs"
                            >
                                <span class="inline-flex items-center font-medium text-amber-700 dark:text-amber-300 bg-amber-50 dark:bg-amber-900/30 px-2 py-0.5 rounded-full">
                                    Товар не найден на складе
                                </span>
                                <a
                                    :href="`/products?suggest_name=${encodeURIComponent(form.goods[i])}`"
                                    target="_blank"
                                    rel="noopener"
                                    class="text-indigo-600 hover:underline"
                                >
                                    Добавить на склад
                                </a>
                            </div>
                        </div>
                        <button class="btn-secondary btn-sm" @click="addGood">+ Добавить товар</button>
                    </div>
                </div>
            </div>

            <!-- Right: Script + status + delivery + history -->
            <div class="space-y-6">
                <div v-if="isCallCenter" class="card">
                    <h2 class="section-title mb-3">Скрипт</h2>
                    <p v-if="callScript" class="text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap">{{ callScript }}</p>
                    <p v-else class="text-sm text-muted">Скрипт не задан в настройках</p>

                    <div v-if="catalogProduct?.manager_note" class="mt-3 text-xs text-muted whitespace-pre-wrap">
                        {{ catalogProduct.manager_note }}
                    </div>

                    <div v-if="catalogProduct?.upsell_name" class="mt-4 pt-3 border-t border-gray-200 dark:border-gray-700 space-y-2">
                        <p v-if="catalogProduct.upsell_text" class="text-sm text-gray-800 dark:text-gray-200 whitespace-pre-wrap">
                            {{ catalogProduct.upsell_text }}
                        </p>
                        <p class="text-sm text-gray-700 dark:text-gray-300">
                            {{ catalogProduct.upsell_name }}
                            <span v-if="catalogProduct.upsell_price != null" class="text-muted">
                                · {{ formatPrice(catalogProduct.upsell_price) }}
                            </span>
                        </p>
                        <button
                            type="button"
                            class="btn-secondary btn-sm"
                            :disabled="readOnly || addingOffer"
                            @click="addOfferLine('upsell')"
                        >
                            Добавить апсейл
                        </button>
                    </div>

                    <div v-if="catalogProduct?.cross_name" class="mt-3 space-y-2">
                        <p v-if="catalogProduct.cross_text" class="text-sm text-gray-700 dark:text-gray-300 whitespace-pre-wrap">
                            {{ catalogProduct.cross_text }}
                        </p>
                        <p class="text-xs text-muted">
                            {{ catalogProduct.cross_name }}
                            <span v-if="catalogProduct.cross_price != null">
                                · {{ formatPrice(catalogProduct.cross_price) }}
                            </span>
                        </p>
                        <button
                            type="button"
                            class="btn-secondary btn-sm"
                            :disabled="readOnly || addingOffer"
                            @click="addOfferLine('cross')"
                        >
                            Добавить кроссейл
                        </button>
                    </div>
                </div>

                <!-- Status change -->
                <div class="card">
                    <h2 class="section-title mb-4">Статус заказа</h2>
                    <div
                        v-if="isCallCenter && !readOnly"
                        class="flex flex-wrap gap-2 mb-4"
                    >
                        <button type="button" class="btn-secondary btn-sm" @click="callbackModalOpen = true">
                            Перезвон
                        </button>
                        <button type="button" class="btn-secondary btn-sm" @click="applyNoAnswer">
                            Недозвон
                        </button>
                        <button type="button" class="btn-secondary btn-sm" @click="applyRefusal">
                            Отказ
                        </button>
                        <button type="button" class="btn-secondary btn-sm" @click="openDuplicateQuick">
                            Дубль
                        </button>
                    </div>
                    <div class="space-y-3">
                        <div class="flex items-center justify-between text-sm text-muted">
                            <span>Текущий:</span>
                            <OrderStatusBadge :status="order.status" />
                        </div>
                        <div v-if="order.callback_at" class="text-xs text-muted">
                            Перезвон: {{ formatDate(order.callback_at) }}
                        </div>
                        <div v-if="order.status_changed_at" class="text-xs text-gray-400 dark:text-gray-500">
                            Изменён: {{ formatDate(order.status_changed_at) }}
                        </div>
                        <div class="pt-2 border-t border-gray-200 dark:border-gray-700">
                            <label class="label block mb-1">Изменить статус:</label>
                            <AppScrollSelect
                                v-model="newStatus"
                                :options="statuses"
                                class="mb-2 block"
                                :option-class-fn="statusColorClass"
                            />
                            <button
                                class="btn-primary w-full justify-center"
                                :disabled="statusForm.processing || newStatus === order.status || readOnly"
                                @click="changeStatus"
                            >
                                {{ statusForm.processing ? 'Сохраняю…' : 'Применить' }}
                            </button>
                        </div>
                    </div>
                </div>

                <!-- Delivery -->
                <div class="card">
                    <h2 class="section-title mb-4">Доставка</h2>
                    <div class="space-y-3 text-sm">
                        <div class="pt-0">
                            <label class="label block mb-1">Вид доставки:</label>
                            <select v-model="selectedDelivery" class="w-full mb-2">
                                <option value="">— не выбрано —</option>
                                <option v-for="(label, key) in deliveryTypes" :key="key" :value="key">{{ label }}</option>
                            </select>
                            <button
                                class="btn-primary w-full justify-center"
                                :disabled="deliveryForm.processing || !selectedDelivery || selectedDelivery === (order.delivery_type ?? '') || readOnly"
                                @click="changeDeliveryType"
                            >
                                {{ deliveryForm.processing ? 'Сохраняю…' : 'Применить' }}
                            </button>
                        </div>
                        <div v-if="order.track_number" class="pt-2 border-t border-gray-200 dark:border-gray-700">
                            <span class="text-muted">Трек-номер:</span>
                            <span class="ml-2 font-mono text-indigo-700 dark:text-indigo-400 font-medium">{{ order.track_number }}</span>
                        </div>
                        <div v-if="!order.track_number" class="text-gray-400 dark:text-gray-500 italic text-xs">
                            Трек не присвоен
                        </div>
                    </div>
                </div>

                <!-- Handlers (call center) -->
                <div v-if="orderHandlers.length" class="card">
                    <h2 class="section-title mb-4">Участвовали</h2>
                    <ul class="space-y-2 text-sm">
                        <li
                            v-for="handler in orderHandlers"
                            :key="handler.user_id"
                            class="flex items-center justify-between gap-3"
                        >
                            <span class="font-medium text-gray-800 dark:text-gray-200">{{ handler.name }}</span>
                            <span class="text-xs text-muted text-right">
                                <OrderStatusBadge :status="handler.last_status" />
                                <span class="block mt-0.5">{{ formatDate(handler.last_at) }}</span>
                            </span>
                        </li>
                    </ul>
                </div>

                <!-- Status history -->
                <div class="card">
                    <h2 class="section-title mb-4">История статусов</h2>
                    <div v-if="order.status_history?.length === 0" class="text-sm text-gray-400 dark:text-gray-500 italic">
                        Нет истории
                    </div>
                    <ol class="relative border-l border-gray-200 dark:border-gray-700 space-y-4">
                        <li
                            v-for="entry in order.status_history"
                            :key="entry.id"
                            class="ml-4"
                        >
                            <div class="absolute w-2.5 h-2.5 bg-indigo-400 rounded-full -left-1.5 border border-white dark:border-gray-800"></div>
                            <div class="flex items-center gap-2 flex-wrap">
                                <span class="text-xs font-medium text-gray-700 dark:text-gray-300">{{ entry.to_status }}</span>
                                <span v-if="entry.from_status" class="text-xs text-gray-400 dark:text-gray-500">← {{ entry.from_status }}</span>
                                <span v-if="entry.user?.name" class="text-xs text-indigo-600 dark:text-indigo-400">· {{ entry.user.name }}</span>
                            </div>
                            <time class="text-xs text-gray-400 dark:text-gray-500">{{ formatDate(entry.created_at) }}</time>
                            <p v-if="entry.note" class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ entry.note }}</p>
                        </li>
                    </ol>
                </div>
            </div>
        </div>

        <!-- Edit warning modal -->
        <div v-if="editWarningOpen" class="modal-backdrop" @click.self="editWarningOpen = false">
            <div class="modal-box">
                <h2 class="section-title mb-3">Редактирование оформленной заявки</h2>
                <p class="text-sm text-body mb-6">
                    Заявка уже оформлена. Изменение данных может не совпадать с оформленным бланком или отправлением.
                </p>
                <div class="flex justify-end gap-2">
                    <button class="btn-secondary" @click="editWarningOpen = false">Отмена</button>
                    <button class="btn-primary" @click="confirmEdit">Продолжить</button>
                </div>
            </div>
        </div>

        <DeleteOrderModal
            :open="deleteModalOpen"
            :order="order"
            :deleting="deletingOrder"
            @cancel="deleteModalOpen = false"
            @confirm="confirmDeleteOrder"
        />

        <DuplicateFunnelModal
            :open="duplicateModalOpen"
            :processing="statusForm.processing"
            @cancel="cancelDuplicateFunnel"
            @confirm="confirmDuplicateFunnel"
        />

        <div v-if="callbackModalOpen" class="modal-backdrop" @click.self="cancelCallback">
            <div class="modal-box">
                <h2 class="section-title mb-3">Перезвонить</h2>
                <p class="text-sm text-body mb-4">Когда перезвонить клиенту?</p>
                <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
                    <button
                        v-for="preset in callbackPresets"
                        :key="preset.label"
                        type="button"
                        class="btn-secondary justify-center"
                        :disabled="statusForm.processing"
                        @click="confirmCallback(preset.minutes)"
                    >
                        {{ preset.label }}
                    </button>
                </div>
                <div class="flex justify-end mt-5">
                    <button class="btn-secondary" :disabled="statusForm.processing" @click="cancelCallback">
                        Отмена
                    </button>
                </div>
            </div>
        </div>
    </AppLayout>
</template>

<script setup>
import { ref, computed, watch } from 'vue'
import { Inertia } from '@inertiajs/inertia'
import { ordersListUrl } from '@/utils/ordersListState'
import { useForm, usePage } from '@inertiajs/inertia-vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/PageHeader.vue'
import AppScrollSelect from '@/Components/AppScrollSelect.vue'
import OrderStatusBadge from '@/Components/OrderStatusBadge.vue'
import { statusColorClass } from '@/utils/orderStatusColors'
import AddressInlinePicker from '@/Components/AddressInlinePicker.vue'
import EvropostOfficePicker from '@/Components/EvropostOfficePicker.vue'
import EvropostStorePicker from '@/Components/EvropostStorePicker.vue'
import DeleteOrderModal from '@/Components/DeleteOrderModal.vue'
import DuplicateFunnelModal from '@/Components/DuplicateFunnelModal.vue'
import FormAlert from '@/Components/FormAlert.vue'
import CustomerLookupNotice from '@/Components/CustomerLookupNotice.vue'
import CustomerPrefillNotice from '@/Components/CustomerPrefillNotice.vue'
import SrPushStatus from '@/Components/SrPushStatus.vue'
import TransportDocPrintModal from '@/Components/TransportDocPrintModal.vue'
import { apiFetch } from '@/utils/api'
import { useCustomerLookup } from '@/composables/useCustomerLookup'
import { applyCustomerToForm } from '@/utils/customerPrefill'
import { useSubscription } from '@/composables/useSubscription'
import { formatPhone, isFullNameComplete, isInCatalog as checkInCatalog } from '@/utils/phone'
import {
    validateOrderForm,
    normalizeOrderFormFields,
    fieldErrorsFromValidation,
    validationAlertMessage,
} from '@/utils/orderFormValidation'
import { truncateLinkDisplay } from '@/utils/truncateLink'

const { readOnly } = useSubscription()
const page = usePage()

const props = defineProps({
    order:         Object,
    statuses:      Array,
    deliveryTypes: Object,
    products:      Array,
    unknownGoods:  { type: Array, default: () => [] },
    isCallCenter:  { type: Boolean, default: false },
    updatedByCallCenter: { type: Boolean, default: false },
    orderHandlers: { type: Array, default: () => [] },
    productLinks:  { type: Object, default: () => ({}) },
    phoneHistory:  { type: Array, default: () => [] },
    customerInfo:  { type: Object, default: null },
    customerPrefill: { type: Object, default: null },
    customerLookupKey: { type: String, default: null },
    callScript:    { type: String, default: null },
    srPush:        { type: Object, default: null },
    ep_api_version: { type: String, default: 'new' },
    sender_ops: { type: Object, default: () => ({ id: null, label: '' }) },
})

const isAdmin = computed(() => page.props.value.auth?.user?.role === 'admin')

// ТН / ТТН на бланках: магазин, admin и manager
const canPrintDocs = computed(() =>
    !props.isCallCenter
    && page.props.value.tenant?.type === 'store'
    && ['admin', 'manager'].includes(page.props.value.auth?.user?.role)
)
const docsModal = ref({ open: false, type: 'tn' })
const docHistory = ref([])

async function loadDocHistory() {
    if (!canPrintDocs.value) return
    try {
        const resp = await apiFetch(`/transport-docs/orders/${props.order.id}/history`, 'GET')
        if (resp.ok) docHistory.value = await resp.json()
    } catch (e) { /* журнал необязателен для страницы */ }
}

function openDocs(type) {
    docsModal.value = { open: true, type }
}

function closeDocs() {
    docsModal.value.open = false
    // печать могла пройти — обновим журнал
    setTimeout(loadDocHistory, 1500)
}

loadDocHistory()
const blockedStatuses = computed(() => page.props.value.order_delete?.blocked_statuses ?? [])
const orderIsDeletable = computed(() =>
    !blockedStatuses.value.includes(props.order.status)
)

const productNames = computed(() => props.products.map(p => p.name))

function isUnknownGood(name) {
    return props.unknownGoods.includes(name)
}

function isInCatalog(name) {
    return checkInCatalog(name, productNames.value)
}

// --- Edit form ---
const editing         = ref(false)
const editWarningOpen = ref(false)
const deleteModalOpen = ref(false)
const duplicateModalOpen = ref(false)
const callbackModalOpen = ref(false)
const addingOffer     = ref(false)
const deletingOrder   = ref(false)
const pickerRef       = ref(null)
const fieldErrors     = ref({ full_name: false, phone: false, goods: false })
const formAlert       = ref('')

function clearValidationState() {
    fieldErrors.value = { full_name: false, phone: false, goods: false }
    formAlert.value = ''
}

const form = useForm({
    full_name:          props.order.full_name          ?? '',
    phone:              props.order.phone              ?? '',
    city:               props.order.city               ?? '',
    street:             props.order.street             ?? '',
    building:           props.order.building           ?? '',
    housing:            props.order.housing            ?? '',
    apartment:          props.order.apartment          ?? '',
    goods:              [...(props.order.goods         ?? [])],
    quantities:         [...(props.order.quantities    ?? [])],
    prices:             [...(props.order.prices        ?? [])],
    variations:         initialVariations(),
    track_number:       props.order.track_number       ?? '',
    belpost_address_id: props.order.belpost_address_id ?? '',
    ops_id:             props.order.ops_id             ?? '',
    europochta_store_id: props.order.europochta_store_id ?? null,
    europochta_store_start_id: props.order.europochta_store_start_id ?? (props.order.delivery_type === 'europochta' ? (props.sender_ops?.id ?? null) : null),
    europochta_store_start_label: props.order.europochta_store_start_label ?? (props.order.delivery_type === 'europochta' ? (props.sender_ops?.label ?? '') : ''),
    comment:            props.order.comment            ?? '',
    upsell:             props.order.upsell             ?? '',
    cross_sell:         props.order.cross_sell         ?? '',
    poste_restante:     props.order.poste_restante     ?? false,
})

// Customer base. The server sends the history for the current phone; a new search
// happens only when the operator changes the phone to a number that was not looked up yet
// (orders that were already looked up / auto-filled are never searched again).
const appliedFields = ref([])
const lookup = useCustomerLookup(() => form.phone, {
    orderId: props.order.id,
    skipKey: props.customerLookupKey,
    initialInfo: props.customerInfo,
})

function applyLookup() {
    const data = lookup.info.value
    if (!data?.customer) return
    const filled = applyCustomerToForm(form, data.customer, { deliveryType: props.order.delivery_type })
    if (filled.length) appliedFields.value = filled
}

const useEvropostPicker = computed(() =>
    props.order.delivery_type === 'europochta' && props.ep_api_version === 'new'
)

// Switching to Europochta: preselect the store's default sender OPS (this order only)
watch(useEvropostPicker, (on) => {
    if (on && !form.europochta_store_start_id && props.sender_ops?.id) {
        form.europochta_store_start_id = props.sender_ops.id
        form.europochta_store_start_label = props.sender_ops.label || ''
    }
})

// Initial query for the picker pre-fills with current city + street
const pickerInitialQuery = computed(() =>
    [props.order.city, props.order.street].filter(Boolean).join(' ')
)

function cancelEdit() {
    form.reset()
    editing.value = false
    clearValidationState()
}

function startEdit() {
    if (props.order.status === 'Оформлен') {
        editWarningOpen.value = true
        return
    }
    editing.value = true
}

function confirmEdit() {
    editWarningOpen.value = false
    editing.value = true
}

function confirmDeleteOrder() {
    if (deletingOrder.value) return
    deletingOrder.value = true
    Inertia.delete(`/orders/${props.order.id}`, {
        onFinish: () => { deletingOrder.value = false },
    })
}

function saveEdit() {
    const errors = validateOrderForm(form)
    fieldErrors.value = fieldErrorsFromValidation(errors)
    if (Object.keys(errors).length) {
        formAlert.value = validationAlertMessage(errors)
        return
    }
    formAlert.value = ''

    if (props.order.delivery_type === 'belpost' && pickerRef.value && !form.poste_restante) {
        if (!pickerRef.value.validate()) return
    }
    form.transform(data => normalizeOrderFormFields(data))
        .put(`/orders/${props.order.id}`, {
            onSuccess: () => {
                editing.value = false
                clearValidationState()
            },
        })
}

function addGood() {
    form.goods.push('')
    form.quantities.push(1)
    form.prices.push(0)
    form.variations.push(null)
}

function removeGood(index) {
    form.goods.splice(index, 1)
    form.quantities.splice(index, 1)
    form.prices.splice(index, 1)
    form.variations.splice(index, 1)
}
// ── Variations (parallel to goods[]; null = no variation / variation 1) ──────
function variationsOf(name) {
    return (props.products ?? []).find(p => p.name === name)?.variations ?? []
}

// Archived variations are hidden unless the position already uses one.
function selectableVariations(i) {
    const current = form.variations[i]?.number
    return variationsOf(form.goods[i]).filter(v => !v.archived_at || v.number === current)
}

function variationNumber(i) {
    return form.variations[i]?.number ?? 1
}

function setVariation(i, number) {
    form.variations[i] = { number: Number(number) }
}

function onGoodChange(i, name) {
    form.variations[i] = variationsOf(name).length ? { number: 1 } : null
}

function alignedOrderVariations() {
    const goods = props.order.goods ?? []
    const v = props.order.variations
    return Array.isArray(v) && v.length === goods.length ? v : null
}

function initialVariations() {
    const aligned = alignedOrderVariations()
    return (props.order.goods ?? []).map((_, i) => (aligned?.[i] ? { number: aligned[i].number } : null))
}

function variationLabel(i) {
    const v = alignedOrderVariations()?.[i]
    if (!v) return ''
    return (v.name && String(v.name).trim()) || `Вариация ${v.number}`
}


// --- Status change ---
const newStatus    = ref(props.order.status)
const statusForm   = useForm({ status: props.order.status })

function changeStatus() {
    if (newStatus.value === 'Дубль') {
        duplicateModalOpen.value = true
        return
    }
    if (newStatus.value === 'Перезвонить') {
        callbackModalOpen.value = true
        return
    }
    patchStatus({ status: newStatus.value })
}

function cancelDuplicateFunnel() {
    duplicateModalOpen.value = false
    newStatus.value = props.order.status
}

function confirmDuplicateFunnel({ funnel_exclude, funnel_reason }) {
    patchStatus({
        status: 'Дубль',
        funnel_exclude,
        funnel_reason,
    })
}

function patchStatus(payload) {
    statusForm.transform(() => payload)
        .patch(`/orders/${props.order.id}/status`, {
            onSuccess: () => {
                duplicateModalOpen.value = false
                callbackModalOpen.value = false
            },
        })
}

const callbackPresets = [
    { label: '10 мин', minutes: 10 },
    { label: '15 мин', minutes: 15 },
    { label: '30 мин', minutes: 30 },
    { label: '60 мин', minutes: 60 },
    { label: '2 ч', minutes: 120 },
    { label: '4 ч', minutes: 240 },
]

function cancelCallback() {
    if (statusForm.processing) return
    callbackModalOpen.value = false
    newStatus.value = props.order.status
}

function localDateTimePlusMinutes(minutes) {
    const d = new Date(Date.now() + minutes * 60 * 1000)
    const pad = (n) => String(n).padStart(2, '0')
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())} ${pad(d.getHours())}:${pad(d.getMinutes())}:00`
}

function confirmCallback(minutes) {
    newStatus.value = 'Перезвонить'
    patchStatus({
        status: 'Перезвонить',
        callback_at: localDateTimePlusMinutes(minutes),
    })
}

function nextNoAnswerStatus(current) {
    if (current === 'Позвонить') return 'Недозвон'
    if (current === 'Недозвон') return 'Недозвон1'
    if (current === 'Недозвон1') return 'Недозвон2'
    return 'Недозвон'
}

function applyNoAnswer() {
    const status = nextNoAnswerStatus(props.order.status)
    newStatus.value = status
    patchStatus({ status })
}

function applyRefusal() {
    newStatus.value = 'Отказ'
    patchStatus({ status: 'Отказ' })
}

function openDuplicateQuick() {
    newStatus.value = 'Дубль'
    duplicateModalOpen.value = true
}

const catalogProduct = computed(() => {
    const first = props.order.goods?.[0]
    if (!first) return null
    return (props.products ?? []).find(p => p.name === first) ?? null
})

function currentGoodsState() {
    if (editing.value) {
        return {
            goods:      [...form.goods],
            quantities: [...form.quantities],
            prices:     [...form.prices],
            variations: [...form.variations],
            upsell:     form.upsell,
            cross_sell: form.cross_sell,
        }
    }
    return {
        goods:      [...(props.order.goods ?? [])],
        quantities: [...(props.order.quantities ?? [])],
        prices:     [...(props.order.prices ?? [])],
        variations: initialVariations(),
        upsell:     props.order.upsell ?? '',
        cross_sell: props.order.cross_sell ?? '',
    }
}

function appendNote(current, name) {
    if (!name) return current || ''
    if (!current) return name
    return current.includes(name) ? current : `${current}, ${name}`
}

function addOfferLine(kind) {
    const product = catalogProduct.value
    if (!product || addingOffer.value || readOnly.value) return

    const name = kind === 'cross' ? product.cross_name : product.upsell_name
    const price = kind === 'cross' ? product.cross_price : product.upsell_price
    const field = kind === 'cross' ? 'cross_sell' : 'upsell'
    if (!name) return

    const state = currentGoodsState()
    state.goods.push(name)
    state.quantities.push(1)
    state.prices.push(Number(price) || 0)
    state.variations.push(null)
    state[field] = appendNote(state[field], name)

    form.goods = state.goods
    form.quantities = state.quantities
    form.prices = state.prices
    form.variations = state.variations
    form[field] = state[field]

    addingOffer.value = true
    Inertia.put(`/orders/${props.order.id}`, {
        goods:      state.goods,
        quantities: state.quantities,
        prices:     state.prices,
        variations: state.variations,
        [field]:    state[field],
    }, {
        preserveScroll: true,
        preserveState: editing.value,
        onFinish: () => { addingOffer.value = false },
    })
}

// --- Delivery type change ---
const selectedDelivery = ref(props.order.delivery_type ?? '')
const deliveryForm     = useForm({ delivery_type: props.order.delivery_type ?? '' })

function changeDeliveryType() {
    deliveryForm.delivery_type = selectedDelivery.value
    deliveryForm.patch(`/orders/${props.order.id}/delivery-type`, {
        onSuccess: () => {},
    })
}

// --- Helpers ---

function back() {
    Inertia.get(ordersListUrl())
}

function formatDate(value) {
    if (!value) return '—'
    const d = new Date(value)
    return d.toLocaleDateString('ru-RU', {
        day: '2-digit', month: '2-digit', year: '2-digit',
        hour: '2-digit', minute: '2-digit',
    })
}

function formatPrice(value) {
    if (value === null || value === undefined || value === '') return '—'
    return Number(value).toLocaleString('ru-RU', { minimumFractionDigits: 2 }) + ' р.'
}

const fullAddress = computed(() => {
    const parts = [
        props.order.city,
        props.order.street,
        props.order.building,
        props.order.housing  ? 'корп. ' + props.order.housing  : null,
        props.order.apartment ? 'кв. ' + props.order.apartment : null,
    ].filter(Boolean)
    return parts.join(', ')
})

const totalPrice = computed(() => {
    if (!props.order.prices) return 0
    return props.order.prices.reduce((sum, p, i) => {
        const qty = props.order.quantities?.[i] ?? 1
        return sum + (Number(p) || 0) * qty
    }, 0)
})
</script>

<style scoped>
.modal-backdrop {
    @apply fixed inset-0 bg-black/40 dark:bg-black/60 flex items-center justify-center z-50 p-4;
}
</style>
