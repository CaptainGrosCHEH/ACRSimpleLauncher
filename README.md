# ACR Simple Launcher

Un launcher en français pour **Assetto Corsa Rally** : choisir sa spéciale et sa voiture, rouler, garder ses chronos, et
partager le tout avec ses copains sur son propre site.

Il va avec [ACR Simple Special Generator](https://github.com/CaptainGrosCHEH/ACRSimpleSpecialGenerator), qui fabrique les
spéciales.

> Projet jeune et **non officiel**, pour Windows. Il a été essayé en simulation, pas encore entièrement dans le jeu.
> Signalez ce qui cloche dans les *Issues*, avec le texte du Journal (dans Réglages).

![L'écran Rouler : le menu à gauche, une spéciale, son tracé et son relief (temps d'essai)](images/rouler.jpg)

![Pendant la course : le chrono en grand et l'écart avec son record (temps d'essai)](images/course.jpg)

## Installer

1. Télécharger
   [**ACR-Simple-Launcher-Installation.exe**](https://github.com/CaptainGrosCHEH/ACRSimpleLauncher/raw/main/ACR-Simple-Launcher-Installation.exe)
   et l'ouvrir. S'il manque PowerShell 7 (gratuit, de Microsoft), il l'installe aussi.
2. À la première spéciale, le launcher propose de **préparer le PC**, une seule fois : il installe lui-même les outils
   gratuits d'[ACR Map Generator](https://github.com/icq4ever/ACRMapGenerator) et lit le jeu. Environ 10 Go libres.
3. Pour **créer** ses propres spéciales seulement :
   [ACR Simple Special Generator](https://github.com/CaptainGrosCHEH/ACRSimpleSpecialGenerator).

« Windows a protégé votre ordinateur » ? Le programme n'est pas signé (cela se paie) : *Informations complémentaires*, puis
*Exécuter quand même*.

**Désinstaller** : Paramètres de Windows > Applications > ACR Simple Launcher. Vos chronos sont gardés, sauf demande.

Ensuite, le launcher prévient quand une nouvelle version est ici, et s'installe en un clic.

## Ce que ça fait

- **Rouler** : ouvrir le jeu directement sur une spéciale du générateur ou du jeu, avec la voiture, la météo et l'heure.
- **Chronos** : le temps s'inscrit à l'arrivée, avec les secteurs, la comparaison avec son record et les statistiques.
- **Mes rallyes** : plusieurs spéciales à la suite, les temps s'additionnent.
- **En ligne** : partager un rallye entier ou seulement quelques spéciales, prêtes à rouler, sans que les copains aient
  besoin du générateur, recevoir leurs mises à jour, se classer par spéciale et par voiture. Seul son auteur
  peut modifier un rallye.
- **Championnats** : des manches, des points à chaque spéciale, au meilleur temps ou sur un seul essai. Un membre propose,
  l'équipe du site accepte.
- **Exporter, importer** : une spéciale ou un rallye en zip, prêt à rouler, sans le générateur.
- **Spéciales et mods** : ajouter, retirer du jeu, supprimer ; profils de mods, livrées.
- **Réglages** : affichage du jeu, sauvegardes, commandes, test du volant.

Le détail est dans [LISEZ-MOI.txt](LISEZ-MOI.txt).

## Le site, pour jouer entre copains

Le dossier [`site`](site) se met chez un hébergeur PHP (7.4 ou plus, en https). Pas besoin de MySQL. On y entre avec Steam ;
une adresse d'invitation le réserve à ses copains. Tout est expliqué dans [site/LISEZ-MOI.txt](site/LISEZ-MOI.txt).

Ne mettez jamais votre `config.php` rempli ni votre dossier `donnees` sur GitHub.

## Les fichiers

| Fichier | Rôle |
|---|---|
| `ACR-Simple-Launcher-Installation.exe` | installe le launcher pour ce compte Windows |
| `ACR Simple Launcher.exe`, `Desinstaller.exe` | l'ouvrent et le désinstallent |
| `exe/` | leurs sources ; `construire.sh` les fabrique |
| `installer.ps1` | la mise à jour en un clic |
| `launcher.ps1`, `launcher.cs` | le programme, compilé au premier démarrage |
| `web/` | sa fenêtre |
| `voitures.json`, `speciales-jeu.json` | les voitures et les spéciales du jeu |
| `version.txt`, `nouveautes.json` | ce que lit la mise à jour en un clic |
| `site/` | le site à installer chez un hébergeur |

## Licence et crédits

- Licence [MIT](LICENSE).
- Lancement direct et liste des voitures : [ACR Map Generator](https://github.com/icq4ever/ACRMapGenerator), d'icq4ever.
- Lecture de l'horloge du jeu : d'après acr-telemetry, de jixy2012, et ACR Daily, de Ngoc Khanh Nguyen. ACR Daily a aussi
  servi pour les spéciales du jeu, les livrées et les résultats.
- Leurs licences sont dans [LICENCES-TIERCES.txt](LICENCES-TIERCES.txt).
- Jeu hors ligne uniquement. Sans lien avec Kunos Simulazioni, Supernova Games ou 505 Games.
