<?php
// Les zips pour les voitures : livrées et mods, partagés depuis le site, installés avec le launcher.
declare(strict_types=1);

const VO_GENRES = ['livree' => 'Livrée', 'mod' => 'Mod'];
/** Ce qu'un mod du jeu contient, et qu'un rallye du générateur n'a pas à contenir */
const VO_JEU = ['pak', 'ucas', 'utoc'];

function vo_place(int $sauf = 0): int { return (int) un('SELECT COALESCE(SUM(octets), 0) AS n FROM autos WHERE id <> ?', [$sauf])['n'] + (int) un('SELECT COALESCE(SUM(octets), 0) AS n FROM rallyes')['n']; }
function vo_un(int $id): array { $a = un('SELECT a.*, p.pseudo FROM autos a JOIN comptes p ON p.id = a.compte WHERE a.id = ? AND p.banni = 0', [$id]); if (!$a) throw new Refus("Ce fichier n'est plus en ligne."); return $a; }
function vo_voiture(array $a): string { return $a['voiture'] === '' ? 'Nouvelle voiture, ou plusieurs' : (ch_catalogue()[$a['voiture']] ?? $a['voiture']); }
function vo_peut(array $a, ?array $moi): bool { return $moi && (equipe($moi) || (int) $a['compte'] === (int) $moi['id']); }
function vo_retirer(array $a): void { q('DELETE FROM autos WHERE id = ?', [$a['id']]); @unlink(chemin_zip($a['fichier'])); if ($a['photo'] !== '') @unlink(chemin_photo($a['photo'])); }
/** Une livrée ou un mod ? Le zip est lu, jamais décompressé. Refusé : un programme, une archive dans l'archive, un chemin qui sort du dossier */
function vo_verifier(string $f): string
{
    $z = new ZipArchive(); if ($z->open($f) !== true) throw new Refus("Ce fichier n'est pas un zip lisible.");
    try {
        if ($z->numFiles < 1 || $z->numFiles > 5000) throw new Refus('Zip refusé : vide, ou plus de 5000 fichiers.');
        $total = 0; $jeu = []; $image = false;
        for ($i = 0; $i < $z->numFiles; $i++) {
            $s = $z->statIndex($i); $n = str_replace('\\', '/', $s['name']); $total += $s['size']; if (!empty($s['encryption_method'])) throw new Refus('Zip refusé : il est protégé par un mot de passe.');
            foreach (explode('/', rtrim($n, '/')) as $m) if ($m === '' || $m === '.' || $m === '..' || preg_match('/[:*?"<>|\x00-\x1f]|[. ]$/D', $m)) throw new Refus('Zip refusé : nom de fichier anormal.');
            $x = strtolower(pathinfo($n, PATHINFO_EXTENSION));
            if (in_array($x, VO_JEU, true)) { if (substr($n, -1) !== '/') $jeu[strtolower(substr($n, 0, -strlen($x) - 1))][$x] = 1; }
            elseif (in_array($x, INTERDITS, true)) throw new Refus('Zip refusé : il contient un programme (' . basename($n) . ').');
            elseif (in_array($x, ['zip', 'rar', '7z', 'gz', 'tar', 'cab'], true)) throw new Refus('Zip refusé : il contient une autre archive (' . basename($n) . '). Mettez directement les fichiers dedans.');
            $image = $image || in_array($x, ['png', 'jpg', 'jpeg', 'dds', 'tga', 'webp', 'bmp'], true);
        }
        if ($total > 4 * taille_max()) throw new Refus('Zip refusé : trop gros une fois décompressé.');
        foreach ($jeu as $n => $x) if (!isset($x['pak']) || isset($x['ucas']) !== isset($x['utoc'])) throw new Refus('Mod incomplet : il manque un des fichiers de « ' . basename((string) $n) . ' » (.pak, .ucas, .utoc).');
        if (!$jeu && !$image) throw new Refus('Ni livrée ni mod là-dedans : il faut les images d\'une livrée, ou les fichiers .pak, .ucas et .utoc d\'un mod.');
        return $jeu ? 'mod' : 'livree';
    } finally { $z->close(); }
}
/** Le zip arrivé par morceaux pour ce formulaire, vérifié : [chemin, taille, genre] */
function vo_recu(int $compte): ?array
{
    $e = is_string($_POST['envoi'] ?? null) ? $_POST['envoi'] : ''; if ($e === '') return null; $f = preg_match('/^[0-9a-f]{32}$/D', $e) ? chemin_envoi($compte, $e) : '';
    if ($f === '' || !is_file($f)) throw new Refus('L\'envoi s\'est perdu en route : recommencez.'); clearstatcache(); $n = (int) filesize($f);
    if ($n !== (int) ($_POST['octets'] ?? 0)) { @unlink($f); throw new Refus('Le zip n\'est pas arrivé entier : recommencez.'); }
    try { return [$f, $n, vo_verifier($f)]; } catch (Refus $x) { @unlink($f); throw $x; }
}
function vo_action(string $faire, int $id, array $moi): ?array
{
    if (strncmp($faire, 'vo-', 3) !== 0) return null; $mon = (int) $moi['id']; $a = $id ? vo_un($id) : null; if ($a && !vo_peut($a, $moi)) throw new Refus('Seul son auteur peut le modifier.');
    if ($faire === 'vo-retirer' && $a) { vo_retirer($a); return ['« ' . $a['nom'] . ' » est retiré du site.', lien('voitures')]; }
    if ($faire !== 'vo-publier') throw new Refus('Demande inconnue.');
    if (!$a) exiger_partage($moi); $z = null; $photo = '';
    try {
        if (($_POST['envoi'] ?? '') !== '') { exiger_partage($moi); limite('auto' . $mon, 40, 86400, 'Trop d\'envois aujourd\'hui.'); } $z = vo_recu($mon); if (!$a && !$z) throw new Refus('Choisissez un zip.');
        $nom = texte($_POST['nom'] ?? '', 80); if (mb_strlen($nom) < 3) throw new Refus('Donnez un nom, 3 lettres au moins.');
        $v = is_string($_POST['voiture'] ?? null) ? $_POST['voiture'] : ''; if ($v !== '' && !isset(ch_catalogue()[$v])) throw new Refus('Voiture inconnue.'); $genre = $z ? $z[2] : $a['genre'];
        if ($v === '' && $genre === 'livree') throw new Refus('Une livrée va sur une voiture précise : choisissez laquelle.');
        if ($z && empty($_POST['droit'])) throw new Refus('Confirmez que vous avez le droit de partager ce fichier.');
        $mot = mb_substr(trim((string) preg_replace('/[^\P{C}\n]+/u', '', str_replace("\r", '', is_string($_POST['mot'] ?? null) ? $_POST['mot'] : ''))), 0, 1500); $auteur = texte($_POST['auteur'] ?? '', 80);
        if (!$a && (int) un('SELECT COUNT(*) AS n FROM autos WHERE compte = ?', [$mon])['n'] >= 100) throw new Refus('100 fichiers au plus par pilote : retirez-en un.');
        if ($z && vo_place($a ? $id : 0) + $z[1] > place_max()) throw new Refus('Le site est plein (' . octets(place_max()) . '). Son administrateur peut retirer des fichiers, ou augmenter « place_max » dans config.php.');
        if (function_exists('imagejpeg') && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) { limite('photo' . $mon, 40, 86400, 'Trop de photos aujourd\'hui.'); $photo = ranger_photo($_FILES['photo']); }
        $f = $a['fichier'] ?? ''; if ($z) { $f = bin2hex(random_bytes(16)); if (!rename($z[0], chemin_zip($f))) throw new RuntimeException('écriture du zip'); }
    } catch (Throwable $e) { if ($z) @unlink($z[0]); if ($photo !== '') @unlink(chemin_photo($photo)); throw $e; }
    if (!$a) { q('INSERT INTO autos (compte, nom, voiture, genre, auteur, mot, fichier, octets, photo, version, pris, cree, maj) VALUES (?,?,?,?,?,?,?,?,?,1,0,?,?)', [$mon, $nom, $v, $genre, $auteur, $mot, $f, $z[1], $photo, time(), time()]); return ['C\'est en ligne.', lien('auto', ['id' => (int) db()->lastInsertId()])]; }
    $garde = $photo !== '' ? $photo : (!empty($_POST['sans']) ? '' : $a['photo']);
    q('UPDATE autos SET nom = ?, voiture = ?, genre = ?, auteur = ?, mot = ?, fichier = ?, octets = ?, photo = ?, version = ?, maj = ? WHERE id = ?', [$nom, $v, $genre, $auteur, $mot, $f, $z ? $z[1] : $a['octets'], $garde, (int) $a['version'] + ($z ? 1 : 0), $z ? time() : $a['maj'], $id]);
    if ($z) @unlink(chemin_zip($a['fichier'])); if ($a['photo'] !== '' && $a['photo'] !== $garde) @unlink(chemin_photo($a['photo'])); return [$z ? 'Nouvelle version en ligne.' : 'Enregistré.', lien('auto', ['id' => $id])];
}
/** Un morceau du zip, envoyé par envoi.js */
function vo_morceau(?array $moi): void
{
    header('Content-Type: application/json; charset=utf-8'); $dire = function (array $d, int $code = 200): void { http_response_code($code); echo json_encode($d, JSON_UNESCAPED_UNICODE); exit; };
    try {
        if (!$moi) throw new Refus('Reconnectez-vous.'); if (!hash_equals($_SESSION['garde'], (string) ($_SERVER['HTTP_X_GARDE'] ?? ''))) throw new Refus('Page expirée : rechargez-la.');
        session_write_close(); exiger_partage($moi); limite('morceau' . $moi['id'], 6000, 86400, 'Trop d\'envois aujourd\'hui.'); $e = (string) ($_SERVER['HTTP_X_ENVOI'] ?? ''); $d = (string) ($_SERVER['HTTP_X_DEBUT'] ?? ''); if (!preg_match('/^[0-9a-f]{32}$/D', $e) || !preg_match('/^\d{1,12}$/D', $d)) throw new Refus('Demande illisible.');
        $m = (string) file_get_contents('php://input', false, null, 0, MORCEAU_MAX + 1); if ($m === '' || strlen($m) > MORCEAU_MAX) throw new Refus('Morceau illisible.'); $dire(['recu' => recevoir_morceau((int) $moi['id'], $e, (int) $d, $m)]);
    } catch (Refus $x) { $dire(['erreur' => $x->getMessage()], 400); } catch (Throwable $x) { error_log('acr site : ' . $x->getMessage()); $dire(['erreur' => 'Le site a eu un problème.'], 500); }
}
function vo_telecharger(int $id): void
{
    $a = vo_un($id); $f = chemin_zip($a['fichier']); if (!is_file($f)) throw new Refus("Ce fichier n'est plus en ligne."); if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') q('UPDATE autos SET pris = pris + 1 WHERE id = ?', [$id]);
    $n = trim((string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1f]+/u', ' ', $a['nom']), ' .'); header('Content-Type: application/zip'); header('Content-Length: ' . filesize($f)); header('Content-Disposition: attachment; filename="voiture-' . $id . '.zip"; filename*=UTF-8\'\'' . rawurlencode(($n !== '' ? $n : "voiture-$id") . '.zip'));
    @set_time_limit(0); if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); while (ob_get_level() > 0) ob_end_clean(); readfile($f); exit;
}
function vo_photo(int $id): void
{
    $a = un('SELECT photo FROM autos WHERE id = ?', [$id]); if (!$a || $a['photo'] === '' || !is_file(chemin_photo($a['photo']))) { http_response_code(404); exit; }
    header('Content-Type: image/jpeg'); header('Cache-Control: private, max-age=604800'); header('Content-Length: ' . filesize(chemin_photo($a['photo']))); readfile(chemin_photo($a['photo'])); exit;
}

