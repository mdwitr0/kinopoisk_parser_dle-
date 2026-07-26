<?php
// Самообновление модуля: манифест update.json с poiskkino.dev (version/sha1/url/min_dle/
// min_php/requires_reinstall/notes[]), автопроверка при заходе в админку модуля по
// интервалу + кнопка «проверить сейчас», установка по кнопке. Перед распаковкой:
// сверка sha1 (обязательно), проверка min_php/min_dle. Распаковка только
// engine/poiskkino/*, кроме data/. requires_reinstall=true → вместо кнопки инструкция
// «переустановить плагин через менеджер». Состояние — data/update_state.json (атомарно).

namespace Poiskkino\Dle;

class SelfUpdater
{
    /** Наши ключи в data/update_state.json; ключ migrated_version принадлежит Migrations. */
    private const STATE_KEY_LAST_CHECK = 'last_check_at';
    private const STATE_KEY_REMOTE = 'remote';

    /** Разрешённые корни поставки внутри zip — только их распаковываем. */
    private const ZIP_ALLOWED_PREFIXES = ['Module/engine/poiskkino/', 'engine/poiskkino/'];

    /** Подпуть внутри поставки, который НЕ распаковывается — конфиг и состояние пользователя. */
    private const ZIP_EXCLUDED_SUBPATH = 'data/';

    /** @var array */
    private $config;

