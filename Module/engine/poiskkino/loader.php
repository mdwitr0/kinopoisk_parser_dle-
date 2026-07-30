<?php
// Единая точка входа модуля (админка, ajax, cron, хуки). ПЕРВЫМ делом — гейт версии PHP.
// Весь остальной код модуля (loader_impl.php + class/*) написан на синтаксисе PHP 7.1+
// (типы возврата, nullable-параметры). На PHP ниже 7.1 такой файл не скомпилировался бы и
// уронил бы В БЕЛЫЙ ЭКРАН всю страницу DLE, куда вклеен хук (редактор новости, показ полной
// новости): parse error возникает ДО исполнения и не перехватывается try/catch. Поэтому ЭТОТ
// файл держим на минимальном синтаксисе (совместимом с PHP 5.x), а тяжёлый код грузим отдельным
// require ПОСЛЕ гейта — PHP не парсит цель require, пока исполнение до неё не дошло.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// POISKKINO_DLE_ACTIVE — флаг «модуль загрузился и работоспособен на этой версии PHP».
// Хуки (inc/news.php, inc/view.php) обязаны проверить его ПЕРЕД обращением к функциям/классам
// модуля: на слишком старом PHP они не определены, и обращение уронило бы страницу сайта.
if (version_compare(PHP_VERSION, '7.1.0', '<')) {
    if (!defined('POISKKINO_DLE_ACTIVE')) {
        define('POISKKINO_DLE_ACTIVE', false);
    }
    error_log('poiskkino: PHP ' . PHP_VERSION . ' ниже требуемого 7.1 — модуль не активирован');
    return;
}

if (!defined('POISKKINO_DLE_ACTIVE')) {
    define('POISKKINO_DLE_ACTIVE', true);
}

require_once __DIR__ . '/loader_impl.php';
