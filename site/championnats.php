<?php
// Les championnats : des manches, avec leurs dates et leurs spéciales, et des points à chaque spéciale. Un membre en propose un,
// l'équipe du site l'accepte, puis les temps envoyés par le launcher comptent tout seuls.
declare(strict_types=1);

const CH_POINTS = '25, 18, 15, 12, 10, 8, 6, 4, 2, 1';
const CH_ETATS = ['brouillon' => 'Brouillon', 'attente' => 'En attente d\'accord', 'refuse' => 'Refusé', 'ouvert' => 'Accepté'];

function ch_un(int $id): array { $c = un('SELECT c.*, p.pseudo FROM championnats c LEFT JOIN comptes p ON p.id = c.compte WHERE c.id = ?', [$id]); if (!$c) throw new Refus("Ce championnat n'est plus sur le site."); return $c; }
function ch_manches(int $id): array { return tous('SELECT * FROM manches WHERE championnat = ? ORDER BY debut, id', [$id]); }
function ch_etapes(int $manche): array { return tous('SELECT e.*, o.nom, o.rallye, o.variante, o.km, o.piste, o.numero, o.trace FROM etapes e JOIN routes o ON o.id = e.route WHERE e.manche = ? ORDER BY e.id', [$manche]); }
function ch_unique(array $c): bool { return $c['mode'] === 'unique'; }
function ch_points(string $s): array { return array_map('intval', array_filter(preg_split('/[^0-9]+/', $s) ?: [], 'strlen')); }
function ch_lire_points($v, bool $vide): string
{
    $l = ch_points(is_string($v) ? substr($v, 0, 400) : ''); if (!$l && $vide) return '';
    if (!$l || count($l) > 50 || max($l) > 1000 || max($l) < 1) throw new Refus('Points illisibles : donnez-les du premier au dernier, par exemple ' . CH_POINTS . ' (50 places et 1000 points au plus).');
    return implode(', ', $l);
}
/** Les voitures permises ; vide : toutes */
function ch_permises(array $c): array { return json_decode($c['voitures'], true) ?: []; }
function ch_catalogue(): array { static $l = null; if ($l === null) { $l = []; foreach (json_decode((string) @file_get_contents(__DIR__ . '/voitures.json'), true) ?: [] as $v) $l[$v['id']] = $v['make'] . ' ' . $v['name']; asort($l); } return $l; }
function ch_du_jeu(): array { static $l = null; if ($l === null) { $l = []; foreach (json_decode((string) @file_get_contents(__DIR__ . '/speciales-jeu.json'), true) ?: [] as $s) $l[$s['row']] = $s; } return $l; }
function ch_debut(array $m): int { return $m ? min(array_map('intval', array_column($m, 'debut'))) : 0; }
function ch_fin(array $m): int { return $m ? max(array_map('intval', array_column($m, 'fin'))) : 0; }
/** À qui on le montre : à tous une fois accepté, avant à son organisateur et à l'équipe */
function ch_visible(array $c, ?array $moi): bool { return $c['etat'] === 'ouvert' || $moi && (equipe($moi) || (int) $c['compte'] === (int) $moi['id']); }
function ch_organise(array $c, ?array $moi): bool { return $moi && (equipe($moi) || (int) $c['compte'] === (int) $moi['id']); }
/** Les règles, et chaque manche commencée, ne bougent plus : seule l'équipe peut encore les corriger */
function ch_libre(array $c, array $moi, int $commence): bool
{
    if (equipe($moi)) return true; if ((int) $c['compte'] !== (int) $moi['id'] || $c['etat'] === 'attente') return false;
    return $c['etat'] !== 'ouvert' || !$commence || $commence > time();
}
function ch_effacer_manche(int $id): void { foreach (tous('SELECT id FROM etapes WHERE manche = ?', [$id]) as $e) q('DELETE FROM tentatives WHERE etape = ?', [$e['id']]); q('DELETE FROM etapes WHERE manche = ?', [$id]); q('DELETE FROM manches WHERE id = ?', [$id]); }
function ch_effacer(int $id): void { foreach (ch_manches($id) as $m) ch_effacer_manche((int) $m['id']); foreach (['inscrits', 'ecartes'] as $t) q("DELETE FROM $t WHERE championnat = ?", [$id]); q('DELETE FROM championnats WHERE id = ?', [$id]); }