// ---------- les pages ----------
function vo_formulaire(?array $a): string
{
    $o = ''; foreach (ch_catalogue() as $k => $n) $o .= '<option value="' . h($k) . '"' . (($a['voiture'] ?? null) === $k ? ' selected' : '') . '>' . h($n) . '</option>';
    return '<form method="post" action="index.php" enctype="multipart/form-data" class="roles envoi" data-max="' . taille_max() . '"><input type="hidden" name="garde" value="' . h($_SESSION['garde']) . '"><input type="hidden" name="faire" value="vo-publier"><input type="hidden" name="id" value="' . (int) ($a['id'] ?? 0) . '"><input type="hidden" name="envoi"><input type="hidden" name="octets">'
        . '<label>' . ($a ? 'Nouveau zip (facultatif : remplace l\'actuel)' : 'Le zip, ' . octets(taille_max()) . ' au plus') . '<input type="file" class="zip" accept=".zip"' . ($a ? '' : ' required') . '></label><label>Nom<input name="nom" required minlength="3" maxlength="80" value="' . h($a['nom'] ?? '') . '"></label>'
        . '<label>Voiture<select name="voiture"><option value="">Nouvelle voiture, ou plusieurs (mods)</option>' . $o . '</select></label><label>Auteur, si ce n\'est pas vous<input name="auteur" maxlength="80" value="' . h($a['auteur'] ?? '') . '"></label><label>Présentation (facultatif)<textarea name="mot" rows="4" maxlength="1500">' . h($a['mot'] ?? '') . '</textarea></label>'
        . (function_exists('imagejpeg') ? '<label>Photo de la voiture (facultatif)<input type="file" name="photo" accept="image/jpeg,image/png,image/webp"></label>' . (($a['photo'] ?? '') !== '' ? '<label><input type="checkbox" name="sans" value="1"> Retirer la photo actuelle</label>' : '') : '')
        . '<label><input type="checkbox" name="droit" value="1"' . ($a ? '' : ' required') . '> J\'ai fait ce fichier, ou son auteur permet de le partager</label><progress max="100" value="0" hidden></progress><p class="perd" role="alert" hidden></p><button class="bouton">' . ($a ? 'Enregistrer' : 'Mettre en ligne') . '</button></form><noscript><p class="note">Activez JavaScript pour envoyer un zip.</p></noscript><script src="envoi.js"></script>';
}
function vo_liste_page(?array $moi): void
{
    $v = is_string($_GET['voiture'] ?? null) ? $_GET['voiture'] : ''; $g = isset(VO_GENRES[$_GET['genre'] ?? '']) ? $_GET['genre'] : ''; $o = [];
    foreach (tous('SELECT a.voiture, COUNT(*) AS n FROM autos a JOIN comptes p ON p.id = a.compte AND p.banni = 0 GROUP BY a.voiture') as $x) $o[$x['voiture']] = vo_voiture($x) . ' (' . $x['n'] . ')'; asort($o);
    $ou = ['p.banni = 0']; $p = []; if (isset($o[$v]) && isset($_GET['voiture']) && $v !== '') { $ou[] = 'a.voiture = ?'; $p[] = $v; } if ($g !== '') { $ou[] = 'a.genre = ?'; $p[] = $g; }
    $l = tous('SELECT a.*, p.pseudo FROM autos a JOIN comptes p ON p.id = a.compte WHERE ' . implode(' AND ', $ou) . ' ORDER BY a.maj DESC, a.id DESC LIMIT 300', $p);
    $c = '<h1>Voitures</h1><p class="doux">Livrées et mods à télécharger, puis à installer avec le launcher.</p>' . ($moi && peut_partager($moi) ? '<p><a class="bouton" href="' . lien('partager') . '">Partager un zip</a></p>' : ($moi ? '<p class="doux">Pour partager les vôtres, demandez le droit à un administrateur ou à un modérateur.</p>' : ''));
    if ($o) { $c .= '<form method="get" action="index.php" class="rang filtre"><input type="hidden" name="p" value="voitures"><label>Voiture<select name="voiture"><option value="">Toutes</option>'; foreach ($o as $k => $n) if ($k !== '') $c .= '<option value="' . h($k) . '"' . ($k === $v ? ' selected' : '') . '>' . h($n) . '</option>'; $c .= '</select></label><label>Type<select name="genre"><option value="">Livrées et mods</option>'; foreach (VO_GENRES as $k => $n) $c .= '<option value="' . $k . '"' . ($k === $g ? ' selected' : '') . '>' . $n . 's</option>'; $c .= '</select></label><button>Filtrer</button></form>'; }
    if (!$l) $c .= '<p class="doux">' . ($o ? 'Rien pour ce choix.' : 'Rien n\'est partagé pour l\'instant.') . '</p>'; else $c .= '<div class="cartes">';
    foreach ($l as $a) $c .= '<a class="carte" href="' . lien('auto', ['id' => $a['id']]) . '">' . ($a['photo'] !== '' ? '<img src="' . lien('autophoto', ['id' => $a['id'], 'v' => substr($a['photo'], 0, 8)]) . '" alt="" loading="lazy">' : '<span class="sansphoto">' . VO_GENRES[$a['genre']] . '</span>') . '<b>' . h($a['nom']) . '</b><small>' . h(vo_voiture($a)) . '</small><small>' . VO_GENRES[$a['genre']] . ', ' . octets((int) $a['octets']) . ', par ' . h($a['pseudo']) . '</small></a>';
    page('Voitures', $c . ($l ? '</div>' : ''), $moi);
}
function vo_page(int $id, ?array $moi): void
{
    $a = vo_un($id); $mod = $a['genre'] === 'mod';
    $c = '<p><a href="' . lien('voitures') . '">Toutes les voitures</a></p><h1>' . h($a['nom']) . '</h1><p class="doux">' . VO_GENRES[$a['genre']] . ' : ' . h(vo_voiture($a)) . '. ' . ($a['auteur'] !== '' ? 'Fait par ' . h($a['auteur']) . ', partagé par ' : 'Par ') . '<a href="' . lien('pilote', ['id' => $a['compte']]) . '">' . h($a['pseudo']) . '</a>.</p>'
        . ($a['photo'] !== '' ? '<img class="photo" src="' . lien('autophoto', ['id' => $id, 'v' => substr($a['photo'], 0, 8)]) . '" alt="' . h($a['nom']) . '">' : '') . ($a['mot'] !== '' ? '<p class="mot">' . nl2br(h($a['mot'])) . '</p>' : '')
        . '<div class="rangee"><a class="bouton" href="' . lien('autozip', ['id' => $id]) . '">Télécharger le zip (' . octets((int) $a['octets']) . ')</a><span class="doux">Version ' . (int) $a['version'] . ', ' . jour($a['maj']) . '. ' . ($a['pris'] ? 'Téléchargé ' . (int) $a['pris'] . ' fois.' : '') . '</span></div>'
        . '<h2>L\'installer</h2><p>Fermez le jeu. Dans le launcher, page « Spéciales et mods », ' . ($mod ? 'onglet « Mods et profils » : ajoutez le zip.' : 'onglet « Livrées » : choisissez <b>' . h(vo_voiture($a)) . '</b>, puis le zip.') . '</p>' . ($mod ? '<p class="note">Un mod change le jeu lui-même. Installez seulement ceux de gens en qui vous avez confiance ; en cas de souci, désactivez-le dans le launcher.</p>' : '');
    if (vo_peut($a, $moi)) $c .= '<details class="modifier"><summary>Modifier, ou envoyer une nouvelle version</summary>' . vo_formulaire($a) . '</details><details><summary>Retirer du site</summary><p>Le zip et sa page sont effacés, sans retour possible.</p>' . bouton('vo-retirer', 'Retirer définitivement', ['id' => $id], 'danger') . '</details>';
    page($a['nom'], $c, $moi);
}
function vo_partager_page(array $moi): void { exiger_partage($moi); page('Partager un zip', '<p><a href="' . lien('voitures') . '">Toutes les voitures</a></p><h1>Partager un zip</h1><p class="doux">Une livrée : le dossier avec ses images. Un mod : ses fichiers .pak, .ucas et .utoc. Le site reconnaît tout seul lequel des deux.</p>' . vo_formulaire(null), $moi); }
