<?php
/**
 * Résultats automatiques.
 *
 * - Grands championnats de foot : football-data.org, un seul appel pour tous, sans quota mensuel.
 * - Le reste (NBA, autres ligues, tennis couvert) : The Odds API, 2 crédits par compétition,
 *   appelée seulement quand des matchs pronostiqués viennent de finir.
 *
 * Tout part de passageAutomatique(), lancé toutes les dix minutes par tools/passage.php.
 */
if (!defined('APP_BOOT')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

/* ---------- Compétitions dont le résultat arrive tout seul ---------- */

/** The Odds API ne publie pas les scores de tout : sans score, pas de match sur le site. */
function sportHasAutomaticResults(string $sportKey): bool
{
    if (in_array($sportKey, SPORTS_RESULTS_EXTRA, true)) {
        return true;
    }
    switch (sportGroupFromKey($sportKey)) {
        case 'Soccer':
            return !in_array($sportKey, SOCCER_WITHOUT_RESULTS, true);
        case 'Basketball':
            return in_array($sportKey, BASKETBALL_WITH_RESULTS, true);
        case 'Tennis':
            return in_array($sportKey, TENNIS_WITH_RESULTS, true);
    }

    return false;
}

/** Durée prudente entre le coup d'envoi et la fin, en minutes. */
function matchReadyMinutes(string $sportKey): int
{
    switch (sportGroupFromKey($sportKey)) {
        case 'Tennis':
            return 240;
        case 'Basketball':
            return 165;
    }

    return 125;
}

/* ---------- football-data.org ---------- */

function footballDataConfigured(): bool
{
    return FOOTBALL_DATA_KEY !== '';
}

function footballDataCovers(string $sportKey): bool
{
    return footballDataConfigured() && isset(FOOTBALL_DATA_COMPETITIONS[$sportKey]);
}

/** @return list<array<string,mixed>>|null null si l'appel a échoué */
function footballDataFetchMatches(string $fromUtc, string $toUtc, array $codes): ?array
{
    $url = FOOTBALL_DATA_BASE . '/v4/matches?' . http_build_query([
        'competitions' => implode(',', $codes),
        'dateFrom'     => $fromUtc,
        'dateTo'       => $toUtc,
    ]);
    $ctx = stream_context_create(['http' => [
        'timeout'       => 15,
        'ignore_errors' => true,
        'header'        => "X-Auth-Token: " . FOOTBALL_DATA_KEY . "\r\nAccept: application/json\r\nConnection: close\r\n",
    ]]);
    $body = @file_get_contents($url, false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }
    $data = is_string($body) ? json_decode($body, true) : null;
    if ($status !== 200 || !is_array($data) || !is_array($data['matches'] ?? null)) {
        $why = is_array($data) ? (string) ($data['message'] ?? '') : '';
        resultsStateSave(['fd_error' => trim('HTTP ' . $status . ' ' . mb_substr($why, 0, 160)), 'fd_error_at' => time()]);
        return null;
    }
    resultsStateSave(['fd_error' => null, 'fd_error_at' => null, 'fd_ok_at' => time()]);

    return $data['matches'];
}

/** Mots utiles d'un nom de club, ramenés à une forme commune aux deux sources. */
function teamWords(string $name): array
{
    $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name);
    $s = strtolower(is_string($ascii) && $ascii !== '' ? $ascii : $name);
    $s = str_replace(["'", '"', '`', '^', '~'], '', $s);
    $s = str_replace('sporting lisbon', 'sporting portugal', $s);
    $words = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    static $skip = ['fc', 'cf', 'ac', 'as', 'sc', 'afc', 'cfc', 'ss', 'ssc', 'us', 'ud', 'cd', 'rc', 'rcd', 'sl', 'sv', 'vfl', 'vfb', 'tsg', 'fsv', 'bsc',
        'ogc', 'osc', 'aj', 'sco', 'ca', 'ec', 'cr', 'se', 'sm', 'fk', 'bc', 'club', 'clube', 'calcio', 'de', 'do', 'da', 'del', 'la', 'le', 'el', 'the', 'and', 'et', 'olympique',
        'stade', 'racing', 'futebol', 'futbol', 'football', 'foot', 'balompie', 'sport', 'sad', 'alsace', 'hsc', 'hove', 'gd', 'praia', 'pae', 'sfp', 'sk', 'kv', 'royale', 'agdam'];
    static $same = ['munchen' => 'munich', 'koln' => 'cologne', 'koeln' => 'cologne', 'internazionale' => 'inter', 'milano' => 'milan', 'psg' => 'paris',
        'lisboa' => 'lisbon', 'spurs' => 'tottenham', 'wolves' => 'wolverhampton', 'utd' => 'united', 'monchengladbach' => 'gladbach', 'moenchengladbach' => 'gladbach',
        'atletico' => 'atleti', 'brestois' => 'brest', 'rennais' => 'rennes', 'lyonnais' => 'lyon', 'losc' => 'lille', 'praha' => 'prague', 'kobenhavn' => 'copenhagen',
        'beograd' => 'belgrade', 'warszawa' => 'warsaw', 'marseillais' => 'marseille', 'guimaraes' => 'vitoria', 'paphos' => 'pafos'];
    $out = [];
    foreach ($words as $w) {
        if (in_array($w, $skip, true) || ctype_digit($w) || strlen($w) < 2) {
            continue;
        }
        $out[$same[$w] ?? $w] = true;
    }

    return $out ? array_map('strval', array_keys($out)) : array_map('strval', $words);
}