/** Le temps de chaque inscrit sur une spéciale, du plus rapide au plus lent, avec sa place et ses points */
function ch_classement(array $c, array $m, array $e): array
{
    $u = ch_unique($c); $v = ch_permises($c); $p = [$c['id'], $c['id'], $e['route']]; $de = (int) $m['debut'] * 1000; $a = (int) $m['fin'];   // des nombres dans la requête : SQLite compare mal un calcul à un texte
    // meilleur temps : couru et reçu pendant la manche. Essai unique : seulement le temps de l'essai, parti pendant la manche
    $sql = 'SELECT c.id, c.compte, c.ms, c.voiture, c.voiturenom, c.remises, c.penalite, c.recu, p.pseudo FROM chronos c JOIN comptes p ON p.id = c.compte AND p.banni = 0 JOIN inscrits i ON i.compte = c.compte AND i.championnat = ? AND i.exclu = 0'
        . ($u ? ' JOIN tentatives t ON t.chrono = c.id AND t.etape = ' . (int) $e['id'] : '') . ' WHERE c.id NOT IN (SELECT chrono FROM ecartes WHERE championnat = ?) AND c.route = ?'
        . ($u ? " AND t.parti * 1000 >= $de AND t.parti <= $a" : " AND c.recu * 1000 - c.ms + COALESCE(c.penalite, 0) >= $de AND c.recu <= $a");
    if ($v) { $sql .= ' AND c.voiture IN (' . implode(',', array_fill(0, count($v), '?')) . ')'; array_push($p, ...$v); }
    $l = []; foreach (tous($sql . ' ORDER BY c.ms, c.id', $p) as $x) $l[$x['compte']] ??= $x;
    $l = array_values($l); $pts = ch_points($e['points'] !== '' ? $e['points'] : $c['points']);
    foreach ($l as $i => &$x) { $x['place'] = $i && (int) $l[$i - 1]['ms'] === (int) $x['ms'] ? $l[$i - 1]['place'] : $i + 1; $x['points'] = $pts[$x['place'] - 1] ?? 0; }
    unset($x); return $l;
}
/** Tout le championnat : les manches, leurs spéciales et leurs temps, puis le classement général */
function ch_resultats(array $c): array
{
    $ms = ch_manches((int) $c['id']); $g = [];
    foreach (tous('SELECT i.compte, p.pseudo FROM inscrits i JOIN comptes p ON p.id = i.compte AND p.banni = 0 WHERE i.championnat = ? AND i.exclu = 0', [$c['id']]) as $i) $g[$i['compte']] = ['compte' => (int) $i['compte'], 'pseudo' => $i['pseudo'], 'points' => 0, 'temps' => 0, 'manches' => [], 'places' => []];
    foreach ($ms as &$m) {
        $m['etapes'] = ch_etapes((int) $m['id']);
        foreach ($m['etapes'] as &$e) {
            $e['temps'] = (int) $m['debut'] <= time() ? ch_classement($c, $m, $e) : [];
            foreach ($e['temps'] as $t) { $x = &$g[$t['compte']]; $x['points'] += $t['points']; $x['temps']++; $x['manches'][$m['id']] = ($x['manches'][$m['id']] ?? 0) + $t['points']; $x['places'][$t['place']] = ($x['places'][$t['place']] ?? 0) + 1; unset($x); }
        }
        unset($e);
    }
    unset($m);
    // à égalité de points : le plus de victoires, puis de deuxièmes places, et ainsi de suite
    $cmp = function (array $a, array $b): int { if ($a['points'] !== $b['points']) return $b['points'] <=> $a['points']; $n = max(array_merge([0], array_keys($a['places']), array_keys($b['places']))); for ($i = 1; $i <= $n; $i++) if ($d = ($b['places'][$i] ?? 0) <=> ($a['places'][$i] ?? 0)) return $d; return 0; };
    $g = array_values($g); usort($g, fn($a, $b) => $cmp($a, $b) ?: strcasecmp($a['pseudo'], $b['pseudo']));
    foreach ($g as $i => &$x) $x['place'] = $i && $cmp($g[$i - 1], $x) === 0 ? $g[$i - 1]['place'] : $i + 1; unset($x);
    return ['manches' => $ms, 'general' => $g];
}

// ---------- l'essai unique : réservé au clic, consommé quand la voiture s'élance, fini quand son temps arrive ----------
function ch_essai(array $p, int $etape, string $voiture, int $route): array
{
    $e = un('SELECT e.*, m.championnat, m.debut, m.fin FROM etapes e JOIN manches m ON m.id = e.manche WHERE e.id = ?', [$etape]); if (!$e) throw new Refus("Cette spéciale n'est plus au championnat.");
    $c = ch_un((int) $e['championnat']); if ($c['etat'] !== 'ouvert' || !ch_unique($c)) throw new Refus("Ce championnat n'a pas d'essai unique.");
    $i = un('SELECT exclu FROM inscrits WHERE championnat = ? AND compte = ?', [$c['id'], $p['id']]); if (!$i) throw new Refus("Inscrivez-vous d'abord à ce championnat."); if ($i['exclu']) throw new Refus('Vous avez été exclu de ce championnat.');
    if (time() < $e['debut']) throw new Refus("Cette manche n'a pas encore commencé."); if (time() > $e['fin']) throw new Refus('Cette manche est terminée.');
    if ((int) $e['route'] !== $route) throw new Refus("Votre version de cette spéciale n'est pas celle du championnat : téléchargez la version en ligne.");
    $v = ch_permises($c); if (!preg_match('/^[A-Za-z0-9_]{2,60}$/D', $voiture) || $v && !in_array($voiture, $v, true)) throw new Refus("Cette voiture n'est pas permise dans ce championnat.");
    $j = bin2hex(random_bytes(32)); $t = un('SELECT * FROM tentatives WHERE etape = ? AND compte = ?', [$etape, $p['id']]);
    if ($t && $t['parti']) throw new Refus('Vous avez déjà fait votre essai sur cette spéciale. Un problème ? L\'organisateur peut vous le redonner.');
    if ($t) { if (q('UPDATE tentatives SET jeton = ?, voiture = ?, reserve = ? WHERE id = ? AND parti = 0', [hash('sha256', $j), $voiture, time(), $t['id']])->rowCount() !== 1) throw new Refus('Vous avez déjà fait votre essai sur cette spéciale.'); }
    else q('INSERT INTO tentatives (etape, compte, jeton, voiture, reserve, parti, chrono) VALUES (?,?,?,?,?,0,0)', [$etape, $p['id'], hash('sha256', $j), $voiture, time()]);
    return ['jeton' => $j, 'nom' => $c['nom']];
}
function ch_tentative(array $p, $j): ?array { return is_string($j) && preg_match('/^[0-9a-f]{64}$/D', $j) ? un('SELECT t.*, e.route FROM tentatives t JOIN etapes e ON e.id = t.etape WHERE t.jeton = ? AND t.compte = ?', [hash('sha256', $j), $p['id']]) : null; }
function ch_parti(array $p, $j): void { $t = ch_tentative($p, $j); if ($t && !$t['parti']) q('UPDATE tentatives SET parti = ? WHERE id = ? AND parti = 0', [time(), $t['id']]); }
/** Le temps de l'essai vient d'arriver. Rend la raison s'il ne peut pas compter */
function ch_arrive(array $p, $j, array $chrono): string
{
    $t = ch_tentative($p, $j); if (!$t) return "Cet essai n'existe plus."; if ((int) $t['chrono'] === (int) $chrono['id']) return ''; if ($t['chrono']) return 'Votre essai a déjà un temps.';
    if ((int) $t['route'] !== (int) $chrono['route'] || $t['voiture'] !== $chrono['voiture']) return "Ce temps n'est pas celui de votre essai.";
    if (($chrono['recu'] - $t['reserve']) * 1000 < $chrono['ms'] - (int) $chrono['penalite'] - 10000) return 'Ce temps est plus long que votre essai.';
    q('UPDATE tentatives SET chrono = ?, parti = CASE WHEN parti = 0 THEN ? ELSE parti END WHERE id = ? AND chrono = 0', [$chrono['id'], $chrono['recu'] - (int) ceil(($chrono['ms'] - (int) $chrono['penalite']) / 1000), $t['id']]); return '';
}
function ch_inscrire(int $id, array $p): string
{
    $c = ch_un($id); if ($c['etat'] !== 'ouvert') throw new Refus("Ce championnat n'est pas ouvert."); if (ch_fin(ch_manches($id)) < time()) throw new Refus('Ce championnat est terminé.');
    $i = un('SELECT exclu FROM inscrits WHERE championnat = ? AND compte = ?', [$id, $p['id']]); if ($i && $i['exclu']) throw new Refus('Vous avez été exclu de ce championnat.');
    if (!$i) q('INSERT INTO inscrits (championnat, compte, exclu, quand) VALUES (?,?,0,?)', [$id, $p['id'], time()]); return $c['nom'];
}
/** Ce que le launcher montre : les championnats acceptés, pas finis depuis plus d'une semaine */
function ch_pour_launcher(array $p): array
{
    $l = [];
    foreach (tous("SELECT c.*, p.pseudo FROM championnats c LEFT JOIN comptes p ON p.id = c.compte WHERE c.etat = 'ouvert' ORDER BY c.id DESC LIMIT 60") as $c) {
        if (ch_fin(ch_manches((int) $c['id'])) < time() - 7 * 86400) continue; $r = ch_resultats($c); $i = un('SELECT exclu FROM inscrits WHERE championnat = ? AND compte = ?', [$c['id'], $p['id']]); $moi = null; foreach ($r['general'] as $g) if ($g['compte'] === (int) $p['id']) $moi = $g; $ms = [];
        foreach ($r['manches'] as $m) { $es = [];
            foreach ($m['etapes'] as $e) { $t = null; foreach ($e['temps'] as $x) if ((int) $x['compte'] === (int) $p['id']) $t = $x; $te = ch_unique($c) ? un('SELECT parti, chrono FROM tentatives WHERE etape = ? AND compte = ?', [$e['id'], $p['id']]) : null; $ra = rallye_de($e['piste']);
                $es[] = ['id' => (int) $e['id'], 'route' => (int) $e['route'], 'piste' => $e['piste'], 'nom' => $e['nom'], 'variante' => $e['variante'], 'rallye' => $e['rallye'], 'km' => (float) $e['km'], 'enligne' => $ra ? (int) $ra['id'] : 0, 'ms' => $t ? (int) $t['ms'] : 0, 'place' => $t ? $t['place'] : 0, 'points' => $t ? $t['points'] : 0, 'pilotes' => count($e['temps']), 'essai' => $te && $te['parti'] ? ($te['chrono'] ? 'fait' : 'parti') : '']; }
            $ms[] = ['nom' => $m['nom'], 'ouverte' => time() >= $m['debut'] && time() <= $m['fin'], 'finie' => time() > $m['fin'], 'debut' => (int) $m['debut'], 'fin' => (int) $m['fin'], 'etapes' => $es]; }
        $l[] = ['id' => (int) $c['id'], 'nom' => $c['nom'], 'organisateur' => (string) $c['pseudo'], 'unique' => ch_unique($c), 'voitures' => ch_permises($c), 'inscrit' => (bool) $i, 'exclu' => $i && $i['exclu'], 'place' => $moi && $moi['temps'] ? $moi['place'] : 0, 'points' => $moi ? $moi['points'] : 0, 'pilotes' => count($r['general']), 'manches' => $ms];
    }
    return $l;
}

