<?php
// Маппинг карточки API на пост DLE: заголовок, xfields по field_map из конфига,
// категории по genre_map, тексты (description → full_story, shortDescription →
// short_story с описанным в доке фолбэком-обрезкой). Постер — через PosterStore.

namespace Poiskkino\Dle;

class Mapper
{
    /** Список полей API для selectFields импорта: замапленные + id,isSeries,status,seasonsInfo. */
    public function selectFields(): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Собирает изменения поста (title, xfields, категории, тексты) из карточки API. */
    public function applyToPost(array $movie, array $post): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Автопредложение маппинга по типичным именам существующих xfields сайта. */
    public function suggestFieldMap(array $siteXfields): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
