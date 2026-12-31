// ACR Simple Launcher : le programme. launcher.ps1 le compile et le lance ; la fenêtre est une page (web/), servie ici.
// Le chrono se lit dans la mémoire partagée que le jeu publie (celle d'Assetto Corsa) : rien n'est modifié dans le jeu.
// Repères de lecture : acr-telemetry (jixy2012, MIT) et acr-daily (Ngoc Khanh Nguyen, MIT). Ouverture directe d'une
// spéciale : les scripts d'ACR Map Generator (icq4ever, MIT ou Apache-2.0), comme son « Test play ».
using System;
using System.Collections.Generic;
using System.Diagnostics;
using System.Globalization;
using System.IO;
using System.IO.Compression;
using System.IO.MemoryMappedFiles;
using System.Linq;
using System.Net;
using System.Net.Http;
using System.Runtime.InteropServices;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;
using System.Threading;

namespace AcrLauncher
{
    public class Refus : Exception { public Refus(string m) : base(m) { } }

    // ---------- le chrono ----------
    public struct Image   // un instant du jeu
    {
        public double T; public int Paquet; public int Ms; public float Distance, X, Y, Z, Vitesse; public string Voiture, Piste;
    }
    public class Fini { public int Ms; public double Parcouru; public int Remises; public bool DepuisDepart; public string Voiture, Piste; public int[] Passages; }

    /// Le jeu ne dit pas « arrivée » : son horloge s'arrête à la ligne alors que la voiture roule encore. En pause, les deux s'arrêtent.
    public class Chrono
    {
        public const double Roule = 20;       // m après le dernier tic de l'horloge : c'est l'arrivée
        public const int Mini = 15000;        // ms ; en dessous, ce n'est pas une spéciale
        const double Saut = 40;               // m d'un coup : la voiture a été remise en piste
        bool _enCours, _depart, _dit; int _ms = -1, _remises; double _dTic, _dDepart, _t; float _x, _y, _z; bool _place; string _piste, _voiture; readonly List<(double, int)> _route = new List<(double, int)>();
        public double Metres => _dTic - _dDepart;
        public bool EnCours => _enCours && !_dit;
        public int Ms => _ms;
        /// Le temps à chaque soixantième du parcours : la distance varie un peu d'un passage à l'autre, la part du chemin non
        int[] Passages()
        {
            double tout = _dTic - _dDepart; if (tout < 200 || _route.Count < 20) return null;
            var l = new List<(double, int)>(_route); if (l[l.Count - 1].Item1 < tout) l.Add((tout, _ms)); var p = new int[61]; int k = 0;
            for (int i = 1; i < 60; i++)
            {
                double d = tout * i / 60; while (k < l.Count - 2 && l[k + 1].Item1 < d) k++;
                double x = l[k + 1].Item1 - l[k].Item1; p[i] = (int)Math.Round(l[k].Item2 + (x <= 0 ? 0 : (d - l[k].Item1) / x) * (l[k + 1].Item2 - l[k].Item2)); if (p[i] < p[i - 1]) p[i] = p[i - 1];
            }
            p[60] = _ms; return p;
        }
        public Fini Voir(Image i)
        {
            if (i.Ms < 0 || string.IsNullOrEmpty(i.Piste)) { _enCours = false; _place = false; _ms = -1; return null; }
            bool autre = i.Piste != _piste || i.Voiture != _voiture;
            if (autre || i.Ms < _ms - 500 || _ms < 0)   // nouvelle spéciale, ou recommencée
            {
                _piste = i.Piste; _voiture = i.Voiture; _enCours = false; _dit = false; _remises = 0; _place = false;
                _depart = i.Ms <= 1500; _ms = i.Ms; _dTic = _dDepart = i.Distance; _t = i.T;
                return null;
            }
            if (i.Ms > _ms)
            {
                if (!_enCours) { _enCours = true; _dDepart = i.Distance; _remises = 0; _place = false; _route.Clear(); _route.Add((0, 0)); }
                if (_place && i.T - _t < 0.5)
                {
                    double d = Math.Sqrt((i.X - _x) * (i.X - _x) + (i.Y - _y) * (i.Y - _y) + (i.Z - _z) * (i.Z - _z));
                    if (d > Saut + 100 * (i.T - _t)) _remises++;
                }
                _ms = i.Ms; _dTic = i.Distance;
                _x = i.X; _y = i.Y; _z = i.Z; _place = true; _t = i.T;
                if (_dTic - _dDepart >= _route[_route.Count - 1].Item1 + 5) _route.Add((_dTic - _dDepart, _ms));
                return null;
            }
            if (!_enCours || _dit || _ms < Mini || i.Distance - _dTic < Roule || i.T - _t < 0.5) return null;
            _dit = true;
            return new Fini { Ms = _ms, Parcouru = _dTic - _dDepart, Remises = _remises, DepuisDepart = _depart, Passages = Passages(), Voiture = _voiture, Piste = _piste };
        }
    }

    /// Les pages acpmf_* du jeu, en lecture seule. Sous test : des fichiers du même nom dans un dossier.
    public class Memoire : IDisposable
    {
        readonly string _dossier; MemoryMappedFile[] _f; MemoryMappedViewAccessor[] _v; int _paquet = -1, _paquetP = -1; double _change;
        static readonly string[] Noms = { "acpmf_graphics", "acpmf_physics", "acpmf_static" }; static readonly int[] Tailles = { 268, 32, 200 };
        public Memoire(string dossier) { _dossier = dossier; }
        public bool Ouverte => _v != null;
        bool Ouvrir()
        {
            var f = new List<MemoryMappedFile>(); var v = new List<MemoryMappedViewAccessor>();
            try
            {
                for (int i = 0; i < 3; i++)
                {
                    if (_dossier != null) f.Add(MemoryMappedFile.CreateFromFile(new FileStream(Path.Combine(_dossier, Noms[i]), FileMode.Open, FileAccess.Read, FileShare.ReadWrite), null, 0, MemoryMappedFileAccess.Read, HandleInheritability.None, false));
#pragma warning disable CA1416
                    else f.Add(MemoryMappedFile.OpenExisting("Local\\" + Noms[i], MemoryMappedFileRights.Read));   // jamais créée ici : absente, le jeu n'est pas là
#pragma warning restore CA1416
                    v.Add(f[i].CreateViewAccessor(0, Tailles[i], MemoryMappedFileAccess.Read));
                }
                _f = f.ToArray(); _v = v.ToArray(); return true;
            }
            catch { foreach (var x in v) x.Dispose(); foreach (var x in f) x.Dispose(); return false; }
        }
        static string Texte(byte[] b, int de, int car) { var s = Encoding.Unicode.GetString(b, de, 2 * car); int n = s.IndexOf('\0'); return (n < 0 ? s : s.Substring(0, n)).Trim(); }
        public static int Horloge(string s)
        {
            if (string.IsNullOrEmpty(s)) return -1;
            var p = s.Split(':'); double t = 0;
            foreach (var x in p) { if (!double.TryParse(x.Replace(',', '.'), NumberStyles.Float, CultureInfo.InvariantCulture, out double n) || n < 0) return -1; t = t * 60 + n; }
            return (int)Math.Round(t * 1000);
        }
        public Image? Lire(double t)
        {
            if (_v == null) { if (!Ouvrir()) return null; _paquet = _paquetP = -1; _change = t; }
            var b = new byte[3][];
            for (int i = 0; i < 3; i++) { b[i] = new byte[Tailles[i]]; _v[i].ReadArray(0, b[i], 0, Tailles[i]); }
            int p = BitConverter.ToInt32(b[0], 0), pp = BitConverter.ToInt32(b[1], 0);
            if (p != _paquet || pp != _paquetP) { _paquet = p; _paquetP = pp; _change = t; }
            else if (t - _change > 8) { Dispose(); return null; }   // le jeu est parti : notre vue garderait sa dernière page
            return new Image
            {
                T = t, Paquet = p, Ms = Horloge(Texte(b[0], 12, 15)), Distance = BitConverter.ToSingle(b[0], 156),
                X = BitConverter.ToSingle(b[0], 256), Y = BitConverter.ToSingle(b[0], 260), Z = BitConverter.ToSingle(b[0], 264),
                Vitesse = BitConverter.ToSingle(b[1], 28), Voiture = Texte(b[2], 68, 33), Piste = Texte(b[2], 134, 33)
            };
        }
        public void Dispose() { if (_v != null) { foreach (var x in _v) x.Dispose(); foreach (var x in _f) x.Dispose(); } _v = null; _f = null; }
    }

    // ---------- Windows ----------
    static class Win
    {
        [DllImport("kernel32.dll", CharSet = CharSet.Unicode, SetLastError = true)] static extern IntPtr CreateFileW(string n, uint a, uint s, IntPtr sec, uint c, uint f, IntPtr t);
        [DllImport("kernel32.dll")] static extern bool CloseHandle(IntPtr h);
        [DllImport("kernel32.dll")] public static extern uint GetOEMCP();
        [DllImport("ntdll.dll")] static extern int NtQueryInformationFile(IntPtr h, IntPtr[] io, IntPtr[] buf, uint n, int classe);
        /// Le jeu tient-il ce fichier ouvert ? (seuls ses attributs sont demandés : l'ouverture ne gêne personne)
        public static bool Tenu(string f, HashSet<int> pids)
        {
            var h = CreateFileW(f, 0x80, 7, IntPtr.Zero, 3, 0, IntPtr.Zero);
            if (h == new IntPtr(-1)) return false;
            try
            {
                var b = new IntPtr[130];
                if (NtQueryInformationFile(h, new IntPtr[2], b, (uint)(130 * IntPtr.Size), 47) != 0) return false;
                long n = Math.Min(129, b[0].ToInt64() & 0xFFFFFFFF);
                for (int i = 0; i < n; i++) if (pids.Contains((int)b[1 + i].ToInt64())) return true;
                return false;
            }
            finally { CloseHandle(h); }
        }
#pragma warning disable CA1416
        public static object Registre(string cle, string nom) { try { using var k = Microsoft.Win32.Registry.CurrentUser.OpenSubKey(cle); return k?.GetValue(nom); } catch { return null; } }
#pragma warning restore CA1416
    }

    public class Launcher
    {
        const string Prefixe = "zz_acrmg", Lien = "zz_acrmg_play", Paquet = "zz_acrmg_play_9_P"; const int Steam = 3917090;
        static readonly string[] Programmes = { "acr", "acr-win64-shipping" };
        static readonly bool W = OperatingSystem.IsWindows();
        static readonly JsonSerializerOptions Joli = new JsonSerializerOptions { WriteIndented = true, TypeInfoResolver = new System.Text.Json.Serialization.Metadata.DefaultJsonTypeInfoResolver(), Encoder = System.Text.Encodings.Web.JavaScriptEncoder.UnsafeRelaxedJsonEscaping };
        static readonly string[] Meteos = { "clear", "lightClouds", "heavyClouds", "lightFog", "heavyFog", "lightRain", "heavyRain", "storm", "lightSnow", "heavySnow", "blizzard" };
        readonly string _ici, _donnees, _jeton; readonly string _test; readonly Stopwatch _t = Stopwatch.StartNew(); readonly object _verrou = new object();
        HttpListener _ecoute; public string Adresse; volatile bool _fin; long _vu;
        readonly List<string> _journal = new List<string>();

        public Launcher(string ici, string donnees)
        {
            _ici = ici; _donnees = donnees; Directory.CreateDirectory(donnees); try { _version = File.ReadAllText(Path.Combine(ici, "version.txt")).Trim(); } catch (IOException) { }
            _test = Environment.GetEnvironmentVariable("ACRSL_TEST");   // les essais, hors de Windows
            _jeton = Convert.ToHexString(RandomNumberGenerator.GetBytes(16));
            _chronos = LireJson(F("chronos.json")) as JsonArray ?? new JsonArray();
            _reglages = LireJson(F("reglages.json")) as JsonObject ?? new JsonObject();
        }
        string F(string n) => Path.Combine(_donnees, n);
        static JsonNode LireJson(string f)
        {
            try { return File.Exists(f) ? JsonNode.Parse(File.ReadAllText(f)) : null; }
            catch (JsonException) { try { File.Copy(f, f + ".illisible", true); } catch { } return null; }
            catch (IOException) { return null; }
        }
        static void Ecrire(string f, JsonNode n) { File.WriteAllText(f + ".tmp", n.ToJsonString(Joli)); File.Move(f + ".tmp", f, true); }
        void Note(string s) { lock (_journal) { _journal.Add($"{DateTime.Now:HH:mm:ss} {s}"); if (_journal.Count > 400) _journal.RemoveRange(0, 100); } }
        static string S(JsonNode n) => n is JsonValue v && v.TryGetValue(out string s) ? s : null;
        static double Nb(JsonNode n, double defaut) => n is JsonValue v ? (v.TryGetValue(out double d) ? d : v.TryGetValue(out int i) ? i : v.TryGetValue(out long l) ? l : defaut) : defaut;   // un nombre posé ici garde son type, un nombre relu non

        // ---------- où sont les choses ----------
        readonly JsonObject _reglages;
        static string CheminReglagesAppli()
        {
            var home = Environment.GetEnvironmentVariable("ACRMG_HOME");
            return home != null ? Path.Combine(home, "data", "settings.json") : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "ACRMapGenerator", "settings.json");
        }
        JsonObject ReglagesAppli() => LireJson(CheminReglagesAppli()) as JsonObject ?? new JsonObject();
        static bool EstJeu(string d) => d != null && Directory.Exists(Path.Combine(d, "acr", "Content", "Paks"));
        string _jeu;
        string Jeu()
        {
            if (EstJeu(_jeu)) return _jeu;
            var essais = new List<string> { S(_reglages["jeu"]), S(ReglagesAppli()["acr_dir"]) };
            if (W)
            {
                var steam = new[] { Win.Registre(@"Software\Valve\Steam", "SteamPath") as string, @"C:\Program Files (x86)\Steam", @"C:\Program Files\Steam" };
                foreach (var s in steam.Where(x => x != null))
                {
                    var libs = new List<string> { s }; var vdf = Path.Combine(s, "steamapps", "libraryfolders.vdf");
                    if (File.Exists(vdf)) foreach (Match m in Regex.Matches(File.ReadAllText(vdf), "\"path\"\\s+\"([^\"]+)\"")) libs.Add(m.Groups[1].Value.Replace(@"\\", @"\"));
                    essais.AddRange(libs.Select(l => Path.Combine(l, "steamapps", "common", "Assetto Corsa Rally")));
                }
                foreach (char c in "CDEFGH") { essais.Add($@"{c}:\SteamLibrary\steamapps\common\Assetto Corsa Rally"); essais.Add($@"{c}:\Steam\steamapps\common\Assetto Corsa Rally"); }
            }
            return _jeu = essais.FirstOrDefault(EstJeu);
        }
        string Travail() { var w = S(ReglagesAppli()["builder_work"]); return w != null && Directory.Exists(w) ? w : null; }
        string Appli()
        {
            var a = new[] { S(_reglages["appli"]), _test != null ? Path.Combine(_test, "appli") : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "Programs", "ACR Map Generator") };
            return a.FirstOrDefault(x => x != null && File.Exists(Path.Combine(x, "_internal", "builder", "scripts", "play-session.ps1")));
        }
        string Outil() { var f = _test != null ? Path.Combine(_test, "partage.ps1") : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "ACR Simple Special Generator", "partage.ps1"); return File.Exists(f) ? f : null; }
        string Mods() { var j = Jeu(); return j == null ? null : Path.Combine(j, "acr", "Content", "Paks", "~mods"); }
        HashSet<int> Pids()
        {
            if (_test != null) return File.Exists(Path.Combine(_test, "jeu.pid")) ? new HashSet<int> { 1 } : new HashSet<int>();
            var r = new HashSet<int>();
            foreach (var p in Process.GetProcesses()) { using (p) if (Programmes.Contains(p.ProcessName.ToLowerInvariant())) r.Add(p.Id); }
            return r;
        }

        // ---------- les spéciales du générateur ----------
        readonly Dictionary<string, (long, JsonObject)> _ir = new Dictionary<string, (long, JsonObject)>();
        /// Ce qu'on montre d'un stage.json, qui peut peser des dizaines de Mo : lu au fil, le reste est sauté
        static JsonObject LireIr(string f)
        {
            var o = new JsonObject(); var lit = new Utf8JsonReader(File.ReadAllBytes(f)); lit.Read();
            while (lit.Read() && lit.TokenType == JsonTokenType.PropertyName)
            {
                var n = lit.GetString(); lit.Read();
                if (n == "name" || n == "variants" || n == "total_distance_m" || n == "centreline" || n == "difficulty" || n == "surface" || n == "surface_mix") o[n] = JsonNode.Parse(ref lit); else lit.Skip();
            }
            var pts = new JsonArray(); var c = o["centreline"] as JsonArray;
            if (c != null) { int pas = Math.Max(1, c.Count / 160); for (int i = 0; i < c.Count; i += pas) pts.Add(new JsonArray(Math.Round(Nb(c[i][0], 0)), Math.Round(Nb(c[i][2], 0)), Math.Round(Nb(c[i][1], 0)))); }
            o.Remove("centreline"); o["trace"] = pts;
            return o;
        }
        JsonObject Ir(string dir)
        {
            var f = Path.Combine(dir, "stage.json"); if (!File.Exists(f)) return null;
            long quand = File.GetLastWriteTimeUtc(f).Ticks;
            lock (_ir)
            {
                if (_ir.TryGetValue(f, out var v) && v.Item1 == quand) return v.Item2;
                JsonObject o; try { o = LireIr(f); } catch (Exception e) when (e is JsonException || e is IOException || e is InvalidOperationException) { return null; }
                o["version"] = Version(dir); _ir[f] = (quand, o); return o;
            }
        }
        /// Terre, asphalte, neige : du plus long au plus court
        static string Sol(JsonObject ir)
        {
            var noms = new[] { ("Gravel", "Terre"), ("Tarmac", "Asphalte"), ("Snow", "Neige") }; var mix = ir?["surface_mix"] as JsonObject;
            var l = mix == null ? new List<string>() : noms.Select(n => (n.Item2, Nb(mix.FirstOrDefault(x => x.Key.Equals(n.Item1, StringComparison.OrdinalIgnoreCase)).Value, 0))).Where(x => x.Item2 >= 10).OrderByDescending(x => x.Item2).Select(x => x.Item1).ToList();
            if (l.Count == 0 && S(ir?["surface"]) is string s) l = noms.Where(n => s.Contains(n.Item1, StringComparison.OrdinalIgnoreCase)).Select(n => n.Item2).ToList();
            return l.Count == 0 ? null : string.Join(" et ", l.Select((x, i) => i == 0 ? x : x.ToLowerInvariant()));
        }
        JsonArray _officielles;
        /// Les spéciales du jeu lui-même : une liste tenue ici, chacune avec le nom que lui donne le jeu
        List<JsonObject> Officielles()
        {
            _officielles ??= LireJson(Path.Combine(_ici, "speciales-jeu.json")) as JsonArray ?? new JsonArray(); if (Jeu() == null) return new List<JsonObject>();
            return _officielles.Select(o => { string id = S(o["row"]); bool suede = id.StartsWith("Sweden"); return new JsonObject { ["id"] = id, ["nom"] = S(o["nom"]), ["rallye"] = S(o["rallye"]) + ", " + S(o["speciale"]), ["officielle"] = true, ["sol"] = S(o["sol"]), ["variantes"] = new JsonArray(new JsonObject { ["row"] = id, ["nom"] = "Complète", ["km"] = Nb(o["km"], 0), ["inverse"] = false }), ["neige"] = suede || id.StartsWith("MonteCarlo") || id.StartsWith("Weles"), ["pluie"] = !suede, ["version"] = "jeu" }; }).ToList();
        }
        List<JsonObject> Speciales()
        {
            var sortie = Officielles(); var w = Travail(); var mods = Mods();
            if (w == null || mods == null) return sortie;
            var etat = LireJson(Path.Combine(w, "acr", "install", "state.json")); var souvenirs = LireJson(F("souvenirs.json")) as JsonObject ?? new JsonObject();
            foreach (var n in etat?["ids"] as JsonArray ?? new JsonArray())
            {
                var id = S(n); if (id == null || !Regex.IsMatch(id, "^[A-Za-z0-9_]+$")) continue;
                var spec = LireJson(Path.Combine(w, "acr", "specs-ir", id.ToLowerInvariant() + ".json"));
                if (spec == null || !File.Exists(Path.Combine(mods, $"{Prefixe}_s_{id.ToLowerInvariant()}_P.utoc"))) continue;
                var ird = S(spec["IrDir"]); var ir = ird == null ? null : Ir(ird) ?? souvenirs[id] as JsonObject;
                var noms = (ir?["variants"] as JsonArray ?? new JsonArray()).Where(v => S(v?["name"]) != null).GroupBy(v => S(v["name"])).ToDictionary(g => g.Key, g => S(g.First()["label"]));
                var va = new JsonArray();
                foreach (var v in spec["Variants"] as JsonArray ?? new JsonArray())
                {
                    var q = S(v?["Ir"]) ?? "";
                    if (S(v?["Row"]) == null) continue;
                    va.Add(new JsonObject { ["row"] = S(v["Row"]), ["nom"] = q == "" ? "Complète" : noms.GetValueOrDefault(q) ?? q, ["km"] = Nb(v["Length"], 0), ["inverse"] = (ir?["variants"] as JsonArray)?.Any(x => S(x?["name"]) == q && x["reverse"] is JsonValue b && b.TryGetValue(out bool oui) && oui) == true });
                }
                if (va.Count == 0) continue;
                var projet = ird == null ? null : Path.GetFileName(Projet(ird)); var fiche = ird == null ? null : Path.Combine(ird, "stage.json"); double depuis = projet == null ? 0 : Nb(Suivi(projet)?["depuis"], 0);
                var region = S(spec["Weather"]) ?? "Wales";
                sortie.Add(new JsonObject
                {
                    ["id"] = id, ["nom"] = S(ir?["name"]) ?? id, ["rallye"] = S(spec["Location"]?["PlateName"]) ?? S(spec["Location"]?["Name"]) ?? "", ["variantes"] = va,
                    ["neige"] = region != "Greece", ["trace"] = ir?["trace"]?.DeepClone(), ["ir"] = ird, ["projet"] = projet, ["sol"] = Sol(ir), ["refaire"] = depuis > 0 && (!File.Exists(fiche) || File.GetLastWriteTimeUtc(fiche).Ticks < depuis), ["version"] = S(ir?["version"]), ["difficulte"] = ir?["difficulty"]?["level"]?.DeepClone()
                });
            }
            return sortie;
        }
        JsonArray Voitures()
        {
            var w = Travail(); var a = (w == null ? null : LireJson(Path.Combine(w, "acr", "play", "cars.json"))?["cars"]) as JsonArray;
            return (a != null && a.Count > 0 ? a : (JsonArray)JsonNode.Parse(File.ReadAllText(Path.Combine(_ici, "voitures.json")))).DeepClone() as JsonArray;
        }
        /// La route sur laquelle on roule vraiment : une bosse aplanie change le chrono
        static string Version(string ir)
        {
            try { using var s = File.OpenRead(Path.Combine(ir, "collision.glb")); return Convert.ToHexString(SHA256.HashData(s)).Substring(0, 12).ToLowerInvariant(); } catch { return null; }
        }