// ---------- ce que les boutons du site font ----------
function ch_date($v): int
{
    $d = is_string($v) ? DateTime::createFromFormat('!Y-m-d\TH:i', substr($v, 0, 16)) : false; if (!$d) throw new Refus('Donnez une date et une heure de début et de fin.');
    $t = $d->getTimestamp(); if ($t < 1700000000 || $t > 2100000000) throw new Refus('Cette date est impossible.'); return $t;
}
function ch_pret(int $id): void
{
    $m = ch_manches($id); if (!$m) throw new Refus('Ajoutez au moins une manche.'); foreach ($m as $x) if (!ch_etapes((int) $x['id'])) throw new Refus('Ajoutez au moins une spéciale à la manche « ' . $x['nom'] . ' ».');
    if (ch_fin($m) < time()) throw new Refus('Toutes les manches sont déjà finies : changez leurs dates.');
}
/** Rend [ce qu'il faut dire, où aller], ou null si ce bouton n'est pas à nous */
function ch_action(string $faire, int $id, array $moi): ?array
{
    if (strncmp($faire, 'ch-', 3) !== 0) return null; $mon = (int) $moi['id']; $gerer = fn(int $c, string $ou = '') => lien('chgerer', ['id' => $c]) . ($ou !== '' ? "#$ou" : '');
    if ($faire === 'ch-regles') {
        $c = $id ? ch_un($id) : null; if ($c && !ch_libre($c, $moi, ch_debut(ch_manches($id)))) throw new Refus('Les règles ne changent plus : le championnat a commencé ou attend une réponse.');
        if (!$c && !equipe($moi) && (int) un("SELECT COUNT(*) AS n FROM championnats WHERE compte = ? AND etat <> 'ouvert'", [$mon])['n'] >= 3) throw new Refus('Vous avez déjà trois championnats en préparation : terminez-en un, ou supprimez-le.');
        $nom = texte($_POST['nom'] ?? '', 80); if (mb_strlen($nom) < 3) throw new Refus('Donnez un nom au championnat, 3 lettres au moins.');
        $mot = mb_substr(trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($_POST['mot'] ?? null) ? $_POST['mot'] : ''))), 0, 1000); $mode = ($_POST['mode'] ?? '') === 'unique' ? 'unique' : 'meilleur';
        $v = array_values(array_filter(array_slice(is_array($_POST['voitures'] ?? null) ? $_POST['voitures'] : [], 0, 200), fn($x) => is_string($x) && isset(ch_catalogue()[$x]))); $r = [$nom, $mot, $mode, ch_lire_points($_POST['points'] ?? '', false), json_encode($v)];
        if ($c) { q('UPDATE championnats SET nom = ?, mot = ?, mode = ?, points = ?, voitures = ? WHERE id = ?', array_merge($r, [$id])); return ['Règles enregistrées.', $gerer($id)]; }
        limite('championnat' . $mon, 20, 86400, 'Trop de championnats aujourd\'hui.'); q("INSERT INTO championnats (nom, mot, mode, points, voitures, compte, etat, reponse, cree) VALUES (?,?,?,?,?,?,'brouillon','',?)", array_merge($r, [$mon, time()])); return ['Ajoutez maintenant les manches et leurs spéciales.', $gerer((int) db()->lastInsertId(), 'manches')];
    }
    if ($faire === 'ch-manche' || $faire === 'ch-manche-non' || $faire === 'ch-etape') {
        $m = un('SELECT * FROM manches WHERE id = ?', [(int) ($_POST['manche'] ?? 0)]); if (!$m && $faire !== 'ch-manche') throw new Refus("Cette manche n'est plus là."); if ($m) $id = (int) $m['championnat'];
        $c = ch_un($id); if (!ch_libre($c, $moi, $m ? (int) $m['debut'] : 0)) throw new Refus('Cette manche ne change plus : elle a commencé, ou le championnat attend une réponse.');
        if ($faire === 'ch-manche-non') { ch_effacer_manche((int) $m['id']); return ['Manche retirée.', $gerer($id, 'manches')]; }
        if ($faire === 'ch-manche') {
            $nom = texte($_POST['nom'] ?? '', 80, 'Manche'); $de = ch_date($_POST['debut'] ?? ''); $a = ch_date($_POST['fin'] ?? '') + 59; if ($a - $de < 600) throw new Refus('La fin doit venir après le début.');
            if (!equipe($moi) && $c['etat'] === 'ouvert' && $de < time()) throw new Refus('Le championnat est accepté : une manche doit commencer plus tard que maintenant.');
            if ($m) { q('UPDATE manches SET nom = ?, debut = ?, fin = ? WHERE id = ?', [$nom, $de, $a, $m['id']]); return ['Manche enregistrée.', $gerer($id, 'm' . $m['id'])]; }
            if (count(ch_manches($id)) >= 30) throw new Refus('30 manches au plus.'); q('INSERT INTO manches (championnat, nom, debut, fin) VALUES (?,?,?,?)', [$id, $nom, $de, $a]); return ['Manche ajoutée : choisissez ses spéciales.', $gerer($id, 'm' . db()->lastInsertId())];
        }
        $qui = is_string($_POST['route'] ?? null) ? $_POST['route'] : ''; if (count(ch_etapes((int) $m['id'])) >= 30) throw new Refus('30 spéciales au plus par manche.');
        if (strncmp($qui, 'jeu:', 4) === 0) { $s = ch_du_jeu()[substr($qui, 4)] ?? null; if (!$s) throw new Refus('Spéciale inconnue.'); $o = route(['row' => $s['row'], 'km' => $s['km'], 'nom' => $s['nom'], 'rallye' => $s['rallye'] . ', ' . $s['speciale'], 'variante' => 'Complète', 'trace' => [], 'profil' => ['y' => array_fill(0, 100, 0), 'c' => [], 's' => []]], $mon); }
        else { $o = (int) $qui; if (!un('SELECT route FROM contenus WHERE route = ?', [$o])) throw new Refus('Choisissez une spéciale en ligne sur le site, ou une spéciale du jeu.'); }
        if (un('SELECT id FROM etapes WHERE manche = ? AND route = ?', [$m['id'], $o])) throw new Refus('Cette spéciale est déjà dans la manche.');
        q('INSERT INTO etapes (manche, route, points) VALUES (?,?,?)', [$m['id'], $o, ch_lire_points($_POST['points'] ?? '', true)]); return ['Spéciale ajoutée.', $gerer($id, 'm' . $m['id'])];
    }
    if ($faire === 'ch-etape-non' || $faire === 'ch-etape-points' || $faire === 'ch-etape-neuve' || $faire === 'ch-redonner') {
        $e = un('SELECT e.*, m.championnat, m.debut, o.piste FROM etapes e JOIN manches m ON m.id = e.manche JOIN routes o ON o.id = e.route WHERE e.id = ?', [$id]); if (!$e) throw new Refus("Cette spéciale n'est plus dans la manche."); $c = ch_un((int) $e['championnat']); $vers = $gerer((int) $c['id'], 'm' . $e['manche']);
        if ($faire === 'ch-redonner') { if (!ch_organise($c, $moi)) throw new Refus('Seul l\'organisateur peut le faire.'); q('DELETE FROM tentatives WHERE etape = ? AND compte = ?', [$id, (int) ($_POST['pilote'] ?? 0)]); return ['Il peut refaire son essai.', $vers]; }
        if (!ch_libre($c, $moi, (int) $e['debut'])) throw new Refus('Cette manche ne change plus : elle a commencé, ou le championnat attend une réponse.');
        if ($faire === 'ch-etape-points') { q('UPDATE etapes SET points = ? WHERE id = ?', [ch_lire_points($_POST['points'] ?? '', true), $id]); return ['Points enregistrés.', $vers]; }
        if ($faire === 'ch-etape-neuve') { $n = un('SELECT c.route FROM contenus c JOIN routes o ON o.id = c.route WHERE o.piste = ? ORDER BY o.numero DESC LIMIT 1', [$e['piste']]); if ($n) { q('UPDATE etapes SET route = ? WHERE id = ?', [$n['route'], $id]); q('DELETE FROM tentatives WHERE etape = ?', [$id]); } return ['Le championnat prend la version actuelle de cette spéciale.', $vers]; }
        q('DELETE FROM tentatives WHERE etape = ?', [$id]); q('DELETE FROM etapes WHERE id = ?', [$id]); return ['Spéciale retirée.', $vers];
    }
    if ($faire === 'ch-inscrire') return ['Vous êtes inscrit à « ' . ch_inscrire($id, $moi) . ' ». Bonne chance !', lien('championnat', ['id' => $id])];
    $c = ch_un($id); $page = lien('championnat', ['id' => $id]);
    if ($faire === 'ch-quitter') { q('DELETE FROM inscrits WHERE championnat = ? AND compte = ? AND exclu = 0', [$id, $mon]); return ['Vous n\'êtes plus inscrit.', $page]; }
    if ($faire === 'ch-accepter' || $faire === 'ch-refuser') {
        if (!equipe($moi)) throw new Refus("C'est à l'équipe du site d'en décider."); if ($faire === 'ch-accepter') { if ($c['etat'] === 'ouvert') return ['Il est déjà accepté.', $page]; ch_pret($id); q("UPDATE championnats SET etat = 'ouvert', reponse = '' WHERE id = ?", [$id]); return ['« ' . $c['nom'] . ' » est ouvert à tous.', $page]; }
        if ($c['etat'] !== 'attente') throw new Refus("Ce championnat n'attend pas de réponse."); q("UPDATE championnats SET etat = 'refuse', reponse = ? WHERE id = ?", [texte($_POST['reponse'] ?? '', 300), $id]); return ['Refusé. Son organisateur peut le corriger et redemander.', lien('gestion')];
    }
    if (!ch_organise($c, $moi)) throw new Refus('Seul l\'organisateur peut le faire.');
    switch ($faire) {
        case 'ch-demander': if (!in_array($c['etat'], ['brouillon', 'refuse'], true)) return ['C\'est déjà fait.', $page]; ch_pret($id); q("UPDATE championnats SET etat = 'attente' WHERE id = ?", [$id]); return ['Demande envoyée à l\'équipe du site.', $page];
        case 'ch-reprendre': q("UPDATE championnats SET etat = 'brouillon' WHERE id = ? AND etat = 'attente'", [$id]); return ['Vous pouvez de nouveau le modifier.', $gerer($id)];
        case 'ch-supprimer': if ($c['etat'] === 'ouvert' && !equipe($moi)) throw new Refus('Il est accepté : demandez à l\'équipe du site de le supprimer.'); ch_effacer($id); return ['Championnat supprimé.', lien('championnats')];
        case 'ch-exclure': $oui = !empty($_POST['oui']); q('UPDATE inscrits SET exclu = ? WHERE championnat = ? AND compte = ?', [$oui ? 1 : 0, $id, (int) ($_POST['pilote'] ?? 0)]); return [$oui ? 'Pilote exclu : ses temps ne comptent plus.' : 'Pilote repris : ses temps comptent de nouveau.', $gerer($id, 'pilotes')];
        case 'ch-annuler': $t = (int) ($_POST['chrono'] ?? 0); q('DELETE FROM ecartes WHERE championnat = ? AND chrono = ?', [$id, $t]); if (!empty($_POST['oui']) && un('SELECT id FROM chronos WHERE id = ?', [$t])) q('INSERT INTO ecartes (championnat, chrono) VALUES (?,?)', [$id, $t]); return [!empty($_POST['oui']) ? 'Ce temps ne compte plus dans le championnat.' : 'Ce temps compte de nouveau.', $gerer($id, 'temps')];
    }
    throw new Refus('Demande inconnue.');
}

