<?php
/** Passage automatique : calendrier, résultats, points, pourcentages. Lancé toutes les dix minutes par le serveur. */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('APP_CLI_ADMIN', true);
$_SERVER['SCRIPT_NAME'] = '/admin/passage';
require dirname(__DIR__) . '/app/bootstrap.php';
set_time_limit(540);
$r = passageAutomatique(getPDO());
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($r['ok'] ? 0 : 1);
