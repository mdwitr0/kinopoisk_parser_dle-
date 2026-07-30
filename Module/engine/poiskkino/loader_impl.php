<?php
// Реализация загрузчика модуля: подключается из loader.php ТОЛЬКО после гейта версии PHP.
// Здесь допустим синтаксис PHP 7.1+ (типы возврата, nullable-параметры) — на более старом PHP
// этот файл не подключается вовсе, поэтому не способен уронить страницу parse-ошибкой.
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

    $user = [];
    if (is_file($userFile)) {
        $loaded = include $userFile;
        if (is_array($loaded)) {
            $user = $loaded;
        } else {
            // Файл есть, но вернул не массив (порча/ручная правка вопреки «не редактировать») —
            // НЕ молчим: канон запрещает тихий откат на дефолт при невалидных данных. Модульный
            // Logger тут нельзя (он сам читает poiskkino_config → рекурсия на незавершённом кэше),
            // поэтому честный сигнал через error_log.
            error_log('poiskkino: data/config.php повреждён (ожидался array, получен '
                . gettype($loaded) . ') — применяются значения по умолчанию');
        }
    }

    $config = array_merge($defaults, $user);
    return $config;
}
