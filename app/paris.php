<?php
/**
 * Paris : cotes, types de paris, tickets combinés et multiples.
 *
 * Les cotes viennent des pourcentages 1 / N / 2. On en déduit le nombre de buts attendu de chaque
 * équipe, donc la probabilité de tous les autres paris. Tout se règle avec le score final (et celui
 * de la mi-temps) : aucun appel d'API de plus.
 */
if (!defined('APP_BOOT')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

const BET_COTE_MIN = 1.05;
const BET_COTE_MAX = 40.0;
/** Un ticket combiné ou multiple ne rapporte jamais plus. */
const TICKET_POINTS_MAX = 100;
const TICKET_MATCHS_MAX = 8;
/** Part des buts marqués avant la pause. */
const BET_HALF_SHARE = 0.45;
/** Points habituels d'un match de basket, par championnat. */
const BET_BASKET_TOTALS = [
    'basketball_nba' => 228.5, 'basketball_nba_preseason' => 222.5, 'basketball_nba_summer_league' => 172.5,
    'basketball_euroleague' => 163.5, 'basketball_nbl' => 178.5, 'basketball_ncaab' => 145.5,
];

/** Types de paris, dans l'ordre d'affichage : rubrique de l'écran des paris. */
function betTypes(): array
{
    return [
        'dc' => 'resultat', 'ecart' => 'resultat', 'sec' => 'resultat', 'bk_ecart' => 'resultat',
        'ou' => 'buts', 'btts' => 'buts', 'res_btts' => 'buts', 'buts' => 'buts', 'parite' => 'buts', 'bk_total' => 'buts',
        'mt' => 'mitemps', 'mtf' => 'mitemps',
    ];
}

/** Types proposés pour un sport, en plus du résultat et du score exact. */
function betTypesForSport(string $sport): array
{
    if (isSoccerSport($sport)) {
        $types = ['dc', 'ecart', 'sec', 'ou', 'btts', 'res_btts', 'buts', 'parite'];
        // la mi-temps n'est donnée que par football-data.org
        return footballDataConfigured() && footballDataCovers($sport) ? array_merge($types, ['mt', 'mtf']) : $types;
    }

    return strncmp($sport, 'basketball_', 11) === 0 ? ['bk_ecart', 'bk_total', 'parite'] : [];
}

function ensureBetSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if ($pdo->query("SHOW COLUMNS FROM matches LIKE 'mt_away'")->fetch()) {
        return;
    }
    $add = static function (string $sql) use ($pdo): void {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // déjà fait par une page ouverte au même moment
            if (!in_array((int) ($e->errorInfo[1] ?? 0), [1050, 1060, 1061], true)) {
                throw $e;
            }
        }
    };
    $add(
        "CREATE TABLE IF NOT EXISTS tickets (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            type ENUM('combine', 'multiple') NOT NULL,
            matchs TINYINT NOT NULL,
            a_trouver TINYINT NOT NULL,
            cote DECIMAL(12,2) NOT NULL,
            points_max INT NOT NULL,
            statut ENUM('en_attente', 'gagne', 'perdu', 'annule') NOT NULL DEFAULT 'en_attente',
            points_gagnes INT NOT NULL DEFAULT 0,
            etat VARCHAR(40) NOT NULL DEFAULT '',
            result_notified TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            resolved_at DATETIME NULL,
            KEY idx_ticket_user (user_id, statut),
            CONSTRAINT fk_ticket_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
    $types = "'1x2','buteur','score_exact','fav_team','" . implode("','", array_keys(betTypes())) . "'";
    $add("ALTER TABLE prediction_markets MODIFY COLUMN type ENUM($types) NOT NULL");
    $add('ALTER TABLE predictions ADD COLUMN ticket_id INT NULL, ADD COLUMN cote DECIMAL(6,2) NULL, ADD COLUMN points_prevus INT NULL, ADD KEY idx_pred_ticket (ticket_id)');
    $add('ALTER TABLE matches ADD COLUMN mt_home INT NULL, ADD COLUMN mt_away INT NULL');
    ensureBetMarkets($pdo);
}

