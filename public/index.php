<?php
require __DIR__ . '/../app/bootstrap.php';

$pdo  = getPDO();
ensureBetSchema($pdo);
$user = currentUser($pdo);
ensureMatchProbColumns($pdo);
maintainMatchLifecycle($pdo, true);

$matchsByCategory = getUpcomingMatchesByCategory($pdo);
$matchsRaw = getUpcomingMatches($pdo);
$matchIds = array_column($matchsRaw, 'id');

// Matchs en direct = uniquement ceux où CE joueur a un prono ouvert.
$liveForUser = [];
$liveFootballEnabled = liveFootballConfigured();
if ($user && $liveFootballEnabled) {
    $liveForUser = getSoccerMatchesLiveForUser($pdo, (int) $user['id']);
    foreach ($liveForUser as $lm) {
        $lid = (int) $lm['id'];
        if (!in_array($lid, $matchIds, true)) {
            $matchIds[] = $lid;
        }
    }
}

$marketsByMatch = getMarketsForMatches($pdo, $matchIds);

$allMarketIds = [];
$matchs = [];
foreach ($matchsRaw as $m) {
    $m['markets'] = $marketsByMatch[(int) $m['id']] ?? [];
    foreach ($m['markets'] as $mk) {
        $allMarketIds[] = (int) $mk['id'];
    }
    $matchs[] = $m;
}
foreach ($liveForUser as $lm) {
    foreach ($marketsByMatch[(int) $lm['id']] ?? [] as $mk) {
        $allMarketIds[] = (int) $mk['id'];
    }
}
$allMarketIds = array_values(array_unique($allMarketIds));

$matchsByCategoryDisplay = [];
foreach (sportCategories() as $cat) {
    $matchsByCategoryDisplay[$cat] = [];
    foreach ($matchsByCategory[$cat] ?? [] as $m) {
        $m['markets'] = $marketsByMatch[(int) $m['id']] ?? [];
        $matchsByCategoryDisplay[$cat][] = $m;
    }
}

$liveFootballCache = liveFootballReadCache();
$liveFootballSnaps = is_array($liveFootballCache['matches'] ?? null)
    ? $liveFootballCache['matches']
    : [];

$liveMatchesDisplay = [];
foreach ($liveForUser as $m) {
    $m['markets'] = $marketsByMatch[(int) $m['id']] ?? [];
    $m['live_track'] = true;
    $liveMatchesDisplay[] = $m;
}
$liveCount = count($liveMatchesDisplay);

$predictions = getUserPredictions($pdo, $user ? (int) $user['id'] : null, $allMarketIds);
$flashes = getFlashes();
$userFavTeams = $user ? userFavoriteTeams($user) : [];
$userFavTeam = $userFavTeams[0] ?? null;
$homeHighlights = fetchHomeHighlights($pdo);

if ($user) {
    foreach (sportCategories() as $cat) {
        $matchsByCategoryDisplay[$cat] = prioritizeUnfinishedMatches(
            $matchsByCategoryDisplay[$cat],
            $predictions,
            $userFavTeams
        );
    }
}

$totalAffichés = 0;
foreach ($matchsByCategoryDisplay as $catMatchs) {
    $totalAffichés += count($catMatchs);
}
$hasHomeContent = $totalAffichés > 0 || $liveCount > 0;

$marketsMeta = [];
$goalsMeta = [];
foreach ($matchs as $m) {
    foreach ($m['markets'] as $mk) {
        $type = (string) ($mk['type'] ?? '');
        $meta = [
            'match'       => (int) $m['id'],
            'competition' => competitionLabel((string) $m['competition']),
            'home'        => $m['equipe_home'],
            'away'        => $m['equipe_away'],
            'type'        => $type,
            'label'       => marketTypeLabel($type),
            'points'      => $type === 'fav_team' ? marketPoints('fav_team') : (int) $mk['points_si_correct'],
        ];
        if ($type === '1x2' || isset(betTypes()[$type])) {
            $meta['choices'] = betChoices($type, $m);
            $cat = betTypes()[$type] ?? '';
            $meta['cat'] = $cat === 'buts' && !isSoccerSport($m['sport']) ? 'points' : $cat;
        } elseif ($type === 'score_exact') {
            $goalsMeta[(int) $m['id']] = array_map(static fn ($x) => round($x, 4), betExpectedGoals(betBaseProbs($m)));
        }
        $marketsMeta[(int) $mk['id']] = $meta;
    }
}

