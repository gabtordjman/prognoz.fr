<?php
if (!defined('APP_BOOT')) {
    http_response_code(403);
    exit('Accès direct interdit.');
}

return <<<'HTML'
<p>
    On {app}, <strong>points</strong> are the in-game currency — and only that. They reward good
    picks, feed rankings and unlock cosmetics. They cannot be bought, sold or cashed out. This
    guide covers markets, streaks, seasons and what happens when a result is unavailable.
</p>

<h2>Odds and points</h2>
<p>
    Every pick has <strong>odds</strong>, based on each team’s chances: the less likely the result, the
    higher the odds. They are locked when you confirm.
</p>
<ul>
    <li><strong>Single</strong>: each pick stands alone and pays its odds, rounded. Odds of 3.45 pay
        3&nbsp;points.</li>
    <li><strong>Accumulator</strong> (2 to 8 matches): every pick must be right. All odds are multiplied
        together, then by the number of matches. Three picks at 2.00 give 2 × 2 × 2 × 3 = 24&nbsp;points.</li>
    <li><strong>System</strong> (3 to 8 matches): you choose how many picks must be right, for example 2 out
        of 3. The gain is the average of all possible combinations, losing ones counting as zero,
        multiplied by the number of matches.</li>
    <li><strong>My team</strong>: +{pts_fav_win}&nbsp;points, singles only. Up to one club plus {fav_max}
        national selections in My space.</li>
</ul>
<p>
    An accumulator or a system pays 100&nbsp;points at most and takes one pick per match. The same pick can
    only be played once, in a slip or as a single. <strong>A miss never removes points.</strong>
</p>

<h2>Available bets</h2>
<p>
    Football: result, double chance, winning margin, win to nil, over or under goals, both teams score,
    number of goals, odd or even total, exact score, and half-time in the major leagues. Basketball:
    winner, winning margin, over or under points, odd or even total.
</p>

<h2>1x2 streak</h2>
<p>
    The streak counts consecutive correct winners. It multiplies only 1x2 gains (singles only), with tiers:
</p>
<ul>
    <li>from 2 in a row: ×1.5</li>
    <li>from 3: ×2</li>
    <li>from 5: ×2.5</li>
</ul>
<p>
    A site event may add a temporary multiplier, stackable with the streak on 1x2. Losing a 1x2
    resets the streak without touching your point balance.
</p>

<h2>Season, profile total and podium</h2>
<p>
    Two counters coexist:
</p>
<ul>
    <li><strong>Season points</strong> — current season ranking (about {season_days} days). They
        reset every new season.</li>
    <li><strong>Profile total</strong> — cumulative history since account creation. It does not reset.</li>
</ul>
<p>
    At season end, a podium may award bonuses: +{podium_1} / +{podium_2} / +{podium_3} pts for
    1st, 2nd and 3rd, with related badges. Season points then lock for the cosmetic shop: profile
    backgrounds, animated names, and so on. Rare items stay reachable by playing better, not by paying.
</p>

<h2>Slip, confirmation and independent markets</h2>
<p>
    You can prepare several choices in the slip (bottom bar on mobile) before confirming. Once
    confirmed, picks stay locked until the result. Each market is settled separately: missing the
    exact score does not cancel a correct winner on the same match, and vice versa.
</p>
<p>
    You do not need to be logged in to start building a slip; login is for saving. After
    confirmation a pick cannot be edited — like a real challenge among friends.
</p>

<h2>Results, postponements and voids</h2>
<p>
    Scores arrive via sync with external sports data. If a score is not reliable in time (quota,
    missing fixture, duplicate opponents, etc.), {app} prefers to <strong>postpone or void</strong>
    rather than invent a result. Affected picks are then settled neutrally for everyone involved.
</p>
<p>
    In football, the score at the end of the match counts, extra time included. Penalty shoot-outs do not
    count: a match that goes that far is a draw (D).
</p>
<p>
    In My space, history shows settled slips. A banner may flag new results. If a match looks wrong,
    first check whether it is marked postponed / void, then read the
    <a href="{faq_url}">FAQ</a> or email {contact_mailto}.
</p>

<h2>Fairness</h2>
<p>
    Awards are the same for everyone. Communities can have their own season ranking, but site point
    rules stay shared. Cheating (abusive multi-accounts, harassment, spam) is forbidden by the
    <a href="{cgu_url}">Terms</a> and may lead to sanctions.
</p>
<p>
    For a short award summary, also open the points help (points icon) once logged in, or reread
    <a href="{howto_url}">How it works</a>. For product philosophy, see
    <a href="{about_url}">About {app}</a>.
</p>
HTML;
