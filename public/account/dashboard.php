<?php
require __DIR__ . '/../../app/bootstrap.php';
requireLogin();

$pdo = getPDO();
$user = currentUser($pdo);
$userId = (int) $user['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfCheck()) {
        flash('error', t('common.session_expired'));
        header('Location: ' . url('account/dashboard.php'));
        exit;
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'upload_avatar') {
            if (empty($_FILES['avatar']) || !is_array($_FILES['avatar'])) {
                throw new InvalidArgumentException(t('avatar.err.upload'));
            }
            uploadUserAvatar($pdo, $userId, $_FILES['avatar']);
            flash('success', t('avatar.ok_upload'));
        } elseif ($action === 'remove_avatar') {
            removeUserAvatar($pdo, $userId);
            flash('success', t('avatar.ok_remove'));
        } elseif ($action === 'save_profile_extras') {
            updateUserSurnom($pdo, $userId, (string) ($_POST['surnom'] ?? ''));
            updateUserProfileExtras(
                $pdo,
                $userId,
                (string) ($_POST['bio'] ?? ''),
                (string) ($_POST['sport_favori'] ?? ''),
                (string) ($_POST['equipe_favorie'] ?? ''),
                [
                    (string) ($_POST['equipe_nationale_1'] ?? ''),
                    (string) ($_POST['equipe_nationale_2'] ?? ''),
                    (string) ($_POST['equipe_nationale_3'] ?? ''),
                ]
            );
            clearCurrentUserCache();
            flash('success', t('dash.profile_saved'));
        } elseif ($action === 'set_ui_theme') {
            setUserSiteTheme($pdo, $userId, (string) ($_POST['theme'] ?? ''));
            flash('success', t('settings.theme_ok'));
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    } catch (RuntimeException $e) {
        flash('error', $e->getMessage());
    } catch (Throwable $e) {
        error_log('Prognoz avatar upload: ' . $e->getMessage());
        flash('error', t('avatar.err.generic'));
    }
    header('Location: ' . url('account/dashboard.php?vue=profil'));
    exit;
}

$vue = in_array($_GET['vue'] ?? '', ['pronos', 'profil'], true) ? (string) $_GET['vue'] : 'resume';
$user = currentUser($pdo);
$userId = (int) $user['id'];
$hasAvatar = avatarPublicUrl($user['avatar_url'] ?? null) !== null;

$stmt = $pdo->prepare(
    "SELECT c.id, c.nom, c.est_generale,
            (SELECT COUNT(*) FROM community_members cm2 WHERE cm2.community_id = c.id) AS nb_membres
     FROM community_members cm
     INNER JOIN communities c ON c.id = cm.community_id
     WHERE cm.user_id = ?
     ORDER BY c.est_generale DESC, c.id ASC"
);
$stmt->execute([$userId]);
$communautes = array_map(function (array $row): array {
    return decryptCommunityRow($row, false);
}, $stmt->fetchAll());

$pronosEnCours = countUserOpenTicketPredictions($pdo, $userId);
$pronosAwaitingResult = countUserAwaitingResultPredictions($pdo, $userId);

$savedTicketRows = getUserTicket($pdo, $userId);
$savedTicketItems = array_map('ticketItemToArray', $savedTicketRows);
$savedTicketGain = 0;
$openTickets = getUserTickets($pdo, $userId, true);
$doneTickets = getUserTickets($pdo, $userId, false, 15);
$openSimples = array_values(array_filter($savedTicketItems, static fn ($i) => empty($i['ticket_id'])));
$savedTicketGain = array_sum(array_column($openTickets, 'points_max')) + array_sum(array_column($openSimples, 'points'));