/** Ouvre les nouveaux paris sur tous les matchs à venir, y compris ceux déjà importés. */
function ensureBetMarkets(PDO $pdo): int
{
    $n = 0;
    foreach ($pdo->query('SELECT DISTINCT sport FROM matches WHERE date_match > UTC_TIMESTAMP() AND statut = "a_venir"')->fetchAll(PDO::FETCH_COLUMN) as $sport) {
        foreach (betTypesForSport((string) $sport) as $type) {
            $stmt = $pdo->prepare(
                'INSERT INTO prediction_markets (match_id, type, points_si_correct, ferme_le)
                 SELECT m.id, ?, 2, m.date_match FROM matches m
                 WHERE m.sport = ? AND m.statut = "a_venir" AND m.date_match > UTC_TIMESTAMP()
                   AND NOT EXISTS (SELECT 1 FROM prediction_markets x WHERE x.match_id = m.id AND x.type = ?)'
            );
            $stmt->execute([$type, $sport, $type]);
            $n += $stmt->rowCount();
        }
    }

    return $n;
}

/* ---------- Probabilités et cotes ---------- */

function betPoisson(float $mean, int $max = 12): array
{
    $p = [exp(-$mean)];
    for ($k = 1; $k <= $max; $k++) {
        $p[$k] = $p[$k - 1] * $mean / $k;
    }

    return $p;
}

/** Issues 1 / N / 2 pour deux moyennes de buts. */
function betOutcomes(float $home, float $away): array
{
    $h = betPoisson($home);
    $a = betPoisson($away);
    $r = ['1' => 0.0, 'N' => 0.0, '2' => 0.0];
    foreach ($h as $i => $x) {
        foreach ($a as $j => $y) {
            $r[$i > $j ? '1' : ($i < $j ? '2' : 'N')] += $x * $y;
        }
    }

    return $r;
}

/** Probabilités 1 / N / 2 du match ; sans cote connue, la moyenne du sport. */
function betBaseProbs(array $m): array
{
    $draw = matchHasDraw((string) $m['sport']);
    $p = ['1' => (float) ($m['prob_1'] ?? 0), 'N' => $draw ? (float) ($m['prob_n'] ?? 0) : 0.0, '2' => (float) ($m['prob_2'] ?? 0)];
    if ($p['1'] <= 0 || $p['2'] <= 0 || ($draw && $p['N'] <= 0)) {
        $p = $draw ? ['1' => 44.0, 'N' => 27.0, '2' => 29.0] : ['1' => 55.0, 'N' => 0.0, '2' => 45.0];
    }
    $sum = array_sum($p);

    return array_map(static fn ($x) => $x / $sum, $p);
}

/** Buts attendus de chaque équipe, retrouvés depuis les probabilités 1 / N / 2. */
function betExpectedGoals(array $p): array
{
    static $memo = [];
    $key = round($p['1'], 3) . '/' . round($p['2'], 3);
    if (isset($memo[$key])) {
        return $memo[$key];
    }
    // total de buts et écart : deux inconnues, deux équations, par approches successives
    $total = 2.7;
    $gap = 0.0;
    for ($turn = 0; $turn < 4; $turn++) {
        $lo = -$total + 0.1;
        $hi = $total - 0.1;
        for ($i = 0; $i < 16; $i++) {
            $gap = ($lo + $hi) / 2;
            $o = betOutcomes(($total + $gap) / 2, ($total - $gap) / 2);
            if ($o['1'] - $o['2'] < $p['1'] - $p['2']) {
                $lo = $gap;
            } else {
                $hi = $gap;
            }
        }
        // plus le nul est probable, moins on attend de buts
        $total = max(1.7, min(3.9, $total * (1 + 1.6 * ($o['N'] - $p['N']))));
        $gap = max(-$total + 0.1, min($total - 0.1, $gap));
    }

    return $memo[$key] = [max(0.05, ($total + $gap) / 2), max(0.05, ($total - $gap) / 2)];
}

/** Part de la loi normale sous x. */
function betNormal(float $x): float
{
    $t = 1 / (1 + 0.2316419 * abs($x));
    $d = 0.3989423 * exp(-$x * $x / 2);
    $p = $d * $t * (0.3193815 + $t * (-0.3565638 + $t * (1.781478 + $t * (-1.821256 + $t * 1.330274))));

    return $x > 0 ? 1 - $p : $p;
}

/**
 * Choix possibles d'un pari, avec leur probabilité.
 * @return array<string,float>
 */
