<?php
// Обработчик крона (включается шимом engine/ajax/poiskkino_cron.php): проверка секрета
// из POST-тела → Updater::cronRun. При исчерпанном лимите — остановка прогона с логом.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once __DIR__ . '/loader.php';

header('Content-Type: application/json; charset=utf-8');
// Каркас (этап 4): честный ответ вместо тихого no-op.
http_response_code(503);
echo json_encode(['error' => 'not_implemented']);