$validatedPicksJs = [];
if ($user) {
    foreach ($predictions as $mid => $pred) {
        if (($pred['statut'] ?? '') !== 'en_attente') {
            continue;
        }
        $validatedPicksJs[(int) $mid] = $pred['reponse'];
    }
}

// CSRF + flashes lus : on libère le verrou session pour ne pas bloquer validate_ticket / sync.
csrfToken();
releaseSession();

?>
<!DOCTYPE html>
<html lang="<?= e(htmlLang()) ?>"<?= function_exists('htmlUiClassAttr') ? htmlUiClassAttr() : '' ?>>
<head>
    <?php layoutHead(t('home.title'), true, seoPage('home')); ?>
</head>
<body>

<?php layoutTopbar($user, 'matchs'); ?>

<?php if (!$user): ?>
<header class="hero2">
    <div class="wrap hero2-in">
        <div class="hero2-copy">
            <h1><?= e(t('home.hero_title')) ?></h1>
            <p><?= e(t('home.hero_lead')) ?></p>
            <div class="hero2-cta">
                <a href="<?= e(url('auth/register.php?redirect=index.php')) ?>" class="btn btn-accent btn-lg"><?= e(t('nav.register')) ?></a>
                <a href="<?= e(url('legal/comment-ca-marche.php')) ?>" class="btn btn-ghost btn-lg"><?= e(t('nav.howto')) ?></a>
            </div>
        </div>
        <ol class="hero2-steps">
            <li><i class="fa-solid fa-futbol" aria-hidden="true"></i><span><strong><?= e(t('ui.step1')) ?></strong><?= e(t('ui.step1_d')) ?></span></li>
            <li><i class="fa-solid fa-ticket" aria-hidden="true"></i><span><strong><?= e(t('ui.step2')) ?></strong><?= e(t('ui.step2_d')) ?></span></li>
            <li><i class="fa-solid fa-trophy" aria-hidden="true"></i><span><strong><?= e(t('ui.step3')) ?></strong><?= e(t('ui.step3_d', ['n' => (int) SAISON_DUREE_JOURS])) ?></span></li>
        </ol>
    </div>
</header>
<?php endif; ?>