// ---------- les pages ----------
function ch_quand(array $m): string { return 'du ' . date('d/m/Y \à H\hi', (int) $m['debut']) . ' au ' . date('d/m/Y \à H\hi', (int) $m['fin']); }
function ch_phase(array $m): string { return time() < $m['debut'] ? 'À venir' : (time() > $m['fin'] ? 'Terminée' : 'En cours'); }
function ch_etape_nom(array $e): string { return h($e['nom']) . ($e['variante'] !== 'Complète' ? ' (' . h($e['variante']) . ')' : ''); }
function ch_form(string $faire, array $caches, string $dedans, string $bouton, string $classe = '', string $style = ''): string
{
    $c = ''; foreach (['garde' => $_SESSION['garde'], 'faire' => $faire] + $caches as $k => $v) $c .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    return '<form method="post" action="index.php" class="' . $style . '">' . $c . $dedans . '<button class="' . $classe . '">' . h($bouton) . '</button></form>';
}
function ch_liste_page(?array $moi): void
{
    $l = tous("SELECT c.*, p.pseudo FROM championnats c LEFT JOIN comptes p ON p.id = c.compte ORDER BY c.id DESC LIMIT 300"); $g = ['prep' => [], 'cours' => [], 'venir' => [], 'fini' => []];
    foreach ($l as $c) { if (!ch_visible($c, $moi)) continue; $m = ch_manches((int) $c['id']); $k = $c['etat'] !== 'ouvert' ? 'prep' : (ch_fin($m) < time() ? 'fini' : (ch_debut($m) > time() ? 'venir' : 'cours')); $g[$k][] = [$c, $m]; }
    $h = '<h1>Championnats</h1>' . ($moi ? '<p><a class="bouton" href="' . lien('chgerer') . '">Créer un championnat</a></p>' : ''); if (!array_filter($g)) $h .= '<p class="doux">Aucun championnat pour l\'instant.</p>';
    foreach (['cours' => 'En cours', 'venir' => 'À venir', 'prep' => 'En préparation', 'fini' => 'Terminés'] as $k => $t) if ($g[$k]) { $h .= "<h2>$t</h2><ul class=\"routes simple\">"; foreach ($g[$k] as [$c, $m]) { $n = (int) un('SELECT COUNT(*) AS n FROM inscrits i JOIN comptes p ON p.id = i.compte AND p.banni = 0 WHERE i.championnat = ? AND i.exclu = 0', [$c['id']])['n']; $h .= '<li><a href="' . lien('championnat', ['id' => $c['id']]) . '"><span><b>' . h($c['nom']) . '</b><small>' . ($c['pseudo'] ? 'Par ' . h($c['pseudo']) . '. ' : '') . count($m) . ' manche' . (count($m) > 1 ? 's' : '') . ($m ? ', du ' . jour(ch_debut($m)) . ' au ' . jour(ch_fin($m)) : '') . '</small></span><span class="doux">' . ($k === 'prep' ? h(CH_ETATS[$c['etat']]) : $n . ' pilote' . ($n > 1 ? 's' : '')) . '</span></a></li>'; } $h .= '</ul>'; }
    page('Championnats', $h, $moi);
}
function ch_page(int $id, ?array $moi): void
{
    $c = ch_un($id); if (!ch_visible($c, $moi)) throw new Refus("Ce championnat n'est pas encore ouvert."); $r = ch_resultats($c); $v = ch_permises($c); $cat = ch_catalogue(); $orga = ch_organise($c, $moi); $fini = ch_fin($r['manches']) < time();
    $h = '<p><a href="' . lien('championnats') . '">Tous les championnats</a></p><h1>' . h($c['nom']) . '</h1><p class="doux">' . ($c['pseudo'] ? 'Organisé par ' . h($c['pseudo']) . '. ' : '') . count($r['general']) . ' pilote' . (count($r['general']) > 1 ? 's' : '') . ' inscrit' . (count($r['general']) > 1 ? 's' : '') . '.</p>' . ($c['mot'] !== '' ? '<p class="mot">' . nl2br(h($c['mot'])) . '</p>' : '');
    if ($c['etat'] !== 'ouvert') {
        $h .= '<div class="note"><b>' . h(CH_ETATS[$c['etat']]) . '.</b> ' . ['brouillon' => 'Seuls son organisateur et l\'équipe du site le voient.', 'attente' => 'L\'équipe du site doit l\'accepter avant qu\'il s\'ouvre à tous.', 'refuse' => ($c['reponse'] !== '' ? '« ' . h($c['reponse']) . ' » ' : '') . 'Corrigez-le, puis redemandez.'][$c['etat']] . '</div>';
        if (equipe($moi)) $h .= '<div class="rangee">' . bouton('ch-accepter', $c['etat'] === 'attente' ? 'Accepter' : 'Ouvrir à tous', ['id' => $id], 'bouton') . '</div>' . ($c['etat'] === 'attente' ? '<details><summary>Refuser</summary>' . ch_form('ch-refuser', ['id' => $id], '<label>Pourquoi ? Son organisateur le lira.<input name="reponse" maxlength="300"></label>', 'Refuser', 'danger') . '</details>' : '');
        elseif ($orga) $h .= '<div class="rangee">' . ($c['etat'] === 'attente' ? bouton('ch-reprendre', 'Reprendre pour le modifier', ['id' => $id], '') : bouton('ch-demander', 'Demander l\'accord', ['id' => $id], 'bouton')) . '</div>';
    }
    elseif ($moi && !$fini) { $i = un('SELECT exclu FROM inscrits WHERE championnat = ? AND compte = ?', [$id, $moi['id']]); $h .= '<div class="rangee">' . (!$i ? bouton('ch-inscrire', 'M\'inscrire', ['id' => $id], 'bouton') : ($i['exclu'] ? '<span class="perd">Vous avez été exclu de ce championnat.</span>' : '<span class="gagne">Vous êtes inscrit.</span> ' . bouton('ch-quitter', 'Me désinscrire', ['id' => $id]))) . '</div>'; }
    if ($orga) $h .= '<p><a href="' . lien('chgerer', ['id' => $id]) . '">Gérer ce championnat</a></p>';
    $h .= '<h2>Les règles</h2><ul class="regles"><li>' . (ch_unique($c) ? '<b>Un seul essai par spéciale.</b> Dans le launcher, page « Championnats », bouton « Faire mon essai ». Il est consommé quand vous vous élancez ; recommencer ou quitter, c\'est un abandon. L\'entraînement est libre. Ciel clair, 10 h, route sèche pour tous.' : '<b>Le meilleur temps compte.</b> Roulez autant que vous voulez pendant la manche, avec le launcher : vos temps comptent tout seuls.') . '</li><li>Points à chaque spéciale, du premier au dernier : ' . h($c['points']) . '. Pas de temps, pas de points.</li><li>Les pénalités du jeu s\'ajoutent au temps, un peu après l\'arrivée.</li><li>' . ($v ? 'Voiture' . (count($v) > 1 ? 's permises' : ' imposée') . ' : ' . h(implode(', ', array_map(fn($x) => $cat[$x] ?? $x, $v))) . '.' : 'Voiture libre.') . '</li></ul>';
    if ($r['general']) {
        $ms = array_values(array_filter($r['manches'], fn($m) => $m['debut'] <= time())); $h .= '<h2>Classement général' . ($fini ? '' : ' provisoire') . '</h2><div class="large"><table><tr><th></th><th>Pilote</th>' . (count($ms) > 1 ? implode('', array_map(fn($m) => '<th class="ms">' . h($m['nom']) . '</th>', $ms)) : '') . '<th class="ms">Points</th></tr>';
        foreach ($r['general'] as $g) $h .= '<tr' . ($g['place'] === 1 && $g['points'] ? ' class="un"' : '') . '><td class="n">' . ($g['temps'] ? $g['place'] : '') . '</td><td><b><a href="' . lien('pilote', ['id' => $g['compte']]) . '">' . h($g['pseudo']) . '</a></b></td>' . (count($ms) > 1 ? implode('', array_map(fn($m) => '<td class="ms doux">' . (int) ($g['manches'][$m['id']] ?? 0) . '</td>', $ms)) : '') . '<td class="ms">' . $g['points'] . '</td></tr>'; $h .= '</table></div>';
    }
    foreach ($r['manches'] as $m) {
        $h .= '<article><header><div><h2>' . h($m['nom']) . '</h2><p class="doux">' . ch_quand($m) . '</p></div><span class="' . (ch_phase($m) === 'En cours' ? 'gagne' : 'doux') . '">' . ch_phase($m) . '</span></header>'; if (!$m['etapes']) $h .= '<p class="doux">Pas encore de spéciale.</p>';
        foreach ($m['etapes'] as $e) {
            $h .= '<h3><a href="' . lien('route', ['id' => $e['route']]) . '">' . ch_etape_nom($e) . '</a> <small>' . h($e['rallye']) . ', ' . km($e['km']) . ($e['points'] !== '' ? '. Points : ' . h($e['points']) : '') . '</small></h3>';
            if ($e['temps']) { $h .= '<div class="large"><table>'; foreach ($e['temps'] as $t) $h .= '<tr' . ($t['place'] === 1 ? ' class="un"' : '') . '><td class="n">' . $t['place'] . '</td><td><b><a href="' . lien('pilote', ['id' => $t['compte']]) . '">' . h($t['pseudo']) . '</a></b><small>' . h($t['voiturenom']) . '</small></td><td class="ms"><a href="' . lien('chrono', ['id' => $t['id']]) . '">' . temps((int) $t['ms']) . '</a>' . ($t['place'] > 1 ? '<small>' . ecart($t['ms'] - $e['temps'][0]['ms']) . '</small>' : '') . dont_penalite($t) . '</td><td class="ms">' . $t['points'] . '<small>point' . ($t['points'] > 1 ? 's' : '') . '</small></td></tr>'; $h .= '</table></div>'; }
            elseif ($m['debut'] <= time()) $h .= '<p class="doux">Pas ' . (time() > $m['fin'] ? 'de' : 'encore de') . ' temps.</p>';
        }
        $h .= '</article>';
    }
    page($c['nom'], $h, $moi);
}
function ch_gerer_page(int $id, array $moi): void
{
    $c = $id ? ch_un($id) : ['nom' => '', 'mot' => '', 'mode' => 'meilleur', 'points' => CH_POINTS, 'voitures' => '[]', 'etat' => 'brouillon']; if ($id && !ch_organise($c, $moi)) throw new Refus('Seul l\'organisateur peut le faire.');
    $r = $id ? ch_resultats($c) : ['manches' => [], 'general' => []]; $v = ch_permises($c); $h = $id ? '<p><a href="' . lien('championnat', ['id' => $id]) . '">Voir le championnat</a></p>' : ''; $h .= '<h1>' . ($id ? h($c['nom']) : 'Nouveau championnat') . '</h1>';
    if ($id) $h .= '<p class="doux">' . h(CH_ETATS[$c['etat']]) . '.' . ($c['etat'] === 'refuse' && $c['reponse'] !== '' ? ' « ' . h($c['reponse']) . ' »' : '') . '</p>'; else if (!equipe($moi)) $h .= '<p class="doux">Vous le préparez, puis un administrateur ou un modérateur l\'accepte.</p>';
    if ($id && $c['etat'] === 'attente' && !equipe($moi)) $h .= '<div class="note">Il attend la réponse de l\'équipe du site.</div><div class="rangee">' . bouton('ch-reprendre', 'Reprendre pour le modifier', ['id' => $id], '') . '</div>';
    if (!$id || ch_libre($c, $moi, ch_debut($r['manches']))) {
        $f = '<label>Nom<input name="nom" required minlength="3" maxlength="80" value="' . h($c['nom']) . '"></label><label>Présentation (facultatif)<textarea name="mot" rows="3" maxlength="1000">' . h($c['mot']) . '</textarea></label><fieldset><legend>Quel temps compte ?</legend>';
        foreach (['meilleur' => ['Le meilleur temps', 'Autant d\'essais que l\'on veut pendant la manche.'], 'unique' => ['Un seul essai', 'Lancé exprès depuis le launcher 0.18 ou plus récent. L\'entraînement reste libre.']] as $k => [$t, $d]) $f .= '<label><input type="radio" name="mode" value="' . $k . '"' . ($c['mode'] === $k ? ' checked' : '') . '> <b>' . $t . '</b><small>' . $d . '</small></label>';
        $f .= '</fieldset><label>Points à chaque spéciale, du premier au dernier<input name="points" required value="' . h($c['points']) . '"></label><details' . ($v ? ' open' : '') . '><summary>Voitures permises (' . ($v ? count($v) : 'toutes') . ')</summary><p class="doux">Rien de coché : voiture libre. Une seule : voiture imposée.</p><div class="voitures">'; foreach (ch_catalogue() as $k => $n) $f .= '<label><input type="checkbox" name="voitures[]" value="' . h($k) . '"' . (in_array($k, $v, true) ? ' checked' : '') . '> ' . h($n) . '</label>';
        $h .= '<h2>Les règles</h2>' . ch_form('ch-regles', ['id' => $id], $f . '</div></details>', $id ? 'Enregistrer les règles' : 'Continuer', $id ? '' : 'bouton', 'roles');
    } elseif ($c['etat'] === 'ouvert') $h .= '<p class="doux">Le championnat a commencé : ses règles ne changent plus. L\'équipe du site peut encore corriger une erreur.</p>';
    if (!$id) page('Nouveau championnat', $h, $moi);

    $h .= '<h2 id="manches">Les manches</h2>'; $choix = null;
    $dates = fn(array $m) => '<label>Nom<input name="nom" required maxlength="80" value="' . h($m['nom']) . '"></label><label>Début<input type="datetime-local" name="debut" required value="' . date('Y-m-d\TH:i', (int) $m['debut']) . '"></label><label>Fin<input type="datetime-local" name="fin" required value="' . date('Y-m-d\TH:i', (int) $m['fin']) . '"></label>';
    foreach ($r['manches'] as $m) {
        $libre = ch_libre($c, $moi, (int) $m['debut']); $ici = ['manche' => $m['id'], 'id' => $id]; $h .= '<article id="m' . (int) $m['id'] . '"><header><div><h2>' . h($m['nom']) . '</h2><p class="doux">' . ch_quand($m) . '. ' . ch_phase($m) . '</p></div>' . ($libre ? bouton('ch-manche-non', 'Retirer la manche', $ici) : '') . '</header>' . ($libre ? '<details><summary>Changer son nom ou ses dates</summary>' . ch_form('ch-manche', $ici, $dates($m), 'Enregistrer') . '</details>' : '');
        foreach ($m['etapes'] as $e) {
            $vieille = strncmp($e['piste'], 'AcrMg', 5) === 0 && !un('SELECT route FROM contenus WHERE route = ?', [$e['route']]); $h .= '<div class="etape"><div><b>' . ch_etape_nom($e) . '</b><small>' . h($e['rallye']) . ', ' . km($e['km']) . '</small></div>' . ($libre ? ch_form('ch-etape-points', ['id' => $e['id']], '<label>Points<input name="points" placeholder="' . h($c['points']) . '" value="' . h($e['points']) . '"></label>', 'OK', '', 'rang') . bouton('ch-etape-non', 'Retirer', ['id' => $e['id']]) : '<span class="doux">' . h($e['points'] !== '' ? $e['points'] : $c['points']) . '</span>') . '</div>';
            if ($vieille) $h .= '<p class="note">' . (rallye_de($e['piste']) ? 'Son auteur a mis cette spéciale à jour depuis. ' . ($libre ? bouton('ch-etape-neuve', 'Prendre la nouvelle version', ['id' => $e['id']]) . ' Les temps déjà faits sur l\'ancienne ne compteront plus.' : 'L\'équipe du site peut prendre la nouvelle version.') : 'Cette spéciale n\'est plus en ligne : seuls ceux qui l\'ont déjà peuvent la rouler.') . '</p>';
            foreach (ch_unique($c) ? tous('SELECT t.*, p.pseudo FROM tentatives t JOIN comptes p ON p.id = t.compte WHERE t.etape = ? AND t.parti > 0 ORDER BY p.pseudo', [$e['id']]) : [] as $t) $h .= '<p class="tentative"><b>' . h($t['pseudo']) . '</b> <span class="doux">' . ($t['chrono'] ? 'essai fait' : 'parti le ' . date('d/m \à H\hi', (int) $t['parti']) . ', sans temps') . '</span> ' . bouton('ch-redonner', 'Redonner l\'essai', ['id' => $e['id'], 'pilote' => $t['compte']]) . '</p>';
        }
        if ($libre) {
            if ($choix === null) { $gr = []; foreach (tous("SELECT o.id, o.nom, o.variante, o.km, r.nom AS rallye FROM contenus c JOIN routes o ON o.id = c.route JOIN rallyes r ON r.id = c.rallye AND r.fichier <> '' JOIN comptes p ON p.id = r.compte AND p.banni = 0 ORDER BY r.nom, o.nom, o.variante") as $o) $gr[$o['rallye']][$o['id']] = $o['nom'] . ($o['variante'] !== 'Complète' ? ' (' . $o['variante'] . ')' : '') . ', ' . km($o['km']);
                foreach (ch_du_jeu() as $k => $s) $gr['Jeu : ' . $s['rallye']]['jeu:' . $k] = $s['nom'] . ', ' . km($s['km']); $choix = '<option value="">Choisir…</option>'; foreach ($gr as $n => $l) { $choix .= '<optgroup label="' . h($n) . '">'; foreach ($l as $k => $t) $choix .= '<option value="' . h($k) . '">' . h($t) . '</option>'; $choix .= '</optgroup>'; } }
            $h .= ch_form('ch-etape', $ici, '<label>Ajouter une spéciale<select name="route" required>' . $choix . '</select></label><label>Ses points, si différents<input name="points" placeholder="' . h($c['points']) . '"></label>', 'Ajouter', '', 'ajout');
        }
        $h .= '</article>';
    }
    if ($c['etat'] !== 'attente' || equipe($moi)) { $de = max(strtotime('tomorrow 18:00'), $r['manches'] ? ch_fin($r['manches']) + 1 : 0); $h .= '<details' . ($r['manches'] ? '' : ' open') . '><summary>Ajouter une manche</summary>' . ch_form('ch-manche', ['id' => $id], $dates(['nom' => 'Manche ' . (count($r['manches']) + 1), 'debut' => $de, 'fin' => $de + 7 * 86400]), 'Ajouter la manche') . '</details>'; }
    if ($c['etat'] === 'brouillon' || $c['etat'] === 'refuse') $h .= '<h2>C\'est prêt ?</h2><div class="rangee">' . (equipe($moi) ? bouton('ch-accepter', 'Ouvrir à tous', ['id' => $id], 'bouton') : bouton('ch-demander', 'Demander l\'accord', ['id' => $id], 'bouton')) . '</div>';

    $l = tous('SELECT i.*, p.pseudo, p.banni FROM inscrits i JOIN comptes p ON p.id = i.compte WHERE i.championnat = ? ORDER BY p.pseudo', [$id]); if ($l) { $h .= '<h2 id="pilotes">Les pilotes</h2><table>'; foreach ($l as $i) $h .= '<tr><td>' . h($i['pseudo']) . '</td><td class="perd">' . ($i['exclu'] ? 'Exclu' : ($i['banni'] ? 'Banni du site' : '')) . '</td><td class="fin">' . bouton('ch-exclure', $i['exclu'] ? 'Reprendre' : 'Exclure', ['id' => $id, 'pilote' => $i['compte'], 'oui' => $i['exclu'] ? '' : 1]) . '</td></tr>'; $h .= '</table>'; }
    $t1 = ''; foreach ($r['manches'] as $m) foreach ($m['etapes'] as $e) foreach ($e['temps'] as $t) $t1 .= '<tr><td><b>' . h($t['pseudo']) . '</b><small>' . h($m['nom']) . ', ' . ch_etape_nom($e) . ', ' . h($t['voiturenom']) . '</small></td><td class="ms"><a href="' . lien('chrono', ['id' => $t['id']]) . '">' . temps((int) $t['ms']) . '</a>' . dont_penalite($t) . '</td><td class="fin">' . bouton('ch-annuler', 'Annuler ce temps', ['id' => $id, 'chrono' => $t['id'], 'oui' => 1]) . '</td></tr>';
    foreach (tous('SELECT c.id, c.ms, c.voiturenom, p.pseudo, o.nom FROM ecartes x JOIN chronos c ON c.id = x.chrono JOIN comptes p ON p.id = c.compte JOIN routes o ON o.id = c.route WHERE x.championnat = ?', [$id]) as $t) $t1 .= '<tr><td><b>' . h($t['pseudo']) . '</b><small>' . h($t['nom']) . ', ' . h($t['voiturenom']) . '. <span class="perd">Annulé</span></small></td><td class="ms">' . temps((int) $t['ms']) . '</td><td class="fin">' . bouton('ch-annuler', 'Reprendre ce temps', ['id' => $id, 'chrono' => $t['id'], 'oui' => '']) . '</td></tr>';
    if ($t1 !== '') $h .= '<h2 id="temps">Les temps qui comptent</h2><p class="doux">Un temps annulé ici reste dans les classements du site.</p><div class="large"><table>' . $t1 . '</table></div>';
    if ($c['etat'] !== 'ouvert' || equipe($moi)) $h .= '<h2>Supprimer</h2><details><summary>Supprimer ce championnat</summary><p>Ses manches et son classement disparaissent, sans retour possible. Les temps des pilotes restent sur le site.</p>' . bouton('ch-supprimer', 'Supprimer définitivement', ['id' => $id], 'danger') . '</details>';
    page('Gérer : ' . $c['nom'], $h, $moi);
}
