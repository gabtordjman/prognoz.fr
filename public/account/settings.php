<?php
require __DIR__ . '/../../app/bootstrap.php';
requireLogin();

$pdo = getPDO();
ensurePredictionHistorySchema($pdo);
$user = currentUser($pdo);
$userId = (int) $user['id'];

$pseudoCooldown = profileChangeCooldownMessage($user['pseudo_changed_at'] ?? null, t('auth.action.change_pseudo'));
$passwordCooldown = profileChangeCooldownMessage($user['password_changed_at'] ?? null, t('auth.action.change_password'));
$canForceSync = userCanForceSync($pdo, $userId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrfCheck()) {
        flash('error', t('common.session_expired'));
        header('Location: ' . url('account/settings.php'));
        exit;
    }
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'change_pseudo') {
            changeUserPseudo(
                $pdo,
                $userId,
                trim($_POST['new_pseudo'] ?? ''),
                $_POST['password'] ?? ''
            );
            flash('success', t('settings.pseudo_ok'));
        } elseif ($action === 'change_surnom') {
            updateUserSurnom($pdo, $userId, (string) ($_POST['surnom'] ?? ''));
            clearCurrentUserCache();
            flash('success', t('settings.surnom_ok'));
        } elseif ($action === 'change_password') {
            changeUserPassword(
                $pdo,
                $userId,
                $_POST['current_password'] ?? '',
                $_POST['new_password'] ?? '',
                $_POST['new_password_confirm'] ?? ''
            );
            flash('success', t('settings.password_ok'));
        } elseif ($action === 'delete_account') {
            deleteUserAccount(
                $pdo,
                $userId,
                trim($_POST['confirm_pseudo'] ?? ''),
                $_POST['password'] ?? ''
            );
            header('Location: ' . url('index.php'));
            exit;
        } elseif ($action === 'sync_odds') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } elseif (!oddsQuotaAllows('odds')) {
                flash('error', 'Quota insuffisant pour les cotes (réserve gardée pour les scores).');
            } else {
                @set_time_limit(90);
                $before = countDisplayedOddsCoverage($pdo);
                $odds   = maybeSyncOdds($pdo, true);
                $after  = countDisplayedOddsCoverage($pdo);
                if (empty($odds['ran']) && !empty($odds['skipped_quota'])) {
                    flash('error', 'Sync cotes impossible (clé API, colonnes BDD, ou quota trop bas).');
                } elseif (!empty($odds['nothing_to_do']) || $after['with'] >= $after['total']) {
                    flash(
                        'success',
                        'Cotes déjà en place : ' . $after['with'] . '/' . $after['total']
                        . ' matchs affichés. Rechargez la page Matchs (Ctrl+F5).'
                    );
                } elseif ($after['with'] <= $before['with']) {
                    flash(
                        'error',
                        'Cotes : ' . $after['with'] . '/' . $after['total'] . ' matchs affichés ont des % — '
                        . 'certaines ligues ne sont pas couvertes par l’API (EU). Rechargez la page Matchs (Ctrl+F5).'
                    );
                } else {
                    flash(
                        'success',
                        'Cotes mises à jour : ' . $after['with'] . '/' . $after['total'] . ' matchs affichés'
                        . ' (+' . (int) ($odds['updated'] ?? 0) . '). Rechargez la page Matchs (Ctrl+F5).'
                    );
                }
            }
        } elseif ($action === 'resolve_results') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } else {
                @set_time_limit(120);
                $res = resolveMatchResults($pdo, true);
                if (!empty($res['quota_blocked'])) {
                    flash(
                        'error',
                        'Quota API épuisé — aucun appel /scores n’a été lancé. '
                        . 'Saisissez les scores à la main ci-dessous (0 crédit), '
                        . 'ou attendez le renouvellement du quota.'
                    );
                } else {
                    $message = 'Résultats : ' . (int) $res['resolved'] . ' match(s) clôturé(s), '
                        . (int) $res['scored'] . ' match(s) repassé(s) au scoring';
                    if ((int) $res['voided'] > 0) {
                        $message .= ', ' . (int) $res['voided'] . ' prono(s) annulé(s) (aucun résultat API après '
                            . RESULT_MAX_WAIT_DAYS . ' jours)';
                    }
                    flash(
                        ($res['resolved'] > 0 || $res['scored'] > 0 || $res['voided'] > 0) ? 'success' : 'error',
                        $message . '.'
                    );
                }
            }
        } elseif ($action === 'manual_score') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } else {
                applyManualMatchScore(
                    $pdo,
                    (int) ($_POST['match_id'] ?? 0),
                    (int) ($_POST['score_home'] ?? -1),
                    (int) ($_POST['score_away'] ?? -1)
                );
                flash('success', 'Score enregistré — points attribués (0 crédit API).');
            }
        } elseif ($action === 'cancel_match') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } else {
                $reason = normalizeMatchCancelReason((string) ($_POST['cancel_reason'] ?? 'autre'));
                if ($reason === null) {
                    $reason = 'autre';
                }
                $voided = cancelMatch($pdo, (int) ($_POST['match_id'] ?? 0), $reason);
                flash(
                    'success',
                    'Match annulé — ' . $voided . ' prono(s) à 0 pt (visible « Match annulé »).'
                );
            }
        } elseif ($action === 'grant_points') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } else {
                $target = findUserByPseudo($pdo, trim((string) ($_POST['target_pseudo'] ?? '')));
                if (!$target) {
                    throw new InvalidArgumentException('Pseudo introuvable.');
                }
                $result = grantUserPoints(
                    $pdo,
                    (int) $target['id'],
                    (int) ($_POST['points_delta'] ?? 0),
                    !empty($_POST['to_season'])
                );
                $sign = $result['delta'] > 0 ? '+' . $result['delta'] : (string) $result['delta'];
                flash(
                    'success',
                    $result['pseudo'] . ' : ' . $sign . ' pt(s)'
                    . ($result['season'] ? ' (saison + total)' : ' (total)')
                    . ' → ' . $result['points_totaux'] . ' pts totaux.'
                );
            }
        } elseif ($action === 'schedule_season_end') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } else {
                $fin = trim((string) ($_POST['season_fin'] ?? ''));
                if ($fin === '' || $fin === 'next_month') {
                    $fin = nextMonthStartDatetime();
                } else {
                    // datetime-local → Y-m-d H:i:s
                    $fin = str_replace('T', ' ', $fin);
                    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $fin)) {
                        $fin .= ':00';
                    }
                }
                $result = scheduleActiveSeasonEnd($pdo, $fin);
                flash(
                    'success',
                    'Saison #' . (int) $result['season']['id'] . ' calée jusqu’au '
                    . formatSeasonFin($result['season']['fin'])
                    . '. Ensuite : nouvelle saison jusqu’au '
                    . formatSeasonFin($result['next_end'])
                    . ' (crédits API remis le 1er du mois).'
                );
            }
        } elseif ($action === 'force_sync') {
            if (!userCanForceSync($pdo, $userId)) {
                flash('error', 'Action réservée à l’administrateur du site.');
            } elseif (isSyncLockHeld()) {
                flash('error', 'Une sync est déjà en cours. Attendez 1–2 minutes puis rechargez les matchs.');
            } elseif (triggerBackgroundMatchSync()) {
                flash('success', 'Sync lancée en arrière-plan. Rechargez la page des matchs dans 1–2 minutes.');
            } else {
                @set_time_limit(SYNC_FORCE_MAX_SECONDS + 15);
                $result = runMatchImportSync($pdo, true, false);
                maintainMatchLifecycle($pdo, false);
                $byCat = getUpcomingMatchesByCategory($pdo);
                $soccer = count($byCat['soccer'] ?? []);
                if ($result['ran']) {
                    flash(
                        'success',
                        'Sync terminée — ' . (int) $result['events_imported'] . ' match(s) importé(s), '
                        . (int) $result['active_soccer'] . ' ligue(s) foot, '
                        . $soccer . ' match(s) foot affiché(s).'
                    );
                } else {
                    $reason = $result['skip_reason'] ?? 'inconnue';
                    flash('error', 'Sync non exécutée (' . $reason . '). Réessayez dans quelques minutes.');
                }
            }
        }
    } catch (InvalidArgumentException $e) {
        flash('error', $e->getMessage());
    }
    header('Location: ' . url('account/settings.php'));
    exit;
}