        // ---------- lancer ----------
        string _etape = "", _erreur = "", _avis = ""; bool _occupe; JsonObject _session; Process _proc;
        int Commande(string[] args, Dictionary<string, string> env, string dossier, StringBuilder dit) => Lancer(Environment.ProcessPath, new[] { "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass" }.Concat(args), env, dossier, dit);
        int Lancer(string programme, IEnumerable<string> args, Dictionary<string, string> env, string dossier, StringBuilder dit)
        {
            var i = new ProcessStartInfo(programme) { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true, RedirectStandardInput = true, WorkingDirectory = dossier, StandardOutputEncoding = Encoding.Latin1, StandardErrorEncoding = Encoding.Latin1 };
            foreach (var a in args) i.ArgumentList.Add(a);
            foreach (var e in env) i.Environment[e.Key] = e.Value;
            Process p;
            try { p = Process.Start(i); } catch (System.ComponentModel.Win32Exception e) { Note(e.Message); throw new Refus($"Windows n'a pas lancé {Path.GetFileName(programme)}. Un antivirus l'a peut-être bloqué."); }
            lock (_verrou) _proc = p;
            void Ligne(object s, DataReceivedEventArgs e) { if (string.IsNullOrWhiteSpace(e.Data)) return; var l = Regex.Replace(Texte(e.Data), "\x1b\\[[0-9;?]*[A-Za-z]", ""); Note("  " + l); lock (dit) dit.AppendLine(l); }
            p.OutputDataReceived += Ligne; p.ErrorDataReceived += Ligne; p.BeginOutputReadLine(); p.BeginErrorReadLine(); p.StandardInput.Close();
            p.WaitForExit(); lock (_verrou) _proc = null;
            return p.ExitCode;
        }
        /// Une ligne d'un script, lue octet par octet : de l'UTF-8, ou les caractères de la console de Windows
        static string Texte(string octets)
        {
            var b = Encoding.Latin1.GetBytes(octets); if (b.All(x => x < 128)) return octets;
            try { return new UTF8Encoding(false, true).GetString(b); } catch (DecoderFallbackException) { }
            try { return CodePagesEncodingProvider.Instance.GetEncoding(W ? (int)Win.GetOEMCP() : 850)?.GetString(b) ?? octets; } catch (Exception e) when (e is ArgumentException || e is NotSupportedException) { return octets; }
        }
        /// La description du jeu dont les outils du générateur ont besoin (.usmap) : celle de la version installée. L'appli la leur
        /// indique ; sans elle, ils la cherchent dans C:\Dumper-7. Outil : le chercheur est-il là ? S'il l'est et ne trouve rien, elle manque
        (string Fichier, bool Outil) Description(string jeu, string travail, string appli)
        {
            var pret = Path.Combine(appli, "_internal", "prebuilt"); var outil = Path.Combine(File.Exists(Path.Combine(pret, "acr-ref", "acr-ref.exe")) ? pret : Path.Combine(travail, "bin"), "bin", "acr-mappings.exe");
            if (!File.Exists(outil)) return (null, false);
            try
            {
                var i = new ProcessStartInfo(outil) { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, StandardOutputEncoding = Encoding.UTF8, WorkingDirectory = travail };
                foreach (var a in new[] { "path", "--unvalidated", "--game", jeu, "--cache-dir", Path.Combine(travail, "mappings") }) i.ArgumentList.Add(a);
                using var p = Process.Start(i); var lu = p.StandardOutput.ReadToEndAsync(); if (!p.WaitForExit(20000)) { p.Kill(); return (null, true); }
                var f = lu.Result.Split('\n').Select(x => x.Trim()).LastOrDefault(x => x != ""); if (p.ExitCode != 0 || f == null || !File.Exists(f)) return (null, true);
                var v = (LireJson(Path.ChangeExtension(f, ".json")) as JsonObject)?["validated"] as JsonObject; if (v != null && v["ok"]?.ToString() != "true") return (null, true);
                return (f, true);
            }
            catch (Exception e) when (e is System.ComponentModel.Win32Exception || e is IOException || e is InvalidOperationException) { Note("description du jeu : " + e.Message); return (null, true); }
        }
        Dictionary<string, string> Milieu(string jeu, string travail, string appli)
        {
            var e = new Dictionary<string, string> { ["ACR_GAME_DIR"] = jeu, ["ACRXS_WORK"] = travail, ["ACRXS_PREFIX"] = Prefixe, ["ACRXS_CONTENT_ROOT"] = "AcrMg" };
            if (File.Exists(Path.Combine(appli, "_internal", "prebuilt", "acr-ref", "acr-ref.exe"))) e["ACRXS_TOOLS_READY"] = "1";
            var d = Description(jeu, travail, appli).Fichier; if (d != null) e["ACR_USMAP"] = d;
            return e;
        }
        /// Un lien resté dans ~mods enverrait chaque départ du jeu sur cette session. Le lien seul : ce qu'il montre reste
        void Nettoyer()
        {
            var m = Mods(); if (m == null) return; var l = new DirectoryInfo(Path.Combine(m, Lien));
            if (l.Exists && l.Attributes.HasFlag(FileAttributes.ReparsePoint)) l.Delete();
        }
        int _faites;   // la page relit ses listes quand il change
        void Tache(string etape, Action faire)
        {
            lock (_verrou) { if (_occupe) throw new Refus("Patientez : le launcher termine autre chose."); _occupe = true; _etape = etape; _erreur = ""; _avis = ""; }
            new Thread(() =>
            {
                try { faire(); }
                catch (Exception e) { _erreur = e is Refus ? e.Message : e is UnauthorizedAccessException ? "Windows refuse l'accès : " + e.Message : e.Message; Note("ÉCHEC " + e.Message); }
                finally { lock (_verrou) { _occupe = false; _etape = ""; _faites++; } }
            }) { IsBackground = true }.Start();
        }
        void OuvrirSteam()
        {
            if (_test != null) { File.WriteAllText(Path.Combine(_test, "lance"), "1"); return; }
            var exe = Win.Registre(@"Software\Valve\Steam", "SteamExe") as string;
            if (exe == null || !File.Exists(exe)) throw new Refus("Steam est introuvable : le jeu se lance par lui.");
            using var _ = Process.Start(new ProcessStartInfo(exe) { UseShellExecute = false, ArgumentList = { "-applaunch", Steam.ToString() } });
        }
        void Attendre(Func<bool> fait, int secondes, string quoi)
        {
            var c = Stopwatch.StartNew();
            while (!fait()) { if (_fin) throw new Refus("Arrêté."); if (c.Elapsed.TotalSeconds > secondes) throw new Refus(quoi); Thread.Sleep(50); }
        }
        void PasLance() { if (Pids().Count > 0) throw new Refus("Assetto Corsa Rally est déjà ouvert : fermez-le d'abord."); }
        void Rouler(JsonNode d)
        {
            string row = S(d["row"]), voiture = S(d["voiture"]), meteo = S(d["meteo"]) ?? "clear";
            var sp = Speciales().FirstOrDefault(s => s["variantes"].AsArray().Any(v => S(v["row"]) == row)) ?? throw new Refus("Cette spéciale n'est plus dans le jeu : installez-la depuis le générateur.");
            var va = sp["variantes"].AsArray().First(v => S(v["row"]) == row);
            var vo = Voitures().FirstOrDefault(v => S(v["id"]) == voiture) ?? throw new Refus("Cette voiture n'est pas dans le jeu.");
            int me = Array.IndexOf(Meteos, meteo); if (me < 0 || me >= 8 && !sp["neige"].GetValue<bool>()) throw new Refus("Cette météo n'existe pas dans cette région.");
            if (sp["pluie"]?.GetValue<bool>() == false && me >= 5 && me <= 7) throw new Refus("Cette météo n'existe pas dans cette région.");
            double heure = Math.Clamp(Nb(d["heure"], 10), 0, 23.99), eau = Math.Clamp(Nb(d["humidite"], 0), 0, 1);
            string jeu = Jeu() ?? throw new Refus("Assetto Corsa Rally est introuvable."), travail = Travail() ?? throw new APreparer("Pour ouvrir le jeu directement sur une spéciale, ce PC doit être préparé, une seule fois."), appli = Appli() ?? throw new APreparer("ACR Map Generator est introuvable : le lancement direct passe par lui.");
            PasLance();
            string essai = S(d["essai"]); if (essai == null) _reglages["dernier"] = new JsonObject { ["row"] = row, ["voiture"] = voiture, ["meteo"] = meteo, ["heure"] = heure, ["humidite"] = eau }; Ecrire(F("reglages.json"), _reglages);
            Tache("Préparation de la spéciale…", () =>
            {
                var tout = Path.Combine(travail, "acr", "play", "sessions"); var sortie = Path.Combine(tout, DateTime.UtcNow.Ticks.ToString());
                if (Directory.Exists(tout)) foreach (var v in Directory.GetDirectories(tout)) try { Directory.Delete(v, true); } catch { }
                string N(double x, string f) => x.ToString(f, CultureInfo.InvariantCulture);
                var dit = new StringBuilder(); var b = Path.Combine(appli, "_internal", "builder");
                int code = Commande(new[] { "-File", Path.Combine(b, "scripts", "play-session.ps1"), "-Track", row, "-Car", voiture, "-Weather", me.ToString(), "-Hour", N(heure, "0.0000"), "-Wetness", N(me >= 8 ? 0 : eau, "0.000"), "-Snow", N(me >= 8 ? eau : 0, "0.000"), "-Out", sortie }, Milieu(jeu, travail, appli), b, dit);
                bool direct = File.Exists(Path.Combine(sortie, Paquet + ".utoc"));
                if (code != 0 && code != 4 && code != 5) throw new Refus("La préparation a échoué. Le journal, dans Réglages, en donne la raison.");
                PasLance();
                var s = new JsonObject { ["row"] = row, ["id"] = S(sp["id"]), ["speciale"] = S(sp["nom"]), ["rallye"] = S(sp["rallye"]), ["variante"] = S(va["nom"]), ["km"] = Nb(va["km"], 0), ["voiture"] = voiture, ["voitureNom"] = $"{S(vo["make"])} {S(vo["name"])}", ["meteo"] = meteo, ["heure"] = heure, ["humidite"] = eau, ["version"] = Version(S(sp["ir"]) ?? "") };
                if (S(d["manche"]) is string manche && Regex.IsMatch(manche, "^[0-9a-f]{12}:\\d{1,2}$")) s["manche"] = manche;
                if (sp["officielle"] != null) { s["officielle"] = true; s["version"] = "jeu"; }
                if (essai != null) { s["essai"] = essai; s["championnat"] = S(d["championnat"]); if (!direct) throw new Refus("Le jeu a été mis à jour : l'ouverture directe ne marche pas encore avec cette version, et l'essai en a besoin. Le vôtre n'est pas consommé."); }
                _etape = "Ouverture du jeu…"; Nettoyer(); SauvegardeDuJour();
                if (!direct)
                {
                    _avis = "Le jeu a été mis à jour : l'ouverture directe n'est pas encore vérifiée avec cette version. Choisissez la spéciale dans son menu.";
                    OuvrirSteam(); Attendre(() => Pids().Count > 0, 120, "Le jeu ne s'est pas ouvert en 2 minutes : regardez la fenêtre de Steam."); return;
                }
                var lien = Path.Combine(Mods(), Lien);
                if (_test != null) Directory.CreateSymbolicLink(lien, sortie);
                else if (Commande(new[] { "-Command", "New-Item -ItemType Junction -Path $env:ACRSL_LIEN -Target $env:ACRSL_CIBLE | Out-Null" }, new Dictionary<string, string> { ["ACRSL_LIEN"] = lien, ["ACRSL_CIBLE"] = sortie }, _ici, dit) != 0) throw new Refus("La session n'a pas pu être reliée au jeu.");
                try
                {
                    lock (_verrou) { _session = s; _sessionPiste = null; }
                    OuvrirSteam();
                    var tenus = new[] { ".pak", ".ucas" }.Select(x => Path.Combine(sortie, Paquet + x)).ToArray();
                    Attendre(() => { var p = Pids(); return p.Count > 0 && (_test != null || tenus.All(f => Win.Tenu(f, p))); }, 120, "Le jeu ne s'est pas ouvert en 2 minutes : regardez la fenêtre de Steam.");
                }
                catch { lock (_verrou) _session = null; throw; }
                finally { Nettoyer(); }
            });
        }

        // ---------- suivre le chrono ----------
        readonly JsonArray _chronos; string _sessionPiste, _sessionVoiture; volatile string _direct = ""; JsonObject _nouveau; bool _jeuOuvert;
        void Suivre()
        {
            using var m = new Memoire(_test); var c = new Chrono(); double prochain = 0; bool cherche = false, roulait = false; JsonNode record = null;
            while (!_fin)
            {
                double t = _t.Elapsed.TotalSeconds;
                if (t >= prochain) { prochain = t + 2; bool avant = _jeuOuvert; _jeuOuvert = Pids().Count > 0; if (avant && !_jeuOuvert) lock (_verrou) if (!_occupe) _session = null; }
                if (!_jeuOuvert) { _direct = ""; Thread.Sleep(300); continue; }
                Image? i = null; try { i = m.Lire(t); } catch (Exception e) when (e is IOException || e is ObjectDisposedException) { m.Dispose(); }
                if (i == null) { c.Voir(new Image { Ms = -1 }); roulait = false; _direct = ""; Thread.Sleep(m.Ouverte ? 50 : 500); continue; }
                if (!string.IsNullOrEmpty(i.Value.Piste)) lock (_verrou) if (_session != null && _sessionPiste == null) { _sessionPiste = i.Value.Piste; _sessionVoiture = i.Value.Voiture; }   // la première spéciale chargée après l'ouverture directe est la nôtre
                try { var f = c.Voir(i.Value); if (c.EnCours) SuivreEssai(!roulait, c.Metres, i.Value); roulait = c.EnCours; _direct = c.EnCours ? c.Ms.ToString() : ""; if (!c.EnCours) { cherche = false; _ecart = null; } else { if (!cherche) { cherche = true; record = Record(i.Value.Piste, i.Value.Voiture); } _ecart = record == null || c.Metres < 100 ? null : (int?)(c.Ms - Attendu(record, c.Metres)); } if (f != null) Garder(f); } catch (Exception e) { Note("chrono : " + e.Message); }
                Thread.Sleep(15);
            }
        }
        int? _ecart; string _essaiParti, _essaiADire;
        /// Championnat à un seul essai : consommé après 50 m de course ; un second départ dans la même session, c'est un abandon
        void SuivreEssai(bool depart, double metres, Image i)
        {
            lock (_verrou)
            {
                var e = S(_session?["essai"]); if (e == null || _sessionPiste != i.Piste || _sessionVoiture != i.Voiture) return;
                if (_essaiParti == e) { if (depart) { FinEssai(); _avis = "Vous êtes reparti du départ : votre essai du championnat est terminé, sans temps. Ce que vous roulez maintenant est de l'entraînement."; } }
                else if (metres >= 50) { _essaiParti = _essaiADire = e; _aEnvoyer.Set(); }
            }
        }
        void FinEssai() { _session?.Remove("essai"); _session?.Remove("championnat"); }
        /// Mon meilleur temps sur cette route avec cette voiture, pour l'écart en roulant
        JsonNode Record(string piste, string voiture)
        {
            lock (_verrou)
            {
                bool ici = _session != null && _sessionPiste == piste && _sessionVoiture == voiture;
                return _chronos.Where(c => c["doute"] == null && c["passages"] is JsonArray && (ici ? S(c["row"]) == S(_session["row"]) && S(c["version"]) == S(_session["version"]) && S(c["voiture"]) == S(_session["voiture"]) : c["row"] == null && S(c["jeuPiste"]) == piste && S(c["jeuVoiture"]) == voiture)).OrderBy(c => Nb(c["ms"], 0)).FirstOrDefault()?.DeepClone();
            }
        }
        static int Attendu(JsonNode r, double metres)
        {
            var p = r["passages"].AsArray(); double x = Math.Min(60, 60 * metres / Math.Max(1, Nb(r["metres"], 1))); int i = Math.Min(59, (int)x); double a = Nb(p[i], 0), b = Nb(p[i + 1], 0);
            return (int)(a + (b - a) * (x - i));
        }
        void Garder(Fini f)
        {
            var o = new JsonObject { ["cle"] = Guid.NewGuid().ToString("N"), ["date"] = DateTime.Now.ToString("s"), ["ms"] = f.Ms, ["jeuPiste"] = f.Piste, ["jeuVoiture"] = f.Voiture, ["metres"] = Math.Round(f.Parcouru), ["remises"] = f.Remises, ["passages"] = f.Passages == null || !f.DepuisDepart ? null : new JsonArray(f.Passages.Select(x => (JsonNode)x).ToArray()) };
            lock (_verrou)
            {
                if (_session != null && _sessionPiste == f.Piste && _sessionVoiture == f.Voiture) { foreach (var x in _session) o[x.Key] = x.Value?.DeepClone(); FinEssai(); }
                double km = Nb(o["km"], 0);
                o["doute"] = !f.DepuisDepart ? "départ non vu" : km > 0 && Math.Abs(f.Parcouru / 1000 - km) > (o["officielle"] != null ? 0.25 : 0.15) * km ? "distance différente de la spéciale" : null;
                o["pilote"] = S(Pilote()["nom"]);
                _chronos.Add(o); Ecrire(F("chronos.json"), _chronos); _nouveau = o;
            }
            _aEnvoyer.Set();
            Note($"chrono : {f.Piste}, {f.Voiture}, {f.Ms} ms");
        }
        JsonObject Pilote()
        {
            if (_test != null) return new JsonObject { ["steam"] = "76561197960265729", ["nom"] = "Essai" };
            long n = Convert.ToInt64(Win.Registre(@"Software\Valve\Steam\ActiveProcess", "ActiveUser") ?? 0); string nom = Win.Registre(@"Software\Valve\Steam", "LastGameNameUsed") as string, id = n > 0 ? (76561197960265728 + (n & 0xFFFFFFFF)).ToString() : null;
            try
            {
                var f = Path.Combine(Win.Registre(@"Software\Valve\Steam", "SteamPath") as string ?? "", "config", "loginusers.vdf");
                if (id != null && File.Exists(f)) { var m = Regex.Match(File.ReadAllText(f), "\"" + id + "\"\\s*\\{[^}]*?\"PersonaName\"\\s+\"((?:[^\"\\\\]|\\\\.)*)\""); if (m.Success) nom = m.Groups[1].Value.Replace("\\\"", "\"").Replace("\\\\", "\\"); }
            }
            catch (IOException) { }
            return new JsonObject { ["steam"] = id, ["nom"] = string.IsNullOrEmpty(nom) ? null : nom };
        }

