<?php
// Единый standalone-бутстрап DLE для точек входа модуля (ajax.php, adminajax.php, cron.php).
// Поднимает $config, $db и функции DLE так же, как это делает index.php перед init.php,
// но БЕЗ рендера страницы (в отличие от include init.php). plugins.class.php сам подключает
// data/config.php + classes/mysql.php + data/dbconfig.php ($db = new db, коннект ленивый).
// Константы DATALIFEENGINE / ROOT_DIR / ENGINE_DIR должен задать вызывающий файл ДО include.
if (!defined('DATALIFEENGINE') || !defined('ENGINE_DIR')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

require_once ENGINE_DIR . '/classes/plugins.class.php';                 // → $config, $db, DB-константы
require_once \DLEPlugins::Check(ENGINE_DIR . '/modules/functions.php'); // dle_session, xfieldsload, totranslit, clear_cache, ...

if (!empty($config['date_adjust'])) {
    date_default_timezone_set($config['date_adjust']);
}

dle_session(); // → $is_logged, $member_id, $dle_login_hash (нужны admin-эндпоинту)

require_once __DIR__ . '/loader.php'; // автозагрузка классов Poiskkino\Dle + poiskkino_config()
