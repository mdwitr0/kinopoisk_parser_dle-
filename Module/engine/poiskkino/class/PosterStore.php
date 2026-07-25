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
        if (empty($this->config['poster_download'])) {
            return null;
        }

        $logger = new Logger('import');

        if ($kpId <= 0 || trim($posterUrl) === '') {
            $logger->warn('постер: некорректные параметры, скачивание пропущено', ['kp_id' => $kpId, 'url' => $posterUrl]);
            return null;
        }

        if (!function_exists('curl_init')) {
            // Постер некритичен по контракту этого класса — не роняем вызывающий код,
            // но отсутствие cURL для скачивания CDN-картинок обязано быть видно в логе.
            $logger->warn('постер: расширение cURL недоступно, скачивание пропущено', ['kp_id' => $kpId]);
            return null;
        }

        $subdir = trim((string)($this->config['poster_subdir'] ?? ''), '/');
        if ($subdir === '') {
            $logger->warn('постер: poster_subdir не задан в конфиге, скачивание пропущено', ['kp_id' => $kpId]);
            return null;
        }

        // poster_subdir — одна подпапка внутри uploads/. Жёсткий allowlist (только буквы/цифры/_/-,
        // без слэшей и точек) не даёт '..'/абсолютным путям увести запись постера за пределы
        // uploads/ (path traversal) — независимо от того, кто и как сформировал конфиг.
        if (!preg_match('~^[A-Za-z0-9_-]+$~', $subdir)) {
            $logger->warn('постер: недопустимый poster_subdir (разрешены только буквы/цифры/_/-), скачивание пропущено', ['kp_id' => $kpId, 'subdir' => $subdir]);
            return null;
        }

        $dir = rtrim(ROOT_DIR, '/') . '/uploads/' . $subdir;
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $logger->warn('постер: не удалось создать директорию', ['dir' => $dir, 'kp_id' => $kpId]);
            return null;
        }

        $body = $this->fetch($posterUrl, $kpId, $logger);
        if ($body === null) {
            return null;
        }

        $tmp = $dir . '/.' . $kpId . '.tmp';
        if (@file_put_contents($tmp, $body, LOCK_EX) === false) {
            $logger->warn('постер: не удалось записать временный файл', ['dir' => $dir, 'kp_id' => $kpId]);
            return null;
        }

        if (@getimagesize($tmp) === false) {
            @unlink($tmp);
            $logger->warn('постер: скачанный файл не является изображением', ['url' => $posterUrl, 'kp_id' => $kpId]);
            return null;
        }

        $path = $dir . '/' . $kpId . '.jpg';
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $logger->warn('постер: не удалось сохранить файл', ['path' => $path, 'kp_id' => $kpId]);
            return null;
        }

        global $config;
        if (empty($config['http_home_url'])) {
            $logger->warn('постер: http_home_url не задан в конфиге DLE, веб-путь не построить', ['kp_id' => $kpId]);
            return null;
        }

        return rtrim($config['http_home_url'], '/') . '/uploads/' . $subdir . '/' . $kpId . '.jpg';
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
