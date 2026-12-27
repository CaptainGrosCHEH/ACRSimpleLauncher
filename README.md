# ACR Simple Launcher

Un launcher en français pour **Assetto Corsa Rally** : choisir sa spéciale et sa voiture, rouler, garder ses chronos, et
partager le tout avec ses copains sur son propre site.

Il va avec [ACR Simple Special Generator](https://github.com/CaptainGrosCHEH/ACRSimpleSpecialGenerator), qui fabrique les
spéciales.

> Projet jeune et **non officiel**, pour Windows. Il a été essayé en simulation, pas encore entièrement dans le jeu.
> Signalez ce qui cloche dans les *Issues*, avec le texte du Journal (dans Réglages).

![L'écran Rouler : une spéciale sur terre, son tracé et son relief (temps d'essai)](images/rouler.jpg)

![Pendant la course : le chrono en grand et l'écart avec son record (temps d'essai)](images/course.jpg)

## Installer

1. Installer [PowerShell 7](https://github.com/PowerShell/PowerShell/releases), puis
   [ACR Simple Special Generator](https://github.com/CaptainGrosCHEH/ACRSimpleSpecialGenerator), et mettre au moins une
   spéciale dans le jeu avec lui : le lancement direct se sert de ses outils.
2. Ici : bouton vert **Code** > **Download ZIP**, puis tout décompresser.
3. Double-cliquer sur `Installer.cmd`.

Ensuite, le launcher prévient quand une nouvelle version est ici, et s'installe en un clic.

## Ce que ça fait

- **Rouler** : ouvrir le jeu directement sur une spéciale du générateur ou du jeu, avec la voiture, la météo et l'heure.
- **Chronos** : le temps s'inscrit à l'arrivée, avec les secteurs, la comparaison avec son record et les statistiques.
- **Mes rallyes** : plusieurs spéciales à la suite, les temps s'additionnent.
- **En ligne** : partager ses rallyes, recevoir leurs mises à jour, se classer par spéciale et par voiture. Seul son auteur
  peut modifier un rallye.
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
| `Installer.cmd`, `installer.ps1` | installent le launcher pour ce compte Windows |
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
