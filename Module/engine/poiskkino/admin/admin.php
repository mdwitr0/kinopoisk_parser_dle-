<?php
// Роутер админки модуля: main (виджет ключа/лимита + обновления модуля) / settings
// (ключ, маппинги, поведение) / import (список ID + прогресс) / log (журналы).
// Нативная стилистика админки DLE, без сторонних UI-библиотек.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once ENGINE_DIR . '/poiskkino/loader.php';

$poiskkinoPages = ['main', 'settings', 'import', 'log'];
$poiskkinoPage = in_array($_GET['pk_page'] ?? '', $poiskkinoPages, true) ? $_GET['pk_page'] : 'main';

include ENGINE_DIR . '/poiskkino/admin/' . $poiskkinoPage . '.php';
