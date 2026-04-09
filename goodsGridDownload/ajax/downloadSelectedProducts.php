<?php

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_STATISTIC', true);
define('DisableEventsCheck', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;

// Подключаем модули Bitrix
if (!Loader::includeModule('iblock') || !Loader::includeModule('catalog'))
{
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Не удалось подключить модули iblock или catalog';
    exit;
}

// Загружаем конфиг скрытия колонок.
// Его можно редактировать отдельно, не трогая основную логику CSV.
$columnMapFile = $_SERVER['DOCUMENT_ROOT'] . '/local/goodsGridDownload/exportColumnMap.php';

$exportColumnMap = [
    'hidden_columns' => [],
    'hidden_prefixes' => [],
    'always_show_columns' => [],
];

if (file_exists($columnMapFile))
{
    $loadedColumnMap = include $columnMapFile;

    if (is_array($loadedColumnMap))
    {
        foreach ($exportColumnMap as $key => $defaultValue)
        {
            if (isset($loadedColumnMap[$key]) && is_array($loadedColumnMap[$key]))
            {
                $exportColumnMap[$key] = $loadedColumnMap[$key];
            }
        }
    }
}
// Получаем ids из запроса.
// Поддерживаем:
// 1. ids=1,2,3
// 2. ids[]=1&ids[]=2&ids[]=3
$rawIds = $_REQUEST['ids'] ?? [];
$productIds = [];

// Если пришла строка, режем по запятой
if (is_string($rawIds))
{
    $rawIds = explode(',', $rawIds);
}

// Нормализуем массив ID
if (is_array($rawIds))
{
    foreach ($rawIds as $rawId)
    {
        $id = (int)$rawId;

        if ($id > 0)
        {
            $productIds[] = $id;
        }
    }
}

// Убираем дубли и переиндексируем
$productIds = array_values(array_unique($productIds));

if (empty($productIds))
{
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Не переданы ID товаров';
    exit;
}

// Получает цену товара по типу цены.
// По твоему HTML видно, что "Розничная цена" = группа цен 1.
// Если у тебя в системе розница не 1, замени $priceTypeId.
function collectRetailPriceData(int $productId, int $priceTypeId = 1): array
{
    $result = [
        'PRICE_TYPE_ID' => $priceTypeId,
        'PRICE_ID' => null,
        'PRICE' => null,
        'CURRENCY' => null,
        'QUANTITY_FROM' => null,
        'QUANTITY_TO' => null,
        'CATALOG_GROUP_ID' => null,
        'CATALOG_GROUP_NAME' => null,
    ];

    if ($productId <= 0) {
        return $result;
    }

    // Ищем цену именно для товара/оффера по ID и типу цены.
    // Это отдельная сущность каталога, а не поле товара.
    $priceRes = CPrice::GetList(
        [],
        [
            'PRODUCT_ID' => $productId,
            'CATALOG_GROUP_ID' => $priceTypeId,
        ],
        false,
        ['nTopCount' => 1],
        [
            'ID',
            'PRODUCT_ID',
            'CATALOG_GROUP_ID',
            'CATALOG_GROUP_NAME',
            'PRICE',
            'CURRENCY',
            'QUANTITY_FROM',
            'QUANTITY_TO',
        ]
    );

    if ($price = $priceRes->Fetch()) {
        $result['PRICE_ID'] = (int)($price['ID'] ?? 0);
        $result['PRICE'] = $price['PRICE'] ?? null;
        $result['CURRENCY'] = $price['CURRENCY'] ?? null;
        $result['QUANTITY_FROM'] = $price['QUANTITY_FROM'] ?? null;
        $result['QUANTITY_TO'] = $price['QUANTITY_TO'] ?? null;
        $result['CATALOG_GROUP_ID'] = (int)($price['CATALOG_GROUP_ID'] ?? 0);
        $result['CATALOG_GROUP_NAME'] = $price['CATALOG_GROUP_NAME'] ?? null;
    }

    return $result;
}
function getCurrentSiteBaseUrl(): string
{
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443')
    );

    $scheme = $isHttps ? 'https://' : 'http://';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');

    return $scheme . $host;
}

