<?php
// Хук show.full: дописывает в страницу новости JS-вызов ленивого чекера (POST news_id
// на engine/poiskkino/ajax.php), если update_on включён и пост есть в таблице связок.
// Дорогая работа здесь запрещена — только дешёвая инъекция скрипта.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// XML-хук вставляет этот include ПЕРЕД "$category_id = intval( $row['category'] );" в
// show.full.php — на этой позиции переменная $news_id ещё не объявлена (она появляется
// намного позже в файле), а $row (текущий пост из БД) уже загружен и используется с самого
// начала show.full.php. Поэтому id новости берём из $row['id'], а не из $news_id.
include_once ENGINE_DIR . '/poiskkino/loader.php';

$poiskkinoCfg = poiskkino_config();
if (empty($poiskkinoCfg['update_on'])) {
    return;
}

$poiskkinoNewsId = isset($row['id']) ? (int)$row['id'] : 0;
if ($poiskkinoNewsId <= 0) {
    return;
}

$poiskkinoLink = (new \Poiskkino\Dle\LinkTable())->byNewsId($poiskkinoNewsId);
if (!$poiskkinoLink || (int)$poiskkinoLink['completed'] !== 0) {
    return;
}

if ((time() - (int)$poiskkinoLink['last_check_at']) <= (int)$poiskkinoCfg['time_check'] * 3600) {
    return;
}

// Пост «созрел» — впрыскиваем крошечный маячок (не блокирует рендер страницы, ничего не
// рисует). news_id и URL уходят в JS через json_encode — корректное экранирование для
// JS-строкового контекста (это не HTML-атрибут).
$poiskkinoAjaxUrl = $config['http_home_url'] . 'engine/poiskkino/ajax.php';
echo '<script>(function(){'
    . 'var u=' . json_encode($poiskkinoAjaxUrl) . ',n=' . json_encode((string)$poiskkinoNewsId) . ';'
    . 'if(navigator.sendBeacon){var fd=new FormData();fd.append("news_id",n);navigator.sendBeacon(u,fd);}'
    . 'else if(window.fetch){var f=new FormData();f.append("news_id",n);fetch(u,{method:"POST",keepalive:true,body:f});}'
    . '})();</script>';
