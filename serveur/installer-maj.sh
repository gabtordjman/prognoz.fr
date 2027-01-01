#!/bin/bash
# Mises à jour automatiques des pronostics (prognoz.fr) depuis GitHub. À lancer une fois :
#   sudo bash installer-maj.sh            installe
#   sudo bash installer-maj.sh --retirer  arrête tout et enlève la clé du serveur
# Suivre : journalctl -u prognoz-maj -n 30        Mettre en pause : systemctl stop prognoz-maj.timer
set -euo pipefail
DEPOT=${DEPOT:-git@github.com:gabtordjman/prognoz.fr.git}
CLE=/root/.ssh/prognoz_pronos
[ "$(id -u)" = 0 ] || { echo "À lancer avec sudo."; exit 1; }
if [ "${1:-}" = --retirer ]; then
    systemctl disable --now prognoz-maj.timer 2>/dev/null || true
    rm -f /etc/systemd/system/prognoz-maj.service /etc/systemd/system/prognoz-maj.timer /usr/local/sbin/prognoz-maj /root/.ssh/prognoz_pronos /root/.ssh/prognoz_pronos.pub
    systemctl daemon-reload
    echo "C'est arrêté. Le site reste en place. Supprime aussi la clé dans GitHub (Settings, Deploy keys)."; exit 0
fi
[ -f /var/www/prognoz-pronos/app/results.php ] || { echo "Les pronostics ne sont pas installés sur ce serveur."; exit 1; }
command -v git >/dev/null || { apt-get update -q; apt-get install -y -q git; }

install -d -m 700 /root/.ssh
[ -f "$CLE" ] || ssh-keygen -q -t ed25519 -N '' -C "pronostics, lecture seule" -f "$CLE"
# clé publique officielle de GitHub : on ne parle qu'au vrai
echo 'github.com ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl' > /root/.ssh/prognoz_github
export GIT_SSH_COMMAND="ssh -i $CLE -o IdentitiesOnly=yes -o UserKnownHostsFile=/root/.ssh/prognoz_github -o StrictHostKeyChecking=yes -o BatchMode=yes"
until git ls-remote "$DEPOT" HEAD >/dev/null 2>&1; do
    echo; echo "Ouvre https://github.com/gabtordjman/prognoz.fr/settings/keys/new"
    echo "Titre : serveur pronos. Colle cette ligne, et ne coche PAS « Allow write access » :"; echo
    cat "$CLE.pub"; echo
    read -rp "Appuie sur Entrée quand la clé est ajoutée (Ctrl+C pour arrêter) " _ </dev/tty
done
echo "GitHub répond, la clé marche."

cat > /usr/local/sbin/prognoz-maj <<'FIN_MAJ'
#!/bin/bash
# Installe la dernière version du dépôt. Aucun script du dépôt n'est lancé en root : les fichiers sont seulement copiés.
set -euo pipefail
SITE=${SITE:-/var/www/prognoz-pronos}
SAUVE=${SAUVE:-/var/backups/prognoz-pronos}
ETAT=${ETAT:-/var/lib/prognoz-maj}
DOMAINE=${DOMAINE:-prognoz.fr}
export GIT_SSH_COMMAND="ssh -i /root/.ssh/prognoz_pronos -o IdentitiesOnly=yes -o UserKnownHostsFile=/root/.ssh/prognoz_github -o StrictHostKeyChecking=yes -o BatchMode=yes"
[ -f "$SITE/app/bootstrap.php" ] && [ -f "$SITE/.env" ] || { echo "Site introuvable dans $SITE."; exit 1; }
umask 077
install -d -m 700 "$ETAT" "$SAUVE"
exec 9>"$ETAT/verrou"; flock -n 9 || exit 0
G="$ETAT/depot.git"
[ -d "$G" ] || git init -q --bare "$G"
git -C "$G" fetch -q --depth 1 "$DEPOT" main
N=$(git -C "$G" rev-parse FETCH_HEAD)
[ "$N" != "$(cat "$ETAT/en-place" 2>/dev/null || true)" ] || exit 0
[ "$N" != "$(cat "$ETAT/refusee" 2>/dev/null || true)" ] || exit 0
refuser() { echo "$N" > "$ETAT/refusee"; echo "Version ${N:0:8} refusée : $1"; exit 1; }

# contrôles avant de toucher au site
git -C "$G" ls-tree -r "$N" > "$ETAT/arbre"
if grep -qvE '^100(644|755) ' "$ETAT/arbre"; then refuser "lien ou sous-module interdit"; fi
if grep -qE '	((.*/)?\.env|vendor/.*|(.*/)?\.git/.*)$' "$ETAT/arbre"; then refuser "réglages ou dossier réservé dans le dépôt"; fi
T=$(mktemp -d /tmp/prognoz-maj.XXXXXX); trap 'rm -rf "${T:?}"' EXIT
mkdir "$T/site"; git -C "$G" archive "$N" | tar -x -C "$T/site"
# ces dossiers appartiennent au serveur, le dépôt n'y écrit jamais
rm -rf "$T/site/var" "$T/site/public/uploads/avatars" "$T/site/serveur"
for f in app/bootstrap.php app/results.php public/index.php tools/passage.php; do [ -f "$T/site/$f" ] || refuser "dépôt incomplet, il manque $f"; done
while IFS= read -r -d '' f; do php -l "$f" >/dev/null 2>&1 || refuser "erreur PHP dans ${f#"$T"/site/}"; done < <(find "$T/site" -name '*.php' -print0)
export LC_ALL=C
(cd "$T/site" && find . -type f | sort) > "$ETAT/liste-neuve"