    /** @var Logger */
    private $logger;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? \poiskkino_config();
        $this->logger = new Logger('selfupdate');
    }

    /** Пора ли автопроверять манифест (state + selfupdate_check_interval_min). Нет файла — true. */
    public function dueForCheck(): bool
    {
        $state = $this->readState();
        $lastCheckAt = isset($state[self::STATE_KEY_LAST_CHECK]) ? (int)$state[self::STATE_KEY_LAST_CHECK] : 0;
        if ($lastCheckAt <= 0) {
            return true;
        }

        $intervalMin = max(0, (int)($this->config['selfupdate_check_interval_min'] ?? 0));

        return (time() - $lastCheckAt) > ($intervalMin * 60);
    }

    /**
     * Запрос манифеста, обновление state (чужие ключи не трогаем); возвращает данные удалённой
     * версии. Сеть/битый JSON — не молчим, честное исключение. last_check_at продвигаем В ЛЮБОМ
     * случае (и на успех, и на сбой) — иначе постоянно недоступный/404 манифест держал бы
     * dueForCheck() в true и слал бы блокирующий сетевой запрос на КАЖДЫЙ рендер страницы;
     * remote (последний известный манифест) обновляем только при успехе.
     */
    public function checkForUpdate(): array
    {
        $url = (string)($this->config['update_manifest_url'] ?? '');
        if ($url === '') {
            throw new \RuntimeException('update_manifest_url не задан в конфиге модуля');
        }

        // Отметку времени проверки ставим до сети: и успех, и сбой должны отодвинуть следующую
        // автопроверку на selfupdate_check_interval_min (бэкофф от недоступного манифеста).
        $state = $this->readState();
        $state[self::STATE_KEY_LAST_CHECK] = time();

        try {
            $body = $this->curlGet($url);

            $manifest = json_decode($body, true);
            if (!is_array($manifest) || !isset($manifest['version'], $manifest['sha1'], $manifest['url'])) {
                $this->logger->error('манифест обновления повреждён или не содержит обязательных полей', ['url' => $url]);
                throw new ApiTransportException('манифест обновления повреждён или не содержит обязательных полей');
            }
        } catch (\Throwable $e) {
            // Сбой не глотаем (пробрасываем наверх для показа админу), но время проверки фиксируем,
            // чтобы не долбить недоступный манифест на каждой загрузке страницы.
            $this->writeState($state);
            throw $e;
        }

        $state[self::STATE_KEY_REMOTE] = $manifest;
        $this->writeState($state);

        $this->logger->info('манифест обновления получен', ['version' => $manifest['version']]);

        return $manifest;
    }

    /** Есть ли версия новее локальной POISKKINO_DLE_VERSION. Нет сохранённого манифеста — false. */
    public function hasUpdate(): bool
    {
        $remote = $this->currentRemote();
        if ($remote === null || empty($remote['version'])) {
            return false;
        }

        return version_compare((string)$remote['version'], self::currentVersion(), '>');
    }

    /**
     * Скачать → sha1 (обязательно) → min-версии → распаковать (без data/). Лог шагов
     * возвращается в UI. Отсутствие ZipArchive/cURL — честное исключение, без фолбэка;
     * остальные ошибки (сеть, sha1, распаковка) — честно в ['ok'=>false,'message'=>...].
     */
    public function runUpdate(): array
    {
        $steps = [];
        $step = function (string $message) use (&$steps): void {
            $steps[] = $message;
            $this->logger->info($message);
        };
        $fail = function (string $message) use (&$steps): string {
            $steps[] = $message;
            $this->logger->error($message);

            return $message;
        };

        // 1) манифест — из кэша state, иначе свежий запрос (может бросить исключение — не глотаем).
        $remote = $this->currentRemote();
        if ($remote === null) {
            $step('локального манифеста нет — запрашиваю update_manifest_url');
            $remote = $this->checkForUpdate();
        }
        $step('версия в манифесте: ' . (string)($remote['version'] ?? '?'));

        // 2) гейт новизны — в самом методе, а не только в UI (скрытая кнопка). Иначе повторный
        // или устаревший вызов selfupdate_run (старая вкладка, кэш state с прежним манифестом,
        // откат релиза на сервере) переустановил бы ту же или более старую версию поверх боевых
        // файлов зря — с рисками распаковки. Ставим только если версия строго новее установленной.
        $remoteVersion = (string)($remote['version'] ?? '');
        if ($remoteVersion === '' || version_compare($remoteVersion, self::currentVersion(), '>') !== true) {
            $message = $fail('версия в манифесте (' . ($remoteVersion !== '' ? $remoteVersion : '?')
                . ') не новее установленной ' . self::currentVersion() . ' — переустановка не требуется');

            return ['steps' => $steps, 'ok' => false, 'needs_reinstall' => false, 'message' => $message];
        }

        // 3) требует переустановки через менеджер плагинов DLE — автоматически не ставим.
        if (!empty($remote['requires_reinstall'])) {
            $message = $fail(
                'версия ' . (string)($remote['version'] ?? '') . ' требует переустановки плагина через менеджер '
                . 'плагинов DLE (меняются XML-хуки/SQL). Скачайте архив и переустановите вручную: '
                . (string)($remote['url'] ?? '')
            );

            return ['steps' => $steps, 'ok' => false, 'needs_reinstall' => true, 'message' => $message];
        }

        // 4) минимальные версии PHP/DLE. min_dle не блокирует, если версию DLE не определить.
        $minPhp = (string)($remote['min_php'] ?? '');
        if ($minPhp !== '' && version_compare(PHP_VERSION, $minPhp, '<')) {
            $message = $fail('версия PHP ' . PHP_VERSION . ' ниже требуемой ' . $minPhp . ' — обновление не установлено');

            return ['steps' => $steps, 'ok' => false, 'needs_reinstall' => false, 'message' => $message];
        }

        $minDle = (string)($remote['min_dle'] ?? '');
        if ($minDle !== '') {
            $dleVersion = $this->currentDleVersion();
            if ($dleVersion === null) {
                $step('версия DLE не определена — проверка min_dle пропущена (не блокирует установку)');
            } elseif (version_compare($dleVersion, $minDle, '<')) {
                $message = $fail('версия DLE ' . $dleVersion . ' ниже требуемой ' . $minDle . ' — обновление не установлено');

                return ['steps' => $steps, 'ok' => false, 'needs_reinstall' => false, 'message' => $message];
            }
        }

        // 5) без ZipArchive/cURL самообновление невозможно — честное исключение, не тихая деградация.
        if (!class_exists('ZipArchive')) {
            throw new \RuntimeException('расширение ZipArchive недоступно — самообновление невозможно');
        }
        self::assertCurlAvailable();

        // 6) скачивание архива во временный файл (внутри data/, недоступной веб-серверу).
        $url = (string)($remote['url'] ?? '');
        try {
            $zipPath = $this->downloadZip($url);
        } catch (\Throwable $e) {
            $message = $fail('скачивание архива обновления не удалось: ' . $e->getMessage());

            return ['steps' => $steps, 'ok' => false, 'needs_reinstall' => false, 'message' => $message];
        }
        $step('архив скачан: ' . $url);

        try {
            // 7) sha1 — обязательная сверка, несовпадение — стоп без установки.
            $expectedSha1 = strtolower((string)($remote['sha1'] ?? ''));
            $actualSha1Raw = sha1_file($zipPath);
            $actualSha1 = $actualSha1Raw !== false ? strtolower($actualSha1Raw) : '';

            if ($expectedSha1 === '' || $actualSha1 === '' || $actualSha1 !== $expectedSha1) {
                throw new \RuntimeException('sha1 архива не совпал с манифестом');
            }
            $step('sha1 архива подтверждён');

            // 8) выборочная распаковка (engine/poiskkino/* и Module/engine/poiskkino/*, кроме data/).
            $extracted = $this->extractModuleFiles($zipPath);
            $step('распаковано файлов: ' . $extracted);
        } catch (\Throwable $e) {
            @unlink($zipPath);
            $message = $fail('установка обновления прервана: ' . $e->getMessage());

            return ['steps' => $steps, 'ok' => false, 'needs_reinstall' => false, 'message' => $message];
        }

        // 9) временный zip удаляется после успешной установки.
        @unlink($zipPath);
        $step('временный архив удалён');

        $this->logger->info('обновление установлено', ['version' => $remote['version'] ?? '?']);

        return ['steps' => $steps, 'ok' => true, 'needs_reinstall' => false, 'message' => 'обновление установлено'];
    }

    /** Локальная версия модуля (POISKKINO_DLE_VERSION из version.php). */
    public static function currentVersion(): string
    {
        return POISKKINO_DLE_VERSION;
    }

    /** Последний сохранённый манифест из state либо null, если проверок ещё не было. */
    private function currentRemote(): ?array
    {
        $state = $this->readState();
        $remote = $state[self::STATE_KEY_REMOTE] ?? null;

        return is_array($remote) ? $remote : null;
    }

    /** Версия DLE из глобального $config (ядро DLE, НЕ poiskkino_config()) — вне DLE-контекста недоступна. */
    private function currentDleVersion(): ?string
    {
        global $config;

        if (empty($config['version_id'])) {
            return null;
        }

        return (string)$config['version_id'];
    }

    /** Скачивание zip во временный файл в data/ (закрыта .htaccess, уже писабельна под config/state). */
    private function downloadZip(string $url): string
    {
        if ($url === '') {
            throw new \RuntimeException('в манифесте не указан url архива обновления');
        }

        $dir = dirname(self::stateFilePath());
        $tmp = @tempnam($dir, 'pkupd_');
        if ($tmp === false) {
            throw new \RuntimeException('не удалось создать временный файл для загрузки архива в ' . $dir);
        }

        $this->curlDownloadToFile($url, $tmp);

        return $tmp;
    }

    /**
     * Транзакционная распаковка записей под ZIP_ALLOWED_PREFIXES (кроме ZIP_EXCLUDED_SUBPATH)
     * в реальную папку модуля. Фаза 1: читаем ВСЕ целевые файлы в память и валидируем пути —
     * на диск ничего не пишем, поэтому битый на чтении архив не трогает боевой код. Фаза 2:
     * пишем каждый файл атомарно (tmp+rename — конкурентный require не увидит усечённый файл),
     * сохраняя прежнее содержимое в бэкап. Любая ошибка на любом файле → полный откат уже
     * записанных (восстановить старое / удалить созданное) и исключение: боевой код не остаётся
     * в необратимом гибридном состоянии новая+старая версия. Возвращает число записанных файлов.
     */
    private function extractModuleFiles(string $zipPath): int
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('архив обновления повреждён или не открывается');
        }

        $moduleRoot = realpath(__DIR__ . '/..');
        if ($moduleRoot === false) {
            $zip->close();
            throw new \RuntimeException('не удалось определить корень модуля для распаковки');
        }

        // Фаза 1 — читаем и валидируем всё, ничего не записывая.
        $files = []; // relative => content
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if ($name === false || substr($name, -1) === '/') {
                continue; // запись каталога — создаётся неявно вместе с файлом внутри него
            }

            $relative = $this->relativeModulePath($name);
            if ($relative === null) {
                continue; // вне engine/poiskkino/* или внутри data/ — не наш файл
            }

            $content = $zip->getFromIndex($i);
            if ($content === false) {
                $zip->close();
                throw new \RuntimeException('не удалось прочитать файл из архива: ' . $name);
            }

            $files[$relative] = $content;
        }
        $zip->close();

        if (empty($files)) {
            throw new \RuntimeException('в архиве нет файлов модуля (engine/poiskkino/*) — установка отменена');
        }

        // Фаза 2 — атомарная запись с бэкапом и откатом всего набора при любой ошибке.
        $backups = []; // destPath => ['existed' => bool, 'content' => ?string]
        $written = [];
        try {
            foreach ($files as $relative => $content) {
                $destPath = $moduleRoot . '/' . $relative;
                $destDir = dirname($destPath);
                if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                    throw new \RuntimeException('не удалось создать каталог: ' . $destDir);
                }

                if (is_file($destPath)) {
                    $prev = file_get_contents($destPath);
                    $backups[$destPath] = ['existed' => true, 'content' => $prev === false ? null : $prev];
                } else {
                    $backups[$destPath] = ['existed' => false, 'content' => null];
                }

                $this->atomicWrite($destPath, $content);
                $written[] = $destPath;
            }
        } catch (\Throwable $e) {
            $this->rollbackWrites($written, $backups);
            throw $e;
        }

        return count($written);
    }

    /** Атомарная запись: tmp рядом с целью (та же ФС для rename) + rename — без рваного чтения. */
    private function atomicWrite(string $destPath, string $content): void
    {
        $tmp = $destPath . '.pktmp' . getmypid();
        if (file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            throw new \RuntimeException('не удалось записать временный файл: ' . $tmp);
        }
        if (!@rename($tmp, $destPath)) {
            @unlink($tmp);
            throw new \RuntimeException('не удалось заменить файл: ' . $destPath);
        }
    }

    /** Откат частично применённого обновления: восстановить прежнее содержимое / удалить созданное. */
    private function rollbackWrites(array $written, array $backups): void
    {
        foreach (array_reverse($written) as $destPath) {
            $backup = $backups[$destPath] ?? null;
            if ($backup === null) {
                continue;
            }
            if ($backup['existed']) {
                // Файл был — восстанавливаем прежнее содержимое (тоже атомарно). Если снять бэкап
                // не удалось (content === null), оставляем как есть — удалять существовавший файл нельзя.
                if ($backup['content'] !== null) {
                    $tmp = $destPath . '.pkrb' . getmypid();
                    if (file_put_contents($tmp, $backup['content']) !== false) {
                        @rename($tmp, $destPath);
                    } else {
                        @unlink($tmp);
                    }
                }
            } else {
                @unlink($destPath); // файла раньше не было — удаляем созданный
            }
        }
        $this->logger->warn('обновление откатано после ошибки записи', ['reverted' => count($written)]);
    }

    /**
     * Путь внутри модуля для записи архива, если она относится к нашей поставке и не
     * лежит в data/; иначе null (запись пропускается). Защита от directory traversal.
     */
    private function relativeModulePath(string $entryName): ?string
    {
        $normalized = str_replace('\\', '/', $entryName);
        $relative = null;

        foreach (self::ZIP_ALLOWED_PREFIXES as $prefix) {
            if (strpos($normalized, $prefix) === 0) {
                $relative = substr($normalized, strlen($prefix));
                break;
            }
        }

        if ($relative === null || $relative === '') {
            return null;
        }

        // Регистронезависимо: на регистронезависимой ФС (Windows/IIS, macOS) 'Data/' == 'data/',
        // и запись под другим регистром иначе прошла бы в защищённый data/ в обход исключения.
        if (strncasecmp($relative, self::ZIP_EXCLUDED_SUBPATH, strlen(self::ZIP_EXCLUDED_SUBPATH)) === 0) {
            return null; // data/ — конфиг и состояние пользователя, самообновление не трогает
        }

        if (strpos($relative, '..') !== false) {
            $this->logger->warn('запись архива с недопустимым путём пропущена', ['entry' => $entryName]);

            return null;
        }

        return $relative;
    }

    /** GET манифеста: SSL-верификация включена, таймауты из конфига, 1 ретрай на сеть/5xx (§4/§6). */
    private function curlGet(string $url): string
    {
        self::assertCurlAvailable();

        $lastError = '';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => (int)($this->config['http_connect_timeout'] ?? 10),
                CURLOPT_TIMEOUT => (int)($this->config['http_total_timeout'] ?? 30),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => [
                    'User-Agent: poiskkino-dle/' . self::currentVersion(),
                    'Accept: application/json',
                ],
            ]);

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);

            if ($body !== false && $errno === 0 && $httpCode >= 200 && $httpCode < 300) {
                return $body;
            }

            $lastError = $error !== '' ? $error : ('HTTP ' . $httpCode);
            $retryable = $errno !== 0 || $httpCode >= 500;
            if (!$retryable || $attempt >= 2) {
                break;
            }
        }

        throw new ApiTransportException('запрос манифеста обновления не удался: ' . $lastError);
    }

    /** Скачивание файла: та же политика ретраев/таймаутов/SSL, что и curlGet(). */
    private function curlDownloadToFile(string $url, string $destPath): void
    {
        self::assertCurlAvailable();

        $lastError = '';
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $fp = @fopen($destPath, 'wb');
            if ($fp === false) {
                throw new \RuntimeException('не удалось открыть временный файл для записи: ' . $destPath);
            }

            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_FILE => $fp,
                CURLOPT_CONNECTTIMEOUT => (int)($this->config['http_connect_timeout'] ?? 10),
                CURLOPT_TIMEOUT => (int)($this->config['http_total_timeout'] ?? 30),
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_HTTPHEADER => ['User-Agent: poiskkino-dle/' . self::currentVersion()],
            ]);

            $ok = curl_exec($ch);
            $errno = curl_errno($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_error($ch);
            curl_close($ch);
            fclose($fp);

            if ($ok !== false && $errno === 0 && $httpCode >= 200 && $httpCode < 300) {
                return;
            }

            $lastError = $error !== '' ? $error : ('HTTP ' . $httpCode);
            $retryable = $errno !== 0 || $httpCode >= 500;
            if (!$retryable || $attempt >= 2) {
                break;
            }
        }

        @unlink($destPath);
        throw new ApiTransportException('скачивание архива обновления не удалось: ' . $lastError);
    }

    private static function assertCurlAvailable(): void
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('расширение cURL недоступно — самообновление невозможно');
        }
    }

    /** Файла может не быть до первой проверки — это штатно, не ошибка. */
    private function readState(): array
    {
        $file = self::stateFilePath();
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
     * Атомарная запись (tmp + rename). $state приходит уже читай-модифицируй-пиши —
     * чужие ключи (например migrated_version от Migrations) сохраняются как есть.
     */
    private function writeState(array $state): void
    {
        $file = self::stateFilePath();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            throw new \RuntimeException('нет каталога data/ для update_state.json: ' . $dir);
        }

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

    private static function stateFilePath(): string
    {
        return __DIR__ . '/../data/update_state.json';
    }
}