function betProbabilities(string $type, array $m): array
{
    $p = betBaseProbs($m);
    if ($type === '1x2') {
        return matchHasDraw((string) $m['sport']) ? $p : ['1' => $p['1'], '2' => $p['2']];
    }
    if ($type === 'dc') {
        return ['1N' => $p['1'] + $p['N'], '12' => $p['1'] + $p['2'], 'N2' => $p['N'] + $p['2']];
    }
    if ($type === 'parite') {
        return ['P' => 0.5, 'I' => 0.5];
    }
    if ($type === 'bk_total') {
        $line = number_format(BET_BASKET_TOTALS[$m['sport']] ?? 165.5, 1, '.', '');
        return ['O' . $line => 0.5, 'U' . $line => 0.5];
    }
    if ($type === 'bk_ecart') {
        $lo = -40.0;
        $hi = 40.0;
        for ($i = 0; $i < 24; $i++) {
            $mid = ($lo + $hi) / 2;
            betNormal($mid / 12) < $p['1'] ? $lo = $mid : $hi = $mid;
        }
        $over = static fn (float $x) => 1 - betNormal(($x - $mid) / 12);
        return ['H10' => $over(0) - $over(10.5), 'H11' => $over(10.5), 'A10' => $over(-10.5) - $over(0), 'A11' => 1 - $over(-10.5)];
    }
    [$lh, $la] = betExpectedGoals($p);
    if ($type === 'mt') {
        return betOutcomes($lh * BET_HALF_SHARE, $la * BET_HALF_SHARE);
    }
    if ($type === 'mtf') {
        return betHalfFull($lh, $la);
    }
    $r = array_fill_keys(betCodes($type), 0.0);
    foreach (betPoisson($lh) as $h => $x) {
        foreach (betPoisson($la) as $a => $y) {
            foreach ($r as $code => $_) {
                if (betScoreWins($type, (string) $code, $h, $a)) {
                    $r[$code] += $x * $y;
                }
            }
        }
    }

    return $r;
}

/** Mi-temps / fin de match : les neuf issues. */
function betHalfFull(float $lh, float $la): array
{
    $half = static function (float $share) use ($lh, $la): array {
        $d = [];
        foreach (betPoisson($lh * $share, 8) as $h => $x) {
            foreach (betPoisson($la * $share, 8) as $a => $y) {
                $d[$h - $a] = ($d[$h - $a] ?? 0) + $x * $y;
            }
        }
        return $d;
    };
    $sign = static fn (int $d): string => $d > 0 ? '1' : ($d < 0 ? '2' : 'N');
    $r = [];
    foreach (['1', 'N', '2'] as $i) {
        foreach (['1', 'N', '2'] as $j) {
            $r["$i/$j"] = 0.0;
        }
    }
    $second = $half(1 - BET_HALF_SHARE);
    foreach ($half(BET_HALF_SHARE) as $a => $x) {
        foreach ($second as $b => $y) {
            $r[$sign($a) . '/' . $sign($a + $b)] += $x * $y;
        }
    }

    return $r;
}

/** Choix des paris qui ne dépendent que du score de football. */
function betCodes(string $type): array
{
    return [
        'ou'       => ['O1.5', 'U1.5', 'O2.5', 'U2.5', 'O3.5', 'U3.5'],
        'btts'     => ['O', 'N'],
        'res_btts' => ['1O', 'NO', '2O', '1N', 'NN', '2N'],
        'ecart'    => ['H1', 'H2', 'A1', 'A2'],
        'buts'     => ['0', '1', '2', '3', '4', '5+'],
        'sec'      => ['1', '2'],
    ][$type] ?? [];
}

/** Le pari est-il gagné avec ce score ? */
function betScoreWins(string $type, string $code, int $h, int $a): bool
{
    $r = $h > $a ? '1' : ($h < $a ? '2' : 'N');
    $total = $h + $a;
    switch ($type) {
        case '1x2':         return $code === $r;
        case 'score_exact': return $code === "$h-$a";
        case 'dc':          return strpos($code, $r) !== false;
        case 'ou':
        case 'bk_total':    return $code[0] === 'O' ? $total > (float) substr($code, 1) : $total < (float) substr($code, 1);
        case 'btts':        return ($code === 'O') === ($h > 0 && $a > 0);
        case 'res_btts':    return $code[0] === $r && ($code[1] === 'O') === ($h > 0 && $a > 0);
        case 'ecart':       return ['H1' => $h - $a === 1, 'H2' => $h - $a > 1, 'A1' => $a - $h === 1, 'A2' => $a - $h > 1][$code] ?? false;
        case 'bk_ecart':    return ['H10' => $h > $a && $h - $a <= 10, 'H11' => $h - $a > 10, 'A10' => $a > $h && $a - $h <= 10, 'A11' => $a - $h > 10][$code] ?? false;
        case 'buts':        return $code === '5+' ? $total >= 5 : $total === (int) $code;
        case 'sec':         return $code === '1' ? $h > 0 && $a === 0 : $a > 0 && $h === 0;
        case 'parite':      return ($code === 'P') === ($total % 2 === 0);
        default:            return false;
    }
}