A="$SAUVE/maj-$(date +%Y%m%d-%H%M%S).tgz"
HORS=(--exclude=./var --exclude=./public/uploads/avatars --exclude=./.env)
tar -czf "$A" "${HORS[@]}" -C "$SITE" .
(cd "$SITE" && find . -path ./var -prune -o -path ./vendor -prune -o -path ./public/uploads/avatars -prune -o -type f -print | sort) > "$ETAT/liste-avant"
effacer() { while IFS= read -r f; do rm -f "${SITE:?}/${f:?}"; done; }
droits() {
    (cd "$T/site" && find . -mindepth 1 -print0) | while IFS= read -r -d '' f; do
        chown root:www-data "$SITE/$f"
        if [ -d "$SITE/$f" ]; then chmod 755 "$SITE/$f"; else chmod 644 "$SITE/$f"; fi
    done && chmod 750 "$SITE/app" "$SITE/tools"
}
marche() {
    local p c h=https q=443
    runuser -u www-data -- php -r 'define("APP_CLI_ADMIN", 1); $_SERVER["SCRIPT_NAME"] = "/admin/maj"; require $argv[1] . "/app/bootstrap.php"; getPDO()->query("SELECT COUNT(*) FROM users"); echo "ok";' "$SITE" | grep -q 'ok$' || { echo "Le site ne parle plus à sa base."; return 1; }
    grep -rqsE '<VirtualHost[^>]*:443' /etc/apache2/sites-enabled || { h=http; q=80; }
    for p in / /auth/login /auth/register /legal/cgu; do
        c=$(curl -sk -o "$T/page" -w '%{http_code}' --max-time 30 --resolve "$DOMAINE:$q:127.0.0.1" "$h://$DOMAINE$p") || return 1
        if [ "$c" != 200 ] && [ "$c" != 503 ] || ! grep -q '</html>' "$T/page" || grep -qE 'Fatal error|Parse error' "$T/page"; then echo "La page $p ne répond pas bien (code $c)."; return 1; fi
    done
}
bibli() { (cd "$SITE" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-plugins --no-scripts -q >/dev/null 2>&1 && chown -R root:www-data vendor && chmod -R u=rwX,g=rX,o=rX vendor) || echo "Notifications : la bibliothèque n'a pas pu être mise à jour."; }
change=0; cmp -s "$T/site/composer.lock" "$SITE/composer.lock" || change=1
pose=1
cp -r "$T/site/." "$SITE/" && droits || pose=0
# ce qui venait du dépôt et n'y est plus disparaît ; le reste n'est jamais effacé
if [ $pose = 1 ] && [ -f "$ETAT/liste" ]; then comm -23 "$ETAT/liste" "$ETAT/liste-neuve" | effacer; fi
if [ $change = 1 ]; then umask 022; bibli; umask 077; fi
sleep 3   # le temps que PHP relise les fichiers
if [ $pose = 0 ] || ! marche; then
    comm -13 "$ETAT/liste-avant" "$ETAT/liste-neuve" | effacer
    tar -xzpf "$A" -C "$SITE"
    refuser "l'ancienne version est remise"
fi
mv "$ETAT/liste-neuve" "$ETAT/liste"
echo "$N" > "$ETAT/en-place"
ls -1t "$SAUVE"/maj-*.tgz | tail -n +6 | while IFS= read -r f; do rm -f "${SAUVE:?}/$(basename "${f:?}")"; done
echo "Version ${N:0:8} en ligne : $(git -C "$G" log -1 --format=%s "$N")"
FIN_MAJ
chmod 700 /usr/local/sbin/prognoz-maj
cat > /etc/systemd/system/prognoz-maj.service <<UNIT
[Unit]
Description=Prognoz, pronostics : mise a jour depuis GitHub
After=network-online.target
[Service]
Type=oneshot
Environment=DEPOT=$DEPOT
ExecStart=/usr/local/sbin/prognoz-maj
TimeoutStartSec=600
UNIT
cat > /etc/systemd/system/prognoz-maj.timer <<UNIT
[Unit]
Description=Prognoz, pronostics : regarde GitHub chaque minute
[Timer]
OnBootSec=2min
OnUnitInactiveSec=1min
[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
echo "Première mise à jour..."
DEPOT="$DEPOT" /usr/local/sbin/prognoz-maj || { echo "Elle n'est pas passée, voir la ligne au-dessus. Le site n'a pas changé."; exit 1; }
systemctl enable -q --now prognoz-maj.timer
echo "C'est en place : prognoz.fr prendra chaque nouvelle version du dépôt en une ou deux minutes."
