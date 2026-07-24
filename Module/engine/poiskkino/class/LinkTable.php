<?php
// Доступ к таблице {prefix}_poiskkino_news — связка постов с Kinopoisk ID и состояние
// обновлений (last_check_at/completed/fail_count/снапшот сезонов). Все запросы через
// $db DLE с safesql/prepared-подходом; состояние в БД, не в файлах — переживает чистку кеша.

namespace Poiskkino\Dle;

class LinkTable
{
    /** Связка по news_id (null — поста нет в таблице). */
    public function byNewsId(int $newsId): ?array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Создать/обновить связку после заполнения или импорта. */
    public function upsert(int $newsId, int $kpId, array $state): void
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Пометка проверки/завершённости/провала. */
    public function markChecked(int $newsId, array $changes): void
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Батч самых старых незавершённых для крона (idx_due). */
    public function dueBatch(int $limit): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