/** Ressemblance entre deux noms, de 0 à 1. */
function teamLikeness(string $a, string $b): float
{
    $x = teamWords($a);
    $y = teamWords($b);
    if (!$x || !$y) {
        return 0.0;
    }
    $same = 0;
    $rest = $y;
    foreach ($x as $w) {
        foreach ($rest as $i => $v) {
            $n = min(strlen($w), strlen($v));
            if ($w === $v || ($n >= 4 && strncmp($w, $v, $n) === 0) || ($n >= 7 && levenshtein($w, $v) <= 1)) {
                $same++;
                unset($rest[$i]);
                break;
            }
        }
    }

    return 2 * $same / (count($x) + count($y));
}

/**
 * Retrouve notre match dans la liste de football-data.org. Un club ne joue pas deux matchs le même jour :
 * un seul nom reconnu suffit donc si l'horaire colle et si rien d'autre n'approche.
 */
function footballDataFind(array $match, array $games): ?array
{
    $kick = utcDatetimeTimestamp((string) $match['date_match']);
    if (!$kick) {
        return null;
    }
    $best = null;
    $top = 0.0;
    $second = 0.0;
    foreach ($games as $g) {
        if (($g['competition']['code'] ?? '') !== (FOOTBALL_DATA_COMPETITIONS[$match['sport']] ?? '?')) {
            continue;
        }
        $at = strtotime((string) ($g['utcDate'] ?? ''));
        if (!$at || abs($at - $kick) > 36 * 3600) {
            continue;
        }
        $like = [];
        foreach (['homeTeam' => 'equipe_home', 'awayTeam' => 'equipe_away'] as $side => $col) {
            $like[] = max(
                teamLikeness((string) ($g[$side]['name'] ?? ''), (string) $match[$col]),
                teamLikeness((string) ($g[$side]['shortName'] ?? ''), (string) $match[$col])
            );
        }
        $near = abs($at - $kick) <= 3 * 3600;
        $ok = ($like[0] >= 0.6 && $like[1] >= 0.6) || ($near && max($like) >= 0.99);
        if (!$ok) {
            continue;
        }
        $score = $like[0] + $like[1] + ($near ? 0.3 : 0);
        if ($score > $top) {
            $second = $top;
            $top = $score;
            $best = $g;
        } elseif ($score > $second) {
            $second = $score;
        }
    }

    return $best !== null && $top - $second >= 0.15 ? $best : null;
}

/** Score final, prolongation comprise, sans les tirs au but. Null si le détail manque. */
function footballDataScore(array $game): ?array
{
    $s = $game['score'] ?? [];
    $n = static fn ($v) => isset($v['home'], $v['away']) ? [(int) $v['home'], (int) $v['away']] : null;
    $full = $n($s['fullTime'] ?? null);
    if (($s['duration'] ?? 'REGULAR') === 'REGULAR') {
        return $full;
    }
    $reg = $n($s['regularTime'] ?? null);
    if ($reg !== null) {
        $ext = $n($s['extraTime'] ?? null) ?? [0, 0];
        return [$reg[0] + $ext[0], $reg[1] + $ext[1]];
    }
    // sans détail, seul un match fini en prolongation est sûr : les tirs au but peuvent être comptés dans le total
    return $s['duration'] === 'EXTRA_TIME' ? $full : null;
}

