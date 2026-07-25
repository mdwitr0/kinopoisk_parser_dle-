<?php
// Публичный эндпоинт ленивого чекера: POST news_id со страницы новости → Updater::checkNews.
// Абьюз ограничен по построению: TTL и completed-гейты в Updater не дают дёргать API
// чаще time_check независимо от частоты вызовов (last_check_at пишется ДО запроса к API).
define('DATALIFEENGINE', true);
define('ROOT_DIR', realpath(__DIR__ . '/../..'));
define('ENGINE_DIR', ROOT_DIR . '/engine');

include_once __DIR__ . '/boot.php';

header('Content-Type: application/json; charset=utf-8');

$newsId = isset($_POST['news_id']) ? (int)$_POST['news_id'] : 0;
if ($newsId <= 0) {
    echo json_encode(['ok' => false]);
    exit;
}

// Ответ намеренно минимальный (fire-and-forget) — фронту результат чекера не нужен,
// внутренние детали (action/reason) наружу не отдаём, чтобы не палить структуру данных.
try {
    (new \Poiskkino\Dle\Updater())->checkNews($newsId);
} catch (\Throwable $e) {
    // checkNews сам ловит штатные ошибки (лимит/сеть/невалидный ключ) и не бросает наружу —
    // сюда попадает только неожиданное. Логируем, но пользователю всё равно отвечаем ok:
    // это фоновый маячок, не критичный путь, шуметь фронту незачем.
    (new \Poiskkino\Dle\Logger('update'))->error('ajax чекер: неожиданная ошибка', [
        'news_id' => $newsId,
        'error' => $e->getMessage(),
    ]);
}

echo json_encode(['ok' => true]);
