<?php
// Обработчик крона (включается корневым шимом poiskkino_cron.php): проверка секрета
// из POST-тела → Updater::cronRun. При исчерпанном лимите — остановка прогона с логом
// (логирование — внутри Updater::cronRun).
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once __DIR__ . '/boot.php';

header('Content-Type: application/json; charset=utf-8');

// На PHP ниже 7.1 модуль не активируется (loader.php выставил флаг) — классы модуля не определены.
// Отдаём честную ошибку планировщику, а не роняем эндпоинт в неперехватываемый фатал.
if (!defined('POISKKINO_DLE_ACTIVE') || !POISKKINO_DLE_ACTIVE) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'php_version']);
    exit;
}

// Секрет — только в теле POST (не в GET, не оседает в логах веб-серверов). Пустой секрет
// в конфиге ТОЖЕ запрещает доступ: hash_equals('', '') вернул бы true, поэтому пустой
// настроенный секрет проверяем отдельно — крон не должен молча "работать" без него.
$configuredSecret = (string)(poiskkino_config()['cron_secret'] ?? '');
$providedSecret = (string)($_POST['secret'] ?? '');

if ($configuredSecret === '' || !hash_equals($configuredSecret, $providedSecret)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden']);
    exit;
}

$summary = (new \Poiskkino\Dle\Updater())->cronRun();

echo json_encode(['ok' => true, 'summary' => $summary]);
