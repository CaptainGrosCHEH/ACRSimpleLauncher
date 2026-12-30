<?php
// ACR Simple Launcher, le site : ce que les pages (index.php) et le launcher (api.php) partagent.
declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Europe/Paris');
umask(0077);   // ce que le site écrit n'est lisible que par lui

class Refus extends Exception {}
/** L'installation du launcher : toujours la dernière version, prise sur GitHub */
const LAUNCHER = 'https://github.com/CaptainGrosCHEH/ACRSimpleLauncher/raw/main/ACR-Simple-Launcher-Installation.exe';
const PROJET = 'https://github.com/CaptainGrosCHEH/ACRSimpleLauncher';
const DONNEES = __DIR__ . '/donnees';
const ZIP_MAX = 8 * 1024 * 1024;      // envoyé d'un coup : les launchers d'avant la 0.17
const MORCEAU_MAX = 4 * 1024 * 1024; // par morceaux ensuite, sans dépendre des limites de l'hébergeur
const FICHE = 'launcher.json';       // dans un zip prêt à rouler
const INTERDITS = ['exe', 'dll', 'com', 'scr', 'pif', 'bat', 'cmd', 'ps1', 'psm1', 'psd1', 'vbs', 'vbe', 'js', 'jse', 'wsf', 'wsh', 'hta', 'lnk', 'url', 'msi', 'msp', 'reg', 'jar', 'cpl', 'inf', 'chm', 'pak', 'ucas', 'utoc', 'php', 'phtml', 'phar', 'sh', 'py', 'pyw', 'scf', 'library-ms', 'searchconnector-ms', 'appref-ms', 'application', 'settingcontent-ms', 'msix', 'appx', 'iso', 'vhd', 'vhdx', 'img', 'html', 'htm', 'mht', 'svg', 'sys', 'ocx', 'gadget', 'diagcab'];

