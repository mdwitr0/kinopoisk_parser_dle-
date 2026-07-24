<?php
// Настройки: API-ключ (с проверкой через /v1.5/token при сохранении), маппинг полей
// (селекты из живого списка xfields сайта + автопредложение), genre_map по справочнику
// жанров, исключённые категории, time_check/update_on/update_completed/poster_download,
// крон (секрет + пример команды).
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

echo '<div class="box"><div class="box-body">Настройки: в разработке (этап 5).</div></div>';
