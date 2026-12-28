<?php
// Ce que le launcher demande. Chaque pilote a son propre jeton, donné par le site après sa connexion Steam ; le site n'en
// garde que l'empreinte.
declare(strict_types=1);
require __DIR__ . '/lib.php';
require __DIR__ . '/championnats.php';
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function rendre(array $d, int $code = 200): void { http_response_code($code); header('Content-Type: application/json; charset=utf-8'); echo json_encode($d, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function pilote(): array
{
    $j = $_SERVER['HTTP_X_JETON'] ?? '';
    $p = preg_match('/^[0-9a-f]{64}$/D', $j) ? un('SELECT p.*, t.id AS jeton, t.vu FROM jetons t JOIN comptes p ON p.id = t.compte WHERE t.hache = ? AND p.steam IS NOT NULL', [hash('sha256', $j)]) : null;
    if (!$p) rendre(['erreur' => "Ce PC n'est plus connecté au site : reconnectez-vous avec Steam.", 'delie' => true], 401);
    if ($p['banni']) throw new Refus('Ce compte a été banni de ce site.');
    if ($p['vu'] < time() - 300) q('UPDATE jetons SET vu = ? WHERE id = ?', [time(), $p['jeton']]);
    return $p;
}
function corps(int $max): array
{
    $t = file_get_contents('php://input', false, null, 0, $max + 1);
    if (strlen($t) > $max) throw new Refus('Envoi trop gros.');
    $d = json_decode($t, true, 12);
    if (!is_array($d)) throw new Refus('Demande illisible.');
    return $d;
}

try {
    if ($m = manques()) rendre(['erreur' => "Le site n'est pas fini d'installer : ouvrez-le dans un navigateur."], 503);
    $a = (string) ($_GET['a'] ?? '');
    if ($a !== 'bonjour' && $a !== 'zip' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') rendre(['erreur' => 'Demande refusée.'], 405);
    switch ($a) {
        case 'bonjour': rendre(['site' => 'acr-simple-launcher', 'version' => 7, 'championnats' => true, 'morceaux' => true, 'taille' => taille_max(), 'steam' => true, 'nom' => config('nom'), 'invitation' => trim((string) config('invitation')) !== '']);

        // avec Steam : le launcher demande un code, le pilote le confirme sur le site, le launcher vient chercher son jeton
        case 'lien/debut':
            limite('lien' . ip(), 20, 3600, 'Trop de demandes : réessayez dans une heure.'); $d = corps(2000); q('DELETE FROM liens WHERE cree < ?', [time() - 900]);
            $code = code(8); $s = bin2hex(random_bytes(32)); q('INSERT INTO liens (code, secret, nom, cree, ip) VALUES (?,?,?,?,?)', [$code, hash('sha256', $s), texte($d['pc'] ?? '', 60, 'PC'), time(), ip()]);
            rendre(['code' => $code, 'secret' => $s]);
        case 'lien/fin':
            $d = corps(2000); $l = un('SELECT * FROM liens WHERE secret = ? AND cree > ?', [hash('sha256', is_string($d['secret'] ?? null) ? $d['secret'] : ''), time() - 900]); if (!$l) throw new Refus('Ce code a expiré : recommencez.');
            if (!$l['compte']) rendre(['attente' => true]);
            if (q('DELETE FROM liens WHERE code = ?', [$l['code']])->rowCount() !== 1) throw new Refus('Ce code a déjà servi.');
            $c = un('SELECT * FROM comptes WHERE id = ? AND banni = 0', [$l['compte']]); if (!$c) throw new Refus('Ce compte a été banni de ce site.');
            $j = bin2hex(random_bytes(32)); q('INSERT INTO jetons (hache, compte, nom, cree, vu) VALUES (?,?,?,?,?)', [hash('sha256', $j), $c['id'], $l['nom'], time(), time()]); rendre(['jeton' => $j, 'pseudo' => $c['pseudo']]);
        case 'compte/sortir': q('DELETE FROM jetons WHERE id = ?', [pilote()['jeton']]); rendre([]);

        case 'route': $p = pilote(); limite('route' . $p['id'], 300, 3600, 'Trop de demandes : réessayez plus tard.'); rendre(['route' => route(corps(3000000), (int) $p['id'])]);
        case 'chrono':
            $p = pilote(); $d = corps(5000); limite('chrono' . $p['id'], 200, 3600, 'Trop de chronos en une heure.');
            $cle = (string) ($d['cle'] ?? ''); if (!preg_match('/^[0-9a-f]{32}$/D', $cle)) throw new Refus('Chrono illisible.');
            $o = un('SELECT id, km, piste FROM routes WHERE id = ?', [(int) ($d['route'] ?? 0)]); if (!$o) throw new Refus('Route inconnue du site.');
            $ms = (int) nombre($d['ms'] ?? null, 15000, 7200000, 'temps'); $metres = nombre($d['metres'] ?? null, 0, 100000, 'distance');
            if (abs($metres / 1000 - $o['km']) > (strncmp($o['piste'], 'AcrMg', 5) === 0 ? 0.15 : 0.25) * $o['km'])   // la longueur des spéciales du jeu est arrondie au kilomètre
                 throw new Refus('Chrono refusé : la distance ne correspond pas à la spéciale.');
            if ($o['km'] / ($ms / 3600000) > 230) throw new Refus('Chrono refusé : moyenne impossible.');
            if (!preg_match('/^[A-Za-z0-9_]{2,60}$/D', (string) ($d['voiture'] ?? ''))) throw new Refus('Voiture inconnue.');
            if (!preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/D', (string) ($d['date'] ?? ''))) throw new Refus('Date illisible.');
            if (!un('SELECT id FROM chronos WHERE cle = ?', [$cle])) q('INSERT INTO chronos (cle, compte, route, voiture, voiturenom, ms, remises, meteo, humidite, fait, recu, passages) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
                [$cle, $p['id'], $o['id'], $d['voiture'], texte($d['voitureNom'] ?? '', 80, $d['voiture']), $ms, (int) nombre($d['remises'] ?? 0, 0, 10000, 'remises'), texte($d['meteo'] ?? '', 20), nombre($d['humidite'] ?? 0, 0, 1, 'humidité'), $d['date'], time(), lire_passages($d['passages'] ?? null, $ms)]);
            if (isset($d['penalite'])) penaliser($p, $cle, $d['penalite']);
            $rang = 0; foreach (classement((int) $o['id'], $d['voiture']) as $i => $c) if ((int) $c['compte'] === (int) $p['id']) $rang = $i + 1;
            $fait = isset($d['essai']) ? un('SELECT * FROM chronos WHERE cle = ? AND compte = ?', [$cle, $p['id']]) : null; $dit = $fait ? ch_arrive($p, $d['essai'], $fait) : '';
            rendre(['rang' => $rang, 'essai' => $dit]);
        case 'championnats': $p = pilote(); limite('championnats' . $p['id'], 600, 3600, 'Trop de demandes : réessayez plus tard.'); rendre(['championnats' => ch_pour_launcher($p)]);
        case 'championnat/inscrire': $p = pilote(); $d = corps(2000); rendre(['nom' => ch_inscrire((int) ($d['id'] ?? 0), $p)]);
        case 'essai': $p = pilote(); $d = corps(2000); rendre(ch_essai($p, (int) ($d['etape'] ?? 0), (string) ($d['voiture'] ?? ''), (int) ($d['route'] ?? 0)));
        case 'essai/parti': $p = pilote(); $d = corps(2000); ch_parti($p, $d['jeton'] ?? ''); rendre([]);
        case 'chrono/penalite': $p = pilote(); $d = corps(2000); limite('penalite' . $p['id'], 1000, 3600, 'Trop de demandes : réessayez plus tard.'); penaliser($p, is_string($d['cle'] ?? null) ? $d['cle'] : '', $d['penalite'] ?? null); rendre([]);
        case 'classement':
            pilote(); $d = corps(2000); $o = un('SELECT id, piste FROM routes WHERE id = ?', [(int) ($d['route'] ?? 0)]); if (!$o) throw new Refus('Route inconnue du site.');
            rendre(['officielle' => officielle((int) $o['id'], $o['piste']), 'temps' => array_map(fn($c) => ['pseudo' => $c['pseudo'], 'voiture' => $c['voiture'], 'voitureNom' => $c['voiturenom'], 'ms' => (int) $c['ms'], 'penalite' => $c['penalite'] === null ? null : (int) $c['penalite'], 'remises' => (int) $c['remises'], 'date' => $c['fait'], 'passages' => $c['passages'] ? json_decode($c['passages']) : null], array_slice(classement((int) ($d['route'] ?? 0)), 0, 200))]);
        case 'rallyes':
            $p = pilote(); try { limite('nom' . $p['id'], 1, 86400, ''); $p = suivre_steam($p); } catch (Refus $e) {}   // une fois par jour
            rendre(['pseudo' => $p['pseudo'], 'rallyes' => array_map(fn($r) => ['id' => (int) $r['id'], 'cle' => $r['cle'], 'version' => (int) $r['version'], 'origine' => $r['origine'], 'origineDe' => $r['origine_de'], 'nom' => $r['nom'], 'octets' => (int) $r['octets'], 'pret' => (bool) $r['pret'], 'date' => date('Y-m-d\TH:i:s', (int) $r['maj']), 'quoi' => $r['quoi'], 'pseudo' => $r['pseudo'], 'moi' => (int) $r['compte'] === (int) $p['id'], 'speciales' => array_map(fn($o) => ['nom' => $o['nom'], 'variante' => $o['variante'], 'km' => (float) $o['km'], 'trace' => $o['trace'], 'route' => (int) $o['id'], 'note' => $r['notes'][$o['nom']] ?? null], $r['routes'])], rallyes())]);
        case 'morceau': // un gros zip, morceau par morceau ; « rallye » le range ensuite
            $p = pilote(); exiger_partage($p); limite('morceau' . $p['id'], 6000, 86400, 'Trop d\'envois aujourd\'hui.');
            $envoi = (string) ($_SERVER['HTTP_X_ENVOI'] ?? ''); $debut = (string) ($_SERVER['HTTP_X_DEBUT'] ?? ''); if (!preg_match('/^[0-9a-f]{32}$/D', $envoi) || !preg_match('/^\d{1,12}$/D', $debut)) throw new Refus('Demande illisible.');
            $m = (string) file_get_contents('php://input', false, null, 0, MORCEAU_MAX + 1); if ($m === '' || strlen($m) > MORCEAU_MAX) throw new Refus('Morceau illisible.');
            rendre(['recu' => recevoir_morceau((int) $p['id'], $envoi, (int) $debut, $m)]);
        case 'rallye': // le zip est le corps, ou déjà arrivé par morceaux ; le reste, dans l'en-tête
            $p = pilote(); exiger_partage($p); limite('zip' . $p['id'], 40, 86400, 'Trop d\'envois aujourd\'hui.');
            $e = json_decode((string) base64_decode($_SERVER['HTTP_X_RALLYE'] ?? '', true), true); if (!is_array($e)) throw new Refus('Demande illisible.');
            foreach (glob(DONNEES . '/zip*') ?: [] as $f) if (@filemtime($f) < time() - 3600) @unlink($f);   // un envoi coupé net
            $envoi = $e['envoi'] ?? null; if ($envoi !== null && (!is_string($envoi) || !preg_match('/^[0-9a-f]{32}$/D', $envoi) || !is_file(chemin_envoi((int) $p['id'], $envoi)))) throw new Refus('L\'envoi s\'est perdu en route : recommencez.');
            $tmp = $envoi !== null ? chemin_envoi((int) $p['id'], $envoi) : tempnam(DONNEES, 'zip');
            try {
                $n = $envoi !== null ? filesize($tmp) : file_put_contents($tmp, file_get_contents('php://input', false, null, 0, ZIP_MAX + 1));
                if ($envoi !== null && ($n !== ($e['octets'] ?? 0) || !is_string($e['somme'] ?? null) || !hash_equals((string) hash_file('sha256', $tmp), $e['somme']))) throw new Refus('Le zip est arrivé abîmé : recommencez.');
                if ($envoi === null && $n > ZIP_MAX) throw new Refus('Ce rallye dépasse 8 Mo : partagez-le sans les données.');
                if ($n < 22) throw new Refus("Le zip n'est pas arrivé entier. L'hébergeur limite peut-être la taille des envois (post_max_size).");
                [$cle, $e2, $pret] = verifier_zip($tmp); $v = un('SELECT r.*, c.pseudo FROM rallyes r LEFT JOIN comptes c ON c.id = r.compte WHERE r.cle = ?', [$cle]); $moi = $v && (int) $v['compte'] === (int) $p['id'];
                // seul son auteur le modifie ; les autres partent d'une copie, sous un autre nom
                if ($v && !$moi) throw new Refus('Ce rallye est ' . ($v['pseudo'] === null ? "d'un pilote parti" : 'de ' . $v['pseudo']) . ' : seul son auteur peut le modifier. Pour le changer, faites-en votre version.');
                if (!$v && (int) un("SELECT COUNT(*) AS n FROM rallyes WHERE compte = ? AND fichier <> ''", [$p['id']])['n'] >= 60) throw new Refus('60 rallyes au plus par pilote : retirez-en un.');
                if ((int) un('SELECT COALESCE(SUM(octets), 0) AS n FROM rallyes')['n'] - ($v ? (int) $v['octets'] : 0) + $n > place_max()) throw new Refus('Le site est plein (' . octets(place_max()) . '). Son administrateur peut retirer des rallyes, ou augmenter « place_max » dans config.php.');
                $nom = texte($e['nom'] ?? '', 120, $cle); $change = !$v || $v['empreinte'] !== $e2;
                if ($change) { $f = bin2hex(random_bytes(16)); if (!rename($tmp, chemin_zip($f))) throw new RuntimeException('écriture du zip'); }
                if ($v) { $id = (int) $v['id']; $version = (int) $v['version'] + ($change ? 1 : 0);
                    if ($change) { q('UPDATE rallyes SET nom = ?, fichier = ?, octets = ?, empreinte = ?, version = ?, maj = ?, pret = ? WHERE id = ?', [$nom, $f, $n, $e2, $version, time(), $pret ? 1 : 0, $id]); if ($v['fichier'] !== '') @unlink(chemin_zip($v['fichier'])); }
                    q('DELETE FROM contenus WHERE rallye = ?', [$id]); }
                else { $o = (int) ($e['origine'] ?? 0); $version = 1; q('INSERT INTO rallyes (cle, compte, nom, fichier, octets, version, empreinte, origine, cree, maj, pret) VALUES (?,?,?,?,?,?,?,?,?,?,?)', [$cle, $p['id'], $nom, $f, $n, 1, $e2, $o > 0 && un('SELECT id FROM rallyes WHERE id = ?', [$o]) ? $o : 0, time(), time(), $pret ? 1 : 0]); $id = (int) db()->lastInsertId(); }
                foreach (array_unique(array_map('intval', array_slice((array) ($e['routes'] ?? []), 0, 100))) as $o) {
                    $x = un('SELECT piste FROM routes WHERE id = ?', [$o]); if (!$x) continue;
                    $la = rallye_de($x['piste']); if ($la && (int) $la['id'] !== $id) continue;   // la spéciale d'un autre rallye
                    q('INSERT INTO contenus (rallye, route) VALUES (?,?)', [$id, $o]);
                }
                if ($change) q('INSERT INTO versions (rallye, version, quoi, quand) VALUES (?,?,?,?)', [$id, $version, texte($e['quoi'] ?? '', 300), time()]);
                rendre(['id' => $id, 'cle' => $cle, 'version' => $version, 'nouveau' => !$v, 'change' => $change]);
            } finally { if (is_file($tmp)) @unlink($tmp); }
        case 'zip': pilote(); envoyer_zip((int) ($_GET['id'] ?? 0)); exit;
    }
    rendre(['erreur' => 'Demande inconnue : mettez le launcher à jour.'], 404);
} catch (Refus $e) { rendre(['erreur' => $e->getMessage()], $e->getCode() === 429 ? 429 : 400); }
catch (Throwable $e) { error_log('acr api : ' . $e->getMessage()); rendre(['erreur' => 'Le site a eu un problème. Réessayez plus tard.'], 500); }
