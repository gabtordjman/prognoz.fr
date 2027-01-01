<?php
/* Écrit le fichier de réglages à partir du modèle et des lignes CLÉ=valeur reçues. Utilisé par installer.sh. */
if (PHP_SAPI !== 'cli') exit(1);
$neuf = array();
foreach (explode("\n", stream_get_contents(STDIN)) as $l) if (strpos($l, '=')) { list($k, $v) = explode('=', $l, 2); $neuf[$k] = $v; }
$out = array();
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $l) {
    if (preg_match('/^([A-Z_]+)=/', $l, $m) && array_key_exists($m[1], $neuf)) { $out[] = $m[1] . '="' . $neuf[$m[1]] . '"'; unset($neuf[$m[1]]); }
    else $out[] = preg_replace('/^(MAIL_SMTP_PASS)=.*/', '$1=', $l);
}
foreach ($neuf as $k => $v) $out[] = $k . '="' . $v . '"';
exit(file_put_contents($argv[2], implode("\n", $out) . "\n") === false ? 1 : 0);