function config(string $cle)
{
    static $c = null;
    $c ??= (require __DIR__ . '/config.php') + ['nom' => 'ACR', 'invitation' => '', 'prive' => true, 'mysql' => null, 'adresse' => '', 'taille_max' => 600, 'place_max' => 5000];
    return $c[$cle];
}
/** Ce qui empêche le site de marcher, en clair pour qui l'installe */
function manques(): array
{
    $m = [];
    if (PHP_VERSION_ID < 70400) $m[] = 'PHP 7.4 ou plus récent (ici : ' . PHP_VERSION . ').';
    foreach (['zip' => 'zip', 'mbstring' => 'mbstring', (config('mysql') ? 'pdo_mysql' : 'pdo_sqlite') => (config('mysql') ? 'pdo_mysql' : 'pdo_sqlite')] as $e) if (!extension_loaded($e)) $m[] = "L'extension PHP « $e », à activer chez l'hébergeur.";
    if (!steam_possible()) $m[] = "L'extension PHP « curl », à activer chez l'hébergeur : elle sert à la connexion Steam.";
    if (!is_writable(DONNEES)) $m[] = 'Le droit d\'écrire dans le dossier « donnees ».';
    if (config('prive') && trim((string) config('invitation')) === '') $m[] = 'Un code d\'invitation : remplissez « invitation » dans config.php.';
    if (config('mysql') && is_writable(DONNEES) && is_file(DONNEES . '/' . secret() . '.v1m')) $m[] = 'Une base MySQL vide : celle-ci date de la première version du site.';
    return $m;
}
/** Le nom secret des fichiers : là où .htaccess n'est pas lu, ils ne se devinent pas */
function secret(): string
{
    static $s = null;
    if ($s !== null) return $s;
    $f = DONNEES . '/secret.php';
    // 'x' : deux premières visites en même temps ne se donnent pas deux secrets
    if (!is_file($f) && ($h = @fopen($f, 'x'))) { fwrite($h, "<?php return '" . bin2hex(random_bytes(16)) . "';\n"); fclose($h); }
    $s = is_file($f) ? (string) require $f : '';
    if (!preg_match('/^[0-9a-f]{32}$/D', $s)) throw new RuntimeException('donnees/secret.php illisible');
    return $s;
}
function db(): PDO
{
    static $b = null;
    if ($b) return $b;
    $m = config('mysql');
    $o = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
    if ($m) { $b = new PDO("mysql:host={$m['hote']};dbname={$m['base']};charset=utf8mb4", $m['utilisateur'], $m['motdepasse'], $o); $id = 'INTEGER PRIMARY KEY AUTO_INCREMENT'; $long = 'MEDIUMTEXT'; $fin = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'; }
    else { $b = new PDO('sqlite:' . DONNEES . '/' . secret() . '.v2.sqlite', null, null, $o); $b->exec('PRAGMA busy_timeout=5000'); $b->exec('PRAGMA journal_mode=WAL'); $id = 'INTEGER PRIMARY KEY AUTOINCREMENT'; $long = 'TEXT'; $fin = ''; }
    $temoin = DONNEES . '/' . secret() . '.v10' . ($m ? 'm' : 's');
    if (!is_file($temoin)) {
        foreach ([
            "comptes (id $id, pseudo VARCHAR(24) NOT NULL, cle VARCHAR(190) NOT NULL UNIQUE, passe VARCHAR(255) NOT NULL, admin INTEGER NOT NULL, banni INTEGER NOT NULL DEFAULT 0, oubli VARCHAR(64) NOT NULL DEFAULT '', oubli_fin INTEGER NOT NULL DEFAULT 0, cree INTEGER NOT NULL)",
            "jetons (id $id, hache CHAR(64) NOT NULL UNIQUE, compte INTEGER NOT NULL, nom VARCHAR(60) NOT NULL, cree INTEGER NOT NULL, vu INTEGER NOT NULL)",
            "routes (id $id, piste VARCHAR(80) NOT NULL, numero INTEGER NOT NULL, km DOUBLE PRECISION NOT NULL, nom VARCHAR(120) NOT NULL, rallye VARCHAR(120) NOT NULL, variante VARCHAR(80) NOT NULL, profil $long NOT NULL, trace $long NOT NULL, cree INTEGER NOT NULL, UNIQUE (piste, numero))",
            "rallyes (id $id, cle VARCHAR(80) NOT NULL UNIQUE, compte INTEGER NOT NULL, nom VARCHAR(120) NOT NULL, fichier VARCHAR(32) NOT NULL, octets INTEGER NOT NULL, version INTEGER NOT NULL, empreinte CHAR(64) NOT NULL, origine INTEGER NOT NULL DEFAULT 0, cree INTEGER NOT NULL, maj INTEGER NOT NULL)",
            "contenus (rallye INTEGER NOT NULL, route INTEGER NOT NULL, PRIMARY KEY (rallye, route))",
            "chronos (id $id, cle CHAR(32) NOT NULL UNIQUE, compte INTEGER NOT NULL, route INTEGER NOT NULL, voiture VARCHAR(60) NOT NULL, voiturenom VARCHAR(80) NOT NULL, ms INTEGER NOT NULL, remises INTEGER NOT NULL, meteo VARCHAR(20) NOT NULL, humidite DOUBLE PRECISION NOT NULL, fait VARCHAR(19) NOT NULL, recu INTEGER NOT NULL, signale INTEGER NOT NULL DEFAULT 0)",
            "fiches (id $id, rallye INTEGER NOT NULL, nom VARCHAR(120) NOT NULL, mot TEXT NOT NULL, photo VARCHAR(32) NOT NULL DEFAULT '', maj INTEGER NOT NULL, UNIQUE (rallye, nom))",
            "notes (rallye INTEGER NOT NULL, nom VARCHAR(120) NOT NULL, compte INTEGER NOT NULL, note INTEGER NOT NULL, PRIMARY KEY (rallye, nom, compte))",
            "versions (rallye INTEGER NOT NULL, version INTEGER NOT NULL, quoi VARCHAR(400) NOT NULL, quand INTEGER NOT NULL, PRIMARY KEY (rallye, version))",
            "liens (code CHAR(8) PRIMARY KEY, secret CHAR(64) NOT NULL UNIQUE, nom VARCHAR(60) NOT NULL, compte INTEGER, cree INTEGER NOT NULL)",
            "championnats (id $id, nom VARCHAR(80) NOT NULL, mot TEXT NOT NULL, mode VARCHAR(10) NOT NULL, points VARCHAR(400) NOT NULL, voitures TEXT NOT NULL, compte INTEGER NOT NULL, etat VARCHAR(10) NOT NULL, reponse VARCHAR(300) NOT NULL, cree INTEGER NOT NULL)",
            "manches (id $id, championnat INTEGER NOT NULL, nom VARCHAR(80) NOT NULL, debut INTEGER NOT NULL, fin INTEGER NOT NULL)",
            "etapes (id $id, manche INTEGER NOT NULL, route INTEGER NOT NULL, points VARCHAR(400) NOT NULL)",
            "inscrits (championnat INTEGER NOT NULL, compte INTEGER NOT NULL, exclu INTEGER NOT NULL, quand INTEGER NOT NULL, PRIMARY KEY (championnat, compte))",
            "tentatives (id $id, etape INTEGER NOT NULL, compte INTEGER NOT NULL, jeton CHAR(64) NOT NULL UNIQUE, voiture VARCHAR(60) NOT NULL, reserve INTEGER NOT NULL, parti INTEGER NOT NULL, chrono INTEGER NOT NULL, UNIQUE (etape, compte))",
            "ecartes (championnat INTEGER NOT NULL, chrono INTEGER NOT NULL, PRIMARY KEY (championnat, chrono))",
            "autos (id $id, compte INTEGER NOT NULL, nom VARCHAR(80) NOT NULL, voiture VARCHAR(60) NOT NULL, genre VARCHAR(10) NOT NULL, auteur VARCHAR(80) NOT NULL, mot TEXT NOT NULL, fichier VARCHAR(32) NOT NULL, octets INTEGER NOT NULL, photo VARCHAR(32) NOT NULL, version INTEGER NOT NULL, pris INTEGER NOT NULL, cree INTEGER NOT NULL, maj INTEGER NOT NULL)",
            "essais (quoi VARCHAR(90) NOT NULL, quand INTEGER NOT NULL)",
        ] as $t) $b->exec("CREATE TABLE IF NOT EXISTS $t$fin");
        try { $b->exec('ALTER TABLE chronos ADD COLUMN passages TEXT'); } catch (PDOException $e) { $b->query('SELECT passages FROM chronos LIMIT 1'); }   // déjà là
        try { $b->exec('ALTER TABLE comptes ADD COLUMN steam VARCHAR(20)'); } catch (PDOException $e) { $b->query('SELECT steam FROM comptes LIMIT 1'); }
        foreach (['liens' => 'ip CHAR(64)', 'routes' => 'compte INTEGER', 'rallyes' => 'pret INTEGER', 'chronos' => 'penalite INTEGER'] as $t => $col) try { $b->exec("ALTER TABLE $t ADD COLUMN $col"); } catch (PDOException $e) { $b->query('SELECT ' . explode(' ', $col)[0] . " FROM $t LIMIT 1"); }
        // les droits : modo et admin s'ajoutent ; partage, pour envoyer des rallyes. Ceux qui en avaient déjà en ligne gardent ce droit
        try { $b->exec('ALTER TABLE comptes ADD COLUMN modo INTEGER NOT NULL DEFAULT 0'); } catch (PDOException $e) { $b->query('SELECT modo FROM comptes LIMIT 1'); }
        try { $b->exec('ALTER TABLE comptes ADD COLUMN partage INTEGER NOT NULL DEFAULT 0'); $b->exec("UPDATE comptes SET partage = 1 WHERE id IN (SELECT compte FROM rallyes WHERE fichier <> '')"); } catch (PDOException $e) { $b->query('SELECT partage FROM comptes LIMIT 1'); }
        try { $b->exec('CREATE UNIQUE INDEX comptes_steam ON comptes (steam)'); } catch (PDOException $e) {}
        foreach (['chronos_route' => 'chronos (route)', 'chronos_compte' => 'chronos (compte)', 'essais_quoi' => 'essais (quoi)'] as $n => $s) { try { $b->exec("CREATE INDEX $n ON $s"); } catch (PDOException $e) {} }
        file_put_contents($temoin, '');
    }
    return $b;
}
function q(string $sql, array $p = []): PDOStatement { $r = db()->prepare($sql); $r->execute($p); return $r; }
function un(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r ?: null; }
function tous(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }

/** Pas plus de $n fois en $duree secondes ; compte cet essai */
function limite(string $quoi, int $n, int $duree, string $dit): void
{
    $k = hash('sha256', secret() . $quoi);
    if (random_int(1, 50) === 1) q('DELETE FROM essais WHERE quand < ?', [time() - 86400]);
    if ((int) un('SELECT COUNT(*) AS n FROM essais WHERE quoi = ? AND quand > ?', [$k, time() - $duree])['n'] >= $n) throw new Refus($dit, 429);
    q('INSERT INTO essais (quoi, quand) VALUES (?, ?)', [$k, time()]);
}
function ip(): string { return hash('sha256', secret() . ($_SERVER['REMOTE_ADDR'] ?? '')); }
function texte($v, int $max, string $defaut = ''): string
{
    $s = is_string($v) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $v)) : '';
    return $s === '' ? $defaut : mb_substr($s, 0, $max);
}
function nombre($v, float $min, float $max, string $quoi): float
{
    if (!is_int($v) && !is_float($v) || !is_finite((float) $v) || $v < $min || $v > $max) throw new Refus("Donnée refusée : $quoi.");
    return (float) $v;
}
function https(): bool { return ($_SERVER['HTTPS'] ?? 'off') !== 'off' && ($_SERVER['HTTPS'] ?? '') !== '' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'; }

// ---------- les comptes : un compte Steam chacun, et rien d'autre ----------
function cle_pseudo(string $p): string { return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $p))); }
/** $steam : un identifiant que Steam vient de confirmer */
function creer_compte(string $steam, string $nom, $invitation): array
{
    limite('creer' . ip(), 20, 3600, 'Trop d\'essais : réessayez dans une heure.'); limite('creer', 300, 86400, 'Trop d\'essais sur ce site aujourd\'hui : réessayez demain.');
    if (trim((string) config('invitation')) !== '' && !hash_equals(trim((string) config('invitation')), trim(is_string($invitation) ? $invitation : ''))) throw new Refus("Ce n'est pas le bon code d'invitation.");
    $p = pseudo_libre($nom, 0); $premier = !un('SELECT id FROM comptes LIMIT 1');
    q("INSERT INTO comptes (pseudo, cle, passe, admin, cree, steam) VALUES (?,?,'',?,?,?)", [$p, cle_pseudo($p), $premier ? 1 : 0, time(), $steam]);
    return un('SELECT * FROM comptes WHERE steam = ?', [$steam]);
}
/** Un compte d'avant, du temps des mots de passe : il ne sert plus qu'à être repris par son propriétaire, connecté avec Steam */
function ancien_compte($pseudo, $passe): array
{
    $k = cle_pseudo(texte($pseudo, 60)); $dit = 'Trop d\'essais : réessayez dans un quart d\'heure.';
    limite('entrer' . $k . ip(), 10, 900, $dit); limite('entrer' . ip(), 60, 900, $dit); limite('entrer' . $k, 100, 900, $dit);
    $c = un('SELECT * FROM comptes WHERE cle = ? AND steam IS NULL', [$k]);
    // même durée, que le pseudo existe ou non
    $bon = password_verify(is_string($passe) ? substr($passe, 0, 72) : '', $c && $c['passe'] !== '' ? $c['passe'] : '$2y$10$usesomesillystringforeH1sFHzOfqLKzqDDLJ9UqKJLbXLpk9m2');
    if (!$c || $c['passe'] === '' || !$bon) throw new Refus('Pseudo ou mot de passe incorrect.');
    if ($c['banni']) throw new Refus('Ce compte a été banni de ce site.');
    return $c;
}

