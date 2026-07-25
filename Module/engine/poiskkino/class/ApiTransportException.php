<?php
// Сеть недоступна, 5xx после исчерпания ретраев или битый JSON в ответе. Отличается
// от ApiAuthException/ApiLimitException тем, что причина — не тариф/ключ, а транспорт:
// UI показывает «сеть/сервер» вместо «ключ» или «лимит».

namespace Poiskkino\Dle;

class ApiTransportException extends ApiException
{
}
