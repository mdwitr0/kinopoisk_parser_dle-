<?php
// Хук show.full: дописывает в страницу новости JS-вызов ленивого чекера (POST news_id
// на engine/poiskkino/ajax.php), если update_on включён и пост есть в таблице связок.
// Дорогая работа здесь запрещена — только дешёвая инъекция скрипта.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// Каркас (этап 4): инъекция появится на этапе 5 вместе с логикой ajax.php.
