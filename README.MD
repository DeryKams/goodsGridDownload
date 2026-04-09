
# 📦 Goods Grid Download (Bitrix24)

## 📖 Описание проекта

Модуль реализует экспорт товарных позиций из CRM (сделки / смарт-процессы) в Excel (.xlsx) с поддержкой:

* серверной генерации через PhpSpreadsheet
* гибкого маппинга колонок
* корректной обработки свойств инфоблока
* выгрузки изображений товаров
* расширяемой архитектуры под разные СП

Проект внедряется в Bitrix24 (коробочная версия) и интегрируется в UI CRM через кастомную кнопку.

---

## ⚙️ Как работает

### Общий поток

```
Кнопка → JS → Backend endpoint → Сбор данных → Маппинг → XLSX → Скачивание
```

Подробно:

1. В карточке СП или сделки появляется кнопка экспорта
2. При нажатии отправляется POST-запрос
3. Backend:

   * находит связанную сделку
   * получает товарные позиции
   * догружает свойства и изображения
   * применяет маппинг
   * генерирует XLSX
4. Браузер скачивает готовый файл

---

## 🧩 Архитектура

Проект построен по слоистой архитектуре:

```
/local/
├── goodsGridDownload/        # UI-логика кнопки
├── ajax/
│   └── exportSmartProcessDealProductsXlsx.php
├── php_interface/
│   ├── init.php
│   └── lib/Export/
│       ├── SmartProcessDealResolver.php
│       ├── DealProductRowsProvider.php
│       ├── ProductDataProvider.php
│       ├── ExportRowBuilder.php
│       ├── DealProductsExportSchema.php
│       └── XlsxExporter.php
```

---

## 📁 Описание файлов

### `/local/goodsGridDownload/`

UI-часть проекта.

* вставляет кнопку в интерфейс CRM
* определяет контекст (СП / сделка)
* инициирует экспорт

---

### `/local/php_interface/init.php`

Точка подключения логики.

```php
// Подключение кнопки экспорта
require_once $_SERVER['DOCUMENT_ROOT'].'/local/goodsGridDownload/spGoods.php';
```

---

### `/local/goodsGridDownload/spGoods.php`

Отвечает за:

* определение страницы (СП / сделка)
* получение `typeId` и `itemId`
* вставку кнопки в toolbar
* подключение JS

---

### `/local/ajax/exportSmartProcessDealProductsXlsx.php`

Контроллер экспорта.

Что делает:

```php
// 1. Проверка авторизации
// 2. Проверка sessid
// 3. Получение typeId + itemId
// 4. Поиск dealId
// 5. Получение товарных строк
// 6. Сбор данных товаров
// 7. Применение схемы
// 8. Генерация XLSX
// 9. Отдача файла
```

---

## 🧠 Слои логики

### 1. SmartProcessDealResolver

```php
// Определяет связанную сделку по элементу СП
$dealId = $resolver->resolve($typeId, $itemId);
```

---

### 2. DealProductRowsProvider

```php
// Получает строки товаров сделки
$rows = \CCrmDeal::LoadProductRows($dealId);
```

---

### 3. ProductDataProvider

Собирает:

* свойства (CIBlockElement::GetProperty)
* поля (NAME, PREVIEW_PICTURE)
* изображения (MORE_PHOTO, DETAIL_PICTURE)

---

### 4. ExportRowBuilder

Объединяет:

```php
[
    'PRODUCT_ID',
    'NAME',
    'QUANTITY',
    'PRICE',
    'PROPERTIES',
    'IMAGE_ABS_PATH'
]
```

---

### 5. DealProductsExportSchema

Главный маппинг.

Пример:

```php
return [
    [
        'key' => 'NAME',
        'title' => 'Наименование',
        'from' => 'PRODUCT_NAME',
    ],
    [
        'key' => 'IMAGE',
        'title' => 'Фото',
        'type' => 'image',
        'from' => 'IMAGE_ABS_PATH',
    ],
];
```

---

### 6. XlsxExporter

Использует PhpSpreadsheet:

* создает Spreadsheet
* пишет заголовки
* вставляет данные
* добавляет изображения через Drawing
* отдает файл

---

## 🖼 Работа с изображениями

Важно:

* нельзя использовать `<img>`
* нельзя использовать base64

Используется:

```php
$drawing = new Drawing();
$drawing->setPath($imagePath);
$drawing->setCoordinates('B2');
$drawing->setWorksheet($sheet);
```

---

## 🧪 Особенности реализации

### ✔ Маппинг на сервере

* централизованный
* легко расширяемый
* не зависит от frontend

---

### ✔ Поддержка разных СП

Можно реализовать:

```php
$schema = ExportSchemaRegistry::getByType($typeId);
```

---

### ✔ Безопасность

Проверяется:

* авторизация
* sessid
* доступ к СП
* доступ к сделке

---

## 🚀 Как установить

### 1. Скопировать файлы

```
/local/goodsGridDownload/
/local/ajax/
/local/php_interface/lib/Export/
```

---

### 2. Подключить в init.php

```php
require_once $_SERVER['DOCUMENT_ROOT'].'/local/goodsGridDownload/spGoods.php';
```

---

### 3. Установить PhpSpreadsheet

Если composer отсутствует:

```bash
php composer.phar require phpoffice/phpspreadsheet
```

или вручную в `/local/lib/PhpSpreadsheet`

---

## ▶️ Как использовать

1. Открыть карточку СП или сделки
2. Нажать кнопку "Скачать товары"
3. Получить `.xlsx` файл

---

## ⚠️ Ограничения

* требует доступ к файловой системе (для изображений)
* требует корректного маппинга свойств
* большие сделки могут нагружать БД

---

## 🔧 Возможные доработки

* кэширование данных товаров
* очередь генерации XLSX
* выбор колонок пользователем
* экспорт в CSV / JSON
* мультиязычные схемы

---

## 📌 Примечание

Текущая версия заменяет старую схему:

```
JS → HTML → fake XLS
```

на корректную:

```
Backend → PhpSpreadsheet → настоящий XLSX
```

Это критично для:

* изображений
* форматирования
* стабильности

---

## 📎 Исходный анализ архитектуры

См. файл:


---

## 🧱 Ключевая идея

Вся бизнес-логика экспорта должна находиться на сервере.
Frontend отвечает только за запуск процесса.
