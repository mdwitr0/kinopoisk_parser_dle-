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
return [];
