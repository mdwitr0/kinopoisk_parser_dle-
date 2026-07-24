#!/bin/bash
# Синхронизация файлов модуля из репозитория в webroot DLE на каждом старте контейнера —
# правки в Module/ подхватываются перезапуском web. XML-плагин (хуки+SQL) ставится
# один раз через менеджер плагинов DLE.
set -e

if [ -d /var/www/html/engine ]; then
    cp -r /opt/module/engine/poiskkino /var/www/html/engine/
    cp /opt/module/engine/inc/poiskkino.php /var/www/html/engine/inc/poiskkino.php
    chown -R www-data:www-data /var/www/html/engine/poiskkino /var/www/html/engine/inc/poiskkino.php
    echo "poiskkino module synced into DLE webroot"
else
    echo "DLE not unpacked yet: put DLE 19 into .dle-test/www (see docker-test/README.md)"
fi

exec "$@"