/** Gagné, perdu, ou null si le résultat ne permet pas de juger (mi-temps inconnue). */
function betWon(string $type, string $code, array $match): ?bool
{
    if (($match['score_home'] ?? null) === null || ($match['score_away'] ?? null) === null) {
        return null;
    }
    $h = (int) $match['score_home'];
    $a = (int) $match['score_away'];
    if ($type === 'mt' || $type === 'mtf') {
        if (($match['mt_home'] ?? null) === null || ($match['mt_away'] ?? null) === null) {
            return null;
        }
        $first = $match['mt_home'] <=> $match['mt_away'];
        $half = $first > 0 ? '1' : ($first < 0 ? '2' : 'N');
        return $code === ($type === 'mt' ? $half : $half . '/' . ($h > $a ? '1' : ($h < $a ? '2' : 'N')));
    }

    return betScoreWins($type, $code, $h, $a);
}

function betCoteFromProbability(float $p): float
{
    return round(max(BET_COTE_MIN, min(BET_COTE_MAX, 1 / max(0.001, $p))), 2);
}

/** Cote d'un choix, null si le choix n'existe pas ou n'a pas de cote (équipe préférée, buteur). */
function betCote(string $type, string $code, array $match): ?float
{
    if ($type === 'score_exact') {
        if (!isValidExactScorePick($code)) {
            return null;
        }
        [$h, $a] = array_map('intval', explode('-', $code));
        [$lh, $la] = betExpectedGoals(betBaseProbs($match));
        return betCoteFromProbability((betPoisson($lh, max(1, $h))[$h]) * (betPoisson($la, max(1, $a))[$a]));
    }
    if ($type !== '1x2' && !isset(betTypes()[$type])) {
        return null;
    }
    $p = betProbabilities($type, $match)[$code] ?? null;

    return $p === null ? null : betCoteFromProbability($p);
}

/** Un pari simple rapporte sa cote, arrondie. */
function betPoints(float $cote): int
{
    return max(1, (int) round($cote));
}

function coteText(float $cote): string
{
    return number_format($cote, 2, currentLang() === 'fr' ? ',' : '.', '');
}

function betPickLabel(string $type, string $code, string $home, string $away): string
{
    $team = ['1' => $home, '2' => $away, 'N' => t('market.draw')];
    switch ($type) {
        case 'dc':
            return t('bet.or', ['a' => $team[$code[0]] ?? '', 'b' => $team[$code[1]] ?? '']);
        case 'ou':
        case 'bk_total':
            return t($code[0] === 'O' ? 'bet.over' : 'bet.under', ['n' => str_replace('.', currentLang() === 'fr' ? ',' : '.', substr($code, 1))]);
        case 'btts':
            return t($code === 'O' ? 'bet.yes' : 'bet.no');
        case 'res_btts':
            return t($code[1] === 'O' ? 'bet.and_yes' : 'bet.and_no', ['r' => $team[$code[0]] ?? '']);
        case 'ecart':
            return t($code[1] === '1' ? 'bet.by_one' : 'bet.by_two', ['team' => $code[0] === 'H' ? $home : $away]);
        case 'bk_ecart':
            return t(substr($code, 1) === '10' ? 'bet.by_ten' : 'bet.by_more', ['team' => $code[0] === 'H' ? $home : $away]);
        case 'buts':
            return $code === '5+' ? t('bet.five') : $code;
        case 'parite':
            return t($code === 'P' ? 'bet.even' : 'bet.odd');
        case 'mtf':
            return implode(' / ', array_map(static fn ($c) => $team[$c] ?? '', explode('/', $code)));
        default:
            return $team[$code] ?? $code;
    }
}

/** @return list<array{0:string,1:string,2:float}> code, libellé, cote */
function betChoices(string $type, array $match): array
{
    $out = [];
    foreach (betProbabilities($type, $match) as $code => $p) {
        $out[] = [(string) $code, betPickLabel($type, (string) $code, (string) $match['equipe_home'], (string) $match['equipe_away']), betCoteFromProbability($p)];
    }

    return $out;
}

/* ---------- Tickets combinés et multiples ---------- */

