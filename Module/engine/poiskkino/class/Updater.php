<?php
// Обновление данных поста (ленивый чекер и крон): гейты по цене ДО похода в API
// (модуль включён → пост в таблице связок → не completed → TTL time_check истёк),
// last_check_at пишется до запроса (защита от шторма). Сериалы: сравнение seasonsInfo
// и status со снапшотом; status=completed → completed=1 (если update_completed выкл).
// fail_count: 3 не-лимитных провала подряд → пауза до ручного сброса; 403 не считается.

namespace Poiskkino\Dle;

class Updater
{
    /** Проверка и обновление одного поста по news_id (путь ленивого чекера). */
    public function checkNews(int $newsId): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Крон-прогон: cron_batch самых старых по idx_due; при 403 — остановка прогона с логом. */
    public function cronRun(): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