        // ---------- les mods : spéciales et voitures d'autres auteurs ----------
        static readonly string[] Trio = { ".pak", ".ucas", ".utoc" };
        string Ranges() { var j = Jeu(); return j == null ? null : Path.Combine(j, "acr", "Mods rangés (launcher)"); }   // même disque que le jeu, hors de ce qu'il lit
        JsonObject Registre() => LireJson(F("mods.json")) as JsonObject ?? new JsonObject();
        /// Un mod : les fichiers d'un même nom, ou ceux importés ensemble. Ceux du générateur n'en sont pas
        List<JsonObject> LesMods()
        {
            var sortie = new List<JsonObject>(); var reg = Registre();
            foreach (var (racine, actif) in new[] { (Mods(), true), (Ranges(), false) })
            {
                if (racine == null || !Directory.Exists(racine)) continue;
                var fichiers = Directory.EnumerateFiles(racine, "*", new EnumerationOptions { RecurseSubdirectories = true, AttributesToSkip = FileAttributes.ReparsePoint }).Select(f => Path.GetRelativePath(racine, f).Replace('\\', '/')).Where(f => Trio.Contains(Path.GetExtension(f).ToLowerInvariant()) && !Path.GetFileName(f).StartsWith(Prefixe, StringComparison.OrdinalIgnoreCase)).ToList();
                foreach (var g in fichiers.GroupBy(f => reg.Where(m => (m.Value["fichiers"] as JsonArray ?? new JsonArray()).Any(x => S(x) == f)).Select(m => m.Key).FirstOrDefault() ?? "=" + Path.ChangeExtension(f, null)))
                {
                    var r = g.Key[0] == '=' ? null : reg[g.Key];
                    sortie.Add(new JsonObject { ["cle"] = g.Key, ["nom"] = S(r?["nom"]) ?? Path.GetFileName(g.Key.TrimStart('=')), ["genre"] = S(r?["genre"]) ?? (g.Any(f => f.EndsWith(".utoc", StringComparison.OrdinalIgnoreCase) && ADesMenus(Path.Combine(racine, f))) ? "speciale" : g.Any(f => f.EndsWith(".utoc", StringComparison.OrdinalIgnoreCase) && Listes(Path.Combine(racine, f)).Contains("DT_Cars")) ? "voiture" : "autre"), ["actif"] = actif, ["octets"] = g.Sum(f => new FileInfo(Path.Combine(racine, f)).Length), ["fichiers"] = new JsonArray(g.Select(f => (JsonNode)f).ToArray()) });
                }
            }
            return sortie.OrderBy(m => S(m["nom"]), StringComparer.CurrentCultureIgnoreCase).ToList();
        }
        /// Un mod de spéciale apporte sa copie des listes du menu : leur nom se lit dans son sommaire
        readonly Dictionary<string, (long, bool)> _menus = new Dictionary<string, (long, bool)>();
        bool ADesMenus(string utoc)
        {
            try
            {
                long q = File.GetLastWriteTimeUtc(utoc).Ticks; lock (_menus) if (_menus.TryGetValue(utoc, out var v) && v.Item1 == q) return v.Item2;
                bool oui = new FileInfo(utoc).Length < 64 * 1024 * 1024 && File.ReadAllBytes(utoc).AsSpan().IndexOf("DT_Tracks"u8) >= 0; lock (_menus) _menus[utoc] = (q, oui); return oui;
            }
            catch (IOException) { return false; }
        }
        /// Ce qui peut clocher : un fichier manquant, ou deux mods qui apportent la même liste du jeu, dont il ne lit qu'une
        void Alertes(List<JsonObject> l)
        {
            var listes = new Dictionary<string, List<JsonObject>>(); var deja = new Dictionary<string, JsonObject>(StringComparer.OrdinalIgnoreCase);
            foreach (var m in l)
            {
                var a = new JsonArray(); m["alertes"] = a; var racine = m["actif"].GetValue<bool>() ? Mods() : Ranges(); var fichiers = m["fichiers"].AsArray().Select(S).ToList();
                foreach (var g in fichiers.GroupBy(f => Path.ChangeExtension(f, null))) { var x = g.Select(f => Path.GetExtension(f).ToLowerInvariant()).ToHashSet(); if (x.Contains(".utoc") != x.Contains(".ucas") || !x.Contains(".pak")) a.Add($"Il manque un fichier de {Path.GetFileName(g.Key)} (.pak, .ucas ou .utoc) : le jeu ne le chargera pas."); }
                foreach (var f in fichiers.Where(f => f.EndsWith(".ucas", StringComparison.OrdinalIgnoreCase))) { var k = Path.GetFileName(f) + new FileInfo(Path.Combine(racine, f)).Length; if (deja.TryGetValue(k, out var autre) && autre != m) a.Add($"Semble en double avec « {S(autre["nom"])} »."); else deja[k] = m; }
                if (m["actif"].GetValue<bool>()) foreach (var t in fichiers.Where(f => f.EndsWith(".utoc", StringComparison.OrdinalIgnoreCase)).SelectMany(f => Listes(Path.Combine(racine, f))).Distinct()) { if (!listes.TryGetValue(t, out var q)) listes[t] = q = new List<JsonObject>(); q.Add(m); }
            }
            foreach (var (t, quoi) in new[] { ("DT_Cars", "la liste des voitures"), ("DT_Tracks", "la liste des spéciales") }) if (listes.TryGetValue(t, out var q) && q.Count > 1) foreach (var m in q) m["alertes"].AsArray().Add($"Apporte sa copie de {quoi}, comme {string.Join(", ", q.Where(x => x != m).Select(x => "« " + S(x["nom"]) + " »"))} : le jeu n'en lit qu'une, l'un des deux peut rester invisible.");
        }
        readonly Dictionary<string, (long, string[])> _listes = new Dictionary<string, (long, string[])>();
        string[] Listes(string utoc)
        {
            try
            {
                long q = File.GetLastWriteTimeUtc(utoc).Ticks; lock (_listes) if (_listes.TryGetValue(utoc, out var v) && v.Item1 == q) return v.Item2;
                var l = new FileInfo(utoc).Length > 64 * 1024 * 1024 ? new string[0] : Regex.Matches(Encoding.Latin1.GetString(File.ReadAllBytes(utoc)), "DT_[A-Za-z]+(?=[.])").Select(x => x.Value).Distinct().ToArray(); lock (_listes) _listes[utoc] = (q, l); return l;
            }
            catch (IOException) { return new string[0]; }
        }
        JsonArray Mm() { var l = LesMods(); Alertes(l); return new JsonArray(l.ToArray()); }
        // ---------- profils : quels mods sont allumés ----------
        JsonObject Profils() => LireJson(F("profils.json")) as JsonObject ?? new JsonObject();
        static string Marque(JsonNode m) => S(m["cle"]);
        void GarderProfil(string nom)
        {
            nom = (nom ?? "").Trim(); if (nom.Length < 1 || nom.Length > 40) throw new Refus("Donnez-lui un nom, 40 lettres au plus.");
            var p = Profils(); p[nom] = new JsonArray(LesMods().Where(m => m["actif"].GetValue<bool>()).Select(m => (JsonNode)Marque(m)).ToArray()); Ecrire(F("profils.json"), p);
        }
        JsonObject MettreProfil(string nom)
        {
            PasLance(); var p = Profils()[nom ?? ""] as JsonArray ?? throw new Refus("Ce profil n'existe plus."); var voulu = p.Select(S).ToHashSet(); var l = LesMods(); bool menu = false; int n = 0;
            var faits = new List<JsonObject>();
            try { foreach (var m in l) if (m["actif"].GetValue<bool>() != voulu.Contains(Marque(m))) { Basculer(m); faits.Add(m); menu |= S(m["genre"]) == "speciale"; n++; } }
            catch { foreach (var m in faits) try { var x = (JsonObject)m.DeepClone(); x["actif"] = !m["actif"].GetValue<bool>(); Basculer(x); } catch (Refus) { } throw; }
            return new JsonObject { ["speciale"] = menu, ["change"] = n, ["perdus"] = voulu.Count(k => !l.Any(m => Marque(m) == k)) };
        }
        // ---------- les mods UE4SS : un dossier chacun, allumés par une ligne de mods.txt ----------
        string Ue4ss() { var j = Jeu(); if (j == null) return null; foreach (var x in new[] { "ue4ss/Mods", "Mods" }) { var d = Path.Combine(j, "acr", "Binaries", "Win64", x); if (Directory.Exists(d) && File.Exists(Path.Combine(d, "mods.txt"))) return d; } return null; }
        static readonly string[] FournisUe4ss = { "shared", "Keybinds", "BPModLoaderMod", "BPML_GenericFunctions", "ConsoleEnablerMod", "ConsoleCommandsMod", "CheatManagerEnablerMod", "SplitScreenMod", "LineTraceMod", "ActorDumperMod" };
        JsonArray ModsUe4ss()
        {
            var l = new JsonArray(); var d = Ue4ss(); if (d == null) return l; var t = Encoding.Latin1.GetString(File.ReadAllBytes(Path.Combine(d, "mods.txt")));
            foreach (var x in Directory.GetDirectories(d).Select(Path.GetFileName).Where(x => !FournisUe4ss.Contains(x, StringComparer.OrdinalIgnoreCase)).OrderBy(x => x))
            { var m = Regex.Match(t, "(?m)^[ \t]*" + Regex.Escape(Encoding.Latin1.GetString(Encoding.UTF8.GetBytes(x))) + "[ \t]*:[ \t]*([01])"); l.Add(new JsonObject { ["nom"] = x, ["actif"] = m.Success && m.Groups[1].Value == "1" || File.Exists(Path.Combine(d, x, "enabled.txt")) }); }
            return l;
        }
        void BasculerUe4ss(string nom)
        {
            PasLance(); var x = ModsUe4ss().FirstOrDefault(m => S(m["nom"]) == nom) ?? throw new Refus("Ce mod n'est plus là."); bool oui = !x["actif"].GetValue<bool>(); string d = Ue4ss(), f = Path.Combine(d, "mods.txt"), n = Encoding.Latin1.GetString(Encoding.UTF8.GetBytes(nom));
            var t = Encoding.Latin1.GetString(File.ReadAllBytes(f)); var fin = t.Contains("\r\n") ? "\r\n" : "\n"; var re = new Regex("(?m)^([ \t]*" + Regex.Escape(n) + "[ \t]*:[ \t]*)[01]");
            // la ligne de Keybinds doit rester la dernière
            if (re.IsMatch(t)) t = re.Replace(t, m => m.Groups[1].Value + (oui ? "1" : "0"), 1); else { var k = Regex.Match(t, "(?m)^[ \t]*Keybinds[ \t]*:"); var ligne = $"{n} : {(oui ? 1 : 0)}{fin}"; t = k.Success ? t.Insert(k.Index, ligne) : t.TrimEnd() + fin + ligne; }
            var e = Path.Combine(d, nom, "enabled.txt"); if (!oui && File.Exists(e)) File.Move(e, e + ".arret", true);
            File.WriteAllBytes(f + ".tmp", Encoding.Latin1.GetBytes(t)); File.Move(f + ".tmp", f, true);
        }
        // ---------- livrées : Documents\My Games\acr\Liveries\<voiture>\<nom>, éteinte si son nom commence par _ ----------
        string Livrees() => _test != null ? Path.Combine(_test, "livrees") : Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.MyDocuments), "My Games", "acr", "Liveries");
        static readonly string[] Images = { ".png", ".jpg", ".jpeg" };
        static readonly string[] Dangereux = { ".exe", ".dll", ".bat", ".cmd", ".com", ".scr", ".ps1", ".psm1", ".vbs", ".vbe", ".js", ".jse", ".wsf", ".wsh", ".msi", ".msp", ".lnk", ".reg", ".hta", ".cpl", ".jar", ".pif", ".sys", ".url", ".sh", ".scf", ".inf", ".chm" };
        JsonArray ListeLivrees()
        {
            var l = new JsonArray(); var r = Livrees(); if (!Directory.Exists(r)) return l;
            foreach (var v in Directory.GetDirectories(r).OrderBy(x => x)) foreach (var d in Directory.GetDirectories(v).OrderBy(x => Path.GetFileName(x).TrimStart('_'), StringComparer.CurrentCultureIgnoreCase))
            { var n = Path.GetFileName(d); l.Add(new JsonObject { ["voiture"] = Path.GetFileName(v), ["nom"] = n.TrimStart('_'), ["dossier"] = n, ["actif"] = !n.StartsWith("_"), ["image"] = Vignette(d) != null }); }
            return l;
        }
        static string Vignette(string d) { var l = Directory.GetFiles(d).Where(f => Images.Contains(Path.GetExtension(f).ToLowerInvariant()) && new FileInfo(f).Length < 20 * 1024 * 1024).ToList(); return l.FirstOrDefault(f => Regex.IsMatch(Path.GetFileName(f), "icon|preview|thumb", RegexOptions.IgnoreCase)) ?? l.OrderBy(f => new FileInfo(f).Length).FirstOrDefault(); }
        string UneLivree(JsonNode d)
        {
            string v = S(d["voiture"]) ?? "", n = S(d["dossier"]) ?? "", r = Livrees(); if (!NomSur(v) || !NomSur(n) || (v + n).Contains('/') || (v + n).Contains('\\') || !Directory.Exists(Path.Combine(r, v, n))) throw new Refus("Cette livrée n'est plus là."); return Path.Combine(r, v, n);
        }
        const int LivreesMax = 25;
        void PlaceLivree(string voiture, int plus) { var d = Path.Combine(Livrees(), voiture); int n = Directory.Exists(d) ? Directory.GetDirectories(d).Count(x => !Path.GetFileName(x).StartsWith("_")) : 0; if (n + plus > LivreesMax) throw new Refus($"Le jeu prend {LivreesMax} livrées par voiture, et {n} sont déjà allumées : éteignez-en d'abord."); }
        void BasculerLivree(JsonNode d)
        {
            PasLance(); var c = UneLivree(d); string n = Path.GetFileName(c), p = Path.GetDirectoryName(c), neuf = Path.Combine(p, n.StartsWith("_") ? n.TrimStart('_') : "_" + n); if (n.StartsWith("_")) PlaceLivree(S(d["voiture"]), 1);
            if (Directory.Exists(neuf)) throw new Refus("Une livrée porte déjà ce nom."); Directory.Move(c, neuf);
        }
        /// Un zip, un .7z ou un .rar : chaque dossier qui contient des images est une livrée
        JsonObject ImporterLivrees(string f, string nom, string voiture)
        {
            if (!NomSur(voiture ?? "") || voiture.Contains('/') || voiture.Contains('\\') || !(Voitures().Any(v => S(v["id"]) == voiture) || Directory.Exists(Path.Combine(Livrees(), voiture)))) throw new Refus("Choisissez la voiture."); PasLance(); string d;
            if (Path.GetExtension(f).ToLowerInvariant() == ".zip")
            {
                d = Path.Combine(F("reception"), "ouvert-" + Guid.NewGuid().ToString("N").Substring(0, 8));
                try { using var a = ZipFile.OpenRead(f); if (a.Entries.Any(x => !NomSur(x.FullName.Replace('\\', '/').TrimEnd('/')))) throw new Refus("Zip refusé : il contient un nom de fichier anormal."); if (a.Entries.Sum(x => x.Length) > 2L << 30 || a.Entries.Count > 2000) throw new Refus("Ce zip est anormalement gros."); a.ExtractToDirectory(d); } catch (InvalidDataException) { throw new Refus("Ce fichier n'est pas un zip lisible."); }
            }
            else d = Deballer(f);
            try
            {
                var tout = Dedans(d); if (tout.Any(x => Dangereux.Contains(Path.GetExtension(x).ToLowerInvariant()))) throw new Refus("Refusé : il y a un programme dedans, une livrée n'en a pas besoin.");
                var bons = tout.Where(x => Images.Contains(Path.GetExtension(x).ToLowerInvariant()) || Path.GetExtension(x).ToLowerInvariant() is ".tga" or ".dds").Select(Path.GetDirectoryName).Distinct().Where(x => !Path.GetRelativePath(d, x).Split('/', '\\').Any(y => y == "__MACOSX")).ToList();
                bons = bons.Where(x => !bons.Any(y => y != x && x.StartsWith(y + Path.DirectorySeparatorChar))).ToList();   // un sous-dossier fait partie de sa livrée
                if (bons.Count == 0) throw new Refus("Aucune livrée là-dedans : il faut un dossier avec ses images."); PlaceLivree(voiture, bons.Count);
                var cibles = bons.Select(x => (De: x, Vers: Path.Combine(Livrees(), voiture, (x == d ? nom : Path.GetFileName(x)).Trim('_', ' ', '.')))).ToList();
                if (cibles.Select(x => x.Vers.ToLowerInvariant()).Distinct().Count() < cibles.Count) throw new Refus("Deux livrées de cette archive portent le même nom."); if (cibles.FirstOrDefault(x => Directory.Exists(x.Vers)) is var pris && pris.Vers != null) throw new Refus($"« {Path.GetFileName(pris.Vers)} » existe déjà pour cette voiture : supprimez l'ancienne d'abord.");
                foreach (var (de, vers) in cibles) foreach (var x in Dedans(de)) { var y = Path.Combine(vers, Path.GetRelativePath(de, x)); if (Trio.Contains(Path.GetExtension(x).ToLowerInvariant())) continue; Directory.CreateDirectory(Path.GetDirectoryName(y)); File.Copy(x, y); }
                return new JsonObject { ["nombre"] = cibles.Count };
            }
            finally { if (Directory.Exists(d)) Directory.Delete(d, true); }
        }
        // ---------- l'affichage du jeu : son fichier de réglages, copié avant d'être touché ----------
        string DossierJeu(string x) => Path.Combine(_test ?? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.LocalApplicationData), "acr"), "Saved", x);
        string Ini() => Path.Combine(DossierJeu("Config"), "Windows", "GameUserSettings.ini");
        static readonly Dictionary<string, (string, int, int)> ClesIni = new Dictionary<string, (string, int, int)> { ["largeur"] = ("ResolutionSizeX", 640, 15360), ["hauteur"] = ("ResolutionSizeY", 480, 8640), ["fenetre"] = ("FullscreenMode", 0, 2), ["images"] = ("FrameRateLimit", 0, 1000), ["vue"] = ("sg.ViewDistanceQuality", 0, 4), ["lissage"] = ("sg.AntiAliasingQuality", 0, 4), ["ombres"] = ("sg.ShadowQuality", 0, 4), ["lumiere"] = ("sg.GlobalIlluminationQuality", 0, 4), ["reflets"] = ("sg.ReflectionQuality", 0, 4), ["effets"] = ("sg.PostProcessQuality", 0, 4), ["textures"] = ("sg.TextureQuality", 0, 4), ["particules"] = ("sg.EffectsQuality", 0, 4), ["vegetation"] = ("sg.FoliageQuality", 0, 4), ["matieres"] = ("sg.ShadingQuality", 0, 4) };
        static Match LigneIni(string t, string cle) => Regex.Match(t, "(?m)^" + Regex.Escape(cle) + "=([^\r\n]*)");
        JsonObject Affichage()
        {
            var o = new JsonObject(); if (!File.Exists(Ini())) return o; var t = File.ReadAllText(Ini());
            foreach (var (k, (cle, _, _)) in ClesIni) { var m = LigneIni(t, cle); if (m.Success && double.TryParse(m.Groups[1].Value, NumberStyles.Float, CultureInfo.InvariantCulture, out double v)) o[k] = (int)Math.Round(v); }
            var y = LigneIni(t, "bUseVSync"); if (y.Success) o["vsync"] = y.Groups[1].Value.Trim().Equals("True", StringComparison.OrdinalIgnoreCase); return o;
        }
        void ReglerAffichage(JsonNode d)
        {
            PasLance(); if (!File.Exists(Ini())) throw new Refus("Ouvrez le jeu une première fois : il crée alors ce fichier."); byte[] brut = File.ReadAllBytes(Ini()); Encoding en = brut.Length > 1 && brut[0] == 0xFF && brut[1] == 0xFE ? Encoding.Unicode : new UTF8Encoding(brut.Length > 2 && brut[0] == 0xEF); var t = File.ReadAllText(Ini());
            void Mettre(string cle, string v) { t = Regex.Replace(t, "(?m)^(" + Regex.Escape(cle) + "=)[^\r\n]*", m => m.Groups[1].Value + v); }   // seulement ce que le jeu y a déjà écrit
            foreach (var (k, (cle, min, max)) in ClesIni) if (d[k] != null) { int v = (int)Nb(d[k], -1); if (v < min || v > max) throw new Refus("Valeur refusée."); Mettre(cle, k == "images" ? v + ".000000" : v.ToString()); if (k == "largeur") { Mettre("LastUserConfirmedResolutionSizeX", v.ToString()); Mettre("DesiredScreenWidth", v.ToString()); Mettre("LastUserConfirmedDesiredScreenWidth", v.ToString()); } if (k == "hauteur") { Mettre("LastUserConfirmedResolutionSizeY", v.ToString()); Mettre("DesiredScreenHeight", v.ToString()); Mettre("LastUserConfirmedDesiredScreenHeight", v.ToString()); } if (k == "fenetre") { Mettre("LastConfirmedFullscreenMode", v.ToString()); Mettre("PreferredFullscreenMode", v.ToString()); } }
            if (d["vsync"] != null) Mettre("bUseVSync", d["vsync"].GetValue<bool>() ? "True" : "False");
            File.Copy(Ini(), F("GameUserSettings.avant.ini"), true); File.WriteAllText(Ini(), t, en);
        }
        // ---------- sauvegardes : tout le dossier du jeu, ou les commandes seules ----------
        string Copies() => F("sauvegardes"); string Commandes() => Path.Combine(DossierJeu("SaveGames"), "EnhancedInputUserSettings.sav");
        static void CopierDossier(string a, string b) { Directory.CreateDirectory(b); foreach (var f in Directory.GetFiles(a, "*", SearchOption.AllDirectories)) { var y = Path.Combine(b, Path.GetRelativePath(a, f)); Directory.CreateDirectory(Path.GetDirectoryName(y)); File.Copy(f, y, true); } }
        string Sauvegarder(string suite)
        {
            var s = DossierJeu("SaveGames"); if (!Directory.Exists(s) || !Directory.EnumerateFileSystemEntries(s).Any()) return null; var n = DateTime.Now.ToString("yyyy-MM-dd_HH-mm-ss") + suite; CopierDossier(s, Path.Combine(Copies(), n));
            foreach (var v in Directory.GetDirectories(Copies(), "*_auto").OrderByDescending(x => x).Skip(10)) Directory.Delete(v, true); return n;
        }
        void SauvegardeDuJour() { try { if (_reglages["sansCopie"]?.GetValue<bool>() != true && !(Directory.Exists(Copies()) && Directory.GetDirectories(Copies(), DateTime.Now.ToString("yyyy-MM-dd") + "*").Length > 0)) Sauvegarder("_auto"); } catch (Exception e) when (e is IOException || e is UnauthorizedAccessException) { Note("sauvegarde : " + e.Message); } }
        JsonObject Sauvegardes() => new JsonObject
        {
            ["copies"] = new JsonArray(!Directory.Exists(Copies()) ? new JsonNode[0] : Directory.GetDirectories(Copies()).OrderByDescending(x => x).Select(x => (JsonNode)new JsonObject { ["nom"] = Path.GetFileName(x), ["octets"] = Directory.GetFiles(x, "*", SearchOption.AllDirectories).Sum(f => new FileInfo(f).Length) }).ToArray()),
            ["commandes"] = new JsonArray(!Directory.Exists(F("commandes")) ? new JsonNode[0] : Directory.GetFiles(F("commandes"), "*.sav").OrderBy(x => x).Select(x => (JsonNode)Path.GetFileNameWithoutExtension(x)).ToArray()), ["possible"] = File.Exists(Commandes())
        };
        string UneCopie(string n) { if (!Regex.IsMatch(n ?? "", @"^\d{4}-\d\d-\d\d_\d\d-\d\d-\d\d(_auto|_avant)?$") || !Directory.Exists(Path.Combine(Copies(), n))) throw new Refus("Cette copie n'est plus là."); return Path.Combine(Copies(), n); }
        void Restaurer(string n) { PasLance(); var c = UneCopie(n); Sauvegarder("_avant"); CopierDossier(c, DossierJeu("SaveGames")); }
        string FichierCommandes(string n) { n = (n ?? "").Trim(); if (n.Length < 1 || n.Length > 40 || !NomSur(n) || n.Contains('/') || n.Contains('\\')) throw new Refus("Donnez-lui un nom simple, 40 lettres au plus."); return Path.Combine(F("commandes"), n + ".sav"); }
        // ---------- les résultats que le jeu a gardés, pénalités comprises. Lus d'un coup, jamais écrits ----------
        JsonArray Resultats()
        {
            var f = Path.Combine(DossierJeu("SaveGames"), "PlayerDataSaveSlot.sav"); var l = new JsonArray(); if (!File.Exists(f)) return l; byte[] b; try { using var s = new FileStream(f, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete); b = new byte[s.Length]; s.ReadExactly(b); } catch (Exception e) when (e is IOException) { return l; }
            foreach (var mode in new[] { "DefaultRally", "DefaultSingleStage", "DefaultOnlineSingleStage", "DefaultFreePractice", "DefaultTimeAttack", "AcrmgStage" })   // le dernier : ce que le launcher ouvre directement
            {
                var cle = new byte[mode.Length + 5]; BitConverter.GetBytes(mode.Length + 1).CopyTo(cle, 0); Encoding.ASCII.GetBytes(mode).CopyTo(cle, 4); int o = 0;
                while ((o = Array.IndexOf(b, cle[0], o)) >= 0) { if (o + cle.Length <= b.Length && b.AsSpan(o, cle.Length).SequenceEqual(cle)) { var g = Entrees(b, o + cle.Length); if (g != null) { foreach (var x in g) { x["mode"] = mode; l.Add(x); } break; } } o++; }
            }
            return new JsonArray(l.OrderByDescending(x => S(x["date"])).Take(500).Select(x => x.DeepClone()).ToArray());
        }
        static List<JsonObject> Entrees(byte[] b, int o)
        {
            string Mot() { int n = BitConverter.ToInt32(b, o); if (n < 2 || n > 300 || b[o + 3 + n] != 0) return null; var t = Encoding.ASCII.GetString(b, o + 4, n - 1); o += 4 + n; return Regex.IsMatch(t, "^[A-Za-z0-9_]+$") ? t : null; }
            int I() { int v = BitConverter.ToInt32(b, o); o += 4; return v; } float R() { float v = BitConverter.ToSingle(b, o); o += 4; return v; } bool Bon(float x) => float.IsFinite(x) && x >= 0 && x < 100000;
            try
            {
                int n = I(); if (n < 1 || n > 10000) return null; var l = new List<JsonObject>();
                for (int k = 0; k < n; k++)
                {
                    var piste = Mot(); if (piste == null) return null; int c = I(); if (c < 1 || c > 1000) return null; var g = new List<JsonObject>();
                    for (int m = 0; m < c; m++) { I(); var vo = Mot(); if (vo == null) return null; int p = I(); if (p < 1 || p > 200) return null; float t = 0; for (int q = 0; q < p; q++) { I(); t = R(); if (!Bon(t) || !Bon(R())) return null; } float pen = R(); if (!Bon(pen)) return null; o += 8; g.Add(new JsonObject { ["row"] = piste, ["voiture"] = vo, ["ms"] = (int)Math.Round(t * 1000), ["penalite"] = (int)Math.Round(pen * 1000) }); }
                    long tic = BitConverter.ToInt64(b, o); o += 8; if (tic < new DateTime(2020, 1, 1).Ticks || tic > new DateTime(2100, 1, 1).Ticks) return null; foreach (var x in g) { x["date"] = new DateTime(tic, DateTimeKind.Utc).ToLocalTime().ToString("s"); l.Add(x); }
                }
                return l;
            }
            catch (Exception e) when (e is ArgumentException || e is IndexOutOfRangeException) { return null; }
        }
        // ---------- les pénalités : absentes de l'horloge du jeu, écrites dans sa sauvegarde après l'arrivée ----------
        void GuetterPenalites()
        {
            DateTime vue = default; int refaire = 0;
            while (!_fin)
            {
                Thread.Sleep(_test != null ? 300 : 2000);
                try
                {
                    var f = new FileInfo(Path.Combine(DossierJeu("SaveGames"), "PlayerDataSaveSlot.sav")); if (!f.Exists) continue; var t = f.LastWriteTimeUtc; bool attend; lock (_verrou) attend = _chronos.Any(c => c["penalite"] == null);
                    if (!attend || t == vue && refaire <= 0 || DateTime.UtcNow - t < TimeSpan.FromSeconds(1) && DateTime.UtcNow >= t) continue;   // rien à chercher, déjà lue, ou en train d'être écrite
                    refaire = t == vue ? refaire - 1 : 2; vue = t; Penaliser(Resultats());   // le chrono et la sauvegarde arrivent presque ensemble : relue deux fois
                }
                catch (Exception e) { Note("pénalités : " + e.Message); }
            }
        }
        /// Le même temps au millième, dans la même session : c'est la même course. Son temps devient celui du jeu, pénalités comprises
        void Penaliser(JsonArray l)
        {
            int n = 0;
            lock (_verrou)
            {
                foreach (var c in _chronos.Where(c => c["penalite"] == null))
                {
                    if (!DateTime.TryParse(S(c["date"]), CultureInfo.InvariantCulture, DateTimeStyles.None, out var fini)) continue; var ms = Nb(c["ms"], 0);
                    var r = l.FirstOrDefault(x => Math.Abs(Nb(x["ms"], 0) - ms) <= 2 && (c["row"] == null || S(x["row"]) == S(c["row"]) && S(x["voiture"]) == S(c["voiture"])) && DateTime.TryParse(S(x["date"]), CultureInfo.InvariantCulture, DateTimeStyles.None, out var debut) && debut <= fini.AddMinutes(5) && debut >= fini.AddHours(-12));
                    if (r == null) continue; int p = (int)Nb(r["penalite"], 0); c["penalite"] = p; c["ms"] = (int)ms + p; n++; Note($"pénalité : {S(c["row"]) ?? S(c["jeuPiste"])}, {(int)ms} ms + {p} ms");
                    if (p > 0 && DateTime.Now - fini < TimeSpan.FromMinutes(30)) _avis = $"{S(c["speciale"]) ?? S(c["jeuPiste"])} : {Minutes((int)ms + p)}, dont {(p / 1000.0).ToString("0.0", CultureInfo.InvariantCulture).Replace('.', ',')} s de pénalité.";
                }
                if (n > 0) { Ecrire(F("chronos.json"), _chronos); _faites++; }
            }
            if (n > 0) _aEnvoyer.Set();
        }
        static string Minutes(int ms) => $"{ms / 60000}:{ms / 1000 % 60:00}.{ms % 1000:000}";
        static bool PenaliteADire(JsonNode c) => c["penalite"] != null && c["enligne"] != null && c["penaliteDite"] == null;
        // ---------- mes rallyes : plusieurs spéciales à la suite, un seul classement ----------
        JsonArray MesRallyes() => LireJson(F("mes-rallyes.json")) as JsonArray ?? new JsonArray();
        void GarderRallye(JsonNode d)
        {
            var nom = (S(d["nom"]) ?? "").Trim(); if (nom.Length < 1 || nom.Length > 60) throw new Refus("Donnez un nom à votre rallye, 60 lettres au plus."); var et = d["etapes"] as JsonArray ?? new JsonArray(); if (et.Count < 1 || et.Count > 30) throw new Refus("Choisissez de 1 à 30 spéciales.");
            var connues = Speciales().SelectMany(s => s["variantes"].AsArray().Select(v => S(v["row"]))).ToHashSet(); var l = MesRallyes();
            var o = new JsonObject { ["id"] = Guid.NewGuid().ToString("N").Substring(0, 12), ["nom"] = nom, ["voiture"] = S(d["voiture"]), ["date"] = DateTime.Now.ToString("s"), ["etapes"] = new JsonArray(et.Select(x => connues.Contains(S(x["row"])) ? (JsonNode)new JsonObject { ["row"] = S(x["row"]), ["nom"] = S(x["nom"]), ["km"] = Nb(x["km"], 0), ["meteo"] = Meteos.Contains(S(x["meteo"])) ? S(x["meteo"]) : "clear", ["heure"] = Math.Clamp(Nb(x["heure"], 10), 0, 23.99), ["humidite"] = Math.Clamp(Nb(x["humidite"], 0), 0, 1) } : throw new Refus("Une de ces spéciales n'est plus dans le jeu.")).ToArray()) };
            l.Insert(0, o); Ecrire(F("mes-rallyes.json"), l);
        }
        JsonObject UnMod(JsonNode d) => LesMods().FirstOrDefault(m => S(m["cle"]) == S(d["cle"]) && m["actif"].GetValue<bool>() == (d["actif"]?.GetValue<bool>() ?? true)) ?? throw new Refus("Ce mod n'est plus là : la liste est relue.");
        void Basculer(JsonNode d)
        {
            PasLance(); var m = UnMod(d); bool actif = m["actif"].GetValue<bool>(); string de = actif ? Mods() : Ranges(), vers = actif ? Ranges() : Mods();
            var l = m["fichiers"].AsArray().Select(S).ToList();
            if (l.FirstOrDefault(f => File.Exists(Path.Combine(vers, f))) is string deja) throw new Refus($"{Path.GetFileName(deja)} existe déjà de l'autre côté.");
            var faits = new List<string>();
            try { foreach (var f in l) { Directory.CreateDirectory(Path.GetDirectoryName(Path.Combine(vers, f))); File.Move(Path.Combine(de, f), Path.Combine(vers, f)); faits.Add(f); } }
            catch { foreach (var f in faits) try { File.Move(Path.Combine(vers, f), Path.Combine(de, f)); } catch { } throw new Refus("Un fichier du mod est utilisé par un programme. Rien n'a changé."); }
        }
        void Supprimer(JsonNode d)
        {
            PasLance(); var m = UnMod(d); if (m["actif"].GetValue<bool>()) throw new Refus("Désactivez-le d'abord.");
            foreach (var f in m["fichiers"].AsArray()) File.Delete(Path.Combine(Ranges(), S(f)));
            var r = Registre(); r.Remove(S(m["cle"])); Ecrire(F("mods.json"), r);
        }
        static bool NomSur(string n) => n.Length > 0 && !n.Contains(':') && !Path.IsPathRooted(n) && !n.StartsWith("/") && n.Split('/').All(p => p != "" && p != "." && p != ".." && !Regex.IsMatch(p, "[*?\"<>|\\x00-\\x1f]|[. ]$"));
        /// Un zip reçu : un rallye du générateur, ou un mod (.pak, .ucas, .utoc). On ne prend que ces fichiers : aucun programme n'est ni lancé ni copié
        JsonObject Importer(string zip, string nom)
        {
            ZipArchive a; try { a = ZipFile.OpenRead(zip); } catch (InvalidDataException) { throw new Refus("Ce fichier n'est pas un zip lisible. Un .7z ou un .rar : décompressez-le, puis refaites un zip de ses fichiers."); }
            using (a)
            {
                var tout = a.Entries.Where(e => !e.FullName.EndsWith("/") && !e.FullName.EndsWith("\\")).Select(e => (E: e, N: e.FullName.Replace('\\', '/'))).ToList();
                if (tout.Any(x => !NomSur(x.N))) throw new Refus("Zip refusé : il contient un nom de fichier anormal.");
                if (tout.Any(x => x.N.Split('/').Length == 2 && x.N.EndsWith(".acrmg", StringComparison.OrdinalIgnoreCase))) {
                    var (cle, fiche, dossiers) = LireRallye(a); var ici = Path.Combine(Projets(), cle); return new JsonObject { ["genre"] = "rallye", ["cle"] = cle, ["pret"] = fiche != null, ["deja"] = new JsonArray(dossiers.Where(x => Directory.Exists(Path.Combine(ici, x))).Select(x => (JsonNode)(NomDe(cle, x) ?? x.ToUpperInvariant())).ToArray()) };
                }
                return Poser(tout.Select(x => (x.N, x.E.Length, (Action<string>)(f => x.E.ExtractToFile(f, true)))).ToList(), nom);
            }
        }
        /// Un .7z ou un .rar : le tar de Windows sait les ouvrir. Tout sort dans un dossier à part, et seuls les bons fichiers en partent
        string Deballer(string archive)
        {
            string tar = _test != null ? "bsdtar" : Path.Combine(Environment.SystemDirectory, "tar.exe"), d = Path.Combine(F("reception"), "ouvert-" + Guid.NewGuid().ToString("N").Substring(0, 8));
            (int, string) Tar(params string[] a)
            {
                var i = new ProcessStartInfo(tar) { UseShellExecute = false, CreateNoWindow = true, RedirectStandardOutput = true, RedirectStandardError = true }; foreach (var x in a) i.ArgumentList.Add(x);
                using var p = Process.Start(i); var err = p.StandardError.ReadToEndAsync(); var t = p.StandardOutput.ReadToEnd(); p.WaitForExit(); Note("  tar : " + err.Result.Trim()); return (p.ExitCode, t);
            }
            const string non = "Ce Windows ne sait pas ouvrir cette archive : décompressez-la, puis déposez les fichiers qu'elle contient.";
            try
            {
                var (code, liste) = Tar("-tf", archive); if (code != 0) throw new Refus(non);
                if (liste.Split('\n').Select(x => x.Trim('\r').Replace('\\', '/').TrimEnd('/')).Any(x => x != "" && !NomSur(x.StartsWith("./") ? x.Substring(2) : x) && x != ".")) throw new Refus("Archive refusée : elle contient un nom de fichier anormal.");
                Directory.CreateDirectory(d); if (Tar("-xf", archive, "-C", d).Item1 != 0) throw new Refus(non); return d;
            }
            catch (System.ComponentModel.Win32Exception) { throw new Refus(non); }
            catch { if (Directory.Exists(d)) Directory.Delete(d, true); throw; }
        }
        static List<string> Dedans(string d) => Directory.EnumerateFiles(d, "*", new EnumerationOptions { RecurseSubdirectories = true, AttributesToSkip = FileAttributes.ReparsePoint }).Where(f => !new FileInfo(f).Attributes.HasFlag(FileAttributes.ReparsePoint)).ToList();
        JsonObject ImporterArchive(string f, string nom)
        {
            var d = Deballer(f);
            try { return Poser(Dedans(d).Select(x => (Path.GetRelativePath(d, x).Replace('\\', '/'), new FileInfo(x).Length, (Action<string>)(v => File.Move(x, v, true)))).ToList(), nom); } finally { Directory.Delete(d, true); }
        }
        /// Des fichiers déjà décompressés, ajoutés à la main
        JsonObject ImporterFichiers(string lot, string nom)
        {
            var d = Path.Combine(F("reception"), Lot(lot)); if (!Directory.Exists(d)) throw new Refus("Rien n'est arrivé : recommencez.");
            try { return Poser(Directory.GetFiles(d).Select(x => (Path.GetFileName(x), new FileInfo(x).Length, (Action<string>)(f => File.Move(x, f, true)))).ToList(), nom); } finally { Directory.Delete(d, true); }
        }
        static string Lot(string s) => Regex.IsMatch(s ?? "", "^[0-9a-f]{8,40}$") ? "lot-" + s : throw new Refus("Demande illisible.");
        JsonObject Poser(List<(string N, long Octets, Action<string> Ecrire)> tout, string nom)
        {
            {
                var l = tout.Where(x => Trio.Contains(Path.GetExtension(x.N).ToLowerInvariant())).ToList();
                if (l.Count == 0) throw new Refus("Il n'y a là ni rallye du générateur, ni mod du jeu (.pak, .ucas, .utoc).");
                foreach (var g in l.GroupBy(x => Path.ChangeExtension(x.N, null)))
                {
                    var ext = g.Select(x => Path.GetExtension(x.N).ToLowerInvariant()).ToHashSet();
                    if (ext.Contains(".utoc") != ext.Contains(".ucas") || !ext.Contains(".pak")) throw new Refus($"Mod incomplet : il manque un des fichiers de {Path.GetFileName(g.Key)} (.pak, .ucas, .utoc).");
                }
                if (l.Any(x => Path.GetFileName(x.N).StartsWith(Prefixe, StringComparison.OrdinalIgnoreCase))) throw new Refus("Ce sont les fichiers fabriqués par le générateur : demandez plutôt le zip exporté depuis « Importer / Exporter ».");
                PasLance(); var mods = Mods() ?? throw new Refus("Assetto Corsa Rally est introuvable."); Directory.CreateDirectory(mods);
                var noms = l.Select(x => Path.GetFileName(x.N)).ToList();   // à plat, comme les auteurs le demandent
                if (noms.Distinct(StringComparer.OrdinalIgnoreCase).Count() < noms.Count) throw new Refus("Ce zip propose plusieurs versions du même mod : gardez-en une seule, puis refaites le zip.");
                foreach (var racine in new[] { mods, Ranges() }) if (Directory.Exists(racine) && noms.FirstOrDefault(n => File.Exists(Path.Combine(racine, n))) is string deja) throw new Refus($"Ce mod est déjà là ({deja}). Pour le mettre à jour, désactivez puis supprimez l'ancien.");
                long octets = l.Sum(x => x.Octets); if (new DriveInfo(Path.GetPathRoot(Path.GetFullPath(mods))).AvailableFreeSpace < octets * 1.05) throw new Refus("Pas assez de place sur le disque du jeu.");
                var faits = new List<string>();
                try { foreach (var x in l) { var f = Path.Combine(mods, Path.GetFileName(x.N)); x.Ecrire(f + ".part"); faits.Add(f); } foreach (var f in faits) File.Move(f + ".part", f); }
                catch { foreach (var f in faits) { File.Delete(f + ".part"); File.Delete(f); } throw; }
                var r = Registre();
                r[Guid.NewGuid().ToString("N").Substring(0, 12)] = new JsonObject { ["nom"] = nom, ["date"] = DateTime.Now.ToString("s"), ["fichiers"] = new JsonArray(noms.Select(n => (JsonNode)n).ToArray()) };
                Ecrire(F("mods.json"), r); return new JsonObject { ["genre"] = "mod", ["nom"] = nom, ["speciale"] = noms.Any(n => n.EndsWith(".utoc", StringComparison.OrdinalIgnoreCase) && ADesMenus(Path.Combine(mods, n))) };
            }
        }
        // ---------- les spéciales du générateur : dans le jeu, ou rangées ----------
        // Rangée, une spéciale quitte les dossiers que le générateur installe : sans cela, sa prochaine installation la remettrait.
        string Specs() => Path.Combine(Travail(), "acr", "specs-ir"); string Dist() => Path.Combine(Travail(), "acr", "additive", "dist"); string Contenus() => Path.Combine(Travail(), "acr", "install", "ir-content"); string RangeesS() => Path.Combine(Travail(), "acr", "launcher-rangees");
        string Conteneur(string dossier, string id) => Path.Combine(dossier, $"{Prefixe}_s_{id}_P.utoc");
        static bool PerduE(string ird) => ird == null || !File.Exists(Path.Combine(ird, "stage.json"));
        List<JsonObject> Installees()
        {
            var l = new List<JsonObject>(); var mods = Mods(); if (Travail() == null || mods == null) return l;
            var ids = (LireJson(Path.Combine(Travail(), "acr", "install", "state.json"))?["ids"] as JsonArray ?? new JsonArray()).Select(x => S(x)?.ToLowerInvariant()).ToHashSet(); var souvenirs = LireJson(F("souvenirs.json")) as JsonObject ?? new JsonObject(); var vus = new HashSet<string>();
            void Ajouter(string f, string boites, bool rangee)
            {
                var id = Path.GetFileNameWithoutExtension(f).ToLowerInvariant(); if (!Regex.IsMatch(id, "^[a-z0-9_]+$") || vus.Contains(id) || !File.Exists(Conteneur(boites, id))) return;
                var spec = LireJson(f); if (spec == null) return; vus.Add(id); var ird = S(spec["IrDir"]); var ir = (ird == null ? null : Ir(ird)) ?? souvenirs[S(spec["Id"]) ?? id] as JsonObject; var projet = ird == null ? null : Projet(ird);
                l.Add(new JsonObject
                {
                    ["id"] = id, ["nom"] = S(ir?["name"]) ?? S(spec["Id"]) ?? id, ["rallye"] = S(spec["Location"]?["PlateName"]) ?? S(spec["Location"]?["Name"]) ?? "", ["km"] = Nb((spec["Variants"] as JsonArray)?.FirstOrDefault()?["Length"], 0), ["trace"] = ir?["trace"]?.DeepClone(),
                    ["actif"] = !rangee && ids.Contains(id) && File.Exists(Conteneur(mods, id)), ["octets"] = Directory.GetFiles(boites, $"{Prefixe}_s_{id}_P.*").Sum(x => new FileInfo(x).Length), ["perdue"] = PerduE(ird), ["projet"] = projet == null ? null : Path.GetFileName(projet), ["ss"] = ird == null ? null : Path.GetFileName(Path.GetDirectoryName(Path.GetDirectoryName(ird.TrimEnd('\\', '/'))))
                });
            }
            if (Directory.Exists(Specs())) foreach (var f in Directory.GetFiles(Specs(), "*.json")) Ajouter(f, Dist(), false);
            if (Directory.Exists(RangeesS())) foreach (var d in Directory.GetDirectories(RangeesS())) { var f = Path.Combine(d, Path.GetFileName(d) + ".json"); if (File.Exists(f)) Ajouter(f, d, true); }
            return l.OrderBy(x => S(x["rallye"]), StringComparer.CurrentCultureIgnoreCase).ThenBy(x => S(x["ss"])).ThenBy(x => S(x["nom"])).ToList();
        }
        /// Les spéciales tracées dans le générateur qui n'ont encore jamais été installées
        JsonArray PasInstallees(List<JsonObject> la)
        {
            var l = new JsonArray(); var p = Projets(); if (!Directory.Exists(p)) return l; var deja = la.Select(x => S(x["projet"]) + "/" + S(x["ss"])).ToHashSet(StringComparer.OrdinalIgnoreCase);
            static string Nom(string f, string bloc) { try { var m = Regex.Match(File.ReadAllText(f), @"(?m)^\[" + bloc + @"\][^\[]*?^name\s*=\s*\x22((?:[^\x22\\]|\\.)*)\x22"); return m.Success && m.Groups[1].Value != "" ? m.Groups[1].Value : null; } catch (IOException) { return null; } }
            foreach (var d in Directory.GetDirectories(p).OrderBy(x => x))
            {
                var c = Path.GetFileName(d); var a = Path.Combine(d, c + ".acrmg"); if (!File.Exists(a)) continue;
                var ss = new JsonArray(Directory.GetDirectories(d).OrderBy(x => x).Where(x => File.Exists(Path.Combine(x, Path.GetFileName(x) + ".toml")) && !deja.Contains(c + "/" + Path.GetFileName(x))).Select(x => (JsonNode)(Nom(Path.Combine(x, Path.GetFileName(x) + ".toml"), "stage") ?? Path.GetFileName(x).ToUpperInvariant())).ToArray());
                if (ss.Count > 0) l.Add(new JsonObject { ["projet"] = c, ["nom"] = Nom(a, "location") ?? c, ["speciales"] = ss });
            }
            return l;
        }
        static void Deplacer(IEnumerable<(string De, string Vers)> l)
        {
            var faits = new List<(string De, string Vers)>();
            try { foreach (var x in l) { Directory.CreateDirectory(Path.GetDirectoryName(x.Vers)); File.Move(x.De, x.Vers, true); faits.Add(x); } }
            catch (Exception e) when (e is IOException || e is UnauthorizedAccessException) { foreach (var x in faits) try { File.Move(x.Vers, x.De, true); } catch { } throw new Refus("Un fichier de la spéciale est utilisé par un programme : fermez-le, puis recommencez."); }
        }
        List<(string, string)> Fichiers(string id, bool ranger)
        {
            var d = Path.Combine(RangeesS(), id); var l = new List<(string, string)>(); void P(string a, string b) { if (File.Exists(ranger ? a : b)) l.Add(ranger ? (a, b) : (b, a)); }
            foreach (var f in Directory.Exists(ranger ? Dist() : d) ? Directory.GetFiles(ranger ? Dist() : d, $"{Prefixe}_s_{id}_P.*") : Array.Empty<string>()) P(Path.Combine(Dist(), Path.GetFileName(f)), Path.Combine(d, Path.GetFileName(f)));
            P(Path.Combine(Contenus(), id + ".json"), Path.Combine(d, "contenu", id + ".json")); P(Path.Combine(Specs(), id + ".json"), Path.Combine(d, id + ".json"));
            return l;
        }
        List<string> Installables() => Directory.Exists(Specs()) ? Directory.GetFiles(Specs(), "*.json").Where(f => File.Exists(Conteneur(Dist(), Path.GetFileNameWithoutExtension(f).ToLowerInvariant()))).OrderBy(f => f).ToList() : new List<string>();
        /// Refait la liste du jeu avec ces spéciales, par-dessus celles des autres mods : le script du générateur s'en charge
        void PoserDansLeJeu(List<string> specs) => Seul(() => { PoserDansLeJeu_(specs); return 0; });
        void PoserDansLeJeu_(List<string> specs)
        {
            string jeu = Jeu(), w = Travail(), appli = Appli() ?? throw new Refus("ACR Map Generator est introuvable."), b = Path.Combine(appli, "_internal", "builder"); string Q(string s) => "'" + Regex.Replace(s, "['\u2018\u2019\u201a\u201b]", "$0$0") + "'";   // PowerShell ferme aussi une chaîne sur une apostrophe courbe
            
            var perdues = specs.Where(f => PerduE(S(LireJson(f)?["IrDir"]))).Select(f => Installees().FirstOrDefault(x => S(x["id"]) == Path.GetFileNameWithoutExtension(f).ToLowerInvariant())).Select(x => S(x?["nom"])).ToList();
            if (perdues.Count > 0) throw new Refus($"Les fichiers de {string.Join(", ", perdues)} ne sont plus dans le générateur : décochez-les aussi, ou réinstallez-les depuis le générateur.");
            MettreOutils(); var milieu = Milieu(jeu, w, appli);
            if (specs.Count > 0 && !milieu.ContainsKey("ACR_USMAP") && Description(jeu, w, appli).Outil) throw new Refus("Le jeu a changé depuis la dernière fois. Dans Réglages, cliquez sur « Préparer ce PC », puis recommencez. Rien n'a été changé ici.");
            if (Commande(new[] { "-Command", $"& {Q(Path.Combine(b, "scripts", "install-ir-stages.ps1"))} -Prefix {Q(Prefixe)} {(specs.Count > 0 ? "-Stages " + string.Join(", ", specs.Select(Q)) : "-Uninstall")}; exit $LASTEXITCODE" }, milieu, b, new StringBuilder()) != 0) throw new Refus("Le jeu n'a pas pu être mis à jour. Le journal, dans Réglages, en donne la raison.");
        }
        void Ranger(JsonArray mettre, JsonArray retirer, bool supprimer)
        {
            PasLance(); if (Travail() == null) throw new Refus("ACR Map Generator n'a encore rien installé."); GenerateurFerme(); Nettoyer();
            var la = Installees(); JsonObject Une(JsonNode n) => la.FirstOrDefault(x => S(x["id"]) == S(n)) ?? throw new Refus("Cette spéciale n'est plus là : la liste est relue.");
            var plus = (mettre ?? new JsonArray()).Select(Une).ToList(); var moins = (retirer ?? new JsonArray()).Select(Une).ToList(); if (plus.Count + moins.Count == 0) throw new Refus("Rien à changer.");
            var perdue = plus.FirstOrDefault(x => x["perdue"].GetValue<bool>()); if (perdue != null) throw new Refus($"Le rallye de « {S(perdue["nom"])} » n'est plus dans le générateur : elle ne peut pas être remise.");
            Tache(supprimer ? "Suppression…" : "Mise à jour des spéciales du jeu…", () =>
            {
                bool Rangee(JsonObject x) => !File.Exists(Path.Combine(Specs(), S(x["id"]) + ".json"));
                var remis = plus.Where(Rangee).ToList(); var ote = moins.Where(x => !Rangee(x)).ToList(); var retour = remis.SelectMany(x => Fichiers(S(x["id"]), false)).ToList();
                Deplacer(retour);
                if (plus.Count + ote.Count > 0)
                    try { PoserDansLeJeu(Installables().Where(f => !ote.Any(x => S(x["id"]) == Path.GetFileNameWithoutExtension(f).ToLowerInvariant())).ToList()); }
                    catch { Deplacer(retour.Select(x => (x.Item2, x.Item1))); throw; }
                foreach (var x in ote) { var d = Path.Combine(RangeesS(), S(x["id"])); if (Directory.Exists(d)) Directory.Delete(d, true); Deplacer(Fichiers(S(x["id"]), true)); }
                if (supprimer) foreach (var x in moins) { var d = Path.Combine(RangeesS(), S(x["id"])); if (Directory.Exists(d)) Directory.Delete(d, true); }
                foreach (var x in remis) { var d = Path.Combine(RangeesS(), S(x["id"])); if (Directory.Exists(d)) Directory.Delete(d, true); }
                _avis = supprimer ? "C'est supprimé. Le tracé reste dans le générateur." : "C'est fait : le menu du jeu est à jour.";
            });
        }
        /// Les menus du jeu ne montrent qu'une liste de spéciales, celle du dernier mod : on les réunit
        void Reunir()
        {
            PasLance(); if (Travail() == null || Installables().Count == 0) throw new Refus("Aucune spéciale du générateur n'est installée : rien à réunir.");
            Tache("Réunion des spéciales dans le menu du jeu…", () => { PoserDansLeJeu(Installables()); _avis = "C'est fait : toutes les spéciales sont dans le menu du jeu."; });
        }
        void OuvrirProjet(string c)
        {
            var p = Path.Combine(Projets(), c ?? "", c + ".acrmg"); if (!Regex.IsMatch(c ?? "", "^[a-z0-9][a-z0-9_]*$") || !File.Exists(p)) throw new Refus("Ce rallye n'est plus dans le générateur.");
            if (_test != null) File.WriteAllText(Path.Combine(_test, "ouvert"), p); else using (Process.Start(new ProcessStartInfo(p) { UseShellExecute = true })) { }
        }
        void OuvrirGenerateur()
        {
            var a = Appli(); var f = a == null ? null : Path.Combine(a, "ACRMapGenerator.exe");
            if (_test != null) { File.WriteAllText(Path.Combine(_test, "generateur"), f ?? "page"); return; }
            // pas encore là : sa page, d'où on l'installe
            if (f == null || !File.Exists(f) || Outil() == null) { Navigateur("https://github.com/CaptainGrosCHEH/ACRSimpleSpecialGenerator"); return; }
            try { using var _ = Process.Start(new ProcessStartInfo(f) { UseShellExecute = true, WorkingDirectory = a }); } catch (System.ComponentModel.Win32Exception) { throw new Refus("Windows n'a pas ouvert ACR Simple Special Generator."); }
        }
        void OuvrirMods() { var m = Mods() ?? throw new Refus("Assetto Corsa Rally est introuvable."); Directory.CreateDirectory(m); if (W) using (Process.Start(new ProcessStartInfo(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "explorer.exe")) { UseShellExecute = true, ArgumentList = { m } })) { } }

        // ---------- en ligne : le site choisi par le pilote ----------
        // Le jeton est à lui seul, donné par le site après sa connexion Steam. Il ne part qu'à cette adresse, jamais ailleurs.
        static readonly HttpClient Web = new HttpClient(new HttpClientHandler { AllowAutoRedirect = false }) { Timeout = TimeSpan.FromSeconds(60) };
        class Coupe : Exception { public Coupe(string m) : base(m) { } }   // le réseau : à refaire plus tard
        string _code = "", _enligneErreur = ""; int _lien; JsonArray _liste; bool _aVoir = true; readonly AutoResetEvent _aEnvoyer = new AutoResetEvent(false);
        string Site() => S(_reglages["site"]);
        JsonObject Compte() => LireJson(F("compte.json")) as JsonObject ?? new JsonObject();
        static Uri Adr(string s)
        {
            s = (s ?? "").Trim(); if (!s.Contains("://")) s = "https://" + s;
            if (!Uri.TryCreate(s, UriKind.Absolute, out var u) || u.UserInfo != "") throw new Refus("Cette adresse n'est pas lisible. Exemple : https://monsite.fr/rallye/");
            if (u.Scheme != "https" && !(u.Scheme == "http" && u.IsLoopback)) throw new Refus("Il faut une adresse en https:// : sinon votre jeton passerait en clair.");
            var p = u.AbsolutePath; if (p.EndsWith(".php")) p = p.Substring(0, p.LastIndexOf('/') + 1); if (!p.EndsWith("/")) p += "/";
            return new Uri(u.GetLeftPart(UriPartial.Authority) + p);
        }
        HttpResponseMessage Appeler(string a, HttpContent corps, string jeton, Dictionary<string, string> tetes = null)
        {
            var q = new HttpRequestMessage(corps == null ? HttpMethod.Get : HttpMethod.Post, new Uri(Adr(Site() ?? throw new Refus("Indiquez d'abord l'adresse du site.")), "api.php?a=" + a)) { Content = corps };
            if (jeton != null) q.Headers.Add("X-Jeton", jeton);
            foreach (var t in tetes ?? new Dictionary<string, string>()) q.Headers.Add(t.Key, t.Value);
            try { return Web.Send(q, HttpCompletionOption.ResponseHeadersRead); } catch (Exception e) when (e is HttpRequestException || e is OperationCanceledException) { throw new Coupe("Le site ne répond pas : vérifiez l'adresse et la connexion."); }
        }
        JsonNode Lire(HttpResponseMessage r)
        {
            using (r)
            {
                if ((int)r.StatusCode / 100 == 3) { var v = r.Headers.Location; throw new Refus(v != null && v.IsAbsoluteUri ? $"Le site renvoie vers {v.GetLeftPart(UriPartial.Authority)} : utilisez cette adresse-là." : "Le site répond, mais ce n'est pas celui du launcher à cette adresse."); }
                string t; try { using var s = r.Content.ReadAsStream(); using var m = new MemoryStream(); var b = new byte[65536]; int k; while ((k = s.Read(b, 0, b.Length)) > 0) { m.Write(b, 0, k); if (m.Length > 30 * 1024 * 1024) throw new Refus("La réponse du site est anormalement grosse."); } t = Encoding.UTF8.GetString(m.GetBuffer(), 0, (int)m.Length); } catch (Exception e) when (e is IOException || e is HttpRequestException) { throw new Coupe("La connexion a été coupée."); }
                JsonNode n = null; try { n = JsonNode.Parse(t); } catch (JsonException) { }
                if (!(n is JsonObject || n is JsonArray)) { if ((int)r.StatusCode >= 500) throw new Coupe("Le site a un problème : réessayez plus tard."); throw new Refus("Le site répond, mais ce n'est pas celui du launcher à cette adresse."); }
                if (r.StatusCode == HttpStatusCode.Unauthorized) { lock (_verrou) File.Delete(F("compte.json")); throw new Refus(S(n["erreur"]) ?? "Reconnectez-vous au site."); }
                if (!r.IsSuccessStatusCode) { var m = S(n["erreur"]) ?? "Le site a refusé."; if ((int)r.StatusCode >= 500 || (int)r.StatusCode == 429) throw new Coupe(m); throw new Refus(m); }
                return n;
            }
        }
        string Jeton() { var j = Compte(); return S(j["site"]) == Site() ? S(j["jeton"]) : null; }
        JsonNode Demander(string a, JsonNode d) => Lire(Appeler(a, new StringContent(d.ToJsonString(), Encoding.UTF8, "application/json"), Jeton() ?? throw new Refus("Connectez-vous d'abord au site.")));
        void ReglerSite(string s)
        {
            if (string.IsNullOrWhiteSpace(s)) { lock (_verrou) { _reglages.Remove("site"); Ecrire(F("reglages.json"), _reglages); } return; }
            var u = Adr(s).ToString(); var inv = Regex.Match(s, @"[?&]i=([^&#\s]{1,200})"); var avant = Site(); lock (_verrou) _reglages["site"] = u;
            try { var n = Lire(Appeler("bonjour", null, null)); if (S(n["site"]) != "acr-simple-launcher") throw new Refus("Le site répond, mais ce n'est pas celui du launcher à cette adresse."); lock (_verrou) { _reglages["siteNom"] = S(n["nom"]); if (inv.Success) _reglages["siteInvitation"] = Uri.UnescapeDataString(inv.Groups[1].Value); else if (avant != u) _reglages.Remove("siteInvitation"); _code = ""; _lien++; _liste = null; _aVoir = true; Ecrire(F("reglages.json"), _reglages); } }
            catch { lock (_verrou) { if (avant == null) _reglages.Remove("site"); else _reglages["site"] = avant; } throw; }
        }
        void Navigateur(string u) { if (_test != null) File.WriteAllText(Path.Combine(_test, "navigateur"), u); if (W) using (Process.Start(new ProcessStartInfo(u) { UseShellExecute = true })) { } }
        /// Avec Steam : tout se passe dans le navigateur, chez Steam. Le launcher ne montre qu'un code, à reconnaître sur le site
        void Relier()
        {
            var site = Site(); StringContent C(JsonObject o) => new StringContent(o.ToJsonString(), Encoding.UTF8, "application/json"); var n = Lire(Appeler("lien/debut", C(new JsonObject { ["pc"] = Environment.MachineName }), null));
            string code = S(n["code"]) ?? "", secret = S(n["secret"]); if (!Regex.IsMatch(code, "^[A-Z0-9]{8}$")) throw new Refus("Réponse du site illisible.");
            int moi; lock (_verrou) { _code = code; moi = ++_lien; _enligneErreur = ""; } var page = new Uri(Adr(site), "index.php?p=lier&code=" + code + (S(_reglages["siteInvitation"]) is string inv ? "&i=" + Uri.EscapeDataString(inv) : "")).ToString();
            if (_test != null) File.WriteAllText(Path.Combine(_test, "page"), page); else Navigateur(page);
            new Thread(() =>
            {
                var c = Stopwatch.StartNew();
                while (!_fin && moi == _lien && c.Elapsed.TotalMinutes < 14)
                {
                    Thread.Sleep(_test != null ? 300 : 3000);
                    try
                    {
                        var r = Lire(Appeler("lien/fin", C(new JsonObject { ["secret"] = secret }), null)); if (!Regex.IsMatch(S(r["jeton"]) ?? "", "^[0-9a-f]{64}$")) continue;
                        lock (_verrou) { if (moi != _lien) return; Ecrire(F("compte.json"), new JsonObject { ["site"] = site, ["jeton"] = S(r["jeton"]), ["pseudo"] = S(r["pseudo"]) }); _code = ""; _liste = null; _aVoir = true; }
                        _aEnvoyer.Set(); return;
                    }
                    catch (Coupe) { }
                    catch (Refus e) { lock (_verrou) if (moi == _lien) { _enligneErreur = e.Message; _code = ""; } return; }
                }
                lock (_verrou) if (moi == _lien) _code = "";
            }) { IsBackground = true }.Start();
        }
        /// La route telle que le site la compare : hauteurs (cm) tous les mètres, tracé et largeur tous les 10 m, revêtements
        static JsonObject Profil(string ir)
        {
            var lit = new Utf8JsonReader(File.ReadAllBytes(Path.Combine(ir, "stage.json"))); lit.Read(); JsonArray l = null, seg = null;
            while (lit.Read() && lit.TokenType == JsonTokenType.PropertyName) { var n = lit.GetString(); lit.Read(); if (n == "road_line") l = JsonNode.Parse(ref lit) as JsonArray; else if (n == "surface_segments") seg = JsonNode.Parse(ref lit) as JsonArray; else lit.Skip(); }
            if (l == null) throw new Refus("Cette spéciale est trop ancienne pour être comparée : regénérez-la.");
            JsonNode Cm(JsonNode v) => (int)Math.Round(Nb(v, 0) * 100); var y = new JsonArray(); var c = new JsonArray(); var s = new JsonArray();
            for (int i = 0; i < l.Count; i++) { y.Add(Cm(l[i][1])); if (i % 10 == 0) { c.Add(Cm(l[i][0])); c.Add(Cm(l[i][2])); c.Add(Cm(l[i].AsArray().Count > 3 ? l[i][3] : null)); } }
            foreach (var x in seg ?? new JsonArray()) s.Add(new JsonArray(S(x["surface"]) ?? "", (int)Math.Round(Nb(x["from"], 0)), (int)Math.Round(Nb(x["to"], 0))));
            return new JsonObject { ["y"] = y, ["c"] = c, ["s"] = s };
        }
        readonly object _routesVerrou = new object();
        /// Le numéro de cette route sur le site ; demandé une fois
        int RouteEnLigne(JsonObject sp, JsonNode va)
        {
            lock (_routesVerrou)
            {
                var r = LireJson(F("routes.json")) as JsonObject ?? new JsonObject(); var k = $"{Site()}|{S(va["row"])}|{S(sp["version"])}";
                if (r[k] != null) return r[k].GetValue<int>();
                if (sp["officielle"] != null)
                {
                    var plat = new JsonArray(Enumerable.Range(0, 100).Select(_ => (JsonNode)0).ToArray());
                    var o = Demander("route", new JsonObject { ["row"] = S(va["row"]), ["km"] = Nb(va["km"], 0), ["nom"] = S(sp["nom"]), ["rallye"] = S(sp["rallye"]), ["variante"] = "Complète", ["trace"] = new JsonArray(), ["profil"] = new JsonObject { ["y"] = plat, ["c"] = new JsonArray(), ["s"] = new JsonArray() } });
                    r[k] = o["route"].GetValue<int>(); Ecrire(F("routes.json"), r); return r[k].GetValue<int>();
                }
                var ir = S(sp["ir"]); if (ir == null || S(sp["version"]) == null) throw new Refus("Les fichiers de cette spéciale ne sont plus sur le PC.");
                var tr = sp["trace"]?.DeepClone() as JsonArray ?? new JsonArray(); if (va["inverse"]?.GetValue<bool>() == true) tr = new JsonArray(tr.Reverse().Select(x => x.DeepClone()).ToArray());
                var n = Demander("route", new JsonObject { ["row"] = S(va["row"]), ["km"] = Nb(va["km"], 0), ["nom"] = S(sp["nom"]), ["rallye"] = S(sp["rallye"]), ["variante"] = S(va["nom"]), ["trace"] = tr, ["profil"] = Profil(ir) });
                r[k] = n["route"].GetValue<int>(); Ecrire(F("routes.json"), r); return r[k].GetValue<int>();
            }
        }
        (JsonObject, JsonNode) Trouver(string row) { foreach (var s in Speciales()) foreach (var v in s["variantes"].AsArray()) if (S(v["row"]) == row) return (s, v); return (null, null); }
        static bool Envoyable(JsonNode c) => c["row"] != null && c["version"] != null && c["doute"] == null && c["enligne"] == null && c["refus"] == null;
        void Envois()
        {
            var vu = Stopwatch.StartNew();
            while (!_fin)
            {
                _aEnvoyer.WaitOne(_test != null ? 1500 : 60000);
                if (Jeton() == null) continue;
                if (_aVoir || vu.Elapsed.TotalMinutes > (_test != null ? 0.03 : 10)) try { Actualiser(); vu.Restart(); } catch (Exception e) { Note("mises à jour : " + e.Message); }
                string parti; lock (_verrou) parti = _essaiADire;
                if (parti != null) try { Demander("essai/parti", new JsonObject { ["jeton"] = parti }); lock (_verrou) if (_essaiADire == parti) _essaiADire = null; } catch (Exception e) { Note("essai : " + e.Message); if (e is Refus) lock (_verrou) _essaiADire = null; }
                if (_reglages["envoi"]?.GetValue<bool>() == false) continue;
                List<JsonNode> l; lock (_verrou) l = _chronos.Where(Envoyable).Select(c => c.DeepClone()).ToList();
                foreach (var c in l)
                {
                    string champ = "enligne"; JsonNode val;
                    try
                    {
                        var (sp, va) = Trouver(S(c["row"]));
                        if (sp == null || S(sp["version"]) != S(c["version"])) { champ = "refus"; val = "la route a changé avant l'envoi"; }
                        else
                        {
                            var d = new JsonObject { ["route"] = RouteEnLigne(sp, va) }; foreach (var k in new[] { "cle", "ms", "metres", "voiture", "voitureNom", "remises", "meteo", "humidite", "date", "passages", "essai" }) if (k != "essai" || c[k] != null) d[k] = c[k]?.DeepClone();
                            if (c["penalite"] != null) { d["ms"] = (int)(Nb(c["ms"], 0) - Nb(c["penalite"], 0)); d["penalite"] = c["penalite"].DeepClone(); }   // l'horloge et la pénalité, à part
                            var n = Demander("chrono", d); val = n["rang"]?.GetValue<int>() ?? 0; lock (_verrou) _enligneErreur = !string.IsNullOrEmpty(S(n["essai"])) ? "Championnat : " + S(n["essai"]) : "";
                        }
                    }
                    catch (Refus e) { if (Jeton() == null) { lock (_verrou) _enligneErreur = e.Message; break; } champ = "refus"; val = e.Message; }
                    catch (Exception e) { lock (_verrou) _enligneErreur = e.Message; Note("envoi : " + e.Message); break; }
                    lock (_verrou) { var o = _chronos.FirstOrDefault(x => S(x["cle"]) == S(c["cle"])); if (o != null) { o[champ] = val; if (champ == "enligne" && c["penalite"] != null) o["penaliteDite"] = true; Ecrire(F("chronos.json"), _chronos); } }
                }
                // une pénalité connue après l'envoi du temps
                lock (_verrou) l = _chronos.Where(PenaliteADire).Select(c => c.DeepClone()).ToList();
                foreach (var c in l)
                {
                    try { Demander("chrono/penalite", new JsonObject { ["cle"] = S(c["cle"]), ["penalite"] = c["penalite"].DeepClone() }); }
                    catch (Refus e) { if (Jeton() == null || e.Message.StartsWith("Demande inconnue")) break; Note("pénalité : " + e.Message); }
                    catch (Exception e) { Note("pénalité : " + e.Message); break; }
                    lock (_verrou) { var o = _chronos.FirstOrDefault(x => S(x["cle"]) == S(c["cle"])); if (o != null) { o["penaliteDite"] = true; Ecrire(F("chronos.json"), _chronos); _faites++; } }
                }
            }
        }
        // Chaque rallye en ligne a un auteur, seul à pouvoir le changer. Ici on retient la version que ce PC a reçue ou envoyée.
        string Projets() { var t = S(ReglagesAppli()["work_dir"]) ?? S(ReglagesAppli()["projects_dir"]); return Path.Combine(string.IsNullOrEmpty(t) ? Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.UserProfile), "ACR Map Generator") : t, "Projects"); }
        static string Projet(string ir) => ir == null ? null : Path.GetDirectoryName(Path.GetDirectoryName(Path.GetDirectoryName(ir.TrimEnd('\\', '/'))));
        JsonObject Suivis() => LireJson(F("rallyes.json")) as JsonObject ?? new JsonObject();
        JsonObject Suivi(string cle) => Suivis()[Site() + "|" + cle] as JsonObject;
        void Retenir(string cle, JsonObject o) { lock (_verrou) { var l = Suivis(); l[Site() + "|" + cle] = o; Ecrire(F("rallyes.json"), l); } }
        /// Un nom venu du site devient un nom de dossier : rien d'autre que des lettres et des chiffres, donc ni chemin ni partage réseau
        static readonly Regex CleSure = new Regex("^[a-z0-9][a-z0-9_]{0,79}\\z");
        void Actualiser() { var n = Demander("rallyes", new JsonObject()); var l = new JsonArray((n["rallyes"] as JsonArray ?? new JsonArray()).Where(x => x is JsonObject && CleSure.IsMatch(S(x["cle"]) ?? "") && x["speciales"] is JsonArray).Select(x => x.DeepClone()).ToArray()); lock (_verrou) { var c = Compte(); if (S(c["jeton"]) != null && S(n["pseudo"]) is string p && p != S(c["pseudo"])) { c["pseudo"] = p; Ecrire(F("compte.json"), c); } _liste = l; _aVoir = false; } }
        JsonNode EnLigne(Func<JsonNode, bool> f) { lock (_verrou) return _liste?.FirstOrDefault(f)?.DeepClone(); }
        /// absent, ajour, maj, ou present : un rallye de ce nom est là, sans qu'on sache quelle version
        string Situation(JsonNode r)
        {
            var c = S(r["cle"]); if (c == null || !Directory.Exists(Path.Combine(Projets(), c))) return "absent";
            var s = Suivi(c); return s == null || Nb(s["id"], 0) != Nb(r["id"], -1) ? "present" : Nb(s["version"], 0) < Nb(r["version"], 0) ? "maj" : r["pret"]?.GetValue<bool>() == true && !Installees().Any(x => S(x["projet"]) == c) ? "aremettre" : "ajour";
        }
        JsonObject Rallyes()
        {
            Actualiser(); JsonArray l; lock (_verrou) l = (JsonArray)_liste.DeepClone();
            foreach (var r in l) r["situation"] = Situation(r);
            // les rallyes de ce PC, spéciale par spéciale, et ce qui était coché au dernier envoi (rien : tout)
            var miens = new JsonObject(); var jeu = Speciales().Where(x => S(x["projet"]) != null).ToList();
            foreach (var cle in jeu.Select(x => S(x["projet"])).Distinct())
            {
                var ici = jeu.Where(x => S(x["projet"]) == cle).GroupBy(x => DossierDe(x)).ToDictionary(g => g.Key ?? "", g => g.First());
                miens[cle] = new JsonObject { ["choix"] = Suivi(cle)?["speciales"]?.DeepClone(), ["speciales"] = new JsonArray(DossiersDe(cle).Select(x => (JsonNode)new JsonObject { ["dossier"] = x, ["nom"] = (ici.TryGetValue(x, out var s) ? S(s["nom"]) : NomDe(cle, x)) ?? x.ToUpperInvariant(), ["jeu"] = s != null }).ToArray()) };
            }
            return new JsonObject { ["rallyes"] = l, ["miens"] = miens };
        }
        static string DossierDe(JsonNode s) { var ir = S(s["ir"]); return ir == null ? null : Path.GetFileName(Path.GetDirectoryName(Path.GetDirectoryName(ir.TrimEnd('\\', '/')))); }
        /// Les spéciales d'un rallye du générateur : une par dossier, installée dans le jeu ou non
        List<string> DossiersDe(string cle)
        {
            var p = Path.Combine(Projets(), cle); if (!Directory.Exists(p)) return new List<string>();
            return Directory.GetDirectories(p).Select(Path.GetFileName).Where(n => !n.StartsWith("_") && (File.Exists(Path.Combine(p, n, n + ".toml")) || File.Exists(Path.Combine(p, n, n + ".route.geojson")))).OrderBy(n => n.Length).ThenBy(n => n, StringComparer.Ordinal).ToList();
        }
        string NomDe(string cle, string d) { try { var m = Regex.Match(File.ReadAllText(Path.Combine(Projets(), cle, d, d + ".toml")), "(?m)^name\\s*=\\s*\"([^\"\\r\\n]+)\""); return m.Success ? m.Groups[1].Value : null; } catch (IOException) { return null; } }
        /// Ne garde dans le zip que les spéciales choisies. Un fichier de tracé posé à la racine les montrerait toutes : il part aussi
        static void Alleger(string f, string cle, HashSet<string> enlever)
        {
            using var a = ZipFile.Open(f, ZipArchiveMode.Update);
            foreach (var e in a.Entries.ToList()) { var p = e.FullName.Replace('\\', '/').Split('/'); if (p.Length > 2 ? enlever.Contains(p[1]) : p.Length == 2 && Regex.IsMatch(p[1], @"\.(kml|kmz|gpx|geojson)$", RegexOptions.IgnoreCase)) e.Delete(); }
        }
        void GenerateurFerme() { if (W && Process.GetProcessesByName("ACRMapGenerator").Length > 0) throw new Refus("ACR Map Generator est ouvert : enregistrez votre travail, fermez-le, puis recommencez."); }
        /// Le tracé d'un rallye, sans ce qui est téléchargé ni fabriqué : ce que le générateur appelle son projet
        void Exporter(string cle, string f)
        {
            var projet = new DirectoryInfo(Path.Combine(Projets(), cle)); if (!File.Exists(Path.Combine(projet.FullName, cle + ".acrmg"))) throw new Refus("Ce rallye n'est plus sur ce PC."); File.Delete(f);
            using var a = ZipFile.Open(f, ZipArchiveMode.Create);
            foreach (var x in projet.EnumerateFiles().Where(x => !Lien_(x) && Garde(x) && !x.Name.StartsWith(".") && x.Name != Fiche)) a.CreateEntryFromFile(x.FullName, $"{cle}/{x.Name}", CompressionLevel.Fastest);
            foreach (var ss in DossiersDe(cle)) MettreTrace(a, projet, cle, ss);
        }
        static void MettreTrace(ZipArchive a, DirectoryInfo projet, string cle, string ss)
        {
            var d = Path.Combine(projet.FullName, ss);
            foreach (var e in new DirectoryInfo(d).EnumerateFileSystemInfos().Where(e => !Lien_(e) && e.Name != "build" && e.Name != "stage_ir" && !e.Name.StartsWith("_")))
                foreach (var x in e is DirectoryInfo sd ? SousFichiers(sd) : new[] { (FileInfo)e }) if (Garde(x)) a.CreateEntryFromFile(x.FullName, $"{cle}/{ss}/{Path.GetRelativePath(d, x.FullName).Replace('\\', '/')}", CompressionLevel.Fastest);
        }
        /// Range un rallye reçu avec ceux du PC. Ses spéciales prennent la place des mêmes, gardées dans « Anciens rallyes » ; les autres restent
        void RangerRallye(string f, string cle)
        {
            string travail = Path.GetDirectoryName(Projets()), temp = Path.Combine(travail, "_reception_" + Guid.NewGuid().ToString("N").Substring(0, 8)), neuf = Path.Combine(temp, cle), cible = Path.Combine(Projets(), cle); Directory.CreateDirectory(Projets());
            var faits = new List<(string De, string Vers)>(); void Bouger(string de, string vers) { Directory.CreateDirectory(Path.GetDirectoryName(vers)); Directory.Move(de, vers); faits.Add((de, vers)); }
            try
            {
                using (var a = ZipFile.OpenRead(f))
                {
                    long reste = a.Entries.Sum(e => e.Length) + 65536; var b = new byte[1 << 17];
                    foreach (var e in a.Entries)
                    {
                        var n = e.FullName.Replace('\\', '/'); if (n.EndsWith("/")) continue; if (!NomSur(n) || n.Split('/')[0] != cle || Interdites.Contains(Path.GetExtension(n))) throw new Refus("Zip refusé : il contient un fichier anormal.");
                        var v = Path.Combine(temp, n.Replace('/', Path.DirectorySeparatorChar)); Directory.CreateDirectory(Path.GetDirectoryName(v));
                        using var i = e.Open(); using var o = File.Create(v); int k; while ((k = i.Read(b, 0, b.Length)) > 0) { if ((reste -= k) < 0) throw new Refus("Ce zip est anormalement gros : refusé."); o.Write(b, 0, k); }
                    }
                }
                foreach (var x in new[] { Fiche, "LISEZ-MOI.txt" }) File.Delete(Path.Combine(neuf, x));
                if (!Directory.Exists(cible)) { Bouger(neuf, cible); return; }
                var vieux = Path.Combine(travail, "Anciens rallyes", $"{cle}_{DateTime.Now:yyyy-MM-dd_HHmmss}"); for (int i = 2; Directory.Exists(vieux); i++) vieux = Path.Combine(travail, "Anciens rallyes", $"{cle}_{DateTime.Now:yyyy-MM-dd_HHmmss}_{i}");
                foreach (var d in Directory.GetDirectories(neuf).Select(Path.GetFileName))
                {
                    var place = Path.Combine(cible, d); bool avait = Directory.Exists(place); if (avait) Bouger(place, Path.Combine(vieux, d)); Bouger(Path.Combine(neuf, d), place);
                    // ce qui est téléchargé ou fabriqué suit, là où le zip ne l'apporte pas : une spéciale installée en a besoin
                    if (avait) foreach (var q in new[] { "build", "stage_ir" }) if (Directory.Exists(Path.Combine(vieux, d, q)) && !Directory.Exists(Path.Combine(place, q))) Bouger(Path.Combine(vieux, d, q), Path.Combine(place, q));
                }
                foreach (var x in Directory.GetFiles(neuf)) { var v = Path.Combine(cible, Path.GetFileName(x)); if (File.Exists(v)) { Directory.CreateDirectory(vieux); File.Copy(v, Path.Combine(vieux, Path.GetFileName(x)), true); } File.Copy(x, v, true); }
            }
            catch (Exception e)
            {
                for (int i = faits.Count - 1; i >= 0; i--) try { Directory.Move(faits[i].Vers, faits[i].De); } catch (Exception x) when (x is IOException || x is UnauthorizedAccessException) { Note("remise en place : " + x.Message); }
                if (e is IOException || e is UnauthorizedAccessException) { Note(e.Message); throw new Refus("Un fichier de ce rallye est utilisé par un programme, ou le disque est plein. Rien n'a été changé."); } throw;
            }
            finally { try { if (Directory.Exists(temp)) Directory.Delete(temp, true); } catch (IOException) { } }
        }
        void ImporterProjet(string cle, string f)
        {
            RangerRallye(f, cle); var p = Path.Combine(Projets(), cle, cle + ".acrmg"); if (!File.Exists(p)) throw new Refus("Le rallye n'est pas arrivé dans vos rallyes.");
            if (W && Appli() != null) try { using var _ = Process.Start(new ProcessStartInfo(p) { UseShellExecute = true }); } catch (System.ComponentModel.Win32Exception) { }
        }
        int Recevoir(int id, string cle, string f)   // rend la version reçue
        {
            using (var r = Appeler("zip&id=" + id, null, Jeton() ?? throw new Refus("Connectez-vous d'abord au site.")))
            {
                if (!r.IsSuccessStatusCode || r.Content.Headers.ContentType?.MediaType != "application/zip") { Lire(r); throw new Refus("Le site n'a pas envoyé de zip."); }
                using (var s = r.Content.ReadAsStream()) using (var o = File.Create(f)) { var b = new byte[65536]; long t = 0, total = r.Content.Headers.ContentLength ?? 0; int k; try { while ((k = s.Read(b, 0, b.Length)) > 0) { if (total > 5000000 && t / 2000000 != (t + k) / 2000000) _etape = $"Téléchargement, {100 * t / total} % de {Gros(total)}…"; if ((t += k) > 4L << 30) throw new Refus("Ce zip est anormalement gros : refusé."); o.Write(b, 0, k); } } catch (IOException) { throw new Coupe("La connexion a été coupée : recommencez."); } }
                try
                {
                    using var a = ZipFile.OpenRead(f); if (!a.Entries.Any(e => e.FullName == $"{cle}/{cle}.acrmg")) throw new Refus("Ce zip n'est pas le rallye attendu.");
                    // la taille annoncée peut mentir : on compte ce qui sort vraiment, avant d'ouvrir quoi que ce soit
                    long vrai = 0; var b = new byte[65536]; foreach (var e in a.Entries) { if (!NomSur(e.FullName.Replace('\\', '/').TrimEnd('/'))) throw new Refus("Rallye refusé : il contient un nom de fichier anormal."); using var x = e.Open(); int k; while ((k = x.Read(b, 0, b.Length)) > 0) if ((vrai += k) > 12L << 30) throw new Refus("Ce zip est anormalement gros : refusé."); }
                } catch (InvalidDataException) { throw new Coupe("Le téléchargement est incomplet : recommencez."); }
                return r.Headers.TryGetValues("X-Version", out var v) && int.TryParse(v.First(), out int n) ? n : 1;
            }
        }
        // ---------- exporter et importer, sans ouvrir le générateur ----------
        // Prête à rouler : le tracé et la spéciale fabriquée (« Stage IR »), avec ses crédits et sa fiche d'installation. Aucun fichier du
        // jeu : le mod se refait chez celui qui la reçoit, avec son propre jeu, par les scripts du générateur.
        const string Fiche = "launcher.json", FicheGenre = "acr-simple-launcher/speciales";
        static readonly HashSet<string> Interdites = new HashSet<string>(StringComparer.OrdinalIgnoreCase) { ".exe", ".dll", ".com", ".scr", ".pif", ".bat", ".cmd", ".ps1", ".psm1", ".psd1", ".vbs", ".vbe", ".js", ".jse", ".wsf", ".wsh", ".hta", ".lnk", ".url", ".msi", ".msp", ".reg", ".jar", ".cpl", ".inf", ".chm", ".pak", ".ucas", ".utoc" };
        static bool Lien_(FileSystemInfo f) => f.Attributes.HasFlag(FileAttributes.ReparsePoint);
        string FicheDe(string id) => new[] { Path.Combine(Specs(), id + ".json"), Path.Combine(RangeesS(), id, id + ".json") }.FirstOrDefault(File.Exists);
        List<JsonObject> AExporter(JsonNode d)
        {
            var ids = (d["ids"] as JsonArray ?? new JsonArray()).Select(S).ToList(); var l = Installees().Where(x => ids.Contains(S(x["id"]))).ToList();
            if (l.Count == 0 || l.Count != ids.Count) throw new Refus("Cette spéciale n'est plus là : la liste est relue.");
            if (l.Select(x => S(x["projet"])).Distinct().Count() > 1) throw new Refus("Ces spéciales viennent de plusieurs rallyes : exportez-les un par un.");
            var p = l.FirstOrDefault(x => x["perdue"].GetValue<bool>()); if (p != null || !CleSure.IsMatch(S(l[0]["projet"]) ?? "")) throw new Refus($"« {S((p ?? l[0])["nom"])} » n'est plus dans le dossier de ses rallyes : elle ne peut pas être exportée.");
            return l;
        }
        static IEnumerable<FileInfo> SousFichiers(DirectoryInfo d) => d.EnumerateFileSystemInfos().Where(x => !Lien_(x)).SelectMany(x => x is DirectoryInfo s ? SousFichiers(s) : new[] { (FileInfo)x });
        static bool Garde(FileInfo f) => !Interdites.Contains(f.Extension) && !f.Name.Contains(".bak") && !f.Name.EndsWith(".part") && !f.Name.EndsWith(".tmp") && !Regex.IsMatch(f.Name, @"\.pacenotes\..+\.json$");
        /// Ce qui part d'une spéciale fabriquée. La photo aérienne du sol, la moitié du poids, ne sert que sans les textures du jeu
        static IEnumerable<FileInfo> AEnvoyer(DirectoryInfo ird, JsonNode spec) => SousFichiers(ird).Where(x =>
        {
            var r = Path.GetRelativePath(ird.FullName, x.FullName).Replace('\\', '/'); return !Interdites.Contains(x.Extension) && r != "roadside.geojson" && !(spec["NativeGround"] is JsonObject && r.StartsWith("render/ground_bake/"));
        });
        JsonObject TailleExport(JsonNode d) => new JsonObject { ["octets"] = AExporter(d).Select(x => LireJson(FicheDe(S(x["id"])))).Sum(x => AEnvoyer(new DirectoryInfo(S(x["IrDir"])), x).Sum(f => f.Length)) };
        string SurLeBureau(string nom)
        {
            var b = _test != null ? _test : Environment.GetFolderPath(Environment.SpecialFolder.DesktopDirectory); if (string.IsNullOrEmpty(b) || !Directory.Exists(b)) b = Environment.GetFolderPath(Environment.SpecialFolder.UserProfile);
            nom = Regex.Replace(nom, "[\\\\/:*?\"<>|\\x00-\\x1f]+", " ").Trim(' ', '.'); if (nom.Length > 80) nom = nom.Substring(0, 80).Trim(); if (nom == "") nom = "Rallye";
            for (int i = 1; ; i++) { var f = Path.Combine(b, nom + (i > 1 ? $" ({i})" : "") + ".zip"); if (!File.Exists(f)) return f; }
        }
        void MontrerFichier(string f) { if (W) using (Process.Start(new ProcessStartInfo(Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "explorer.exe"), $"/select,\"{f}\"") { UseShellExecute = false })) { } }
        static string Gros(long o) => o > 1e9 ? (o / 1e9).ToString("0.0", CultureInfo.InvariantCulture).Replace('.', ',') + " Go" : Math.Max(1, (long)Math.Round(o / 1e6)) + " Mo";
        void ExporterZip(JsonNode d)
        {
            bool pret = S(d["genre"]) == "pret"; string cle, nom; List<JsonObject> l = null; List<string> garde = null;
            if (d["ids"] is JsonArray)
            {
                l = AExporter(d); cle = S(l[0]["projet"]); garde = l.Select(x => S(x["ss"])).ToList(); var toutes = Installees().Where(x => S(x["projet"]) == cle).ToList();
                nom = l.Count == 1 ? S(l[0]["nom"]) : S(l[0]["rallye"]); if (string.IsNullOrWhiteSpace(nom)) nom = cle;
                if (!pret && l.Count == toutes.Count && l.Count > 1) garde = null;   // tout le rallye : celles pas encore installées aussi
            }
            else { cle = S(d["projet"]); nom = cle; if (pret || !CleSure.IsMatch(cle ?? "") || !File.Exists(Path.Combine(Projets(), cle, cle + ".acrmg"))) throw new Refus("Ce rallye n'est plus dans le générateur."); }
            Tache(pret ? "Export : la spéciale prête à rouler…" : "Export du tracé…", () =>
            {
                var f = SurLeBureau(nom + (pret ? " - prêt à rouler" : " - tracé")); var t = f + ".part"; File.Delete(t);
                try
                {
                    if (pret) Emballer(cle, l, t);
                    else { var z = F("export.zip"); try { Exporter(cle, z); if (garde != null) Alleger(z, cle, DossiersDe(cle).Except(garde).ToHashSet()); File.Copy(z, t, true); } finally { File.Delete(z); } }
                    File.Move(t, f);
                }
                finally { File.Delete(t); }
                _avis = $"C'est prêt, sur votre bureau : {Path.GetFileName(f)} ({Gros(new FileInfo(f).Length)})."; MontrerFichier(f);
            });
        }
        void Emballer(string cle, List<JsonObject> l, string f)
        {
            var projet = new DirectoryInfo(Path.Combine(Projets(), cle)); if (!File.Exists(Path.Combine(projet.FullName, cle + ".acrmg"))) throw new Refus("Le rallye de cette spéciale n'est plus sur ce PC.");
            using var a = ZipFile.Open(f, ZipArchiveMode.Create); var fiches = new JsonArray();
            void Mettre(string de, string nom) => a.CreateEntryFromFile(de, nom, CompressionLevel.Optimal);
            void Ecrit(string nom, string texte) { using var s = new StreamWriter(a.CreateEntry(nom, CompressionLevel.Fastest).Open(), new UTF8Encoding(false)); s.Write(texte); }
            foreach (var x in projet.EnumerateFiles().Where(x => !Lien_(x) && Garde(x) && !x.Name.StartsWith(".") && x.Name != Fiche && !Regex.IsMatch(x.Name, @"\.(kml|kmz|gpx|geojson)$", RegexOptions.IgnoreCase))) Mettre(x.FullName, $"{cle}/{x.Name}");
            foreach (var s in l)
            {
                string id = S(s["id"]), ss = S(s["ss"]); _etape = $"Export : {S(s["nom"])}…";
                var spec = (JsonObject)LireJson(FicheDe(id)); var ird = new DirectoryInfo(S(spec["IrDir"])); string ir = ird.Name, chez = $"{cle}/{ss}/stage_ir/{ir}"; if (!File.Exists(Path.Combine(ird.FullName, "stage.json"))) throw new Refus($"« {S(s["nom"])} » n'est plus fabriquée sur ce PC : réinstallez-la depuis le générateur.");
                MettreTrace(a, projet, cle, ss);
                foreach (var x in AEnvoyer(ird, spec)) Mettre(x.FullName, $"{chez}/{Path.GetRelativePath(ird.FullName, x.FullName).Replace('\\', '/')}");
                // la fiche nomme des images par leur chemin sur ce PC : elles partent avec la spéciale
                int n = 0; var fiche = (JsonObject)spec.DeepClone(); fiche.Remove("IrDir"); if (fiche["Location"] is JsonObject lo && S(lo["PlateName"]) is string vrai) { lo["Name"] = vrai; lo.Remove("PlateName"); }   // « (dev) » ne vaut que sur ce PC
                void Images(JsonObject o)
                {
                    foreach (var (k, v) in o.ToList())
                        if (v is JsonObject so) Images(so);
                        else if (S(v) is string c && Path.IsPathFullyQualified(c) && !c.StartsWith("/Game/"))
                        {
                            if (!File.Exists(c) || !Regex.IsMatch(c, @"\.(png|jpe?g)$", RegexOptions.IgnoreCase)) { o.Remove(k); continue; }
                            var r = Path.GetRelativePath(ird.FullName, c).Replace('\\', '/');
                            if (r.StartsWith("..") || Path.IsPathRooted(r)) { r = $"launcher/{++n}{Path.GetExtension(c).ToLowerInvariant()}"; Mettre(c, $"{chez}/{r}"); }
                            o[k] = "{ir}/" + r;
                        }
                }
                Images(fiche); if (fiche["Location"]?["Plate"] is JsonObject pl && pl["Png"] == null) ((JsonObject)fiche["Location"]).Remove("Plate");
                var credits = new[] { Path.Combine(Path.GetDirectoryName(FicheDe(id)) == Specs() ? Dist() : Path.Combine(RangeesS(), id), $"{Prefixe}_s_{id}_P.CREDITS.md"), Path.Combine(ird.FullName, "CREDITS.md") }.FirstOrDefault(File.Exists);
                fiches.Add(new JsonObject { ["dossier"] = ss, ["ir"] = ir, ["nom"] = S(s["nom"]), ["spec"] = fiche, ["credits"] = credits == null ? "" : File.ReadAllText(credits) });
            }
            Ecrit($"{cle}/{Fiche}", new JsonObject { ["genre"] = FicheGenre, ["version"] = 1, ["credit"] = "Made with ACR Map Generator, https://github.com/icq4ever/ACRMapGenerator", ["outils"] = OutilsIci()?.ToString(), ["speciales"] = fiches }.ToJsonString());
            Ecrit($"{cle}/LISEZ-MOI.txt", $"{string.Join(", ", l.Select(x => S(x["nom"])))}\r\n\r\nPour rouler : dans ACR Simple Launcher (https://github.com/{Depot}), onglet « Spéciales et mods »,\r\ndéposez ce zip sans le décompresser. Jeu hors ligne uniquement.\r\n\r\nMade with ACR Map Generator, https://github.com/icq4ever/ACRMapGenerator\r\nLes crédits des données sont dans le fichier CREDITS.md de chaque spéciale : gardez-le si vous la partagez.\r\n");
        }
        /// Un zip de rallye : ce qu'il contient, avant d'y toucher
        (string Cle, JsonObject Fiche, List<string> Dossiers) LireRallye(ZipArchive a)
        {
            var noms = a.Entries.Select(e => e.FullName.Replace('\\', '/')).Where(n => !n.EndsWith("/")).ToList(); var cle = noms[0].Split('/')[0];
            if (noms.Any(n => !NomSur(n) || n.Split('/')[0] != cle) || !CleSure.IsMatch(cle) || !noms.Contains($"{cle}/{cle}.acrmg")) throw new Refus("Ce zip n'est pas un rallye exporté par le launcher ou le générateur.");
            if (noms.Any(n => Interdites.Contains(Path.GetExtension(n)))) throw new Refus("Zip refusé : il contient un programme.");
            var e = a.GetEntry($"{cle}/{Fiche}"); JsonObject fiche = null;
            if (e != null)
            {
                if (e.Length > 5000000) throw new Refus("Zip refusé : sa fiche est illisible."); try { using var r = new StreamReader(e.Open(), Encoding.UTF8); fiche = JsonNode.Parse(r.ReadToEnd()) as JsonObject; } catch (JsonException) { }
                if (fiche == null || S(fiche["genre"]) != FicheGenre || !(fiche["speciales"] is JsonArray)) throw new Refus("Zip refusé : sa fiche est illisible."); if (Nb(fiche["version"], 0) > 1 || V(S(fiche["outils"])) > V(OutilsVersion) && !(OutilsIci() is System.Version ici && ici >= V(S(fiche["outils"])))) throw new Refus("Ce zip vient d'une version plus récente du launcher : mettez le vôtre à jour.");
            }
            return (cle, fiche, noms.Select(n => n.Split('/')).Where(p => p.Length > 2 && !p[1].StartsWith("_")).Select(p => p[1]).Distinct().ToList());
        }
        // ---------- préparer ce PC, une seule fois ----------
        // Le mod d'une spéciale se refait avec le jeu de chacun. Il faut pour cela les outils d'ACR Map Generator (l'installeur officiel les
        // apporte), la description du jeu et quelques fichiers qu'ils en extraient. Le générateur, lui, n'est jamais ouvert.
        class APreparer : Refus { public APreparer(string m) : base(m) { } }
        const string OutilsVersion = "0.15.1", OutilsSomme = "bae956d301142437c9388c97c44c329b37cfda683ee5fc33c4fcb81745011fad"; static readonly string OutilsNom = $"ACRMapGenerator-{OutilsVersion}-windows-x64-setup.exe";
        /// La version des outils de ce PC ; null quand ils ne la disent pas
        System.Version OutilsIci()
        {
            var a = Appli(); if (a == null) return null; var d = Directory.GetDirectories(Path.Combine(a, "_internal"), "acr_map_generator-*.dist-info").Select(x => Regex.Match(Path.GetFileName(x), @"^acr_map_generator-(\d+\.\d+\.\d+)")).FirstOrDefault(m => m.Success);
            return d == null ? null : V(d.Groups[1].Value);
        }
        bool OutilsVieux() { var v = OutilsIci(); return v != null && v < V(OutilsVersion); }
        /// Le mode simple de notre éditeur est posé sur ces outils : les remplacer d'ici l'effacerait, il se met à jour lui-même
        void OutilsAMoi()
        {
            if (OutilsVieux() && File.Exists(Path.Combine(Appli(), "_internal", "acr_map_generator", "gui", "web", "rapide.js"))) throw new Refus($"Il faut d'abord mettre à jour l'éditeur : ouvrez ACR Simple Special Generator, cliquez sur « Mettre à jour », puis recommencez. Il installera ACR Map Generator {OutilsVersion}.");
        }
        void MettreOutils() => PoserOutils(Path.Combine(Appli(), "_internal", "prebuilt"), Path.Combine(Travail(), "bin"));
        int _tenu; FileStream _verrouInstall;
        /// Une seule installation à la fois sur ce PC : le même verrou qu'ACR Map Generator et ACRMG Hub
        T Seul<T>(Func<T> faire)
        {
            if (_tenu++ == 0)
                try
                {
                    var f = Path.Combine(Travail(), "acr", "install", "running.lock"); Directory.CreateDirectory(Path.GetDirectoryName(f)); _verrouInstall = new FileStream(f, FileMode.OpenOrCreate, FileAccess.ReadWrite, FileShare.ReadWrite);
                    if (OperatingSystem.IsWindows()) _verrouInstall.Lock(0, 1);
                }
                catch (IOException) { _tenu = 0; _verrouInstall?.Dispose(); _verrouInstall = null; throw new Refus("ACR Map Generator ou ACRMG Hub installe une spéciale : attendez qu'il ait fini, puis recommencez."); }
            try { return faire(); } finally { if (--_tenu == 0) { _verrouInstall?.Dispose(); _verrouInstall = null; } }
        }
        static string Extrait(string w) => Path.Combine(w, "acr", "legacy-vanilla", "acr", "Content", "Environments", "WalesS4HafrenSouth", "DataAssets", "DA_WalesS4HafrenSouthBakedData.uasset");
        /// Vite fait : les fichiers sont-ils là ? Qu'ils aillent avec la version du jeu se vérifie au moment de s'en servir
        bool PcPret() { var w = Travail(); return Appli() != null && w != null && File.Exists(Path.Combine(w, "bin", "bin", "retoc.exe")) && File.Exists(Extrait(w)); }
        void PretAFabriquer()
        {
            PasLance(); GenerateurFerme(); var jeu = Jeu() ?? throw new Refus("Assetto Corsa Rally est introuvable : indiquez son dossier dans les Réglages.");
            OutilsAMoi(); if (OutilsVieux()) throw new APreparer($"Les outils d'ACR Map Generator de ce PC ({OutilsIci()}) sont trop anciens pour cette spéciale : il faut la {OutilsVersion}."); if (!PcPret()) throw new APreparer("Ce PC doit d'abord être préparé, une seule fois."); var (f, outil) = Description(jeu, Travail(), Appli()); if (f == null && outil) throw new APreparer("Le jeu a changé depuis la dernière fois : ce PC doit être préparé à nouveau.");
        }
        void Preparer(JsonNode d)
        {
            PasLance(); GenerateurFerme(); string jeu = Jeu() ?? throw new Refus("Assetto Corsa Rally est introuvable : indiquez son dossier dans les Réglages."); OutilsAMoi(); if ((Appli() == null || OutilsVieux()) && d["accord"]?.GetValue<bool>() != true) throw new Refus("Acceptez d'abord les conditions d'ACR Map Generator.");
            var disque = Path.GetPathRoot(Path.GetFullPath(jeu)); var w = Travail(); var suite = d["suite"] as JsonObject; suite = suite?.DeepClone() as JsonObject;
            try { if (w == null && new DriveInfo(disque).AvailableFreeSpace < 10L << 30) throw new Refus($"Il faut au moins 10 Go libres sur le disque du jeu ({disque})."); } catch (Exception e) when (e is ArgumentException || e is IOException) { }
            Tache("Préparation de ce PC…", () =>
            {
                if (Appli() == null || OutilsVieux()) InstallerOutils(); var appli = OutilsVieux() ? null : Appli(); if (appli == null) throw new Refus("Les outils d'ACR Map Generator ne se sont pas installés. Le journal, dans Réglages, en donne la raison."); var b = Path.Combine(appli, "_internal", "builder");
                if (w == null)
                {
                    w = Path.Combine(_test != null ? Path.GetDirectoryName(Path.GetFullPath(jeu)) : disque, "ACRMG-builder"); try { Directory.CreateDirectory(w); } catch (UnauthorizedAccessException) { throw new Refus($"Windows ne laisse pas créer {w} : créez ce dossier vous-même, puis recommencez."); }
                    var r = ReglagesAppli(); r["builder_work"] = w; if (S(r["acr_dir"]) == null) r["acr_dir"] = jeu; Directory.CreateDirectory(Path.GetDirectoryName(CheminReglagesAppli())); Ecrire(CheminReglagesAppli(), r);
                }
                _etape = "Préparation : les outils…"; PoserOutils(Path.Combine(appli, "_internal", "prebuilt"), Path.Combine(w, "bin"));
                var (carte, outil) = Description(jeu, w, appli);
                if (carte == null)
                {
                    if (!outil) throw new Refus("Il manque un outil d'ACR Map Generator : réinstallez-le, puis recommencez."); PasLance();
                    _etape = "Préparation : lecture du jeu. Il va s'ouvrir puis se fermer tout seul, n'y touchez pas…"; var m = Path.Combine(appli, "_internal", "prebuilt", "bin", "acr-mappings.exe"); if (!File.Exists(m)) m = Path.Combine(w, "bin", "bin", "acr-mappings.exe"); var ou = new[] { "--game", jeu, "--cache-dir", Path.Combine(w, "mappings") };
                    if (Lancer(m, new[] { "dump" }.Concat(ou).Concat(new[] { "--allow-build-mismatch", "--force" }), Milieu(jeu, w, appli), b, new StringBuilder()) != 0) throw new Refus("La lecture du jeu n'a pas marché. Vérifiez que Steam est ouvert et que le jeu démarre, puis recommencez. Le journal, dans Réglages, en dit plus.");
                    Attendre(() => Pids().Count == 0, 90, "Le jeu est resté ouvert : fermez-le, puis recommencez."); _etape = "Préparation : vérification…"; if (Lancer(m, new[] { "validate" }.Concat(ou).Concat(new[] { "--tool", Path.Combine(w, "bin", "acr-additive", "acr-additive.exe") }), Milieu(jeu, w, appli), b, new StringBuilder()) != 0 || Description(jeu, w, appli).Fichier == null) throw new Refus("La lecture du jeu n'est pas utilisable : ACR Map Generator ne connaît peut-être pas encore cette version du jeu. Le journal, dans Réglages, en dit plus.");
                }
                if (!File.Exists(Extrait(w))) { _etape = "Préparation : extraction de quelques fichiers du jeu. Plusieurs minutes…"; if (Commande(new[] { "-File", Path.Combine(b, "mods", "stage", "build.ps1"), "-ExtractOnly" }, Milieu(jeu, w, appli), b, new StringBuilder()) != 0 || !File.Exists(Extrait(w))) throw new Refus("L'extraction n'a pas marché. Le journal, dans Réglages, en donne la raison."); }
                _avis = "Ce PC est prêt."; if (suite == null) return;
                if (S(suite["fichier"]) != null) { var (f, cle, fiche) = Verifier(suite); try { _avis = InstallerRallye(f, cle, fiche); } finally { File.Delete(f); } }
                else if (suite["id"] != null) { var r = Voulu((int)Nb(suite["id"], 0)); _avis = Prendre_(r, Situation(r)); }
            });
        }
        static void PoserOutils(string de, string vers)
        {
            if (!Directory.Exists(de)) return;
            foreach (var t in new[] { "acr-ref", "acr-additive", "acr-play", "bin", "dotnet" }.Select(x => new DirectoryInfo(Path.Combine(de, x))).Where(x => x.Exists))
                foreach (var f in SousFichiers(t))
                {
                    var c = new FileInfo(Path.Combine(vers, Path.GetRelativePath(de, f.FullName))); if (c.Exists && c.Length == f.Length && (t.Name == "dotnet" || File.ReadAllBytes(c.FullName).AsSpan().SequenceEqual(File.ReadAllBytes(f.FullName)))) continue;
                    c.Directory.Create(); File.Copy(f.FullName, c.FullName + ".new", true); File.SetLastWriteTimeUtc(c.FullName + ".new", new DateTime(2000, 1, 1, 0, 0, 0, DateTimeKind.Utc)); File.Move(c.FullName + ".new", c.FullName, true);   // vieille date : comme le fait l'appli
                }
        }
        static readonly HttpClient Gros_ = new HttpClient { Timeout = Timeout.InfiniteTimeSpan };
        void InstallerOutils()
        {
            _etape = "Préparation : téléchargement des outils d'ACR Map Generator…"; string somme = _test != null ? null : "sha256:" + OutilsSomme, adresse = _test != null ? "http://127.0.0.1:8095/outils.exe" : $"https://github.com/icq4ever/ACRMapGenerator/releases/download/v{OutilsVersion}/{OutilsNom}"; var f = F("outils-setup.exe"); File.Delete(f);
            try
            {
                using (var r = Gros_.Send(new HttpRequestMessage(HttpMethod.Get, adresse), HttpCompletionOption.ResponseHeadersRead))
                {
                    if (!r.IsSuccessStatusCode) throw new Refus($"GitHub ne donne pas les outils (réponse {(int)r.StatusCode}) : réessayez plus tard."); long total = r.Content.Headers.ContentLength ?? 0, t = 0; using var s = r.Content.ReadAsStream(); using var o = File.Create(f); var b = new byte[1 << 17]; int k, avant = -1;
                    while ((k = s.Read(b, 0, b.Length)) > 0) { o.Write(b, 0, k); t += k; if (t > 4L << 30) throw new Refus("Ce fichier est anormalement gros : refusé."); int p = total > 0 ? (int)(100 * t / total) : 0; if (p != avant) { avant = p; _etape = $"Préparation : téléchargement des outils d'ACR Map Generator, {p} % de {Gros(total)}…"; } }
                    if (total > 0 && t != total) throw new Refus("La connexion a été coupée : recommencez.");
                }
                if (somme != null && somme.StartsWith("sha256:")) { using var s = File.OpenRead(f); using var h = SHA256.Create(); if (!somme.Substring(7).Equals(Convert.ToHexString(h.ComputeHash(s)), StringComparison.OrdinalIgnoreCase)) throw new Refus("Le fichier reçu n'est pas celui d'ACR Map Generator : refusé."); }
                _etape = "Préparation : installation des outils…"; if (_test != null) File.SetUnixFileMode(f, UnixFileMode.UserRead | UnixFileMode.UserWrite | UnixFileMode.UserExecute); if (Lancer(f, new[] { "/S" }, new Dictionary<string, string>(), _donnees, new StringBuilder()) != 0) throw new Refus("Les outils ne se sont pas installés. Votre antivirus les a peut-être bloqués.");
            }
            catch (Exception e) when (e is HttpRequestException || e is IOException) { Note(e.Message); throw new Refus("La connexion a été coupée : recommencez."); }
            finally { try { File.Delete(f); } catch (IOException) { } }
        }
        /// La fiche reçue, refaite pour ce PC. Elle vient de quelqu'un d'autre et nourrit des scripts : rien d'inattendu n'y passe
        static JsonObject FichePourIci(JsonObject recue, string ird, Func<string, bool> la)
        {
            var non = new Refus("Zip refusé : la fiche d'une spéciale est anormale."); var o = (JsonObject)recue.DeepClone(); var id = S(o["Id"]) ?? "";
            if (!Regex.IsMatch(id, @"^AcrMg[A-Za-z0-9]{1,70}\z") || S(o["Level"]) != $"/Game/AcrMg/Stages/{id}/{id}" || !(o["Location"] is JsonObject loc) || !Regex.IsMatch(S(loc["Row"]) ?? "", @"^[A-Za-z][A-Za-z0-9]{0,80}\z")) throw non;
            foreach (var k in new[] { "Stage", "IrDir", "SkySection" }) o.Remove(k); loc.Remove("TileArt"); (o["Menu"] as JsonObject)?.Remove("Art");
            JsonNode Voir(string cle, JsonNode n)
            {
                if (n is JsonObject x) { var r = new JsonObject(); foreach (var (k, v) in x) { if (!Regex.IsMatch(k, @"^/?[A-Za-z][A-Za-z0-9_/]{0,200}\z")) throw non; r[k] = Voir(k, v); } return r; }
                if (n is JsonArray y) return new JsonArray(y.Select(v => Voir(cle, v)).ToArray());
                if (!(n is JsonValue j) || !j.TryGetValue<string>(out var s)) return n?.DeepClone();
                if (cle == "Name" || cle == "PlateName" || cle == "Description" || cle == "StageName") { s = Regex.Replace(s, @"[\x00-\x09\x0b-\x1f]", " ").TrimStart('-', ' '); return s.Length > 5000 ? s.Substring(0, 5000) : s; }
                if (s.StartsWith("{ir}/"))
                {
                    var r = s.Substring(5); var f = Path.Combine(ird, r.Replace('/', Path.DirectorySeparatorChar)); if (!NomSur(r) || !Regex.IsMatch(r, @"\.(png|jpe?g)\z", RegexOptions.IgnoreCase) || !la(r)) throw non; return f;
                }
                if (s.Length > 300 || !Regex.IsMatch(s, @"^(/Game/)?[A-Za-z0-9#+_.][A-Za-z0-9#+_.,;= /-]*\z|^\z") || s.Contains("..")) throw non;
                return s;
            }
            o = (JsonObject)Voir("", o); o["IrDir"] = ird; return o;
        }
        string Recu(JsonNode d) { var n = S(d["fichier"]) ?? ""; var f = Path.Combine(F("reception"), n); if (n == "" || n != Path.GetFileName(n) || !n.EndsWith(".zip", StringComparison.OrdinalIgnoreCase) || !File.Exists(f)) throw new Refus("Le zip n'est plus là : déposez-le à nouveau."); return f; }
        /// Un rallye reçu, entièrement vérifié avant de toucher à quoi que ce soit
        (string F, string Cle, JsonObject Fiche) Verifier(JsonNode d) => Verifier(Recu(d));
        (string F, string Cle, JsonObject Fiche) Verifier(string f)
        {
            string cle; JsonObject fiche; List<string> dossiers; long octets; HashSet<string> noms; using (var a = ZipFile.OpenRead(f)) { (cle, fiche, dossiers) = LireRallye(a); octets = a.Entries.Sum(e => e.Length); noms = a.Entries.Select(e => e.FullName.Replace('\\', '/')).ToHashSet(); }
            GenerateurFerme(); var fiches = LesFiches(fiche); if (fiche != null && fiches.Count == 0) throw new Refus("Ce zip ne contient aucune spéciale.");
            foreach (var x in fiches)
            {
                if (!dossiers.Contains(S(x["dossier"]) ?? "") || !NomSur(S(x["ir"]) ?? "") || S(x["ir"]).Contains('/') || !(x["spec"] is JsonObject)) throw new Refus("Zip refusé : sa fiche ne correspond pas à son contenu.");
                var chez = $"{cle}/{S(x["dossier"])}/stage_ir/{S(x["ir"])}/"; if (!noms.Contains(chez + "stage.json")) throw new Refus($"Il manque des fichiers de « {S(x["nom"])} » dans ce zip."); var id = S(FichePourIci((JsonObject)x["spec"], "/", r => noms.Contains(chez + r))["Id"]).ToLowerInvariant();
                var deja = Travail() == null ? null : FicheDe(id); var ailleurs = deja == null ? null : Projet(S(LireJson(deja)?["IrDir"]));
                if (ailleurs != null && Directory.Exists(ailleurs) && !string.Equals(Path.GetFullPath(ailleurs), Path.GetFullPath(Path.Combine(Projets(), cle)), StringComparison.OrdinalIgnoreCase)) throw new Refus($"« {S(x["nom"])} » porte le même nom qu'une spéciale d'un autre de vos rallyes ({Path.GetFileName(ailleurs)}) : supprimez-la d'abord.");
            }
            try { var libre = new DriveInfo(Path.GetPathRoot(Path.GetFullPath(Projets()))).AvailableFreeSpace; if (octets * 1.05 > libre) throw new Refus($"Pas assez de place sur le disque : il faut {Gros(octets)}."); } catch (Exception e) when (e is ArgumentException || e is IOException) { }
            return (f, cle, fiche);
        }
        static List<JsonObject> LesFiches(JsonObject fiche) => fiche == null ? new List<JsonObject>() : ((JsonArray)fiche["speciales"]).OfType<JsonObject>().ToList();
        void ImporterRallye(JsonNode d)
        {
            var (f, cle, fiche) = Verifier(d); if (fiche != null) PretAFabriquer(); else PasLance();
            Tache("Import : rangement du rallye…", () => { try { _avis = InstallerRallye(f, cle, fiche); } finally { File.Delete(f); } });
        }
        /// Le rallye avec ceux du PC, puis chaque spéciale dans le jeu. Rend ce qu'il faut en dire
        string InstallerRallye(string f, string cle, JsonObject fiche) => fiche == null ? InstallerRallye_(f, cle, fiche) : Seul(() => InstallerRallye_(f, cle, fiche));
        string InstallerRallye_(string f, string cle, JsonObject fiche)
        {
            var fiches = LesFiches(fiche); _etape = "Import : rangement du rallye…"; RangerRallye(f, cle);
            if (fiche == null) return "Il n'y a que le tracé dans ce rallye : il est rangé avec les vôtres. Pour rouler dessus, ouvrez-le dans le générateur et cliquez sur « Installer dans le jeu ».";
            string b = Path.Combine(Appli(), "_internal", "builder"), attente = Path.Combine(Travail(), "acr", "install", "pending"); foreach (var x in new[] { attente, Specs(), Dist(), Contenus() }) Directory.CreateDirectory(x); int n = 0; MettreOutils();
            foreach (var x in fiches)
            {
                _etape = $"Import : préparation de « {S(x["nom"])} »{(fiches.Count > 1 ? $" ({n + 1} sur {fiches.Count})" : "")}. Quelques minutes…";
                var ird = Path.Combine(Projets(), cle, S(x["dossier"]), "stage_ir", S(x["ir"])); var spec = FichePourIci((JsonObject)x["spec"], ird, r => File.Exists(Path.Combine(ird, r.Replace('/', Path.DirectorySeparatorChar)))); var id = S(spec["Id"]).ToLowerInvariant(); var s = Path.Combine(attente, id + ".json"); Ecrire(s, spec);
                var args = new List<string> { "-File", Path.Combine(b, "mods", "additive", "build.ps1"), "-Stages", s, "-Prefix", Prefixe, "-SkipRegistry" }; if (n++ > 0) args.Add("-SkipToolBuild");
                if (Commande(args.ToArray(), Milieu(Jeu(), Travail(), Appli()), b, new StringBuilder()) != 0 || !File.Exists(Conteneur(Dist(), id))) throw new Refus($"« {S(x["nom"])} » n'a pas pu être préparée. Le journal, dans Réglages, en donne la raison.");
                File.Move(s, Path.Combine(Specs(), id + ".json"), true); File.Delete(Path.Combine(Contenus(), id + ".json"));   // sans relevé, le générateur compare les dates
                if (!string.IsNullOrWhiteSpace(S(x["credits"]))) File.WriteAllText(Path.Combine(Dist(), $"{Prefixe}_s_{id}_P.CREDITS.md"), S(x["credits"]));
                var range = Path.Combine(RangeesS(), id); if (Directory.Exists(range)) Directory.Delete(range, true);
            }
            _etape = "Import : ajout au menu du jeu…"; PoserDansLeJeu(Installables());
            return fiches.Count == 1 ? $"« {S(fiches[0]["nom"])} » est prête : choisissez-la dans « Rouler »." : $"{fiches.Count} spéciales sont prêtes : choisissez-les dans « Rouler ».";
        }
        JsonNode Voulu(int id) { var r = EnLigne(x => Nb(x["id"], 0) == id); if (r == null) { Actualiser(); r = EnLigne(x => Nb(x["id"], 0) == id); } if (r == null || !Regex.IsMatch(S(r["cle"]) ?? "", "^[a-z0-9][a-z0-9_]{0,79}$")) throw new Refus("Ce rallye n'est plus en ligne."); return r; }
        void Telecharger(int id, bool remplacer)
        {
            GenerateurFerme(); var r = Voulu(id); var avant = Situation(r); if (avant != "absent" && !remplacer) throw new Refus("Vous avez déjà ce rallye.");
            if (r["pret"]?.GetValue<bool>() == true) PretAFabriquer(); else PasLance();
            Tache(avant == "absent" ? "Téléchargement du rallye…" : "Mise à jour du rallye…", () => _avis = Prendre_(r, avant));
        }
        string Prendre_(JsonNode r, string avant)
        {
            int id = (int)Nb(r["id"], 0); string cle = S(r["cle"]), f = F("reception.zip");
            try
            {
                int v = Recevoir(id, cle, f); var (_, chez, fiche) = Verifier(f); if (chez != cle) throw new Refus("Ce zip n'est pas le rallye attendu."); if (fiche != null && (!PcPret() || OutilsVieux())) throw new Refus("Ce PC doit d'abord être préparé : recommencez.");
                if (fiche == null)
                {
                    // un tracé seul : le jeu garde l'ancienne route tant que le générateur ne l'a pas réinstallée. Retenir ce qu'on en sait
                    var l = LireJson(F("souvenirs.json")) as JsonObject ?? new JsonObject();
                    foreach (var s in Speciales().Where(x => S(x["projet"]) == cle))
                    {
                        var ir = Ir(S(s["ir"])); if (ir != null) l[S(s["id"])] = ir.DeepClone();
                        foreach (var va in s["variantes"].AsArray()) try { RouteEnLigne(s, va); } catch (Exception e) when (e is Refus || e is Coupe) { }
                    }
                    Ecrire(F("souvenirs.json"), l);
                }
                List<string> dedans; using (var a = ZipFile.OpenRead(f)) dedans = LireRallye(a).Dossiers;
                var dit = InstallerRallye(f, cle, fiche); JsonArray partie = r["moi"]?.GetValue<bool>() == true && DossiersDe(cle).Except(dedans).Any() ? new JsonArray(dedans.Select(x => (JsonNode)x).ToArray()) : null;
                Retenir(cle, new JsonObject { ["id"] = id, ["version"] = v, ["auteur"] = S(r["pseudo"]), ["depuis"] = fiche == null ? DateTime.UtcNow.Ticks : 0, ["speciales"] = partie }); return (avant == "absent" ? "" : "Rallye mis à jour. ") + dit;
            }
            finally { File.Delete(f); }
        }
        void PartagerEnLigne(string id, string quoi, JsonArray choix)
        {
            var sp = Speciales().FirstOrDefault(s => S(s["id"]) == id) ?? throw new Refus("Cette spéciale n'est plus dans le jeu."); if (Jeton() == null) throw new Refus("Connectez-vous d'abord au site.");
            var cle = S(sp["projet"]); if (cle == null || !Directory.Exists(Projet(S(sp["ir"])))) throw new Refus("Le rallye de cette spéciale n'est plus sur ce PC.");
            var site = Lire(Appeler("bonjour", null, null)); if (site["morceaux"]?.GetValue<bool>() != true) throw new Refus("Ce site est d'une version trop ancienne pour recevoir des spéciales prêtes à rouler : son administrateur doit remplacer ses fichiers (LISEZ-MOI du site, « Mise à jour »).");
            Actualiser(); var la = EnLigne(x => S(x["cle"]) == cle); if (la != null && la["moi"]?.GetValue<bool>() != true) throw new Refus($"Ce rallye est de {S(la["pseudo"])} : seul son auteur peut le modifier. Pour le changer, faites-en votre version.");
            var toutes = DossiersDe(cle); var dansLeJeu = Installees().Where(x => S(x["projet"]) == cle && x["actif"].GetValue<bool>() && !x["perdue"].GetValue<bool>()).ToList();
            if (choix != null && !choix.Any(c => toutes.Contains(S(c)))) throw new Refus("Cochez au moins une spéciale.");
            var l = dansLeJeu.Where(x => choix == null || choix.Any(c => S(c) == S(x["ss"]))).ToList(); if (l.Count == 0) throw new Refus("Installez d'abord dans le jeu au moins une des spéciales cochées."); var garde = l.Select(x => S(x["ss"])).ToList(); bool partie = garde.Count < toutes.Count;
            var siennes = Speciales().Where(x => S(x["projet"]) == cle && garde.Contains(DossierDe(x))).ToList();
            Tache("Partage : préparation du zip…", () =>
            {
                var f = F("envoi.zip"); File.Delete(f);
                try
                {
                    Emballer(cle, l, f); long octets = new FileInfo(f).Length; if (octets > Nb(site["taille"], 0)) throw new Refus($"Ce rallye pèse {Gros(octets)}, le site en accepte {Gros((long)Nb(site["taille"], 0))} : cochez moins de spéciales, ou demandez à son administrateur d'augmenter « taille_max ».");
                    var routes = new JsonArray(); foreach (var s in siennes) foreach (var v in s["variantes"].AsArray()) routes.Add(RouteEnLigne(s, v));
                    var (envoi, somme) = EnvoyerMorceaux(f, octets); _etape = "Partage : vérification par le site…";
                    var su = Suivi(cle); var meta = Convert.ToBase64String(Encoding.UTF8.GetBytes(new JsonObject { ["nom"] = S(sp["rallye"]), ["routes"] = routes, ["origine"] = (int)Nb(su?["origine"], 0), ["quoi"] = quoi ?? "", ["envoi"] = envoi, ["octets"] = octets, ["somme"] = somme }.ToJsonString()));
                    var n = Lire(Appeler("rallye", new StringContent("{}"), Jeton(), new Dictionary<string, string> { ["X-Rallye"] = meta }));
                    Retenir(cle, new JsonObject { ["id"] = (int)Nb(n["id"], 0), ["version"] = (int)Nb(n["version"], 1), ["moi"] = true, ["origine"] = su?["origine"]?.DeepClone(), ["depuis"] = su?["depuis"]?.DeepClone(), ["speciales"] = partie ? new JsonArray(garde.Select(x => (JsonNode)x).ToArray()) : null }); _aVoir = true; _aEnvoyer.Set();
                    _avis = n["nouveau"]?.GetValue<bool>() == true ? (!partie ? "Le rallye est en ligne." : garde.Count == 1 ? "La spéciale est en ligne." : $"{garde.Count} spéciales sont en ligne.") : n["change"]?.GetValue<bool>() == true ? $"Version {(int)Nb(n["version"], 1)} en ligne : vos copains verront la mise à jour." : "Rien n'a changé depuis votre dernier envoi. Avez-vous réinstallé la spéciale dans le jeu depuis le générateur ?";
                }
                finally { File.Delete(f); }
            });
        }
        /// Un gros zip, par morceaux de 1 Mo : une coupure ne fait pas tout recommencer
        (string Envoi, string Somme) EnvoyerMorceaux(string f, long octets)
        {
            var envoi = Convert.ToHexString(RandomNumberGenerator.GetBytes(16)).ToLowerInvariant(); string somme; using (var s = File.OpenRead(f)) using (var h = SHA256.Create()) somme = Convert.ToHexString(h.ComputeHash(s)).ToLowerInvariant();
            using var z = File.OpenRead(f); var b = new byte[1 << 20]; long ou = 0; int rates = 0;
            while (ou < octets)
            {
                _etape = $"Partage : envoi, {100 * ou / octets} % de {Gros(octets)}…"; z.Position = ou; int k = z.Read(b, 0, b.Length); var corps = new ByteArrayContent(b, 0, k); corps.Headers.ContentType = new System.Net.Http.Headers.MediaTypeHeaderValue("application/octet-stream");
                try { long la = (long)Nb(Lire(Appeler("morceau", corps, Jeton(), new Dictionary<string, string> { ["X-Envoi"] = envoi, ["X-Debut"] = ou.ToString() }))["recu"], -1); if (la < 0 || la > octets) throw new Refus("Le site a mal reçu le zip : recommencez."); if (la <= ou && ++rates > 6) throw new Refus("Le site ne garde pas ce qu'on lui envoie : est-il plein ?"); if (la > ou) rates = 0; ou = la; }
                catch (Coupe) { if (++rates > 6) throw; Thread.Sleep(_test != null ? 600 : 2000 * rates); }
            }
            return (envoi, somme);
        }
        static string Cle(string nom)
        {
            var t = new string((nom ?? "").Normalize(NormalizationForm.FormD).Where(c => System.Globalization.CharUnicodeInfo.GetUnicodeCategory(c) != System.Globalization.UnicodeCategory.NonSpacingMark).ToArray()).ToLowerInvariant();
            return Regex.Replace(t, "[^a-z0-9]+", "_").Trim('_');
        }
        /// Une copie sous un autre nom : un autre rallye pour le jeu comme pour le site. Le nom de l'auteur d'origine y reste
        static void Copier(string de, string vers, string cle, string neuf, string nom, string auteur)
        {
            using var a = ZipFile.OpenRead(de); File.Delete(vers); using var b = ZipFile.Open(vers, ZipArchiveMode.Create); string ancien = null;
            static string Toml(string s) => s.Replace("\\", "").Replace("\"", "'");
            foreach (var e in a.Entries)
            {
                var n = e.FullName.Replace('\\', '/'); if (n.EndsWith("/") || !n.StartsWith(cle + "/") || n.Contains("/stage_ir/") || n == $"{cle}/{Fiche}" || n == $"{cle}/LISEZ-MOI.txt") continue;   // une autre spéciale pour le jeu : elle se refabrique
                bool chef = n == $"{cle}/{cle}.acrmg"; var c = b.CreateEntry(chef ? $"{neuf}/{neuf}.acrmg" : neuf + n.Substring(cle.Length), CompressionLevel.Optimal); c.LastWriteTime = DateTimeOffset.Now;
                using var i = e.Open(); using var o = c.Open(); var x = Path.GetExtension(n).ToLowerInvariant();
                if (!chef && x != ".toml" && x != ".json") { i.CopyTo(o); continue; }
                string t; using (var l = new StreamReader(i, Encoding.UTF8)) t = l.ReadToEnd();
                t = t.Replace($"\"{cle}_", $"\"{neuf}_").Replace($"\"{cle}.acrmg\"", $"\"{neuf}.acrmg\"");
                if (chef)
                {
                    var m = Regex.Match(t, @"(?m)^\[location\][^\[]*"); if (!m.Success) throw new Refus("Le projet de ce rallye n'est pas lisible.");
                    var bloc = m.Value; ancien = Regex.Match(bloc, "(?m)^name\\s*=\\s*\"((?:[^\"\\\\]|\\\\.)*)\"").Groups[1].Value;
                    bloc = Regex.Replace(bloc, "(?m)^id\\s*=\\s*\"[^\"]*\"", _ => $"id = \"{neuf}\""); bloc = Regex.Replace(bloc, "(?m)^name\\s*=\\s*\"(?:[^\"\\\\]|\\\\.)*\"", _ => $"name = \"{Toml(nom)}\"");
                    if (!bloc.Contains($"id = \"{neuf}\"") || !bloc.Contains($"name = \"{Toml(nom)}\"")) throw new Refus("Le projet de ce rallye n'est pas lisible.");
                    t = t.Substring(0, m.Index) + bloc + t.Substring(m.Index + m.Length);
                    if (!Regex.IsMatch(t, @"(?m)^description\s*=")) { var d = $"description = \"D'après « {Toml(ancien)} »{(auteur == null ? "" : " de " + Toml(auteur))}\""; t = Regex.IsMatch(t, @"(?m)^\[project\]") ? Regex.Replace(t, @"(?m)^\[project\][^\n]*", z => z.Value.TrimEnd('\r') + "\n" + d) : t.TrimEnd() + "\n\n[project]\n" + d + "\n"; }
                }
                o.Write(Encoding.UTF8.GetBytes(t));
            }
            if (ancien == null) throw new Refus("Ce zip n'est pas un rallye du générateur.");
        }
        void MaVersion(int id, string nom)
        {
            GenerateurFerme(); var r = Voulu(id); string cle = S(r["cle"]), neuf = Cle(nom); nom = Regex.Replace(nom ?? "", @"[\x00-\x1f""\\,\s]+", " ").Trim();
            if (neuf.Length < 2 || neuf.Length > 60) throw new Refus("Donnez-lui un nom de 2 à 60 lettres.");
            if (neuf == cle || Directory.Exists(Path.Combine(Projets(), neuf)) || EnLigne(x => S(x["cle"]) == neuf) != null) throw new Refus("Ce nom est déjà pris : choisissez-en un autre.");
            Tache("Création de votre version…", () =>
            {
                string f = F("original.zip"), g = F("copie.zip"); File.Delete(f);
                try
                {
                    // déjà sur ce PC : la copie reprend ce qu'on y a changé
                    if (Directory.Exists(Path.Combine(Projets(), cle))) Exporter(cle, f); else Recevoir(id, cle, f);
                    Copier(f, g, cle, neuf, nom, S(r["pseudo"])); ImporterProjet(neuf, g);
                    Retenir(neuf, new JsonObject { ["id"] = 0, ["version"] = 0, ["moi"] = true, ["origine"] = id });
                    _avis = $"« {nom} » est à vous. Modifiez-la dans le générateur, installez-la dans le jeu, puis partagez-la.";
                }
                finally { File.Delete(f); File.Delete(g); }
            });
        }
        JsonObject Championnats()
        {
            JsonNode n; try { n = Demander("championnats", new JsonObject()); } catch (Refus e) when (e.Message.StartsWith("Demande inconnue")) { throw new Refus("Votre site n'a pas encore les championnats : son administrateur doit remplacer ses fichiers par ceux de la dernière version."); }
            var l = (n["championnats"] as JsonArray ?? new JsonArray()).DeepClone() as JsonArray; var ici = Speciales().SelectMany(s => s["variantes"].AsArray().Select(v => S(v["row"]))).ToHashSet();
            foreach (var c in l) foreach (var m in c["manches"].AsArray()) foreach (var e in m["etapes"].AsArray()) e["ici"] = ici.Contains(S(e["piste"]));
            return new JsonObject { ["championnats"] = l };
        }
        /// « Faire mon essai » : le site le réserve, le jeu s'ouvre, et il est consommé quand la voiture s'élance. Mêmes conditions pour tous
        void FaireEssai(JsonNode d)
        {
            if (_reglages["envoi"]?.GetValue<bool>() == false) throw new Refus("Cochez d'abord « Envoyer mes chronos au site », dans « En ligne » : sans cela, votre essai n'arriverait pas."); PasLance();
            if (Travail() == null || Appli() == null) throw new APreparer("Pour ouvrir le jeu directement sur une spéciale, ce PC doit être préparé, une seule fois.");
            var (sp, va) = Trouver(S(d["piste"])); if (sp == null) throw new Refus("Cette spéciale n'est pas dans votre jeu : téléchargez-la d'abord."); int route = RouteEnLigne(sp, va); if (route != (int)Nb(d["route"], 0)) throw new Refus("Votre version de cette spéciale n'est pas celle du championnat : téléchargez la version en ligne.");
            var n = Demander("essai", new JsonObject { ["etape"] = (int)Nb(d["etape"], 0), ["voiture"] = S(d["voiture"]), ["route"] = route }); if (!Regex.IsMatch(S(n["jeton"]) ?? "", "^[0-9a-f]{64}$")) throw new Refus("Réponse du site illisible.");
            Rouler(new JsonObject { ["row"] = S(va["row"]), ["voiture"] = S(d["voiture"]), ["meteo"] = "clear", ["heure"] = 10, ["humidite"] = 0, ["essai"] = S(n["jeton"]), ["championnat"] = S(n["nom"]) });
        }
        JsonArray Majs()
        {
            var l = new JsonArray(); lock (_verrou) foreach (var r in _liste ?? new JsonArray()) if (Situation(r) == "maj") l.Add(new JsonObject { ["id"] = r["id"].DeepClone(), ["cle"] = S(r["cle"]), ["nom"] = S(r["nom"]), ["pseudo"] = S(r["pseudo"]), ["quoi"] = S(r["quoi"]), ["moi"] = r["moi"]?.DeepClone(), ["version"] = r["version"]?.DeepClone() });
            return l;
        }
        JsonObject EtatEnLigne()
        {
            var c = Compte(); bool relie = Jeton() != null;
            return new JsonObject { ["site"] = Site(), ["nom"] = S(_reglages["siteNom"]), ["relie"] = relie, ["pseudo"] = relie ? S(c["pseudo"]) : null, ["code"] = _code, ["majs"] = relie ? Majs() : new JsonArray(), ["erreur"] = _enligneErreur, ["envoi"] = _reglages["envoi"]?.GetValue<bool>() ?? true, ["attente"] = _chronos.Count(Envoyable) };
        }

        // ---------- la nouvelle version du launcher ----------
        // Elle ne vient que du dépôt public de son auteur, jamais du site du groupe, et seulement quand on clique.
        const string Depot = "CaptainGrosCHEH/ACRSimpleLauncher";
        string _version = "0"; JsonObject _neuve;
        string Source(string de) => _test != null ? "http://127.0.0.1:8095/" + de : de == "nouveautes.json" ? $"https://raw.githubusercontent.com/{Depot}/main/nouveautes.json" : $"https://codeload.github.com/{Depot}/zip/refs/heads/main";
        static System.Version V(string s) => System.Version.TryParse((s ?? "").Trim(), out var v) ? v : new System.Version(0, 0);
        byte[] Prendre(string de, int max)
        {
            using var r = Web.Send(new HttpRequestMessage(HttpMethod.Get, Source(de)), HttpCompletionOption.ResponseHeadersRead);
            if (!r.IsSuccessStatusCode) return null;
            using var s = r.Content.ReadAsStream(); using var m = new MemoryStream(); var b = new byte[65536]; int k; while ((k = s.Read(b, 0, b.Length)) > 0) { m.Write(b, 0, k); if (m.Length > max) throw new Refus("Le fichier reçu est anormalement gros."); }
            return m.ToArray();
        }
        void Bienvenue()
        {
            var echec = Path.Combine(F("maj"), "echec.txt");
            if (File.Exists(echec)) { _erreur = "La mise à jour du launcher a échoué, l'ancienne version est toujours là : " + File.ReadAllText(echec); File.Delete(echec); }
            else if (_reglages["version"] != null && V(S(_reglages["version"])) < V(_version)) _avis = $"Mise à jour faite : vous avez maintenant la version {_version}.";
            if (S(_reglages["version"]) != _version) { _reglages["version"] = _version; Ecrire(F("reglages.json"), _reglages); }
        }
        readonly object _cherche = new object(); long _cherchee = -1000000;
        /// Au démarrage, à chaque ouverture de la fenêtre, toutes les heures, et par le bouton des Réglages. Rend vrai si GitHub a répondu
        bool ChercherVersion(int age)
        {
            lock (_cherche)
            {
                if (Environment.TickCount64 - _cherchee < age) return true;
                try
                {
                    var b = Prendre("nouveautes.json", 100000); if (b == null) return false; var n = JsonNode.Parse(b) as JsonObject;
                    _neuve = n != null && V(S(n["version"])) > V(_version) ? new JsonObject { ["version"] = S(n["version"]), ["quoi"] = S(n["quoi"]) } : null; _cherchee = Environment.TickCount64; return true;
                }
                catch (Exception e) when (e is HttpRequestException || e is OperationCanceledException || e is IOException || e is JsonException || e is Refus) { return false; }
            }
        }
        void Guetter() { while (!_fin) { ChercherVersion(0); for (int i = 0; i < 3600 && !_fin; i++) Thread.Sleep(1000); } }
        static readonly string[] Pieces = { "launcher.ps1", "launcher.cs", "voitures.json", "speciales-jeu.json", "launcher.ico", "version.txt", "installer.ps1", "ACR Simple Launcher.exe", "Desinstaller.exe", "web/index.html", "web/app.js", "web/style.css" };
        void MettreLauncherAJour()
        {
            if (_jeuOuvert) throw new Refus("Fermez d'abord le jeu.");
            Tache("Mise à jour du launcher…", () =>
            {
                var d = F("maj"); if (Directory.Exists(d)) Directory.Delete(d, true); Directory.CreateDirectory(d);
                byte[] z; try { z = Prendre("launcher.zip", 20 * 1024 * 1024); } catch (Exception e) when (e is HttpRequestException || e is OperationCanceledException || e is IOException) { throw new Refus("La connexion a été coupée : recommencez."); }
                if (z == null) throw new Refus("La nouvelle version n'est pas disponible pour l'instant.");
                try
                {
                    using var a = new ZipArchive(new MemoryStream(z)); var chef = a.Entries.Where(e => e.FullName.EndsWith("/launcher.ps1") || e.FullName == "launcher.ps1").OrderBy(e => e.FullName.Length).FirstOrDefault() ?? throw new Refus("Ce zip n'est pas le launcher.");
                    var racine = chef.FullName.Substring(0, chef.FullName.Length - "launcher.ps1".Length); var fond = Path.GetFullPath(d) + Path.DirectorySeparatorChar; long tout = 0;
                    foreach (var e in a.Entries.Where(e => e.FullName.StartsWith(racine) && !e.FullName.EndsWith("/")))
                    {
                        var f = Path.GetFullPath(Path.Combine(d, e.FullName.Substring(racine.Length))); if (!f.StartsWith(fond, StringComparison.Ordinal) || (tout += e.Length) > 60 * 1024 * 1024) throw new Refus("Ce zip n'est pas le launcher.");
                        Directory.CreateDirectory(Path.GetDirectoryName(f)); e.ExtractToFile(f);
                    }
                }
                catch (InvalidDataException) { throw new Refus("Le téléchargement est incomplet : recommencez."); }
                foreach (var p in Pieces) if (!File.Exists(Path.Combine(d, p))) throw new Refus($"La nouvelle version est incomplète ({p}).");
                if (V(File.ReadAllText(Path.Combine(d, "version.txt"))) <= V(_version)) throw new Refus("Le launcher est déjà à jour.");
                var i = new ProcessStartInfo(Environment.ProcessPath) { UseShellExecute = false, CreateNoWindow = true, WorkingDirectory = _donnees };
                foreach (var x in new[] { "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", Path.Combine(d, "installer.ps1"), "-Cible", _ici, "-Attendre", Environment.ProcessId.ToString() }) i.ArgumentList.Add(x);
                using var _ = Process.Start(i); _avis = "MAJ"; new Thread(() => { Thread.Sleep(3500); _fin = true; }) { IsBackground = true }.Start();
            });
        }

        // ---------- la page ----------
        JsonObject Etat()
        {
            string jeu = Jeu(), w = Travail(), appli = Appli(); var pb = new JsonArray();
            if (jeu == null) pb.Add("Assetto Corsa Rally est introuvable. Indiquez son dossier dans Réglages.");
            if (appli == null) pb.Add("Ce PC n'est pas encore préparé pour rouler directement sur une spéciale.");
            else if (w == null) pb.Add("Aucune spéciale installée pour l'instant : importez-en une, ou créez-la avec le générateur.");
            lock (_verrou)
            {
                var n = _nouveau;
                return new JsonObject
                {
                    ["jeu"] = jeu, ["ouvert"] = _jeuOuvert, ["faites"] = _faites, ["occupe"] = _occupe, ["etape"] = _etape, ["erreur"] = _erreur, ["avis"] = _avis, ["problemes"] = pb, ["direct"] = _direct, ["ecart"] = _ecart, ["version"] = _version, ["neuve"] = _neuve?.DeepClone(),
                    ["session"] = _session?.DeepClone(), ["nouveau"] = n?.DeepClone(), ["chronos"] = _chronos.Count, ["pilote"] = Pilote(), ["generateur"] = Outil() != null, ["appli"] = appli != null, ["outilsVieux"] = OutilsVieux(), ["pret"] = PcPret(), ["enligne"] = EtatEnLigne()
                };
            }
        }
        JsonNode Repondre(string chemin, JsonNode d)
        {
            switch (chemin)
            {
                case "etat": return Etat();
                case "donnees": { var s = Speciales(); var la = Installees(); foreach (var x in s) x.Remove("ir"); lock (_verrou) return new JsonObject { ["speciales"] = new JsonArray(s.ToArray()), ["voitures"] = Voitures(), ["chronos"] = _chronos.DeepClone(), ["dernier"] = _reglages["dernier"]?.DeepClone(), ["mods"] = Mm(), ["ue4ss"] = ModsUe4ss(), ["profils"] = new JsonArray(Profils().Select(x => (JsonNode)x.Key).ToArray()), ["rallyes"] = MesRallyes(), ["favoris"] = _reglages["favoris"]?.DeepClone() ?? new JsonArray(), ["installees"] = new JsonArray(la.ToArray()), ["dehors"] = PasInstallees(la) }; }
                case "rouler": Rouler(d); return null;
                case "jeu": PasLance(); Nettoyer(); Tache("Ouverture du jeu…", () => { OuvrirSteam(); Attendre(() => Pids().Count > 0, 120, "Le jeu ne s'est pas ouvert en 2 minutes : regardez la fenêtre de Steam."); }); return null;
                case "chrono/supprimer": lock (_verrou) { var c = _chronos.FirstOrDefault(x => S(x["cle"]) == S(d["cle"])); if (c != null) { _chronos.Remove(c); Ecrire(F("chronos.json"), _chronos); } } return null;
                case "chrono/vu": lock (_verrou) _nouveau = null; return null;
                case "mods/basculer": Basculer(d); return null;
                case "mods/supprimer": Supprimer(d); return null;
                case "mods/genre":
                    {
                        var g = S(d["genre"]); if (!new[] { "speciale", "voiture", "autre" }.Contains(g)) throw new Refus("Genre inconnu.");
                        var m = UnMod(d); var r = Registre(); var k = S(m["cle"]);
                        if (k[0] == '=') { k = Guid.NewGuid().ToString("N").Substring(0, 12); r[k] = new JsonObject { ["nom"] = S(m["nom"]), ["fichiers"] = m["fichiers"].DeepClone() }; }
                        r[k]["genre"] = g; Ecrire(F("mods.json"), r); return null;
                    }
                case "mods/reunir": Reunir(); return null;
                case "mods/fichiers": return ImporterFichiers(S(d["lot"]), S(d["nom"]) ?? "Mod");
                case "mods/dossier": OuvrirMods(); return null;
                case "favori": lock (_verrou) { var k = S(d["cle"]) ?? ""; if (!Regex.IsMatch(k, "^[A-Za-z0-9_]{2,90}$")) throw new Refus("Demande illisible."); var l = _reglages["favoris"] as JsonArray ?? new JsonArray(); var x = l.FirstOrDefault(y => S(y) == k); if (x != null) l.Remove(x); else l.Add(k); if (l.Parent == null) _reglages["favoris"] = l; Ecrire(F("reglages.json"), _reglages); } return null;
                case "profil/garder": GarderProfil(S(d["nom"])); return null;
                case "profil/mettre": return MettreProfil(S(d["nom"]));
                case "profil/supprimer": { var p = Profils(); p.Remove(S(d["nom"]) ?? ""); Ecrire(F("profils.json"), p); return null; }
                case "ue4ss/basculer": BasculerUe4ss(S(d["nom"])); return null;
                case "livrees": return new JsonObject { ["livrees"] = ListeLivrees() };
                case "livree/basculer": BasculerLivree(d); return null;
                case "livree/supprimer": PasLance(); Directory.Delete(UneLivree(d), true); return null;
                case "affichage": return Affichage();
                case "affichage/regler": ReglerAffichage(d); return null;
                case "sauvegardes": return Sauvegardes();
                case "sauvegarde/faire": if (Sauvegarder("") == null) throw new Refus("Le jeu n'a encore rien sauvegardé."); return null;
                case "sauvegarde/remettre": Restaurer(S(d["nom"])); return null;
                case "sauvegarde/supprimer": Directory.Delete(UneCopie(S(d["nom"])), true); return null;
                case "commandes/garder": { var f = FichierCommandes(S(d["nom"])); if (!File.Exists(Commandes())) throw new Refus("Le jeu n'a pas encore enregistré de commandes."); Directory.CreateDirectory(F("commandes")); File.Copy(Commandes(), f, true); return null; }
                case "commandes/mettre": { PasLance(); var f = FichierCommandes(S(d["nom"])); if (!File.Exists(f)) throw new Refus("Ces commandes ne sont plus là."); Sauvegarder("_avant"); File.Copy(f, Commandes(), true); return null; }
                case "commandes/supprimer": File.Delete(FichierCommandes(S(d["nom"]))); return null;
                case "resultats": return new JsonObject { ["resultats"] = Resultats() };
                case "rallye/garder": GarderRallye(d); return null;
                case "rallye/supprimer": { var l = MesRallyes(); var x = l.FirstOrDefault(y => S(y["id"]) == S(d["id"])); if (x != null) { l.Remove(x); Ecrire(F("mes-rallyes.json"), l); } return null; }
                case "speciales/changer": Ranger(d["mettre"] as JsonArray, d["retirer"] as JsonArray, false); return null;
                case "speciales/supprimer": Ranger(null, d["ids"] as JsonArray, true); return null;
                case "generateur/ouvrir": OuvrirGenerateur(); return null;
                case "projet/ouvrir": OuvrirProjet(S(d["projet"])); return null;
                case "export/taille": return TailleExport(d);
                case "export/creer": ExporterZip(d); return null;
                case "preparer": Preparer(d); return null;
                case "rallye/importer": ImporterRallye(d); return null;
                case "rallye/oublier": File.Delete(Recu(d)); return null;
                case "reglages/jeu": { var j = (S(d["dossier"]) ?? "").Trim().Trim('"'); if (!EstJeu(j)) throw new Refus("Ce dossier n'est pas celui du jeu : il doit contenir acr\\Content\\Paks."); _reglages["jeu"] = j; _jeu = null; Ecrire(F("reglages.json"), _reglages); return null; }
                case "enligne/site": ReglerSite(S(d["adresse"])); return null;
                case "enligne/steam": Relier(); return null;
                case "enligne/annuler": lock (_verrou) { _lien++; _code = ""; } return null;
                case "enligne/couper": { try { Lire(Appeler("compte/sortir", new StringContent("{}"), Jeton())); } catch (Exception e) when (e is Coupe || e is Refus) { } lock (_verrou) File.Delete(F("compte.json")); return null; }
                case "enligne/envoi": lock (_verrou) { _reglages["envoi"] = d["oui"]?.GetValue<bool>() ?? true; Ecrire(F("reglages.json"), _reglages); } _aEnvoyer.Set(); return null;
                case "enligne/rallyes": return Rallyes();
                case "enligne/classement": { var (sp, va) = Trouver(S(d["row"])); if (sp == null) throw new Refus("Cette spéciale n'est plus dans le jeu."); return Demander("classement", new JsonObject { ["route"] = RouteEnLigne(sp, va) }); }
                case "championnats": return Championnats();
                case "championnat/inscrire": return Demander("championnat/inscrire", new JsonObject { ["id"] = (int)Nb(d["id"], 0) }).DeepClone();
                case "championnat/essai": FaireEssai(d); return null;
                case "enligne/partager": PartagerEnLigne(S(d["id"]), S(d["quoi"]), d["speciales"] as JsonArray); return null;
                case "enligne/telecharger": Telecharger((int)Nb(d["id"], 0), d["remplacer"]?.GetValue<bool>() ?? false); return null;
                case "enligne/maversion": MaVersion((int)Nb(d["id"], 0), S(d["nom"])); return null;
                case "enligne/ouvrir": Navigateur(new Uri(Adr(Site()), d["route"] != null ? "index.php?p=route&id=" + (int)Nb(d["route"], 0) : d["championnat"] != null ? "index.php?p=championnat" + ((int)Nb(d["championnat"], 0) is int ch && ch > 0 ? "&id=" + ch : "s") : "").ToString()); return null;
                case "journal": lock (_journal) return new JsonObject { ["texte"] = string.Join("\n", _journal) };
                case "launcher/chercher":
                    if (!ChercherVersion(d["bouton"]?.GetValue<bool>() == true ? 0 : 60000) && d["bouton"]?.GetValue<bool>() == true) throw new Refus("GitHub ne répond pas : vérifiez votre connexion, puis réessayez.");
                    return new JsonObject { ["neuve"] = _neuve?.DeepClone() };
                case "projet": Navigateur(S(d["quoi"]) == "generateur" ? "https://github.com/CaptainGrosCHEH/ACRSimpleSpecialGenerator" : S(d["quoi"]) == "conditions" ? $"https://github.com/icq4ever/ACRMapGenerator/blob/v{OutilsVersion}/TERMS.md" : S(d["quoi"]) == "probleme" ? $"https://github.com/{Depot}/issues" : $"https://github.com/{Depot}"); return null;
                case "launcher/maj": MettreLauncherAJour(); return null;
                case "quitter": _fin = true; return null;
            }
            throw new Refus("Demande inconnue.");
        }
        void Traiter(HttpListenerContext c)
        {
            var q = c.Request; var r = c.Response; r.Headers["Cache-Control"] = "no-store"; r.Headers["X-Content-Type-Options"] = "nosniff"; r.Headers["Content-Security-Policy"] = "default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' blob:; frame-ancestors 'none'";
            void Dire(int code, string type, byte[] b) { r.StatusCode = code; r.ContentType = type; r.ContentLength64 = b.Length; r.OutputStream.Write(b, 0, b.Length); r.Close(); }
            void Json(int code, JsonNode n) => Dire(code, "application/json; charset=utf-8", Encoding.UTF8.GetBytes(n?.ToJsonString() ?? "{}"));
            try
            {
                var p = q.Url.AbsolutePath;
                if (q.UserHostName != new Uri(Adresse).Authority) { Json(403, null); return; }   // une page d'Internet qui viserait cette adresse
                if (!p.StartsWith("/api/"))
                {
                    var types = new Dictionary<string, string> { ["/"] = "text/html", ["/app.js"] = "text/javascript", ["/style.css"] = "text/css", ["/icone.svg"] = "image/svg+xml" };
                    if (!types.TryGetValue(p, out var t)) { Json(404, null); return; }
                    Dire(200, t + "; charset=utf-8", File.ReadAllBytes(Path.Combine(_ici, "web", p == "/" ? "index.html" : p.Substring(1)))); return;
                }
                if (q.HttpMethod != "POST" || q.Headers["X-Jeton"] != _jeton) { Json(403, new JsonObject { ["erreur"] = "Fenêtre expirée : rouvrez le launcher." }); return; }
                _vu = Environment.TickCount64;
                if (p == "/api/mods/importer") { Json(200, Recevoir(q)); return; }
                if (p == "/api/livree/importer") { Json(200, RecevoirLivree(q)); return; }
                if (p == "/api/livree/image") { string cl; using (var l = new StreamReader(q.InputStream, Encoding.UTF8)) cl = l.ReadToEnd(); var vi = Vignette(UneLivree(JsonNode.Parse(cl))) ?? throw new Refus("Pas d'image."); Dire(200, vi.EndsWith(".png", StringComparison.OrdinalIgnoreCase) ? "image/png" : "image/jpeg", File.ReadAllBytes(vi)); return; }
                if (p == "/api/mods/depot") { var nd = Regex.Replace(Uri.UnescapeDataString(q.Headers["X-Nom"] ?? ""), "[\\\\/:*?\"<>|\\x00-\\x1f]", "_"); if (!Trio.Contains(Path.GetExtension(nd).ToLowerInvariant())) throw new Refus("Seulement des .pak, .ucas et .utoc."); var dl = Path.Combine(F("reception"), Lot(q.Headers["X-Lot"])); Directory.CreateDirectory(dl); using (var sd = File.Create(Path.Combine(dl, nd))) q.InputStream.CopyTo(sd); Json(200, null); return; }
                if (p == "/api/mods/exporter") { Envoyer(q, r); return; }
                string corps; using (var l = new StreamReader(q.InputStream, Encoding.UTF8)) corps = l.ReadToEnd();
                Json(200, Repondre(p.Substring(5), corps.Length > 0 ? JsonNode.Parse(corps) : new JsonObject()));
            }
            catch (Refus e) { try { Json(400, new JsonObject { ["erreur"] = e.Message, ["preparer"] = e is APreparer }); } catch { } }
            catch (Exception e) { Note($"{q.Url?.AbsolutePath} : {e.Message}"); try { Json(500, new JsonObject { ["erreur"] = e.Message }); } catch { } }
        }
        JsonNode RecevoirLivree(HttpListenerRequest q)
        {
            var nom = Regex.Replace(Uri.UnescapeDataString(q.Headers["X-Nom"] ?? ""), "[\\\\/:*?\"<>|\\x00-\\x1f]", "_"); var x = Path.GetExtension(nom).ToLowerInvariant(); if (x != ".zip" && x != ".7z" && x != ".rar") throw new Refus("Il faut un .zip, un .7z ou un .rar.");
            Directory.CreateDirectory(F("reception")); var f = Path.Combine(F("reception"), "livree-" + Guid.NewGuid().ToString("N").Substring(0, 8) + x);
            try { using (var s = File.Create(f)) q.InputStream.CopyTo(s); return ImporterLivrees(f, Path.GetFileNameWithoutExtension(nom), Uri.UnescapeDataString(q.Headers["X-Voiture"] ?? "")); } finally { File.Delete(f); }
        }
        JsonNode Recevoir(HttpListenerRequest q)
        {
            var nom = Regex.Replace(Uri.UnescapeDataString(q.Headers["X-Nom"] ?? "mod.zip"), "[\\\\/:*?\"<>|\\x00-\\x1f]", "_"); var d = F("reception"); Directory.CreateDirectory(d);
            foreach (var v in Directory.GetDirectories(d)) try { if (Directory.GetLastWriteTimeUtc(v) < DateTime.UtcNow.AddHours(-12)) Directory.Delete(v, true); } catch { }
            foreach (var v in Directory.GetFiles(d)) try { if (File.GetLastWriteTimeUtc(v) < DateTime.UtcNow.AddHours(-12)) File.Delete(v); } catch { }
            var f = Path.Combine(d, nom); using (var s = File.Create(f)) q.InputStream.CopyTo(s);
            JsonObject o; try { var aussi = Path.GetExtension(f).ToLowerInvariant(); o = aussi == ".7z" || aussi == ".rar" ? ImporterArchive(f, Path.GetFileNameWithoutExtension(nom)) : Importer(f, Path.GetFileNameWithoutExtension(nom)); } catch { File.Delete(f); throw; }
            if (S(o["genre"]) == "rallye") o["fichier"] = Path.GetFileName(f); else File.Delete(f);   // un rallye : la page confirme, puis rallye/importer
            return o;
        }
        void Envoyer(HttpListenerRequest q, HttpListenerResponse r)
        {
            JsonNode d; using (var l = new StreamReader(q.InputStream, Encoding.UTF8)) d = JsonNode.Parse(l.ReadToEnd());
            var m = UnMod(d); var racine = m["actif"].GetValue<bool>() ? Mods() : Ranges();
            r.ContentType = "application/zip"; r.SendChunked = true;
            using (var z = new ZipArchive(new Flux(r.OutputStream), ZipArchiveMode.Create, true)) foreach (var f in m["fichiers"].AsArray()) z.CreateEntryFromFile(Path.Combine(racine, S(f)), Path.GetFileName(S(f)), CompressionLevel.NoCompression);
            r.Close();
        }
        class Flux : Stream   // le zip s'écrit sans revenir en arrière
        {
            readonly Stream _s; long _n; public Flux(Stream s) { _s = s; }
            public override bool CanRead => false; public override bool CanSeek => false; public override bool CanWrite => true; public override long Length => _n; public override long Position { get => _n; set => throw new NotSupportedException(); }
            public override void Flush() => _s.Flush(); public override int Read(byte[] b, int o, int c) => throw new NotSupportedException(); public override long Seek(long o, SeekOrigin s) => throw new NotSupportedException(); public override void SetLength(long v) => throw new NotSupportedException();
            public override void Write(byte[] b, int o, int c) { _s.Write(b, o, c); _n += c; }
        }

        public void Demarrer()
        {
            var alea = new Random();
            for (int essai = 0; ; essai++)
            {
                int port = alea.Next(42000, 47000); _ecoute = new HttpListener(); _ecoute.Prefixes.Add($"http://localhost:{port}/");
                try { _ecoute.Start(); Adresse = $"http://localhost:{port}/"; break; } catch (HttpListenerException) when (essai < 20) { }
            }
            Nettoyer(); _vu = Environment.TickCount64;
            new Thread(Suivre) { IsBackground = true }.Start(); new Thread(Envois) { IsBackground = true }.Start(); new Thread(GuetterPenalites) { IsBackground = true }.Start(); Bienvenue(); new Thread(Guetter) { IsBackground = true }.Start();
            new Thread(() => { while (!_fin) { HttpListenerContext c; try { c = _ecoute.GetContext(); } catch { break; } ThreadPool.QueueUserWorkItem(_ => Traiter(c)); } }) { IsBackground = true }.Start();
        }
        public string Page => Adresse + "#" + _jeton;
        /// La fenêtre fermée et le jeu aussi : plus rien à faire. Le jeu ouvert, le chrono continue
        public bool Vivant() { if (_fin) return false; if (_jeuOuvert || _occupe) { _vu = Math.Max(_vu, Environment.TickCount64 - 60000); return true; } return Environment.TickCount64 - _vu < 150000; }
        public void Arreter() { _fin = true; try { Nettoyer(); } catch { } try { _ecoute.Stop(); } catch { } }
    }
}