// ---------- les droits : membre, modérateur, administrateur ----------
function equipe(?array $c): bool { return $c && ($c['admin'] || $c['modo']); }
function role(array $c): string { return $c['admin'] ? 'Administrateur' : ($c['modo'] ? 'Modérateur' : 'Membre'); }
/** L'équipe partage toujours ; un membre, seulement si on le lui a permis */
function peut_partager(array $c): bool { return equipe($c) || $c['partage']; }
function exiger_partage(array $c): void { if (!peut_partager($c)) throw new Refus("Vous n'avez pas encore le droit de partager sur ce site : demandez-le à un administrateur ou à un modérateur. Vos chronos, eux, partent normalement."); }
/** Le premier administrateur : aucun autre ne peut le toucher, donc le site a toujours quelqu'un pour le tenir */
function fondateur(): int { return (int) (un('SELECT MIN(id) AS n FROM comptes WHERE admin = 1')['n'] ?? 0); }
/** Ce que $moi peut faire à ce compte : 0 rien, 1 le partage et le bannissement, 2 tout */
function pouvoir(array $moi, array $c): int
{
    if ((int) $c['id'] === (int) $moi['id'] || (int) $c['id'] === fondateur()) return 0;
    return $moi['admin'] ? 2 : ($moi['modo'] && !equipe($c) ? 1 : 0);
}
/** Le compte sur lequel agir, si $moi en a le droit */
function cible(array $moi, int $id, int $il_faut): array
{
    $c = un('SELECT * FROM comptes WHERE id = ?', [$id]); if (!equipe($moi)) throw new Refus("Cette page est réservée à l'équipe du site.");
    if (!$c) throw new Refus("Ce membre n'est plus sur le site."); if (pouvoir($moi, $c) < $il_faut) throw new Refus("Vous n'avez pas le droit de faire cela sur ce compte.");
    return $c;
}
/** Le compte et tout ce qu'il avait envoyé. Le nom de ses rallyes reste réservé */
function supprimer_compte(int $id): void
{
    foreach (tous('SELECT * FROM rallyes WHERE compte = ?', [$id]) as $r) retirer_rallye($r);
    foreach (tous('SELECT * FROM autos WHERE compte = ?', [$id]) as $a) { q('DELETE FROM autos WHERE id = ?', [$a['id']]); @unlink(chemin_zip($a['fichier'])); if ($a['photo'] !== '') @unlink(chemin_photo($a['photo'])); }
    q("UPDATE rallyes SET compte = 0, nom = '' WHERE compte = ?", [$id]); foreach (['chronos', 'jetons', 'notes', 'liens'] as $t) q("DELETE FROM $t WHERE compte = ?", [$id]);
    q('UPDATE championnats SET compte = 0 WHERE compte = ?', [$id]); foreach (['inscrits', 'tentatives'] as $t) q("DELETE FROM $t WHERE compte = ?", [$id]);   // ses championnats restent, tenus par l'équipe
    foreach (glob(DONNEES . '/' . secret() . "-envoi-$id-*.part") ?: [] as $f) @unlink($f);
    q('DELETE FROM comptes WHERE id = ?', [$id]);
}
function anciens_comptes(): bool { return (bool) un('SELECT id FROM comptes WHERE steam IS NULL LIMIT 1'); }
function code(int $n): string { $c = ''; for ($i = 0; $i < $n; $i++) $c .= 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'[random_int(0, 31)]; return $c; }

// ---------- les routes : deux PC refont la même spéciale au millimètre près, pas à l'octet ----------
function profil($p): array
{
    if (!is_array($p) || !is_array($p['y'] ?? null) || !is_array($p['c'] ?? null) || !is_array($p['s'] ?? null)) throw new Refus('Route illisible.');
    if (count($p['y']) < 100 || count($p['y']) > 80000 || count($p['c']) > 24000 || count($p['s']) > 500) throw new Refus('Route illisible.');
    foreach (['y', 'c'] as $k) foreach ($p[$k] as $v) if (!is_int($v) || abs($v) > 5000000) throw new Refus('Route illisible.');
    $s = []; foreach ($p['s'] as $x) $s[] = [texte($x[0] ?? '', 30), (int) round(nombre($x[1] ?? null, -1000, 100000, 'revêtement')), (int) round(nombre($x[2] ?? null, -1000, 100000, 'revêtement'))];
    return ['y' => array_values($p['y']), 'c' => array_values($p['c']), 's' => $s];
}
/** Hauteurs (cm, chaque mètre), tracé et largeur (cm, tous les 10 m), revêtements : la même route à quelques centimètres ? */
function meme_route(array $a, array $b): bool
{
    if (count($a['y']) !== count($b['y']) || count($a['c']) !== count($b['c']) || count($a['s']) !== count($b['s'])) return false;
    foreach ($a['s'] as $i => $x) if ($x[0] !== $b['s'][$i][0] || abs($x[1] - $b['s'][$i][1]) > 3 || abs($x[2] - $b['s'][$i][2]) > 3) return false;
    foreach ($a['y'] as $i => $v) if (abs($v - $b['y'][$i]) > 6) return false;
    foreach ($a['c'] as $i => $v) if (abs($v - $b['c'][$i]) > 20) return false;
    return true;
}
function route(array $d, int $compte): int
{
    $piste = (string) ($d['row'] ?? ''); if (!preg_match('/^[A-Za-z0-9_]{3,80}$/D', $piste)) throw new Refus('Spéciale inconnue.');
    $km = nombre($d['km'] ?? null, 0.2, 80, 'longueur'); $p = profil($d['profil'] ?? null);
    $trace = []; foreach (array_slice(is_array($d['trace'] ?? null) ? $d['trace'] : [], 0, 240) as $x) $trace[] = [(int) nombre($x[0] ?? null, -1e6, 1e6, 'tracé'), (int) nombre($x[1] ?? null, -1e6, 1e6, 'tracé'), (int) nombre($x[2] ?? null, -1000, 9000, 'tracé')];
    $la = tous('SELECT id, numero, km, profil, compte FROM routes WHERE piste = ? ORDER BY numero', [$piste]);
    foreach ($la as $r) if (abs($r['km'] - $km) <= 0.02 && meme_route($p, json_decode($r['profil'], true))) {
        // son auteur a le dernier mot sur le nom affiché, pas le premier passé
        $a = rallye_de($piste); if ($a && (int) $a['compte'] === $compte) q('UPDATE routes SET nom = ?, rallye = ?, variante = ? WHERE id = ?', [texte($d['nom'] ?? '', 120, $piste), texte($d['rallye'] ?? '', 120), texte($d['variante'] ?? '', 80, 'Complète'), $r['id']]);
        return (int) $r['id'];
    }
    // chacun sa part : personne ne peut remplir la place des autres
    if (count(array_filter($la, fn($r) => (int) $r['compte'] === $compte)) >= 25 || count($la) >= 300) throw new Refus('Trop de versions de cette spéciale.');
    limite('nouvelleroute' . $compte, 120, 86400, 'Trop de nouvelles spéciales aujourd\'hui : réessayez demain.');
    $n = $la ? (int) end($la)['numero'] + 1 : 1;
    q('INSERT INTO routes (piste, numero, km, nom, rallye, variante, profil, trace, cree, compte) VALUES (?,?,?,?,?,?,?,?,?,?)', [$piste, $n, $km, texte($d['nom'] ?? '', 120, $piste), texte($d['rallye'] ?? '', 120), texte($d['variante'] ?? '', 80, 'Complète'), json_encode($p), json_encode($trace), time(), $compte]);
    return (int) db()->lastInsertId();
}
/** Le meilleur temps de chaque pilote dans chaque voiture */
function classement(int $route, string $voiture = ''): array
{
    $vus = []; $l = [];
    foreach (tous('SELECT c.*, p.pseudo FROM chronos c JOIN comptes p ON p.id = c.compte WHERE c.route = ? AND p.banni = 0' . ($voiture !== '' ? ' AND c.voiture = ?' : '') . ' ORDER BY c.ms, c.id', $voiture !== '' ? [$route, $voiture] : [$route]) as $c) {
        $k = $c['compte'] . '|' . $c['voiture'];
        if (!isset($vus[$k])) { $vus[$k] = 1; $l[] = $c; }
    }
    return $l;
}

/** La route de la version actuelle de l'auteur ? Sinon : une ancienne version, ou une route modifiée par quelqu'un d'autre */
function officielle(int $route, string $piste): bool
{
    return (bool) un('SELECT route FROM contenus WHERE route = ?', [$route]) || !un('SELECT o.id FROM routes o JOIN contenus c ON c.route = o.id WHERE o.piste = ?', [$piste]);
}

// ---------- les zips : gardés tels quels, jamais décompressés ici ----------
/** Rend le nom du rallye, l'empreinte de son contenu (le même rallye renvoyé n'est pas une mise à jour), et s'il est prêt à rouler */
function verifier_zip(string $f): array
{
    $z = new ZipArchive(); if ($z->open($f) !== true) throw new Refus("Ce fichier n'est pas un zip lisible.");
    try {
        $un = explode('/', str_replace('\\', '/', (string) $z->getNameIndex(0)))[0]; $pret = $z->locateName("$un/" . FICHE) !== false;
        if ($z->numFiles < 1 || $z->numFiles > ($pret ? 30000 : 600)) throw new Refus('Ce zip ne vient pas du générateur.');
        $id = null; $total = 0; $projet = false; $tout = [];
        for ($i = 0; $i < $z->numFiles; $i++) {
            $s = $z->statIndex($i); $n = str_replace('\\', '/', $s['name']); $p = explode('/', rtrim($n, '/')); $id ??= $p[0]; $total += $s['size'];
            $tout[] = $n . '|' . $s['size'] . '|' . $s['crc'];
            if ($p[0] !== $id || !preg_match('/^[a-z0-9][a-z0-9_]{0,79}$/D', $id)) throw new Refus('Ce zip ne vient pas du générateur.');
            foreach ($p as $m) if ($m === '' || $m === '.' || $m === '..' || preg_match('/[:*?"<>|\x00-\x1f]|[. ]$/D', $m)) throw new Refus('Zip refusé : nom de fichier anormal.');
            if (in_array(strtolower(pathinfo($n, PATHINFO_EXTENSION)), INTERDITS, true)) throw new Refus('Zip refusé : il contient un programme.');
            if (isset($p[2]) && ($p[2] === 'build' || $p[2] === 'stage_ir' && !$pret)) throw new Refus('Zip refusé : partagez la version légère, sans les données téléchargées.');
            $projet = $projet || $n === "$id/$id.acrmg";
        }
        if (!$projet || $total > ($pret ? 4 * taille_max() : 80 * 1024 * 1024)) throw new Refus('Ce zip ne vient pas du générateur.');
        sort($tout); return [$id, hash('sha256', implode("\n", $tout)), $pret];
    } finally { $z->close(); }
}
/** Le zip le plus gros accepté, et la place que tous les rallyes peuvent prendre : config.php, en Mo */
function taille_max(): int { return max(8, (int) config('taille_max')) * 1024 * 1024; }
function place_max(): int { return max(50, (int) config('place_max')) * 1024 * 1024; }
function octets(int $o): string { return $o >= 1e6 ? number_format($o / 1e6, 0, ',', ' ') . ' Mo' : max(1, (int) round($o / 1e3)) . ' Ko'; }
function chemin_envoi(int $compte, string $id): string { return DONNEES . '/' . secret() . "-envoi-$compte-$id.part"; }
/** Un morceau de plus, à sa place exacte. Rend ce qui est déjà arrivé : le launcher reprend de là */
function recevoir_morceau(int $compte, string $id, int $debut, string $m): int
{
    foreach (glob(DONNEES . '/' . secret() . '-envoi-*.part') ?: [] as $f) if (@filemtime($f) < time() - 86400 || strpos($f, "-envoi-$compte-") !== false && $f !== chemin_envoi($compte, $id)) @unlink($f);   // un seul envoi à la fois par pilote
    $h = fopen(chemin_envoi($compte, $id), 'c+b'); if (!$h) throw new RuntimeException('écriture du morceau');
    try {
        flock($h, LOCK_EX); $la = fstat($h)['size']; if ($debut !== $la) return $la;
        if ($la + strlen($m) > taille_max()) throw new Refus('Ce fichier est trop gros pour ce site (' . octets(taille_max()) . ' au plus).');
        fseek($h, $la); if (fwrite($h, $m) !== strlen($m)) { ftruncate($h, $la); throw new RuntimeException('plus de place sur le disque'); }
        fflush($h); return $la + strlen($m);
    } finally { flock($h, LOCK_UN); fclose($h); }
}
function chemin_zip(string $fichier): string { return DONNEES . '/' . secret() . "-$fichier.zip"; }
/** Le nom reste réservé à son auteur : personne ne peut republier son rallye à sa place */
function chemin_photo(string $fichier): string { return DONNEES . '/' . secret() . "-$fichier.jpg"; }
function retirer_rallye(array $r): void { foreach (tous('SELECT photo FROM fiches WHERE rallye = ?', [$r['id']]) as $f) if ($f['photo'] !== '') @unlink(chemin_photo($f['photo'])); foreach (['fiches', 'notes', 'versions'] as $t) q("DELETE FROM $t WHERE rallye = ?", [$r['id']]);
    q('DELETE FROM contenus WHERE rallye = ?', [$r['id']]); q("UPDATE rallyes SET fichier = '', octets = 0, empreinte = '' WHERE id = ?", [$r['id']]); if ($r['fichier'] !== '') @unlink(chemin_zip($r['fichier'])); }
function envoyer_zip(int $id): void
{
    $r = un('SELECT r.* FROM rallyes r JOIN comptes p ON p.id = r.compte WHERE r.id = ? AND p.banni = 0', [$id]);
    if (!$r || $r['fichier'] === '' || !is_file(chemin_zip($r['fichier']))) throw new Refus("Ce rallye n'est plus en ligne.");
    header('Content-Type: application/zip'); header('Content-Length: ' . filesize(chemin_zip($r['fichier']))); header('Content-Disposition: attachment; filename="' . $r['cle'] . '.zip"'); header('X-Content-Type-Options: nosniff'); header('X-Version: ' . $r['version']);
    // un gros fichier : ni limite de temps, ni gardé en mémoire, et les autres pages ne l'attendent pas
    @set_time_limit(0); if (session_status() === PHP_SESSION_ACTIVE) session_write_close(); while (ob_get_level() > 0) ob_end_clean();
    readfile(chemin_zip($r['fichier']));
}
function rallyes(): array
{
    $l = tous("SELECT r.id, r.cle, r.nom, r.octets, r.pret, r.maj, r.version, r.compte, p.pseudo, d.nom AS origine, a.pseudo AS origine_de FROM rallyes r JOIN comptes p ON p.id = r.compte LEFT JOIN rallyes d ON d.id = r.origine LEFT JOIN comptes a ON a.id = d.compte WHERE p.banni = 0 AND r.fichier <> '' ORDER BY r.maj DESC LIMIT 300");
    foreach ($l as &$r) {
        $r['quoi'] = $r['version'] > 1 ? (un('SELECT quoi FROM versions WHERE rallye = ? AND version = ?', [$r['id'], $r['version']])['quoi'] ?? '') : '';
        $r['notes'] = []; foreach (tous('SELECT nom, AVG(note) AS m, COUNT(*) AS n FROM notes WHERE rallye = ? GROUP BY nom', [$r['id']]) as $x) $r['notes'][$x['nom']] = [round((float) $x['m'], 1), (int) $x['n']];
        $r['routes'] = tous('SELECT o.id, o.piste, o.nom, o.variante, o.km, o.trace FROM contenus c JOIN routes o ON o.id = c.route WHERE c.rallye = ? ORDER BY o.piste', [$r['id']]);
        foreach ($r['routes'] as &$o) $o['trace'] = json_decode($o['trace'], true);
        unset($o);
    }
    return $l;
}
/** Le jeu donne ses pénalités un peu après l'arrivée. ms devient le total : l'horloge et les pénalités ; penalite vide : pas connues */
function penaliser(array $p, string $cle, $v): void
{
    $n = (int) nombre($v, 0, 3600000, 'pénalité'); $c = un('SELECT id FROM chronos WHERE cle = ? AND compte = ?', [$cle, $p['id']]); if (!$c) throw new Refus("Ce temps n'est plus sur le site.");
    q('UPDATE chronos SET ms = ms + ?, penalite = ? WHERE id = ? AND penalite IS NULL', [$n, $n, $c['id']]);
}
function dont_penalite(array $t): string { return $t['penalite'] === null ? '<small>pénalités non connues</small>' : ($t['penalite'] > 0 ? '<small class="perd">dont ' . number_format($t['penalite'] / 1000, 1, ',', '') . ' s de pénalité</small>' : ''); }
function temps(int $ms): string { return sprintf('%d:%02d.%03d', intdiv($ms, 60000), intdiv($ms, 1000) % 60, $ms % 1000); }

// ---------- la page d'une spéciale : elle appartient à l'auteur du rallye ----------
/** Le rallye en ligne qui contient cette piste */
function rallye_de(string $piste): ?array { return un("SELECT r.*, p.pseudo FROM rallyes r JOIN contenus c ON c.rallye = r.id JOIN routes o ON o.id = c.route JOIN comptes p ON p.id = r.compte WHERE o.piste = ? AND r.fichier <> '' ORDER BY r.id LIMIT 1", [$piste]); }
/** Une photo envoyée : redessinée ici, donc sans rien de caché, ni le lieu où elle a été prise */
function ranger_photo(array $f): string
{
    if (($f['error'] ?? 4) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new Refus(in_array($f['error'] ?? 4, [1, 2], true) ? 'Photo trop lourde pour cet hébergeur (' . ini_get('upload_max_filesize') . ' au plus).' : "La photo n'est pas arrivée.");
    $i = @getimagesize($f['tmp_name']); if (!$i || !in_array($i[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) throw new Refus('Il faut une photo JPEG, PNG ou WebP.');
    @ini_set('memory_limit', '384M'); $l = trim((string) ini_get('memory_limit')); $max = $l === '-1' ? PHP_INT_MAX : (int) $l * (['g' => 1 << 30, 'm' => 1 << 20, 'k' => 1 << 10][strtolower(substr($l, -1))] ?? 1);
    if ($i[0] < 1 || $i[1] < 1 || $i[0] * $i[1] > 50000000 || $i[0] * $i[1] * 5 + 40000000 > $max - memory_get_usage()) throw new Refus('Photo trop grande : réduisez-la, 1600 pixels de large suffisent.');
    $a = @imagecreatefromstring((string) file_get_contents($f['tmp_name'])); if (!$a) throw new Refus("Cette photo n'est pas lisible.");
    $o = $i[2] === IMAGETYPE_JPEG && function_exists('exif_read_data') ? (@exif_read_data($f['tmp_name'])['Orientation'] ?? 1) : 1;
    $k = min(1, 1600 / max($i[0], $i[1])); $w = max(1, (int) round($i[0] * $k)); $h = max(1, (int) round($i[1] * $k));
    $b = imagecreatetruecolor($w, $h); imagefill($b, 0, 0, imagecolorallocate($b, 16, 19, 21)); imagecopyresampled($b, $a, 0, 0, 0, 0, $w, $h, $i[0], $i[1]); unset($a);
    if ($t = [3 => 180, 6 => 270, 8 => 90][$o] ?? 0) $b = imagerotate($b, $t, 0);
    $n = bin2hex(random_bytes(16)); if (!imagejpeg($b, chemin_photo($n), 84)) throw new RuntimeException('écriture de la photo');
    return $n;
}

// ---------- les passages : le temps à chaque soixantième du parcours ----------
function lire_passages($p, int $ms): ?string
{
    if (!is_array($p) || count($p) !== 61 || !isset($p[60]) || $p[0] !== 0 || $p[60] !== $ms) return null;
    for ($i = 1; $i <= 60; $i++) if (!is_int($p[$i] ?? null) || $p[$i] < $p[$i - 1]) return null;
    return json_encode(array_values($p));
}
function a_la(array $p, float $f): float { $x = max(0, min(60, $f * 60)); $i = min(59, (int) floor($x)); return $p[$i] + ($p[$i + 1] - $p[$i]) * ($x - $i); }
function nb_secteurs(float $km): int { return max(3, min(6, (int) round($km / 2))); }
/** Tout ce qu'un pilote a fait, par spéciale et par voiture, dans l'ordre */
function parcours(int $compte): array
{
    $l = [];
    foreach (tous('SELECT c.*, o.nom, o.rallye, o.variante, o.km, o.numero FROM chronos c JOIN routes o ON o.id = c.route WHERE c.compte = ? ORDER BY c.fait, c.id', [$compte]) as $c) $l[$c['route'] . '|' . $c['voiture']][] = $c;
    return $l;
}

// ---------- Steam (OpenID 2.0) : le mot de passe ne se tape que chez Steam, qui nous rend un identifiant ----------
/** Les adresses d'essai ne valent que sur le petit serveur de développement de PHP */
function essai(string $n): string { return PHP_SAPI === 'cli-server' ? (string) getenv($n) : ''; }
function steam_url(): string { return essai('ACR_TEST_STEAM') ?: 'https://steamcommunity.com/openid/login'; }
function steam_possible(): bool { return function_exists('curl_init') || ini_get('allow_url_fopen') && extension_loaded('openssl'); }
/**
 * L'adresse du site. Le navigateur l'annonce, mais on ne le croit qu'une fois : sinon, une connexion Steam faite sur un autre
 * site pourrait être rejouée ici, en se faisant passer pour lui. Elle est retenue à la première connexion réussie.
 */
function adresse(): string
{
    if (config('adresse') !== '') return rtrim((string) config('adresse'), '/') . '/';
    return adresse_retenue() ?: adresse_vue();
}
function adresse_vue(): string
{
    $h = preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/D', $_SERVER['HTTP_HOST'] ?? '') ? strtolower($_SERVER['HTTP_HOST']) : 'localhost';
    return (https() ? 'https' : 'http') . "://$h" . dossier();
}
function dossier(): string { return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/'; }
function adresse_retenue(): string { $f = DONNEES . '/' . secret() . '.adresse'; return is_file($f) ? trim((string) file_get_contents($f)) : ''; }
function retenir_adresse(): void { if (config('adresse') === '' && adresse_retenue() === '') file_put_contents(DONNEES . '/' . secret() . '.adresse', adresse_vue(), LOCK_EX); }
function sur(string $a): bool { return strncmp($a, 'https://', 8) === 0 || preg_match('#^http://(localhost|127\.0\.0\.1)[:/]#', $a) === 1; }
function steam_depart(): string
{
    if (!sur(adresse())) throw new Refus('Ouvrez ce site par son adresse en https:// : sans elle, votre connexion pourrait être volée. Si vous y êtes déjà, remplissez « adresse » dans config.php.');
    $etat = bin2hex(random_bytes(16)); $_SESSION['steam_retour'] = $r = adresse() . 'index.php?p=retour&etat=' . $etat; $c = 'http://specs.openid.net/auth/2.0';
    return steam_url() . '?' . http_build_query(['openid.ns' => $c, 'openid.mode' => 'checkid_setup', 'openid.return_to' => $r, 'openid.realm' => adresse(), 'openid.identity' => "$c/identifier_select", 'openid.claimed_id' => "$c/identifier_select"]);
}
/** Le nom affiché sur le profil Steam ; '' s'il n'arrive pas */
function nom_steam(string $id): string
{
    $x = lire_page(essai('ACR_TEST_PROFIL') ?: "https://steamcommunity.com/profiles/$id/?xml=1");
    if (!preg_match('#<steamID>\s*(?:<!\[CDATA\[(.*?)\]\]>|([^<]*))\s*</steamID>#su', $x, $m)) return '';
    $n = html_entity_decode($m[1] !== '' ? $m[1] : ($m[2] ?? ''), ENT_QUOTES, 'UTF-8');
    return texte(preg_replace('/[\p{C}\p{Zl}\p{Zp}]+/u', '', $n), 24);
}
/** Deux pilotes peuvent s'appeler pareil chez Steam : ici, le second devient « Nom 2 » */
function pseudo_libre(string $p, int $moi): string
{
    if (mb_strlen($p) < 1) $p = 'Pilote'; $q = $p;
    for ($i = 2; $i < 1000; $i++) { $l = un('SELECT id FROM comptes WHERE cle = ?', [cle_pseudo($q)]); if (!$l || (int) $l['id'] === $moi) return $q; $q = mb_substr($p, 0, 20) . ' ' . $i; }
    throw new Refus('Ce pseudo est déjà pris.');
}
/** Le pseudo suit le nom de Steam */
function suivre_steam(array $c, ?string $nom = null): array
{
    if (!$c['steam']) return $c; if ($c['passe'] !== '') q("UPDATE comptes SET passe = '' WHERE id = ?", [$c['id']]); $nom ??= nom_steam($c['steam']); if ($nom === '') return $c;
    $p = pseudo_libre($nom, (int) $c['id']); if ($p === $c['pseudo'] || preg_match('/^' . preg_quote(mb_substr($nom, 0, 20), '/') . ' \d{1,3}$/u', $c['pseudo']) && $p !== $nom) return $c;
    try { q('UPDATE comptes SET pseudo = ?, cle = ? WHERE id = ?', [$p, cle_pseudo($p), $c['id']]); } catch (PDOException $e) { return $c; }
    return ['pseudo' => $p, 'cle' => cle_pseudo($p)] + $c;
}
function invitation_ok(): bool { $i = trim((string) config('invitation')); return $i === '' || hash_equals($i, trim((string) ($_SESSION['invitation'] ?? ''))); }
function lire_page(string $url): string
{
    if (function_exists('curl_init')) { $c = curl_init($url); curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_USERAGENT => 'ACR-Simple-Launcher-site', CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_PROTOCOLS => essai('ACR_TEST_PROFIL') ? CURLPROTO_HTTP : CURLPROTO_HTTPS]); $r = curl_exec($c); return is_string($r) ? $r : ''; }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['header' => 'User-Agent: ACR-Simple-Launcher-site', 'timeout' => 8]])); return is_string($r) ? $r : '';
}
/** Deux comptes de la même personne : tout passe dans le premier */
function reunir_comptes(array $garde, array $part): void
{
    $a = (int) $garde['id']; $b = (int) $part['id']; $steam = $part['steam'];
    foreach (['inscrits', 'tentatives'] as $t) { try { q("UPDATE $t SET compte = ? WHERE compte = ?", [$a, $b]); } catch (PDOException $e) { q("DELETE FROM $t WHERE compte = ?", [$b]); } }
    foreach (['chronos', 'rallyes', 'jetons', 'championnats', 'autos'] as $t) q("UPDATE $t SET compte = ? WHERE compte = ?", [$a, $b]); q('DELETE FROM notes WHERE compte = ?', [$b]); q('DELETE FROM comptes WHERE id = ?', [$b]);
    q("UPDATE comptes SET steam = ?, passe = '', admin = ?, modo = ?, partage = ? WHERE id = ?", [$steam, $garde['admin'] || $part['admin'] ? 1 : 0, $garde['modo'] || $part['modo'] ? 1 : 0, $garde['partage'] || $part['partage'] ? 1 : 0, $a]);
}
function poster(string $url, array $champs): string
{
    if (function_exists('curl_init')) {
        $c = curl_init($url); curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($champs), CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'ACR-Simple-Launcher-site', CURLOPT_FOLLOWLOCATION => false]);
        $r = curl_exec($c); return is_string($r) ? $r : '';
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\nUser-Agent: ACR-Simple-Launcher-site", 'content' => http_build_query($champs), 'timeout' => 15, 'follow_location' => 0]]));
    return is_string($r) ? $r : '';
}
/** Le retour de Steam : tout est revérifié auprès de lui, et chaque réponse ne sert qu'une fois */
function steam_retour(): string
{
    $g = fn(string $k): string => is_string($_GET["openid_$k"] ?? null) ? $_GET["openid_$k"] : '';
    $attendu = $_SESSION['steam_retour'] ?? ''; unset($_SESSION['steam_retour']);
    if ($attendu === '' || $g('mode') !== 'id_res' || !hash_equals($attendu, $g('return_to')) || $g('op_endpoint') !== steam_url() || substr($attendu, -32) !== ($_GET['etat'] ?? '')) throw new Refus('La connexion Steam a été interrompue : recommencez.');
    if (array_diff(['op_endpoint', 'claimed_id', 'identity', 'return_to', 'response_nonce', 'assoc_handle'], explode(',', $g('signed')))) throw new Refus('Réponse de Steam incomplète.');
    if (!preg_match('#^https://steamcommunity\.com/openid/id/(7656\d{13})$#', $g('claimed_id'), $m) || $g('identity') !== $g('claimed_id')) throw new Refus('Compte Steam illisible.');
    $c = []; foreach ($_GET as $k => $v) if (strncmp((string) $k, 'openid_', 7) === 0 && is_string($v)) $c['openid.' . substr((string) $k, 7)] = $v; $c['openid.mode'] = 'check_authentication';
    if (!preg_match('/^is_valid\s*:\s*true\s*$/m', poster(steam_url(), $c))) throw new Refus("Steam n'a pas confirmé la connexion. Réessayez ; si cela dure, l'hébergeur du site bloque peut-être Steam.");
    limite('nonce' . $g('response_nonce'), 1, 86400, 'Cette connexion a déjà servi : recommencez.');
    return $m[1];
}

