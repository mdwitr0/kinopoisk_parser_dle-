<?php
// Журнал модуля: однострочные записи, ротация при 5 МБ (храним 5 файлов).
// Журналы: update (данные), import, cron, selfupdate, api.

namespace Poiskkino\Dle;

class Logger
{
    /** Дефолты (переопределяются log_max_size_bytes / log_rotation_slots в конфиге модуля). */
    private const DEFAULT_MAX_SIZE_BYTES = 5 * 1024 * 1024;
    private const DEFAULT_ROTATION_SLOTS = 5;

    /** @var string */
    private $channel;

    /** @var int */
    private $maxSizeBytes;

    /** @var int */
    private $rotationSlots;

    public function __construct(string $channel)
    {
        $this->channel = $channel;
        // Конфиг memoized (poiskkino_config), поэтому читаем один раз в конструкторе — не на каждую запись.
        $config = \poiskkino_config();
        $this->maxSizeBytes = max(1, (int)($config['log_max_size_bytes'] ?? self::DEFAULT_MAX_SIZE_BYTES));
        $this->rotationSlots = max(1, (int)($config['log_rotation_slots'] ?? self::DEFAULT_ROTATION_SLOTS));
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function warn(string $message, array $context = []): void
    {
        $this->write('WARN', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /** Последние $lines строк канала (пустой массив, если файла нет). */
    public static function tail(string $channel, int $lines = 200): array
    {
        $file = self::filePathFor($channel);
        if ($lines <= 0 || !is_file($file)) {
            return [];
        }

        $content = @file($file, FILE_IGNORE_NEW_LINES);
        if ($content === false) {
            error_log('poiskkino[' . $channel . ']: не удалось прочитать журнал ' . $file);
            return [];
        }

        return array_slice($content, -$lines);
    }

    /** Стирает журнал канала вместе с ротированными файлами (.1..log_rotation_slots). */
    public static function clear(string $channel): void
    {
        $slots = max(1, (int)(\poiskkino_config()['log_rotation_slots'] ?? self::DEFAULT_ROTATION_SLOTS));
        $file = self::filePathFor($channel);
        self::unlinkOrLog($file, $channel);
        for ($i = 1; $i <= $slots; $i++) {
            self::unlinkOrLog($file . '.' . $i, $channel);
        }
    }

    private static function unlinkOrLog(string $file, string $channel): void
    {
        if (is_file($file) && @unlink($file) === false) {
            error_log('poiskkino[' . $channel . ']: не удалось удалить файл журнала ' . $file);
        }
    }

    private function write(string $level, string $message, array $context): void
    {
        $line = $this->formatLine($level, $message, $context);
        $file = self::filePathFor($this->channel);
        $dir = dirname($file);

        if (!is_dir($dir)) {
            // Директория log/ поставляется вместе с модулем; отсутствие — FS-ошибка, не молчим.
            error_log('poiskkino: директория журналов отсутствует (' . $dir . '): ' . $line);
            return;
        }

        $this->rotateIfNeeded($file);

        if (@file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            error_log('poiskkino: запись в журнал не удалась (' . $file . '): ' . $line);
        }
    }

    private function formatLine(string $level, string $message, array $context): string
    {
        $line = sprintf(
            '[%s] %s %s: %s',
            date('Y-m-d H:i:s'),
            $level,
            $this->channel,
            $this->collapse($message)
        );

        if (!empty($context)) {
            $json = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json === false) {
                $json = '{"_json_error":"' . json_last_error_msg() . '"}';
            }
            $line .= ' ' . $this->collapse($json);
        }

        return $line;
    }

    /** Схлопывает переносы строк/повторные пробелы — журнал обязан быть однострочным. */
    private function collapse(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    private function rotateIfNeeded(string $file): void
    {
        if (!is_file($file) || filesize($file) < $this->maxSizeBytes) {
            return;
        }

        $overflow = $file . '.' . $this->rotationSlots;
        if (is_file($overflow)) {
            unlink($overflow);
        }

        for ($i = $this->rotationSlots - 1; $i >= 1; $i--) {
            $from = $file . '.' . $i;
            if (is_file($from)) {
                rename($from, $file . '.' . ($i + 1));
            }
        }

        rename($file, $file . '.1');
    }

    private static function filePathFor(string $channel): string
    {
        return __DIR__ . '/../log/poiskkino-' . $channel . '.log';
    }
}