/**
 * Ce que rapporte un ticket : la moyenne des combinaisons gagnantes, multipliée par le nombre de matchs.
 * @param list<float> $cotes cote de chaque match ; 0 pour un pari perdu, 1 pour un match annulé
 */
function ticketPoints(array $cotes, int $need, int $matchs): int
{
    // somme des produits de $need cotes parmi toutes
    $s = array_fill(0, $need + 1, 0.0);
    $s[0] = 1.0;
    foreach ($cotes as $c) {
        for ($k = $need; $k >= 1; $k--) {
            $s[$k] += $s[$k - 1] * $c;
        }
    }
    if ($s[$need] <= 0) {
        return 0;
    }
    $n = count($cotes);
    $combos = 1;
    for ($k = 0; $k < $need; $k++) {
        $combos = $combos * ($n - $k) / ($k + 1);
    }

    return max(1, min(TICKET_POINTS_MAX, (int) round($s[$need] / $combos * max(1, $matchs))));
}

/**
 * Remet un ticket en accord avec ses paris. Peut être appelé autant de fois qu'on veut :
 * un score corrigé reprend ou redonne exactement les points qu'il faut.
 */
function refreshTicket(PDO $pdo, int $ticketId): void
{
    $own = !$pdo->inTransaction();
    if ($own) {
        $pdo->beginTransaction();
    }
    $won = null;
    try {
        $stmt = $pdo->prepare('SELECT * FROM tickets WHERE id = ? FOR UPDATE');
        $stmt->execute([$ticketId]);
        $ticket = $stmt->fetch();
        $stmt = $pdo->prepare(
            'SELECT p.statut, p.cote, m.sport FROM predictions p
             INNER JOIN prediction_markets pm ON pm.id = p.market_id
             INNER JOIN matches m ON m.id = pm.match_id
             WHERE p.ticket_id = ? ORDER BY p.id'
        );
        $stmt->execute([$ticketId]);
        $legs = $stmt->fetchAll();
        // un vieux match effacé de la base ne doit pas changer un ticket déjà jugé
        if ($ticket && count($legs) === (int) $ticket['matchs']) {
            $state = implode('', array_map(static fn ($l) => ['en_attente' => '?', 'correct' => '1', 'incorrect' => '0', 'annule' => '-'][$l['statut']], $legs));
            if ($state !== $ticket['etat']) {
                $won = settleTicket($pdo, $ticket, $legs, $state);
            }
        }
        if ($own) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($own && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
    if ($won) {
        notifyWinPush($pdo, (int) $ticket['user_id'], 0, $won, ticketTitle($ticket), t('ticket.type_' . $ticket['type']));
    }
}

/** @return int|null points, si le ticket vient d'être gagné */
function settleTicket(PDO $pdo, array $ticket, array $legs, string $state): ?int
{
    $need = (int) $ticket['a_trouver'];
    $lost = substr_count($state, '0');
    $wait = substr_count($state, '?');
    $void = substr_count($state, '-');
    $points = 0;
    if ($void === count($legs)) {
        $status = 'annule';
    } elseif (count($legs) - $lost < $need) {
        $status = 'perdu';
    } elseif ($wait > 0) {
        $status = 'en_attente';
    } else {
        $status = 'gagne';
        $mult = 5.0;
        foreach ($legs as $l) {
            $mult = min($mult, max(1.0, eventPointsMultiplier($pdo, $l)));
        }
        $cotes = array_map(static fn ($l) => $l['statut'] === 'correct' ? (float) $l['cote'] : ($l['statut'] === 'annule' ? 1.0 : 0.0), $legs);
        $points = (int) round(ticketPoints($cotes, $need, count($legs) - $void) * $mult);
    }
    $pdo->prepare(
        'UPDATE tickets SET statut = ?, points_gagnes = ?, etat = ?, result_notified = 0,
                resolved_at = IF(? = "en_attente", NULL, UTC_TIMESTAMP()) WHERE id = ?'
    )->execute([$status, $points, $state, $status, $ticket['id']]);
    $delta = $points - (int) $ticket['points_gagnes'];
    if ($delta !== 0) {
        $pdo->prepare('UPDATE users SET points_totaux = GREATEST(0, points_totaux + ?) WHERE id = ?')->execute([$delta, $ticket['user_id']]);
        addSeasonPoints($pdo, (int) $ticket['user_id'], $delta);
    }

    return $status === 'gagne' && $delta > 0 ? $points : null;
}

/** Tickets qui contiennent ce match. */
function refreshMatchTickets(PDO $pdo, int $matchId): void
{
    $stmt = $pdo->prepare(
        'SELECT DISTINCT p.ticket_id FROM predictions p
         INNER JOIN prediction_markets pm ON pm.id = p.market_id
         WHERE pm.match_id = ? AND p.ticket_id IS NOT NULL'
    );
    $stmt->execute([$matchId]);
    foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
        refreshTicket($pdo, (int) $id);
    }
}

/** Filet de sécurité du passage automatique. */
function refreshOpenTickets(PDO $pdo): int
{
    $ids = $pdo->query('SELECT id FROM tickets WHERE statut = "en_attente"')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        refreshTicket($pdo, (int) $id);
    }

    return count($ids);
}

