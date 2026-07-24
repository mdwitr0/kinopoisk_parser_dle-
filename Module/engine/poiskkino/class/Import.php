<?php
// Импорт набора Kinopoisk ID: парсинг списка, проверка квоты до старта, батчи по
// import_batch (250) через moviesByIds, создание/заполнение постов, отчёт
// запрошено/создано/не найдено. Прогресс сохраняется — при 403 импорт останавливается
// и продолжается кнопкой после сброса лимита.

namespace Poiskkino\Dle;

class Import
{
    /** Разбор пользовательского ввода (строки/запятые/ссылки на КП) в список ID. */
    public function parseIds(string $raw): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    /** Один шаг импорта (вызывается AJAX-циклом админки); возвращает прогресс и отчёт. */
    public function step(array $state): array
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