function buildFileInfoById($fileId): ?array
{
    $fileId = (int)$fileId;

    if ($fileId <= 0)
    {
        return null;
    }

    $file = CFile::GetFileArray($fileId);

    if (!is_array($file))
    {
        return null;
    }

    $src = (string)($file['SRC'] ?? '');

    return [
        'ID' => $fileId,
        'SRC' => $src,
        'ABS_URL' => $src !== '' ? getCurrentSiteBaseUrl() . $src : '',
        'FILE_NAME' => (string)($file['FILE_NAME'] ?? ''),
        'ORIGINAL_NAME' => (string)($file['ORIGINAL_NAME'] ?? ''),
        'CONTENT_TYPE' => (string)($file['CONTENT_TYPE'] ?? ''),
        'SUBDIR' => (string)($file['SUBDIR'] ?? ''),
    ];
}
// Получает полный набор данных по одному элементу:
// 1. системные поля элемента инфоблока
// 2. пользовательские свойства
// 3. системные поля товара из catalog
function collectFullItemData(int $elementId): array
{
$result = [
    'ELEMENT_FIELDS' => [],
    'ELEMENT_PROPERTIES' => [],
    'CATALOG_FIELDS' => [],
    'PRICE_FIELDS' => [],
];

    if ($elementId <= 0)
    {
        return $result;
    }

    // Получаем элемент инфоблока
    $elementRes = CIBlockElement::GetList(
        [],
        ['ID' => $elementId],
        false,
        false,
        [
            'ID',
            'IBLOCK_ID',
            'NAME',
            'CODE',
            'XML_ID',
            'ACTIVE',
            'SORT',
            'PREVIEW_PICTURE',
            'DETAIL_PICTURE',
            'PREVIEW_TEXT',
            'DETAIL_TEXT',
            'IBLOCK_SECTION_ID',
            'DATE_CREATE',
            'TIMESTAMP_X',
            'MODIFIED_BY',
            'CREATED_BY',
        ]
    );

    $elementObject = $elementRes->GetNextElement();

    if (!$elementObject)
    {
        return $result;
    }

    // Системные поля элемента
    $fields = $elementObject->GetFields();
    $result['ELEMENT_FIELDS'] = $fields;
$result['ELEMENT_FIELDS']['PREVIEW_PICTURE_FILE'] = buildFileInfoById($fields['PREVIEW_PICTURE'] ?? 0);
$result['ELEMENT_FIELDS']['DETAIL_PICTURE_FILE'] = buildFileInfoById($fields['DETAIL_PICTURE'] ?? 0);
    $iblockId = (int)($fields['IBLOCK_ID'] ?? 0);

    // Получаем все пользовательские свойства элемента
    if ($iblockId > 0)
    {
        $propsRes = CIBlockElement::GetProperty(
            $iblockId,
            $elementId,
            ['sort' => 'asc', 'id' => 'asc'],
            []
        );

        while ($prop = $propsRes->Fetch())
        {
            // Если у свойства нет CODE, используем PROPERTY_ID
            $propKey = (string)($prop['CODE'] ?: ('PROPERTY_' . $prop['ID']));

            if (!isset($result['ELEMENT_PROPERTIES'][$propKey]))
            {
                $result['ELEMENT_PROPERTIES'][$propKey] = [
                    'META' => [
                        'ID' => (int)$prop['ID'],
                        'CODE' => (string)$prop['CODE'],
                        'NAME' => (string)$prop['NAME'],
                        'PROPERTY_TYPE' => (string)$prop['PROPERTY_TYPE'],
                        'MULTIPLE' => (string)$prop['MULTIPLE'],
                    ],
                    'VALUES' => [],
                ];
            }

            // Сохраняем каждое значение отдельно.
            // Это важно, потому что свойство может быть множественным.
 $fileInfo = null;

if ((string)($prop['PROPERTY_TYPE'] ?? '') === 'F')
{
    $fileInfo = buildFileInfoById($prop['VALUE'] ?? 0);
}

$result['ELEMENT_PROPERTIES'][$propKey]['VALUES'][] = [
    'VALUE' => $prop['VALUE'],
    'DESCRIPTION' => $prop['DESCRIPTION'] ?? null,
    'VALUE_ENUM' => $prop['VALUE_ENUM'] ?? null,
    'VALUE_XML_ID' => $prop['VALUE_XML_ID'] ?? null,
    'VALUE_SORT' => $prop['VALUE_SORT'] ?? null,
    'FILE' => $fileInfo,
];
        }
    }

    // Системные catalog-поля товара
// Системные catalog-поля товара
$catalogFields = CCatalogProduct::GetByID($elementId);

if (is_array($catalogFields))
{
    $result['CATALOG_FIELDS'] = $catalogFields;
}

// Розничная цена хранится отдельно от catalog product fields,
// поэтому получаем её отдельным запросом по типу цены.
$result['PRICE_FIELDS'] = collectRetailPriceData($elementId, 1);

return $result;
}

