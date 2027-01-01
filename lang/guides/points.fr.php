<?php
if (!defined('APP_BOOT')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

return <<<'HTML'
<p>
    Sur {app}, les <strong>points</strong> sont la monnaie du jeu — et uniquement du jeu. Ils
    récompensent tes bons pronos, alimentent les classements et débloquent des cosmétiques.
    Ils ne s’achètent pas, ne se vendent pas et ne se convertissent jamais en argent. Ici&nbsp;:
    marchés, série, saisons, et ce qui se passe quand un résultat manque.
</p>

<h2>La cote et les points</h2>
<p>
    Chaque pari a une <strong>cote</strong>. Elle vient des chances de chaque équipe&nbsp;: plus le
    résultat est improbable, plus elle est haute. Elle est figée au moment où tu valides.
</p>
<ul>
    <li><strong>Simple</strong>&nbsp;: chaque pari compte seul et rapporte sa cote, arrondie. Une cote de
        3,45 rapporte 3&nbsp;points.</li>
    <li><strong>Combiné</strong> (2 à 8 matchs)&nbsp;: tout doit être bon. Les cotes se multiplient entre
        elles, puis par le nombre de matchs. Trois paris à 2,00 donnent 2 × 2 × 2 × 3 = 24&nbsp;points.</li>
    <li><strong>Multiple</strong> (3 à 8 matchs)&nbsp;: tu choisis combien de paris doivent être bons, par
        exemple 2 sur 3. Le gain est la moyenne de toutes les combinaisons possibles, celles qui ratent
        comptant pour zéro, multipliée par le nombre de matchs.</li>
    <li><strong>Mon équipe</strong>&nbsp;: +{pts_fav_win}&nbsp;points, en simple seulement. Jusqu’à un club plus
        {fav_max} sélections nationales dans Mon espace.</li>
</ul>
<p>
    Un ticket combiné ou multiple rapporte 100&nbsp;points au maximum, et ne prend qu’un pari par match.
    Un même pari ne se joue qu’une fois&nbsp;: dans un ticket, ou en simple.
    <strong>Un pari raté ne retire jamais de points.</strong>
</p>

<h2>Les paris proposés</h2>
<p>
    Au football&nbsp;: résultat, double chance, écart, victoire sans prendre de but, plus ou moins de buts,
    les deux équipes marquent, nombre de buts, total pair ou impair, score exact, et la mi-temps sur les
    grands championnats. Au basket&nbsp;: vainqueur, écart, plus ou moins de points, total pair ou impair.
</p>

<h2>Série de bons 1x2</h2>
<p>
    La série compte les vainqueurs corrects d’affilée. Elle multiplie uniquement les gains du
    résultat (1 / N / 2) joué en simple, selon des paliers&nbsp;:
</p>
<ul>
    <li>dès 2 bons d’affilée&nbsp;: ×1,5</li>
    <li>dès 3&nbsp;: ×2</li>
    <li>dès 5&nbsp;: ×2,5</li>
</ul>
<p>
    Un événement du site peut ajouter un multiplicateur temporaire, cumulable avec la série sur
    le 1x2. Perdre un 1x2 remet la série à zéro sans toucher au solde de points.
</p>

<h2>Saison, total profil et podium</h2>
<p>
    Deux compteurs coexistent&nbsp;:
</p>
<ul>
    <li><strong>Points saison</strong> — classement de la saison en cours (environ
        {season_days}&nbsp;jours). Ils repartent à zéro à chaque nouvelle saison.</li>
    <li><strong>Total profil</strong> — historique cumulé depuis la création du compte. Il ne
        repart pas à zéro.</li>
</ul>
<p>
    En fin de saison, un podium peut attribuer des bonus&nbsp;:
    +{podium_1} / +{podium_2} / +{podium_3}&nbsp;pts pour les 1<sup>re</sup>, 2<sup>e</sup> et
    3<sup>e</sup> places, avec badges associés. Les points de saison se verrouillent ensuite pour
    la boutique cosmétique&nbsp;: fonds de profil, pseudos animés, etc. Les objets rares restent
    accessibles en jouant mieux, pas en payant.
</p>

<h2>Ticket, validation et indépendance des paris</h2>
<p>
    Vous pouvez préparer plusieurs choix dans le ticket (bandeau bas sur mobile) avant de valider.
    Une fois validés, les pronostics sont enregistrés jusqu’au résultat. Joués en
    simple, ils sont jugés séparément&nbsp;: rater le score exact n’annule pas un vainqueur correct.
    Si un match d’un combiné est annulé ou reporté, il compte pour une cote de 1 et le reste continue.
</p>
<p>
    Inutile d’être connecté pour commencer à composer&nbsp;; la connexion sert à enregistrer.
    Après validation, un prono ne se modifie plus — comme dans un vrai défi entre potes.
</p>

<h2>Résultats, reports et annulations</h2>
<p>
    Les scores arrivent via une synchronisation avec des données sportives externes. Si le score
    n’est pas fiable à temps (quota, match introuvable, doublon d’adversaires, etc.), {app}
    préfère <strong>reporter ou annuler</strong> plutôt que d’afficher un résultat inventé. Les
    pronostics concernés sont alors tranchés de façon neutre pour tous les joueurs concernés.
</p>
<p>
    Au football, c’est le score à la fin du match qui compte, prolongation comprise. Les tirs au but ne
    comptent pas&nbsp;: un match qui va jusque-là est un nul (N).
</p>
<p>
    Dans Mon espace, l’historique montre les tickets déjà tranchés. Un bandeau peut signaler de
    nouveaux résultats. Si un match vous semble mal classé, vérifiez d’abord s’il est marqué
    reporté / annulé, puis consultez la <a href="{faq_url}">FAQ</a> ou contactez
    {contact_mailto}.
</p>

<h2>Équité et fair-play</h2>
<p>
    Les barèmes sont les mêmes pour tout le monde. Les communautés peuvent avoir leur propre
    classement saison, mais les règles de points du site restent communes. Tricher (multi-comptes
    abusifs, harcèlement, spam) est interdit par les
    <a href="{cgu_url}">CGU</a> et peut entraîner des sanctions.
</p>
<p>
    Pour une vue courte des barèmes, ouvre aussi l’aide points (icône de points) une fois
    connecté, ou relis <a href="{howto_url}">Comment ça marche</a>. Pour le projet en bref&nbsp;:
    <a href="{about_url}">À propos de {app}</a>.
</p>
HTML;
