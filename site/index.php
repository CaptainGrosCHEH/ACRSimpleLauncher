<?php
// Les pages du site : rallyes à télécharger, classements, compte.
declare(strict_types=1);
require __DIR__ . '/lib.php';
header("Content-Security-Policy: default-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: same-origin'); header('Cache-Control: no-store'); if (https()) header('Strict-Transport-Security: max-age=15552000');

function h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function km($v): string { return number_format((float) $v, 1, ',', ' ') . ' km'; }
function jour($t): string { return date('d/m/Y', is_numeric($t) ? (int) $t : (int) strtotime((string) $t)); }
function lien(string $p, array $q = []): string { return 'index.php?' . http_build_query(['p' => $p] + $q); }
function aller(string $u): void { header('Location: ' . $u, true, 303); exit; }
function bouton(string $faire, string $texte, array $champs = [], string $classe = 'lien'): string
{
    $c = ''; foreach ($champs as $k => $v) $c .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    return '<form method="post" action="index.php" class="enligne"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="' . h($faire) . '">' . $c . '<button class="' . $classe . '">' . h($texte) . '</button></form>';
}
function trace(array $pts, int $w, int $h, bool $grand = false, array $secteurs = []): string
{
    if (count($pts) < 2) return '';
    $xs = array_column($pts, 0); $ys = array_column($pts, 1); $x0 = min($xs); $y0 = min($ys); $dx = max(1, max($xs) - $x0); $dy = max(1, max($ys) - $y0); $k = min(($w - 16) / $dx, ($h - 16) / $dy);
    $q = array_map(fn($p) => [round(($p[0] - $x0) * $k + ($w - $k * $dx) / 2, 1), round(($p[1] - $y0) * $k + ($h - $k * $dy) / 2, 1)], $pts);
    $s = '<svg class="trace" viewBox="0 0 ' . $w . ' ' . $h . '" aria-hidden="true"><path d="M' . implode('L', array_map(fn($p) => "$p[0] $p[1]", $q)) . '" stroke-width="' . ($grand ? 4 : 2.5) . '"/>';
    foreach ($secteurs as $i => $e) { $n = count($secteurs); $m = count($q) - 1; $de = (int) round($i * $m / $n); $a = (int) round(($i + 1) * $m / $n); $s .= '<path class="' . ($e <= 0 ? 'gagne' : 'perd') . '" stroke-width="6" d="M' . implode('L', array_map(fn($p) => "$p[0] $p[1]", array_slice($q, $de, $a - $de + 1))) . '"/>'; }
    if ($grand) $s .= '<circle class="depart" cx="' . $q[0][0] . '" cy="' . $q[0][1] . '" r="7"/><circle class="arrivee" cx="' . end($q)[0] . '" cy="' . end($q)[1] . '" r="7"/>';
    return $s . '</svg>';
}
function page(string $titre, string $corps, ?array $moi = null): void
{
    $nav = $moi ? '<nav><a href="index.php">Rallyes</a><a href="' . lien('classements') . '">Classements</a><a href="' . LAUNCHER . '">Launcher</a><a href="' . lien('compte') . '">' . h($moi['pseudo']) . '</a></nav>' : (config('prive') ? '' : '<nav><a href="index.php">Rallyes</a><a href="' . lien('classements') . '">Classements</a><a href="' . LAUNCHER . '">Launcher</a></nav>') . '<a class="bouton" href="' . lien('steam') . '">Se connecter avec Steam</a>';
    $dit = $_SESSION['dit'] ?? ''; unset($_SESSION['dit']);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($titre) . ' · ' . h(config('nom')) . '</title><link rel="icon" href="icone.svg"><link rel="stylesheet" href="style.css"></head><body><header><a class="nom" href="index.php">' . h(config('nom')) . '</a>' . $nav . '</header>'
        . ($dit !== '' ? '<p class="dit" role="status">' . h($dit) . '</p>' : '') . '<main>' . $corps . '</main><footer>Site non officiel, sans lien avec Assetto Corsa Rally. Cartes : © les contributeurs OpenStreetMap et IGN. <a href="' . PROJET . '">Le projet sur GitHub</a>. Spéciales : Made with <a href="https://github.com/icq4ever/ACRMapGenerator">ACR Map Generator</a>, données ouvertes citées dans le CREDITS.md de chacune.</footer></body></html>';
    exit;
}
function champ(string $nom, string $titre, string $type = 'text', string $auto = 'off'): string { return '<label>' . h($titre) . '<input name="' . $nom . '" type="' . $type . '" required autocomplete="' . $auto . '"></label>'; }
function formulaire(string $faire, string $champs, string $texte): string { return '<form method="post" action="index.php"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="' . $faire . '">' . $champs . '<button class="bouton">' . h($texte) . '</button></form>'; }
function ecart(int $ms): string { return ($ms < 0 ? '−' : '+') . (abs($ms) >= 60000 ? temps(abs($ms)) : number_format(abs($ms) / 1000, 3, '.', '')); }
function etoiles(float $n): string { return '<span class="etoiles" aria-label="' . h(number_format($n, 1, ',', '')) . ' sur 5">' . str_repeat('★', (int) round($n)) . '<i>' . str_repeat('★', 5 - (int) round($n)) . '</i></span>'; }
function bouton_steam(): string { return '<p><a class="bouton large" href="' . lien('steam') . '">Se connecter avec Steam</a></p>'; }
/** Une petite courbe des temps, du premier au dernier : plus bas, plus rapide */
function courbe(array $ms): string
{
    if (count($ms) < 2) return ''; $a = min($ms); $b = max(1, max($ms) - $a); $n = count($ms) - 1; $q = []; foreach (array_values($ms) as $i => $m) $q[] = round(4 + $i * 112 / $n, 1) . ' ' . round(26 - ($m - $a) / $b * 20, 1);
    $m = explode(' ', $q[array_search($a, array_values($ms), true)]);
    return '<svg class="courbe" viewBox="0 0 120 32" role="img" aria-label="' . count($ms) . ' temps, du premier au dernier"><path d="M' . implode('L', $q) . '"/><circle cx="' . $m[0] . '" cy="' . $m[1] . '" r="3"/></svg>';
}
/** Où il allait avant de se connecter */
function suite(): string { $s = $_SESSION['suite'] ?? 'index.php'; unset($_SESSION['suite']); return $s; }
function ouvrir(array $c): void { $suite = $_SESSION['suite'] ?? null; session_regenerate_id(true); $_SESSION = ($suite ? ['suite' => $suite] : []) + ['garde' => bin2hex(random_bytes(16)), 'compte' => (int) $c['id']]; }

if ($m = manques()) { http_response_code(503); echo '<!DOCTYPE html><html lang="fr"><meta charset="utf-8"><title>Installation</title><link rel="stylesheet" href="style.css"><main class="etroit"><h1>Presque prêt</h1><p>Il manque :</p><ul><li>' . implode('<li>', array_map('h', $m)) . '</ul></main>'; exit; }
// une seule adresse : www ou sans www, c'est la même maison
$ici = $_SERVER['HTTP_HOST'] ?? ''; $la = (string) parse_url(adresse(), PHP_URL_HOST) . (($port = parse_url(adresse(), PHP_URL_PORT)) ? ":$port" : '');
if (strcasecmp($ici, $la) !== 0 && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !isset($_GET['bis'])) aller(adresse() . 'index.php?' . http_build_query(array_filter($_GET, 'is_string') + ['bis' => 1]));
// les sessions restent ici : chez un hébergeur partagé, le dossier commun est lisible ou vidé par d'autres
$dossier = DONNEES . '/' . secret() . '-sessions'; if (!is_dir($dossier)) @mkdir($dossier, 0700); if (is_writable($dossier)) { session_save_path($dossier); ini_set('session.gc_probability', '1'); ini_set('session.gc_divisor', '200'); }
session_name('acrsl'); session_set_cookie_params(['lifetime' => 30 * 86400, 'path' => dossier(), 'secure' => strncmp(adresse(), 'https://', 8) === 0, 'httponly' => true, 'samesite' => 'Lax']); ini_set('session.use_strict_mode', '1'); ini_set('session.gc_maxlifetime', (string) (30 * 86400)); session_start();
$_SESSION['garde'] ??= bin2hex(random_bytes(16));
$moi = null;

try {
    if (isset($_SESSION['compte'])) {
        $moi = un('SELECT * FROM comptes WHERE id = ?', [$_SESSION['compte']]);
        if (!$moi || $moi['banni'] || !$moi['steam']) { $_SESSION = ['garde' => $_SESSION['garde'], 'dit' => $moi && $moi['banni'] ? 'Ce compte a été suspendu sur ce site.' : 'Reconnectez-vous.']; $moi = null; }
    }
    // le lien d'invitation porte le code : plus rien à taper
    if (is_string($_GET['i'] ?? null) && !$moi) $_SESSION['invitation'] = texte($_GET['i'], 100);
    $p = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'rallyes'; $chef = $moi && $moi['admin'];

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new Refus('Envoi trop lourd pour cet hébergeur (' . ini_get('post_max_size') . ' au plus).');
        if (!hash_equals($_SESSION['garde'], is_string($_POST['garde'] ?? null) ? $_POST['garde'] : '')) throw new Refus('Page expirée : recommencez.');
        $faire = (string) ($_POST['faire'] ?? ''); $id = (int) ($_POST['id'] ?? 0);
        if ($faire === 'sortir') { $_SESSION = []; session_destroy(); aller('index.php'); }
        if ($faire === 'steaminscrire' && isset($_SESSION['steam'])) {
            $c = creer_compte($_SESSION['steam'], nom_steam($_SESSION['steam']), $_POST['invitation'] ?? ''); ouvrir($c); if ($c['admin']) $_SESSION['dit'] = 'Premier compte du site : vous en êtes l\'administrateur.'; aller(suite());
        }
        if (!$moi) aller(lien('entrer'));
        $mon = (int) $moi['id'];
        $dit = '';
        switch ($faire) {
            case 'lier': if (q('UPDATE liens SET compte = ? WHERE code = ? AND compte IS NULL AND cree > ?', [$mon, strtoupper(texte($_POST['code'] ?? '', 8)), time() - 900])->rowCount() !== 1) throw new Refus('Ce code a expiré ou a déjà servi : recommencez depuis le launcher.'); $_SESSION['dit'] = 'C\'est fait : vous pouvez revenir au launcher.'; aller('index.php');
            case 'reunir': $c = ancien_compte($_POST['pseudo'] ?? '', $_POST['passe'] ?? '');
                reunir_comptes($c, $moi); ouvrir(un('SELECT * FROM comptes WHERE id = ?', [$c['id']])); $dit = 'Vos deux comptes n\'en font plus qu\'un. Vous y entrez avec Steam.'; break;
            case 'couper': q('DELETE FROM jetons WHERE id = ? AND compte = ?', [$id, $mon]); $dit = 'Ce PC ne peut plus rien envoyer.'; break;
            case 'chrono': $r = $chef ? q('DELETE FROM chronos WHERE id = ?', [$id]) : q('DELETE FROM chronos WHERE id = ? AND compte = ?', [$id, $mon]); $dit = $r->rowCount() ? 'Temps supprimé.' : ''; break;
            case 'signaler': limite('signaler' . $mon, 20, 86400, 'Trop de signalements aujourd\'hui.'); q('UPDATE chronos SET signale = signale + 1 WHERE id = ?', [$id]); $dit = "Temps signalé à l'administrateur."; break;
            case 'garder': if ($chef) q('UPDATE chronos SET signale = 0 WHERE id = ?', [$id]); $dit = 'Signalement retiré.'; break;
            case 'rallye': $r = un('SELECT * FROM rallyes WHERE id = ?', [$id]); if ($r && ($chef || (int) $r['compte'] === $mon)) { retirer_rallye($r); $dit = 'Rallye retiré du site.'; } break;
            case 'fiche': case 'note':
                $o = un('SELECT * FROM routes WHERE id = ?', [$id]); $r = $o ? rallye_de($o['piste']) : null; if (!$r) throw new Refus("Cette spéciale n'est plus en ligne."); $_POST['vers'] = 'index.php?p=route&id=' . $id;
                if ($faire === 'note') {
                    if ((int) $r['compte'] === $mon) throw new Refus('On ne note pas sa propre spéciale.'); $n = (int) ($_POST['note'] ?? 0); if ($n < 1 || $n > 5) throw new Refus('Une note va de 1 à 5.');
                    q('DELETE FROM notes WHERE rallye = ? AND nom = ? AND compte = ?', [$r['id'], $o['nom'], $mon]); q('INSERT INTO notes (rallye, nom, compte, note) VALUES (?,?,?,?)', [$r['id'], $o['nom'], $mon, $n]); $dit = 'Merci pour votre note.'; break;
                }
                if ((int) $r['compte'] !== $mon && !$chef) throw new Refus("Seul l'auteur peut modifier cette page.");
                $f = un('SELECT * FROM fiches WHERE rallye = ? AND nom = ?', [$r['id'], $o['nom']]); $photo = $f['photo'] ?? ''; $avant = $photo;
                if (!empty($_POST['sans'])) $photo = '';
                if (function_exists('imagejpeg') && ($_FILES['photo']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) { limite('photo' . $mon, 40, 86400, 'Trop de photos aujourd\'hui.'); $photo = ranger_photo($_FILES['photo']); }
                $mot = mb_substr(trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($_POST['mot'] ?? null) ? $_POST['mot'] : ''))), 0, 1000);
                if ($f) q('UPDATE fiches SET mot = ?, photo = ?, maj = ? WHERE id = ?', [$mot, $photo, time(), $f['id']]); else q('INSERT INTO fiches (rallye, nom, mot, photo, maj) VALUES (?,?,?,?,?)', [$r['id'], $o['nom'], $mot, $photo, time()]);
                if ($avant !== '' && $avant !== $photo) @unlink(chemin_photo($avant)); $dit = 'Page enregistrée.'; break;
            case 'bannir': if ($chef) { q('UPDATE comptes SET banni = 1 - banni WHERE id = ? AND admin = 0', [$id]); $dit = 'Pilote mis à jour.'; } break;
            case 'effacer': if ($chef && (int) un('SELECT COUNT(*) AS n FROM comptes')['n'] > 1) throw new Refus('Vous êtes l\'administrateur : sans vous, plus personne ne pourrait tenir le site. Pour tout arrêter, supprimez-le chez l\'hébergeur.'); if (cle_pseudo(texte($_POST['ancien'] ?? '', 60)) !== $moi['cle']) throw new Refus('Tapez votre pseudo exactement pour confirmer.'); foreach (tous('SELECT * FROM rallyes WHERE compte = ?', [$mon]) as $r) retirer_rallye($r); q("UPDATE rallyes SET compte = 0, nom = '' WHERE compte = ?", [$mon]); foreach (['chronos', 'jetons', 'notes'] as $t) q("DELETE FROM $t WHERE compte = ?", [$mon]); q('DELETE FROM comptes WHERE id = ?', [$mon]); $_SESSION = ['garde' => bin2hex(random_bytes(16)), 'dit' => 'Votre compte et tout ce que vous aviez envoyé sont effacés.']; aller('index.php');
        }
        $_SESSION['dit'] = $dit; $vers = (string) ($_POST['vers'] ?? ''); aller(preg_match('/^index\.php\?p=(route|compte)(&(id|voiture)=[A-Za-z0-9_]*)*$/D', $vers) ? $vers : lien('compte'));
    }

    if ($p === 'steam') aller(steam_depart());
    if ($p === 'retour') {
        $st = steam_retour(); retenir_adresse();
        $c = un('SELECT * FROM comptes WHERE steam = ?', [$st]); if ($c && $c['banni']) throw new Refus('Ce compte a été suspendu sur ce site.');
        if (!$c && invitation_ok()) { $c = creer_compte($st, nom_steam($st), $_SESSION['invitation'] ?? ''); if ($c['admin']) $_SESSION['dit'] = 'Premier compte du site : vous en êtes l\'administrateur.'; }
        if ($c) { $dit = $_SESSION['dit'] ?? ''; ouvrir(suivre_steam($c)); if ($dit !== '') $_SESSION['dit'] = $dit; aller(suite()); }
        $s2 = $_SESSION['suite'] ?? null; session_regenerate_id(true); $_SESSION = ['garde' => bin2hex(random_bytes(16)), 'steam' => $st] + ($s2 ? ['suite' => $s2] : []); aller(lien('bienvenue'));
    }
    if ($p === 'bienvenue' && !$moi && isset($_SESSION['steam'])) page('Bienvenue', '<div class="etroit"><h1>Bienvenue</h1><p>Steam vous a reconnu. Ce site est privé : il ne manque que le code d\'invitation, une seule fois.</p>' . formulaire('steaminscrire', champ('invitation', 'Code d\'invitation'), 'Entrer')
        . '<p class="doux">Le site garde votre identifiant Steam, votre nom Steam, vos chronos et vos rallyes. Tout s\'efface depuis votre compte.</p></div>');
    if ($p === 'lier') {
        $code = strtoupper(is_string($_GET['code'] ?? null) ? $_GET['code'] : ''); if (!preg_match('/^[A-Z0-9]{8}$/D', $code)) throw new Refus('Code illisible : recommencez depuis le launcher.');
        if (!$moi) { $_SESSION['suite'] = lien('lier', ['code' => $code]); aller(lien('steam')); }
        $x = un('SELECT * FROM liens WHERE code = ? AND compte IS NULL AND cree > ?', [$code, time() - 900]); if (!$x) throw new Refus('Ce code a expiré ou a déjà servi : recommencez depuis le launcher.');
        page('Connecter le launcher', '<div class="etroit"><h1>Connecter « ' . h($x['nom']) . ' » ?</h1><p>Le launcher doit afficher exactement ce code :</p><p class="code">' . h(substr($code, 0, 4) . ' ' . substr($code, 4)) . '</p><p>Ce PC pourra envoyer des chronos et des rallyes au nom de ' . h($moi['pseudo']) . '. Si vous n\'avez rien demandé, fermez cette page.</p>' . ($x['ip'] !== ip() ? '<p class="note">Attention : cette demande vient d\'une autre connexion Internet que la vôtre. Si quelqu\'un vous a envoyé ce lien, n\'acceptez pas : il pourrait agir à votre place.</p>' : '') . bouton('lier', 'Connecter ce PC', ['code' => $code], 'bouton') . '</div>', $moi);
    }
    if (!$moi && ($p === 'entrer' || config('prive'))) page('Connexion', '<div class="etroit"><h1>' . h(config('nom')) . '</h1><p>Rallyes à télécharger et classements, entre copains.</p>' . bouton_steam() . '<p class="doux">Le mot de passe se tape chez Steam ; ce site ne le voit jamais.</p><h2>Le launcher</h2><p>Il s\'installe sur Windows, ouvre le jeu sur la bonne spéciale et envoie vos temps ici.</p><p><a class="bouton" href="' . LAUNCHER . '">Télécharger le launcher</a></p><p class="doux">Windows a protégé votre ordinateur ? Le programme n\'est pas signé : « Informations complémentaires », puis « Exécuter quand même ».</p></div>');

    if ($p === 'zip') { envoyer_zip((int) ($_GET['id'] ?? 0)); exit; }
    if ($p === 'photo') {
        $f = un('SELECT photo FROM fiches WHERE id = ?', [(int) ($_GET['id'] ?? 0)]); if (!$f || $f['photo'] === '' || !is_file(chemin_photo($f['photo']))) { http_response_code(404); exit; }
        header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=604800'); header('Content-Length: ' . filesize(chemin_photo($f['photo']))); readfile(chemin_photo($f['photo'])); exit;
    }
    if ($p === 'pilote') {
        $q = un('SELECT id, pseudo, cree FROM comptes WHERE id = ? AND banni = 0', [(int) ($_GET['id'] ?? 0)]); if (!$q) throw new Refus("Ce pilote n'est pas sur le site.");
        $l = parcours((int) $q['id']); $km = $duree = $n = $premiers = 0; $vo = []; foreach ($l as $g) foreach ($g as $t) { $km += $t['km']; $duree += $t['ms']; $n++; $vo[$t['voiturenom']] = ($vo[$t['voiturenom']] ?? 0) + $t['km']; } arsort($vo);
        $rangs = []; foreach ($l as $k => $g) { $o = (int) $g[0]['route']; $rangs[$o] ??= classement($o); if ($rangs[$o] && (int) $rangs[$o][0]['compte'] === (int) $q['id'] && $rangs[$o][0]['voiture'] === $g[0]['voiture']) $premiers++; }
        $c = '<h1>' . h($q['pseudo']) . '</h1>'; if (!$n) page($q['pseudo'], $c . '<p class="doux">Pas encore de temps sur le site.</p>', $moi);
        $c .= '<dl class="chiffres"><div><dt>Kilomètres chronométrés</dt><dd>' . number_format($km, 0, ',', ' ') . '</dd></div><div><dt>Temps au volant</dt><dd>' . intdiv($duree, 3600000) . ' h ' . sprintf('%02d', intdiv($duree, 60000) % 60) . '</dd></div><div><dt>Meilleurs temps du site</dt><dd>' . $premiers . '</dd></div><div><dt>Voiture préférée</dt><dd class="mot">' . h((string) array_key_first($vo)) . '</dd></div></dl><h2>Progression</h2><div class="large"><table>';
        uasort($l, fn($a, $b) => count($b) <=> count($a));
        foreach ($l as $g) { $ms = array_map('intval', array_column($g, 'ms')); $rg = 0; $i = 0; foreach ($rangs[(int) $g[0]['route']] as $x) { if ($x['voiture'] !== $g[0]['voiture']) continue; $i++; if ((int) $x['compte'] === (int) $q['id']) $rg = $i; }
            $c .= '<tr><td><a href="' . lien('route', ['id' => $g[0]['route'], 'voiture' => $g[0]['voiture']]) . '">' . h($g[0]['nom']) . '</a>' . ($g[0]['variante'] !== 'Complète' ? ' (' . h($g[0]['variante']) . ')' : '') . ($g[0]['numero'] > 1 ? ', version ' . (int) $g[0]['numero'] : '') . '<small>' . h($g[0]['voiturenom']) . '</small></td><td>' . courbe($ms) . '</td><td class="doux">' . count($g) . ' temps' . (min($ms) < $ms[0] ? '<small>' . number_format(($ms[0] - min($ms)) / 1000, 3, ',', '') . ' s gagnées depuis le premier</small>' : '') . '</td><td class="ms">' . temps(min($ms)) . ($rg ? '<small>' . ($rg === 1 ? '1er' : $rg . 'e') . ' avec cette voiture</small>' : '') . '</td></tr>'; }
        page($q['pseudo'], $c . '</table></div>', $moi);
    }
    if ($p === 'comparer') {
        $t = []; foreach (['a', 'b'] as $k) $t[$k] = un('SELECT c.*, p.pseudo FROM chronos c JOIN comptes p ON p.id = c.compte AND p.banni = 0 WHERE c.id = ?', [(int) ($_GET[$k] ?? 0)]);
        if (!$t['a'] || !$t['b'] || $t['a']['route'] !== $t['b']['route'] || !$t['a']['passages'] || !$t['b']['passages']) throw new Refus('Ces deux temps ne se comparent pas.');
        $o = un('SELECT * FROM routes WHERE id = ?', [$t['a']['route']]); $a = json_decode($t['a']['passages'], true); $b = json_decode($t['b']['passages'], true); $n = nb_secteurs((float) $o['km']); $s = []; $lignes = '';
        for ($i = 0; $i < $n; $i++) { $x = (int) round(a_la($a, ($i + 1) / $n)) - (int) round(a_la($a, $i / $n)); $y = (int) round(a_la($b, ($i + 1) / $n)) - (int) round(a_la($b, $i / $n)); $s[] = $x - $y; $lignes .= '<tr><td class="n">' . ($i + 1) . '</td><td class="ms">' . temps($x) . '</td><td class="ms">' . temps($y) . '</td><td class="ms ' . ($x <= $y ? 'gagne' : 'perd') . '">' . ecart($x - $y) . '</td></tr>'; }
        $e = []; for ($i = 0; $i <= 60; $i++) $e[] = $a[$i] - $b[$i]; $haut = max(500, max(array_map('abs', $e))); $pts = implode('L', array_map(fn($i) => round($i * 15, 1) . ' ' . round(80 + $e[$i] / $haut * 70, 1), range(0, 60)));
        page('Comparer', '<h1>' . h($t['a']['pseudo']) . ' face à ' . h($t['b']['pseudo']) . '</h1><p class="doux"><a href="' . lien('route', ['id' => $o['id']]) . '">' . h($o['nom']) . '</a>, ' . h($t['a']['voiturenom']) . ' et ' . h($t['b']['voiturenom']) . '</p><div class="plan">' . trace(json_decode($o['trace'], true), 900, 260, true, $s) . '</div><p class="legende"><span class="gagne">' . h($t['a']['pseudo']) . ' gagne du temps</span><span class="perd">' . h($t['a']['pseudo']) . ' en perd</span></p>'
            . '<h2>Par secteur</h2><table><tr><th></th><th class="ms">' . h($t['a']['pseudo']) . '</th><th class="ms">' . h($t['b']['pseudo']) . '</th><th class="ms">Écart</th></tr>' . $lignes . '<tr class="un"><td></td><td class="ms">' . temps((int) $t['a']['ms']) . '</td><td class="ms">' . temps((int) $t['b']['ms']) . '</td><td class="ms">' . ecart($t['a']['ms'] - $t['b']['ms']) . '</td></tr></table>'
            . '<h2>Écart au fil de la route</h2><svg class="ecart" viewBox="0 0 900 160" role="img" aria-label="Écart au fil de la route, au plus ' . number_format($haut / 1000, 1, ',', '') . ' s"><path class="zero" d="M0 80H900"/><path d="M' . $pts . '"/></svg><p class="doux">Au-dessus de la ligne, ' . h($t['a']['pseudo']) . ' est devant ; en dessous, derrière. Le haut et le bas valent ' . number_format($haut / 1000, 1, ',', '') . ' s.</p>', $moi);
    }
    if ($p === 'route') {
        $o = un('SELECT * FROM routes WHERE id = ?', [(int) ($_GET['id'] ?? 0)]); if (!$o) throw new Refus("Cette spéciale n'est pas sur le site.");
        $v = (string) ($_GET['voiture'] ?? ''); $tout = classement((int) $o['id']); $l = $v === '' ? $tout : array_values(array_filter($tout, fn($c) => $c['voiture'] === $v)); $ici = lien('route', ['id' => $o['id'], 'voiture' => $v]);
        $c = '<h1>' . h($o['nom']) . '</h1><p class="doux">' . h($o['rallye']) . ', ' . h(mb_strtolower($o['variante'])) . ', ' . km($o['km']) . ($o['numero'] > 1 ? ', version ' . (int) $o['numero'] : '') . '</p>'; $ra = rallye_de($o['piste']); $fi = null;
        if ($ra) {
            $fi = un('SELECT * FROM fiches WHERE rallye = ? AND nom = ?', [$ra['id'], $o['nom']]); $no = un('SELECT AVG(note) AS m, COUNT(*) AS n FROM notes WHERE rallye = ? AND nom = ?', [$ra['id'], $o['nom']]); $mien = $moi ? (int) (un('SELECT note FROM notes WHERE rallye = ? AND nom = ? AND compte = ?', [$ra['id'], $o['nom'], $moi['id']])['note'] ?? 0) : 0;
            $c .= '<p class="doux">Par ' . h($ra['pseudo']) . ($no['n'] ? ' · ' . etoiles((float) $no['m']) . ' ' . number_format((float) $no['m'], 1, ',', '') . ' (' . (int) $no['n'] . ' avis)' : '') . '</p>';
            if ($fi && $fi['photo'] !== '') $c .= '<img class="photo" src="' . lien('photo', ['id' => $fi['id'], 'v' => $fi['maj']]) . '" alt="' . h($o['nom']) . '">';
            if ($fi && $fi['mot'] !== '') $c .= '<p class="mot">' . nl2br(h($fi['mot'])) . '</p>';
        }
        $c .= '<div class="plan">' . trace(json_decode($o['trace'], true), 900, 260, true) . '</div>';
        if ($ra && $moi && (int) $ra['compte'] !== (int) $moi['id']) { $c .= '<form method="post" action="index.php" class="noter"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="note"><input type="hidden" name="id" value="' . (int) $o['id'] . '"><span>' . ($mien ? 'Votre note' : 'Notez cette spéciale') . '</span>'; for ($i = 1; $i <= 5; $i++) $c .= '<button name="note" value="' . $i . '" aria-label="' . $i . ' sur 5"' . ($i <= $mien ? ' class="oui"' : '') . '>★</button>'; $c .= '</form>'; }
        if (!officielle((int) $o['id'], $o['piste'])) $c .= '<p class="note">Cette route n\'est pas la version actuelle de l\'auteur : c\'est une ancienne version, ou quelqu\'un l\'a modifiée de son côté.</p>';
        $au = tous('SELECT id, numero FROM routes WHERE piste = ? AND id <> ? AND id IN (SELECT route FROM chronos) ORDER BY numero', [$o['piste'], $o['id']]);
        if ($au) $c .= '<p class="doux">La route a changé : autres classements ' . implode(', ', array_map(fn($a) => '<a href="' . lien('route', ['id' => $a['id']]) . '">version ' . (int) $a['numero'] . '</a>', $au)) . '.</p>';
        $vo = array_column($tout, 'voiturenom', 'voiture'); asort($vo);
        $c .= '<h2>Classement</h2><p class="pilules"><a' . ($v === '' ? ' aria-current="true"' : '') . ' href="' . lien('route', ['id' => $o['id']]) . '">Toutes les voitures</a>'; foreach ($vo as $k => $n) $c .= '<a' . ($v === (string) $k ? ' aria-current="true"' : '') . ' href="' . lien('route', ['id' => $o['id'], 'voiture' => $k]) . '">' . h($n) . '</a>'; $c .= '</p>';
        // comparer : mon meilleur temps à celui des autres ; sans temps à moi, chacun au premier
        $repere = null; $face = false; foreach ($l as $t) if ($t['passages'] && $moi && $t['compte'] === $moi['id']) { $repere = $t; $face = true; break; }
        if (!$repere) foreach ($l as $t) if ($t['passages']) { $repere = $t; break; }
        if (!$l) $c .= '<p class="doux">Pas encore de temps ici.</p>';
        else { $c .= '<div class="large"><table>'; foreach ($l as $i => $t) $c .= '<tr' . ($i ? '' : ' class="un"') . '><td class="n">' . ($i + 1) . '</td><td><b><a href="' . lien('pilote', ['id' => $t['compte']]) . '">' . h($t['pseudo']) . '</a></b><small>' . h($t['voiturenom']) . '</small></td><td class="ms">' . temps((int) $t['ms']) . ($i ? '<small>+' . ($t['ms'] - $l[0]['ms'] >= 60000 ? temps($t['ms'] - $l[0]['ms']) : number_format(($t['ms'] - $l[0]['ms']) / 1000, 3, '.', '')) . '</small>' : '') . '</td><td class="doux">' . jour($t['fait']) . ($t['remises'] ? '<small>' . (int) $t['remises'] . ' remise' . ($t['remises'] > 1 ? 's' : '') . ' en piste</small>' : '') . '</td><td class="fin">' . ($repere && $t['passages'] && $t['id'] !== $repere['id'] ? '<a class="lien" href="' . lien('comparer', $face ? ['a' => $repere['id'], 'b' => $t['id']] : ['a' => $t['id'], 'b' => $repere['id']]) . '">Comparer</a>' : '') . ($moi ? ($chef || $t['compte'] === $moi['id'] ? bouton('chrono', 'Supprimer', ['id' => $t['id'], 'vers' => $ici]) : bouton('signaler', 'Signaler', ['id' => $t['id'], 'vers' => $ici])) : '') . '</td></tr>'; $c .= '</table></div>'; }
        if ($ra) {
            $hist = tous("SELECT * FROM versions WHERE rallye = ? AND version > 1 AND quoi <> '' ORDER BY version DESC LIMIT 20", [$ra['id']]); if ($hist) { $c .= '<h2>Ce qui a changé</h2><ul class="versions">'; foreach ($hist as $x) $c .= '<li><b>Version ' . (int) $x['version'] . '</b> ' . h($x['quoi']) . ' <span class="doux">' . jour($x['quand']) . '</span></li>'; $c .= '</ul>'; }
            if ($moi && ($chef || (int) $ra['compte'] === (int) $moi['id'])) $c .= '<details class="modifier"><summary>Modifier cette page</summary><form method="post" action="index.php" enctype="multipart/form-data"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="fiche"><input type="hidden" name="id" value="' . (int) $o['id'] . '"><label>Votre mot aux pilotes<textarea name="mot" rows="5" maxlength="1000">' . h($fi['mot'] ?? '') . '</textarea></label>'
                . (function_exists('imagejpeg') ? '<label>Photo, prise par vous ou libre de droits<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>' : '<p class="doux">Pour ajouter une photo, activez l\'extension PHP « gd » chez l\'hébergeur.</p>') . (($fi['photo'] ?? '') !== '' ? '<label class="coche"><input type="checkbox" name="sans" value="1"> Retirer la photo actuelle</label>' : '') . '<button class="bouton">Enregistrer</button></form></details>';
        }
        page($o['nom'], $c, $moi);
    }
    if ($p === 'classements') {
        $c = '<h1>Classements</h1>'; $l = tous('SELECT o.id, o.numero, o.nom, o.rallye, o.variante, o.km, o.trace, COUNT(*) AS n, MIN(c.ms) AS mieux FROM routes o JOIN chronos c ON c.route = o.id JOIN comptes p ON p.id = c.compte AND p.banni = 0 GROUP BY o.id, o.numero, o.nom, o.rallye, o.variante, o.km, o.trace ORDER BY MAX(c.id) DESC LIMIT 300');
        $c .= $l ? '<ul class="routes">' : '<p class="doux">Aucun temps pour l\'instant. Roulez avec le launcher relié au site : ils arrivent ici.</p>';
        foreach ($l as $o) $c .= '<li><a href="' . lien('route', ['id' => $o['id']]) . '">' . trace(json_decode($o['trace'], true), 60, 46) . '<span><b>' . h($o['nom']) . '</b><small>' . h($o['rallye']) . ', ' . h(mb_strtolower($o['variante'])) . ', ' . km($o['km']) . ($o['numero'] > 1 ? ', version ' . (int) $o['numero'] : '') . '</small></span><span class="ms">' . temps((int) $o['mieux']) . '<small>' . (int) $o['n'] . ' temps</small></span></a></li>';
        page('Classements', $c . ($l ? '</ul>' : ''), $moi);
    }
    if ($p === 'compte' && $moi) {
        $c = '<h1>' . h($moi['pseudo']) . '</h1><p><a href="' . lien('pilote', ['id' => $moi['id']]) . '">Mes statistiques</a></p>'; $mon = (int) $moi['id'];
        $j = tous('SELECT * FROM jetons WHERE compte = ? ORDER BY vu DESC', [$mon]); $c .= '<h2>PC reliés</h2>' . ($j ? '<table>' : '<p class="doux">Aucun. Dans le launcher, onglet « En ligne » : « Se connecter avec Steam ».</p>');
        foreach ($j as $t) $c .= '<tr><td>' . h($t['nom']) . '<small>Vu le ' . jour($t['vu']) . '</small></td><td class="fin">' . bouton('couper', 'Couper', ['id' => $t['id']]) . '</td></tr>'; $c .= $j ? '</table>' : '';
        $r = tous('SELECT * FROM rallyes WHERE compte = ? AND fichier <> \'\' ORDER BY maj DESC', [$mon]); $c .= '<h2>Mes rallyes en ligne</h2>' . ($r ? '<table>' : '<p class="doux">Aucun.</p>'); foreach ($r as $t) $c .= '<tr><td>' . h($t['nom']) . '<small>Version ' . (int) $t['version'] . ', ' . jour($t['maj']) . '</small></td><td class="fin">' . bouton('rallye', 'Retirer du site', ['id' => $t['id']]) . '</td></tr>'; $c .= $r ? '</table>' : '';
        if ($chef) {
            if (trim((string) config('invitation')) !== '') $c .= '<h2>Inviter vos copains</h2><p>Envoyez-leur cette adresse. Collée dans le launcher ou ouverte dans un navigateur, elle évite de taper le code :</p><p class="adresse">' . h(adresse() . '?i=' . rawurlencode(trim((string) config('invitation')))) . '</p>';
            $s = tous('SELECT c.*, p.pseudo, o.nom AS speciale FROM chronos c JOIN comptes p ON p.id = c.compte JOIN routes o ON o.id = c.route WHERE c.signale > 0 ORDER BY c.signale DESC LIMIT 100'); $c .= '<h2>Administration : temps signalés</h2>' . ($s ? '<table>' : '<p class="doux">Aucun.</p>');
            foreach ($s as $t) $c .= '<tr><td><b>' . h($t['pseudo']) . '</b><small>' . h($t['speciale']) . ', ' . h($t['voiturenom']) . '</small></td><td class="ms">' . temps((int) $t['ms']) . '</td><td class="fin">' . bouton('garder', 'Garder', ['id' => $t['id']]) . bouton('chrono', 'Supprimer', ['id' => $t['id']]) . '</td></tr>'; $c .= $s ? '</table>' : '';
            $c .= '<h2>Administration : pilotes</h2><table>'; foreach (tous('SELECT * FROM comptes ORDER BY cree DESC LIMIT 500') as $t) $c .= '<tr><td>' . h($t['pseudo']) . '<small>' . ($t['admin'] ? 'Administrateur' : 'Inscrit le ' . jour($t['cree'])) . ($t['banni'] ? ', suspendu' : '') . '</small></td><td class="fin">' . ($t['admin'] ? '' : bouton('bannir', $t['banni'] ? 'Réactiver' : 'Suspendre', ['id' => $t['id']])) . '</td></tr>'; $c .= '</table>';
        }
        $c .= '<h2>Steam</h2><p>Vous entrez avec Steam, et votre pseudo suit celui de Steam.</p>';
        if (anciens_comptes()) $c .= '<details><summary>J\'avais un compte avec mot de passe</summary><p>Reprenez-le une fois : vos chronos et vos rallyes reviennent, et le mot de passe ne servira plus.</p>' . formulaire('reunir', champ('pseudo', 'Son pseudo', 'text', 'username') . champ('passe', 'Son mot de passe', 'password', 'current-password'), 'Reprendre ce compte') . '</details>';
        $c .= '<h2>Partir</h2><p>' . bouton('sortir', 'Se déconnecter', [], '') . '</p><details><summary>Effacer mon compte</summary><p>Vos chronos, vos rallyes et vos PC reliés disparaissent du site, sans retour possible.</p>' . formulaire('effacer', champ('ancien', 'Tapez votre pseudo pour confirmer'), 'Tout effacer définitivement') . '</details>';
        page('Mon compte', $c, $moi);
    }
    $l = rallyes(); $c = '<h1>Rallyes à télécharger</h1>';
    if (!$l) $c .= '<p class="doux">Aucun rallye pour l\'instant. Dans le launcher : En ligne, puis « Partager ».</p>';
    foreach ($l as $r) {
        $c .= '<article><header><div><h2>' . h($r['nom']) . '</h2><p class="doux">Partagé par ' . h($r['pseudo']) . ($r['version'] > 1 ? ', version ' . (int) $r['version'] . ', mise à jour le ' : ' le ') . jour($r['maj']) . '</p>' . ($r['origine'] ? '<p class="doux">D\'après « ' . h($r['origine']) . ' »' . ($r['origine_de'] ? ' de ' . h($r['origine_de']) : '') . '</p>' : '') . '<p class="doux">' . ($r['pret'] ? 'Prêt à rouler : prenez-le dans le launcher, ou déposez-y le zip.' : 'Tracé seul : à fabriquer dans le générateur.') . '</p>' . ($r['quoi'] !== '' ? '<p class="quoi">' . h($r['quoi']) . '</p>' : '') . '</div><div>' . ($chef ? bouton('rallye', 'Retirer', ['id' => $r['id']]) : '') . '<a class="bouton" href="' . lien('zip', ['id' => $r['id']]) . '">Télécharger (' . octets((int) $r['octets']) . ')</a></div></header><ul class="routes">';
        foreach ($r['routes'] as $o) { $m = classement((int) $o['id'])[0] ?? null; $c .= '<li><a href="' . lien('route', ['id' => $o['id']]) . '">' . trace($o['trace'], 60, 46) . '<span><b>' . h($o['nom']) . '</b><small>' . h(mb_strtolower($o['variante'])) . ', ' . km($o['km']) . '</small>' . (isset($r['notes'][$o['nom']]) ? etoiles($r['notes'][$o['nom']][0]) : '') . '</span>' . ($m ? '<span class="ms">' . temps((int) $m['ms']) . '<small>' . h($m['pseudo']) . '</small></span>' : '<span class="doux">Pas de temps</span>') . '</a></li>'; }
        $c .= '</ul></article>';
    }
    page('Rallyes', $c, $moi);
} catch (Refus $e) { http_response_code(400); page('Impossible', '<div class="etroit"><h1>Impossible</h1><p>' . h($e->getMessage()) . '</p><p><a class="bouton" href="index.php">Revenir à l\'accueil</a></p></div>', $moi); }
catch (Throwable $e) { error_log('acr site : ' . $e->getMessage()); http_response_code(500); echo 'Le site a eu un problème. Réessayez plus tard.'; }
