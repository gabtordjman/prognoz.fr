#!/bin/bash
# Remet en ligne Prognoz (les pronostics) à la place du site actuel de prognoz.fr. Le casino n'est jamais touché.
#   sudo bash installer.sh                    installe, teste, puis bascule prognoz.fr
#   sudo bash installer.sh --retour           remet le site précédent
#   sudo bash installer.sh --effacer-ancien   efface pour de bon l'ancien site (une archive est gardée)
# On peut le relancer : la base, les comptes et les réglages ne sont jamais écrasés.
set -euo pipefail
cd "$(dirname "$0")"
DOMAINE=${DOMAINE:-prognoz.fr}
SITE=${SITE:-/var/www/prognoz-pronos}
SAUVE=${SAUVE:-/var/backups/prognoz-pronos}
CASINO=${CASINO:-/var/www/prognoz/public/casino}
CASINO_URL=${CASINO_URL:-https://casino.$DOMAINE}
VHOSTS=${VHOSTS:-/etc/apache2/sites-enabled}
BASE=prognoz_pronos
dire() { printf '\n== %s\n' "$*"; }
stop() { echo; echo "ARRÊT : $*"; exit 1; }
oui() { local r; read -rp "$1 (oui/non) " r </dev/tty; [ "$r" = oui ]; }
[ "$(id -u)" = 0 ] || stop "à lancer avec sudo."
MODE=${1:-}
case "$MODE" in ''|--retour|--effacer-ancien) ;; *) stop "option inconnue : $MODE";; esac
install -d -m 700 "$SAUVE"
ETAT="$SAUVE/etat"; install -d -m 700 "$ETAT"

