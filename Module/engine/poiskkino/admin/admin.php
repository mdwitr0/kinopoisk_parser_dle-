<?php
// Роутер админки модуля: main (виджет ключа/лимита + обновления модуля) / settings
// (ключ, маппинги, поведение) / import (список ID + прогресс) / log (журналы).
// Нативная стилистика админки DLE, без сторонних UI-библиотек.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once ENGINE_DIR . '/poiskkino/loader.php';

// Version-gated PHP-миграции при заходе в админку новой версии модуля (простые ALTER без
// переустановки XML). Ошибки шагов логируются внутри и не должны рушить админку.
try {
    \Poiskkino\Dle\Migrations::run();
} catch (\Throwable $e) {
    (new \Poiskkino\Dle\Logger('selfupdate'))->error('запуск миграций провален: ' . $e->getMessage());
}

// Admin-AJAX (?pk_ajax=1): обрабатываем прямо здесь — в аутентифицированном контексте admin.php
// ($is_logged/$member_id/$dle_login_hash уже подняты admin-init, не-админы отсечены). Обработчик
// гасит буферы админ-скина, ставит JSON-заголовок и завершает запрос (exit). Standalone-эндпоинт
// так не может: dle_session() лишь стартует сессию, идентификацию делает sitelogin.php в admin-init.
if (isset($_REQUEST['pk_ajax'])) {
    include __DIR__ . '/ajax.php';
    exit;
}

// ID-поля связи должны существовать всегда — само-восстановление при заходе в админку модуля (после
// ajax-выхода, чтобы не дёргать на каждый запрос поиска); заодно чистим устаревшие поля прошлых версий.
// Дешёвый идемпотентный гейт: заводит/чистит только недостающее. Сбой (DLE 2026 без автосоздания, нет
// прав на xfields.txt) приходит и исключением, и в массиве 'errors' — логируем оба, не глотаем молча.
try {
    $pkFieldsResult = \Poiskkino\Dle\Xfields::ensureConfiguredFieldsIfMissing(poiskkino_config());
    if (!empty($pkFieldsResult['errors'])) {
        (new \Poiskkino\Dle\Logger('api'))->warn('провижен полей модуля: ' . implode('; ', $pkFieldsResult['errors']));
    }
} catch (\Throwable $e) {
    (new \Poiskkino\Dle\Logger('api'))->error('провижен полей модуля провален: ' . $e->getMessage());
}

$poiskkinoPages = ['main', 'settings', 'import', 'log'];
$poiskkinoPage = in_array($_GET['pk_page'] ?? '', $poiskkinoPages, true) ? $_GET['pk_page'] : 'main';

include ENGINE_DIR . '/poiskkino/admin/' . $poiskkinoPage . '.php';
