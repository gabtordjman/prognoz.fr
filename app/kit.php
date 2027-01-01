<?php
if (!defined('APP_BOOT')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

/**
 * Le joueur : un footballeur en 3D, photographié une fois par couche (corps, short, maillot, cheveux).
 * La page empile les images ; changer de maillot, c'est changer une image.
 * Maillots aux couleurs des clubs et des pays, sans écusson ni marque.
 */

/** Short par défaut. */
const KIT_DEFAULT_SHORTS = 'shorts_black';
const KIT_BODIES = ['h', 'f'];
const KIT_SKINS = ['clair' => '#e9c3a6', 'hale' => '#c99a78', 'mat' => '#8f6248', 'fonce' => '#4e3226'];
const KIT_HAIRSTYLES = ['court', 'rase', 'boucle', 'carre', 'chignon', 'chauve'];
const KIT_HAIR_COLORS = ['noir' => '#1b1715', 'brun' => '#4a3022', 'chatain' => '#84593a', 'blond' => '#d3b274', 'roux' => '#a9532a', 'gris' => '#a3a19d'];

/**
 * Maillots, rangés par rayon. L'ordre est celui de la planche de vignettes.
 * @return array<string, array{id:string, rayon:string, shop_item?:string}>
 */
function kitJerseyCatalog(): array
{
    static $catalog = null;
    if ($catalog !== null) {
        return $catalog;
    }
    $rayons = [
        'clubs' => ['psg', 'marseille', 'lyon', 'monaco', 'lille', 'lens', 'rennes', 'nantes', 'saint_etienne', 'nice', 'strasbourg', 'toulouse', 'brest', 'annecy',
            'real_madrid', 'barcelone', 'atletico', 'juventus', 'inter', 'milan', 'naples', 'roma', 'bayern', 'dortmund', 'chelsea', 'man_city', 'man_utd', 'liverpool', 'arsenal', 'ajax', 'celtic'],
        'pays' => ['france', 'argentine', 'bresil', 'allemagne', 'espagne', 'portugal', 'italie', 'angleterre', 'pays_bas', 'belgique', 'croatie', 'maroc', 'algerie', 'tunisie', 'senegal', 'cameroun', 'japon'],
        'retro' => ['france_98', 'france_06', 'barca_09', 'ol_07', 'italy_06', 'brazil_02'],
    ];
    $catalog = [];
    foreach ($rayons as $rayon => $ids) {
        foreach ($ids as $id) {
            $catalog[$id] = ['id' => $id, 'rayon' => $rayon] + ($rayon === 'retro' ? ['shop_item' => 'kit_' . $id] : []);
        }
    }

    return $catalog;
}

/** Position d'un maillot sur la planche de vignettes ; 0 est le maillot neutre. */
function kitThumbStyle(string $jerseyId): string
{
    $i = $jerseyId === '' ? 0 : 1 + (int) array_search($jerseyId, array_keys(kitJerseyCatalog()), true);

    return 'background-position:' . ($i % 11 * 10) . '% ' . (intdiv($i, 11) * 25) . '%';
}

/** Id boutique lié à un maillot verrouillé, ou null si gratuit. */
function kitJerseyShopItemId(array $jersey): ?string
{
    return $jersey['shop_item'] ?? null;
}

function kitJerseyRequiresUnlock(array $jersey): bool
{
    return kitJerseyShopItemId($jersey) !== null;
}

/** @param list<string> $ownedCosmeticIds */
function kitUserOwnsJersey(array $jersey, array $ownedCosmeticIds): bool
{
    $shopId = kitJerseyShopItemId($jersey);

    return $shopId === null || in_array($shopId, $ownedCosmeticIds, true);
}

/** @return array<string, array{id:string, fill:string}> */
function kitShortsCatalog(): array
{
    $out = [];
    foreach (['white' => '#f4f1ea', 'black' => '#191a1e', 'navy' => '#1c2a4a', 'blue' => '#1b5fb8', 'sky' => '#7cc4ea', 'crimson' => '#a81c26', 'green' => '#12784a', 'yellow' => '#f6c92c'] as $c => $fill) {
        $out['shorts_' . $c] = ['id' => 'shorts_' . $c, 'fill' => $fill];
    }

    return $out;
}

/**
 * @return array<string, array{id:string}>
 */
function kitPropCatalog(): array
{
    static $catalog = null;
    if ($catalog !== null) {
        return $catalog;
    }

    $catalog = [
        'prop_phone' => ['id' => 'prop_phone'],
        'prop_cigarette' => ['id' => 'prop_cigarette'],
        'prop_can' => ['id' => 'prop_can'],
        'prop_ball' => ['id' => 'prop_ball'],
        'prop_coffee' => ['id' => 'prop_coffee'],
        'prop_beer' => ['id' => 'prop_beer'],
        'prop_wine' => ['id' => 'prop_wine'],
        'prop_trophy' => ['id' => 'prop_trophy'],
        'prop_dice' => ['id' => 'prop_dice'],
        'prop_money' => ['id' => 'prop_money'],
        'prop_pizza' => ['id' => 'prop_pizza'],
        'prop_burger' => ['id' => 'prop_burger'],
        'prop_headphones' => ['id' => 'prop_headphones'],
    ];

    return $catalog;
}

function kitPropEmoji(string $propId): string
{
    $map = [
        'prop_phone' => '📱',
        'prop_cigarette' => '🚬',
        'prop_can' => '🥤',
        'prop_ball' => '⚽',
        'prop_coffee' => '☕',
        'prop_beer' => '🍺',
        'prop_wine' => '🍷',
        'prop_trophy' => '🏆',
        'prop_dice' => '🎲',
        'prop_money' => '💰',
        'prop_pizza' => '🍕',
        'prop_burger' => '🍔',
        'prop_headphones' => '🎧',
    ];

    return $map[$propId] ?? '';
}

function kitJersey(?string $id): ?array
{
    if ($id === null || $id === '') {
        return null;
    }

    return kitJerseyCatalog()[$id] ?? null;
}

function kitShorts(?string $id): ?array
{
    if ($id === null || $id === '') {
        return null;
    }

    return kitShortsCatalog()[$id] ?? null;
}

function kitProp(?string $id): ?array
{
    if ($id === null || $id === '') {
        return null;
    }

    return kitPropCatalog()[$id] ?? null;
}

/** Short valide, sinon défaut (jamais vide / sous-vêtement). */
function resolveKitShortsId(?string $id): string
{
    return kitShorts($id) ? (string) $id : KIT_DEFAULT_SHORTS;
}

function kitItemName(string $id): string
{
    return t('kit.item.' . $id);
}

function ensureKitSchema(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    foreach (['kit_jersey', 'kit_shorts', 'kit_prop', 'kit_corps', 'kit_teint', 'kit_coiffe', 'kit_cheveux'] as $col) {
        try {
            if (!$pdo->query('SHOW COLUMNS FROM users LIKE ' . $pdo->quote($col))->fetch()) {
                $pdo->exec("ALTER TABLE users ADD COLUMN $col VARCHAR(32) NULL DEFAULT NULL");
            }
        } catch (Throwable $e) {
            // ajoutée au même moment par une autre page
        }
    }
}

function userKitJersey(array $user, ?array $ownedCosmeticIds = null): ?string
{
    $id = (string) ($user['kit_jersey'] ?? '');
    $jersey = kitJersey($id);
    if (!$jersey) {
        return null;
    }
    if ($ownedCosmeticIds !== null && !kitUserOwnsJersey($jersey, $ownedCosmeticIds)) {
        foreach (($user['_shop_preview_items'] ?? []) as $it) {
            if (($it['type'] ?? '') === 'kit' && (string) ($it['kit_jersey'] ?? '') === $id) {
                return $id;
            }
        }

        return null;
    }

    return $id;
}

/** Toujours un id de short catalogue. */
function userKitShorts(array $user): string
{
    return resolveKitShortsId((string) ($user['kit_shorts'] ?? ''));
}

function userKitProp(array $user): ?string
{
    $id = (string) ($user['kit_prop'] ?? '');

    return kitProp($id) ? $id : null;
}

/**
 * Tête du joueur. Tant qu'il n'a rien choisi, chacun reçoit une tête différente, toujours la même.
 * @return array{corps:string, teint:string, coiffe:string, cheveux:string}
 */
function userKitFace(array $user): array
{
    $n = crc32('tete-' . (int) ($user['id'] ?? 0));
    $skins = array_keys(KIT_SKINS);
    $colors = array_keys(KIT_HAIR_COLORS);
    $pick = static fn (string $col, array $allowed, $default) => in_array($user[$col] ?? null, $allowed, true) ? (string) $user[$col] : $default;
    $styles = ['court', 'rase', 'boucle', 'court'];

    return [
        'corps'   => $pick('kit_corps', KIT_BODIES, 'h'),
        'teint'   => $pick('kit_teint', $skins, $skins[$n % 4]),
        'coiffe'  => $pick('kit_coiffe', KIT_HAIRSTYLES, $styles[intdiv($n, 7) % 4]),
        'cheveux' => $pick('kit_cheveux', $colors, $colors[intdiv($n, 31) % 3]),
    ];
}

/** Enregistre la tenue et la tête. */
function saveUserKit(PDO $pdo, int $userId, ?string $jerseyId, ?string $shortsId, ?string $propId, array $face = []): void
{
    ensureKitSchema($pdo);
    ensureShopSchema($pdo);
    $jerseyId = $jerseyId ?: null;
    $propId = $propId ?: null;
    if ($jerseyId !== null) {
        $jersey = kitJersey($jerseyId);
        if (!$jersey) {
            throw new InvalidArgumentException(t('kit.err.unknown'));
        }
        if (!kitUserOwnsJersey($jersey, shopOwnedIds($pdo, $userId))) {
            throw new InvalidArgumentException(t('kit.err.locked'));
        }
    }
    if ($propId !== null && !kitProp($propId)) {
        throw new InvalidArgumentException(t('kit.err.unknown'));
    }
    $allowed = ['corps' => KIT_BODIES, 'teint' => array_keys(KIT_SKINS), 'coiffe' => KIT_HAIRSTYLES, 'cheveux' => array_keys(KIT_HAIR_COLORS)];
    $set = ['kit_jersey' => $jerseyId, 'kit_shorts' => resolveKitShortsId($shortsId), 'kit_prop' => $propId];
    foreach ($allowed as $k => $values) {
        if (isset($face[$k])) {
            if (!in_array($face[$k], $values, true)) {
                throw new InvalidArgumentException(t('kit.err.unknown'));
            }
            $set['kit_' . $k] = $face[$k];
        }
    }
    $pdo->prepare('UPDATE users SET ' . implode(', ', array_map(static fn ($c) => "$c = ?", array_keys($set))) . ' WHERE id = ?')
        ->execute([...array_values($set), $userId]);
}

/** Adresse d'une couche du joueur. Une seule version pour toutes : elles sont produites ensemble. */
function kitLayerUrl(string $name): string
{
    return url('assets/img/joueur/' . $name . '.webp') . '?v=1';
}

/** Le joueur en pied. $forEditor ajoute les repères dont la cabine a besoin. */
function renderKitPlayer(array $user, ?string $jerseyId, bool $forEditor = false): void
{
    $f = userKitFace($user);
    $layers = [
        'corps'   => 'corps-' . $f['corps'] . '-' . $f['teint'],
        'short'   => 'short-' . $f['corps'] . '-' . substr(userKitShorts($user), 7),
        'maillot' => 'maillot-' . $f['corps'] . '-' . ($jerseyId ?: 'neutre'),
        'cheveux' => 'cheveux-' . $f['corps'] . '-' . $f['coiffe'] . '-' . $f['cheveux'],
    ];
    $prop = userKitProp($user);
    echo '<div class="joueur"', $forEditor ? ' id="kitPlayer" data-base="' . e(url('assets/img/joueur/')) . '" data-suffix=".webp?v=1"' : '', ' role="img" aria-label="', e(t('kit.doll_alt')), '">';
    foreach ($layers as $k => $name) {
        echo '<img data-couche="', $k, '" src="', e(kitLayerUrl($name)), '" alt="" width="378" height="900" decoding="async"', $forEditor ? ' loading="lazy"' : '', '>';
    }
    echo '<span class="joueur-objet', $prop === 'prop_ball' ? ' joueur-objet--sol' : '', '" data-couche="objet">', $prop !== null ? kitPropEmoji($prop) : '', '</span></div>';
}

function renderKitButtonAndDialog(array $user): void
{
    $owned = shopOwnedIds(getPDO(), (int) ($user['id'] ?? 0));
    $jerseyId = userKitJersey($user, $owned) ?? '';
    $shortsId = userKitShorts($user);
    $propId = userKitProp($user) ?? '';
    $face = userKitFace($user);
    $shopUrl = url('account/shop.php?tab=kit');
    $swatch = static function (string $group, string $id, string $name, bool $on, string $inner, string $extra = ''): void {
        echo '<button type="button" class="kit-swatch kit-swatch--', $group, $on ? ' is-active' : '', '" data-kit="', $group, '" data-kit-id="', e($id), '" aria-pressed="', $on ? 'true' : 'false', '" title="', e($name), '"', $extra, '>', $inner, '<span class="sr-only">', e($name), '</span></button>';
    };
    $chip = static fn (string $color): string => '<span class="kit-swatch-chip" style="background:' . $color . '"></span>';
    $tabs = ['tete', 'clubs', 'pays', 'retro', 'short', 'objet'];
    ?>
    <button type="button" class="btn btn-ghost btn-sm" id="kitOpenBtn" aria-haspopup="dialog" aria-controls="kitDialog">
        <i class="fa-solid fa-shirt" aria-hidden="true"></i> <?= e(t('kit.open_btn')) ?>
    </button>

    <div class="kit-dialog" id="kitDialog" role="dialog" aria-modal="true" aria-labelledby="kitDialogTitle" hidden>
        <div class="kit-dialog-backdrop" id="kitDialogBackdrop"></div>
        <div class="kit-dialog-card kit-dialog-card--wide">
            <button type="button" class="kit-dialog-close" id="kitDialogClose" aria-label="<?= e(t('common.close')) ?>">&times;</button>
            <h2 class="kit-dialog-title" id="kitDialogTitle"><?= e(t('kit.dialog_title')) ?></h2>
            <div class="cabine">
                <div class="cabine-scene"><?php renderKitPlayer($user, $jerseyId, true); ?></div>
                <div class="cabine-choix">
                    <div class="bets-tabs" id="kitTabs" role="group">
                        <?php foreach ($tabs as $i => $tab): ?>
                        <button type="button" class="bets-tab<?= $i === 0 ? ' is-active' : '' ?>" data-tab="<?= $tab ?>" aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= e(t('kit.tab_' . $tab)) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="cabine-pane" data-pane="tete">
                        <h3><?= e(t('kit.body')) ?></h3>
                        <div class="kit-swatches">
                            <?php foreach (KIT_BODIES as $b) {
                                $swatch('corps', $b, t('kit.body_' . $b), $face['corps'] === $b, '<span class="kit-swatch-txt">' . e(t('kit.body_' . $b)) . '</span>');
                            } ?>
                        </div>
                        <h3><?= e(t('kit.skin')) ?></h3>
                        <div class="kit-swatches">
                            <?php foreach (KIT_SKINS as $id => $color) {
                                $swatch('teint', $id, t('kit.skin_' . $id), $face['teint'] === $id, $chip($color));
                            } ?>
                        </div>
                        <h3><?= e(t('kit.hair')) ?></h3>
                        <div class="kit-swatches">
                            <?php foreach (KIT_HAIRSTYLES as $id) {
                                $swatch('coiffe', $id, t('kit.hair_' . $id), $face['coiffe'] === $id, '<span class="kit-swatch-txt">' . e(t('kit.hair_' . $id)) . '</span>');
                            } ?>
                        </div>
                        <h3><?= e(t('kit.hair_color')) ?></h3>
                        <div class="kit-swatches">
                            <?php foreach (KIT_HAIR_COLORS as $id => $color) {
                                $swatch('cheveux', $id, t('kit.color_' . $id), $face['cheveux'] === $id, $chip($color));
                            } ?>
                        </div>
                    </div>
                    <?php foreach (['clubs', 'pays', 'retro'] as $rayon): ?>
                    <div class="cabine-pane" data-pane="<?= $rayon ?>" hidden>
                        <div class="kit-swatches kit-swatches--maillots">
                            <?php
                            if ($rayon === 'clubs') {
                                $swatch('jersey', '', t('kit.item.none_jersey'), $jerseyId === '', '<span class="kit-thumb" style="' . kitThumbStyle('') . '"></span>');
                            }
                            foreach (kitJerseyCatalog() as $j) {
                                if ($j['rayon'] !== $rayon) {
                                    continue;
                                }
                                $locked = !kitUserOwnsJersey($j, $owned);
                                $swatch('jersey', $j['id'], kitItemName($j['id']), $jerseyId === $j['id'], '<span class="kit-thumb" style="' . kitThumbStyle($j['id']) . '"></span>' . ($locked ? '<span class="kit-swatch-lock" aria-hidden="true"><i class="fa-solid fa-lock"></i></span>' : ''), $locked ? ' data-kit-locked="1"' : '');
                            }
                            ?>
                        </div>
                        <?php if ($rayon === 'retro'): ?>
                        <p class="hint"><?= e(t('kit.retro_hint')) ?> <a href="<?= e($shopUrl) ?>"><?= e(t('kit.retro_shop')) ?></a></p>
                        <?php endif; ?>
                    </div>
                    <?php endforeach; ?>
                    <div class="cabine-pane" data-pane="short" hidden>
                        <div class="kit-swatches">
                            <?php foreach (kitShortsCatalog() as $s) {
                                $swatch('shorts', $s['id'], kitItemName($s['id']), $shortsId === $s['id'], $chip($s['fill']));
                            } ?>
                        </div>
                    </div>
                    <div class="cabine-pane" data-pane="objet" hidden>
                        <div class="kit-swatches">
                            <?php
                            $swatch('prop', '', t('kit.item.none_prop'), $propId === '', '<i class="fa-solid fa-ban" aria-hidden="true"></i>');
                            foreach (kitPropCatalog() as $p) {
                                $swatch('prop', $p['id'], kitItemName($p['id']), $propId === $p['id'], '<span class="kit-emoji">' . kitPropEmoji($p['id']) . '</span>');
                            }
                            ?>
                        </div>
                    </div>
                    <p class="kit-save-note" id="kitSaveNote" role="status" aria-live="polite"
                       data-msg-saving="<?= e(t('kit.saving')) ?>"
                       data-msg-saved="<?= e(t('kit.saved')) ?>"
                       data-msg-error="<?= e(t('kit.err.generic')) ?>"
                       data-msg-locked="<?= e(t('kit.err.locked')) ?>"></p>
                </div>
            </div>
        </div>
    </div>
    <?php
}