# change (ou lit) le DocumentRoot des seuls blocs Apache de ce domaine
racine() {
    DOMAINE="$DOMAINE" perl -0777 -i -pe '
        BEGIN { $d = quotemeta $ENV{DOMAINE}; $n = $ENV{NOUVEAU}; }
        s{(<VirtualHost\b.*?</VirtualHost>)}{ my $b = $1; if ($b =~ /^\s*Server(Name|Alias)\b[^\n]*(?<![\w.-])(www\.)?$d(?![\w.-])/mi) { $b =~ s/^(\s*DocumentRoot\s+)\S+/$1$n/mi; } $b }gsei' "$1"
}
lire_racines() {
    for f in "$VHOSTS"/*.conf; do DOMAINE="$DOMAINE" perl -0777 -ne '
        $d = quotemeta $ENV{DOMAINE};
        while (m{(<VirtualHost\b.*?</VirtualHost>)}gsi) { $b = $1; if ($b =~ /^\s*Server(Name|Alias)\b[^\n]*(?<![\w.-])(www\.)?$d(?![\w.-])/mi) { print "$ARGV\t", ($b =~ /^\s*DocumentRoot\s+"?([^"\s]+)/mi ? $1 : "-"), "\n"; } }' "$f"; done
}
adresse() { if grep -rqsE '<VirtualHost[^>]*:443' $(lire_racines | cut -f1 | sort -u); then echo https; else echo http; fi; }
page() { # page <hôte> <chemin> <fichier> : code HTTP, en parlant directement à ce serveur
    local p=443; [ "$PROTO" = https ] || p=80
    curl -sk -o "$3" -w '%{http_code}' --max-time 40 --resolve "$1:$p:127.0.0.1" "$PROTO://$1$2" || echo 000
}
casino_repond() { local c; c=$(page "casino.$DOMAINE" /index.php "$T/casino"); [ "$c" = 200 ] && grep -q '</html>' "$T/casino"; }
recharger() { apache2ctl configtest 2>&1 | tail -1; systemctl reload apache2; sleep 2; }
T=$(mktemp -d); trap 'rm -rf "${T:?}"' EXIT

if [ "$MODE" = --retour ]; then
    dire "Retour au site précédent"
    [ -f "$ETAT/vhosts.tgz" ] || stop "aucune bascule à annuler."
    if [ -f "$ETAT/efface" ]; then echo "L'ancien site avait été effacé, je le ressors de l'archive."; tar -xzpf "$(cat "$ETAT/archive")" -C /; rm -f "$ETAT/efface"; fi
    tar -xzpf "$ETAT/vhosts.tgz" -C /
    systemctl disable --now prognoz-pronos.timer 2>/dev/null || true
    recharger
    if [ -s "$ETAT/taches" ]; then echo "Tâches du site précédent, arrêtées pendant l'installation :"; cat "$ETAT/taches"; echo "Elles ne sont pas relancées toutes seules. Leurs copies sont dans $SAUVE."; fi
    echo "Le site précédent est de nouveau en ligne. La base des pronostics est conservée."; exit 0
fi

command -v apache2ctl >/dev/null || stop "Apache introuvable sur ce serveur."
lire_racines > "$T/racines"
[ -s "$T/racines" ] || stop "aucun site Apache ne porte le nom $DOMAINE dans $VHOSTS."
PROTO=$(adresse)

if [ "$MODE" = --effacer-ancien ]; then
    dire "Effacer l'ancien site"
    A=$(cat "$ETAT/ancien" 2>/dev/null || true); [ -n "$A" ] && [ -d "$A" ] || stop "ancien site inconnu ou déjà effacé."
    case "$A" in /var/www/?*) ;; *) stop "$A n'est pas un dossier de /var/www, je n'y touche pas.";; esac
    grep -q "	$SITE/public\$" "$T/racines" && ! grep -qv "	$SITE/public\$" "$T/racines" || stop "$DOMAINE ne montre pas encore le nouveau site."
    G=$(cat "$ETAT/archive" 2>/dev/null || true); [ -n "$G" ] && tar -tzf "$G" >/dev/null 2>&1 || stop "l'archive de l'ancien site est introuvable ou abîmée."
    echo "Dossier : $A"; echo "Archive gardée : $G"
    if [ -d "$CASINO" ]; then echo "Conservé : $CASINO"; fi
    oui "Effacer tout le reste de $A ?" || { echo "Rien n'a été effacé."; exit 0; }
    : > "$ETAT/efface"
    c="$CASINO"; garder=()
    while [ "${c#"$A"}" != "$c" ] && [ "$c" != "$A" ]; do garder+=(! -path "$c"); c=$(dirname "$c"); done
    find "$A" -mindepth 1 -depth "${garder[@]}" ! -path "$CASINO/*" -print0 | while IFS= read -r -d '' f; do if [ -d "$f" ] && [ ! -L "$f" ]; then rmdir "$f" 2>/dev/null || true; else rm -f "$f"; fi; done
    if [ -d "$CASINO" ]; then casino_repond && echo "Le casino répond toujours." || stop "le casino ne répond plus : dis-le-moi, l'archive est là."; fi
    echo "Ancien site effacé. Sa base de données n'a pas été touchée. Quand tu seras sûr de toi : rm $G"; exit 0
fi

# ---------------------------------------------------------------- installation
[ -f site/app/results.php ] || stop "le dossier « site » est introuvable à côté de ce script."
php -r 'exit(PHP_VERSION_ID >= 80100 ? 0 : 1);' || stop "il faut PHP 8.1 ou plus récent (ici : $(php -r 'echo PHP_VERSION;'))."
dire "Ce que j'ai trouvé"
while IFS=$'\t' read -r f r; do echo "$(basename "$f") : $r"; done < "$T/racines"
ACTUEL=$(cut -f2 "$T/racines" | grep -vx -- - | grep -vx "$SITE/public" | sort | uniq -c | sort -rn | awk 'NR==1{print $2}' || true)
AVAIT_CASINO=non; if casino_repond; then AVAIT_CASINO=oui; fi
echo "Casino : $([ $AVAIT_CASINO = oui ] && echo "en ligne, je vérifierai qu'il l'est encore à la fin" || echo "pas de réponse depuis ce serveur")"
oui "Installer les pronostics dans $SITE et leur donner $DOMAINE ?" || exit 0

dire "Paquets"
manque=(); modules=$'\n'"$(php -m | tr 'A-Z' 'a-z')"$'\n'
for e in pdo_mysql:php-mysql gd:php-gd curl:php-curl mbstring:php-mbstring xml:php-xml; do [[ "$modules" == *$'\n'"${e%%:*}"$'\n'* ]] || manque+=("${e##*:}"); done
for c in rsync:rsync perl:perl curl:curl unzip:unzip composer:composer; do command -v "${c%%:*}" >/dev/null || manque+=("${c##*:}"); done
command -v mariadbd >/dev/null || command -v mysqld >/dev/null || manque+=(mariadb-server)
if [ ${#manque[@]} -gt 0 ]; then echo "À installer : ${manque[*]}"; apt-get update -q; DEBIAN_FRONTEND=noninteractive apt-get install -y -q "${manque[@]}"; else echo "Tout est déjà là."; fi

dire "Sauvegarde"
date=$(date +%Y%m%d-%H%M%S)
if [ -n "$ACTUEL" ] && [ -d "$ACTUEL" ]; then
    A="$ACTUEL"; [ "$(basename "$A")" != public ] || A=$(dirname "$A")
    case "$A" in /var/www/?*) ;; *) A="$ACTUEL";; esac
    tar -czf "$SAUVE/ancien-site-$date.tgz" --exclude="${CASINO#/}" -C / "${A#/}"; chmod 600 "$SAUVE/ancien-site-$date.tgz"
    echo "$A" > "$ETAT/ancien"; echo "$SAUVE/ancien-site-$date.tgz" > "$ETAT/archive"; echo "Site actuel : $SAUVE/ancien-site-$date.tgz"
fi
if [ -n "$ACTUEL" ]; then cut -f1 "$T/racines" | sort -u | while read -r f; do readlink -f "$f"; done | sort -u | tar -czf "$ETAT/vhosts.tgz" -P -T -; echo "Réglages Apache : $ETAT/vhosts.tgz"; fi

dire "Fichiers"
install -d "$SITE"
rsync -a --delete --exclude='/.env' --exclude='/var/' --exclude='/vendor/' --exclude='/public/uploads/avatars/*' site/ "$SITE/"
install -d "$SITE/var/cache" "$SITE/public/uploads/avatars"
echo "$SITE"

dire "Base de données"
systemctl start mariadb 2>/dev/null || systemctl start mysql 2>/dev/null || true
if mysql -e 'SELECT 1' >/dev/null 2>&1; then M=(mysql); else echo "MySQL demande le mot de passe de son compte root (il n'est pas conservé) :"; read -rsp "> " p </dev/tty; echo; umask 077; printf '[client]\nuser=root\npassword="%s"\n' "$p" > "$T/my.cnf"; umask 022; M=(mysql --defaults-extra-file="$T/my.cnf"); "${M[@]}" -e 'SELECT 1' >/dev/null || stop "mot de passe MySQL refusé."; fi
umask 077
if [ ! -f "$SITE/.env" ]; then
    cle() { local r; read -rsp "$1 : " r </dev/tty; echo >&2; printf '%s' "$r" | tr -d '[:space:]'; }
    passe=$(openssl rand -hex 24)
    echo; echo "Colle les clés ici, elles ne s'affichent pas. Entrée vide = plus tard, dans $SITE/.env"
    odds=$(cle "Clé The Odds API (une seule)")
    foot=$(cle "Clé football-data.org")
    echo; echo "Envoi des e-mails (mot de passe oublié). Entrée vide au premier = plus tard."
    read -rp "Serveur SMTP, par exemple mail73.lwspanel.com : " smtp </dev/tty
    boite="admin@$DOMAINE"; mdp=""
    if [ -n "$smtp" ]; then read -rp "Adresse d'envoi [$boite] : " b </dev/tty; boite=${b:-$boite}; read -rsp "Mot de passe de cette boîte : " mdp </dev/tty; echo; fi
    echo; echo "Choisis le mot de passe de ta page d'administration (16 caractères au moins)."
    while :; do read -rsp "Mot de passe : " a </dev/tty; echo; read -rsp "Encore une fois : " a2 </dev/tty; echo; if [ "$a" != "$a2" ]; then echo "Ils sont différents."; elif [ ${#a} -lt 16 ]; then echo "Trop court."; else break; fi; done
    hache=$(printf '%s' "$a" | php -r 'echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);'); unset a a2
    slug=$(openssl rand -hex 16)
    php tools-env.php site/.env.example "$SITE/.env.neuf" <<ENV
DB_HOST=localhost
DB_NAME=$BASE
DB_USER=$BASE
DB_PASS=$passe
ODDS_API_KEY=$odds
FOOTBALL_DATA_KEY=$foot
CASINO_URL=$CASINO_URL
APP_BETA=0
APP_CONTACT_EMAIL=admin@$DOMAINE
APP_URL=$PROTO://$DOMAINE
MAIL_FROM=$boite
MAIL_SMTP_HOST=$smtp
MAIL_SMTP_USER=$boite
MAIL_SMTP_PASS=$mdp
APP_ENCRYPTION_KEY=$(openssl rand -base64 32)
CRON_SECRET=$(openssl rand -hex 24)
ADMIN_PANEL_SLUG=$slug
ADMIN_USERNAME=gabriel
ADMIN_PASSWORD_HASH=$hache
ENV
    "${M[@]}" <<SQL
CREATE DATABASE IF NOT EXISTS $BASE CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$BASE'@'localhost' IDENTIFIED BY '$passe';
ALTER USER '$BASE'@'localhost' IDENTIFIED BY '$passe';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES, LOCK TABLES ON $BASE.* TO '$BASE'@'localhost';
SQL
    mv "$SITE/.env.neuf" "$SITE/.env"
else echo "Réglages existants conservés."; fi
if [ -z "$("${M[@]}" -N -e "SHOW TABLES FROM $BASE LIKE 'users'")" ]; then
    grep -vE '^(CREATE DATABASE|USE )' site/schema.sql | "${M[@]}" --default-character-set=utf8mb4 "$BASE"; echo "Base $BASE créée, vide."
else echo "Base $BASE conservée."; fi
umask 022

dire "Notifications (facultatif)"
if (cd "$SITE" && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-plugins --no-scripts -q >"$T/composer" 2>&1); then
    if ! grep -q '^VAPID_PUBLIC_KEY=.' "$SITE/.env"; then (cd "$SITE" && php tools/generate_vapid.php 2>/dev/null | grep -E '^VAPID_(PUBLIC|PRIVATE)_KEY=' > "$T/vapid") || true
        if [ "$(wc -l < "$T/vapid")" = 2 ]; then umask 077; grep -vE '^VAPID_(PUBLIC|PRIVATE)_KEY=' "$SITE/.env" > "$T/env"; cat "$T/env" "$T/vapid" > "$SITE/.env"; umask 022; fi; fi
    echo "Prêtes."
else echo "Pas installées (il faut PHP 8.2 et Composer). Le reste du site marche sans."; fi

chown -R root:www-data "$SITE"; find "$SITE" -path "$SITE/vendor" -prune -o -type d -exec chmod 755 {} +; find "$SITE" -path "$SITE/vendor" -prune -o -type f -exec chmod 644 {} +
chmod 660 "$SITE/.env"   # la page d'administration y range le mode maintenance
chown -R www-data:www-data "$SITE/var" "$SITE/public/uploads/avatars"; chmod 750 "$SITE/app" "$SITE/var" "$SITE/tools"

dire "Premier passage : matchs et pourcentages (jusqu'à cinq minutes)"
cat > /etc/systemd/system/prognoz-pronos.service <<UNIT
[Unit]
Description=Prognoz, pronostics : calendrier, resultats, points
After=network-online.target mariadb.service mysql.service
[Service]
Type=oneshot
User=www-data
WorkingDirectory=$SITE
ExecStart=$(command -v php) $SITE/tools/passage.php
TimeoutStartSec=600
NoNewPrivileges=yes
PrivateTmp=yes
UNIT
cat > /etc/systemd/system/prognoz-pronos.timer <<UNIT
[Unit]
Description=Prognoz, pronostics : toutes les dix minutes
[Timer]
OnBootSec=3min
OnCalendar=*:0/10
RandomizedDelaySec=60
[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
runuser -u www-data -- php "$SITE/tools/passage.php" > "$T/passage" 2>&1 || { cat "$T/passage"; stop "le premier passage a échoué. Rien n'a changé sur $DOMAINE."; }
n=$("${M[@]}" -N -e "SELECT COUNT(*) FROM $BASE.matches"); echo "Matchs dans la base : $n"
if [ "$n" = 0 ]; then echo "Aucun match : la clé The Odds API est vide ou refusée. Corrige-la dans $SITE/.env, puis : sudo systemctl start prognoz-pronos"; oui "Continuer quand même ?" || exit 0; fi

dire "Bascule de $DOMAINE"
cat > /etc/apache2/conf-available/prognoz-pronos.conf <<APACHE
<Directory $SITE>
    Require all denied
</Directory>
<Directory $SITE/public>
    Options -Indexes +FollowSymLinks
    AllowOverride All
    Require all granted
</Directory>
<Directory $SITE/public/uploads>
    <FilesMatch "\.(php|phtml|phar)$">
        Require all denied
    </FilesMatch>
</Directory>
APACHE
a2enmod -q rewrite headers >/dev/null; a2enconf -q prognoz-pronos >/dev/null
cut -f1 "$T/racines" | sort -u | while read -r f; do NOUVEAU="$SITE/public" racine "$(readlink -f "$f")"; done
defaire() { tar -xzpf "$ETAT/vhosts.tgz" -C /; systemctl reload apache2; stop "$1 J'ai remis le site précédent."; }
apache2ctl configtest >"$T/conf" 2>&1 || { cat "$T/conf"; defaire "Apache refuse les nouveaux réglages."; }
recharger
for u in / /auth/login /auth/register /legal/cgu; do c=$(page "$DOMAINE" "$u" "$T/p"); if [ "$c" != 200 ] || ! grep -q 'brand-lockup\|auth-brand\|legal-page' "$T/p" || grep -qE 'Fatal error|Parse error' "$T/p"; then defaire "La page $u ne répond pas bien (code $c)."; fi; done
c=$(page "$DOMAINE" /.env "$T/p"); [ "$c" != 200 ] || defaire "Le fichier de réglages serait visible."
if [ $AVAIT_CASINO = oui ] && ! casino_repond; then defaire "Le casino ne répondait plus."; fi
systemctl enable -q --now prognoz-pronos.timer
echo "$DOMAINE montre les pronostics$([ $AVAIT_CASINO = oui ] && echo ", et le casino répond toujours")."

dire "Anciennes tâches automatiques (bulletin Telegram...)"
A=$(cat "$ETAT/ancien" 2>/dev/null || true); : > "$T/taches"
if [ -n "$A" ]; then
    { grep -rlsF -- "$A" /etc/cron.d /etc/cron.hourly /etc/cron.daily || true; } | while read -r f; do if sed "s#${CASINO}##g" "$f" | grep -vE '^\s*#' | grep -qF -- "$A/"; then echo "fichier	$f"; fi; done >> "$T/taches"
    for f in /etc/systemd/system/*.service; do [ -f "$f" ] || continue; case "$(basename "$f")" in prognoz-auto.service|prognoz-pronos.service) continue;; esac; if sed "s#${CASINO}##g" "$f" | grep -qF -- "$A/"; then echo "service	$(basename "$f" .service)"; fi; done >> "$T/taches"
    for f in /var/spool/cron/crontabs/*; do [ -f "$f" ] || continue; if sed "s#${CASINO}##g" "$f" | grep -vE '^\s*#' | grep -qF -- "$A/"; then echo "crontab	$(basename "$f")"; fi; done >> "$T/taches"
fi
if [ -s "$T/taches" ]; then
    echo "Elles lancent des scripts de l'ancien site :"; cat "$T/taches"
    if oui "Les arrêter ?"; then
        cat "$T/taches" >> "$ETAT/taches"
        while IFS=$'\t' read -r k v; do case "$k" in
            fichier) mv "$v" "$SAUVE/$(basename "$v")-$date";;
            service) cp "/etc/systemd/system/$v.service" "$SAUVE/"; systemctl disable --now "$v.timer" 2>/dev/null || true; systemctl disable --now "$v.service" 2>/dev/null || true;;
            crontab) crontab -u "$v" -l > "$SAUVE/crontab-$v-$date"; awk -v a="$A/" -v c="$CASINO" '{ l = $0; while (i = index(l, c)) l = substr(l, 1, i - 1) substr(l, i + length(c)); if ($0 !~ /^[ \t]*#/ && index(l, a)) print "# arrêté " $0; else print }' "$SAUVE/crontab-$v-$date" | crontab -u "$v" -;;
        esac; done < "$T/taches"
        echo "Arrêtées, copies dans $SAUVE."
    fi
else echo "Aucune trouvée. Si le bulletin Telegram part encore demain, dis-le-moi."; fi

cat > /etc/cron.d/prognoz-pronos <<CRON
# Sauvegarde la base chaque nuit (quatorze jours gardés).
SHELL=/bin/bash
37 4 * * * root umask 077; mysqldump --single-transaction $BASE 2>/dev/null | gzip > $SAUVE/base-\$(date +\%Y\%m\%d).sql.gz; find $SAUVE -maxdepth 1 -name 'base-*.sql.gz' -mtime +14 -delete
CRON
chmod 644 /etc/cron.d/prognoz-pronos

dire "Terminé"
echo "Site            : $PROTO://$DOMAINE"
echo "Administration  : $PROTO://$DOMAINE/admin/?s=$(sed -n 's/^ADMIN_PANEL_SLUG=//p' "$SITE/.env" | tr -d '"')    (utilisateur : $(sed -n 's/^ADMIN_USERNAME=//p' "$SITE/.env" | tr -d '"'))"
echo "Garde cette adresse pour toi, elle est secrète."
echo "Revenir en arrière : sudo bash installer.sh --retour"
echo "Quand tout te va   : sudo bash installer.sh --effacer-ancien"
