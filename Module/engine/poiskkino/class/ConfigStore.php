<?php
// Чтение/сохранение пользовательского конфига модуля (data/config.php). Дефолты — в
// data/config.defaults.php (не трогаем), пользовательский файл содержит только
// переопределённые ключи и накладывается поверх дефолтов в poiskkino_config().

namespace Poiskkino\Dle;

class ConfigStore
{
    /** Действующий конфиг (дефолты + пользовательские значения) — обёртка над poiskkino_config(). */
    public static function current(): array
    {
        return \poiskkino_config();
    }

    /**
     * Сливает $userValues поверх уже сохранённых пользовательских ключей и атомарно
     * перезаписывает data/config.php. Отсутствие файла — штатно (создаётся первым save()).
     */
    public static function save(array $userValues): bool
    {
        $file = self::filePath();
        $dir = dirname($file);

        $existing = is_file($file) ? include $file : [];
        if (!is_array($existing)) {
            // Файл есть, но вернул не массив (порча/ручная правка) — не молчим: иначе merge
            // потерял бы прежние ключи бесследно. Сигналим и продолжаем с пустой базы.
            if (is_file($file)) {
                (new Logger('api'))->error('сохранение config.php: существующий файл повреждён (не массив), прежние значения не будут учтены', ['type' => gettype($existing)]);
            }
            $existing = [];
        }

        $merged = array_merge($existing, $userValues);
        $php = "<?php\n"
            . "// Пользовательские настройки модуля ПоискКино поверх data/config.defaults.php.\n"
            . "// Файл перезаписывается ConfigStore::save() — руками не редактировать.\n"
            . 'return ' . var_export($merged, true) . ";\n";

        if (!is_dir($dir) || !is_writable($dir)) {
            (new Logger('api'))->error('сохранение config.php: директория недоступна для записи', ['dir' => $dir]);
            return false;
        }

        $tmp = @tempnam($dir, 'pkcfg_');
        if ($tmp === false) {
            (new Logger('api'))->error('сохранение config.php: не удалось создать временный файл');
            return false;
        }

        if (@file_put_contents($tmp, $php, LOCK_EX) === false) {
            @unlink($tmp);
            (new Logger('api'))->error('сохранение config.php: запись во временный файл не удалась');
            return false;
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            (new Logger('api'))->error('сохранение config.php: rename временного файла в data/config.php не удался');
            return false;
        }

        return true;
    }

    private static function filePath(): string
    {
        return __DIR__ . '/../data/config.php';
    }
}
