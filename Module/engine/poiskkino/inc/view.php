<?php
// Хук show.full: отдаёт в шаблон полной новости блок ДИНАМИЧЕСКОЙ навигации сериала
// {poiskkino-nav} — сезоны/серии/пагинация строятся на лету из таблицы связей по kp_id поста
// (хранимых полей-списков нет). Дорогой работы тут нет: 1–2 индексированных запроса.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// XML-хук вставляет этот include ПЕРЕД "$category_id = intval( $row['category'] );" в show.full.php —
// на этой позиции $news_id ещё не объявлена, а $row (текущий пост) уже загружен, и $tpl (шаблон
// fullstory) уже создан: его set() накапливается до финального compile. Поэтому id новости берём из
// $row['id'], а тег навигации отдаём через $tpl->set('{poiskkino-nav}', ...).
include_once ENGINE_DIR . '/poiskkino/loader.php';

$poiskkinoNewsId = isset($row['id']) ? (int)$row['id'] : 0;
$poiskkinoLinkTable = new \Poiskkino\Dle\LinkTable();
$poiskkinoLink = $poiskkinoNewsId > 0 ? $poiskkinoLinkTable->byNewsId($poiskkinoNewsId) : null;

// Динамическая навигация. Строим блок по дереву связок сериала (kp_id) и отдаём в тег
// {poiskkino-nav}. Тег выставляем ВСЕГДА (пустым, если пост не из сериала) — иначе незаполненный
// {poiskkino-nav} остался бы в шаблоне вебмастера литералом.
$poiskkinoNavHtml = '';
if ($poiskkinoLink && (int)($poiskkinoLink['kp_id'] ?? 0) > 0) {
    $poiskkinoTree = $poiskkinoLinkTable->allByKpId((int)$poiskkinoLink['kp_id']);
    $poiskkinoHome = isset($config['http_home_url']) ? (string)$config['http_home_url'] : '';
    $poiskkinoNavHtml = \Poiskkino\Dle\Nav::render($poiskkinoLink, $poiskkinoTree, $poiskkinoHome);
}
if (isset($tpl) && is_object($tpl) && method_exists($tpl, 'set')) {
    $tpl->set('{poiskkino-nav}', $poiskkinoNavHtml);
} elseif ($poiskkinoNavHtml !== '') {
    // Хук рассчитан на позицию, где $tpl (шаблон fullstory) уже создан во всех DLE 14–19. Если это
    // допущение сломалось (правка ядра/сдвиг точки вставки), готовый блок навигации потерялся бы молча
    // и {poiskkino-nav} остался бы литералом в вёрстке. Не глотаем: честно логируем (только когда было
    // что вставлять — у обычного поста html пуст, шум не нужен).
    (new \Poiskkino\Dle\Logger('api'))->warn('навигация не вставлена: $tpl->set недоступен на show.full', ['news_id' => $poiskkinoNewsId]);
}