/** Valide un ticket combiné ou multiple, en entier ou pas du tout. */
function submitTicket(PDO $pdo, int $userId, array $picks, string $type, int $need): array
{
    ensureBetSchema($pdo);
    $n = count($picks);
    if (!in_array($type, ['combine', 'multiple'], true) || $n < ($type === 'combine' ? 2 : 3) || $n > TICKET_MATCHS_MAX) {
        throw new InvalidArgumentException(t($type === 'multiple' ? 'ticket.need_three' : 'ticket.need_two', ['max' => TICKET_MATCHS_MAX]));
    }
    if ($type === 'combine') {
        $need = $n;
    } elseif ($need < 2 || $need >= $n) {
        throw new InvalidArgumentException(t('api.bad_request'));
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO tickets (user_id, type, matchs, a_trouver, cote, points_max, created_at) VALUES (?, ?, ?, ?, 1, 0, UTC_TIMESTAMP())')
            ->execute([$userId, $type, $n, $need]);
        $id = (int) $pdo->lastInsertId();
        $seen = $cotes = [];
        foreach ($picks as $p) {
            $item = submitPrediction($pdo, $userId, (int) ($p['market_id'] ?? 0), trim((string) ($p['reponse'] ?? '')), $id);
            if (isset($seen[$item['match_id']])) {
                throw new InvalidArgumentException(t('ticket.one_per_match'));
            }
            $seen[$item['match_id']] = true;
            $cotes[] = $item['cote'];
        }
        $max = ticketPoints($cotes, $need, $n);
        $pdo->prepare('UPDATE tickets SET cote = ?, points_max = ?, etat = ? WHERE id = ?')
            ->execute([min(9999999, array_product($cotes)), $max, str_repeat('?', $n), $id]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['id' => $id, 'points_max' => $max];
}

function ticketTitle(array $ticket): string
{
    return $ticket['type'] === 'multiple'
        ? t('ticket.title_multiple', ['k' => (int) $ticket['a_trouver'], 'n' => (int) $ticket['matchs']])
        : t('ticket.title_combine', ['n' => (int) $ticket['matchs']]);
}

/**
 * Tickets d'un joueur avec leurs paris.
 * @return list<array<string,mixed>>
 */
function getUserTickets(PDO $pdo, int $userId, bool $open, int $limit = 30): array
{
    ensureBetSchema($pdo);
    ensureMatchCancelReasonSchema($pdo);
    $stmt = $pdo->prepare(
        'SELECT * FROM tickets WHERE user_id = ? AND statut ' . ($open ? '=' : '<>') . ' "en_attente"
         ORDER BY COALESCE(resolved_at, created_at) DESC, id DESC LIMIT ' . max(1, min(100, $limit))
    );
    $stmt->execute([$userId]);
    $out = [];
    foreach ($stmt->fetchAll() as $t) {
        $out[(int) $t['id']] = $t + ['legs' => []];
    }
    if ($out) {
        $rows = $pdo->query(
            'SELECT p.ticket_id, p.reponse, p.statut, p.cote, pm.type AS market_type, m.equipe_home, m.equipe_away,
                    m.competition, m.date_match, m.sport, m.score_home, m.score_away, m.resultat_1x2, m.statut AS match_statut, m.annulation_raison
             FROM predictions p
             INNER JOIN prediction_markets pm ON pm.id = p.market_id
             INNER JOIN matches m ON m.id = pm.match_id
             WHERE p.ticket_id IN (' . implode(',', array_keys($out)) . ') ORDER BY m.date_match, p.id'
        )->fetchAll();
        foreach ($rows as $r) {
            $out[(int) $r['ticket_id']]['legs'][] = $r;
        }
    }

    return array_values($out);
}