// Получает вариации товара.
// Важно: во второй параметр getOffersList() передаём product iblock id,
// а не offer iblock id.
function collectOffersForProduct(int $productId, int $productIblockId): array
{
    $offersData = [];

    if ($productId <= 0 || $productIblockId <= 0)
    {
        return $offersData;
    }

    // Проверяем, есть ли у товарного инфоблока торговые предложения
    $skuInfo = CCatalogSKU::GetInfoByProductIBlock($productIblockId);

    if (!is_array($skuInfo) || empty($skuInfo['IBLOCK_ID']))
    {
        return $offersData;
    }

    // Дополнительная проверка существования офферов
    $offersExistMap = CCatalogSKU::getExistOffers([$productId], $productIblockId);
    $hasOffers = !empty($offersExistMap[$productId]);

    if (!$hasOffers)
    {
        return $offersData;
    }

    // Получаем список офферов для данного товара
    $offersMap = CCatalogSKU::getOffersList(
        [$productId],
        $productIblockId,
        ['ACTIVE' => 'Y'],
        ['ID', 'IBLOCK_ID', 'NAME', 'CODE', 'XML_ID', 'ACTIVE'],
        []
    );

    if (empty($offersMap[$productId]) || !is_array($offersMap[$productId]))
    {
        return $offersData;
    }

    foreach ($offersMap[$productId] as $offer)
    {
        $offerId = (int)($offer['ID'] ?? 0);

        if ($offerId <= 0)
        {
            continue;
        }

        // Для каждой вариации собираем такой же полный набор данных,
        // как и для основного товара
        $offersData[] = collectFullItemData($offerId);
    }

    return $offersData;
}

