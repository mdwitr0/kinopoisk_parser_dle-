<?php
// PHP-миграции с version-gate: шаги применяются по возрастанию версий при первом заходе
// в админку новой версии модуля. Для изменений, не требующих переустановки XML
// (простые ALTER, конверсии конфига). Изменения хуков/крупного SQL — через
// requires_reinstall в манифесте релиза.
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

// 'X.Y.Z' => callable(\dle_mysql $db): void — применяется, если сохранённая версия ниже.
return [
    // 0.2.0 — колонки/индекс для постов-эпизодов пакетного импорта сериала. На свежих
    // установках их создаёт CREATE TABLE из poiskkino.xml; здесь — ALTER для уже стоящих
    // таблиц. MySQL 8.0 не знает ADD COLUMN IF NOT EXISTS, поэтому наличие проверяем сами
    // (SHOW COLUMNS/INDEX): шаг обязан быть идемпотентным — Migrations помечает версию
    // применённой только при успехе, повторный ALTER существующей колонки уронил бы прогон.
    '0.2.0' => static function ($db): void {
        $table = PREFIX . '_poiskkino_news';

        $cols = [];
        foreach ((array) $db->super_query('SHOW COLUMNS FROM `' . $table . '`', true) as $col) {
            if (isset($col['Field'])) {
                $cols[$col['Field']] = true;
            }
        }

        $add = [];
        if (empty($cols['season_num'])) {
            $add[] = 'ADD COLUMN `season_num` INT UNSIGNED NULL DEFAULT NULL AFTER `is_series`';
        }
        if (empty($cols['episode_num'])) {
            $add[] = 'ADD COLUMN `episode_num` INT UNSIGNED NULL DEFAULT NULL AFTER `season_num`';
        }
        if (!empty($add)) {
            $db->query('ALTER TABLE `' . $table . '` ' . implode(', ', $add));
        }

        $hasIndex = false;
        foreach ((array) $db->super_query('SHOW INDEX FROM `' . $table . '`', true) as $idx) {
            if (($idx['Key_name'] ?? '') === 'idx_episode') {
                $hasIndex = true;
                break;
            }
        }
        if (!$hasIndex) {
            $db->query('ALTER TABLE `' . $table . '` ADD KEY `idx_episode` (`kp_id`, `season_num`, `episode_num`)');
        }
    },
];
