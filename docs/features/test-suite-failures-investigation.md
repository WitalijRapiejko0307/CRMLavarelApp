# Падающие тесты и найденные дефекты — изучение и исправление

**Дата:** 03.12.2026  
**Статус:** planned (только описание, исправления не выполнялись)  
**Контекст:** полный прогон `php artisan test` на локальном MySQL (`crm_test`, PHP 8.5): **29 failed, 547 passed**. Тот же набор падений получен на копии проекта без правок функции «удаление партий Белпочты» ([belpost-batch-delete.md](belpost-batch-delete.md)), то есть к ней они не относятся.

## Цель

1. Закрыть найденную уязвимость межтенантного доступа и подтвердить/исправить вероятный баг трекинга.
2. Привести тесты в соответствие с текущим поведением кода (где поведение изменено намеренно).
3. Сделать набор воспроизводимым: прогон на MySQL и на SQLite должен давать один результат.

## Как воспроизвести

Тесты по умолчанию идут на SQLite `:memory:`, но в окружении нет `pdo_sqlite`. Прогон на отдельной БД MySQL (боевую `crm` `TestCase` запускать запрещает):

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=crm_test DB_USERNAME=crm_user DB_PASSWORD=… php artisan test
```

Перед исправлениями зафиксировать базовый список падений (он нужен для сравнения «до/после»).

## A. Дефекты в коде (приоритет: высокий)

### A1. Межтенантный доступ по id — безопасность

- **Симптом:** `CustomerBaseTest > customer page of another tenant is not found` — ожидается 404, приходит 200. Админ магазина B открывает `/customers/{id}` клиента магазина A.
- **Причина (по коду):** в [`Kernel.php`](../../app/Http/Kernel.php) в `$middlewarePriority` нет `SetTenant` (алиас `tenant`). `SubstituteBindings` подставляет модель до установки `current_tenant_id`, `TenantScope` не применяется. `CustomerController::show` отдельной проверки доступа не делает.
- **Масштаб проверить:** все маршруты с implicit binding моделей с `TenantScope`: `{customer}`, `{order}`, `{batch}` (MailBatch), прочие. Для заказов частично защищает `OrderPolicy`; для `belpost.batches.*` (`commit`, `removeOrder`, `downloadBlanks`, …) — проверить, возможна ли работа с чужой партией/заказом по угаданному id.
- **Осторожно:** у колл-центра заказы принадлежат другому tenant (`CallCenterOrderQuery`, комментарий в `Kernel.php` про порядок `tenant.type` и `{order}`). Перенос `SetTenant` перед `SubstituteBindings` может дать 404 в маршрутах колл-центра.
- **Ожидаемый результат:** чужая запись по id → 404; тесты на межтенантную изоляцию для customers, orders, belpost batches; колл-центр не сломан (`CallCenter*Test` зелёные).

### A2. `status_changed_at` перезаписывается текущим временем — вероятный баг

- **Симптом:** `BelpostTrackingProxyJobTest > delivered from oformlen reaches collect money and deducts stock once` — ожидается время события (`2026-10-03 11:50:54`), записано текущее.
- **Гипотеза (по коду, не проверена запуском):** событие «Вручено» проводит заказ двумя шагами («Отправлено», затем «Забрать деньги») с одинаковым `createdAt`. На втором шаге `status_changed_at` не меняется, `isDirty('status_changed_at')` = false, и [`OrderObserver::updating`](../../app/Observers/OrderObserver.php) подставляет `now()`.
- **Что сделать:** подтвердить воспроизведением; исправить так, чтобы время события сохранялось на всех шагах цепочки; проверить аналогичные места в `UpdateTrackingJob` (Белпочта и Европочта).

## B. Особенности MySQL (код ни при чём)

| Тест | Причина |
|------|---------|
| `ProductVariationTest` (3: `webhook stores variation…`, `numeric looking name…`, `webhook matches variation by name…`) | MySQL хранит JSON с другим порядком ключей, `assertSame` на массиве `variations` падает |
| `PoschitanStatusMigrationTest` (2) | Миграция внутри теста выполняет DDL, MySQL делает неявный commit → «There is no active transaction». Проверить, не утекают ли данные в соседние тесты |
| `ProductUpsellFieldsTest > call center cannot post products` (1) | По отдельности проходит, в полном прогоне видит чужие продукты (`count` = 2) — следствие утечки данных между тестами |
| `EvropostLabelDownloadTest` (5) | По отдельности проходят; в полном прогоне часть падает, в том числе из-за отсутствующего `resources/fonts/helvetica.json` |

**Что сделать:** решить, поддерживаем ли MySQL как среду тестов. Если да — сравнивать JSON без учёта порядка ключей, вынести тесты с DDL из транзакционных (`DatabaseMigrations`/ручная очистка), выяснить источник утечки данных и происхождение `helvetica.json`. Если нет — зафиксировать SQLite как единственную среду и поставить `pdo_sqlite` в окружение разработки.

## C. Тесты отстали от кода (13)

| Тест | Что изменилось в коде | Исправить |
|------|----------------------|-----------|
| `WebhookReadOnlyTest > expired tenant webhook…` | `Tenant::acceptsLeads()` требует `trial`/`active`, просроченный tenant лиды не принимает (403) | Решить, что верно: тест или правило; обновить то, что устарело |
| `OrderNoteFieldsTest > store saves comment…` | Форма заказа требует `phone` и `goods` | Дополнить данные теста |
| `BelpostPosteRestanteTest > create item poste restante…` | Вес считается по товарам; без товаров вес 0 и сервис отклоняет | Создать товар с весом в тесте |
| `DailyDigestTest > enabled without channels…` | Другое сообщение ошибки («Не удалось отправить сводку» вместо «Укажите email или подключите Telegram») | Выяснить, почему канал считается заданным, обновить ожидание |
| `OrderBulkStatusUpdateTest > bulk update partial forbidden` | Чужой заказ даёт `not_found` (скоуп), а не `forbidden` | Обновить ожидание (после A1 перепроверить) |
| `WebhookCommentTest > comment is sent to sales render escaped` | Изменился формат GraphQL-запроса (`stringFields`) | Обновить проверку запроса |
| `CustomerBaseTest` (3: `show page exposes…`, `saving the order acknowledges…`, `customers page lists…`) | Замыкания типизированы `Assert`, библиотека передаёт `AssertableInertia` | Исправить типы |
| `EmailVerificationTest > existing verified user…`, `OnboardingTest` (3: `login redirects…`) | В `User::$fillable` нет `email_verified_at`, `User::create([... 'email_verified_at' => now()])` его отбрасывает, пользователь неподтверждён → редирект на `/email/verify` | Создавать подтверждённых пользователей в тестах через `forceFill`/`email_verified_at` напрямую. **Не** добавлять поле в `$fillable` ради тестов (риск массового присвоения) |

## D. Причина не выяснена (3 теста)

- `AdminTenantTest > archived tenant user cannot log in` — ожидается редирект на `/login`, приходит `/`. Проверка `isArchived()` в `LoginController` есть; разобраться, почему не срабатывает (возможно, влияет подтверждение email или порядок проверок).
- `OrderBulkStatusUpdateTest > call center bulk updates allowed status` — в ответе нет ожидаемого JSON.
- `CustomerBaseTest > sales render confirmation overrides prefill and keeps customer base working` — в `customer_prefill` другой список полей (`delivery_type`, `belpost_address_id`, `europochta_store_id`).

## Порядок работ

1. Зафиксировать базовый список падений.
2. A1 (уязвимость): исследование масштаба → тесты изоляции → исправление → прогон `CallCenter*Test`.
3. A2: воспроизвести, исправить, тест.
4. D: найти причины, отнести к A/C.
5. C: обновить тесты, где верно новое поведение; где верен тест — вернуть поведение.
6. B: решение по среде тестов и исправление.
7. Итоговый полный прогон на MySQL и (где возможно) SQLite: ноль падений или явный список осознанно отложенных.

## Критерии готовности

- Чужая запись по id возвращает 404 на всех маршрутах с implicit binding tenant-моделей; есть тесты.
- Время события трекинга сохраняется в `status_changed_at` на всех шагах цепочки.
- Полный набор зелёный на согласованной среде тестов; список отложенных падений (если есть) записан с причинами.