// Превращает структуру свойств Bitrix в простые строки для CSV.
// Множественные значения склеиваются через " | ".
function flattenPropertiesForCsv(array $properties, string $prefix): array
{
    $row = [];

    foreach ($properties as $propCode => $propData)
    {
        $columnName = $prefix . 'PROP_' . $propCode;
        $values = [];

        foreach (($propData['VALUES'] ?? []) as $valueData)
        {
           // Для файловых свойств приоритет — не VALUE, а готовый URL файла.
// Если FILE.ABS_URL заполнен, в CSV пойдёт именно ссылка на картинку.
if (!empty($valueData['FILE']['ABS_URL']))
{
    $values[] = (string)$valueData['FILE']['ABS_URL'];
    continue;
}

// Для списковых свойств полезнее брать VALUE_ENUM,
// если он есть, иначе VALUE.
$value = $valueData['VALUE_ENUM'] ?? null;

if ($value === null || $value === '')
{
    $value = $valueData['VALUE'] ?? null;
}

// Если и VALUE пустое, пробуем VALUE_XML_ID
if ($value === null || $value === '')
{
    $value = $valueData['VALUE_XML_ID'] ?? null;
}

// Если значение массив, превращаем его в JSON-строку,
// чтобы CSV не развалился.
if (is_array($value))
{
    $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

// null в CSV не нужен
if ($value === null)
{
    $value = '';
}

$values[] = (string)$value;
        }

        $row[$columnName] = implode(' | ', array_filter($values, static function ($item) {
            return $item !== '';
        }));
    }

    return $row;
}

// Оставляем только полезные поля элемента для CSV.
// Технические поля вида ~NAME не тащим.

function flattenElementFieldsForCsv(array $fields, string $prefix): array
{
    $row = [];

    foreach ($fields as $key => $value)
    {
        // Отбрасываем технические дубли Bitrix с тильдой
        if (strpos((string)$key, '~') === 0)
        {
            continue;
        }

        // Если это уже подготовленная структура файла,
        // выгружаем именно абсолютный URL, а не JSON-объект.
        if (
            is_array($value)
            && isset($value['ABS_URL'])
            && array_key_exists('SRC', $value)
        ) {
            $row[$prefix . 'FIELD_' . $key] = (string)($value['ABS_URL'] ?? '');
            continue;
        }

        if (is_array($value))
        {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($value === null)
        {
            $value = '';
        }

        $row[$prefix . 'FIELD_' . $key] = (string)$value;
    }

    return $row;
}
// Превращает структуру цены в колонки CSV.
// Это нужно, чтобы и основной товар, и вариации могли отдать свою розничную цену.
function flattenPriceFieldsForCsv(array $fields, string $prefix): array
{
    $row = [];

    foreach ($fields as $key => $value)
    {
        if (is_array($value))
        {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($value === null)
        {
            $value = '';
        }

        $row[$prefix . 'PRICE_' . $key] = (string)$value;
    }

    return $row;
}

// Нормализует значение ячейки для проверки "пустая / не пустая".
// Здесь важно не потерять "0", потому что ноль — это валидное значение, а не пустота.
function normalizeCsvCellValue($value): string
{
    if (is_array($value))
    {
        $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    if ($value === null)
    {
        return '';
    }

    return trim((string)$value);
}

// Определяет, содержит ли колонка осмысленное значение.
// Пустая строка, null, [] и {} считаются пустыми.
function isCsvCellFilled($value): bool
{
    $normalized = normalizeCsvCellValue($value);

    if ($normalized === '')
    {
        return false;
    }

    if ($normalized === '[]' || $normalized === '{}')
    {
        return false;
    }

    if (strtolower($normalized) === 'null')
    {
        return false;
    }

    return true;
}

// Проверяет, нужно ли скрыть колонку по маппингу
function shouldHideCsvColumnByMap(string $columnName, array $exportColumnMap): bool
{
    if (in_array($columnName, $exportColumnMap['hidden_columns'] ?? [], true))
    {
        return true;
    }

    foreach (($exportColumnMap['hidden_prefixes'] ?? []) as $prefix)
    {
        $prefix = (string)$prefix;

        if ($prefix !== '' && strpos($columnName, $prefix) === 0)
        {
            return true;
        }
    }

    return false;
}

// Собирает финальный набор колонок:
// 1. убирает колонки, скрытые маппингом
// 2. убирает колонки, пустые у всех строк
// 3. оставляет колонки из always_show_columns
function collectFilteredCsvColumns(array $csvRows, array $exportColumnMap): array
{
    $allColumns = [];

    // Собираем вообще все колонки, которые встретились в строках
    foreach ($csvRows as $row)
    {
        foreach (array_keys($row) as $columnName)
        {
            $allColumns[$columnName] = true;
        }
    }

    $allColumns = array_keys($allColumns);
    $filteredColumns = [];

    foreach ($allColumns as $columnName)
    {
        // Сначала применяем ручной маппинг скрытия
        if (shouldHideCsvColumnByMap($columnName, $exportColumnMap))
        {
            continue;
        }

        // Если колонка помечена как "всегда показывать", сохраняем её сразу
        if (in_array($columnName, $exportColumnMap['always_show_columns'] ?? [], true))
        {
            $filteredColumns[] = $columnName;
            continue;
        }

        // Проверяем, есть ли хотя бы у одной строки непустое значение
        $hasFilledValue = false;

        foreach ($csvRows as $row)
        {
            if (!array_key_exists($columnName, $row))
            {
                continue;
            }

            if (isCsvCellFilled($row[$columnName]))
            {
                $hasFilledValue = true;
                break;
            }
        }

        // Если во всей колонке нет ни одного значения, не берём её в CSV
        if ($hasFilledValue)
        {
            $filteredColumns[] = $columnName;
        }
    }

    return $filteredColumns;
}
// Оставляем все системные поля catalog как отдельные колонки CSV
function flattenCatalogFieldsForCsv(array $fields, string $prefix): array
{
    $row = [];

    foreach ($fields as $key => $value)
    {
        if (is_array($value))
        {
            $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($value === null)
        {
            $value = '';
        }

        $row[$prefix . 'CATALOG_' . $key] = (string)$value;
    }

    return $row;
}

// Собирает одну CSV-строку из:
// 1. основного товара
// 2. одной вариации
//
// Если вариации нет, offerData = null и будут заполнены только колонки товара.
function buildCsvRowFromProductAndOffer(array $productData, ?array $offerData): array
{
    $row = [];

    // Базовые служебные колонки строки
    $row['ROW_TYPE'] = $offerData ? 'PRODUCT_WITH_OFFER' : 'SINGLE_PRODUCT';
    $row['PRODUCT_ID'] = (string)($productData['ELEMENT_FIELDS']['ID'] ?? '');
    $row['PRODUCT_NAME'] = (string)($productData['ELEMENT_FIELDS']['NAME'] ?? '');
    $row['OFFER_ID'] = $offerData ? (string)($offerData['ELEMENT_FIELDS']['ID'] ?? '') : '';
    $row['OFFER_NAME'] = $offerData ? (string)($offerData['ELEMENT_FIELDS']['NAME'] ?? '') : '';

    // Поля и свойства основного товара
$row = array_merge(
    $row,
    flattenElementFieldsForCsv($productData['ELEMENT_FIELDS'] ?? [], 'PRODUCT_'),
    flattenCatalogFieldsForCsv($productData['CATALOG_FIELDS'] ?? [], 'PRODUCT_'),
    flattenPriceFieldsForCsv($productData['PRICE_FIELDS'] ?? [], 'PRODUCT_'),
    flattenPropertiesForCsv($productData['ELEMENT_PROPERTIES'] ?? [], 'PRODUCT_')
);

    // Поля и свойства вариации, если она есть
    if ($offerData)
    {
$row = array_merge(
    $row,
    flattenElementFieldsForCsv($offerData['ELEMENT_FIELDS'] ?? [], 'OFFER_'),
    flattenCatalogFieldsForCsv($offerData['CATALOG_FIELDS'] ?? [], 'OFFER_'),
    flattenPriceFieldsForCsv($offerData['PRICE_FIELDS'] ?? [], 'OFFER_'),
    flattenPropertiesForCsv($offerData['ELEMENT_PROPERTIES'] ?? [], 'OFFER_')
);
    }

    return $row;
}

// Все строки CSV
$csvRows = [];

// Проходим по выбранным товарам
foreach ($productIds as $productId)
{
    $productData = collectFullItemData($productId);

    // Если товар не найден, просто пропускаем
    if (empty($productData['ELEMENT_FIELDS']))
    {
        continue;
    }

    $productIblockId = (int)($productData['ELEMENT_FIELDS']['IBLOCK_ID'] ?? 0);

    // Получаем вариации
    $offers = collectOffersForProduct($productId, $productIblockId);

    // Если вариации есть, каждая вариация даёт отдельную строку CSV:
    // товар + вариация 1
    // товар + вариация 2
    if (!empty($offers))
    {
        foreach ($offers as $offerData)
        {
            $csvRows[] = buildCsvRowFromProductAndOffer($productData, $offerData);
        }
    }
    else
    {
        // Если вариаций нет, даём одну строку только по самому товару
        $csvRows[] = buildCsvRowFromProductAndOffer($productData, null);
    }
}

if (empty($csvRows))
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Не удалось собрать данные по выбранным товарам';
    exit;
}

// Собираем итоговый набор колонок.
// Поскольку у разных товаров и вариаций свойства могут отличаться,
// объединяем все ключи из всех строк.
// Формируем финальный набор колонок:
// 1. убираем скрытые маппингом
// 2. убираем колонки, пустые у всех строк
$allColumns = collectFilteredCsvColumns($csvRows, $exportColumnMap);

if (empty($allColumns))
{
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'После фильтрации не осталось ни одной колонки для выгрузки';
    exit;
}

// Имя файла
$fileName = 'selected_products_' . date('Y-m-d_H-i-s') . '.csv';

// Заголовки скачивания
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $fileName . '"');
header('Pragma: no-cache');
header('Expires: 0');

// Открываем stdout
$output = fopen('php://output', 'w');

// Добавляем BOM, чтобы Excel корректно понял UTF-8
fwrite($output, "\xEF\xBB\xBF");

// Первая строка CSV — заголовки
fputcsv($output, $allColumns, ';');

// Пишем все строки
foreach ($csvRows as $row)
{
    $csvLine = [];

    foreach ($allColumns as $columnName)
    {
        $csvLine[] = isset($row[$columnName]) ? $row[$columnName] : '';
    }

    fputcsv($output, $csvLine, ';');
}

fclose($output);
exit;