$pushStatus = pushConfigStatus();
?>
<!DOCTYPE html>
<html lang="<?= e(htmlLang()) ?>"<?= function_exists('htmlUiClassAttr') ? htmlUiClassAttr() : '' ?>>
<head>
    <?php layoutHead(t('settings.title'), true, seoPage('settings')); ?>
</head>
<body>

<?php layoutTopbar($user, 'dashboard'); ?>

<main class="app-main">
    <?php layoutFlashes(); ?>
    <?php renderEspaceHead($pdo, $user, 'compte'); ?>
    <div class="settings">

    <div class="panel panel-spaced">
        <div class="panel-head"><?= e(t('settings.notify_head')) ?></div>
        <div class="panel-body">
            <p class="hint"><?= e(t('settings.notify_hint')) ?></p>
            <?php if (!$pushStatus['ok']): ?><p class="hint hint--warn"><?= e(t('settings.push_off')) ?></p><?php endif; ?>
            <p class="settings-notify-status" id="notifyStatus">—</p>
            <p class="settings-notify-diag" id="notifyDiagnostics" hidden>—</p>
            <div class="settings-notify-options">
                <label class="settings-check">
                    <input type="checkbox" id="notifyWins" checked>
                    <?= e(t('settings.notify_wins_lbl')) ?>
                </label>
                <label class="settings-check">
                    <input type="checkbox" id="notifyChat" checked>
                    <?= e(t('settings.notify_chat_lbl')) ?>
                </label>
            </div>
            <div class="settings-notify-actions">
                <button type="button" class="btn btn-primary btn-sm" id="btnEnableNotify"<?= $pushStatus['ok'] ? '' : ' disabled' ?>><?= e(t('settings.notify_enable_btn')) ?></button>
                <button type="button" class="btn btn-ghost btn-sm" id="btnTestNotify"<?= $pushStatus['ok'] ? '' : ' disabled' ?>><?= e(t('settings.notify_test_btn')) ?></button>
                <button type="button" class="btn btn-ghost btn-sm" id="btnDisableNotify" hidden><?= e(t('settings.notify_disable_btn')) ?></button>
            </div>
            <p class="hint" id="notifyTestResult" hidden></p>
        </div>
    </div>

    <div class="panel panel-spaced">
        <div class="panel-head"><?= e(t('settings.pseudo_head')) ?></div>
        <div class="panel-body">
            <p class="hint"><?= e(t('settings.pseudo_hint', ['n' => PROFILE_CHANGE_COOLDOWN_DAYS])) ?></p>
            <?php if ($pseudoCooldown): ?>
                <p class="settings-cooldown"><?= e($pseudoCooldown) ?></p>
            <?php else: ?>
                <form method="post" class="settings-pseudo-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="change_pseudo">
                    <div class="field-group">
                        <label class="field-label"><?= e(t('settings.new_pseudo')) ?></label>
                        <input type="text" name="new_pseudo" class="field-input" required minlength="3" maxlength="30" pattern="[a-zA-Z0-9_\-]+" autocomplete="username" value="<?= e($user['pseudo']) ?>">
                    </div>
                    <div class="field-group">
                        <label class="field-label"><?= e(t('settings.password_confirm')) ?></label>
                        <input type="password" name="password" class="field-input" required autocomplete="current-password">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><?= e(t('settings.save_pseudo')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel panel-spaced">
        <div class="panel-head"><?= e(t('settings.password_head')) ?></div>
        <div class="panel-body">
            <p class="hint"><?= e(t('settings.password_hint', ['n' => PROFILE_CHANGE_COOLDOWN_DAYS])) ?></p>
            <?php if ($passwordCooldown): ?>
                <p class="settings-cooldown"><?= e($passwordCooldown) ?></p>
            <?php else: ?>
                <form method="post" class="settings-password-form">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="change_password">
                    <div class="field-group">
                        <label class="field-label"><?= e(t('settings.current_password')) ?></label>
                        <input type="password" name="current_password" class="field-input" required autocomplete="current-password">
                    </div>
                    <div class="field-group">
                        <label class="field-label"><?= e(t('settings.new_password')) ?></label>
                        <input type="password" name="new_password" class="field-input" required minlength="8" autocomplete="new-password">
                    </div>
                    <div class="field-group">
                        <label class="field-label"><?= e(t('settings.confirm_new_password')) ?></label>
                        <input type="password" name="new_password_confirm" class="field-input" required minlength="8" autocomplete="new-password">
                    </div>
                    <button type="submit" class="btn btn-primary btn-sm"><?= e(t('settings.save_password')) ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="panel panel-danger">
        <div class="panel-head"><?= e(t('settings.delete_head')) ?></div>
        <div class="panel-body">
            <p class="settings-warning"><?= e(t('settings.delete_warn')) ?></p>
            <form method="post" class="settings-delete-form" onsubmit="return confirm(<?= json_encode(t('settings.delete_confirm'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS) ?>);">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="delete_account">
                <div class="field-group">
                    <label class="field-label"><?= e(t('settings.confirm_pseudo')) ?></label>
                    <input type="text" name="confirm_pseudo" class="field-input" required autocomplete="off" placeholder="<?= e($user['pseudo']) ?>">
                </div>
                <div class="field-group">
                    <label class="field-label"><?= e(t('settings.password_head')) ?></label>
                    <input type="password" name="password" class="field-input" required autocomplete="current-password">
                </div>
                <button type="submit" class="btn btn-danger btn-sm"><?= e(t('settings.delete_btn')) ?></button>
            </form>
        </div>
    </div>

    </div>
</main>

<script>
    window.PRONO_SW_URL = <?= json_encode(url('sw-notifications.js'), JSON_UNESCAPED_UNICODE) ?>;
    window.PRONO_SW_SCOPE = <?= json_encode(publicBasePath(), JSON_UNESCAPED_UNICODE) ?>;
</script>
<script src="<?= e(assetUrl('assets/js/notifications.js')) ?>"></script>
<script>
(function () {
    if (!window.PrognozNotify) return;
    PrognozNotify.syncUi();

    var winsCb = document.getElementById('notifyWins');
    var chatCb = document.getElementById('notifyChat');
    var enableBtn = document.getElementById('btnEnableNotify');
    var disableBtn = document.getElementById('btnDisableNotify');
    var testBtn = document.getElementById('btnTestNotify');
    var testResult = document.getElementById('notifyTestResult');

    if (winsCb) {
        winsCb.addEventListener('change', function () {
            PrognozNotify.setWinsEnabled(winsCb.checked);
        });
    }
    if (chatCb) {
        chatCb.addEventListener('change', function () {
            PrognozNotify.setChatEnabled(chatCb.checked);
        });
    }
    if (enableBtn) {
        enableBtn.addEventListener('click', function () {
            PrognozNotify.requestPermission().then(function () {
                PrognozNotify.syncUi();
            });
        });
    }
    if (disableBtn) {
        disableBtn.addEventListener('click', function () {
            PrognozNotify.unsubscribePush().finally(function () {
                PrognozNotify.setEnabled(false);
                PrognozNotify.syncUi();
            });
        });
    }
    if (testBtn) {
        testBtn.addEventListener('click', function () {
            testBtn.disabled = true;
            if (testResult) {
                testResult.hidden = false;
                testResult.textContent = 'Envoi en cours…';
            }
            PrognozNotify.testNotification().then(function (res) {
                if (testResult) {
                    testResult.textContent = (res && res.message) ? res.message : (res && res.ok ? 'OK' : 'Échec — vérifiez les paramètres du site.');
                }
                PrognozNotify.syncUi();
            }).finally(function () {
                testBtn.disabled = false;
            });
        });
    }
})();
</script>

<?php layoutFooter(); ?>
</body>
</html>