$stats = getUserPredictionStats($pdo, $userId);
$history = getUserPredictionHistory($pdo, $userId, 20);
$friendCount = countAcceptedFriends($pdo, $userId);
$activeSeason = getActiveSeason($pdo);
$seasonPoints = $activeSeason ? getUserGeneralSeasonPoints($pdo, $userId, (int) $activeSeason['id']) : 0;
$seasonRewards = fetchUserSeasonRewards($pdo, $userId, 5);
$milestoneBadges = userMilestoneBadges((int) $user['points_totaux']);
$shopPts = shopBalance($user);
$favClubChoices = listFavoriteClubChoices($pdo);
$favNationalChoices = listFavoriteNationalChoices();
$currentFavClub = userFavoriteClub($user);
$currentFavNationals = userFavoriteNationals($user);
if ($currentFavClub !== null && !in_array($currentFavClub, $favClubChoices, true)) {
    array_unshift($favClubChoices, $currentFavClub);
}
foreach ($currentFavNationals as $nat) {
    if (!in_array($nat, $favNationalChoices, true)) {
        array_unshift($favNationalChoices, $nat);
    }
}
while (count($currentFavNationals) < (int) FAV_TEAMS_MAX) {
    $currentFavNationals[] = '';
}
$currentSiteTheme = resolveUserSiteTheme($user);
$siteThemes = siteThemeCatalog();
?>
<!DOCTYPE html>
<html lang="<?= e(htmlLang()) ?>"<?= function_exists('htmlUiClassAttr') ? htmlUiClassAttr() : '' ?>>
<head>
    <?php layoutHead(t('dash.title'), true, seoPage('dashboard')); ?>
</head>
<body>

<?php layoutTopbar($user, 'dashboard'); ?>

