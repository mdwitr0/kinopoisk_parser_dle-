<?php
// Роутер админки модуля: main (виджет ключа/лимита + обновления модуля) / settings
// (ключ, маппинги, поведение) / import (список ID + прогресс) / log (журналы).
// Нативная стилистика админки DLE, без сторонних UI-библиотек.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once ENGINE_DIR . '/poiskkino/loader.php';

// На PHP ниже 7.1 модуль не активируется (loader.php выставил флаг) — его классы на таком PHP
// не определены, и обращение к ним уронило бы админку. Показываем причину и что делать, останавливаемся.
if (!defined('POISKKINO_DLE_ACTIVE') || !POISKKINO_DLE_ACTIVE) {
    echo '<div class="alert alert-danger">Модуль ПоискКино требует PHP 7.1 или новее. На сервере сейчас PHP ' . htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8') . '. Обновите версию PHP в панели управления хостингом, затем откройте раздел снова.</div>';
    return;
}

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
// Дешёвый идемпотентный гейт: заводит/чистит только недостающее. Сбой (DLE 19+ без автосоздания, нет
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

// Раздел админки модуля не должен ронять всю админку DLE в белый экран при внутреннем сбое —
// честно показываем ошибку в UI и пишем в журнал, но страница остаётся. Не тихий фолбэк: видно и там,
// и там. (Парс-ошибку самого файла раздела try/catch не поймает — но файлы модуля проходят php -l.)
try {
    include ENGINE_DIR . '/poiskkino/admin/' . $poiskkinoPage . '.php';
} catch (\Throwable $e) {
    try {
        (new \Poiskkino\Dle\Logger('api'))->error('раздел админки «' . $poiskkinoPage . '» упал: ' . $e->getMessage());
    } catch (\Throwable $ignore) {
    }
    echo '<div class="alert alert-danger">Раздел модуля временно недоступен из-за внутренней ошибки — подробности в журнале модуля (ПоискКино → Журнал). ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</div>';
}
