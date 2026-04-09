//Скрипт содержится в /local/goodsGridDownload/
// Кнопка скачивания выбранных товаров из грида каталога CRM
// Подключение кнопки скачивания для грида каталога
$goodsGridDownloadBootstrap = $_SERVER['DOCUMENT_ROOT'] . '/local/goodsGridDownload/bootstrap.php';

if (file_exists($goodsGridDownloadBootstrap))
{
    require_once $goodsGridDownloadBootstrap;
}