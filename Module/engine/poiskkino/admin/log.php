<?php
// Журналы модуля: хвосты каналов update/import/cron/selfupdate/api (Logger::tail), «Очистить»
// (POST + user_hash → Logger::clear) и «Скачать» (текущий выведенный хвост, без похода на сервер).
if (!defined('DATALIFEENGINE')) {
    header('HTTP/1.1 403 Forbidden');
    die('Hacking attempt!');
}

/** Полоска навигации по экранам модуля — идентична на всех страницах админки. */
function poiskkino_admin_nav_tabs(string $active): string
{
    $pages = [
        'main' => 'Главная',
        'settings' => 'Настройки',
        'import' => 'Импорт',
        'log' => 'Журнал',
    ];

    $html = '<ul class="nav nav-tabs pk-page-nav">';
    foreach ($pages as $slug => $title) {
        $liClass = $slug === $active ? ' class="active"' : '';
        $html .= '<li' . $liClass . '><a href="?mod=poiskkino&amp;pk_page=' . $slug . '">' . $title . '</a></li>';
    }
    $html .= '</ul>';

    return $html;
}

/** htmlspecialchars-обёртка для значений, попадающих в вёрстку. */
function poiskkino_h($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

$poiskkinoLogChannels = ['update', 'import', 'cron', 'selfupdate', 'api'];
// Человеческие подписи каналов для UI; в ссылках и имени файла остаётся технический слаг.
$poiskkinoChannelLabels = [
    'update' => 'Обновления',
    'import' => 'Импорт',
    'cron' => 'Расписание',
    'selfupdate' => 'Обновление модуля',
    'api' => 'Запросы к ПоискКино',
];
$poiskkinoChannel = in_array($_GET['ch'] ?? '', $poiskkinoLogChannels, true) ? $_GET['ch'] : 'update';

// Очистка журнала — обрабатываем ДО какого-либо вывода: msg() сам рендерит страницу (echoheader/
// echofooter) и завершает выполнение (die), поэтому вызывать его после echoheader() нельзя.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['pk_do'] ?? '') === 'clear_log') {
    if (($_POST['user_hash'] ?? '') !== $dle_login_hash) {
        die('Страница устарела. Обновите её и повторите.');
    }

    $clearChannel = in_array($_POST['channel'] ?? '', $poiskkinoLogChannels, true) ? $_POST['channel'] : $poiskkinoChannel;
    \Poiskkino\Dle\Logger::clear($clearChannel);
    msg(
        'success',
        'ПоискКино — журнал',
        'Журнал «' . poiskkino_h($poiskkinoChannelLabels[$clearChannel] ?? $clearChannel) . '» очищен.',
        '?mod=poiskkino&pk_page=log&ch=' . $clearChannel
    );
}

$poiskkinoLogLines = \Poiskkino\Dle\Logger::tail($poiskkinoChannel, 300);
$poiskkinoLogText = implode("\n", $poiskkinoLogLines);

ob_start();
?>
<style>
/* Табы модуля со своими явными цветами (см. main.php): нативный .nav-tabs на скинах DLE 19/2026
   красит текст белым по светлому фону → пропадал. Scope по .pk-page-nav + !important. */
.pk-page-nav{margin:0 0 15px;padding:0;list-style:none;border-bottom:1px solid #ddd;overflow:hidden;background:none !important;box-shadow:none !important}
.pk-page-nav>li{float:left;margin:0 4px -1px 0}
.pk-page-nav>li>a{display:block;padding:8px 15px;color:#333 !important;background:#fafafa !important;border:1px solid #ddd;border-bottom:0;border-radius:4px 4px 0 0;text-decoration:none;font-weight:400;line-height:20px}
.pk-page-nav>li>a:hover,.pk-page-nav>li>a:focus{color:#23527c !important;background:#eef3f7 !important}
.pk-page-nav>li.active>a,.pk-page-nav>li.active>a:hover{color:#23527c !important;background:#fff !important;font-weight:600;cursor:default}
.pk-log-channels{margin-bottom:15px}
.pk-log{max-height:520px;overflow:auto;background:#1e1e1e;color:#d4d4d4;padding:12px;border-radius:3px;font-size:12px;line-height:1.5;white-space:pre-wrap;word-break:break-all}
.pk-log-actions{margin-top:10px}
.pk-log-actions .btn{margin-right:6px}
.pk-inline-form{display:inline-block;margin:0}
</style>
<?= poiskkino_admin_nav_tabs('log') ?>

<div class="panel panel-default">
    <div class="panel-heading">
        <h3 class="panel-title">Журнал: <?= poiskkino_h($poiskkinoChannelLabels[$poiskkinoChannel] ?? $poiskkinoChannel) ?></h3>
    </div>
    <div class="panel-body">
        <ul class="nav nav-pills pk-log-channels">
            <?php foreach ($poiskkinoLogChannels as $ch) : ?>
            <li class="<?= $ch === $poiskkinoChannel ? 'active' : '' ?>">
                <a href="?mod=poiskkino&amp;pk_page=log&amp;ch=<?= $ch ?>"><?= poiskkino_h($poiskkinoChannelLabels[$ch] ?? $ch) ?></a>
            </li>
            <?php endforeach; ?>
        </ul>

        <?php if (empty($poiskkinoLogLines)) : ?>
        <div class="alert alert-info"><p>Записей нет.</p></div>
        <?php else : ?>
        <pre class="pk-log" id="pk-log-text"><?= poiskkino_h($poiskkinoLogText) ?></pre>
        <?php endif; ?>

        <div class="pk-log-actions">
            <form method="post" action="?mod=poiskkino&amp;pk_page=log&amp;ch=<?= $poiskkinoChannel ?>"
                  class="pk-inline-form" onsubmit="return confirm('Очистить журнал «<?= poiskkino_h($poiskkinoChannelLabels[$poiskkinoChannel] ?? $poiskkinoChannel) ?>»?');">
                <input type="hidden" name="pk_do" value="clear_log">
                <input type="hidden" name="channel" value="<?= poiskkino_h($poiskkinoChannel) ?>">
                <input type="hidden" name="user_hash" value="<?= poiskkino_h($dle_login_hash) ?>">
                <button type="submit" class="btn btn-danger btn-sm"><i class="fa fa-trash"></i> Очистить</button>
            </form>
            <?php if (!empty($poiskkinoLogLines)) : ?>
            <button type="button" class="btn btn-default btn-sm" id="pk-log-download">
                <i class="fa fa-download"></i> Скачать
            </button>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    var logEl = document.getElementById('pk-log-text');
    if (logEl) {
        // Файл — append-only, новые записи снизу; сразу показываем конец журнала.
        logEl.scrollTop = logEl.scrollHeight;
    }

    var downloadBtn = document.getElementById('pk-log-download');
    if (downloadBtn && logEl) {
        downloadBtn.addEventListener('click', function () {
            var blob = new Blob([logEl.textContent], {type: 'text/plain;charset=utf-8'});
            var url = URL.createObjectURL(blob);
            var a = document.createElement('a');
            a.href = url;
            a.download = 'poiskkino-<?= poiskkino_h($poiskkinoChannel) ?>.log';
            document.body.appendChild(a);
            a.click();
            document.body.removeChild(a);
            URL.revokeObjectURL(url);
        });
    }
})();
</script>
<?php
$poiskkinoContent = ob_get_clean();

echoheader('<i class="fa fa-film"></i> ПоискКино', 'Журнал');
echo $poiskkinoContent;
echofooter();
