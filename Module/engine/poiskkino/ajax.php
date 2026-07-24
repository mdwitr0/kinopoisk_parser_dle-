<?php
// Публичный эндпоинт ленивого чекера: POST news_id со страницы новости → Updater::checkNews.
// Абьюз ограничен по построению: TTL и completed-гейты в Updater не дают дёргать API
// чаще time_check независимо от частоты вызовов.
define('DATALIFEENGINE', true);
define('ROOT_DIR', realpath(__DIR__ . '/../..'));
define('ENGINE_DIR', ROOT_DIR . '/engine');

include_once __DIR__ . '/loader.php';

header('Content-Type: application/json; charset=utf-8');
// Каркас (этап 4): логика чекера не реализована — честный ответ вместо тихого no-op.
http_response_code(503);
echo json_encode(['error' => 'not_implemented']);
