<?php
require __DIR__ . '/../../app/bootstrap.php';
requireLogin();

$pdo = getPDO();
$viewer = currentUser($pdo);
$viewerId = (int) $viewer['id'];

$targetId = (int) ($_GET['id'] ?? 0);
if ($targetId <= 0 && !empty($_GET['pseudo'])) {
    $found = findUserByPseudo($pdo, trim((string) $_GET['pseudo']));
    $targetId = $found ? (int) $found['id'] : 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfCheck()) {
        flash('error', 'Session expirée, merci de réessayer.');
        header('Location: ' . userProfileUrl($targetId > 0 ? $targetId : $viewerId));
        exit;
    }
    $action = $_POST['action'] ?? '';
    $postId = (int) ($_POST['user_id'] ?? $targetId);
    try {
        if ($action === 'add_friend') {
            $u = fetchPublicUserProfile($pdo, $postId);
            if (!$u) {
                throw new InvalidArgumentException('Joueur introuvable.');
            }
            sendFriendRequest($pdo, $viewerId, $u['pseudo']);
            flash('success', 'Demande d\'ami envoyée à ' . $u['pseudo'] . '.');
        } elseif ($action === 'accept_friend') {
            respondFriendRequest($pdo, $viewerId, (int) ($_POST['friendship_id'] ?? 0), true);
            flash('success', 'Ami ajouté.');
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    header('Location: ' . userProfileUrl($postId > 0 ? $postId : $viewerId));
    exit;
}

$profile = fetchPublicUserProfile($pdo, $targetId);
if (!$profile) {
    flash('error', 'Profil introuvable.');
    header('Location: ' . url('account/friends.php'));
    exit;
}

$profileId = (int) $profile['id'];
$isSelf = $profileId === $viewerId;
$friendStatus = friendshipStatusWith($pdo, $viewerId, $profileId);
$friendship = (!$isSelf && in_array($friendStatus, ['pending_in', 'friends', 'pending_out'], true))
    ? friendshipBetween($pdo, $viewerId, $profileId)
    : null;

$activeSeason = getActiveSeason($pdo);
$seasonPoints = $activeSeason ? getUserGeneralSeasonPoints($pdo, $profileId, (int) $activeSeason['id']) : 0;
$stats = getUserPredictionStats($pdo, $profileId);
$history = getUserPredictionHistory($pdo, $profileId, 12);
$friendCount = countAcceptedFriends($pdo, $profileId);
$seasonRewards = fetchUserSeasonRewards($pdo, $profileId, 5, $viewerId);
$milestoneBadges = userMilestoneBadges((int) $profile['points_totaux']);
$profile = applyShopPreviewToUser($profile, $isSelf);
$previewItems = $profile['_shop_preview_items'] ?? [];
$equippedName = shopEquippedName($profile);
shopOverridePageBackground(shopEquippedBg($profile));
?>
<!DOCTYPE html>
<html lang="<?= e(htmlLang()) ?>"<?= function_exists('htmlUiClassAttr') ? htmlUiClassAttr() : '' ?>>
<head>
    <?php layoutHead('Profil · ' . userDisplayName($profile), true, seoPage('profile', [
        'title' => 'Profil · ' . userDisplayName($profile) . ' — Prognoz',
    ])); ?>
</head>
<body>

<?php layoutTopbar($viewer, $isSelf ? 'dashboard' : 'friends'); ?>

<main class="app-main">
    <?php layoutFlashes(); ?>

    <?php if ($previewItems !== []): ?>
    <p class="shop-preview-banner" role="status">
        <?= e(t('shop.preview_banner', ['name' => implode(' · ', array_map('shopItemName', $previewItems))])) ?>
        <a href="<?= e(url('account/shop.php')) ?>"><?= e(t('shop.preview_back')) ?></a>
    </p>
    <?php endif; ?>

    <div class="cols cols--side">
        <aside class="stack">
            <section class="panel who">
                <div class="panel-body who-body">
                    <?php renderUserAvatar($profile['pseudo'], 'lg', $profile['avatar_url'] ?? null); ?>
                    <h1 class="who-name"><?php renderCosmeticPseudo(userDisplayName($profile), $equippedName); ?><?php if (isSiteAdminUser($profileId)): ?> <?= adminBadgeHtml() ?><?php endif; ?></h1>
                    <p class="who-sub">
                        <?php $favLbl = userFavoriteSportLabel($profile['sport_favori'] ?? null); $bioTxt = trim((string) ($profile['bio'] ?? '')); ?>
                        @<?= e($profile['pseudo']) ?><?= $favLbl !== '' ? ' · ' . e($favLbl) : '' ?><?= $friendStatus === 'friends' && !$isSelf ? ' · ' . e(t('profile.already_friends')) : '' ?><?= $friendStatus === 'pending_out' ? ' · ' . e(t('profile.request_sent')) : '' ?>
                    </p>
                    <?php if ($bioTxt !== ''): ?><p class="who-bio"><?= e($bioTxt) ?></p><?php endif; ?>
                    <?php if ($isSelf): ?><a class="btn btn-ghost btn-sm" href="<?= e(url('account/dashboard.php?vue=profil')) ?>"><i class="fa-solid fa-pen" aria-hidden="true"></i> <?= e(t('dash.personalize')) ?></a><?php endif; ?>
                <?php if (!$isSelf && ($friendStatus === 'friends' || $friendStatus === 'pending_in' || $friendStatus !== 'pending_out')): ?>
                <div class="who-act">
                    <?php if ($friendStatus === 'friends'): ?>
                        <a href="<?= e(url('account/friends.php')) ?>" class="btn btn-primary btn-sm">
                            <i class="fa-solid fa-users" aria-hidden="true"></i> <?= e(t('profile.see_friends')) ?>
                        </a>
                    <?php elseif ($friendStatus === 'pending_in' && $friendship): ?>
                        <form method="post" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="accept_friend">
                            <input type="hidden" name="user_id" value="<?= $profileId ?>">
                            <input type="hidden" name="friendship_id" value="<?= (int) $friendship['id'] ?>">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i class="fa-solid fa-user-plus" aria-hidden="true"></i> <?= e(t('profile.accept_request')) ?>
                            </button>
                        </form>
                    <?php else: ?>
                        <form method="post" class="inline-form">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="add_friend">
                            <input type="hidden" name="user_id" value="<?= $profileId ?>">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <i class="fa-solid fa-user-plus" aria-hidden="true"></i> <?= e(t('profile.add_friend')) ?>
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
                    <div class="look-stage"><?php renderKitDollSvg(userKitJersey($profile, shopOwnedIds($pdo, $profileId)), userKitShorts($profile), $profile['avatar_url'] ?? null, (string) $profile['pseudo'], userKitProp($profile)); ?></div>
                </div>
            </section>
        </aside>
        <div class="stack">
            <?php renderTiles([
                [(int) $seasonPoints, t('dash.season')],
                [(int) $profile['points_totaux'], t('profile.points_total')],
                [(int) $profile['serie_en_cours'], t('profile.streak')],
                [$stats['total'] > 0 ? (int) $stats['rate'] . ' %' : '–', t('dash.rate')],
                [(int) $stats['wins'] . ' / ' . (int) $stats['total'], t('dash.wins')],
                [(int) $friendCount, t('friends.title')],
            ]); ?>
            <section class="panel">
                <div class="panel-head"><?= e(t('dash.season_badges')) ?></div>
                <div class="panel-body"><?php renderTrophies($milestoneBadges, $seasonRewards); ?></div>
            </section>
            <section class="panel">
                <div class="panel-head"><?= e(t('profile.results')) ?></div>
                <div class="panel-body panel-body--flush">
                    <?php if ($history): ?><?php renderPronoHistory($history); ?><?php else: ?><p class="empty-msg"><?= e(t('profile.no_resolved')) ?></p><?php endif; ?>
                </div>
            </section>
        </div>
    </div>
</main>

<?php layoutFooter(); ?>
</body>
</html>
