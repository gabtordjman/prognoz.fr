<?php
/** Éléments communs à toutes les pages : lignes de match, en-tête de Mon espace, listes de pronos, chiffres. */
if (!defined('APP_BOOT')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

/** « Aujourd’hui », « Demain », « Samedi 2 janvier ». */
function dayLabel(int $ts): string
{
    $tz = appTimezone();
    $day = (new DateTimeImmutable('@' . $ts))->setTimezone($tz);
    $diff = (int) (new DateTimeImmutable('today', $tz))->diff($day->setTime(0, 0))->format('%r%a');
    if ($diff === 0 || $diff === 1) {
        return t($diff === 0 ? 'ui.today' : 'ui.tomorrow');
    }
    $days = explode(',', t('ui.days'));
    $months = explode(',', t('ui.months'));

    return t('ui.day', ['day' => $days[(int) $day->format('w')], 'n' => $day->format('j'), 'month' => $months[(int) $day->format('n') - 1]]);
}

/** Nom lisible d'une compétition : The Odds API abrège certains championnats. */
function competitionLabel(string $name): string
{
    static $names = ['EPL' => 'Premier League', 'NCAAB' => 'NCAA', 'WNCAAB' => 'NCAA (F)'];
    $name = trim($name);

    return $names[$name] ?? trim(explode(' - ', $name)[0]);
}

/**
 * Range des matchs par jour, puis par compétition.
 * @return array<string, array{label:string, groups:array<string, list<array<string,mixed>>>}>
 */
function groupMatchesByDay(array $matches): array
{
    usort($matches, static fn ($a, $b) => strcmp((string) $a['date_match'], (string) $b['date_match']));
    $out = [];
    foreach ($matches as $m) {
        $ts = (int) utcDatetimeTimestamp((string) $m['date_match']);
        $key = (new DateTimeImmutable('@' . $ts))->setTimezone(appTimezone())->format('Y-m-d');
        $out[$key]['label'] = $out[$key]['label'] ?? dayLabel($ts);
        $out[$key]['groups'][(string) ($m['competition'] ?: $m['sport'])][] = $m;
    }
    foreach ($out as &$day) {
        uasort($day['groups'], static fn ($a, $b) => sportLeagueDisplayBoost((string) $b[0]['sport']) <=> sportLeagueDisplayBoost((string) $a[0]['sport']));
    }

    return $out;
}

/** Une rencontre sur une ligne : heure, équipes, 1 / N / 2, et le score exact qui se déplie. */
function renderMatchRow(array $m, string $cat, array $predictions, array $userFavTeams, ?array $user): void
{
    $hasDraw = matchHasDraw($m['sport']);
    $isSoccer = isSoccerSport($m['sport']);
    $ferme = utcDatetimeTimestamp($m['date_match']) <= time();
    $market1x2 = null;
    $marketScore = null;
    $marketButeur = null;
    $marketFav = null;
    foreach ($m['markets'] as $mk) {
        if ($mk['type'] === '1x2') $market1x2 = $mk;
        if ($mk['type'] === 'score_exact') $marketScore = $mk;
        if ($mk['type'] === 'buteur') $marketButeur = $mk;
        if ($mk['type'] === 'fav_team') $marketFav = $mk;
    }
    if (!$market1x2) {
        return;
    }
    $mid1x2 = (int) $market1x2['id'];
    $choix1x2 = $predictions[$mid1x2]['reponse'] ?? null;
    $hasScoreMarket = $isSoccer && $marketScore;
    $hasButeurMarket = $isSoccer
        && $marketButeur
        && soccerSportHasScorerOdds($m['sport'])
        && !empty($marketButeur['options']);
    $buteurOptions = $hasButeurMarket ? ($marketButeur['options'] ?? []) : [];
    $favInMatch = ($user && $marketFav)
        ? matchFavoriteTeamsInMatch($m, $userFavTeams)
        : [];
    $hasFavMarket = $favInMatch !== [];
    $bets = array_values(array_filter($m['markets'], static fn ($mk) => isset(betTypes()[$mk['type']])));
    $nbExtra = count($bets) + (int) $hasScoreMarket + (int) $hasButeurMarket + (int) $hasFavMarket;
    $cotes = array_column(betChoices('1x2', $m), 2, 0);
    $ts = (int) utcDatetimeTimestamp((string) $m['date_match']);
    $hour = (new DateTimeImmutable('@' . $ts))->setTimezone(appTimezone())->format('H:i');
    ?>
    <article class="match-card mrow<?= $ferme ? ' is-picks-closed' : '' ?>"
             data-match-cat="<?= e($cat) ?>" data-match-id="<?= (int) $m['id'] ?>">
        <time class="mrow-time" datetime="<?= e(gmdate('c', $ts)) ?>"><?= e($hour) ?></time>
        <div class="mrow-teams">
            <span class="mrow-team"><?= e($m['equipe_home']) ?></span>
            <span class="mrow-team"><?= e($m['equipe_away']) ?></span>
        </div>
        <?php if ($ferme): ?>
            <p class="match-locked mrow-closed"><?= e(t('home.picks_closed')) ?></p>
        <?php else: ?>
        <div class="pick-row mrow-picks<?= $hasDraw ? '' : ' mrow-picks--two' ?>" data-market="<?= $mid1x2 ?>">
            <?php foreach ($hasDraw ? ['1', 'N', '2'] : ['1', '2'] as $val):
                $who = $val === '1' ? $m['equipe_home'] : ($val === '2' ? $m['equipe_away'] : t('js.draw'));
            ?>
            <button type="button" class="pick-btn<?= $choix1x2 === $val ? ' selected' : '' ?>" data-pick="<?= e($val) ?>" title="<?= e($who) ?>" aria-label="<?= e($who) ?>">
                <span class="pick-val"><?= e($val) ?></span>
                <span class="pick-prob"><?= e(coteText($cotes[$val])) ?></span>
            </button>
            <?php endforeach; ?>
        </div>
        <?php if ($nbExtra > 0): ?>
        <button type="button" class="match-markets-toggle mrow-more" aria-expanded="false" aria-controls="matchMarkets-<?= (int) $m['id'] ?>">
            <span><?= e(t('bet.more')) ?></span>
            <b data-more-count="<?= $nbExtra ?>">+<?= $nbExtra ?></b>
            <i class="fa-solid fa-chevron-down match-markets-chevron" aria-hidden="true"></i>
        </button>
        <div class="match-markets-extra mrow-extra" id="matchMarkets-<?= (int) $m['id'] ?>" hidden>
            <?php if ($hasFavMarket):
                $midFav = (int) $marketFav['id'];
                $choixFav = $predictions[$midFav]['reponse'] ?? null;
                $favPts = marketPoints('fav_team');
                $parsedFavPick = is_string($choixFav) ? parseFavTeamPick($choixFav) : null;
                $favClash = count($favInMatch) >= 2;
                $supportedTeam = $parsedFavPick['team']
                    ?? (!$favClash ? ($favInMatch[0] ?? null) : null);
                // Compat anciens picks W/L sans équipe
                if ($supportedTeam === null && $parsedFavPick && ($parsedFavPick['team'] ?? null) === null && !$favClash) {
                    $supportedTeam = $favInMatch[0] ?? null;
                }
                $pickW = $supportedTeam ? encodeFavTeamPick('W', $supportedTeam) : '';
                $pickL = $supportedTeam ? encodeFavTeamPick('L', $supportedTeam) : '';
                $selW = false;
                $selL = false;
                if ($parsedFavPick) {
                    $sameTeam = ($parsedFavPick['team'] ?? null) === null
                        || ($supportedTeam !== null
                            && normalizeTeamName((string) $parsedFavPick['team']) === normalizeTeamName($supportedTeam));
                    if ($sameTeam && $parsedFavPick['outcome'] === 'W') {
                        $selW = true;
                    }
                    if ($sameTeam && $parsedFavPick['outcome'] === 'L') {
                        $selL = true;
                    }
                }
            ?>
            <div class="market-block market-block-extra market-block-fav" data-bet-cat="bonus"
                 data-fav-clash="<?= $favClash ? '1' : '0' ?>"
                 data-fav-home="<?= e((string) ($m['equipe_home'] ?? '')) ?>"
                 data-fav-away="<?= e((string) ($m['equipe_away'] ?? '')) ?>">
                <div class="market-label">
                    <?= e(t('home.fav_team')) ?>
                    <span class="pts-tag pts-2">+<?= (int) $favPts ?></span>
                </div>
                <?php if ($favClash): ?>
                <div class="fav-support-row" data-fav-support-for="<?= $midFav ?>">
                    <span class="fav-support-label"><?= e(t('home.fav_support')) ?></span>
                    <?php foreach ($favInMatch as $ft):
                        $isSup = $supportedTeam !== null
                            && normalizeTeamName($supportedTeam) === normalizeTeamName($ft);
                    ?>
                    <button type="button"
                            class="fav-support-btn<?= $isSup ? ' selected' : '' ?>"
                            data-support-team="<?= e($ft) ?>"
                            aria-pressed="<?= $isSup ? 'true' : 'false' ?>">
                        <?= e($ft) ?>
                    </button>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <p class="fav-team-hint"><?= e(t('home.fav_team_of', ['team' => (string) ($favInMatch[0] ?? '')])) ?></p>
                <?php endif; ?>
                <div class="pick-row pick-row-2 fav-team-picks"
                     data-market="<?= $midFav ?>"
                     data-fav-supported="<?= e((string) ($supportedTeam ?? '')) ?>">
                    <button type="button"
                            class="pick-btn pick-btn--no-prob<?= $selW ? ' selected' : '' ?>"
                            data-pick="<?= e($pickW) ?>"
                            data-fav-outcome="W"
                            <?= $pickW === '' ? 'disabled' : '' ?>>
                        <span class="pick-val"><?= e(t('home.fav_win')) ?></span>
                    </button>
                    <button type="button"
                            class="pick-btn pick-btn--no-prob<?= $selL ? ' selected' : '' ?>"
                            data-pick="<?= e($pickL) ?>"
                            data-fav-outcome="L"
                            <?= $pickL === '' ? 'disabled' : '' ?>>
                        <span class="pick-val"><?= e(t('home.fav_lose')) ?></span>
                    </button>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($hasScoreMarket):
                $midScore = (int) $marketScore['id'];
                $choixScore = $predictions[$midScore]['reponse'] ?? null;
                $scoreCustomMax = defined('EXACT_SCORE_CUSTOM_MAX') ? (int) EXACT_SCORE_CUSTOM_MAX : 20;
                $scoreHomeVal = '';
                $scoreAwayVal = '';
                $hasScorePick = false;
                if (is_string($choixScore) && preg_match('/^(\d+)-(\d+)$/', $choixScore, $cm)) {
                    $scoreHomeVal = $cm[1];
                    $scoreAwayVal = $cm[2];
                    $hasScorePick = true;
                }
            ?>
            <div class="market-block market-block-extra" data-bet-cat="score">
                <div class="market-label"><?= e(t('home.exact_score')) ?> <span class="score-cote" data-score-cote="<?= $midScore ?>"></span></div>
                <div class="score-entry<?= $hasScorePick ? ' selected' : '' ?>"
                     data-market="<?= $midScore ?>"
                     data-max="<?= $scoreCustomMax ?>">
                    <div class="score-entry-side">
                        <span class="score-entry-team" title="<?= e($m['equipe_home']) ?>"><?= e($m['equipe_home']) ?></span>
                        <div class="score-entry-control">
                            <button type="button"
                                    class="score-step"
                                    data-side="home"
                                    data-delta="-1"
                                    aria-label="<?= e(t('home.exact_score_minus')) ?>">−</button>
                            <input type="number"
                                   class="score-entry-input score-entry-home"
                                   inputmode="numeric"
                                   min="0"
                                   max="<?= $scoreCustomMax ?>"
                                   step="1"
                                   placeholder="0"
                                   value="<?= e($scoreHomeVal) ?>"
                                   aria-label="<?= e(t('home.exact_score_home')) ?>">
                            <button type="button"
                                    class="score-step"
                                    data-side="home"
                                    data-delta="1"
                                    aria-label="<?= e(t('home.exact_score_plus')) ?>">+</button>
                        </div>
                    </div>
                    <span class="score-entry-sep" aria-hidden="true">–</span>
                    <div class="score-entry-side">
                        <span class="score-entry-team" title="<?= e($m['equipe_away']) ?>"><?= e($m['equipe_away']) ?></span>
                        <div class="score-entry-control">
                            <button type="button"
                                    class="score-step"
                                    data-side="away"
                                    data-delta="-1"
                                    aria-label="<?= e(t('home.exact_score_minus')) ?>">−</button>
                            <input type="number"
                                   class="score-entry-input score-entry-away"
                                   inputmode="numeric"
                                   min="0"
                                   max="<?= $scoreCustomMax ?>"
                                   step="1"
                                   placeholder="0"
                                   value="<?= e($scoreAwayVal) ?>"
                                   aria-label="<?= e(t('home.exact_score_away')) ?>">
                            <button type="button"
                                    class="score-step"
                                    data-side="away"
                                    data-delta="1"
                                    aria-label="<?= e(t('home.exact_score_plus')) ?>">+</button>
                        </div>
                    </div>
                    <button type="button"
                            class="score-entry-clear"
                            <?= $hasScorePick ? '' : 'hidden' ?>><?= e(t('home.exact_score_clear')) ?></button>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($hasButeurMarket):
                $midButeur = (int) $marketButeur['id'];
                $choixButeur = $predictions[$midButeur]['reponse'] ?? null;
            ?>
            <div class="market-block market-block-extra market-block-buteur" data-bet-cat="bonus">
                <div class="market-label"><?= e(t('home.scorer')) ?> <span class="pts-tag pts-2">+2</span></div>
                <div class="scorer-grid" data-market="<?= $midButeur ?>">
                    <?php foreach ($buteurOptions as $playerOpt):
                        $player = marketOptionLabel($playerOpt);
                    ?>
                    <button type="button"
                            class="scorer-btn<?= $choixButeur === $player ? ' selected' : '' ?>"
                            data-pick="<?= e($player) ?>"
                            title="<?= e($player) ?>"><?= e($player) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

        </div>
        <?php endif; ?>
        <?php endif; ?>
    </article>
    <?php
}

/* ---------- Mon espace ---------- */

/** En-tête commun aux quatre onglets de Mon espace. */
function renderEspaceHead(PDO $pdo, array $user, string $tab): void
{
    $uid = (int) $user['id'];
    $open = countUserOpenTicketPredictions($pdo, $uid);
    $season = getActiveSeason($pdo);
    $pts = $season ? getUserGeneralSeasonPoints($pdo, $uid, (int) $season['id']) : 0;
    $tabs = [
        'resume' => ['account/dashboard.php', 'fa-house', t('espace.resume')],
        'pronos' => ['account/dashboard.php?vue=pronos', 'fa-ticket', t('espace.pronos')],
        'profil' => ['account/dashboard.php?vue=profil', 'fa-shirt', t('espace.profil')],
        'compte' => ['account/settings.php', 'fa-gear', t('espace.compte')],
    ];
    ?>
    <header class="me">
        <div class="me-id">
            <?php renderUserAvatar($user['pseudo'], 'lg', $user['avatar_url'] ?? null); ?>
            <div class="me-copy">
                <h1 class="me-name"><?php renderCosmeticPseudo(userDisplayName($user), shopEquippedName($user)); ?></h1>
                <p class="me-sub">
                    <?= e(t('espace.season_pts', ['n' => $pts])) ?>
                    · <?= e($open === 1 ? t('dash.sub_pending_one', ['n' => $open]) : t('dash.sub_pending_other', ['n' => $open])) ?>
                </p>
            </div>
            <a class="btn btn-ghost btn-sm me-public" href="<?= e(userProfileUrl($uid)) ?>"><i class="fa-solid fa-eye" aria-hidden="true"></i> <?= e(t('espace.public')) ?></a>
        </div>
        <nav class="tabs" aria-label="<?= e(t('dash.title')) ?>">
            <?php foreach ($tabs as $id => [$href, $icon, $label]): ?>
            <a href="<?= e(url($href)) ?>" class="tab<?= $id === $tab ? ' is-active' : '' ?>"<?= $id === $tab ? ' aria-current="page"' : '' ?>><i class="fa-solid <?= $icon ?>" aria-hidden="true"></i> <?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </header>
    <?php
}

/** Titre de page, aligné à gauche partout. */
function renderPageHead(string $title, string $sub = ''): void
{
    echo '<header class="phead"><h1 class="phead-title">', e($title), '</h1>', $sub !== '' ? '<p class="phead-sub">' . e($sub) . '</p>' : '', '</header>';
}

/**
 * Chiffres clés, toutes les cases de la même taille.
 * @param list<array{0:string|int,1:string,2?:string,3?:string}> $items valeur, libellé, lien, précision
 */
function renderTiles(array $items): void
{
    echo '<div class="tiles">';
    foreach ($items as $i) {
        $tag = !empty($i[2]) ? 'a' : 'div';
        echo '<', $tag, ' class="tile"', !empty($i[2]) ? ' href="' . e($i[2]) . '"' : '', !empty($i[3]) ? ' title="' . e($i[3]) . '"' : '', '><strong class="tile-v">', e((string) $i[0]), '</strong><span class="tile-l">', e($i[1]), '</span></', $tag, '>';
    }
    echo '</div>';
}

/** Pronos en attente, une ligne par match même s'il y en a plusieurs dessus. */
function renderOpenPronos(array $items, int $max = 0): void
{
    $by = [];
    foreach ($items as $i) {
        if (!empty($i['ticket_id'])) {
            continue;
        }
        $k = $i['home'] . '|' . $i['away'] . '|' . $i['date'];
        $by[$k] = $by[$k] ?? ['i' => $i, 'p' => []];
        $by[$k]['p'][] = $i;
    }
    if ($max > 0) {
        $by = array_slice($by, 0, $max);
    }
    echo '<ul class="plist">';
    foreach ($by as $g) {
        $i = $g['i'];
        echo '<li class="pline"><div class="pline-main"><span class="pline-match">', e($i['home']), ' – ', e($i['away']), '</span><span class="pline-meta">', e(competitionLabel((string) $i['competition'])), ' · ', e($i['date']), '</span></div><div class="pline-picks">';
        foreach ($g['p'] as $p) {
            echo '<span class="chip"><span class="chip-k">', e($p['market_label']), '</span> <b>', e(preg_replace('/^Score (?=\d)/', '', (string) $p['pick_label'])), '</b> <em>+', (int) $p['points'], '</em></span>';
        }
        echo '</div></li>';
    }
    echo '</ul>';
}

/** Un ticket combiné ou multiple : son titre, sa cote, puis chaque pari avec son état. */
function renderTicketCard(array $tk): void
{
    $badge = ['gagne' => '+' . (int) $tk['points_gagnes'] . ' ' . t('common.pts'), 'perdu' => t('ticket.lost'), 'annule' => t('ticket.void')][$tk['statut']]
        ?? t('ticket.up_to', ['n' => (int) $tk['points_max']]);
    $icons = ['correct' => 'fa-check', 'incorrect' => 'fa-xmark', 'annule' => 'fa-ban', 'en_attente' => 'fa-clock'];
    echo '<li class="tcard tcard--', e($tk['statut']), '"><div class="tcard-head"><strong>', e(ticketTitle($tk)), '</strong><span>', e(t('ticket.cote_total', ['n' => coteText((float) $tk['cote'])])), '</span><em>', e($badge), '</em></div><ul class="tcard-legs">';
    foreach ($tk['legs'] as $l) {
        $score = $l['statut'] === 'en_attente' ? formatMatchWhen((string) $l['date_match']) : formatMatchResultLine($l);
        echo '<li class="tleg tleg--', e($l['statut']), '"><i class="fa-solid ', $icons[$l['statut']] ?? 'fa-clock', '" aria-hidden="true"></i><span class="tleg-m">', e($l['equipe_home']), ' – ', e($l['equipe_away']), ' <small>', e($score), '</small></span><span class="tleg-p"><span class="chip-k">', e(marketTypeLabel($l['market_type'])), '</span> <b>', e(pickText($l)), '</b> <small>', e(coteText((float) $l['cote'])), '</small></span></li>';
    }
    echo '</ul></li>';
}

function renderTicketCards(array $tickets): void
{
    if ($tickets) {
        echo '<ul class="tcards">';
        array_map('renderTicketCard', $tickets);
        echo '</ul>';
    }
}

/** Choix du joueur, sans répéter « Score » devant un score exact. */
function pickText(array $row): string
{
    return ($row['market_type'] ?? '') === 'score_exact' ? (string) $row['reponse'] : formatPickLabel($row, (string) ($row['reponse'] ?? ''));
}

/** Pronos et tickets déjà jugés, du plus récent au plus ancien ; les paris simples d'un match restent groupés. */
function renderPronoHistory(array $history, array $tickets = []): void
{
    $by = [];
    foreach ($history as $h) {
        $by[$h['equipe_home'] . '|' . $h['equipe_away'] . '|' . ($h['date_match'] ?? $h['resolved_at'] ?? '')][] = $h;
    }
    $rows = array_map(static fn ($g) => [(string) ($g[0]['resolved_at'] ?? ''), $g, null], array_values($by));
    foreach ($tickets as $tk) {
        $rows[] = [(string) $tk['resolved_at'], null, $tk];
    }
    usort($rows, static fn ($a, $b) => strcmp($b[0], $a[0]));
    echo '<ul class="plist" id="historyPanel">';
    foreach ($rows as [, $g, $tk]) {
        if ($tk !== null) {
            renderTicketCard($tk);
            continue;
        }
        $h = $g[0];
        $fresh = false;
        foreach ($g as $x) {
            $fresh = $fresh || (($x['statut'] ?? '') === 'correct' && isFreshPredictionResult($x['resolved_at'] ?? null));
        }
        $pres = predictionHistoryPresentation($h);
        echo '<li class="pline history-item', $fresh ? ' is-result-flash' : '', '"><div class="pline-main"><span class="pline-match">', e($h['equipe_home']), ' – ', e($h['equipe_away']), ' <b class="pline-score">', e($pres['result']), '</b></span><span class="pline-meta">', !empty($h['resolved_at']) ? e(formatMatchWhen($h['resolved_at'])) : '', '</span></div><div class="pline-picks">';
        foreach ($g as $x) {
            $p = predictionHistoryPresentation($x);
            echo '<span class="chip chip--', e($p['item_class']), '"><span class="chip-k">', e(marketTypeLabel($x['market_type'] ?? '')), '</span> <b>', e(pickText($x)), '</b> <em>', e($p['badge_label']), '</em></span>';
        }
        echo '</div></li>';
    }
    echo '</ul>';
}

/** Badges de saison et paliers de points, réunis. */
function renderTrophies(array $milestones, array $rewards): void
{
    if (!$milestones && !$rewards) {
        echo '<p class="empty-msg">', e(t('espace.no_badges')), '</p>';
        return;
    }
    echo '<ul class="trophies">';
    foreach ($rewards as $r) {
        $streak = (int) ($r['streak'] ?? 1);
        echo '<li>';
        renderSeasonRewardBadge($r);
        echo '<span class="trophy-t"><strong>', e(!empty($r['est_generale']) ? t('com.general_name') : (string) ($r['community_name'] ?? '')), '</strong><span>', e($streak >= 2 ? t('season.streak_meta', ['n' => $streak]) : t('com.top_n', ['n' => (int) $r['classement']])), '</span></span></li>';
    }
    foreach ($milestones as $b) {
        echo '<li>';
        renderMilestoneBadge($b);
        echo '<span class="trophy-t"><span>', e(milestoneBadgeDesc($b)), '</span></span></li>';
    }
    echo '</ul>';
}