/* ---------- Matchs qui attendent leur résultat ---------- */

/**
 * Matchs finis, pronostiqués, sans résultat.
 * @return list<array<string,mixed>>
 */
function matchesAwaitingResult(PDO $pdo, int $maxDays): array
{
    $stmt = $pdo->query(
        "SELECT m.*, COUNT(p.id) AS pronos
         FROM matches m
         INNER JOIN prediction_markets pm ON pm.match_id = m.id
         INNER JOIN predictions p ON p.market_id = pm.id AND p.statut = 'en_attente'
         WHERE m.date_match < UTC_TIMESTAMP()
           AND m.date_match > DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . (int) $maxDays . " DAY)
           AND m.statut NOT IN ('annule', 'reporte')
           AND (m.resultat_1x2 IS NULL OR m.resultat_1x2 = '')
         GROUP BY m.id
         ORDER BY m.date_match ASC"
    );
    $out = [];
    foreach ($stmt->fetchAll() ?: [] as $m) {
        $m['pret_a'] = (int) utcDatetimeTimestamp((string) $m['date_match']) + 60 * matchReadyMinutes((string) $m['sport']);
        $out[] = $m;
    }

    return $out;
}

/** @param array{home:int,away:int}|null $half score à la pause, quand la source le donne */
function saveMatchResult(PDO $pdo, array $match, int $home, int $away, ?array $half = null): bool
{
    $r = result1x2FromScores($home, $away, matchHasDraw((string) $match['sport']));
    if ($r === null) {
        return false;
    }
    $up = $pdo->prepare(
        'UPDATE matches SET statut = "termine", resultat_1x2 = ?, score_home = ?, score_away = ?, mt_home = ?, mt_away = ?
         WHERE id = ? AND (resultat_1x2 IS NULL OR resultat_1x2 = "")'
    );
    $up->execute([$r, $home, $away, $half['home'] ?? null, $half['away'] ?? null, $match['id']]);
    if ($up->rowCount() !== 1) {
        return false;
    }
    scoreMatch($pdo, (int) $match['id']);

    return true;
}

/** @return array{demandes:int,trouves:int,reportes:int} */
function syncFootballDataResults(PDO $pdo): array
{
    $out = ['demandes' => 0, 'trouves' => 0, 'reportes' => 0];
    if (!footballDataConfigured()) {
        return $out;
    }
    $wait = array_values(array_filter(
        matchesAwaitingResult($pdo, FOOTBALL_DATA_WAIT_DAYS),
        static fn ($m) => footballDataCovers((string) $m['sport']) && $m['pret_a'] <= time()
    ));
    if (!$wait) {
        return $out;
    }
    $out['demandes'] = count($wait);
    $codes = [];
    foreach ($wait as $m) {
        $codes[FOOTBALL_DATA_COMPETITIONS[$m['sport']]] = true;
    }
    $from = utcDatetimeTimestamp((string) $wait[0]['date_match']) - 86400;
    $games = footballDataFetchMatches(gmdate('Y-m-d', $from), gmdate('Y-m-d', time() + 86400), array_keys($codes));
    foreach ($games === null ? [] : $wait as $m) {
        $g = footballDataFind($m, $games);
        if ($g === null) {
            continue;
        }
        $status = (string) ($g['status'] ?? '');
        if ($status === 'FINISHED' || $status === 'AWARDED') {
            $s = footballDataScore($g);
            $mt = $g['score']['halfTime'] ?? null;
            $mt = isset($mt['home'], $mt['away']) ? ['home' => (int) $mt['home'], 'away' => (int) $mt['away']] : null;
            if ($s !== null && saveMatchResult($pdo, $m, $s[0], $s[1], $mt)) {
                $out['trouves']++;
            }
        } elseif ($status === 'POSTPONED') {
            postponeMatch($pdo, (int) $m['id']);
            $out['reportes']++;
        } elseif ($status === 'CANCELLED') {
            cancelMatch($pdo, (int) $m['id']);
            $out['reportes']++;
        }
    }

    return $out;
}

