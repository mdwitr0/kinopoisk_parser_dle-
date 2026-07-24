<?php
// Точка входа секции «ПоискКино» в админпанели DLE (загружается менеджером секций).
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once ENGINE_DIR . '/poiskkino/admin/admin.php';
