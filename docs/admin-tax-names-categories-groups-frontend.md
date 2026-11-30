# Налог, ФИО в брони, категории номеров, групповая бронь — API для фронтенда

Все пути — с префиксом `/admin-api`. Заголовки: `Authorization: Bearer <token>`, `Accept: application/json`.
Менеджер работает со своим отелем автоматически. Админ передаёт `hotel_id` там, где это отмечено.

Названия путей отличаются от ТЗ: отель — `/my-hotel`, календарь — `/bookings/calendar`.

## 1. Налог

- `GET /my-hotel` отдаёт, `PATCH /my-hotel` принимает:
  - `tax_enabled` (boolean, по умолчанию `false`);
  - `tax_rate` — **в процентах**, 0–100, можно дробное (`12`, `12.5`).
- В `price-preview` поле `tax_rate` — как и раньше, **доля** (`0.12`), при выключенном налоге `0`.
- Налог начисляется на стоимость проживания (без услуг и доплат), как раньше.
- Настройка применяется к новым броням и при пересчёте брони (смена дат/времени).
- После сохранения сбросьте кеш превью цены.

## 2. ФИО в брони

`PATCH /bookings/{id}` принимает `first_name`, `last_name` (не пустые, до 100 символов).

- Если у брони есть `user` — `422`, даже если значения не менялись. Для такой брони не отправляйте эти поля.
- Бронь из группы: новое ФИО получают группа и все её брони, введённые вручную.
- Отчество отдельно не хранится.

## 3. Категории номеров

| Метод | Путь | Тело / параметры |
|---|---|---|
| GET | `/room-categories` | админ: `?hotel_id=` |
| POST | `/room-categories` | `title`, `description?`, `sort?`; админ: `hotel_id` |
| PATCH | `/room-categories/{id}` | `title?`, `description?`, `sort?` |
| DELETE | `/room-categories/{id}` | номера остаются, `category_id = null` |
| POST | `/room-categories/{id}/rooms` | `{ "room_ids": [1,2] }` |
| DELETE | `/room-categories/{id}/rooms/{roomId}` | |

Категория: `{ id, hotel_id, title, description, sort, rooms_count }` в поле `data`.

- `POST/PATCH /rooms`: `category_id` (необязательно, `null` — без категории).
- `GET /rooms`: `category_id`, `category {id,title}`; фильтр `?category_id=5` или `?category_id=none`. Список постраничный — для окна выбора номеров передавайте `per_page`.
- `GET /bookings/calendar`: у номера `category_id`, `category_title`; номера уже отсортированы (категория → название, без категории в конце); фильтр `?category_id=`.

## 4. Групповая бронь

### Свободные номера
`GET /rooms/available?start_date=2026-12-10&end_date=2026-12-12&category_id=5` (`category_id` необязателен, можно `none`; админ: `hotel_id`).
Элемент: `{ id, title, price, capacity, beds, stock, available_count, category_id, category }`.

Если `available_count > 1`, номер можно указать в `items` несколько раз.

### Превью цены
`POST /booking-groups/price-preview`: `start_date`, `end_date`, `items: [{room_id}]`, времена заезда/выезда — необязательно.
Ответ: `available`, `unavailable_rooms`, `items[]` (как обычное превью + `room_title`, `available`), `tax`, `total_price`.

### Создание
`POST /booking-groups`

```json
{
  "start_date": "2026-12-10", "end_date": "2026-12-12",
  "first_name": "Айдар", "last_name": "Сериков", "phone": "+77010000000",
  "name": "Свадьба Ивановых", "payment_mode": "group",
  "items": [
    { "room_id": 10, "guests": 2, "residents": "Иванов И., Иванова А." },
    { "room_id": 11, "guests": 1 }
  ],
  "prepayment": { "amount": 20000, "method": "card" }
}
```

Остальные поля — как у обычной брони (`user_id`, `email`, `country`, `source`, `status`, `special_requests`, `planned_check_in_time`, …). `payment_mode` по умолчанию `group`. `residents` — строка до 1000 символов.

Номер занят — `422`, ничего не создаётся:
`{ message, errors: { items }, unavailable_rooms: [{ room_id, title, requested, available_count }] }`.

### Группа
`GET /booking-groups/{id}` → `data`: `id, name, comment, payment_mode, user_id, guest, bookings_count, bookings[], payments[], total_price, paid_amount, balance_due, payment_status, cancelled_paid_amount`.

- Отменённые брони в `total_price` и `bookings_count` не входят.
- `balance_due < 0` — переплата.
- `cancelled_paid_amount` — только `per_booking`: деньги, внесённые по отменённым броням.

`PATCH /booking-groups/{id}`: `name`, `comment`, `payment_mode` (режим нельзя сменить, если есть хоть один платёж — `422`).

### Оплата
- Режим `group`: `GET/POST /booking-groups/{id}/payments`, возврат — `PATCH /booking-groups/{id}/payments/{paymentId}` (`status: refunded`). `POST /bookings/{id}/payments` вернёт `422`.
- Режим `per_booking`: платежи по броням, как раньше. «Оплатить остаток группы» — по запросу на каждую бронь с `balance_due > 0`.
- В режиме `group` у брони `paid_amount` и `balance_due` — её **доля** общей оплаты (пропорционально стоимости), `payment_status` — статус всей группы. В карточке показывайте счёт из `group`.

### Действия
`POST /booking-groups/{id}/cancel`, `/check-in`, `/check-out`.
`cancel` и `check-in` берут брони в статусе `booked`, `check-out` — `checked_in`.
Ответ: `{ message, done: [{id, booking_number, room}], skipped: [{..., status, reason}], data }`.
Отмена одной брони — `PATCH /bookings/{id}` с `status: cancelled`.

### В бронях
- `GET /bookings`, `GET /bookings/{id}`: `group_id`, `residents`, `group {id, name, payment_mode, bookings_count}`; в карточке в `group` также `total_price, paid_amount, balance_due, payment_status`. Список остальных броней — из `GET /booking-groups/{id}`.
- `GET /bookings/calendar`: `group_id`, `group_name`, `group_bookings_count`.
- `PATCH /bookings/{id}` принимает `residents` (любая бронь).

Пункты ТЗ с пометкой *(доп.)* не реализованы.

## 5. Проверка занятости

- Номер занят, если на даты есть активные брони (с учётом `stock`) или период `cleaning` / `maintenance`. Период закрывает номер целиком; даты периода включительно, период с дня выезда не мешает. Действует в админке и на сайте.
- `PATCH /bookings/{id}` теперь возвращает `422 { message }`, если новые даты заняты (или бронь возвращают из `cancelled` / `checked_out` на занятые даты). Проверяются только добавленные ночи, сократить бронь можно всегда. Покажите `message` пользователю.
- Переселение — `422 { message }`, если новый номер занят или на уборке/ремонте в любую из оставшихся ночей.
- Поиск отелей на сайте считает занятыми брони `booked` и `checked_in`.
- `country` при создании брони из админки необязателен.

---

## Выкладка

```bash
php artisan migrate
php artisan route:clear && php artisan config:clear
php artisan bookings:remove-tax --dry-run   # посмотреть, что изменится
php artisan bookings:remove-tax             # пересчитать
```

Перед миграцией и пересчётом сделайте резервную копию базы.