/* ---------- The Odds API : quoi demander, et quand ---------- */

/**
 * Compétitions à interroger maintenant, la plus urgente d'abord.
 * Un appel rapporte tous les matchs des trois derniers jours : on attend donc la fin de la soirée
 * de la compétition, sauf si un match attend depuis trop longtemps.
 * @return list<string>
 */
function oddsScoresDue(array $awaiting, array $asked, ?int $now = null): array
{
    $now = $now ?? time();
    $by = [];
    foreach ($awaiting as $m) {
        $sport = (string) $m['sport'];
        if (!sportHasAutomaticResults($sport)) {
            continue;
        }
        // football-data.org d'abord ; The Odds API ne prend le relais qu'après douze heures
        if (footballDataCovers($sport) && $now < $m['pret_a'] + 12 * 3600) {
            continue;
        }
        $by[$sport]['prets'] = $by[$sport]['prets'] ?? [];
        if ($m['pret_a'] <= $now) {
            $by[$sport]['prets'][] = $m['pret_a'];
        } else {
            $by[$sport]['en_jeu'] = true;
        }
    }
    $due = [];
    foreach ($by as $sport => $b) {
        if (!$b['prets']) {
            continue;
        }
        $oldest = min($b['prets']);
        $newest = max($b['prets']);
        $last = (int) ($asked[$sport]['a'] ?? 0);
        $vain = (int) ($asked[$sport]['vain'] ?? 0);
        if (!empty($b['en_jeu']) && $now - $oldest < 5 * 3600) {
            continue;
        }
        // déjà demandé depuis la fin du dernier match : on espace les essais (1 h, 3 h, 6 h, puis 12 h)
        $pause = $last >= $newest ? [3600, 10800, 21600, 43200][min(3, $vain)] : 1800;
        if ($now - $last < $pause) {
            continue;
        }
        $due[$sport] = $oldest;
    }
    asort($due);

    return array_keys($due);
}

/** @return array{demandes:list<string>,trouves:int,quota:bool} */
function syncOddsResults(PDO $pdo): array
{
    $out = ['demandes' => [], 'trouves' => 0, 'quota' => false];
    if (!oddsApiConfigured()) {
        return $out;
    }
    $state = resultsState();
    $asked = is_array($state['demandes'] ?? null) ? $state['demandes'] : [];
    $awaiting = matchesAwaitingResult($pdo, (int) SCORES_CATCHUP_DAYS);
    foreach (array_slice(oddsScoresDue($awaiting, $asked), 0, 6) as $sport) {
        if (!oddsQuotaAllows('scores')) {
            $out['quota'] = true;
            break;
        }
        $n = applyOddsScores($pdo, $sport, oddsFetchScores($sport, (int) SCORES_CATCHUP_DAYS, true));
        $out['demandes'][] = $sport;
        $out['trouves'] += $n;
        $asked[$sport] = ['a' => time(), 'vain' => $n > 0 ? 0 : (int) ($asked[$sport]['vain'] ?? 0) + 1];
        resultsStateSave(['demandes' => $asked]);
    }

    return $out;
}

/* ---------- Pourcentages 1 / N / 2 ---------- */

/** Crédits que l'on peut dépenser aujourd'hui en pourcentages, en gardant de quoi payer les résultats du mois. */
function oddsDailyAllowance(?int $remaining, int $daysLeft): int
{
    if ($remaining === null) {
        return 3;
    }
    $daysLeft = max(1, $daysLeft);

    return max(0, min(10, (int) floor(($remaining - 30) / $daysLeft) - 7));
}

