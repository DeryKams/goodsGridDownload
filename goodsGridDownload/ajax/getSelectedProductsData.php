<?php

define('NO_KEEP_STATISTIC', true);
define('NO_AGENT_STATISTIC', true);
define('DisableEventsCheck', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Loader;

header('Content-Type: application/json; charset=utf-8');

// Базовый шаблон ответа
$response = [
    'success' => false,
    'message' => '',
    'inputIds' => [],
    'products' => [],
    'rows' => [],
];

// Подключаем нужные модули
if (!Loader::includeModule('iblock') || !Loader::includeModule('catalog'))
{
    $response['message'] = 'Не удалось подключить модули iblock или catalog';
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Получаем ids из запроса.
// Поддерживаем и массив ids[], и строку "1,2,3"
$rawIds = $_REQUEST['ids'] ?? [];
$productIds = [];

// Если пришла строка, превращаем её в массив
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

// Убираем дубли
$productIds = array_values(array_unique($productIds));
$response['inputIds'] = $productIds;

if (empty($productIds))
{
    $response['message'] = 'Не переданы ID товаров';
    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// Собирает базовый URL сайта.
// Нужен, чтобы в CSV уходил полный URL картинки, а не относительный путь.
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

// Превращает файловый ID Битрикс в нормальную структуру файла.
// Это основной шаг, который убирает проблему "в CSV уходит только ID".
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
// Собирает все данные по одному товару или одной вариации:
// 1. системные поля элемента инфоблока
// 2. пользовательские свойства
// 3. системные каталожные поля
function collectFullItemData(int $elementId): array
{
    $result = [
        'ELEMENT_FIELDS' => [],
        'ELEMENT_PROPERTIES' => [],
        'CATALOG_FIELDS' => [],
    ];

    if ($elementId <= 0)
    {
        return $result;
    }

    // Получаем сам элемент инфоблока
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
// Дополнительно раскладываем системные картинки элемента в отдельную структуру.
// Иначе PREVIEW_PICTURE и DETAIL_PICTURE остаются просто числовыми ID.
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
            // Используем CODE, а если его нет - fallback на PROPERTY_ID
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

            // Сохраняем каждое значение свойства отдельно,
            // чтобы не потерять DESCRIPTION, VALUE_ENUM, VALUE_XML_ID и т.д.
            // Если свойство файловое, сразу превращаем ID файла в структуру с URL.
// Тогда дальше в CSV сможем выгружать не число, а ссылку на изображение.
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

    // Системные каталожные поля товара
    $catalogFields = CCatalogProduct::GetByID($elementId);

    if (is_array($catalogFields))
    {
        $result['CATALOG_FIELDS'] = $catalogFields;
    }

    return $result;
}

// Получает все вариации товара.
// На вход даём ID основного товара и его IBLOCK_ID.
function collectOffersForProduct(int $productId, int $productIblockId): array
{
    $offersData = [];

    if ($productId <= 0 || $productIblockId <= 0)
    {
        return $offersData;
    }

    // Сначала проверяем, есть ли у этого инфоблока SKU-связка
    $skuInfo = CCatalogSKU::GetInfoByProductIBlock($productIblockId);

    if (!is_array($skuInfo) || empty($skuInfo['IBLOCK_ID']))
    {
        return $offersData;
    }

    // Дополнительная диагностика:
    // метод getExistOffers тоже ждёт product ID и product iblock ID
    $offersExistMap = CCatalogSKU::getExistOffers([$productId], $productIblockId);
    $hasOffers = !empty($offersExistMap[$productId]);

    if (!$hasOffers)
    {
        return $offersData;
    }

    // ВАЖНО:
    // Второй параметр getOffersList() — это product iblock id,
    // а не offer iblock id.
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

        // Для каждой вариации получаем:
        // системные поля элемента + свойства + системные catalog поля
        $offersData[] = collectFullItemData($offerId);
    }

    return $offersData;
}

// Основной цикл по выбранным товарам
foreach ($productIds as $productId)
{
    $productData = collectFullItemData($productId);

    // Если товар вообще не найден - пропускаем
    if (empty($productData['ELEMENT_FIELDS']))
    {
        continue;
    }

    $productIblockId = (int)($productData['ELEMENT_FIELDS']['IBLOCK_ID'] ?? 0);

    // Получаем вариации товара
    $offers = collectOffersForProduct($productId, $productIblockId);

    // Сохраняем полную структуру по товару
    $productBlock = [
        'PRODUCT_ID' => $productId,
        'HAS_OFFERS' => !empty($offers),
        'PRODUCT' => $productData,
        'OFFERS' => $offers,
    ];

    $response['products'][] = $productBlock;

    // Формируем итоговую "плоскую" структуру rows в нужном тебе виде:
    // 1) характеристики основного товара - вариация 1
    // 2) характеристики основного товара - вариация 2
    //
    // Если вариаций нет, просто отдаём сам товар.
    if (!empty($offers))
    {
        foreach ($offers as $offerData)
        {
            $response['rows'][] = [
                'TYPE' => 'PRODUCT_WITH_OFFER',
                'PRODUCT_ID' => $productId,
                'PRODUCT' => $productData,
                'OFFER' => $offerData,
            ];
        }
    }
    else
    {
        $response['rows'][] = [
            'TYPE' => 'SINGLE_PRODUCT',
            'PRODUCT_ID' => $productId,
            'PRODUCT' => $productData,
            'OFFER' => null,
        ];
    }
}

$response['success'] = true;

if (empty($response['products']))
{
    $response['message'] = 'Товары по переданным ID не найдены';
}
else
{
    $response['message'] = 'Данные товаров успешно собраны';
}

echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);