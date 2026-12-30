<?php
// Les pages du site : rallyes à télécharger, classements, compte.
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/championnats.php';
require __DIR__ . '/voitures.php';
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
    // une spéciale du jeu n'a pas de tracé : un drapeau garde sa place dans les listes
    if (count($pts) < 2) return $grand ? '' : '<svg class="trace sans" viewBox="0 0 60 46" aria-hidden="true"><path d="M21 38V8M21 10h19l-5 6.500 5 6.500H21" stroke-width="2.5"/></svg>';
    $xs = array_column($pts, 0); $ys = array_column($pts, 1); $x0 = min($xs); $y0 = min($ys); $dx = max(1, max($xs) - $x0); $dy = max(1, max($ys) - $y0); $k = min(($w - 16) / $dx, ($h - 16) / $dy);
    $q = array_map(fn($p) => [round(($p[0] - $x0) * $k + ($w - $k * $dx) / 2, 1), round(($p[1] - $y0) * $k + ($h - $k * $dy) / 2, 1)], $pts);
    $s = '<svg class="trace" viewBox="0 0 ' . $w . ' ' . $h . '" aria-hidden="true"><path d="M' . implode('L', array_map(fn($p) => "$p[0] $p[1]", $q)) . '" stroke-width="' . ($grand ? 4 : 2.5) . '"/>';
    foreach ($secteurs as $i => $e) { $n = count($secteurs); $m = count($q) - 1; $de = (int) round($i * $m / $n); $a = (int) round(($i + 1) * $m / $n); $s .= '<path class="' . ($e <= 0 ? 'gagne' : 'perd') . '" stroke-width="6" d="M' . implode('L', array_map(fn($p) => "$p[0] $p[1]", array_slice($q, $de, $a - $de + 1))) . '"/>'; }
    if ($grand) $s .= '<circle class="depart" cx="' . $q[0][0] . '" cy="' . $q[0][1] . '" r="7"/><circle class="arrivee" cx="' . end($q)[0] . '" cy="' . end($q)[1] . '" r="7"/>';
    return $s . '</svg>';
}
function page(string $titre, string $corps, ?array $moi = null): void
{
    $nav = $moi ? '<nav><a href="index.php">Rallyes</a><a href="' . lien('classements') . '">Classements</a><a href="' . lien('championnats') . '">Championnats</a><a href="' . lien('voitures') . '">Voitures</a><a href="' . LAUNCHER . '">Launcher</a>' . (equipe($moi) ? '<a href="' . lien('gestion') . '">Gestion' . (($n = (int) un("SELECT COUNT(*) AS n FROM championnats WHERE etat = 'attente'")['n']) ? " ($n)" : '') . '</a>' : '') . '<a href="' . lien('compte') . '">' . h($moi['pseudo']) . '</a></nav>' : (config('prive') ? '' : '<nav><a href="index.php">Rallyes</a><a href="' . lien('classements') . '">Classements</a><a href="' . lien('championnats') . '">Championnats</a><a href="' . lien('voitures') . '">Voitures</a><a href="' . LAUNCHER . '">Launcher</a></nav>') . '<a class="bouton" href="' . lien('steam') . '">Se connecter avec Steam</a>';
    $dit = $_SESSION['dit'] ?? ''; unset($_SESSION['dit']);
    echo '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($titre) . ' · ' . h(config('nom')) . '</title><link rel="icon" href="icone.svg"><link rel="stylesheet" href="style.css"></head><body><header><a class="nom" href="index.php">' . h(config('nom')) . '</a>' . $nav . '</header>'
        . ($dit !== '' ? '<p class="dit" role="status">' . h($dit) . '</p>' : '') . '<main>' . $corps . '</main><footer>Site non officiel, sans lien avec Assetto Corsa Rally. Cartes : © les contributeurs OpenStreetMap et IGN. <a href="' . PROJET . '">Le projet sur GitHub</a>. Spéciales : Made with <a href="https://github.com/icq4ever/ACRMapGenerator">ACR Map Generator</a>, données ouvertes citées dans le CREDITS.md de chacune.</footer></body></html>';
    exit;
}
function champ(string $nom, string $titre, string $type = 'text', string $auto = 'off'): string { return '<label>' . h($titre) . '<input name="' . $nom . '" type="' . $type . '" required autocomplete="' . $auto . '"></label>'; }
function formulaire(string $faire, string $champs, string $texte): string { return '<form method="post" action="index.php"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="' . $faire . '">' . $champs . '<button class="bouton">' . h($texte) . '</button></form>'; }
function ecart(int $ms): string { return ($ms < 0 ? '−' : '+') . (abs($ms) >= 60000 ? temps(abs($ms)) : number_format(abs($ms) / 1000, 3, '.', '')); }
function etoiles(float $n): string { return '<span class="etoiles" aria-label="' . h(number_format($n, 1, ',', '')) . ' sur 5">' . str_repeat('★', (int) round($n)) . '<i>' . str_repeat('★', 5 - (int) round($n)) . '</i></span>'; }
function case_pseudo(array $t, string $faire, string $texte): string { return formulaire($faire, '<input type="hidden" name="id" value="' . (int) $t['id'] . '"><input type="hidden" name="vers" value="' . h(lien('gerer', ['id' => $t['id']])) . '">' . champ('pseudo', 'Tapez « ' . $t['pseudo'] . ' » pour confirmer'), $texte); }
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
        if (!$moi || $moi['banni'] || !$moi['steam']) { $_SESSION = ['garde' => $_SESSION['garde'], 'dit' => $moi && $moi['banni'] ? 'Ce compte a été banni de ce site.' : 'Reconnectez-vous.']; $moi = null; }
    }
    // le lien d'invitation porte le code : plus rien à taper
    if (is_string($_GET['i'] ?? null) && !$moi) $_SESSION['invitation'] = texte($_GET['i'], 100);
    $p = is_string($_GET['p'] ?? null) ? $_GET['p'] : 'rallyes'; $chef = $moi && $moi['admin']; $equipe = equipe($moi);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($p === 'morceau') vo_morceau($moi);
        if (!$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new Refus('Envoi trop lourd pour cet hébergeur (' . ini_get('post_max_size') . ' au plus).');
        if (!hash_equals($_SESSION['garde'], is_string($_POST['garde'] ?? null) ? $_POST['garde'] : '')) throw new Refus('Page expirée : recommencez.');
        $faire = (string) ($_POST['faire'] ?? ''); $id = (int) ($_POST['id'] ?? 0);
        if ($faire === 'sortir') { $_SESSION = []; session_destroy(); aller('index.php'); }
        if ($faire === 'steaminscrire' && isset($_SESSION['steam'])) {
            $c = creer_compte($_SESSION['steam'], nom_steam($_SESSION['steam']), $_POST['invitation'] ?? ''); ouvrir($c); if ($c['admin']) $_SESSION['dit'] = 'Premier compte du site : vous en êtes l\'administrateur.'; aller(suite());
        }
        if (!$moi) aller(lien('entrer'));
        $mon = (int) $moi['id'];
        if ($x = ch_action($faire, $id, $moi)) { $_SESSION['dit'] = $x[0]; aller($x[1]); }
        if ($x = vo_action($faire, $id, $moi)) { $_SESSION['dit'] = $x[0]; aller($x[1]); }
        $dit = '';
        switch ($faire) {
            case 'lier': if (q('UPDATE liens SET compte = ? WHERE code = ? AND compte IS NULL AND cree > ?', [$mon, strtoupper(texte($_POST['code'] ?? '', 8)), time() - 900])->rowCount() !== 1) throw new Refus('Ce code a expiré ou a déjà servi : recommencez depuis le launcher.'); $_SESSION['dit'] = 'C\'est fait : vous pouvez revenir au launcher.'; aller('index.php');
            case 'reunir': $c = ancien_compte($_POST['pseudo'] ?? '', $_POST['passe'] ?? '');
                reunir_comptes($c, $moi); ouvrir(un('SELECT * FROM comptes WHERE id = ?', [$c['id']])); $dit = 'Vos deux comptes n\'en font plus qu\'un. Vous y entrez avec Steam.'; break;
            case 'couper': q('DELETE FROM jetons WHERE id = ? AND compte = ?', [$id, $mon]); $dit = 'Ce PC ne peut plus rien envoyer.'; break;
            case 'chrono': $r = $equipe ? q('DELETE FROM chronos WHERE id = ?', [$id]) : q('DELETE FROM chronos WHERE id = ? AND compte = ?', [$id, $mon]); $dit = $r->rowCount() ? 'Temps supprimé.' : ''; break;
            case 'signaler': limite('signaler' . $mon, 20, 86400, 'Trop de signalements aujourd\'hui.'); q('UPDATE chronos SET signale = signale + 1 WHERE id = ?', [$id]); $dit = "Temps signalé à l'équipe du site."; break;
            case 'garder': if ($equipe) q('UPDATE chronos SET signale = 0 WHERE id = ?', [$id]); $dit = 'Signalement retiré.'; break;
            case 'rallye': $r = un('SELECT * FROM rallyes WHERE id = ?', [$id]); if ($r && ($equipe || (int) $r['compte'] === $mon)) { retirer_rallye($r); $dit = 'Rallye retiré du site.'; } break;
            case 'fiche': case 'note':
                $o = un('SELECT * FROM routes WHERE id = ?', [$id]); $r = $o ? rallye_de($o['piste']) : null; if (!$r) throw new Refus("Cette spéciale n'est plus en ligne."); $_POST['vers'] = 'index.php?p=route&id=' . $id;
                if ($faire === 'note') {
                    if ((int) $r['compte'] === $mon) throw new Refus('On ne note pas sa propre spéciale.'); $n = (int) ($_POST['note'] ?? 0); if ($n < 1 || $n > 5) throw new Refus('Une note va de 1 à 5.');
                    q('DELETE FROM notes WHERE rallye = ? AND nom = ? AND compte = ?', [$r['id'], $o['nom'], $mon]); q('INSERT INTO notes (rallye, nom, compte, note) VALUES (?,?,?,?)', [$r['id'], $o['nom'], $mon, $n]); $dit = 'Merci pour votre note.'; break;
                }
                if ((int) $r['compte'] !== $mon && !$equipe) throw new Refus("Seul l'auteur peut modifier cette page.");
                $f = un('SELECT * FROM fiches WHERE rallye = ? AND nom = ?', [$r['id'], $o['nom']]); $photo = $f['photo'] ?? ''; $avant = $photo;
                if (!empty($_POST['sans'])) $photo = '';
                if (function_exists('imagejpeg') && ($_FILES['photo']['error'] ?? 4) !== UPLOAD_ERR_NO_FILE) { limite('photo' . $mon, 40, 86400, 'Trop de photos aujourd\'hui.'); $photo = ranger_photo($_FILES['photo']); }
                $mot = mb_substr(trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($_POST['mot'] ?? null) ? $_POST['mot'] : ''))), 0, 1000);
                if ($f) q('UPDATE fiches SET mot = ?, photo = ?, maj = ? WHERE id = ?', [$mot, $photo, time(), $f['id']]); else q('INSERT INTO fiches (rallye, nom, mot, photo, maj) VALUES (?,?,?,?,?)', [$r['id'], $o['nom'], $mot, $photo, time()]);
                if ($avant !== '' && $avant !== $photo) @unlink(chemin_photo($avant)); $dit = 'Page enregistrée.'; break;
            case 'partage': $x = cible($moi, $id, 1); $oui = !empty($_POST['oui']); q('UPDATE comptes SET partage = ? WHERE id = ?', [$oui ? 1 : 0, $id]); $dit = $x['pseudo'] . ($oui ? ' peut partager des rallyes et des voitures.' : ' ne peut plus partager. Ce qui est déjà en ligne y reste.'); break;
            case 'bannir': $x = cible($moi, $id, 1); $oui = !empty($_POST['oui']); q('UPDATE comptes SET banni = ? WHERE id = ?', [$oui ? 1 : 0, $id]); $dit = $x['pseudo'] . ($oui ? ' est banni.' : " n'est plus banni."); break;
            case 'role': $x = cible($moi, $id, 2); $r = $_POST['role'] ?? ''; if (!in_array($r, ['membre', 'modo', 'admin'], true)) throw new Refus('Rôle inconnu.');
                if ($x['banni'] && $r !== 'membre') throw new Refus("Ce compte est banni : réactivez-le d'abord."); if (!$x['steam'] && $r !== 'membre') throw new Refus("Ce compte n'est pas encore relié à Steam.");
                q('UPDATE comptes SET admin = ?, modo = ? WHERE id = ?', [$r === 'admin' ? 1 : 0, $r === 'modo' ? 1 : 0, $id]); $dit = $x['pseudo'] . ' : ' . mb_strtolower(role(un('SELECT * FROM comptes WHERE id = ?', [$id]))) . '.'; break;
            case 'zero': $x = cible($moi, $id, 2); if (cle_pseudo(texte($_POST['pseudo'] ?? '', 60)) !== $x['cle']) throw new Refus('Tapez son pseudo exactement pour confirmer.'); $n = q('DELETE FROM chronos WHERE compte = ?', [$id])->rowCount(); $dit = 'Statistiques de ' . $x['pseudo'] . " remises à zéro : $n temps effacé" . ($n > 1 ? 's' : '') . '.'; break;
            case 'supprimer': $x = cible($moi, $id, 2); if (cle_pseudo(texte($_POST['pseudo'] ?? '', 60)) !== $x['cle']) throw new Refus('Tapez son pseudo exactement pour confirmer.'); supprimer_compte($id); $_SESSION['dit'] = 'Le compte de ' . $x['pseudo'] . ' est supprimé.'; aller(lien('gestion'));
            case 'effacer': if ($chef && (int) un('SELECT COUNT(*) AS n FROM comptes')['n'] > 1 && (int) un('SELECT COUNT(*) AS n FROM comptes WHERE admin = 1 AND banni = 0')['n'] < 2) throw new Refus('Vous êtes le seul administrateur : nommez-en un autre avant de partir, sinon plus personne ne pourrait tenir le site.'); if (cle_pseudo(texte($_POST['ancien'] ?? '', 60)) !== $moi['cle']) throw new Refus('Tapez votre pseudo exactement pour confirmer.'); supprimer_compte($mon); $_SESSION = ['garde' => bin2hex(random_bytes(16)), 'dit' => 'Votre compte et tout ce que vous aviez envoyé sont effacés.']; aller('index.php');
        }
        $_SESSION['dit'] = $dit; $vers = (string) ($_POST['vers'] ?? ''); aller(preg_match('/^index\.php\?p=(route|compte|gestion|gerer)(&(id|voiture)=[A-Za-z0-9_]*)*$/D', $vers) ? $vers : lien('compte'));
    }

    if ($p === 'steam') aller(steam_depart());
    if ($p === 'retour') {
        $st = steam_retour(); retenir_adresse();
        $c = un('SELECT * FROM comptes WHERE steam = ?', [$st]); if ($c && $c['banni']) throw new Refus('Ce compte a été banni de ce site.');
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
        foreach ($l as $g) { $ms = array_map('intval', array_column($g, 'ms')); $top = $g[array_search(min($ms), $ms, true)]['id']; $rg = 0; $i = 0; foreach ($rangs[(int) $g[0]['route']] as $x) { if ($x['voiture'] !== $g[0]['voiture']) continue; $i++; if ((int) $x['compte'] === (int) $q['id']) $rg = $i; }
            $c .= '<tr><td><a href="' . lien('route', ['id' => $g[0]['route'], 'voiture' => $g[0]['voiture']]) . '">' . h($g[0]['nom']) . '</a>' . ($g[0]['variante'] !== 'Complète' ? ' (' . h($g[0]['variante']) . ')' : '') . ($g[0]['numero'] > 1 ? ', version ' . (int) $g[0]['numero'] : '') . '<small>' . h($g[0]['voiturenom']) . '</small></td><td>' . courbe($ms) . '</td><td class="doux">' . count($g) . ' temps' . (min($ms) < $ms[0] ? '<small>' . number_format(($ms[0] - min($ms)) / 1000, 3, ',', '') . ' s gagnées depuis le premier</small>' : '') . '</td><td class="ms"><a href="' . lien('chrono', ['id' => $top]) . '">' . temps(min($ms)) . '</a>' . ($rg ? '<small>' . ($rg === 1 ? '1er' : $rg . 'e') . ' avec cette voiture</small>' : '') . '</td></tr>'; }
        page($q['pseudo'], $c . '</table></div>', $moi);
    }
    if ($p === 'chrono') {
        $t = un('SELECT c.*, p.pseudo FROM chronos c JOIN comptes p ON p.id = c.compte AND p.banni = 0 WHERE c.id = ?', [(int) ($_GET['id'] ?? 0)]); if (!$t) throw new Refus("Ce temps n'est plus sur le site.");
        $o = un('SELECT * FROM routes WHERE id = ?', [$t['route']]); $tout = classement((int) $o['id']); $rg = 0; $rv = 0; $nv = 0; $ref = null; $a = $t['passages'] ? json_decode($t['passages'], true) : null;
        foreach ($tout as $i => $x) { $lui = (int) $x['id'] === (int) $t['id']; if ($lui) $rg = $i + 1; if ($x['voiture'] === $t['voiture']) { $nv++; if ($lui) $rv = $nv; } if (!$ref && !$lui && $x['passages']) $ref = $x; }
        $place = fn(int $n): string => $n === 1 ? '1er' : $n . 'e'; $brut = (int) $t['ms'] - (int) $t['penalite'];
        $temps = ['clear' => 'Ciel clair', 'lightClouds' => 'Quelques nuages', 'heavyClouds' => 'Très nuageux', 'lightFog' => 'Brume', 'heavyFog' => 'Brouillard', 'lightRain' => 'Pluie fine', 'heavyRain' => 'Forte pluie', 'storm' => 'Orage', 'lightSnow' => 'Neige légère', 'heavySnow' => 'Forte neige', 'blizzard' => 'Blizzard'][$t['meteo']] ?? '';
        $c = '<p><a href="' . lien('route', ['id' => $o['id']]) . '">Classement de cette spéciale</a></p><h1>' . temps((int) $t['ms']) . '</h1><p><b><a href="' . lien('pilote', ['id' => $t['compte']]) . '">' . h($t['pseudo']) . '</a></b>, ' . h($t['voiturenom']) . '<br><span class="doux">' . h($o['nom']) . ($o['variante'] !== 'Complète' ? ' (' . h($o['variante']) . ')' : '') . ', ' . km($o['km']) . '</span></p>';
        $c .= '<dl class="chiffres"><div><dt>Au chronomètre</dt><dd>' . temps($brut) . '</dd></div><div><dt>Pénalités</dt><dd' . ($t['penalite'] > 0 ? ' class="perd"' : '') . '>' . ($t['penalite'] === null ? '?' : ($t['penalite'] > 0 ? '+' . number_format($t['penalite'] / 1000, 1, ',', '') . ' s' : 'Aucune')) . '</dd></div><div><dt>Vitesse moyenne</dt><dd>' . number_format($o['km'] / ($brut / 3600000), 0, ',', ' ') . ' km/h</dd></div><div><dt>Classement</dt><dd>' . ($rg ? $place($rg) . ' sur ' . count($tout) : 'Battu') . '</dd></div></dl>'
            . '<p class="doux">Fait le ' . date('d/m/Y \à H\hi', (int) strtotime($t['fait'])) . '. ' . ($temps !== '' ? $temps . ', ' . ($t['humidite'] > 0 ? 'route humide à ' . round($t['humidite'] * 100) . ' %' : 'route sèche') . '. ' : '') . ($t['remises'] ? (int) $t['remises'] . ' remise' . ($t['remises'] > 1 ? 's' : '') . ' en piste. ' : '') . ($rg ? ($nv > 1 ? $place($rv) . ' avec cette voiture.' : '') : 'Ce pilote a fait mieux depuis avec cette voiture.') . '</p>';
        if ($t['penalite'] === null) $c .= '<p class="note">Pénalités non connues : launcher trop ancien, ou jeu fermé avant de les enregistrer. Ce temps est peut-être trop beau.</p>';
        if (!$a) page($o['nom'], $c . '<p class="doux">Ce temps est arrivé sans ses temps intermédiaires.</p>', $moi);
        // les secteurs, au chronomètre : le jeu ne dit pas où une pénalité a été prise
        $n = nb_secteurs((float) $o['km']); $coupe = function (array $p) use ($n): array { $l = []; for ($i = 0; $i < $n; $i++) $l[] = (int) round(a_la($p, ($i + 1) / $n)) - (int) round(a_la($p, $i / $n)); return $l; };
        $s = $coupe($a); $b = $ref ? $coupe(json_decode($ref['passages'], true)) : []; $record = $s; $qui = array_fill(0, $n, $t); $nr = 1;
        foreach ($tout as $x) if ($x['passages'] && (int) $x['id'] !== (int) $t['id']) { $nr++; foreach ($coupe(json_decode($x['passages'], true)) as $i => $v) if ($v < $record[$i]) { $record[$i] = $v; $qui[$i] = $x; } }
        $e = []; foreach ($b as $i => $v) $e[] = $s[$i] - $v; $face = $ref ? h($ref['pseudo']) . ((int) $ref['compte'] === (int) $t['compte'] ? ', ' . h($ref['voiturenom']) : '') : ''; $c .= '<div class="plan">' . trace(json_decode($o['trace'], true), 900, 260, true, $e) . '</div>';
        if ($ref) $c .= '<p class="legende"><span class="gagne">Plus rapide que ' . $face . '</span><span class="perd">Plus lent</span></p>';
        $c .= '<h2>Temps intermédiaires</h2><div class="large"><table><tr><th>Secteur</th><th class="ms">Temps</th><th class="ms">Depuis le départ</th><th class="ms">Vitesse moyenne</th>' . ($ref ? '<th class="ms">Face à ' . $face . '</th>' : '') . ($nr > 1 ? '<th class="ms">Meilleur secteur</th>' : '') . '</tr>'; $cumul = 0;
        foreach ($s as $i => $v) { $cumul += $v; $lui = $qui[$i] === $t; $c .= '<tr><td class="n">' . ($i + 1) . '</td><td class="ms">' . temps($v) . '</td><td class="ms">' . temps($cumul) . '</td><td class="ms">' . ($v ? number_format($o['km'] / $n / ($v / 3600000), 0, ',', ' ') . ' km/h' : '') . '</td>' . ($ref ? '<td class="ms ' . ($e[$i] <= 0 ? 'gagne' : 'perd') . '">' . ecart($e[$i]) . '</td>' : '') . ($nr > 1 ? '<td class="ms' . ($lui ? ' gagne' : '') . '">' . ($lui ? 'C\'est lui' : temps($record[$i]) . '<small>' . h($qui[$i]['pseudo']) . '</small>') . '</td>' : '') . '</tr>'; }
        if ($t['penalite'] > 0) $c .= '<tr><td colspan="2">Pénalités</td><td class="ms perd">+' . number_format($t['penalite'] / 1000, 1, ',', '') . ' s</td><td colspan="' . (1 + ($ref ? 1 : 0) + ($nr > 1 ? 1 : 0)) . '"></td></tr>';
        $c .= '<tr class="un"><td colspan="2">Total</td><td class="ms">' . temps((int) $t['ms']) . '</td><td colspan="' . (1 + ($ref ? 1 : 0) + ($nr > 1 ? 1 : 0)) . '"></td></tr></table></div>' . ($t['penalite'] > 0 ? '<p class="doux">Le jeu ne garde que le total des pénalités : il ne dit pas dans quel secteur elles ont été prises.</p>' : '');
        page(temps((int) $t['ms']), $c . ($ref ? '<p><a class="bouton discret" href="' . lien('comparer', ['a' => $t['id'], 'b' => $ref['id']]) . '">Comparer en détail avec ' . $face . '</a></p>' : ''), $moi);
    }
    if ($p === 'comparer') {
        $t = []; foreach (['a', 'b'] as $k) $t[$k] = un('SELECT c.*, p.pseudo FROM chronos c JOIN comptes p ON p.id = c.compte AND p.banni = 0 WHERE c.id = ?', [(int) ($_GET[$k] ?? 0)]);
        if (!$t['a'] || !$t['b'] || $t['a']['route'] !== $t['b']['route'] || !$t['a']['passages'] || !$t['b']['passages']) throw new Refus('Ces deux temps ne se comparent pas.');
        $o = un('SELECT * FROM routes WHERE id = ?', [$t['a']['route']]); $a = json_decode($t['a']['passages'], true); $b = json_decode($t['b']['passages'], true); $n = nb_secteurs((float) $o['km']); $s = []; $lignes = '';
        for ($i = 0; $i < $n; $i++) { $x = (int) round(a_la($a, ($i + 1) / $n)) - (int) round(a_la($a, $i / $n)); $y = (int) round(a_la($b, ($i + 1) / $n)) - (int) round(a_la($b, $i / $n)); $s[] = $x - $y; $lignes .= '<tr><td class="n">' . ($i + 1) . '</td><td class="ms">' . temps($x) . '</td><td class="ms">' . temps($y) . '</td><td class="ms ' . ($x <= $y ? 'gagne' : 'perd') . '">' . ecart($x - $y) . '</td></tr>'; }
        $e = []; for ($i = 0; $i <= 60; $i++) $e[] = $a[$i] - $b[$i]; $haut = max(500, max(array_map('abs', $e))); $pts = implode('L', array_map(fn($i) => round($i * 15, 1) . ' ' . round(80 + $e[$i] / $haut * 70, 1), range(0, 60)));
        page('Comparer', '<h1>' . h($t['a']['pseudo']) . ' face à ' . h($t['b']['pseudo']) . '</h1><p class="doux"><a href="' . lien('route', ['id' => $o['id']]) . '">' . h($o['nom']) . '</a>, ' . h($t['a']['voiturenom']) . ' et ' . h($t['b']['voiturenom']) . '</p><div class="plan">' . trace(json_decode($o['trace'], true), 900, 260, true, $s) . '</div><p class="legende"><span class="gagne">' . h($t['a']['pseudo']) . ' gagne du temps</span><span class="perd">' . h($t['a']['pseudo']) . ' en perd</span></p>'
            . '<h2>Par secteur</h2><table><tr><th></th><th class="ms">' . h($t['a']['pseudo']) . '</th><th class="ms">' . h($t['b']['pseudo']) . '</th><th class="ms">Écart</th></tr>' . $lignes . ($t['a']['penalite'] || $t['b']['penalite'] ? '<tr><td></td><td class="ms">' . temps((int) $t['a']['penalite']) . '</td><td class="ms">' . temps((int) $t['b']['penalite']) . '</td><td class="doux">Pénalités</td></tr>' : '') . '<tr class="un"><td></td><td class="ms">' . temps((int) $t['a']['ms']) . '</td><td class="ms">' . temps((int) $t['b']['ms']) . '</td><td class="ms">' . ecart($t['a']['ms'] - $t['b']['ms']) . '</td></tr></table>'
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
        else { $c .= '<div class="large"><table>'; foreach ($l as $i => $t) $c .= '<tr' . ($i ? '' : ' class="un"') . '><td class="n">' . ($i + 1) . '</td><td><b><a href="' . lien('pilote', ['id' => $t['compte']]) . '">' . h($t['pseudo']) . '</a></b><small>' . h($t['voiturenom']) . '</small></td><td class="ms"><a href="' . lien('chrono', ['id' => $t['id']]) . '">' . temps((int) $t['ms']) . '</a>' . ($i ? '<small>+' . ($t['ms'] - $l[0]['ms'] >= 60000 ? temps($t['ms'] - $l[0]['ms']) : number_format(($t['ms'] - $l[0]['ms']) / 1000, 3, '.', '')) . '</small>' : '') . dont_penalite($t) . '</td><td class="doux">' . jour($t['fait']) . ($t['remises'] ? '<small>' . (int) $t['remises'] . ' remise' . ($t['remises'] > 1 ? 's' : '') . ' en piste</small>' : '') . '</td><td class="fin">' . ($repere && $t['passages'] && $t['id'] !== $repere['id'] ? '<a class="lien" href="' . lien('comparer', $face ? ['a' => $repere['id'], 'b' => $t['id']] : ['a' => $t['id'], 'b' => $repere['id']]) . '">Comparer</a>' : '') . ($moi ? ($equipe || $t['compte'] === $moi['id'] ? bouton('chrono', 'Supprimer', ['id' => $t['id'], 'vers' => $ici]) : bouton('signaler', 'Signaler', ['id' => $t['id'], 'vers' => $ici])) : '') . '</td></tr>'; $c .= '</table></div>'; }
        if ($ra) {
            $hist = tous("SELECT * FROM versions WHERE rallye = ? AND version > 1 AND quoi <> '' ORDER BY version DESC LIMIT 20", [$ra['id']]); if ($hist) { $c .= '<h2>Ce qui a changé</h2><ul class="versions">'; foreach ($hist as $x) $c .= '<li><b>Version ' . (int) $x['version'] . '</b> ' . h($x['quoi']) . ' <span class="doux">' . jour($x['quand']) . '</span></li>'; $c .= '</ul>'; }
            if ($moi && ($equipe || (int) $ra['compte'] === (int) $moi['id'])) $c .= '<details class="modifier"><summary>Modifier cette page</summary><form method="post" action="index.php" enctype="multipart/form-data"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="fiche"><input type="hidden" name="id" value="' . (int) $o['id'] . '"><label>Votre mot aux pilotes<textarea name="mot" rows="5" maxlength="1000">' . h($fi['mot'] ?? '') . '</textarea></label>'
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
    if (($p === 'gestion' || $p === 'gerer') && !$equipe) throw new Refus("Cette page est réservée à l'équipe du site.");
    if ($p === 'gestion') {
        $s = tous('SELECT c.*, p.pseudo, o.nom AS speciale FROM chronos c JOIN comptes p ON p.id = c.compte JOIN routes o ON o.id = c.route WHERE c.signale > 0 ORDER BY c.signale DESC LIMIT 100');
        $at = tous("SELECT c.id, c.nom, p.pseudo FROM championnats c LEFT JOIN comptes p ON p.id = c.compte WHERE c.etat = 'attente' ORDER BY c.id"); $c = '<h1>Gestion</h1>'; if ($at) { $c .= '<h2>Championnats à accepter</h2><table>'; foreach ($at as $t) $c .= '<tr><td><b><a href="' . lien('championnat', ['id' => $t['id']]) . '">' . h($t['nom']) . '</a></b><small>Proposé par ' . h($t['pseudo']) . '</small></td><td class="fin"><a class="lien" href="' . lien('championnat', ['id' => $t['id']]) . '">Voir et répondre</a></td></tr>'; $c .= '</table>'; }
        $c .= ($s ? '<h2>Temps signalés</h2><div class="large"><table>' : '');
        foreach ($s as $t) $c .= '<tr><td><b>' . h($t['pseudo']) . '</b><small>' . h($t['speciale']) . ', ' . h($t['voiturenom']) . '</small></td><td class="ms"><a href="' . lien('chrono', ['id' => $t['id']]) . '">' . temps((int) $t['ms']) . '</a></td><td class="fin">' . bouton('garder', 'Garder', ['id' => $t['id'], 'vers' => lien('gestion')]) . bouton('chrono', 'Supprimer', ['id' => $t['id'], 'vers' => lien('gestion')]) . '</td></tr>'; $c .= $s ? '</table></div>' : '';
        $cherche = texte($_GET['cherche'] ?? '', 24); $n = (int) un('SELECT COUNT(*) AS n FROM comptes')['n'];
        $l = tous('SELECT * FROM comptes' . ($cherche !== '' ? " WHERE cle LIKE ? ESCAPE '!'" : '') . ' ORDER BY admin DESC, modo DESC, cree DESC, id DESC LIMIT 200', $cherche !== '' ? ['%' . strtr(cle_pseudo($cherche), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'] : []);
        $c .= '<h2>Membres (' . $n . ')</h2><p class="doux">Un nouveau membre peut télécharger et rouler, mais pas partager de spéciales ni de zips de voitures tant que vous ne l\'autorisez pas.</p>';
        if ($n > 10 || $cherche !== '') $c .= '<form method="get" action="index.php" class="rang"><input type="hidden" name="p" value="gestion"><label>Chercher un pseudo<input name="cherche" value="' . h($cherche) . '" maxlength="24"></label><button>Chercher</button></form>';
        $c .= $l ? '<div class="large"><table>' : '<p class="doux">Aucun membre de ce nom.</p>';
        foreach ($l as $t) { $k = pouvoir($moi, $t); $etat = $t['banni'] ? '<span class="perd">Banni</span>' : (peut_partager($t) ? '<span class="gagne">Peut partager</span>' : 'Ne partage pas');
            $c .= '<tr><td><b><a href="' . lien('gerer', ['id' => $t['id']]) . '">' . h($t['pseudo']) . '</a></b><small>' . role($t) . ', inscrit le ' . jour($t['cree']) . '</small></td><td class="doux">' . $etat . '</td><td class="fin">' . ($k && !$t['banni'] && !equipe($t) ? bouton('partage', $t['partage'] ? 'Retirer le partage' : 'Autoriser le partage', ['id' => $t['id'], 'oui' => $t['partage'] ? '' : 1, 'vers' => lien('gestion')]) : '') . ($k ? '<a class="lien" href="' . lien('gerer', ['id' => $t['id']]) . '">Gérer</a>' : '') . '</td></tr>'; }
        page('Gestion', $c . ($l ? '</table></div>' : '') . (count($l) === 200 ? '<p class="doux">Seuls les 200 premiers sont montrés : cherchez par pseudo.</p>' : ''), $moi);
    }
    if ($p === 'gerer') {
        $t = un('SELECT * FROM comptes WHERE id = ?', [(int) ($_GET['id'] ?? 0)]); if (!$t) throw new Refus("Ce membre n'est plus sur le site."); $k = pouvoir($moi, $t); $id = (int) $t['id']; $v = ['id' => $id, 'vers' => lien('gerer', ['id' => $id])];
        $n = (int) un('SELECT COUNT(*) AS n FROM chronos WHERE compte = ?', [$id])['n']; $r = tous("SELECT * FROM rallyes WHERE compte = ? AND fichier <> '' ORDER BY maj DESC", [$id]); $vu = (int) (un('SELECT MAX(vu) AS n FROM jetons WHERE compte = ?', [$id])['n'] ?? 0);
        $c = '<p><a href="' . lien('gestion') . '">Tous les membres</a></p><h1>' . h($t['pseudo']) . '</h1><p class="doux">' . role($t) . ($t['banni'] ? ', <span class="perd">banni</span>' : '') . ', inscrit le ' . jour($t['cree']) . ($vu ? ', launcher vu le ' . jour($vu) : '') . '. ' . $n . ' temps, ' . count($r) . ' rallye' . (count($r) > 1 ? 's' : '') . ' en ligne.</p>'
            . (!$t['banni'] ? '<p><a href="' . lien('pilote', ['id' => $id]) . '">Ses statistiques</a></p>' : '');
        if (!$k) $c .= '<p class="note">' . ($id === (int) $moi['id'] ? 'C\'est vous. Votre compte se règle dans <a href="' . lien('compte') . '">votre page</a>.' : ($id === fondateur() ? 'C\'est le premier administrateur du site : personne d\'autre ne peut changer son compte.' : 'Seul un administrateur peut changer ce compte.')) . '</p>';
        else {
            $c .= '<h2>Partage de rallyes et de voitures</h2>' . (equipe($t) ? '<p>Toujours permis à l\'équipe du site.</p>' : '<p>' . ($t['partage'] ? 'Autorisé. ' : 'Pas autorisé. ') . bouton('partage', $t['partage'] ? 'Retirer ce droit' : 'Autoriser', $v + ['oui' => $t['partage'] ? '' : 1], $t['partage'] ? '' : 'bouton') . '</p>');
            if ($k === 2 && !$t['banni'] && $t['steam']) { $c .= '<h2>Rôle</h2><form method="post" action="index.php" class="roles"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="role"><input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="vers" value="' . h($v['vers']) . '">'; $est = $t['admin'] ? 'admin' : ($t['modo'] ? 'modo' : 'membre');
                foreach (['membre' => ['Simple membre', 'Télécharge, roule, et partage si vous l\'autorisez.'], 'modo' => ['Modérateur', 'Autorise le partage, bannit les membres, retire des temps et des rallyes.'], 'admin' => ['Administrateur', 'Comme vous : il change aussi les rôles, remet à zéro et supprime des comptes.']] as $x => [$nom, $quoi]) $c .= '<label class="coche"><input type="radio" name="role" value="' . $x . '"' . ($x === $est ? ' checked' : '') . '> <b>' . $nom . '</b><small>' . h($quoi) . '</small></label>';
                $c .= '<button>Changer son rôle</button></form>'; }
            $c .= '<h2>' . ($t['banni'] ? 'Banni' : 'Bannir') . '</h2><p>' . ($t['banni'] ? 'Il ne peut plus entrer ni rien envoyer. Ses temps et ses rallyes sont cachés, pas effacés.' : 'Il ne pourra plus entrer ni rien envoyer, même avec l\'invitation. Ses temps et ses rallyes seront cachés ; ils reviennent si vous le réactivez.') . '</p><p>' . bouton('bannir', $t['banni'] ? 'Réactiver' : 'Bannir', $v + ['oui' => $t['banni'] ? '' : 1], $t['banni'] ? '' : 'danger') . '</p>';
        }
        if ($r) { $c .= '<h2>Ses rallyes en ligne</h2><table>'; foreach ($r as $x) $c .= '<tr><td>' . h($x['nom']) . '<small>Version ' . (int) $x['version'] . ', ' . jour($x['maj']) . ', ' . octets((int) $x['octets']) . '</small></td><td class="fin">' . bouton('rallye', 'Retirer du site', ['id' => $x['id'], 'vers' => $v['vers']]) . '</td></tr>'; $c .= '</table>'; }
        if ($k === 2) $c .= '<h2>Sans retour possible</h2><details><summary>Remettre ses statistiques à zéro</summary><p>Efface du site ses ' . $n . ' temps, dans tous les classements. Son compte et ses rallyes restent. Les temps gardés sur son PC ne bougent pas.</p>' . case_pseudo($t, 'zero', 'Remettre à zéro') . '</details>'
            . '<details><summary>Supprimer son compte</summary><p>Efface son compte, ses temps, ses rallyes et ses zips de voitures. Avec l\'invitation, il pourra se réinscrire : pour l\'en empêcher, bannissez-le sans supprimer son compte.</p>' . case_pseudo($t, 'supprimer', 'Supprimer définitivement') . '</details>';
        page($t['pseudo'], $c, $moi);
    }
    if ($p === 'voitures') vo_liste_page($moi);
    if ($p === 'auto') vo_page((int) ($_GET['id'] ?? 0), $moi);
    if ($p === 'autozip') vo_telecharger((int) ($_GET['id'] ?? 0));
    if ($p === 'autophoto') vo_photo((int) ($_GET['id'] ?? 0));
    if ($p === 'partager') { if (!$moi) aller(lien('entrer')); vo_partager_page($moi); }
    if ($p === 'championnats') ch_liste_page($moi);
    if ($p === 'championnat') ch_page((int) ($_GET['id'] ?? 0), $moi);
    if ($p === 'chgerer') { if (!$moi) aller(lien('entrer')); ch_gerer_page((int) ($_GET['id'] ?? 0), $moi); }
    if ($p === 'compte' && $moi) {
        $c = '<h1>' . h($moi['pseudo']) . '</h1><p><a href="' . lien('pilote', ['id' => $moi['id']]) . '">Mes statistiques</a></p><p class="doux">' . role($moi) . '. ' . (peut_partager($moi) ? 'Vous pouvez partager des rallyes et des voitures.' : 'Vous ne pouvez pas encore partager : demandez-le à un administrateur ou à un modérateur.') . '</p>'; $mon = (int) $moi['id'];
        $j = tous('SELECT * FROM jetons WHERE compte = ? ORDER BY vu DESC', [$mon]); $c .= '<h2>PC reliés</h2>' . ($j ? '<table>' : '<p class="doux">Aucun. Dans le launcher, onglet « En ligne » : « Se connecter avec Steam ».</p>');
        foreach ($j as $t) $c .= '<tr><td>' . h($t['nom']) . '<small>Vu le ' . jour($t['vu']) . '</small></td><td class="fin">' . bouton('couper', 'Couper', ['id' => $t['id']]) . '</td></tr>'; $c .= $j ? '</table>' : '';
        $r = tous('SELECT * FROM rallyes WHERE compte = ? AND fichier <> \'\' ORDER BY maj DESC', [$mon]); $c .= '<h2>Mes rallyes en ligne</h2>' . ($r ? '<table>' : '<p class="doux">Aucun.</p>'); foreach ($r as $t) $c .= '<tr><td>' . h($t['nom']) . '<small>Version ' . (int) $t['version'] . ', ' . jour($t['maj']) . '</small></td><td class="fin">' . bouton('rallye', 'Retirer du site', ['id' => $t['id']]) . '</td></tr>'; $c .= $r ? '</table>' : '';
        if ($chef) {
            if (trim((string) config('invitation')) !== '') $c .= '<h2>Inviter vos copains</h2><p>Envoyez-leur cette adresse. Collée dans le launcher ou ouverte dans un navigateur, elle évite de taper le code :</p><p class="adresse">' . h(adresse() . '?i=' . rawurlencode(trim((string) config('invitation')))) . '</p>';
        }
        $c .= '<h2>Steam</h2><p>Vous entrez avec Steam, et votre pseudo suit celui de Steam.</p>';
        if (anciens_comptes()) $c .= '<details><summary>J\'avais un compte avec mot de passe</summary><p>Reprenez-le une fois : vos chronos et vos rallyes reviennent, et le mot de passe ne servira plus.</p>' . formulaire('reunir', champ('pseudo', 'Son pseudo', 'text', 'username') . champ('passe', 'Son mot de passe', 'password', 'current-password'), 'Reprendre ce compte') . '</details>';
        $c .= '<h2>Partir</h2><p>' . bouton('sortir', 'Se déconnecter', [], '') . '</p><details><summary>Effacer mon compte</summary><p>Vos chronos, vos rallyes et vos PC reliés disparaissent du site, sans retour possible.</p>' . formulaire('effacer', champ('ancien', 'Tapez votre pseudo pour confirmer'), 'Tout effacer définitivement') . '</details>';
        page('Mon compte', $c, $moi);
    }
    $l = rallyes(); $c = '<h1>Rallyes à télécharger</h1>';
    if (!$l) $c .= '<p class="doux">Aucun rallye pour l\'instant. Dans le launcher : En ligne, puis « Partager ».</p>';
    foreach ($l as $r) {
        $c .= '<article><header><div><h2>' . h($r['nom']) . '</h2><p class="doux">Partagé par ' . h($r['pseudo']) . ($r['version'] > 1 ? ', version ' . (int) $r['version'] . ', mise à jour le ' : ' le ') . jour($r['maj']) . '</p>' . ($r['origine'] ? '<p class="doux">D\'après « ' . h($r['origine']) . ' »' . ($r['origine_de'] ? ' de ' . h($r['origine_de']) : '') . '</p>' : '') . '<p class="doux">' . ($r['pret'] ? 'Prêt à rouler : prenez-le dans le launcher, ou déposez-y le zip.' : 'Tracé seul : à fabriquer dans le générateur.') . '</p>' . ($r['quoi'] !== '' ? '<p class="quoi">' . h($r['quoi']) . '</p>' : '') . '</div><div>' . ($equipe ? bouton('rallye', 'Retirer', ['id' => $r['id']]) : '') . '<a class="bouton" href="' . lien('zip', ['id' => $r['id']]) . '">Télécharger (' . octets((int) $r['octets']) . ')</a></div></header><ul class="routes">';
        foreach ($r['routes'] as $o) { $m = classement((int) $o['id'])[0] ?? null; $c .= '<li><a href="' . lien('route', ['id' => $o['id']]) . '">' . trace($o['trace'], 60, 46) . '<span><b>' . h($o['nom']) . '</b><small>' . h(mb_strtolower($o['variante'])) . ', ' . km($o['km']) . '</small>' . (isset($r['notes'][$o['nom']]) ? etoiles($r['notes'][$o['nom']][0]) : '') . '</span>' . ($m ? '<span class="ms">' . temps((int) $m['ms']) . '<small>' . h($m['pseudo']) . '</small></span>' : '<span class="doux">Pas de temps</span>') . '</a></li>'; }
        $c .= '</ul></article>';
    }
    page('Rallyes', $c, $moi);
} catch (Refus $e) { http_response_code(400); page('Impossible', '<div class="etroit"><h1>Impossible</h1><p>' . h($e->getMessage()) . '</p><p><a class="bouton" href="index.php">Revenir à l\'accueil</a></p></div>', $moi); }
catch (Throwable $e) { error_log('acr site : ' . $e->getMessage()); http_response_code(500); echo 'Le site a eu un problème. Réessayez plus tard.'; }
