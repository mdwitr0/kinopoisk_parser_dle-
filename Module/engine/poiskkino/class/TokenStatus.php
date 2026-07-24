<?php
// Виджет статуса ключа: остаток/лимит/время сброса (МСК) из /v1.5/token + постоянная
// кнопка «Обновить тариф» (dashboard_url из конфига). Различает 401 «ключ не работает»
// и 403 «лимит исчерпан» — оба состояния показываются пользователю, не глотаются.

namespace Poiskkino\Dle;

class TokenStatus
{
    /** Данные для виджета: {limit, used, remaining, reset_at_msk} либо состояние ошибки ключа. */
    public function widgetData(): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Хватит ли квоты на $requests запросов с учётом резерва из конфига. */
    public function quotaSufficient(int $requests): bool
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
