# Документация по хостингу BaseCRM

> **Примечание:** часть документов ссылается на legacy-код GAS (`../../backend/`) и общую документацию CRM (`../../docs/`). Эти пути работают при checkout monorepo `CRM/` на диске, но не входят в git-репозиторий `hosting`.

Материалы по развёртыванию CRM на белорусском хостинге (hoster.by) с учётом требований к хранению персональных данных.

## Документы

| Файл | Описание |
|------|----------|
| [migration-plan.md](./migration-plan.md) | Полный план миграции GAS → Laravel + Vue + MySQL: стек, архитектура, БД, webhook, фазы |
| [features/manual-order-create.md](./features/manual-order-create.md) | Ручное создание заказа (Вариант B): маршруты, контроллер, Create.vue |
| [features/product-variations.md](./features/product-variations.md) | Вариации товара: webhook `variation`, SalesRender, склад по вариациям |
| [features/product-variation-archive.md](./features/product-variation-archive.md) | Архивация вариаций вместо удаления, архив как «нет вариации», столбцы товара и количества в списке заявок |
| [features/salesrender-push-updates.md](./features/salesrender-push-updates.md) | Отправка изменений заказа в SalesRender (`updateOrder`): права токена, конфликты, оповещения |

## Ключевые решения

- **Хостинг:** hoster.by, тариф «Хостинг для персональных данных»
- **Стек:** PHP 7.4, Laravel 8, Inertia.js, Vue 3, MySQL 5.7
- **Данные:** только в РБ; без Google Sheets и зарубежных PaaS для prod
- **Заявки с сайта:** `POST /api/webhook/lead` (замена GAS `doPost`)