/** @return array{demandes:list<string>,matchs:int} */
function syncOddsPercentages(PDO $pdo): array
{
    $out = ['demandes' => [], 'matchs' => 0];
    if (!oddsApiConfigured() || !oddsQuotaAllows('odds')) {
        return $out;
    }
    $state = resultsState();
    $today = gmdate('Y-m-d');
    $spent = ($state['cotes_jour'] ?? '') === $today ? (int) ($state['cotes_nb'] ?? 0) : 0;
    $done = is_array($state['cotes'] ?? null) ? $state['cotes'] : [];
    $need = [];
    foreach (getUpcomingMatches($pdo) as $m) {
        $in = (int) utcDatetimeTimestamp((string) $m['date_match']) - time();
        $sport = (string) $m['sport'];
        if ($in < 0 || $in > 5 * 86400 || !matchNeedsOdds($m) || time() - (int) ($done[$sport] ?? 0) < 20 * 3600) {
            continue;
        }
        $need[$sport] = max($need[$sport] ?? 0, sportLeagueDisplayBoost($sport) + ($in < 86400 ? 1000 : 0));
    }
    arsort($need);
    foreach (array_keys($need) as $sport) {
        $left = oddsDailyAllowance(oddsQuotaRemaining(), (int) gmdate('t') - (int) gmdate('j') + 1);
        if ($spent >= $left || !oddsQuotaAllows('odds')) {
            break;
        }
        $out['matchs'] += syncSportOdds($pdo, $sport, true);
        $out['demandes'][] = $sport;
        $spent++;
        $done[$sport] = time();
        resultsStateSave(['cotes' => $done, 'cotes_jour' => $today, 'cotes_nb' => $spent]);
    }

    return $out;
}

/* ---------- Passage automatique ---------- */

function resultsStatePath(): string
{
    return APP_CACHE_DIR . '/passage.json';
}

function resultsState(): array
{
    $d = json_decode((string) @file_get_contents(resultsStatePath()), true);

    return is_array($d) ? $d : [];
}

function resultsStateSave(array $patch): void
{
    if (!ensureAppCacheDir()) {
        return;
    }
    $tmp = resultsStatePath() . '.' . getmypid();
    if (@file_put_contents($tmp, json_encode(array_merge(resultsState(), $patch), JSON_UNESCAPED_UNICODE)) !== false) {
        @rename($tmp, resultsStatePath());
    }
}

/** Tout ce que le site fait seul. Une étape en panne n'empêche pas les suivantes. */
function passageAutomatique(PDO $pdo): array
{
    if (!ensureAppCacheDir()) {
        return ['ok' => false, 'erreur' => 'var/cache n\'est pas accessible en écriture'];
    }
    $lock = fopen(APP_CACHE_DIR . '/passage.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        return ['ok' => true, 'occupe' => true];
    }
    $out = ['ok' => true];
    $steps = [
        'saison'     => static fn () => maintainSeasons($pdo) !== null,
        'calendrier' => static fn () => runMatchImportSync($pdo, false)['skip_reason'] ?? 'fait',
        'paris'      => static function () use ($pdo) {
            ensureBetSchema($pdo);
            return ensureBetMarkets($pdo);
        },
        'foot'       => static fn () => syncFootballDataResults($pdo),
        'scores'     => static fn () => syncOddsResults($pdo),
        'points'     => static fn () => scorePendingFinishedMatches($pdo),
        'fermes'     => static fn () => closeExpiredMatches($pdo),
        'abandons'   => static fn () => voidStalePredictions($pdo),
        'tickets'    => static fn () => refreshOpenTickets($pdo),
        'cotes'      => static fn () => syncOddsPercentages($pdo),
        'menage'     => static fn () => maybePruneStaleMatchData($pdo) !== null,
        'rappels'    => static fn () => maybeSendDailyMatchReminders($pdo),
        'equipes'    => static fn () => maybeNotifyFavoriteTeamMatches($pdo),
    ];
    // Nom abîmé à l'installation (schéma importé sans préciser l'encodage).
    $pdo->exec("UPDATE communities SET nom = 'Générale' WHERE est_generale = 1 AND nom LIKE 'GÃ%'");
    $errors = [];
    foreach ($steps as $name => $step) {
        try {
            $out[$name] = $step();
        } catch (Throwable $e) {
            $errors[$name] = $e->getMessage();
            error_log('Prognoz passage ' . $name . ' : ' . $e->getMessage());
        }
    }
    if ($errors) {
        $out['ok'] = false;
        $out['erreurs'] = $errors;
    }
    $out['credits'] = oddsQuotaRemaining();
    resultsStateSave(['dernier' => time(), 'bilan' => $out]);
    flock($lock, LOCK_UN);
    fclose($lock);

    return $out;
}
