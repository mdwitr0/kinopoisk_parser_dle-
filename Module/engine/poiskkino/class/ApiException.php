<?php
// Базовое исключение API-клиента. Несёт HTTP-статус ответа (0 — статус неизвестен,
// например сетевая ошибка до получения кода). Наследники — типизированные причины
// (§4 impl-spec-stage5.md), чтобы вызывающий код различал 401/403/транспорт без парсинга сообщения.

namespace Poiskkino\Dle;

class ApiException extends \RuntimeException
{
    /** @var int HTTP-статус ответа или 0, если запрос не дошёл до сервера. */
    private $status;

    public function __construct(string $message, int $status = 0, ?\Throwable $prev = null)
    {
        parent::__construct($message, 0, $prev);
        $this->status = $status;
    }

    public function status(): int
    {
        return $this->status;
    }
}