<main class="app-main">
    <?php foreach ($flashes as $f): ?>
        <div class="alert alert-<?= e($f['type']) ?>"><?= e($f['message']) ?></div>
    <?php endforeach; ?>

    <?php renderHomeHighlightBanner($homeHighlights ?? []); ?>
    <?php if ($user): ?><?php renderOnboardingChecklist($pdo, $user); ?><?php endif; ?>

    <div class="board" id="matches">
        <div class="board-main">
            <header class="board-head">
                <h2 class="phead-title"><?= e(t('home.title')) ?></h2>
                <?php if ($hasHomeContent): ?>
                <nav class="cats" id="sportCatNav" aria-label="<?= e(t('home.cat_aria')) ?>">
                    <button type="button" class="sport-cat-btn cat is-active" data-cat="all"><?= e(t('home.all')) ?> <small><?= $totalAffichés + $liveCount ?></small></button>
                    <?php if ($liveCount > 0): ?>
                    <button type="button" class="sport-cat-btn cat" data-cat="live"><span class="sport-cat-live-dot" aria-hidden="true"></span> <?= e(t('home.live_now')) ?> <small><?= $liveCount ?></small></button>
                    <?php endif; ?>
                    <?php foreach (sportCategories() as $cat):
                        if (!$matchsByCategoryDisplay[$cat]) {
                            continue;
                        }
                        $ui = sportCategoryUi($cat);
                    ?>
                    <button type="button" class="sport-cat-btn cat" data-cat="<?= e($cat) ?>"><?php renderSportIcon($ui['icon']); ?> <?= e($ui['label']) ?> <small><?= count($matchsByCategoryDisplay[$cat]) ?></small></button>
                    <?php endforeach; ?>
                </nav>
                <?php endif; ?>
            </header>

            <?php if (!$hasHomeContent): ?>
                <div class="panel"><div class="panel-body empty-msg"><?= e(t('home.no_matches')) ?></div></div>
            <?php endif; ?>

            <?php if ($liveCount > 0): ?>
            <section class="cat-sec" data-cat-section="live" id="liveMatchesSection">
                <h3 class="day"><?= e(t('home.live_section')) ?></h3>
                <div class="slip"><div class="slip-body">
                    <?php foreach ($liveMatchesDisplay as $m):
                        $mid = (int) $m['id'];
                        $liveSnap = $liveFootballSnaps[(string) $mid] ?? null;
                        $liveHasScore = is_array($liveSnap)
                            && isset($liveSnap['home'], $liveSnap['away'])
                            && $liveSnap['home'] !== null
                            && $liveSnap['away'] !== null;
                        $liveClock = is_array($liveSnap) ? trim((string) ($liveSnap['clock'] ?? '')) : '';
                        $liveStatus = is_array($liveSnap) ? strtoupper(trim((string) ($liveSnap['status'] ?? ''))) : '';
                        $liveFetchedAt = (int) ($liveFootballCache['fetched_at'] ?? 0);
                        $pickLines = [];
                        foreach ($m['markets'] as $mk) {
                            $mkId = (int) ($mk['id'] ?? 0);
                            if ($mkId < 1 || empty($predictions[$mkId])) {
                                continue;
                            }
                            $pred = $predictions[$mkId];
                            if (($pred['statut'] ?? '') !== 'en_attente') {
                                continue;
                            }
                            $row = array_merge($mk, $m, ['reponse' => $pred['reponse'], 'market_type' => $mk['type']]);
                            $pickLines[] = marketTypeLabel((string) $mk['type']) . ' · ' . formatPredictionPick($row);
                        }
                    ?>
                    <article class="match-card match-slip match-card--live is-live-track<?= $liveHasScore ? ' is-live' : '' ?>"
                             data-match-cat="live"
                             data-match-id="<?= $mid ?>"
                             data-live-track="1"
                             data-live-status="<?= e($liveStatus) ?>"
                             data-live-fetched-at="<?= $liveFetchedAt > 0 ? $liveFetchedAt : '' ?>"
                             data-live-clock-raw="<?= e($liveClock) ?>">
                        <div class="match-slip-edge match-slip-edge-top" aria-hidden="true"></div>
                        <div class="match-card-body">
                            <div class="match-meta">
                                <span class="match-comp match-cat-soccer"><?= e((string) $m['competition']) ?></span>
                                <span class="match-live-badge<?= $liveHasScore ? '' : ' is-waiting' ?>" data-live-badge <?= $liveClock === '' && !$liveHasScore ? 'hidden' : '' ?>>
                                    <span class="match-live-dot" aria-hidden="true"></span>
                                    <span class="match-live-clock" data-live-clock><?= $liveClock !== '' ? e($liveClock) : e(t('home.live')) ?></span>
                                </span>
                                <time><?= e(formatMatchWhen($m['date_match'])) ?></time>
                            </div>
                            <div class="match-teams">
                                <span class="team home"><?= e($m['equipe_home']) ?></span>
                                <span class="match-scoreboard" data-live-scoreboard>
                                    <span class="match-live-score" data-live-score <?= $liveHasScore ? '' : 'hidden' ?>><?php
                                        if ($liveHasScore) {
                                            echo e((int) $liveSnap['home'] . '–' . (int) $liveSnap['away']);
                                        }
                                    ?></span>
                                    <span class="vs" data-live-vs <?= $liveHasScore ? 'hidden' : '' ?>>–</span>
                                </span>
                                <span class="team away"><?= e($m['equipe_away']) ?></span>
                            </div>
                            <?php if ($pickLines !== []): ?>
                            <ul class="match-live-picks">
                                <?php foreach ($pickLines as $line): ?>
                                <li><?= e($line) ?></li>
                                <?php endforeach; ?>
                            </ul>
                            <?php endif; ?>
                        </div>
                        <div class="match-slip-edge match-slip-edge-bottom" aria-hidden="true"></div>
                    </article>
                    <?php endforeach; ?>
                </div></div>
            </section>
            <?php endif; ?>

            <?php foreach (sportCategories() as $cat):
                if (!$matchsByCategoryDisplay[$cat]) {
                    continue;
                }
                $ui = sportCategoryUi($cat);
            ?>
            <section class="cat-sec" data-cat-section="<?= e($cat) ?>">
                <?php foreach (groupMatchesByDay($matchsByCategoryDisplay[$cat]) as $day): ?>
                <h3 class="day"><?php renderSportIcon($ui['icon']); ?> <?= e($day['label']) ?></h3>
                <?php foreach ($day['groups'] as $comp => $list): ?>
                <div class="slip">
                    <div class="slip-head"><span><?= e(competitionLabel($comp)) ?></span><span class="slip-cols<?= matchHasDraw((string) $list[0]['sport']) ? '' : ' slip-cols--two' ?>" aria-hidden="true"><?= matchHasDraw((string) $list[0]['sport']) ? '<i>1</i><i>N</i><i>2</i>' : '<i>1</i><i>2</i>' ?></span></div>
                    <div class="slip-body">
                        <?php foreach ($list as $m) {
                            renderMatchRow($m, $cat, $predictions, $userFavTeams, $user);
                        } ?>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php endforeach; ?>
            </section>
            <?php endforeach; ?>
        </div>

        <?php renderTicketPanel($user, []); ?>
    </div>
