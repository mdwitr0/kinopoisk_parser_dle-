<?php
// HTTP 403 — суточный лимит запросов исчерпан. Ретраев нет (§4), наружу — с временем
// сброса лимита (resetAt из тела ответа/tokenInfo), чтобы UI показал «сброс в HH:MM».

namespace Poiskkino\Dle;

class ApiLimitException extends ApiException
{
    /** @var string|null Время сброса лимита (ISO 8601 из ответа API), если известно. */
    private $resetAt;

    public function __construct(string $message, int $status = 0, ?string $resetAt = null, ?\Throwable $prev = null)
    {
        parent::__construct($message, $status, $prev);
        $this->resetAt = $resetAt;
    }

    public function resetAt(): ?string
    {
        return $this->resetAt;
    }
}
