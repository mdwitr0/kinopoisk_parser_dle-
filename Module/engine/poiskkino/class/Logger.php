<?php
// Журнал модуля: однострочные записи, дневная ротация, лимит 5MB × 5 файлов на журнал.
// Журналы: update (данные), import, cron, selfupdate.

namespace Poiskkino\Dle;

class Logger
{
    public function __construct(string $channel)
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    public function info(string $message, array $context = []): void
    {
        throw new \RuntimeException('not implemented: этап 5');
    }

    public function error(string $message, array $context = []): void
    {
        throw new \RuntimeException('not implemented: этап 5');
    }
}
