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
    /** Пора ли автопроверять манифест (state + selfupdate_check_interval_min). */
    public function dueForCheck(): bool
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Запрос манифеста, обновление state; возвращает данные удалённой версии. */
    public function checkForUpdate(): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Есть ли версия новее локальной POISKKINO_DLE_VERSION. */
    public function hasUpdate(): bool
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Скачать → sha1 → min-версии → распаковать (без data/). Лог шагов возвращается в UI. */
    public function runUpdate(): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
