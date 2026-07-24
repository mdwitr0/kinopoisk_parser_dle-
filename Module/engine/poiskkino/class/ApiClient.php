<?php
// HTTP-клиент api.poiskkino.dev. Только cURL (SSL-верификация включена, фолбэков нет),
// заголовки X-API-KEY и User-Agent: poiskkino-dle/<версия>. Ретраи: 1 повтор на 5xx/сеть,
// на 429 — по Retry-After (максимум 2), на 403 (исчерпан лимит) — без ретраев, наружу.

namespace Poiskkino\Dle;

class ApiClient
{
    /** Полная карточка фильма: GET /v1.4/movie/{id}. */
    public function movie(int $kpId): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Поиск по названию: GET /v1.4/movie/search?query=&page=1&limit=10 — одна страница. */
    public function search(string $query): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Батч по списку ID: GET /v1.4/movie?id=…&limit=250&selectFields=…. */
    public function moviesByIds(array $kpIds, array $selectFields): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Статус ключа: GET /v1.5/token — лимит не списывает. */
    public function tokenInfo(): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Справочник значений поля (genres.name / countries.name), локальный кэш 24 ч. */
    public function possibleValues(string $field): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