<main class="app-main">
    <?php layoutFlashes(); ?>
    <?php renderEspaceHead($pdo, $user, $vue); ?>

    <?php if ($vue === 'resume'): ?>
    <?php renderTiles([
        [(int) $seasonPoints, t('dash.season'), '', t('dash.season_hint')],
        [(int) $user['serie_en_cours'], t('dash.streak_now')],
        [$stats['total'] > 0 ? (int) $stats['rate'] . ' %' : '–', t('dash.rate')],
        [(int) $stats['wins'] . ' / ' . (int) $stats['total'], t('dash.wins')],
        [(int) $user['points_totaux'], t('dash.points'), '', t('dash.points_hint')],
        [(int) $shopPts, t('shop.wallet'), url('account/shop.php'), t('shop.lock_hint')],
    ]); ?>

    <?php renderOnboardingChecklist($pdo, $user); ?>

    <div class="cols">
        <section class="panel">
            <div class="panel-head head-split"><span><?= e(t('espace.open')) ?></span><?php if ($openSimples || $openTickets): ?><a href="<?= e(url('account/dashboard.php?vue=pronos')) ?>"><?= e(t('ui.see_all')) ?></a><?php endif; ?></div>
            <div class="panel-body panel-body--flush">
                <?php if ($openSimples || $openTickets): ?>
                    <?php renderTicketCards(array_slice($openTickets, 0, 2)); ?>
                    <?php if ($openSimples) { renderOpenPronos($openSimples, $openTickets ? 4 : 6); } ?>
                <?php else: ?>
                    <p class="empty-msg"><?= e(t('ticket.none_pending')) ?><br><a class="btn btn-primary btn-sm" href="<?= e(url('index.php')) ?>"><?= e(t('ticket.bet_today')) ?></a></p>
                <?php endif; ?>
            </div>
        </section>
        <div class="stack">
            <?php renderSeasonBanner($activeSeason, 'dashboard'); ?>
            <section class="panel">
                <div class="panel-head head-split"><span><?= e(t('com.mine')) ?></span><a href="<?= e(url('communities/index.php')) ?>"><?= e(t('ui.see_all')) ?></a></div>
                <div class="panel-body panel-body--flush">
                    <ul class="lines">
                        <?php foreach ($communautes as $c): ?>
                        <li><a href="<?= e(url('communities/view.php?id=' . (int) $c['id'])) ?>"><strong><?= e(!empty($c['est_generale']) ? t('com.general_name') : $c['nom']) ?></strong><span><?= e(t('com.members_paren', ['n' => (int) $c['nb_membres']])) ?></span><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </section>
            <section class="panel">
                <div class="panel-head"><?= e(t('dash.season_badges')) ?></div>
                <div class="panel-body"><?php renderTrophies($milestoneBadges, $seasonRewards); ?></div>
            </section>
        </div>
    </div>

    <?php elseif ($vue === 'pronos'): ?>
    <section class="panel">
        <div class="panel-head head-split"><span><?= e(t('espace.open')) ?></span><?php if ($openSimples || $openTickets): ?><span class="head-note"><?= e(t('espace.gain', ['n' => $savedTicketGain])) ?></span><?php endif; ?></div>
        <div class="panel-body panel-body--flush">
            <?php if ($openSimples || $openTickets): ?>
                <?php renderTicketCards($openTickets); ?>
                <?php if ($openSimples) { renderOpenPronos($openSimples); } ?>
            <?php else: ?>
                <p class="empty-msg"><?= e(t('ticket.none_pending')) ?><br><a class="btn btn-primary btn-sm" href="<?= e(url('index.php')) ?>"><?= e(t('ticket.bet_today')) ?></a></p>
            <?php endif; ?>
        </div>
    </section>
    <section class="panel">
        <div class="panel-head"><?= e(t('espace.done')) ?></div>
        <div class="panel-body panel-body--flush">
            <?php if ($history || $doneTickets): ?>
                <?php renderPronoHistory($history, $doneTickets); ?>
            <?php else: ?>
                <p class="empty-msg"><?= e(t('espace.none_done')) ?></p>
            <?php endif; ?>
        </div>
    </section>

    <?php else: ?>
    <div class="cols cols--side">
        <section class="panel look">
            <div class="panel-head"><?= e(t('espace.photo')) ?></div>
            <div class="panel-body look-body">
                <div class="look-stage"><?php renderKitPlayer($user, userKitJersey($user, shopOwnedIds($pdo, $userId))); ?></div>
                <?php renderKitButtonAndDialog($user); ?>
                <form method="post" enctype="multipart/form-data">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="upload_avatar">
                    <label class="btn btn-ghost btn-sm look-file"><i class="fa-solid fa-camera" aria-hidden="true"></i> <?= e($hasAvatar ? t('avatar.change') : t('avatar.add')) ?>
                        <input type="file" id="dashAvatarPick" name="avatar" accept="image/jpeg,image/png,image/webp" required class="dash-avatar-input">
                    </label>
                </form>
                <?php if ($hasAvatar): ?>
                <form method="post" onsubmit="return confirm(<?= json_encode(t('avatar.remove_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS) ?>);">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="remove_avatar">
                    <button type="submit" class="btn btn-ghost btn-sm"><i class="fa-solid fa-xmark" aria-hidden="true"></i> <?= e(t('avatar.remove')) ?></button>
                </form>
                <?php endif; ?>
            </div>
        </section>
        <form method="post" class="panel form">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="save_profile_extras">
            <div class="panel-head"><?= e(t('espace.infos')) ?></div>
            <div class="panel-body">
                <div class="dash-profile-field dash-profile-field--surnom">
                    <label class="field-label" for="dashSurnom"><?= e(t('dash.surnom')) ?></label>
                    <input type="text" class="field-input" id="dashSurnom" name="surnom" maxlength="40"
                           value="<?= e((string) ($user['surnom'] ?? '')) ?>"
                           placeholder="<?= e(t('dash.surnom_ph')) ?>" autocomplete="nickname">
                    <p class="dash-profile-hint"><?= e(t('dash.surnom_hint', ['handle' => $user['pseudo']])) ?></p>
                </div>
                <div class="dash-profile-field dash-profile-field--bio">
                    <label class="field-label" for="dashBio"><?= e(t('dash.bio')) ?></label>
                    <textarea class="field-input" id="dashBio" name="bio" rows="2" maxlength="200"
                              placeholder="<?= e(t('dash.bio_ph')) ?>"><?= e((string) ($user['bio'] ?? '')) ?></textarea>
                </div>
            </div>
            <div class="panel-head panel-head--mid"><?= e(t('espace.teams')) ?></div>
            <div class="panel-body">
                <div class="dash-profile-field dash-profile-field--sport">
                    <label class="field-label" for="dashFavSport"><?= e(t('dash.fav_sport')) ?></label>
                    <select class="field-input" id="dashFavSport" name="sport_favori">
                        <option value=""><?= e(t('dash.fav_sport_none')) ?></option>
                        <option value="soccer" <?= ($user['sport_favori'] ?? '') === 'soccer' ? 'selected' : '' ?>><?= e(t('sport.soccer')) ?></option>
                        <option value="basketball" <?= ($user['sport_favori'] ?? '') === 'basketball' ? 'selected' : '' ?>><?= e(t('sport.basketball')) ?></option>
                        <option value="tennis" <?= ($user['sport_favori'] ?? '') === 'tennis' ? 'selected' : '' ?>><?= e(t('sport.tennis')) ?></option>
                    </select>
                </div>
                <div class="dash-profile-field dash-profile-field--team">
                    <label class="field-label" for="dashFavClub"><?= e(t('dash.fav_club')) ?></label>
                    <select class="field-input" id="dashFavClub" name="equipe_favorie">
                        <option value=""><?= e(t('dash.fav_team_none')) ?></option>
                        <?php foreach ($favClubChoices as $teamName): ?>
                            <option value="<?= e($teamName) ?>" <?= $currentFavClub === $teamName ? 'selected' : '' ?>><?= e($teamName) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="dash-profile-hint"><?= e(t('dash.fav_club_hint')) ?></p>
                </div>
                <div class="dash-profile-field dash-profile-field--nationals">
                    <span class="field-label"><?= e(t('dash.fav_nationals')) ?></span>
                    <div class="dash-fav-teams">
                        <?php for ($fi = 0; $fi < (int) FAV_TEAMS_MAX; $fi++):
                            $slotVal = (string) ($currentFavNationals[$fi] ?? '');
                            $slotId = 'dashFavNat' . ($fi + 1);
                            $slotName = 'equipe_nationale_' . ($fi + 1);
                        ?>
                        <div class="dash-fav-team-slot">
                            <label class="field-label field-label--sub" for="<?= e($slotId) ?>"><?= e(t('dash.fav_national_n', ['n' => $fi + 1])) ?></label>
                            <select class="field-input" id="<?= e($slotId) ?>" name="<?= e($slotName) ?>">
                                <option value=""><?= e(t('dash.fav_team_none')) ?></option>
                                <?php foreach ($favNationalChoices as $teamName): ?>
                                    <option value="<?= e($teamName) ?>" <?= $slotVal === $teamName ? 'selected' : '' ?>><?= e($teamName) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php endfor; ?>
                    </div>
                    <p class="dash-profile-hint"><?= e(t('dash.fav_nationals_hint')) ?></p>
                </div>
                <div class="form-end"><button type="submit" class="btn btn-primary"><?= e(t('dash.save_profile')) ?></button></div>
            </div>
        </form>
    </div>

    <section class="panel">
        <div class="panel-head head-split"><span><?= e(t('espace.theme')) ?></span><a href="<?= e(url('account/shop.php?tab=bg')) ?>"><?= e(t('espace.shop_link')) ?></a></div>
        <div class="panel-body">
            <form method="post" class="theme-picker-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="set_ui_theme">
                <div class="theme-picker" role="radiogroup" aria-label="<?= e(t('settings.theme_head')) ?>">
                    <?php foreach ($siteThemes as $theme): ?>
                        <?php
                        $tid = (string) $theme['id'];
                        $checked = $tid === $currentSiteTheme;
                        ?>
                        <label class="theme-picker-card theme-picker-card--<?= e($tid) ?><?= $checked ? ' is-active' : '' ?>">
                            <input type="radio" name="theme" value="<?= e($tid) ?>"<?= $checked ? ' checked' : '' ?>>
                            <span class="theme-picker-preview" aria-hidden="true">
                                <span class="theme-picker-motif"></span>
                            </span>
                            <span class="theme-picker-copy">
                                <strong class="theme-picker-name"><?= e(t($theme['name_key'])) ?></strong>
                                <span class="theme-picker-desc"><?= e(t($theme['desc_key'])) ?></span>
                            </span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn btn-primary btn-sm theme-picker-submit">
                    <i class="fa-solid fa-palette" aria-hidden="true"></i>
                    <?= e(t('settings.theme_save')) ?>
                </button>
            </form>
            <p class="hint"><?= e(t('espace.bg_note')) ?></p>
        </div>
    </section>
    <?php endif; ?>
</main>

<?php layoutFooter(); ?>
<script>
(function () {
    var input = document.querySelector('.dash-avatar-input');
    if (input) {
        input.addEventListener('change', function () {
            if (input.files && input.files.length) {
                input.form.submit();
            }
        });
    }
    var api = window.PRONO_API || '/api/';
    setTimeout(function () {
        fetch(api + 'point_notifications.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
                mark_all_seen: true,
                csrf_token: window.PRONO_CSRF || ''
            })
        }).catch(function () {});
    }, 4000);
})();
</script>
<script src="<?= e(url('assets/js/match-effects.js')) ?>"></script>
<script src="<?= e(url('assets/js/kit.js')) ?>"></script>
</body>
</html>
