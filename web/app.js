"use strict";
// La fenêtre du launcher : tout vient de launcher.cs par /api/…
let jeton = location.hash.slice(1);
try { if (jeton) sessionStorage.setItem("jeton", jeton); else jeton = sessionStorage.getItem("jeton") || ""; } catch {}
history.replaceState(null, "", "/");
const $ = (id) => document.getElementById(id);
const el = (n, p = {}, ...k) => {
  const e = document.createElement(n);
  for (const [c, v] of Object.entries(p)) if (v != null && v !== false) c.startsWith("on") ? (e[c] = v) : c === "className" ? (e.className = v) : e.setAttribute(c, v === true ? "" : v);
  e.append(...k.flat(9).filter((x) => x != null && x !== false));
  return e;
};
async function api(nom, d = {}, tetes = {}) {
  let r;
  try {
    r = await fetch("/api/" + nom, { method: "POST", headers: { "X-Jeton": jeton, ...tetes }, body: d instanceof Blob ? d : JSON.stringify(d) });
  } catch { throw new Error("Le launcher s'est arrêté : fermez cette fenêtre et rouvrez-le."); }
  if (/^(application\/zip|image\/)/.test(r.headers.get("Content-Type"))) return r.blob();
  const j = await r.json();
  if (!r.ok) throw Object.assign(new Error(j.erreur || "La demande a échoué."), { preparer: j.preparer });
  return j;
}
const temps = (ms) => `${Math.floor(ms / 60000)}:${String(Math.floor(ms / 1000) % 60).padStart(2, "0")}.${String(ms % 1000).padStart(3, "0")}`;
const ecart = (ms) => `+${ms >= 60000 ? temps(ms) : (ms / 1000).toFixed(3)}`;
const jour = (d) => new Date(d).toLocaleDateString("fr-FR", { day: "numeric", month: "short", year: "numeric" });
const km = (v) => `${v.toFixed(1).replace(".", ",")} km`;
const METEOS = [["clear", "Ciel clair"], ["lightClouds", "Quelques nuages"], ["heavyClouds", "Très nuageux"], ["lightFog", "Brume"], ["heavyFog", "Brouillard"], ["lightRain", "Pluie fine"], ["heavyRain", "Forte pluie"], ["storm", "Orage"], ["lightSnow", "Neige légère"], ["heavySnow", "Forte neige"], ["blizzard", "Blizzard"]];
const GROUPES = { historic: "Historiques", groupB: "Groupe B", groupA: "Groupe A", kitCar: "Kit Car", wrc: "WRC", rally2: "Rally2 et Rally4" };
const v = { partSpec: {}, onglet: "rouler", d: { speciales: [], voitures: [], chronos: [], mods: [] }, etat: {}, choix: { meteo: "clear", heure: 10, humidite: 0 }, classe: "toutes", ou: "ici", web: {}, rallyes: null, coches: {}, sous: { mods: "speciales", reglages: "launcher", chronos: "temps" }, cherche: "", neufR: null, livrees: null, filtre: { sp: "", vo: "" }, message: "", envoi: false };

