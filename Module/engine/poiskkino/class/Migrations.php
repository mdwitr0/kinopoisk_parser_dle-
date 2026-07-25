<?php
// Применение PHP-миграций (../migrations.php) при заходе в админку новой версии модуля:
// сравнение с applied-версией в data/update_state.json (ключ migrated_version), выполнение
// шагов по возрастанию version_compare, атомарная запись версии после КАЖДОГО успешного шага
// (чтобы упавший шаг N не заставлял перевыполнять уже применённые 1..N-1 на следующем заходе).
// Отдельно от XML/SQL самообновления (SelfUpdater, requires_reinstall) — только простые ALTER,
// не требующие переустановки плагина.

namespace Poiskkino\Dle;

class Migrations
{
    private const STATE_KEY = 'migrated_version';
    private const BASELINE_VERSION = '0.0.0';

    /**
     * Идемпотентный запуск: без шагов выше применённой версии — no-op. Ошибка шага
     * логируется в канал selfupdate и прерывает прогон (не глотаем) — версии выше
     * упавшего шага не применяются и не сохраняются.
     */
    public static function run(): void
    {
        global $db;

        $pending = self::pendingSteps(self::loadSteps(), self::readAppliedVersion());
        if (empty($pending)) {
            return;
        }

        foreach ($pending as $version => $step) {
            try {
                $step($db);
            } catch (\Throwable $e) {
                (new Logger('selfupdate'))->error('миграция ' . $version . ' провалена: ' . $e->getMessage(), [
                    'version' => $version,
                ]);
                return;
            }

            self::writeAppliedVersion((string)$version);
        }
    }

    /** Загрузка шагов из migrations.php: ['X.Y.Z' => callable($db)]. Формат не наш — не молчим. */
    private static function loadSteps(): array
    {
        $file = __DIR__ . '/../migrations.php';
        if (!is_file($file)) {
            throw new \RuntimeException('migrations.php не найден: ' . $file);
        }

        $steps = include $file;
        if (!is_array($steps)) {
            throw new \RuntimeException('migrations.php вернул не массив шагов');
        }

        return $steps;
    }

    /** Шаги строго новее применённой версии, отсортированные по возрастанию. */
    private static function pendingSteps(array $steps, string $appliedVersion): array
    {
        $pending = [];
        foreach ($steps as $version => $step) {
            if (version_compare((string)$version, $appliedVersion, '>')) {
                $pending[(string)$version] = $step;
            }
        }

        uksort($pending, 'version_compare');

        return $pending;
    }

    private static function readAppliedVersion(): string
    {
        $state = self::readState();

        return isset($state[self::STATE_KEY]) && is_string($state[self::STATE_KEY])
            ? $state[self::STATE_KEY]
            : self::BASELINE_VERSION;
    }

    /** Файла может не быть до первого сохранения состояния — это штатно, не ошибка. */
    private static function readState(): array
    {
        $file = self::stateFile();
        if (!is_file($file)) {
            return [];
        }

        $raw = file_get_contents($file);
        if ($raw === false || $raw === '') {
            return [];
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : [];
    }

    /**
     * Атомарная запись (tmp + rename), остальные ключи файла — состояние SelfUpdater
     * (version/updated_at/sha1/...) — сохраняются как есть, перезаписывается только наш ключ.
     */
    private static function writeAppliedVersion(string $version): void
    {
        $file = self::stateFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            throw new \RuntimeException('нет каталога data/ для update_state.json: ' . $dir);
        }

        $state = self::readState();
        $state[self::STATE_KEY] = $version;

        $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            throw new \RuntimeException('не удалось сериализовать update_state.json');
        }

        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $json) === false) {
            throw new \RuntimeException('не удалось записать tmp-файл update_state.json');
        }

        if (!rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('не удалось переименовать tmp-файл update_state.json');
        }
    }

    private static function stateFile(): string
    {
        return __DIR__ . '/../data/update_state.json';
    }
}
