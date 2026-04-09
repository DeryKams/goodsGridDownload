<?php

defined('B_PROLOG_INCLUDED') || die;

use Bitrix\Main\Application;

// Не делаем повторную регистрацию обработчика
if (!defined('GOODS_GRID_DOWNLOAD_BOOTSTRAP_REGISTERED'))
{
    define('GOODS_GRID_DOWNLOAD_BOOTSTRAP_REGISTERED', true);

    AddEventHandler('main', 'OnEpilog', static function () {
        // Берём именно REQUEST_URI, потому что на каталогах и SEF-страницах
        // это надёжнее для отладки, чем некоторые абстракции Bitrix request path
        $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');

        // Ограничиваемся только страницами каталога CRM
        // Твой реальный URL:
        // /crm/catalog/list/78/?IBLOCK_ID=14...
        if (strpos($requestUri, '/crm/catalog/') !== 0) {
            return;
        }

        // Путь до frontend-скрипта
        $jsRel = '/local/goodsGridDownload/js/catalogGridDownload.js';
        $jsAbs = $_SERVER['DOCUMENT_ROOT'] . $jsRel;

        // Если файла нет, сразу пишем заметный лог в браузер
        if (!file_exists($jsAbs)) {
            echo '<script>console.log("[goodsGridDownload] JS file not found: ' . CUtil::JSEscape($jsAbs) . '");</script>';
            return;
        }

        $version = (string)filemtime($jsAbs);
        $jsUrl = $jsRel . '?v=' . $version;

        // Это диагностический лог.
        // Если его нет в консоли, значит bootstrap вообще не дошёл до вывода страницы.
        echo '<script>console.log("[goodsGridDownload] bootstrap rendered");</script>';

        // Подключаем внешний JS напрямую, без промежуточных механизмов.
        // Так проще увидеть его в HTML и в network.
        echo '<script src="' . htmlspecialcharsbx($jsUrl) . '"></script>';

        // После подключения файла запускаем несколько попыток монтирования,
        // потому что toolbar Bitrix может дорисоваться не сразу.
        echo '<script>
            BX.ready(function () {
                console.log("[goodsGridDownload] BX.ready fired");

                var attempts = 0;
                var maxAttempts = 120;

                var timer = setInterval(function () {
                    attempts++;

                    if (
                        window.MycrmCatalogGridDownload
                        && typeof window.MycrmCatalogGridDownload.mount === "function"
                    ) {
                        window.MycrmCatalogGridDownload.mount({
    apiUrl: "/local/goodsGridDownload/ajax/getSelectedProductsData.php"
});

                        console.log("[goodsGridDownload] mount attempt:", attempts, "mounted:", mounted);

                        if (mounted || attempts > maxAttempts) {
                            clearInterval(timer);
                        }

                        return;
                    }

                    console.log("[goodsGridDownload] API not ready yet, attempt:", attempts);

                    if (attempts > maxAttempts) {
                        clearInterval(timer);
                    }
                }, 400);
            });
        </script>';
    });
}