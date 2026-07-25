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

$poiskkinoPages = ['main', 'settings', 'import', 'log'];
$poiskkinoPage = in_array($_GET['pk_page'] ?? '', $poiskkinoPages, true) ? $_GET['pk_page'] : 'main';

include ENGINE_DIR . '/poiskkino/admin/' . $poiskkinoPage . '.php';
