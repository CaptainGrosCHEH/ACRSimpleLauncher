<?php
// Les réglages du site. Seul fichier à modifier. Gardez les guillemets et les virgules.
return [
    // Le nom affiché en haut du site
    'nom' => 'Spéciales entre copains',

    // On n'entre qu'avec Steam. Ce code réserve le site à vos copains : l'adresse d'invitation, dans votre compte, le porte.
    // OBLIGATOIRE tant que 'prive' vaut true.
    // Le PREMIER compte créé est l'administrateur : connectez-vous avant de donner l'adresse.
    'invitation' => '',

    // true : il faut être connecté pour voir le site. false : tout le monde peut le lire
    'prive' => true,

    // null : les données vont dans un fichier du dossier « donnees », rien d'autre à faire.
    // Pour une base MySQL : ['hote' => 'localhost', 'base' => '', 'utilisateur' => '', 'motdepasse' => '']
    'mysql' => null,

    // L'adresse complète du site, avec https:// et la barre finale. Vide : devinée. À remplir si le retour de Steam échoue
    'adresse' => '',

    // En Mo. Une spéciale prête à rouler pèse environ 100 Mo pour 10 km : le rallye le plus gros accepté, et la place pour tous
    'taille_max' => 600,
    'place_max' => 5000,

];