</main>

<script>
    window.PRONO_USER = <?= $user ? 'true' : 'false' ?>;
    window.PRONO_CSRF = <?= json_encode(csrfToken()) ?>;
    window.PRONO_LOGIN_URL = <?= json_encode(url('auth/login.php?redirect=index.php')) ?>;
    window.PRONO_REGISTER_URL = <?= json_encode(url('auth/register.php?redirect=index.php')) ?>;
    window.PRONO_API = <?= json_encode(url('api/')) ?>;
    window.PRONO_GOALS = <?= json_encode($goalsMeta ?: new stdClass()) ?>;
    window.PRONO_MARKETS = <?= json_encode($marketsMeta, JSON_UNESCAPED_UNICODE) ?>;
    window.PRONO_VALIDATED = <?= json_encode($validatedPicksJs, JSON_UNESCAPED_UNICODE) ?>;
    window.PRONO_I18N = Object.assign({}, window.PRONO_I18N || {}, {
        live_goal: <?= json_encode(t('home.live_goal'), JSON_UNESCAPED_UNICODE) ?>
    });
</script>
<script src="<?= e(assetUrl('assets/js/predictions.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/match-effects.js')) ?>"></script>
<script src="<?= e(assetUrl('assets/js/live-scores.js')) ?>"></script>
<script>
(function () {
    var nav = document.getElementById('sportCatNav');
    if (!nav) return;
    nav.addEventListener('click', function (e) {
        var btn = e.target.closest('.sport-cat-btn');
        if (!btn) return;
        var cat = btn.getAttribute('data-cat');
        nav.querySelectorAll('.sport-cat-btn').forEach(function (b) {
            b.classList.toggle('is-active', b === btn);
        });
        document.querySelectorAll('[data-cat-section]').forEach(function (section) {
            var show = cat === 'all' || section.getAttribute('data-cat-section') === cat;
            if (show) {
                section.removeAttribute('hidden');
                requestAnimationFrame(function () {
                    section.classList.remove('is-filtered-out');
                });
            } else if (!section.classList.contains('is-filtered-out')) {
                section.classList.add('is-filtered-out');
                window.setTimeout(function () {
                    if (section.classList.contains('is-filtered-out')) {
                        section.setAttribute('hidden', '');
                    }
                }, 280);
            }
        });
    });
})();
</script>
<?php layoutFooter(); ?>
</body>
</html>
