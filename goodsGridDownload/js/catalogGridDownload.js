(function (window) {
    'use strict';

    // Защита от повторного объявления модуля
    if (window.MycrmCatalogGridDownload) {
        return;
    }

    window.MycrmCatalogGridDownload = (function () {
        const BUTTON_ID = 'catalog-grid-download-btn';

        function notify(text) {
            if (
                window.BX &&
                BX.UI &&
                BX.UI.Notification &&
                BX.UI.Notification.Center
            ) {
                BX.UI.Notification.Center.notify({
                    content: text
                });
            } else {
                alert(text);
            }
        }

        // Получаем ID выделенных строк грида.
        // В DOM они приходят как E6544, E5812 и т.д.
        // Для backend нужен чистый числовой ID: 6544, 5812...
        function getSelectedIds() {
            return Array.from(
                document.querySelectorAll('tr.main-grid-row.main-grid-row-checked')
            ).map(function (row) {
                const rowId = String(row.dataset.id || '').trim();
                const numericId = rowId.replace(/^E/, '');
                const parsedId = parseInt(numericId, 10);

                return Number.isNaN(parsedId) ? null : parsedId;
            }).filter(function (id) {
                return id !== null;
            });
        }

        // Ищем системную кнопку настроек справа,
        // чтобы вставить нашу кнопку рядом с ней
        function findSettingsButton() {
            return document.querySelector(
                '.ui-toolbar-right-buttons > button.ui-btn.ui-btn-icon-setting'
            );
        }

        // Запасной контейнер, если кнопка настроек ещё не отрисована,
        // но сам блок уже есть
        function findToolbar() {
            return document.querySelector('.ui-toolbar-right-buttons');
        }

        // Отправляем выбранные ID на backend и получаем
        // основной товар + его свойства + вариации + свойства вариаций
        function requestSelectedProductsData(ids, apiUrl) {
            return new Promise(function (resolve, reject) {
                // Если BX.ajax доступен, используем штатный битриксовый AJAX
                if (window.BX && BX.ajax) {
                    BX.ajax({
                        url: apiUrl,
                        method: 'POST',
                        dataType: 'json',
                        data: {
                            ids: ids
                        },
                        onsuccess: function (response) {
                            let parsedResponse = response;

                            // Иногда Bitrix может вернуть строку,
                            // поэтому дополнительно пытаемся распарсить JSON вручную
                            if (typeof parsedResponse === 'string') {
                                try {
                                    parsedResponse = JSON.parse(parsedResponse);
                                } catch (error) {
                                    reject(new Error('Не удалось распарсить JSON-ответ backend'));
                                    return;
                                }
                            }

                            resolve(parsedResponse);
                        },
                        onfailure: function (error) {
                            reject(error || new Error('Ошибка AJAX-запроса'));
                        }
                    });

                    return;
                }

                // Фоллбек через fetch, если вдруг BX.ajax недоступен
                fetch(apiUrl, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                    },
                    body: buildQueryString({
                        ids: ids
                    })
                })
                    .then(function (response) {
                        return response.json();
                    })
                    .then(function (data) {
                        resolve(data);
                    })
                    .catch(function (error) {
                        reject(error);
                    });
            });
        }

        // Превращаем объект в query string для fetch fallback
        function buildQueryString(data) {
            const parts = [];

            Object.keys(data).forEach(function (key) {
                const value = data[key];

                if (Array.isArray(value)) {
                    value.forEach(function (item) {
                        parts.push(
                            encodeURIComponent(key + '[]') + '=' + encodeURIComponent(String(item))
                        );
                    });

                    return;
                }

                parts.push(
                    encodeURIComponent(key) + '=' + encodeURIComponent(String(value))
                );
            });

            return parts.join('&');
        }

        // Создаём icon-only кнопку.
        // Здесь специально НЕ используем ui-btn-text,
        // потому что в твоём интерфейсе он ломал иконку и давал чёрный квадрат.
        function createButton(apiUrl) {
            const btn = document.createElement('button');

            btn.id = BUTTON_ID;
            btn.type = 'button';
            btn.title = 'Получить данные выбранных товаров';
            btn.setAttribute('aria-label', 'Получить данные выбранных товаров');

            // Стиль максимально близкий к системной кнопке справа
            btn.className =
                'ui-btn ui-btn-light-border ui-icon-set__scope ui-btn-collapsed ' +
                '--air ui-btn-no-caps --style-outline ui-btn-sm';

            // Иконка download в виде inline SVG.
            // Это работает в обычном injected JS без Vue и без сборки frontend.
            btn.innerHTML =
                '<span class="goods-grid-download-icon" ' +
                    'style="display:inline-flex;align-items:center;justify-content:center;width:14px;height:14px;">' +
                    '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" ' +
                        'style="display:block;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round;">' +
                        '<path d="M12 4v10"></path>' +
                        '<path d="M8.5 10.5L12 14l3.5-3.5"></path>' +
                        '<path d="M5 18h14"></path>' +
                    '</svg>' +
                '</span>';

            btn.addEventListener('click', function (event) {
    event.preventDefault();

    const ids = getSelectedIds();

    console.log('[goodsGridDownload] selected ids:', ids);
    console.table(ids);

    window.mycrmSelectedCatalogIds = ids;

    if (!ids.length) {
        notify('Нет выбранных товаров');
        return;
    }

    notify('Формирую CSV...');

    const csvUrl = '/local/goodsGridDownload/ajax/downloadSelectedProducts.php';
    window.location.href = csvUrl + '?ids=' + encodeURIComponent(ids.join(','));
});

            return btn;
        }

        // Вставляем кнопку рядом с системной кнопкой настроек
        // или в правый toolbar, если кнопка настроек ещё не найдена
        function mount(options) {
            if (document.getElementById(BUTTON_ID)) {
                return true;
            }

            const settingsButton = findSettingsButton();
            const toolbar = findToolbar();

            if (!settingsButton && !toolbar) {
                return false;
            }

            const apiUrl =
                (options && options.apiUrl)
                    ? String(options.apiUrl)
                    : '/local/goodsGridDownload/ajax/getSelectedProductsData.php';

            const button = createButton(apiUrl);

            if (settingsButton) {
                settingsButton.insertAdjacentElement('afterend', button);
                return true;
            }

            if (toolbar) {
                toolbar.appendChild(button);
                return true;
            }

            return false;
        }

        return {
            mount: mount,
            getSelectedIds: getSelectedIds,
            requestSelectedProductsData: requestSelectedProductsData
        };
    })();
})(window);