const favori = (k) => (v.d.favoris || []).includes(k);
const etoile = (k, nom) => el("button", { className: `etoile${favori(k) ? " oui" : ""}`, "aria-pressed": String(favori(k)), "aria-label": `${nom} en favori`, onclick: (e) => { e.stopPropagation(); oser(async () => { await api("favori", { cle: k }); await relire(); }); } }, "★");
const TITRES = { mods: "Spéciales et mods", reglages: "Réglages", chronos: "Chronos" };
const onglets = (cle, l) => el("div", { className: "titre" }, el("h1", {}, TITRES[cle]), el("div", { className: "pilules", role: "group" }, l.map(([k, t]) => el("button", { "aria-pressed": String(v.sous[cle] === k), onclick: () => { v.sous[cle] = k; dessiner(); } }, t))));
const generateur = () => oser(async () => { await api("generateur/ouvrir"); v.message = v.etat.generateur && v.etat.appli ? "ACR Simple Special Generator s'ouvre." : "La page du générateur s'ouvre dans votre navigateur : installez-le, puis rouvrez le launcher."; });
const solDe = (s) => (/^neige/i.test(s.sol || "") ? "neige" : /^terre/i.test(s.sol || "") ? "terre" : "asphalte");
const longueur = (s, x) => (s.officielle ? `${x} km` : km(x));
const plat = (t) => (t || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase();
const meteosDe = (s) => METEOS.filter((_, i) => (i < 8 || s.neige) && !(s.pluie === false && i >= 5 && i <= 7));
const listeVoitures = (fav = true) => { const l = v.d.voitures, un = (x) => el("option", { value: x.id }, `${x.make} ${x.name} (${x.year})`), f = fav ? l.filter((x) => favori(x.id)) : []; return [f.length > 0 && el("optgroup", { label: "Favorites" }, f.map(un)), [...new Set(l.map((x) => x.group || ""))].map((g) => el("optgroup", { label: GROUPES[g] || "Autres" }, l.filter((x) => (x.group || "") === g && !f.includes(x)).map(un)))]; };
const nomVoiture = (id) => { const c = v.d.voitures.find((x) => x.id === id); return c ? `${c.make} ${c.name}` : id; };
const speciale = () => v.d.speciales.find((s) => s.variantes.some((x) => x.row === v.choix.row));
const variante = () => speciale()?.variantes.find((x) => x.row === v.choix.row);
// une spéciale ne se compare qu'à elle-même : la même route (version), la même variante. Un temps douteux n'est pas classé
const cleSp = (c) => (c.row ? `${c.row}|${c.version || ""}` : `jeu:${c.jeuPiste}`);
const cleVo = (c) => c.voiture || `jeu:${c.jeuVoiture}`;
const titreSp = (c) => (c.row ? `${c.speciale}${c.variante !== "Complète" ? ` (${c.variante})` : ""}` : c.jeuPiste);
const titreVo = (c) => c.voitureNom || c.jeuVoiture;
function classement(l) { // le meilleur temps de chaque pilote et voiture
  const m = new Map();
  for (const c of l.filter((x) => !x.doute)) { const k = `${c.pilote}|${cleVo(c)}`; if (!m.has(k) || m.get(k).ms > c.ms) m.set(k, c); }
  return [...m.values()].sort((a, b) => a.ms - b.ms);
}

// ---------- secteurs : où gagne-t-on, où perd-on du temps ----------
const aLa = (p, f) => { const x = Math.max(0, Math.min(60, f * 60)), i = Math.min(59, Math.floor(x)); return p[i] + (p[i + 1] - p[i]) * (x - i); };
const nbSecteurs = (k) => Math.max(3, Math.min(6, Math.round(k / 2)));
const signe = (ms) => `${ms < 0 ? "−" : "+"}${Math.abs(ms) >= 60000 ? temps(Math.abs(ms)) : (Math.abs(ms) / 1000).toFixed(3)}`;
function secteurs(a, b, longueur) {
  const n = nbSecteurs(longueur), t = (p, i) => Math.round(aLa(p, (i + 1) / n)) - Math.round(aLa(p, i / n));
  return Array.from({ length: n }, (_, i) => ({ moi: t(a, i), lui: t(b, i), ecart: t(a, i) - t(b, i) }));
}
function comparaison(moi, lui, trajet, longueur, nomLui) {
  const l = secteurs(moi.passages, lui.passages, longueur), e = moi.passages.map((x, i) => x - lui.passages[i]), haut = Math.max(500, ...e.map(Math.abs));
  const c = svg("svg", { viewBox: "0 0 600 90", class: "ecart", role: "img", "aria-label": "Écart au fil de la route" });
  c.append(svg("path", { d: "M0 45H600", class: "zero" }), svg("path", { d: "M" + e.map((x, i) => `${i * 10} ${(45 + (x / haut) * 38).toFixed(1)}`).join("L") }));
  const classe = (x) => `ms ${x <= 0 ? "gagne" : "perd"}`;
  return [trajet?.length > 1 && el("div", { className: "plan" }, trace(trajet, 600, 150, true, l.map((x) => x.ecart))),
    el("table", {}, el("thead", {}, el("tr", {}, ["Secteur", "Vous", nomLui, "Écart"].map((t) => el("th", {}, t)))), el("tbody", {}, l.map((x, i) => el("tr", {}, el("td", { className: "n" }, String(i + 1)), el("td", { className: "ms" }, temps(x.moi)), el("td", { className: "ms" }, temps(x.lui)), el("td", { className: classe(x.ecart) }, signe(x.ecart)))),
      (moi.penalite > 0 || lui.penalite > 0) && el("tr", {}, el("td", {}, "Pénalités"), el("td", { className: "ms" }, temps(moi.penalite || 0)), el("td", { className: "ms" }, temps(lui.penalite || 0)), el("td", { className: classe((moi.penalite || 0) - (lui.penalite || 0)) }, signe((moi.penalite || 0) - (lui.penalite || 0)))),
      el("tr", { className: "un" }, el("td", {}, ""), el("td", { className: "ms" }, temps(moi.ms)), el("td", { className: "ms" }, temps(lui.ms)), el("td", { className: "ms" }, signe(moi.ms - lui.ms))))),
    c, el("p", { className: "doux petit" }, `Écart au fil de la route : au-dessus de la ligne, vous êtes devant ; en dessous, derrière. Le haut et le bas valent ${(haut / 1000).toFixed(1).replace(".", ",")} s.`)];
}
const trajetDe = (row) => { const s = v.d.speciales.find((x) => x.variantes.some((y) => y.row === row)); return s?.trace && (s.variantes.find((y) => y.row === row).inverse ? [...s.trace].reverse() : s.trace); };
function comparer(moi, lui) {
  const nom = lui.pilote || "Lui"; v.fini = null; $("fini").className = "large";
  $("fini").replaceChildren(el("h2", {}, moi.speciale || moi.jeuPiste || "Comparer"), el("p", { className: "doux", style: "margin-bottom:12px" }, `Votre ${temps(moi.ms)} (${titreVo(moi)}) face à ${nom}, ${temps(lui.ms)} (${titreVo(lui)})`),
    ...comparaison(moi, lui, trajetDe(moi.row), moi.km || moi.metres / 1000, nom).filter(Boolean), el("button", { onclick: () => $("fini").close() }, "Fermer"));
  if (!$("fini").open) $("fini").showModal(); $("fini").scrollTop = 0;
}

// ---------- dessins ----------
const svg = (n, a) => { const e = document.createElementNS("http://www.w3.org/2000/svg", n); for (const k in a) e.setAttribute(k, a[k]); return e; };
function trace(pts, w, h, grand, parts = []) {
  const s = svg("svg", { viewBox: `0 0 ${w} ${h}`, class: "trace", "aria-hidden": "true" });
  if (!pts || pts.length < 2) return s;
  const xs = pts.map((p) => p[0]), ys = pts.map((p) => p[1]), x0 = Math.min(...xs), y0 = Math.min(...ys), k = Math.min((w - 16) / (Math.max(...xs) - x0 || 1), (h - 16) / (Math.max(...ys) - y0 || 1));
  const ox = (w - k * (Math.max(...xs) - x0)) / 2, oy = (h - k * (Math.max(...ys) - y0)) / 2, q = pts.map((p) => [(p[0] - x0) * k + ox, (p[1] - y0) * k + oy].map((n) => n.toFixed(1)));
  s.append(svg("path", { d: "M" + q.map((p) => p.join(" ")).join("L"), "stroke-width": grand ? 4 : 5 }));
  parts.forEach((e, i) => { const m = q.length - 1, a = Math.round((i * m) / parts.length), b = Math.round(((i + 1) * m) / parts.length); s.append(svg("path", { d: "M" + q.slice(a, b + 1).map((p) => p.join(" ")).join("L"), "stroke-width": 6, class: e <= 0 ? "gagne" : "perd" })); });
  if (grand) for (const [p, c] of [[q[0], "var(--vert)"], [q.at(-1), "var(--rouge)"]]) s.append(svg("circle", { cx: p[0], cy: p[1], r: 8, fill: c, stroke: "var(--creux)", "stroke-width": 3 }));
  return s;
}
function courbe(ms) { // tous les temps, du premier au dernier ; plus bas, plus rapide
  if (ms.length < 2) return ""; const a = Math.min(...ms), d = Math.max(...ms) - a || 1, q = ms.map((m, i) => [4 + (i * 112) / (ms.length - 1), 26 - ((m - a) / d) * 20]), m = q[ms.indexOf(a)];
  const s = svg("svg", { viewBox: "0 0 120 32", class: "courbe", role: "img", "aria-label": `${ms.length} temps, du premier au dernier` });
  s.append(svg("path", { d: "M" + q.map((p) => p.map((n) => n.toFixed(1)).join(" ")).join("L") }), svg("circle", { cx: m[0], cy: m[1], r: 3 })); return s;
}
function profil(pts) {
  const s = svg("svg", { viewBox: "0 0 600 58", preserveAspectRatio: "none", "aria-hidden": "true" });
  if (!pts || pts.length < 2) return s;
  const z = pts.map((p) => p[2]), a = Math.min(...z), b = Math.max(...z), e = Math.max(20, b - a);
  s.append(svg("path", { d: `M0 58L${z.map((h, i) => `${((i * 600) / (z.length - 1)).toFixed(1)} ${(52 - ((h - a) / e) * 44).toFixed(1)}`).join("L")}L600 58Z` }));
  return s;
}

// ---------- Rouler ----------
const VUES = {
  rouler() {
    const { speciales: l } = v.d, s = speciale();
    if (!s) return el("div", { className: "vide" }, el("h1", {}, "Pas encore de spéciale"), el("p", { className: "doux" }, (v.etat.problemes || [])[0] || "Importez celle d'un copain, ou créez-en une avec le générateur."), el("div", { className: "barre", style: "justify-content:center" }, el("button", { className: "jaune", onclick: generateur }, "Ouvrir le générateur"), el("button", { onclick: () => aller("mods") }, "Importer un zip")));
    const occupe = v.etat.occupe, ouvert = v.etat.ouvert, majs = v.etat.enligne?.majs || [], maj = majs.find((m) => m.cle === s.projet);
    const va = variante(), c = v.choix;
    const une = (x) => el("div", { className: "ligne" }, el("button", { className: "sp", "aria-pressed": String(x === s), onclick: () => { c.row = x.variantes[0].row; if (!meteosDe(x).some((m) => m[0] === c.meteo)) c.meteo = "clear"; dessiner(); } }, x.trace && trace(x.trace, 46, 40), el("span", {}, x.nom, el("small", {}, longueur(x, x.variantes[0].km), x.officielle && x.sol && `, ${x.sol.toLowerCase()}`, majs.some((m) => m.cle === x.projet) && " · mise à jour"))), etoile(x.id, x.nom));
    const contenu = el("div", {}), remplir = () => {
      const mots = plat(v.cherche).split(/\s+/).filter(Boolean), l2 = l.filter((x) => mots.every((m) => plat(`${x.nom} ${x.rallye} ${x.sol || ""}`).includes(m))), par = (xs) => [...new Set(xs.map((x) => x.rallye))].map((r) => [r, xs.filter((x) => x.rallye === r)]), fav = l2.filter((x) => favori(x.id));
      contenu.replaceChildren(...[fav.length > 0 && [el("h3", {}, "Favorites"), fav.map(une)], par(l2.filter((x) => !x.officielle)).map(([r, xs]) => [el("h3", {}, r || "Sans rallye"), xs.map(une)]),
        l2.some((x) => x.officielle) && [el("h3", {}, "Spéciales du jeu"), par(l2.filter((x) => x.officielle)).map(([r, xs]) => el("details", { open: mots.length > 0 || xs.includes(s) }, el("summary", {}, r), xs.map(une)))], !l2.length && el("p", { className: "doux", style: "padding:10px" }, "Aucune spéciale de ce nom.")].flat(9).filter(Boolean));
    };
    remplir(); setTimeout(() => document.querySelector(".liste [aria-pressed=true]")?.scrollIntoView({ block: "nearest" }));
    const liste = el("div", { className: "liste" }, el("input", { type: "search", id: "cherche", placeholder: "Chercher une spéciale", "aria-label": "Chercher une spéciale", value: v.cherche, oninput: (e) => { v.cherche = e.target.value; remplir(); } }), contenu, el("button", { className: "lien", style: "margin:14px 8px", onclick: () => { v.sous.mods = "speciales"; aller("mods"); } }, "Ajouter ou retirer des spéciales"));
    const heure = el("b", {}), eau = el("b", {}), neige = METEOS.findIndex((m) => m[0] === c.meteo) >= 8;
    const dire = () => { heure.textContent = `${Math.floor(c.heure)} h ${String(Math.round((c.heure % 1) * 60)).padStart(2, "0")}`; eau.textContent = `${Math.round(c.humidite * 100)} %`; };
    dire();
    const curseur = (k, max, pas) => el("input", { type: "range", min: 0, max, step: pas, value: c[k], oninput: (e) => { c[k] = +e.target.value; dire(); } });
    const choisir = (k, opts) => { const x = el("select", { onchange: (e) => { c[k] = e.target.value; dessiner(); } }, opts); x.value = c[k]; return x; };
    const sens = va.inverse && s.trace ? [...s.trace].reverse() : s.trace;
    const mes = v.d.chronos.filter((x) => x.row === va.row && !x.doute && (x.version || null) === (s.version || null)), z = (s.trace || []).map((p) => p[2]);
    const fait = (t, x) => !!x && el("div", {}, el("dt", {}, t), el("dd", {}, x));
    const annonce = maj ? el("div", { className: "annonce" }, el("span", {}, `${maj.moi ? "Vous avez" : `${maj.pseudo} a`} mis à jour ce rallye (version ${maj.version}).${maj.quoi ? ` « ${maj.quoi} »` : ""}`), el("button", { id: "maj", disabled: occupe || ouvert, onclick: () => recevoir(maj, true) }, "Mettre à jour"))
      : s.refaire && el("div", { className: "annonce" }, el("span", {}, "Une nouvelle version est arrivée. Le jeu a encore l'ancienne : dans le générateur, cliquez sur « Installer dans le jeu »."), el("button", { onclick: () => oser(() => api("projet/ouvrir", { projet: s.projet })) }, "Ouvrir"));
    const scene = el("div", { className: "scene" }, el("div", { className: "nomsp" }, el("div", {}, el("p", {}, s.rallye), el("h1", { className: s.nom.length > 20 ? "long" : "" }, s.nom)), s.variantes.length > 1 && el("div", { className: "pilules", role: "group", "aria-label": "Version" }, s.variantes.map((x) => el("button", { "aria-pressed": String(x === va), onclick: () => { c.row = x.row; dessiner(); } }, x.nom)))),
      annonce, s.trace?.length > 1 ? el("div", { className: "route" }, trace(sens, 760, 330, true)) : el("div", { className: "route" }, el("div", { className: "freres" }, l.filter((x) => x.rallye === s.rallye).map((x) => el("button", { "aria-pressed": String(x === s), onclick: () => { c.row = x.variantes[0].row; dessiner(); } }, el("b", {}, x.nom), el("span", {}, longueur(x, x.variantes[0].km)))))),
      el("dl", { className: "faits" }, fait("Longueur", longueur(s, va.km)), fait("Sol", s.sol), z.length > 1 && fait("Dénivelé", `${Math.round(Math.max(...z) - Math.min(...z))} m`), fait("Votre record", mes.length && temps(Math.min(...mes.map((x) => x.ms)))), fait("Vos arrivées", mes.length && String(mes.length))),
      s.trace?.length > 1 && el("div", { className: "profil" }, profil(sens)));
    const depart = el("div", { className: "depart" }, ouvert ? el("div", { className: "direct" }, el("div", {}, el("p", { id: "etatjeu" }, ""), el("div", { id: "direct" }, "")), el("p", { id: "ecart" }, "")) : [
      el("div", { className: "avec" }, el("label", {}, "Voiture", choisir("voiture", listeVoitures())), etoile(c.voiture, "Cette voiture")),
      el("label", {}, "Météo", choisir("meteo", meteosDe(s).map(([k, n]) => el("option", { value: k }, n)))),
      el("label", {}, "Départ", heure, curseur("heure", 23.75, 0.25)), el("label", {}, neige ? "Neige au sol" : "Route mouillée", eau, curseur("humidite", 1, 0.05))],
      el("button", { id: "partir", className: "partir", disabled: occupe || ouvert, title: "Le jeu s'ouvre au parc d'assistance de la spéciale, hors ligne. Gardez le launcher ouvert : il note le chrono.", onclick: () => oser(() => siPret(() => api("rouler", c))) }, occupe ? v.etat.etape : ouvert ? "Le jeu est ouvert" : "Rouler"));
    setTimeout(direct);
    return el("div", { className: "rouler", "data-sol": solDe(s) }, liste, scene, cote(va, c), depart);
  },
  chronos() {
    const l = v.d.chronos; if (v.sous.chronos === "jeu") return resultats(); if (!l.length) return el("div", { className: "vide" }, el("h1", {}, "Aucun chrono"), el("p", { className: "doux" }, "Terminez une spéciale avec le launcher ouvert : le temps s'inscrit ici tout seul, même lancée depuis les menus du jeu."), el("button", { onclick: () => { v.sous.chronos = "jeu"; dessiner(); } }, "Voir les résultats gardés par le jeu"));
    const choixVue = onglets("chronos", CHRONOS);
    if (v.sous.chronos === "stats") return el("div", { className: "plein" }, choixVue, statistiques(l));
    const uniques = (cle, titre) => [...new Map(l.map((c) => [cle(c), titre(c)]))].sort((a, b) => a[1].localeCompare(b[1], "fr"));
    const filtre = (k, tout, opts) => { const s = el("select", { "aria-label": tout, onchange: (e) => { v.filtre[k] = e.target.value; dessiner(); } }, el("option", { value: "" }, tout), opts.map(([a, b]) => el("option", { value: a }, b))); s.value = v.filtre[k]; return s; };
    const versions = new Map(); // la même spéciale, sur deux routes différentes : à distinguer
    for (const [k, t] of uniques(cleSp, titreSp)) versions.set(t, [...(versions.get(t) || []), k]);
    const nomme = uniques(cleSp, titreSp).map(([k, t]) => [k, versions.get(t).length > 1 ? `${t}, version ${versions.get(t).indexOf(k) + 1}` : t]);
    let f = l.filter((c) => (!v.filtre.sp || cleSp(c) === v.filtre.sp) && (!v.filtre.vo || cleVo(c) === v.filtre.vo));
    f = v.filtre.sp ? [...f].sort((a, b) => !!a.doute - !!b.doute || a.ms - b.ms) : [...f].sort((a, b) => b.date.localeCompare(a.date));
    // face au meilleur autre temps, même route et même voiture
    const rec = (c) => l.filter((x) => x.cle !== c.cle && x.passages && !x.doute && cleSp(x) === cleSp(c) && cleVo(x) === cleVo(c)).sort((a, b) => a.ms - b.ms).map((x) => ({ ...x, pilote: "Votre meilleur" }))[0];
    const noms = new Map(nomme), premier = v.filtre.sp && f[0] && !f[0].doute ? f[0].ms : null; let rang = 0;
    return el("div", { className: "plein" }, choixVue, el("div", { className: "barre" }, filtre("sp", "Toutes les spéciales", nomme), filtre("vo", "Toutes les voitures", uniques(cleVo, titreVo))),
      el("table", {}, el("thead", {}, el("tr", {}, ["", "Temps", "Spéciale", "Voiture", "Pilote", "Date", ""].map((t) => el("th", {}, t)))), el("tbody", {}, f.map((c) => {
        const n = premier != null && !c.doute ? ++rang : "";
        return el("tr", { className: n === 1 ? "un" : "" }, el("td", { className: "n" }, String(n)), el("td", {}, el("span", { className: "ms" }, temps(c.ms)), n > 1 && el("div", { className: "doux petit" }, ecart(c.ms - premier)), c.penalite > 0 && el("div", { className: "doute petit" }, `dont ${(c.penalite / 1000).toFixed(1).replace(".", ",")} s de pénalité`), remarques(c)), el("td", {}, noms.get(cleSp(c))), el("td", {}, titreVo(c)), el("td", {}, c.pilote || ""), el("td", { className: "doux" }, jour(c.date)),
          el("td", { className: "fin" }, c.passages && !c.doute && rec(c) && el("button", { className: "lien", onclick: () => comparer(c, rec(c)) }, "Secteurs"), el("button", { className: "lien", onclick: () => confirm(`Supprimer ce chrono de ${temps(c.ms)} ?`) && oser(async () => { await api("chrono/supprimer", { cle: c.cle }); await relire(); }) }, "Supprimer")));
      }))), el("p", { className: "doux petit", style: "margin-top:14px" }, "Pénalités comprises, dès que le jeu les a enregistrées."));
  },
  mods() {
    const m = v.d.mods, GENRES = [["speciale", "Spéciale"], ["voiture", "Voiture"], ["autre", "Autre"]];
    const fichier = el("input", { type: "file", accept: ".zip,.7z,.rar,.pak,.ucas,.utoc", multiple: true, hidden: true, onchange: (e) => e.target.files.length && importer([...e.target.files]) }), reunir = v.d.installees.some((x) => x.actif);
    const page = v.sous.mods, haut = onglets("mods", [["speciales", "Spéciales"], ["mods", "Mods et profils"], ["livrees", "Livrées"]]);
    if (page === "livrees") return el("div", { className: "plein" }, haut, livrees());
    return el("div", { className: "plein" }, haut,
      el("div", { className: "depot", ondragover: (e) => { e.preventDefault(); e.currentTarget.classList.add("dessus"); }, ondragleave: (e) => e.currentTarget.classList.remove("dessus"), ondrop: (e) => { e.preventDefault(); const f = [...e.dataTransfer.files]; if (f.length) importer(f); } },
        el("h2", {}, v.envoi ? "Import en cours…" : "Ajouter : déposez un zip ou des fichiers ici"), el("p", { className: "doux" }, "Une spéciale ou un rallye exporté par un copain, en zip : le launcher l'installe tout seul. Ou une spéciale ou une voiture d'un autre auteur, en .zip, .7z ou .rar, ou avec ses fichiers .pak, .ucas et .utoc ensemble."), fichier, el("button", { disabled: v.envoi, onclick: () => fichier.click() }, "Choisir les fichiers"), " ", el("button", { onclick: () => oser(() => api("mods/dossier")) }, "Ouvrir le dossier des mods du jeu")),
      page === "speciales" ? gestion() : [el("h2", { style: "margin-top:26px" }, "Mods d'autres auteurs"),
      el("div", { className: "barre" },
        m.length > 0 && reunir && el("button", { disabled: v.etat.occupe || v.etat.ouvert, onclick: () => oser(() => api("mods/reunir")) }, "Réunir les spéciales dans le menu du jeu")),
      m.length > 0 && el("p", { className: "doux petit", style: "margin-bottom:12px" }, "Une spéciale manque dans le menu du jeu après un ajout ou un retrait ? « Réunir les spéciales » remet tout le monde dans la liste."),
      m.length ? el("table", {}, el("thead", {}, el("tr", {}, ["Mod", "Genre", "Taille", ""].map((t) => el("th", {}, t)))), el("tbody", {}, m.map((x) => {
        const g = el("select", { "aria-label": `Genre de ${x.nom}`, onchange: (e) => oser(async () => { await api("mods/genre", { ...cible, genre: e.target.value }); await relire(); }) }, GENRES.map(([a, b]) => el("option", { value: a }, b))), cible = { cle: x.cle, actif: x.actif }; g.value = x.genre;
        const agir = (t, f, d) => el("button", { className: "lien", disabled: d, onclick: () => oser(f) }, t);
        return el("tr", {}, el("td", {}, x.nom, !x.actif && el("div", { className: "doux petit" }, "Désactivé"), (x.alertes || []).map((a) => el("div", { className: "doute petit" }, a))), el("td", {}, g), el("td", { className: "doux" }, x.octets > 1e9 ? `${(x.octets / 1e9).toFixed(1).replace(".", ",")} Go` : `${Math.max(1, Math.round(x.octets / 1e6))} Mo`),
          el("td", { className: "fin" }, agir(x.actif ? "Désactiver" : "Activer", async () => { await api("mods/basculer", cible); await relire(); await apres(x.genre === "speciale"); }, v.etat.ouvert), agir("Exporter", () => exporter(x, cible)),
            !x.actif && agir("Supprimer", async () => { if (!confirm(`Supprimer définitivement « ${x.nom} » ?`)) return; await api("mods/supprimer", cible); await relire(); })));
      }))) : el("p", { className: "doux" }, "Aucun mod d'un autre auteur pour l'instant. Ceux que vous copiez vous-même dans le dossier du jeu apparaissent ici aussi."), profilsMods(), ue4ss()]);
  },
  enligne() {
    const e = v.etat.enligne || {}, adresse = el("input", { type: "text", id: "adresse", value: e.site || "", placeholder: "https://monsite.fr/rallye/" });
    const site = el("section", {}, el("h2", {}, "Le site"), el("div", { className: "barre", style: "flex-wrap:nowrap" }, adresse, el("button", { onclick: () => oser(async () => { await api("enligne/site", { adresse: adresse.value }); v.rallyes = null; v.web = {}; await sonder(); dessiner(); }) }, "Enregistrer")));
    if (!e.site) return el("div", { className: "plein" }, el("h1", {}, "En ligne"), el("p", { className: "doux", style: "margin:10px 0 24px" }, "Partagez vos spéciales et vos chronos avec vos copains, sur votre site. Collez l'adresse d'invitation que vous a envoyée celui qui le tient."), site);
    if (!e.relie) {
      if (e.code) return el("div", { className: "plein" }, el("h1", {}, e.nom || "En ligne"), el("p", { style: "margin-top:20px" }, "Dans la page qui s'est ouverte, connectez-vous avec Steam, puis vérifiez que ce code est le même :"), el("p", { className: "code" }, `${e.code.slice(0, 4)} ${e.code.slice(4)}`), el("button", { onclick: () => oser(() => api("enligne/annuler")) }, "Annuler"));
      return el("div", { className: "plein" }, el("h1", {}, e.nom || "En ligne"), e.erreur && el("p", { className: "doute" }, e.erreur),
        el("div", { className: "steam" }, el("button", { className: "jaune", id: "steam", onclick: () => oser(() => api("enligne/steam")) }, "Se connecter avec Steam"), el("p", { className: "doux" }, "La page de Steam s'ouvre dans votre navigateur. Votre pseudo est celui de Steam ; ni le launcher ni le site ne voient votre mot de passe."), el("p", { className: "doux petit", style: "margin-bottom:34px" }, "Sur un autre PC ou après une réinstallation, reconnectez-vous : vos rallyes et vos chronos envoyés sont sur le site.")), site);
    }
    if (!v.rallyes) { v.rallyes = { chargement: true }; api("enligne/rallyes").then((r) => (v.rallyes = r), (x) => (v.rallyes = { erreur: x.message })).then(() => v.onglet === "enligne" && dessiner()); }
    const l = v.rallyes.rallyes, bloque = v.etat.occupe, miens = [...new Map(v.d.speciales.filter((s) => s.projet).map((s) => [s.projet, s])).values()];
    if (!miens.some((s) => s.id === v.partage)) v.partage = miens[0]?.id;
    const choisi = miens.find((s) => s.id === v.partage), dessus = choisi && (l || []).find((r) => r.cle === choisi.projet), autre = dessus && !dessus.moi;
    // les spéciales du rallye à cocher : tout au départ, puis ce qui a été envoyé la dernière fois
    const mien = !autre && choisi && v.rallyes.miens?.[choisi.projet], specs = mien?.speciales || [], cochees = new Set((v.partSpec[choisi?.projet] ?? mien?.choix ?? specs.map((s) => s.dossier)).filter((d) => specs.some((s) => s.dossier === d && s.jeu))), prises = specs.filter((s) => cochees.has(s.dossier));
    const cocherP = (d, oui) => { oui ? cochees.add(d) : cochees.delete(d); v.partSpec[choisi.projet] = [...cochees]; dessiner(); };
    const mot = dessus ? "Envoyer la mise à jour" : !specs.length || prises.length === specs.length ? "Partager" : prises.length === 1 ? "Partager 1 spéciale" : prises.length ? `Partager ${prises.length} spéciales` : "Partager";
    const choix = el("select", { "aria-label": "Rallye à partager", onchange: (x) => { v.partage = x.target.value; dessiner(); } }, miens.map((s) => el("option", { value: s.id, selected: s.id === v.partage }, s.rallye || s.nom))), auto = el("input", { type: "checkbox", checked: e.envoi, onchange: (x) => oser(() => api("enligne/envoi", { oui: x.target.checked })) });
    return el("div", { className: "plein" }, el("div", { className: "tete", style: "margin-bottom:22px" }, el("div", {}, el("h1", {}, e.nom || "En ligne"), el("p", { className: "doux" }, `Connecté : ${e.pseudo}`)), el("button", { onclick: () => oser(() => api("enligne/ouvrir")) }, "Ouvrir le site")), e.erreur && el("p", { className: "doute", style: "margin-bottom:14px" }, e.erreur),
      miens.length > 0 && l && el("section", {}, el("h2", {}, "Partager un rallye ou des spéciales"), el("div", { className: "barre" }, choix, autre ? el("button", { id: "maversion", disabled: bloque, onclick: () => maVersion(dessus) }, "En faire ma version") : el("button", { id: "partager", disabled: bloque || (specs.length > 0 && !prises.some((s) => s.jeu)), onclick: () => (dessus?.situation !== "maj" || confirm("La version en ligne est plus récente que celle de ce PC. La remplacer quand même ?")) && partager(choix.value, dessus, specs.length ? prises.map((s) => s.dossier) : null) }, mot)),
        specs.length > 1 && el("div", { id: "quelles", role: "group", "aria-label": "Spéciales à partager" }, specs.map((s) => el("label", { className: "coche" }, el("input", { type: "checkbox", checked: cochees.has(s.dossier), disabled: !s.jeu, onchange: (x) => cocherP(s.dossier, x.target.checked) }), s.nom, !s.jeu && el("span", { className: "doux petit" }, "pas encore dans le jeu : installez-la d'abord")))),
        el("p", { className: "doux petit" }, autre ? `Ce rallye est en ligne au nom de ${dessus.pseudo}, seul à pouvoir le modifier. Votre version sera un autre rallye, avec ses propres classements ; ce que vous avez déjà changé ici y sera.` : `${specs.length > 1 ? (dessus ? "Seules les spéciales cochées sont en ligne ; en décocher une la retire du site, pas de chez ceux qui l'ont déjà. " : "Seules les spéciales cochées partent. Vous pourrez en ajouter plus tard. ") : ""}Elles partent prêtes à rouler, environ 60 Mo chacune : vos copains n'ont pas besoin du générateur. Vous seul pourrez modifier ce qui est en ligne.`)),
      el("section", {}, el("h2", {}, "Rallyes à télécharger"), v.rallyes.erreur ? el("p", { className: "doute" }, v.rallyes.erreur) : !l ? el("p", { className: "doux" }, "Chargement…") : !l.length ? el("p", { className: "doux" }, "Aucun rallye en ligne pour l'instant. Partagez le premier.") : el("table", {}, el("tbody", {}, l.map((r) => {
          const maj = r.situation === "maj", la = r.situation !== "absent";
          return el("tr", {}, el("td", { className: "mini" }, trace(r.speciales[0]?.trace, 46, 40)), el("td", {}, r.nom, maj && el("span", { className: "maj" }, "Mise à jour"), el("div", { className: "doux petit" }, `${r.moi ? "Par vous" : `Par ${r.pseudo}`}, ${r.version > 1 ? `version ${r.version}, ` : ""}${jour(r.date)}. ${r.pret ? "" : "Tracé seul : à fabriquer dans le générateur. "}`), el("div", { className: "petit specs" }, [...new Map(r.speciales.map((s) => [s.nom, s])).values()].map((s) => el("span", {}, el("button", { className: "lien", title: "Sa page sur le site", onclick: () => oser(() => api("enligne/ouvrir", { route: s.route })) }, `${s.nom} (${km(s.km)})`), s.note && etoiles(s.note[0])))), maj && r.quoi && el("div", { className: "petit" }, r.quoi), r.origine && el("div", { className: "doux petit" }, `D'après « ${r.origine} »${r.origineDe ? ` de ${r.origineDe}` : ""}`)),
            el("td", { className: "fin" }, !r.moi && el("button", { className: "lien", disabled: bloque, onclick: () => maVersion(r) }, "En faire ma version"), r.situation === "ajour" ? el("span", { className: "doux" }, "À jour") : r.situation === "aremettre" ? el("button", { disabled: bloque || v.etat.ouvert, onclick: () => oser(() => siPret(() => api("enligne/telecharger", { id: r.id, remplacer: true }), { id: r.id })) }, "Remettre dans le jeu") : el("button", { className: maj ? "jaune" : "", disabled: bloque, onclick: () => recevoir(r, la) }, maj ? "Mettre à jour" : la ? "Remplacer le mien" : "Télécharger")));
        })))),
      el("section", {}, el("h2", {}, "Mes chronos"), el("label", { className: "coche" }, auto, "Envoyer mes chronos au site"), el("p", { className: "doux petit", style: "margin-top:6px" }, e.attente && e.envoi ? `${e.attente} en attente d'envoi.` : "Seuls les temps classés, sur une spéciale lancée d'ici, sont envoyés.")),
      site, el("button", { className: "lien", onclick: () => confirm("Se déconnecter du site sur ce PC ? Vos chronos déjà envoyés y restent.") && oser(async () => { await api("enligne/couper"); v.rallyes = null; }) }, "Se déconnecter"));
  },
  rallyes() { return mesRallyes(); },
  championnats() { return championnats(); },
  reglages() {
    const p = v.sous.reglages, tetes = onglets("reglages", [["launcher", "Launcher"], ["affichage", "Affichage du jeu"], ["copies", "Sauvegardes"], ["volant", "Volant et pédales"]]);
    if (p !== "launcher") return el("div", { className: "plein" }, tetes, { affichage, copies, volant }[p]());
    const d = el("input", { type: "text", value: v.etat.jeu || "", placeholder: "D:\\SteamLibrary\\steamapps\\common\\Assetto Corsa Rally" }), j = el("pre", {}, "…");
    api("journal").then((r) => (j.textContent = r.texte || "Rien pour l'instant."), () => {});
    return el("div", { className: "plein" }, tetes, el("section", {}, el("h2", {}, "Dossier du jeu"), el("div", { className: "barre", style: "flex-wrap:nowrap" }, d, el("button", { onclick: () => oser(async () => { await api("reglages/jeu", { dossier: d.value }); await relire(); v.message = "Dossier enregistré."; bandeau(); }) }, "Enregistrer"))),
      el("section", {}, el("h2", {}, "Jeu"), el("button", { disabled: v.etat.occupe || v.etat.ouvert, onclick: () => oser(() => api("jeu")) }, "Ouvrir le jeu normalement, par ses menus")),
      el("section", {}, el("h2", {}, "Mise à jour du launcher"), el("p", { className: "doux petit", style: "margin-bottom:8px" }, `Vous avez la version ${v.etat.version}.`), el("button", { id: "chercher", onclick: () => oser(async () => { const r = await api("launcher/chercher", { bouton: true }); v.message = r.neuve ? "" : "Il n'y a pas de version plus récente. Si elle vient d'être publiée, réessayez dans 5 minutes."; }) }, "Chercher une mise à jour")),
      el("section", { id: "apreparer" }, el("h2", {}, "Préparer ce PC"), el("p", { className: "doux petit", style: "margin-bottom:8px" }, v.etat.pret ? "C'est fait. À refaire seulement si le launcher le demande, après une mise à jour du jeu." : "À faire une seule fois, pour installer les spéciales de vos copains et rouler dessus. Le générateur n'est pas nécessaire."), el("button", { disabled: v.etat.occupe || v.etat.ouvert, onclick: () => preparer() }, "Préparer ce PC")),
      el("section", { id: "projet" }, el("h2", {}, "Le projet sur GitHub"), el("div", { className: "barre" }, [["launcher", "Le launcher"], ["generateur", "Le générateur de spéciales"], ["probleme", "Signaler un problème"]].map(([quoi, t]) => el("button", { onclick: () => oser(() => api("projet", { quoi })) }, t)))),
      el("section", {}, el("h2", {}, "Journal"), j, el("button", { style: "margin-top:10px", onclick: () => navigator.clipboard.writeText(j.textContent) }, "Copier le journal")),
      el("p", { className: "doux petit" }, `ACR Simple Launcher ${v.etat.version}, projet non officiel. Le lancement direct utilise ACR Map Generator (icq4ever). Spéciales du jeu, livrées et résultats : d'après ACR Daily (Ngoc Khanh Nguyen, licence MIT).`));
  },
};
// ---------- les championnats du site ----------
const dateCh = (s) => new Date(s * 1000).toLocaleString("fr-FR", { weekday: "short", day: "numeric", month: "short", hour: "2-digit", minute: "2-digit" });
function championnats() {
  if (!v.ch) { const w = v.ch = { chargement: true }; api("championnats").then((r) => r, (x) => ({ erreur: x.message })).then((r) => { if (v.ch !== w) return; v.ch = r; if (v.onglet === "championnats") dessiner(); }); }
  const l = v.ch.championnats, bloque = v.etat.occupe || v.etat.ouvert, voir = (id) => oser(() => api("enligne/ouvrir", { championnat: id }));
  const permises = (c) => (c.voitures.length ? v.d.voitures.filter((x) => c.voitures.includes(x.id)) : v.d.voitures);
  const uneEtape = (c, m, e) => {
    const s = v.d.speciales.find((x) => x.variantes.some((y) => y.row === e.piste)), voiture = v.voitureCh?.[c.id] ?? (permises(c).some((x) => x.id === v.choix.voiture) ? v.choix.voiture : permises(c)[0]?.id), nom = `${e.nom}${e.variante !== "Complète" ? ` (${e.variante})` : ""}`;
    const rouler = () => { v.choix.row = e.piste; if (voiture) v.choix.voiture = voiture; aller("rouler"); };
    const essai = () => confirm(`Votre essai pour « ${c.nom} »\n\n${nom}, ${nomVoiture(voiture)}\nCiel clair, 10 h, route sèche.\n\nVous n'en avez qu'un. Il est consommé dès que vous vous élancez : recommencer ou quitter, c'est un abandon. Gardez le launcher ouvert.`) && oser(() => siPret(() => api("championnat/essai", { etape: e.id, piste: e.piste, route: e.route, voiture })));
    const etat = e.ms ? [el("b", { className: "ms" }, temps(e.ms)), el("div", { className: "doux petit" }, `${e.place === 1 ? "1er" : `${e.place}e`} sur ${e.pilotes}, ${e.points} point${e.points > 1 ? "s" : ""}`)] : e.essai ? el("span", { className: "doux" }, e.essai === "parti" ? "Essai sans temps" : "Essai fait, il ne compte pas") : el("span", { className: "doux" }, m.finie ? "Pas de temps" : "À faire");
    return el("tr", {}, el("td", {}, nom, el("div", { className: "doux petit" }, `${e.rallye}, ${km(e.km)}`)), el("td", {}, etat), el("td", { className: "fin" },
      !m.ouverte || !c.inscrit || c.exclu ? null : !s ? el("button", { onclick: () => aller("enligne"), disabled: !e.enligne }, e.enligne ? "À télécharger dans « En ligne »" : "Plus en ligne") : c.unique ? [el("button", { className: "lien", onclick: rouler }, "S'entraîner"), !e.essai && el("button", { className: "jaune essai", disabled: bloque || !voiture, onclick: essai }, "Faire mon essai")] : el("button", { onclick: rouler }, "Rouler")));
  };
  return el("div", { className: "plein" }, el("div", { className: "tete", style: "margin-bottom:22px" }, el("div", {}, el("h1", {}, "Championnats"), el("p", { className: "doux" }, "Ils se créent et se gèrent sur le site. Ici, on s'inscrit et on roule.")), el("button", { onclick: () => voir(0) }, "Créer ou gérer sur le site")),
    v.ch.erreur ? el("p", { className: "doute" }, v.ch.erreur) : !l ? el("p", { className: "doux" }, "Chargement…") : !l.length ? el("p", { className: "doux" }, "Aucun championnat ouvert pour l'instant.") : l.map((c) => {
      const p = permises(c), choix = el("select", { "aria-label": "Votre voiture", onchange: (x) => { v.voitureCh = { ...v.voitureCh, [c.id]: x.target.value }; dessiner(); } }, p.map((x) => el("option", { value: x.id, selected: x.id === (v.voitureCh?.[c.id] ?? v.choix.voiture) }, `${x.make} ${x.name}`))), finie = c.manches.every((m) => m.finie);
      return el("section", { className: "championnat" }, el("div", { className: "tete" }, el("div", {}, el("h2", {}, c.nom), el("p", { className: "doux petit" }, `${c.organisateur ? `Par ${c.organisateur}. ` : ""}${c.unique ? "Un seul essai par spéciale" : "Le meilleur temps compte"}. ${c.pilotes} pilote${c.pilotes > 1 ? "s" : ""}.${c.place ? ` Vous êtes ${c.place === 1 ? "1er" : `${c.place}e`} avec ${c.points} point${c.points > 1 ? "s" : ""}.` : ""}`)),
          el("div", { className: "barre" }, c.exclu ? el("span", { className: "doute" }, "Vous en avez été exclu") : !c.inscrit && !finie && el("button", { className: "jaune inscrire", onclick: () => oser(async () => { await api("championnat/inscrire", { id: c.id }); v.ch = null; dessiner(); }) }, "M'inscrire"), el("button", { className: "lien", onclick: () => voir(c.id) }, "Classement"))),
        c.inscrit && !finie && (p.length ? el("label", { className: "barre voiturech" }, c.voitures.length === 1 ? "Voiture imposée" : "Votre voiture", choix) : el("p", { className: "doute" }, "Aucune des voitures permises n'est dans votre jeu.")),
        c.manches.map((m) => [el("h3", {}, m.nom, el("span", { className: "doux petit" }, m.finie ? "  terminée" : m.ouverte ? `  jusqu'au ${dateCh(m.fin)}` : `  à partir du ${dateCh(m.debut)}`)), el("table", {}, el("tbody", {}, m.etapes.map((e) => uneEtape(c, m, e))))]));
    }));
}
// une spéciale d'un autre auteur est arrivée ou partie : le menu du jeu est à refaire
const apres = (speciale) => speciale && v.d.installees.some((x) => x.actif) ? api("mods/reunir") : null;
function gestion() {
  const l = v.d.installees, bloque = v.etat.occupe || v.etat.ouvert, voulu = (x) => v.coches[x.id] ?? x.actif, taille = (o) => o > 1e9 ? `${(o / 1e9).toFixed(1).replace(".", ",")} Go` : `${Math.max(1, Math.round(o / 1e6))} Mo`;
  const change = l.filter((x) => voulu(x) !== x.actif), mettre = change.filter((x) => !x.actif).map((x) => x.id), retirer = change.filter((x) => x.actif).map((x) => x.id), rallyes = [...new Set(l.map((x) => x.rallye))];
  const cocher = (xs, oui) => { for (const x of xs) if (!(oui && x.perdue && !x.actif)) v.coches[x.id] = oui; dessiner(); };
  const exp = v.exporte, exporter = (xs, nom) => oser(async () => { const ids = xs.map((x) => x.id); v.exporte = { ids, nom, octets: (await api("export/taille", { ids })).octets }; dessiner(); $("exporter")?.scrollIntoView({ block: "nearest" }); });
  const creer = (genre) => oser(async () => { const { ids } = exp; v.exporte = null; await api("export/creer", { ids, genre }); dessiner(); });
  const effacer = (xs, quoi) => confirm(`Supprimer ${quoi} de ce PC ? Vos chronos restent. Pour la remettre : le site, son zip, ou le générateur si c'est là que vous l'avez faite.`) && oser(async () => { await api("speciales/supprimer", { ids: xs.map((x) => x.id) }); });
  return el("section", { id: "gestion" }, el("h2", {}, "Vos spéciales"),
    !l.length ? el("p", { className: "doux" }, "Aucune spéciale installée. Importez celle d'un copain, ou prenez-la sur le site.") : [el("p", { className: "doux petit", style: "margin-bottom:8px" }, "Décochez une spéciale pour la retirer du jeu sans la perdre, recochez-la pour la remettre."),
      el("table", {}, el("tbody", {}, rallyes.map((r) => { const xs = l.filter((x) => x.rallye === r), n = xs.filter(voulu).length, tout = el("input", { type: "checkbox", "aria-label": `Tout ${r}`, checked: n > 0, disabled: bloque, onchange: () => cocher(xs, n < xs.length) }); tout.indeterminate = n > 0 && n < xs.length;
        return [el("tr", { className: "groupe" }, el("td", {}, tout), el("td", { colspan: 3 }, r || "Sans rallye"), el("td", { className: "fin" }, xs.length > 1 && xs.every((x) => !x.perdue) && el("button", { className: "lien", disabled: v.etat.occupe, onclick: () => exporter(xs, r) }, "Tout exporter"), xs.length > 1 && el("button", { className: "lien", disabled: bloque, onclick: () => effacer(xs, `les ${xs.length} spéciales de « ${r} »`) }, "Tout supprimer"))),
          xs.map((x) => el("tr", {}, el("td", {}, el("input", { type: "checkbox", "aria-label": x.nom, checked: voulu(x), disabled: bloque || (x.perdue && !x.actif), onchange: (e) => cocher([x], e.target.checked) })), el("td", { className: "mini" }, trace(x.trace, 46, 40)), el("td", {}, x.nom, el("div", { className: "doux petit" }, km(x.km), !x.actif && ", retirée du jeu"), x.perdue && el("div", { className: "doute petit" }, x.actif ? "Elle n'est plus dans le générateur : retirez-la, sinon plus rien ne s'installe." : "Elle n'est plus dans le générateur : elle ne peut pas être remise.")), el("td", { className: "doux" }, taille(x.octets)), el("td", { className: "fin" }, !x.perdue && el("button", { className: "lien", disabled: v.etat.occupe, onclick: () => exporter([x], x.nom) }, "Exporter"), el("button", { className: "lien", disabled: bloque, onclick: () => effacer([x], `« ${x.nom} »`) }, "Supprimer"))))]; }))),
      change.length > 0 && el("div", { className: "annonce" }, el("span", {}, [mettre.length && `${mettre.length} à remettre`, retirer.length && `${retirer.length} à retirer`].filter(Boolean).join(", ")), el("span", {}, el("button", { className: "lien", onclick: () => { v.coches = {}; dessiner(); } }, "Annuler"), " ", el("button", { id: "appliquer", className: "jaune", disabled: bloque, onclick: () => oser(async () => { await api("speciales/changer", { mettre, retirer }); }) }, "Appliquer")))],
    exp && el("div", { id: "exporter" }, el("h3", {}, `Exporter « ${exp.nom} »`),
      el("div", {}, el("button", { className: "jaune", disabled: v.etat.occupe, onclick: () => creer("pret") }, "Prêt à rouler"), el("p", { className: "doux petit" }, `Votre copain dépose le zip dans son launcher et roule, sans rien retélécharger. Fichier lourd : ${taille(exp.octets)} au plus.`)),
      el("div", {}, el("button", { disabled: v.etat.occupe, onclick: () => creer("leger") }, "Tracé seul"), el("p", { className: "doux petit" }, "Tout petit fichier, pour modifier la spéciale : le générateur devra la refabriquer.")),
      el("button", { className: "lien", onclick: () => { v.exporte = null; dessiner(); } }, "Annuler")),
    el("button", { style: "margin-top:12px", onclick: generateur }, "Tracer une nouvelle spéciale"),
    v.d.dehors.length > 0 && [el("h3", {}, "Dans le générateur, pas encore dans le jeu"), el("table", {}, el("tbody", {}, v.d.dehors.map((p) => el("tr", {}, el("td", {}, p.nom, el("div", { className: "doux petit" }, p.speciales.join(", "))), el("td", { className: "fin" }, el("button", { className: "lien", disabled: v.etat.occupe, onclick: () => oser(() => api("export/creer", { projet: p.projet, genre: "leger" })) }, "Exporter le tracé"), el("button", { onclick: () => oser(() => api("projet/ouvrir", { projet: p.projet })) }, "Ouvrir dans le générateur"))))))]);
}
const CHRONOS = [["temps", "Tous les temps"], ["stats", "Statistiques"], ["jeu", "Résultats du jeu"]];
const nomSpeciale = (row) => { const s = v.d.speciales.find((x) => x.variantes.some((y) => y.row === row)); return s ? s.nom : row; };
/** Un contenu demandé au launcher, dessiné quand il arrive */
function arrive(quoi, faire) { const b = el("div", {}, el("p", { className: "doux" }, "Chargement…")); api(quoi).then((r) => b.replaceChildren(...[faire(r)].flat(9).filter(Boolean)), (x) => b.replaceChildren(el("p", { className: "doute" }, x.message))); return b; }
const refaire = (f) => oser(async () => { await f(); dessiner(); });
function resultats() {
  const MODES = { DefaultRally: "Rallye", DefaultSingleStage: "Spéciale seule", DefaultOnlineSingleStage: "En ligne", DefaultFreePractice: "Entraînement", DefaultTimeAttack: "Contre la montre", AcrmgStage: "Ouvert par le launcher" };
  return el("div", { className: "plein" }, onglets("chronos", CHRONOS), el("p", { className: "doux petit", style: "margin-bottom:12px" }, "Les temps que le jeu a gardés lui-même, avec ses pénalités. Seulement lus, jamais modifiés."),
    arrive("resultats", ({ resultats: l }) => l.length ? el("table", {}, el("thead", {}, el("tr", {}, ["Total", "Spéciale", "Voiture", "Mode", "Date"].map((t) => el("th", {}, t)))), el("tbody", {}, l.map((x) => el("tr", {}, el("td", {}, el("span", { className: "ms" }, temps(x.ms + x.penalite)), x.penalite > 0 && el("div", { className: "doute petit" }, `dont ${(x.penalite / 1000).toFixed(1).replace(".", ",")} s de pénalité`)), el("td", {}, nomSpeciale(x.row)), el("td", {}, nomVoiture(x.voiture)), el("td", { className: "doux" }, MODES[x.mode]), el("td", { className: "doux" }, jour(x.date)))))) : el("p", { className: "doux" }, "Le jeu n'a pas encore gardé de résultat, ou sa sauvegarde a changé de forme.")));
}
// ---------- mes rallyes ----------
function mesRallyes() {
  if (v.neufR) return composer(); const l = v.d.rallyes, bloque = v.etat.occupe || v.etat.ouvert;
  return el("div", { className: "plein" }, el("div", { className: "tete", style: "margin-bottom:18px" }, el("div", {}, el("h1", {}, "Mes rallyes"), el("p", { className: "doux" }, "Plusieurs spéciales à la suite, les temps s'additionnent. Le premier temps de chaque spéciale compte.")), el("button", { className: "jaune", onclick: () => { v.neufR = { nom: "", voiture: v.choix.voiture, etapes: [] }; dessiner(); } }, "Nouveau rallye")),
    !l.length && el("p", { className: "doux" }, "Aucun rallye pour l'instant."), l.map((r) => {
      const faits = r.etapes.map((_, i) => v.d.chronos.filter((c) => c.manche === `${r.id}:${i}` && !c.doute).sort((a, b) => a.date.localeCompare(b.date))[0]), suite = faits.findIndex((x) => !x), total = faits.reduce((a, x) => a + (x ? x.ms : 0), 0);
      return el("section", { className: "rallye" }, el("div", { className: "tete" }, el("div", {}, el("h2", {}, r.nom), el("p", { className: "doux petit" }, `${nomVoiture(r.voiture)}, ${r.etapes.length} spéciale${r.etapes.length > 1 ? "s" : ""}, ${Math.round(r.etapes.reduce((a, x) => a + x.km, 0))} km`)), total > 0 && el("div", { className: "fin" }, el("div", { className: "ms" }, temps(total)), el("div", { className: "doux petit" }, suite < 0 ? "Terminé" : `Après ${faits.filter(Boolean).length} sur ${r.etapes.length}`))),
        el("table", {}, el("tbody", {}, r.etapes.map((x, i) => el("tr", {}, el("td", { className: "n" }, `ES${i + 1}`), el("td", {}, x.nom, el("div", { className: "doux petit" }, `${METEOS.find((m) => m[0] === x.meteo)?.[1]}, ${Math.floor(x.heure)} h`)), el("td", { className: "fin" }, faits[i] ? el("span", { className: "ms" }, temps(faits[i].ms)) : i === suite ? el("button", { className: "jaune", disabled: bloque, onclick: () => oser(() => siPret(() => api("rouler", { ...x, voiture: r.voiture, manche: `${r.id}:${i}` }))) }, "Rouler") : ""))))),
        el("button", { className: "lien", onclick: () => confirm(`Supprimer le rallye « ${r.nom} » ? Ses chronos restent.`) && oser(async () => { await api("rallye/supprimer", { id: r.id }); await relire(); }) }, "Supprimer"));
    }));
}
function composer() {
  const n = v.neufR, l = v.d.speciales, x = n.choix || (n.choix = { row: v.choix.row, meteo: "clear", heure: 10, humidite: 0 }), s = l.find((y) => y.variantes.some((z) => z.row === x.row)) || l[0], redire = (f) => (e) => { f(e.target.value); dessiner(); };
  const sel = (val, opts, f, aide) => { const q = el("select", { "aria-label": aide, onchange: redire(f) }, opts); q.value = val; return q; };
  const options = [...new Set(l.map((y) => y.rallye))].map((r) => el("optgroup", { label: r || "Sans rallye" }, l.filter((y) => y.rallye === r).flatMap((y) => y.variantes.map((z) => el("option", { value: z.row }, `${y.nom}${z.nom !== "Complète" ? ` (${z.nom})` : ""}, ${longueur(y, z.km)}`)))));
  return el("div", { className: "plein" }, el("h1", {}, "Nouveau rallye"), el("div", { className: "reglages" }, el("label", {}, "Son nom", el("input", { type: "text", id: "nomR", maxlength: 60, value: n.nom, oninput: (e) => (n.nom = e.target.value) })), el("label", {}, "Voiture", sel(n.voiture, listeVoitures(), (y) => (n.voiture = y), "Voiture du rallye"))),
    el("h2", { style: "margin-top:20px" }, "Ses spéciales"), n.etapes.length ? el("table", {}, el("tbody", {}, n.etapes.map((y, i) => el("tr", {}, el("td", { className: "n" }, `ES${i + 1}`), el("td", {}, y.nom, el("div", { className: "doux petit" }, `${METEOS.find((m) => m[0] === y.meteo)[1]}, ${y.heure} h`)), el("td", { className: "fin" }, i > 0 && el("button", { className: "lien", onclick: () => { n.etapes.splice(i - 1, 0, n.etapes.splice(i, 1)[0]); dessiner(); } }, "Monter"), el("button", { className: "lien", onclick: () => { n.etapes.splice(i, 1); dessiner(); } }, "Enlever")))))) : el("p", { className: "doux" }, "Ajoutez une première spéciale."),
    el("div", { className: "ajout" }, el("label", {}, "Spéciale", sel(x.row, options, (y) => { x.row = y; x.meteo = "clear"; }, "Spéciale à ajouter")), el("label", {}, "Météo", sel(x.meteo, meteosDe(s).map(([k, t]) => el("option", { value: k }, t)), (y) => (x.meteo = y), "Météo de la spéciale")), el("label", {}, "Heure", sel(String(x.heure), Array.from({ length: 24 }, (_, h) => el("option", { value: String(h) }, `${h} h`)), (y) => (x.heure = +y), "Heure de la spéciale")),
      el("button", { id: "ajouterES", disabled: n.etapes.length >= 30, onclick: () => { const z = s.variantes.find((q) => q.row === x.row) || s.variantes[0]; n.etapes.push({ row: z.row, nom: `${s.nom}${z.nom !== "Complète" ? ` (${z.nom})` : ""}`, km: z.km, meteo: x.meteo, heure: x.heure, humidite: ["lightRain", "heavyRain", "storm"].includes(x.meteo) ? 0.6 : 0 }); dessiner(); } }, "Ajouter")),
    el("div", { className: "barre", style: "margin-top:24px" }, el("button", { className: "jaune", id: "creerR", disabled: !n.etapes.length, onclick: () => oser(async () => { await api("rallye/garder", n); v.neufR = null; await relire(); }) }, "Enregistrer le rallye"), el("button", { onclick: () => { v.neufR = null; dessiner(); } }, "Annuler")));
}
// ---------- mods : profils et UE4SS ----------
function profilsMods() {
  const bloque = v.etat.occupe || v.etat.ouvert;
  return el("section", { style: "margin-top:30px" }, el("h2", {}, "Profils"), el("p", { className: "doux petit", style: "margin-bottom:10px" }, "Un profil retient quels mods sont activés, pour y revenir d'un clic."),
    v.d.profils.length > 0 && el("table", {}, el("tbody", {}, v.d.profils.map((n) => el("tr", {}, el("td", {}, n), el("td", { className: "fin" }, el("button", { className: "lien", onclick: () => confirm(`Supprimer le profil « ${n} » ? Les mods restent.`) && refaire(async () => { await api("profil/supprimer", { nom: n }); await relire(); }) }, "Supprimer"), el("button", { disabled: bloque, onclick: () => oser(async () => { const r = await api("profil/mettre", { nom: n }); await relire(); if (r.speciale) await apres(true); v.message = `Profil « ${n} » : ${r.change ? `${r.change} mod${r.change > 1 ? "s" : ""} changé${r.change > 1 ? "s" : ""}` : "déjà en place"}.${r.perdus ? ` ${r.perdus} de ses mods ne sont plus sur ce PC.` : ""}`; }) }, "Mettre")))))),
    v.d.mods.length > 0 && el("button", { style: "margin-top:10px", onclick: () => { const n = prompt("Nom du profil, avec les mods activés en ce moment :", ""); if (n) refaire(async () => { await api("profil/garder", { nom: n }); await relire(); }); } }, "Enregistrer les mods actuels"));
}
const ue4ss = () => v.d.ue4ss.length > 0 && el("section", { style: "margin-top:30px" }, el("h2", {}, "Mods UE4SS"), v.d.ue4ss.map((x) => el("label", { className: "coche" }, el("input", { type: "checkbox", checked: x.actif, disabled: v.etat.ouvert, onchange: () => oser(async () => { try { await api("ue4ss/basculer", { nom: x.nom }); } finally { await relire(); } }) }), x.nom)));
// ---------- livrées ----------
function livrees() {
  const voiture = v.voitureL || v.choix.voiture, sel = el("select", { "aria-label": "Voiture de la livrée", onchange: (e) => { v.voitureL = e.target.value; } }, listeVoitures()); sel.value = voiture;
  const fichier = el("input", { type: "file", accept: ".zip,.7z,.rar", hidden: true, onchange: (e) => { const f = e.target.files[0]; if (f) oser(async () => { const r = await api("livree/importer", f, { "X-Nom": encodeURIComponent(f.name), "X-Voiture": encodeURIComponent(sel.value) }); dessiner(); v.message = `${r.nombre} livrée${r.nombre > 1 ? "s ajoutées" : " ajoutée"}. Le jeu les lit à son démarrage.`; }); } });
  return [el("section", {}, el("h2", {}, "Ajouter une livrée"), el("div", { className: "barre" }, sel, fichier, el("button", { onclick: () => fichier.click() }, "Choisir l'archive")), el("p", { className: "doux petit" }, "Un .zip, un .7z ou un .rar, pour la voiture choisie. Le jeu prend 25 livrées par voiture.")),
    arrive("livrees", ({ livrees: l }) => !l.length ? el("p", { className: "doux" }, "Aucune livrée ajoutée pour l'instant.") : [...new Set(l.map((x) => x.voiture))].map((c) => el("section", {}, el("h2", {}, nomVoiture(c)), el("div", { className: "grille" }, l.filter((x) => x.voiture === c).map((x) => {
      const cible = { voiture: x.voiture, dossier: x.dossier }, im = el("img", { alt: "" }); if (x.image) api("livree/image", cible).then((b) => { im.src = URL.createObjectURL(b); im.onload = () => URL.revokeObjectURL(im.src); }, () => im.remove());
      return el("div", { className: `livree${x.actif ? "" : " eteinte"}` }, x.image && im, el("b", {}, x.nom), el("div", {}, el("button", { className: "lien", disabled: v.etat.ouvert, onclick: () => refaire(() => api("livree/basculer", cible)) }, x.actif ? "Désactiver" : "Activer"), el("button", { className: "lien", disabled: v.etat.ouvert, onclick: () => confirm(`Supprimer la livrée « ${x.nom} » ?`) && refaire(() => api("livree/supprimer", cible)) }, "Supprimer")));
    })))))];
}
// ---------- réglages : affichage, sauvegardes, volant ----------
function affichage() {
  const Q = ["Bas", "Moyen", "Élevé", "Très élevé", "Maximum"], NOMS = { vue: "Distance d'affichage", ombres: "Ombres", lumiere: "Éclairage", reflets: "Reflets", textures: "Textures", vegetation: "Végétation", effets: "Effets d'image", particules: "Fumée et poussière", matieres: "Matières", lissage: "Lissage des contours" };
  return arrive("affichage", (a) => {
    if (!Object.keys(a).length) return el("p", { className: "doux" }, "Ouvrez le jeu une première fois : ses réglages apparaîtront ici.");
    const b = {}, nombre = (k, t) => a[k] != null && el("label", {}, t, el("input", { type: "number", value: a[k], onchange: (e) => (b[k] = +e.target.value) })), choix = (k, t, l) => { if (a[k] == null) return null; const q = el("select", { onchange: (e) => (b[k] = +e.target.value) }, l.map((x, i) => el("option", { value: i }, x)), a[k] >= l.length && el("option", { value: a[k] }, String(a[k]))); q.value = a[k]; return el("label", {}, t, q); };
    return [el("div", { className: "reglages" }, nombre("largeur", "Largeur de l'image"), nombre("hauteur", "Hauteur de l'image"), choix("fenetre", "Fenêtre", ["Plein écran", "Plein écran fenêtré", "Fenêtre"]), nombre("images", "Images par seconde au plus (0 : sans limite)")),
      a.vsync != null && el("label", { className: "coche" }, el("input", { type: "checkbox", checked: a.vsync, onchange: (e) => (b.vsync = e.target.checked) }), "Synchronisation verticale"), el("h2", { style: "margin-top:22px" }, "Qualité"), el("div", { className: "reglages trois" }, Object.entries(NOMS).map(([k, t]) => choix(k, t, Q))),
      el("button", { className: "jaune", id: "regler", disabled: v.etat.ouvert, onclick: () => oser(async () => { await api("affichage/regler", b); v.message = "Enregistré : le jeu le prendra à son prochain démarrage."; }) }, "Enregistrer"), el("p", { className: "doux petit", style: "margin-top:10px" }, "Jeu fermé. Une copie du fichier d'avant est gardée.")];
  });
}
function copies() {
  const date = (n) => { const [j, h] = n.split("_"); return `${jour(j)}, ${h.slice(0, 5).replace("-", " h ")}`; };
  return arrive("sauvegardes", (d) => [el("section", {}, el("h2", {}, "Progression du jeu"), el("p", { className: "doux petit", style: "margin-bottom:10px" }, "Une copie est faite chaque jour où vous roulez depuis le launcher ; les dix dernières sont gardées. Steam peut remettre sa propre version en ligne après une restauration."), el("button", { id: "copier", onclick: () => refaire(() => api("sauvegarde/faire")) }, "Copier maintenant"),
      d.copies.length > 0 && el("table", { style: "margin-top:12px" }, el("tbody", {}, d.copies.map((x) => el("tr", {}, el("td", {}, date(x.nom), el("div", { className: "doux petit" }, x.nom.endsWith("_auto") ? "Automatique" : x.nom.endsWith("_avant") ? "Avant une restauration" : "Faite par vous")), el("td", { className: "fin" }, el("button", { className: "lien", onclick: () => confirm("Supprimer cette copie ?") && refaire(() => api("sauvegarde/supprimer", { nom: x.nom })) }, "Supprimer"), el("button", { disabled: v.etat.ouvert, onclick: () => confirm(`Remettre la progression du ${date(x.nom)} ? Celle de maintenant sera copiée avant.`) && refaire(() => api("sauvegarde/remettre", { nom: x.nom })) }, "Remettre"))))))),
    el("section", {}, el("h2", {}, "Commandes"), el("p", { className: "doux petit", style: "margin-bottom:10px" }, "Gardez vos réglages de volant ou de manette sous un nom, pour en changer d'un clic."), d.commandes.length > 0 && el("table", {}, el("tbody", {}, d.commandes.map((n) => el("tr", {}, el("td", {}, n), el("td", { className: "fin" }, el("button", { className: "lien", onclick: () => confirm(`Supprimer « ${n} » ?`) && refaire(() => api("commandes/supprimer", { nom: n })) }, "Supprimer"), el("button", { disabled: v.etat.ouvert, onclick: () => refaire(async () => { await api("commandes/mettre", { nom: n }); v.message = `Commandes « ${n} » en place.`; }) }, "Mettre")))))),
      el("button", { style: "margin-top:10px", disabled: !d.possible, onclick: () => { const n = prompt("Nom de ces commandes :", ""); if (n) refaire(() => api("commandes/garder", { nom: n })); } }, "Enregistrer les commandes actuelles"))]);
}
function volant() {
  const b = el("div", { id: "volant" }), vus = new Map();
  const tour = () => {
    if (!b.isConnected) return; const l = [...navigator.getGamepads()].filter(Boolean);
    if (!l.length) { if (!b.dataset.vide) { b.dataset.vide = "1"; vus.clear(); b.replaceChildren(el("p", { className: "doux" }, "Appuyez sur un bouton de votre volant, de vos pédales ou de votre manette.")); } }
    else {
      if (b.dataset.vide) { delete b.dataset.vide; b.replaceChildren(); }
      for (const g of l) {
        let x = vus.get(g.index); if (!x || x.id !== g.id) { x?.boite.remove(); const axes = g.axes.map(() => el("i", {})), bout = g.buttons.map((_, i) => el("span", {}, String(i + 1))); x = { id: g.id, axes, bout, boite: el("section", {}, el("h2", {}, g.id.replace(/\s*\((?:STANDARD GAMEPAD )?Vendor.*$/i, "")), axes.map((a, i) => el("div", { className: "axe" }, el("small", {}, `Axe ${i + 1}`), el("div", {}, a))), el("div", { className: "boutons" }, bout)) }; vus.set(g.index, x); b.append(x.boite); }
        g.axes.forEach((a, i) => { x.axes[i].style.left = `${Math.max(0, Math.min(100, (a + 1) * 50))}%`; }); g.buttons.forEach((q, i) => x.bout[i].classList.toggle("oui", q.pressed || q.value > 0.5));
      }
    }
    requestAnimationFrame(tour);
  };
  setTimeout(tour); return b;
}
function statistiques(l) {
  const bons = l.filter((c) => !c.doute), somme = (x, f) => x.reduce((a, c) => a + f(c), 0), voitures = new Map(), groupes = new Map();
  for (const c of bons) { voitures.set(titreVo(c), (voitures.get(titreVo(c)) || 0) + (c.metres || 0)); const k = `${cleSp(c)}|${cleVo(c)}`; groupes.set(k, [...(groupes.get(k) || []), c]); }
  const duree = somme(bons, (c) => c.ms), aimee = [...voitures].sort((a, b) => b[1] - a[1])[0], g = [...groupes.values()].map((x) => x.sort((a, b) => a.date.localeCompare(b.date))).sort((a, b) => b.length - a.length);
  const records = somme(g, (x) => x.filter((c, i) => i > 0 && c.ms < Math.min(...x.slice(0, i).map((y) => y.ms))).length), chiffre = (t, n, mot) => el("div", {}, el("dt", {}, t), el("dd", { className: mot ? "mot" : "" }, n));
  return [el("dl", { className: "chiffres" }, chiffre("Kilomètres chronométrés", Math.round(somme(bons, (c) => c.metres || 0) / 1000).toLocaleString("fr-FR")), chiffre("Temps au volant", `${Math.floor(duree / 3600000)} h ${String(Math.floor(duree / 60000) % 60).padStart(2, "0")}`), chiffre("Records améliorés", String(records)), chiffre("Voiture préférée", aimee?.[0] || "", true)),
    el("h2", {}, "Progression"), el("table", {}, el("tbody", {}, g.map((x) => { const ms = x.map((c) => c.ms), m = Math.min(...ms); return el("tr", {}, el("td", {}, titreSp(x[0]), el("div", { className: "doux petit" }, titreVo(x[0]))), el("td", {}, courbe(ms)), el("td", { className: "doux" }, `${ms.length} temps`, m < ms[0] && el("div", { className: "petit" }, `${((ms[0] - m) / 1000).toFixed(3).replace(".", ",")} s gagnées depuis le premier`)), el("td", { className: "fin" }, el("span", { className: "ms" }, temps(m)))); }))),
    el("p", { className: "doux petit", style: "margin-top:14px" }, "Sur ce PC, arrivées classées seulement. Vos statistiques en ligne sont sur le site, en cliquant sur votre pseudo.")];
}
const REMPLACE = "L'ancienne version de ce PC, avec ce que vous y auriez changé, sera gardée dans « Anciens rallyes ».";
const partager = (id, dessus, speciales) => { const quoi = dessus ? prompt("Qu'est-ce qui a changé ? Vos copains le verront avec la mise à jour. (facultatif)", "") : ""; if (quoi != null) return oser(async () => { await api("enligne/partager", { id, quoi, speciales }); v.rallyes = null; v.partSpec = {}; }); };
const etoiles = (n) => el("span", { className: "etoiles", "aria-label": `${String(n).replace(".", ",")} sur 5` }, "★".repeat(Math.round(n)), el("i", {}, "★".repeat(5 - Math.round(n))));
// ce PC n'a pas encore ce qu'il faut pour mettre une spéciale dans le jeu : on le prépare une fois, puis on reprend
async function siPret(faire, suite) { try { return await faire(); } catch (e) { if (!e.preparer) throw e; preparer(suite, e.message); } }
function preparer(suite = null, pourquoi = "") {
  const d = $("prepa"), vieux = v.etat.outilsVieux, neuf = !v.etat.appli || vieux, oui = el("input", { type: "checkbox", onchange: () => (go.disabled = !oui.checked) });
  const go = el("button", { className: "jaune", id: "preparer", disabled: neuf, onclick: () => { d.close(); oser(() => api("preparer", { accord: neuf ? oui.checked : false, suite })); } }, "Préparer ce PC");
  d.replaceChildren(el("h2", {}, "Préparer ce PC"), el("p", {}, pourquoi || "À faire une seule fois, pour mettre des spéciales dans le jeu."),
    el("ul", {}, neuf && el("li", {}, `Le launcher télécharge (137 Mo) et installe les outils gratuits d'ACR Map Generator. Vous n'aurez pas à l'ouvrir.${vieux ? " Vos spéciales, vos chronos et vos réglages ne bougent pas." : ""}`), el("li", {}, "Le jeu s'ouvre puis se ferme tout seul : n'y touchez pas. Steam doit être ouvert."), el("li", {}, "Quelques fichiers sont préparés sur le disque du jeu. Il faut environ 10 Go libres et plusieurs minutes.")),
    neuf && el("p", { className: "petit" }, el("button", { className: "lien", onclick: () => api("projet", { quoi: "conditions" }) }, "Lire les conditions d'ACR Map Generator")), neuf && el("label", { className: "coche" }, oui, "J'accepte ces conditions"),
    el("div", { className: "barre", style: "margin-top:18px" }, go, el("button", { onclick: () => d.close() }, "Plus tard")));
  d.showModal();
}
const recevoir = (r, la) => (!la || confirm(`${v.etat.enligne.majs.some((m) => m.id === r.id) ? "Mettre à jour" : "Remplacer votre rallye par"} « ${r.nom} » ? ${REMPLACE}`)) && oser(() => siPret(() => api("enligne/telecharger", { id: r.id, remplacer: !!la }), { id: r.id }));
const maVersion = (r) => { const n = prompt(`Le nom de votre version de « ${r.nom} », dans le menu du jeu :`, `${r.nom} ${v.etat.enligne.pseudo}`); if (n) oser(() => api("enligne/maversion", { id: r.id, nom: n })); };
const remarques = (c) => [c.doute && el("div", { className: "doute petit" }, `Non classé : ${c.doute}`), c.remises > 0 && el("div", { className: "doux petit" }, c.remises > 1 ? `${c.remises} remises en piste` : "1 remise en piste"), c.enligne > 0 && el("div", { className: "doux petit" }, "Envoyé au site"), c.refus && el("div", { className: "doute petit" }, `Pas envoyé : ${c.refus}`)];
function cote(va, c) {
  const ici = v.d.chronos.filter((x) => x.row === va.row), version = speciale().version;
  // une route modifiée depuis (bosse aplanie, tracé) : les anciens temps restent dans Chronos
  const local = classement(ici.filter((x) => (x.version || null) === (version || null) && (v.classe === "toutes" || x.voiture === c.voiture)));
  let l = local, attente = "", note = "";
  if (v.ou === "web" && v.etat.enligne?.relie) {
    const w = v.web[va.row]; l = [];
    if (!w) { attente = "Chargement…"; v.web[va.row] = { attente }; api("enligne/classement", { row: va.row }).then((r) => (v.web[va.row] = r), (x) => (v.web[va.row] = { attente: x.message })).then(() => v.onglet === "rouler" && dessiner()); }
    else if (w.attente) attente = w.attente;
    else note = w.officielle ? "" : "Votre route n'est pas la version actuelle de l'auteur : ses temps sont à part.", l = w.temps.filter((x) => v.classe === "toutes" || x.voiture === c.voiture).map((x) => ({ ...x, pilote: x.pseudo }));
  }
  const moi = ici.filter((x) => (x.version || null) === (version || null) && !x.doute && x.passages && (v.classe === "toutes" || x.voiture === c.voiture)).sort((a, b) => a.ms - b.ms)[0];
  return el("div", { className: "cote" }, el("h2", {}, "Meilleurs temps"), v.etat.enligne?.relie && el("div", { className: "pilules" }, [["ici", "Sur ce PC"], ["web", "En ligne"]].map(([k, t]) => el("button", { "aria-pressed": String(v.ou === k), onclick: () => { v.ou = k; v.web = {}; dessiner(); } }, t))), el("div", { className: "pilules" }, [["toutes", "Toutes les voitures"], ["une", "Cette voiture"]].map(([k, t]) => el("button", { "aria-pressed": String(v.classe === k), onclick: () => { v.classe = k; dessiner(); } }, t))),
    note && el("p", { className: "doute petit" }, note), l.length ? el("table", {}, el("tbody", {}, l.map((x, i) => el("tr", { className: i ? "" : "un" }, el("td", { className: "n" }, String(i + 1)), el("td", {}, titreVo(x), el("div", { className: "doux petit" }, `${x.pilote ? x.pilote + ", " : ""}${jour(x.date)}`)), el("td", { className: "fin" }, el("span", { className: "ms" }, temps(x.ms)), i > 0 && el("div", { className: "doux petit" }, ecart(x.ms - l[0].ms)), moi && x.passages && x.ms !== moi.ms && el("button", { className: "lien", onclick: () => comparer(moi, x) }, "Comparer")))))) : el("p", { className: "doux" }, attente || (v.classe === "une" && ici.length ? "Pas encore de temps avec cette voiture." : "Pas encore de temps ici. À vous d'ouvrir la route.")));
}

/** Le jeu tourne : le chrono en grand, lisible sur un second écran */
function direct() {
  const d = $("direct"); if (!d) return; const e = v.etat, x = $("ecart");
  $("etatjeu").textContent = e.direct ? e.session?.speciale || "Chrono en cours" : "En attente du départ"; d.textContent = e.direct ? temps(+e.direct).slice(0, -2) : "0:00.0";
  x.textContent = e.direct && e.ecart != null ? `${signe(e.ecart).slice(0, -2)} s sur votre record` : ""; x.className = e.ecart > 0 ? "perd" : "gagne";
}

// ---------- agir ----------
async function oser(f) { v.message = ""; try { await f(); await sonder(); } catch (e) { v.message = "!" + e.message; } bandeau(); }
async function importer(l) {
  const zip = l.find((f) => /\.(zip|7z|rar)$/i.test(f.name)), bons = l.filter((f) => /\.(pak|ucas|utoc)$/i.test(f.name));
  if (zip ? l.length > 1 : !bons.length) { v.message = zip ? "!Une seule archive à la fois." : "!Il faut un .zip, un .7z, un .rar, ou des fichiers .pak, .ucas et .utoc."; return bandeau(); }
  v.envoi = true; dessiner();
  await oser(async () => {
    let r;
    if (zip) r = await api("mods/importer", zip, { "X-Nom": encodeURIComponent(zip.name) });
    else {
      const lot = [...crypto.getRandomValues(new Uint8Array(12))].map((x) => x.toString(16).padStart(2, "0")).join("");
      for (const f of bons) await api("mods/depot", f, { "X-Nom": encodeURIComponent(f.name), "X-Lot": lot });
      r = await api("mods/fichiers", { lot, nom: bons[0].name.replace(/\.[^.]+$/, "").replace(/(_\d+)?_P$/, "") });
    }
    await relire();
    if (r.genre === "rallye") {
      if (r.deja.length && !confirm(`Vous avez déjà ${r.deja.join(", ")} dans ce rallye. Remplacer par ce que contient le zip ? L'ancien sera gardé dans « Anciens rallyes ».`)) return void (await api("rallye/oublier", { fichier: r.fichier }));
      return void (await siPret(() => api("rallye/importer", { fichier: r.fichier }), { fichier: r.fichier }));
    }
    v.message = `« ${r.nom} » est ajouté.`;
    if (r.genre !== "rallye" && r.speciale) await apres(true);
  });
  v.envoi = false; dessiner(); bandeau();
}
async function exporter(x, cible) { const b = await api("mods/exporter", cible), a = el("a", { href: URL.createObjectURL(b), download: `${x.nom}.zip` }); a.click(); setTimeout(() => URL.revokeObjectURL(a.href), 60000); }
async function neuve() {
  v.message = ""; try { await api("launcher/maj"); } catch (e) { v.message = "!" + e.message; } bandeau();
}
function aller(o) { v.onglet = o; if (o === "championnats") v.ch = null; v.message = ""; dessiner(); bandeau(); }
function bandeau() {
  const e = v.etat, m = v.message || (e.erreur ? "!" + e.erreur : "") || (e.occupe ? e.etape : "") || (e.ouvert && e.direct && v.onglet !== "rouler" ? `Chrono en cours : ${temps(+e.direct)}${e.ecart == null ? "" : ` (${signe(e.ecart).slice(0, -2)} s sur votre record)`}` : "") || e.avis || (v.d.speciales.length ? (e.problemes || [])[0] : "") || "";
  if (e.avis === "MAJ") { v.parti = true; $("bandeau").hidden = false; $("bandeau").className = ""; $("bandeau").textContent = "Le launcher se met à jour et se rouvre tout seul. Vous pouvez fermer cette fenêtre."; setTimeout(() => window.close(), 3000); return; }
  $("neuve").hidden = !e.neuve || e.ouvert; if (e.neuve) $("neuve").replaceChildren(el("span", {}, `Launcher ${e.neuve.version} disponible.${e.neuve.quoi ? ` ${e.neuve.quoi}` : ""}`), el("button", { id: "maj-launcher", className: "jaune", disabled: e.occupe, onclick: neuve }, "Mettre à jour"));
  direct(); const b = $("bandeau"); b.hidden = !m; b.textContent = m.replace(/^!/, ""); b.className = m[0] === "!" ? "erreur" : "";
}
const ICONES = { // tracées pour ce launcher, sur une grille de 24
  rouler: ["M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18", "M12 10a2 2 0 1 0 0 4a2 2 0 0 0 0-4", "M3.5 10.5h6.7M13.8 10.5h6.7M12 14v7"], rallyes: ["M6 21V4", "M6 5h12l-3 4l3 4H6"], chronos: ["M12 6a7.5 7.5 0 1 0 0 15a7.5 7.5 0 0 0 0-15", "M12 9.5v4.2l2.6 1.7M9.5 2.5h5M12 2.5V6"],
  championnats: ["M8 4h8v5a4 4 0 0 1-8 0z", "M8 5H4.5c0 3.5 1.2 5 3.7 5.2M16 5h3.5c0 3.5-1.2 5-3.7 5.2M12 13v4M8.5 20.5h7M10 17h4v3.5h-4z"], enligne: ["M12 3a9 9 0 1 0 0 18a9 9 0 0 0 0-18", "M3 12h18M12 3c-5 5.5-5 12.500 0 18M12 3c5 5.500 5 12.500 0 18"], mods: ["M12 3l8.500 4.500v9L12 21l-8.500-4.500v-9z", "M3.500 7.500L12 12l8.500-4.500M12 12v9"],
  reglages: ["M4 7h9M17 7h3M4 17h3M11 17h9", "M15 5a2 2 0 1 0 0 4a2 2 0 0 0 0-4M9 15a2 2 0 1 0 0 4a2 2 0 0 0 0-4"], generateur: ["M5 19c8 0 1-9 8-9c3.500 0 3-5 6-5", "M5 17.500a1.500 1.500 0 1 0 0 3a1.500 1.500 0 0 0 0-3M19 3.500a1.500 1.500 0 1 0 0 3a1.500 1.500 0 0 0 0-3"] };
const icone = (k) => { const s = svg("svg", { viewBox: "0 0 24 24", "aria-hidden": "true" }); s.append(...ICONES[k].map((d) => svg("path", { d }))); return s; };
function dessiner() {
  if (v.onglet === "championnats" && !v.etat.enligne?.relie) v.onglet = "enligne";
  $("onglets").replaceChildren(...[["rouler", "Rouler"], ["rallyes", "Mes rallyes"], ["chronos", "Chronos"], v.etat.enligne?.relie && ["championnats", "Championnats"], ["enligne", v.etat.enligne?.majs?.length ? `En ligne (${v.etat.enligne.majs.length})` : "En ligne"], ["mods", "Spéciales et mods"], ["reglages", "Réglages"]].filter(Boolean).map(([k, t]) => el("button", { role: "tab", title: t, className: k === "enligne" && v.etat.enligne?.majs?.length ? "alerte" : "", "aria-selected": String(v.onglet === k), onclick: () => aller(k) }, icone(k), el("span", {}, t))));
  const haut = [...document.querySelectorAll(".rouler > *")].map((x) => x.scrollTop), actif = document.activeElement?.id;
  $("page").replaceChildren(VUES[v.onglet]());
  document.querySelectorAll(".rouler > *").forEach((x, i) => (x.scrollTop = haut[i] || 0)); if (actif) $(actif)?.focus();
  $("pilote").textContent = v.etat.pilote?.nom || ""; const g = $("generateur"); g.replaceChildren(icone("generateur"), el("span", {}, v.etat.generateur && v.etat.appli ? "Ouvrir le générateur" : "Installer le générateur")); g.title = "ACR Simple Special Generator : tracer et fabriquer des spéciales"; g.onclick = generateur;
}
async function relire() {
  v.d = await api("donnees"); v.d.speciales.sort((a, b) => !!a.officielle - !!b.officielle); for (const x of v.d.installees) if (v.coches[x.id] === x.actif) delete v.coches[x.id];
  if (!v.choix.voiture) Object.assign(v.choix, v.d.dernier || {});
  if (!speciale()) v.choix.row = v.d.speciales[0]?.variantes[0].row;
  if (!v.d.voitures.some((x) => x.id === v.choix.voiture)) v.choix.voiture = "AlpineA110";
  dessiner();
}
const secondes = (ms) => `${(ms / 1000).toFixed(1).replace(".", ",")} s`;
function feter(n) {
  n = v.d.chronos.find((c) => c.cle === n.cle) || n; v.fini = { cle: n.cle, penalite: n.penalite }; // la pénalité a pu arriver entre-temps
  const autres = v.d.chronos.filter((c) => c.cle !== n.cle && !c.doute && cleSp(c) === cleSp(n) && cleVo(c) === cleVo(n)), mieux = autres.length ? Math.min(...autres.map((c) => c.ms)) : null;
  const ref = autres.filter((c) => c.passages).sort((a, b) => a.ms - b.ms)[0], detail = n.passages && !n.doute && ref ? comparaison(n, ref, trajetDe(n.row), n.km || n.metres / 1000, "Avant").filter(Boolean) : [];
  $("fini").className = detail.length ? "large" : "";
  $("fini").replaceChildren(el("p", { className: "doux" }, titreSp(n)), el("div", { className: "grand" }, temps(n.ms)), n.penalite > 0 ? el("p", { className: "doute" }, `${temps(n.ms - n.penalite)} + ${secondes(n.penalite)} de pénalité`) : "", el("p", {}, titreVo(n)),
    ...(n.essai ? [el("p", { className: n.doute ? "doute" : "gagne" }, n.doute ? `Votre essai (${n.championnat}) n'a pas de temps valable. L'organisateur peut vous le redonner.` : `C'est votre essai pour « ${n.championnat} » : il part sur le site.`)] : []),
    el("p", { style: "margin-top:10px" }, n.doute ? `Non classé : ${n.doute}` : mieux == null ? "Premier temps avec cette voiture." : n.ms < mieux ? `Nouveau record, ${((mieux - n.ms) / 1000).toFixed(3).replace(".", ",")} s de mieux.` : `À ${((n.ms - mieux) / 1000).toFixed(3).replace(".", ",")} s de votre meilleur temps.`), n.penalite == null && el("p", { className: "doux petit" }, "Temps provisoire : s'il y a des pénalités, elles s'ajouteront ici dès que le jeu les enregistre.") || "", ...detail,
    el("button", { onclick: () => $("fini").close() }, "Fermer"));
  if (!$("fini").open) $("fini").showModal(); $("fini").scrollTop = 0;
}
// la fenêtre d'arrivée est encore ouverte et le jeu vient de donner la pénalité : elle se refait
function refeter() { const c = $("fini").open && v.fini && v.d.chronos.find((x) => x.cle === v.fini.cle); if (c && c.penalite !== v.fini.penalite) feter(c); }
async function sonder() {
  const avant = v.etat; v.etat = await api("etat");
  if (JSON.stringify(avant.enligne) !== JSON.stringify(v.etat.enligne)) { v.web = {}; if (avant.enligne?.attente !== v.etat.enligne.attente) { v.d = await api("donnees"); v.d.speciales.sort((a, b) => !!a.officielle - !!b.officielle); } v.rallyes = null; v.ch = null; if ((v.onglet === "enligne" || v.onglet === "championnats") && document.activeElement?.tagName !== "INPUT" || v.onglet === "rouler") dessiner(); }
  if (v.etat.nouveau) { v.ch = null; setTimeout(() => { v.ch = null; if (v.onglet === "championnats") dessiner(); }, 5000); await relire(); feter(v.etat.nouveau); await api("chrono/vu"); }
  else if (["occupe", "ouvert", "etape", "faites"].some((k) => avant[k] !== v.etat[k])) { if (avant.faites !== v.etat.faites) { if (v.onglet === "enligne") v.rallyes = null; v.ch = null; v.web = {}; await relire(); refeter(); } else if (v.onglet !== "reglages") dessiner(); }
}
(async () => {
  try { v.etat = await api("etat"); await relire(); } catch (e) { v.message = "!" + e.message; dessiner(); }
  bandeau(); api("launcher/chercher").then(sonder).then(bandeau, () => {});
  setInterval(async () => { if (v.parti) return; try { await sonder(); if (v.message.includes("s'est arrêté")) v.message = ""; } catch (e) { v.message = "!" + e.message; } bandeau(); }, 1500);
})();
