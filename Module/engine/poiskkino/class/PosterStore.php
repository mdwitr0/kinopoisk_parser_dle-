<?php
// Скачивание постера фильма в uploads/<poster_subdir>/<kpId>.jpg. Постер некритичен —
// неудача не должна ронять импорт/обновление поста, но НЕ замалчивается: любая неудача
// пишется в журнал 'import' через Logger::warn (§3 impl-spec-stage5.md).

namespace Poiskkino\Dle;

class PosterStore
{
    /** @var array */
    private $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? poiskkino_config();
    }

    /**
     * Скачивает постер по $posterUrl в uploads/<poster_subdir>/<kpId>.jpg и возвращает
     * веб-путь к файлу (http_home_url из глобального DLE $config). poster_download=false
     * в конфиге модуля — штатный пропуск (null, это не ошибка). Любая другая неудача
     * (сеть, не изображение, запись на диск) — тоже null, но с Logger::warn: постер
     * некритичен, но провал должен быть виден.
     */
    public function download(int $kpId, string $posterUrl): ?string
    {
        $subdir = trim((string)($this->config['poster_subdir'] ?? ''), '/');

        return $this->store((string)$kpId, $subdir, $posterUrl, $kpId);
    }

    /**
     * Веб-путь уже скачанного постера фильма (uploads/<poster_subdir>/<kpId>.jpg), если файл лежит
     * на диске; иначе null. БЕЗ скачивания — чтобы крон переиспользовал скачанный импортом постер,
     * а не тянул его заново каждый прогон.
     */
    public function localWebPath(int $kpId): ?string
    {
        $subdir = trim((string)($this->config['poster_subdir'] ?? ''), '/');
        if ($subdir === '' || !preg_match('~^[A-Za-z0-9_-]+$~', $subdir)) {
            return null;
        }
        $slug = (string)$kpId;
        $file = rtrim(ROOT_DIR, '/') . '/uploads/' . $subdir . '/' . $slug . '.jpg';
        if (!is_file($file)) {
            return null;
        }
        global $config;
        if (empty($config['http_home_url'])) {
            return null;
        }
        return rtrim($config['http_home_url'], '/') . '/uploads/' . $subdir . '/' . $slug . '.jpg';
    }

    /**
     * Скачивает кадр эпизода (still) в uploads/<episode_still_subdir>/<seriesId>_s{season}e{episode}.jpg
     * — отдельное имя файла на каждый эпизод, чтобы кадры не перезаписывали друг друга и постер
     * серии. Возвращает веб-путь либо null (тот же контракт «некритично, но не молча», что и у
     * постеров). Используется пакетным импортом сериала как картинка поста-эпизода.
     */
    public function downloadStill(int $seriesId, int $seasonNum, int $episodeNum, string $stillUrl): ?string
    {
        $subdir = trim((string)($this->config['episode_still_subdir'] ?? ''), '/');
        $slug = $seriesId . '_s' . (int)$seasonNum . 'e' . (int)$episodeNum;

        return $this->store($slug, $subdir, $stillUrl, $seriesId);
    }

    /**
     * Общее скачивание картинки CDN в uploads/<subdir>/<slug>.jpg с проверкой, что это
     * изображение, и возвратом веб-пути. Разделяемо постерами и кадрами эпизодов; $logKpId —
     * только для журнала. Все неудачи → null + Logger::warn (картинка некритична, но провал виден).
     */
    private function store(string $slug, string $subdir, string $url, int $logKpId): ?string
    {
        if (empty($this->config['poster_download'])) {
            return null;
        }

        $logger = new Logger('import');

        if ($slug === '' || trim($url) === '') {
            $logger->warn('картинка: некорректные параметры, скачивание пропущено', ['kp_id' => $logKpId, 'slug' => $slug, 'url' => $url]);
            return null;
        }

        if (!function_exists('curl_init')) {
            // Картинка некритична по контракту этого класса — не роняем вызывающий код,
            // но отсутствие cURL для скачивания CDN-картинок обязано быть видно в логе.
            $logger->warn('картинка: расширение cURL недоступно, скачивание пропущено', ['kp_id' => $logKpId]);
            return null;
        }

        // subdir/slug — компоненты пути внутри uploads/. Жёсткий allowlist (только буквы/цифры/_/-,
        // без слэшей и точек) не даёт '..'/абсолютным путям увести запись за пределы uploads/
        // (path traversal) — независимо от того, кто и как сформировал конфиг/slug.
        if ($subdir === '' || !preg_match('~^[A-Za-z0-9_-]+$~', $subdir)) {
            $logger->warn('картинка: недопустимая подпапка uploads (разрешены только буквы/цифры/_/-), скачивание пропущено', ['kp_id' => $logKpId, 'subdir' => $subdir]);
            return null;
        }
        if (!preg_match('~^[A-Za-z0-9_-]+$~', $slug)) {
            $logger->warn('картинка: недопустимое имя файла (разрешены только буквы/цифры/_/-), скачивание пропущено', ['kp_id' => $logKpId, 'slug' => $slug]);
            return null;
        }

        $dir = rtrim(ROOT_DIR, '/') . '/uploads/' . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $logger->warn('картинка: не удалось создать директорию', ['dir' => $dir, 'kp_id' => $logKpId]);
            return null;
        }

        $body = $this->fetch($url, $logKpId, $logger);
        if ($body === null) {
            return null;
        }

        $tmp = $dir . '/.' . $slug . '.tmp';
        if (@file_put_contents($tmp, $body, LOCK_EX) === false) {
            $logger->warn('картинка: не удалось записать временный файл', ['dir' => $dir, 'kp_id' => $logKpId]);
            return null;
        }

        if (@getimagesize($tmp) === false) {
            @unlink($tmp);
            $logger->warn('картинка: скачанный файл не является изображением', ['url' => $url, 'kp_id' => $logKpId]);
            return null;
        }

        $path = $dir . '/' . $slug . '.jpg';
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $logger->warn('картинка: не удалось сохранить файл', ['path' => $path, 'kp_id' => $logKpId]);
            return null;
        }

        global $config;
        if (empty($config['http_home_url'])) {
            $logger->warn('картинка: http_home_url не задан в конфиге DLE, веб-путь не построить', ['kp_id' => $logKpId]);
            return null;
        }

        return rtrim($config['http_home_url'], '/') . '/uploads/' . $subdir . '/' . $slug . '.jpg';
    }

    /** cURL-скачивание тела ответа CDN; таймауты — из конфига модуля, SSL-верификация включена. */
    private function fetch(string $url, int $kpId, Logger $logger): ?string
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => (int)($this->config['http_connect_timeout'] ?? 10),
            CURLOPT_TIMEOUT => (int)($this->config['http_total_timeout'] ?? 30),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_HTTPHEADER => ['User-Agent: poiskkino-dle/' . POISKKINO_DLE_VERSION],
        ]);

        $body = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || $body === false) {
            $logger->warn('постер: сетевая ошибка скачивания', [
                'url' => $url, 'kp_id' => $kpId, 'curl_errno' => $errno, 'curl_error' => $error,
            ]);
            return null;
        }

        if ($status < 200 || $status >= 300) {
            $logger->warn('постер: неуспешный HTTP-статус CDN', ['url' => $url, 'kp_id' => $kpId, 'status' => $status]);
            return null;
        }

        if ($body === '') {
            $logger->warn('постер: пустой ответ CDN', ['url' => $url, 'kp_id' => $kpId]);
            return null;
        }

        return $body;
    }
}
