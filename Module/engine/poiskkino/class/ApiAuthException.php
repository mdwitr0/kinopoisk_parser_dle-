<?php
// HTTP 401 — ключ неверен или отозван. Ретраев нет (§4): вызывающий код обязан
// показать «ключ не работает» + ссылку на дашборд, а не проглотить ошибку молча.

namespace Poiskkino\Dle;

class ApiAuthException extends ApiException
{
}
