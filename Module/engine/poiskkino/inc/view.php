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

// На PHP ниже 7.1 модуль не активируется (loader.php выставил флаг). Классы модуля на таком PHP
// не определены — не трогаем их, но тег навигации всё равно гасим пустым, чтобы {poiskkino-nav}
// не остался литералом в вёрстке новости. Причина записана в error_log сервера — не тихо.
if (!defined('POISKKINO_DLE_ACTIVE') || !POISKKINO_DLE_ACTIVE) {
    if (isset($tpl) && is_object($tpl) && method_exists($tpl, 'set')) {
        $tpl->set('{poiskkino-nav}', '');
    }
    return;
}

// Хук show.full крутится на КАЖДОМ просмотре новости для ЛЮБОГО посетителя. Плагин НЕ имеет права
// уронить страницу новости в белый экран: любой сбой модуля (ошибка БД, битые данные связки, чужая
// версия DLE, PHP-несовместимость) обязан деградировать в пустой блок навигации + честную запись в
// журнал, но сама новость должна отрендериться. Поэтому вся работа — под catch(\Throwable). Это НЕ
// тихий фолбэк: ошибка громко пишется в лог; молча теряется только НАШ необязательный блок навигации,
// а не страница посетителя. Тег {poiskkino-nav} выставляем ВСЕГДА (пустым по умолчанию), иначе он
// остался бы литералом в шаблоне вебмастера.
$poiskkinoNavHtml = '';
$poiskkinoNewsId = isset($row['id']) ? (int)$row['id'] : 0;
try {
    if ($poiskkinoNewsId > 0) {
        $poiskkinoLinkTable = new \Poiskkino\Dle\LinkTable();
        $poiskkinoLink = $poiskkinoLinkTable->byNewsId($poiskkinoNewsId);
        if ($poiskkinoLink && (int)($poiskkinoLink['kp_id'] ?? 0) > 0) {
            $poiskkinoTree = $poiskkinoLinkTable->allByKpId((int)$poiskkinoLink['kp_id']);
            $poiskkinoHome = isset($config['http_home_url']) ? (string)$config['http_home_url'] : '';
            $poiskkinoNavHtml = \Poiskkino\Dle\Nav::render($poiskkinoLink, $poiskkinoTree, $poiskkinoHome);
        }
    }
} catch (\Throwable $poiskkinoErr) {
    $poiskkinoNavHtml = '';
    // Логгер тоже под защитой — даже сбой логирования не должен уронить страницу новости.
    try {
        (new \Poiskkino\Dle\Logger('api'))->error('навигация show.full не построена: ' . $poiskkinoErr->getMessage(), ['news_id' => $poiskkinoNewsId]);
    } catch (\Throwable $poiskkinoIgnore) {
    }
}
if (isset($tpl) && is_object($tpl) && method_exists($tpl, 'set')) {
    $tpl->set('{poiskkino-nav}', $poiskkinoNavHtml);
} elseif ($poiskkinoNavHtml !== '') {
    // Хук рассчитан на позицию, где $tpl (шаблон fullstory) уже создан во всех DLE 14–20. Если это
    // допущение сломалось (правка ядра/сдвиг точки вставки), готовый блок навигации потерялся бы молча
    // и {poiskkino-nav} остался бы литералом в вёрстке. Не глотаем: честно логируем (только когда было
    // что вставлять — у обычного поста html пуст, шум не нужен).
    try {
        (new \Poiskkino\Dle\Logger('api'))->warn('навигация не вставлена: $tpl->set недоступен на show.full', ['news_id' => $poiskkinoNewsId]);
    } catch (\Throwable $poiskkinoIgnore) {
    }
}
