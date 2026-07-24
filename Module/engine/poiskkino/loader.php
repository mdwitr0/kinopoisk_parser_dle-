<?php
// Автозагрузка классов модуля и доступ к конфигу. Подключается всеми точками входа
// (админка, ajax, cron, хуки).
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

include_once __DIR__ . '/version.php';

spl_autoload_register(static function ($class) {
    $prefix = 'Poiskkino\\Dle\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $file = __DIR__ . '/class/' . substr($class, strlen($prefix)) . '.php';
    if (is_file($file)) {
        include_once $file;
    }
});

/**
 * Конфиг модуля: пользовательский data/config.php поверх data/config.defaults.php.
 * Пользовательского файла нет до первого сохранения настроек — это штатно.
 */
function poiskkino_config(): array
{
    static $config = null;
    if ($config !== null) {
        return $config;
    }

    $defaults = include __DIR__ . '/data/config.defaults.php';
    $userFile = __DIR__ . '/data/config.php';
    $user = is_file($userFile) ? include $userFile : [];

    $config = array_merge($defaults, is_array($user) ? $user : []);
    return $config;
}
