// Envoie un gros zip par morceaux de 2 Mo, puis le formulaire : les limites d'envoi de l'hébergeur ne gênent pas.
"use strict";
for (const f of document.querySelectorAll("form.envoi")) f.addEventListener("submit", async (e) => {
  const zip = f.querySelector(".zip").files[0], bouton = f.querySelector("button"), barre = f.querySelector("progress"), dit = f.querySelector("[role=alert]"), titre = bouton.textContent;
  dit.hidden = true;
  if (!zip) return; // une simple modification
  e.preventDefault();
  const quitter = (x) => x.preventDefault(), rate = (m) => { dit.textContent = m; dit.hidden = false; };
  if (!/\.zip$/i.test(zip.name)) return rate("Il faut un fichier .zip.");
  if (zip.size > Number(f.dataset.max)) return rate("Ce zip est trop gros pour ce site.");
  if (!f.elements.droit.checked) return rate("Confirmez que vous avez le droit de partager ce fichier.");
  const envoi = [...crypto.getRandomValues(new Uint8Array(16))].map((x) => x.toString(16).padStart(2, "0")).join("");
  bouton.disabled = true; barre.hidden = false; addEventListener("beforeunload", quitter);
  try {
    let la = 0, essais = 0;
    while (la < zip.size) {
      let r, d;
      try {
        r = await fetch("index.php?p=morceau", { method: "POST", headers: { "Content-Type": "application/octet-stream", "X-Garde": f.elements.garde.value, "X-Envoi": envoi, "X-Debut": String(la) }, body: zip.slice(la, la + 2097152) });
        d = await r.json();
      } catch { d = null; }
      if (d && d.erreur && r.status === 400) throw new Error(d.erreur);
      if (d && Number.isInteger(d.recu) && d.recu !== la) { la = d.recu; essais = 0; }
      else if (++essais > 5) throw new Error("L'envoi a été coupé. Vérifiez votre connexion, puis réessayez.");
      else await new Promise((x) => setTimeout(x, 1000 * essais));
      barre.value = 100 * la / zip.size; bouton.textContent = `Envoi : ${Math.floor(100 * la / zip.size)} %`;
    }
    f.elements.envoi.value = envoi; f.elements.octets.value = zip.size; bouton.textContent = "Vérification…";
    removeEventListener("beforeunload", quitter); f.submit();
  } catch (x) { removeEventListener("beforeunload", quitter); rate(x.message); bouton.disabled = false; bouton.textContent = titre; barre.hidden = true; }
});
// revenu en arrière après un refus : le formulaire est de nouveau prêt
addEventListener("pageshow", (e) => { if (e.persisted) location.reload(); });
