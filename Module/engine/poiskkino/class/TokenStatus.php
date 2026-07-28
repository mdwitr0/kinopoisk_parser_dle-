<?php
// Виджет статуса ключа: остаток/лимит/время сброса (МСК) из /v1.5/token + постоянная
// кнопка «Обновить тариф» (dashboard_url из конфига). Различает 401 «ключ не работает»
// и 403 «лимит исчерпан» — оба состояния показываются пользователю, не глотаются.

namespace Poiskkino\Dle;

class TokenStatus
{
    /** @var ApiClient */
    private $api;

    /** @var array */
    private $config;

    // $config должен описывать ТОТ ЖЕ ключ, что зашит в $api (иначе gate «ключ не задан»
    // сверялся бы с сохранённым конфигом, а не с проверяемым ключом — так ломалась кнопка
    // «Проверить» для ещё не сохранённого ключа). По умолчанию — глобальный конфиг модуля.
    public function __construct(?ApiClient $api = null, ?array $config = null)
    {
        $this->api = $api ?? new ApiClient();
        $this->config = $config ?? poiskkino_config();
    }

    /**
     * Данные для виджета: {limit, used, remaining, reset_at_msk} либо состояние ошибки ключа.
     * По умолчанию берёт короткоживущий кэш /v1.5/token (навигация между страницами модуля не ждёт
     * сеть). $forceFresh=true — для явных действий («Проверить», «Обновить показания»): живой ответ.
     */
    public function widgetData(bool $forceFresh = false): array
    {
        $config = $this->config;

        if (empty($config['api_key'])) {
            return $this->state('nokey', false, 0, 0, 0, null, 'Ключ не задан — заполните его в настройках модуля.', $config);
        }

        try {
            $info = $this->api->tokenInfoCached($forceFresh);
        } catch (ApiAuthException $e) {
            return $this->state('dead', false, 0, 0, 0, null, 'Ключ не работает — проверьте его в настройках модуля.', $config);
        } catch (ApiLimitException $e) {
            $resetAt = $e->resetAt();

            return $this->state('bad', false, 0, 0, 0, $resetAt, 'Дневной лимит запросов исчерпан' . $this->resetSuffix($resetAt) . '.', $config);
        } catch (ApiTransportException $e) {
            return $this->state('error', false, 0, 0, 0, null, 'Не удалось проверить ключ — нет связи с ПоискКино.', $config);
        } catch (\Throwable $e) {
            // Виджет по контракту никогда не бросает — непредвиденную ошибку тоже превращаем в состояние.
            return $this->state('error', false, 0, 0, 0, null, 'Не удалось проверить ключ — нет связи с ПоискКино.', $config);
        }

        $limit = (int) ($info['requestsLimit'] ?? 0);
        $used = (int) ($info['requestsUsed'] ?? 0);
        $remaining = (int) ($info['requestsRemaining'] ?? 0);
        $resetAt = isset($info['resetAt']) && is_string($info['resetAt']) ? $info['resetAt'] : null;

        // Безлимитный тариф: API отдаёт requestsLimit ~1e11. Такой ключ не «почти исчерпан»
        // (остаток ≈ весь потолок), предупреждение по доле не применяем.
        $unlimited = $limit >= (int) ($config['unlimited_threshold'] ?? 1000000000);

        $warnRatio = (float) ($config['limit_warn_ratio'] ?? 0.1);
        $ratio = $limit > 0 ? $remaining / $limit : 0.0;

        if (!$unlimited && $ratio < $warnRatio) {
            $message = 'Лимит почти исчерпан: осталось ' . $remaining . ' из ' . $limit . $this->resetSuffix($resetAt) . '.';

            return $this->state('warn', true, $limit, $used, $remaining, $resetAt, $message, $config);
        }

        $okMessage = $unlimited ? 'Ключ активен · безлимитный тариф.' : 'Ключ активен · подписка работает.';

        return $this->state('ok', true, $limit, $used, $remaining, $resetAt, $okMessage, $config);
    }

    /** Хватит ли квоты на $requests запросов с учётом резерва из конфига. */
    public function quotaSufficient(int $requests): bool
    {
        $config = $this->config;
        $reserve = (int) ($config['import_quota_reserve'] ?? 0);

        // Различаем причины отказа: реально исчерпанный лимит → false (в API идти нельзя). А вот
        // невалидный ключ (401) и сетевой сбой (transport) НЕ маскируем под «нет квоты» —
        // пробрасываем наверх, где Import::step/ajax.php вернут 401/500 с верным сообщением.
        // Иначе админ видит ложное «суточный лимит исчерпан» при мёртвом ключе или обрыве сети.
        try {
            $info = $this->api->tokenInfo();
        } catch (ApiLimitException $e) {
            return false;
        }

        $remaining = (int) ($info['requestsRemaining'] ?? 0);

        return $remaining >= $requests + $reserve;
    }

    private function resetSuffix(?string $resetAt): string
    {
        $human = $this->resetHuman($resetAt);

        return $human === '' ? '' : (', сброс в ' . $human);
    }

    /** 'HH:MM МСК' из ISO8601 resetAt; пусто, если время неизвестно или не парсится. */
    private function resetHuman(?string $resetAt): string
    {
        if ($resetAt === null || $resetAt === '') {
            return '';
        }
        try {
            $dt = new \DateTime($resetAt);
        } catch (\Exception $e) {
            return '';
        }
        $dt->setTimezone(new \DateTimeZone('Europe/Moscow'));

        return $dt->format('H:i') . ' МСК';
    }

    private function state(string $state, bool $ok, int $limit, int $used, int $remaining, ?string $resetAt, string $message, array $config): array
    {
        return [
            'state' => $state,
            'ok' => $ok,
            'unlimited' => $ok && $limit >= (int) ($config['unlimited_threshold'] ?? 1000000000),
            'limit' => $limit,
            'used' => $used,
            'remaining' => $remaining,
            'reset_at' => (string) $resetAt,
            'reset_human' => $this->resetHuman($resetAt),
            'message' => $message,
            'dashboard_url' => (string) ($config['dashboard_url'] ?? ''),
            'get_key_url' => (string) ($config['get_key_url'] ?? ''),
        ];
    }
}
