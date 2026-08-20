<?php
/**
 * Modèle de configuration des flux .ics à agréger.
 *
 * Copier ce fichier en `feeds.php` (jamais commité, gitignored) et y renseigner les
 * URLs réelles — chacune contient un token secret propre à son calendrier. Ajouter une
 * commission plus tard ne demande aucun changement de code, seulement une ligne ici.
 *
 * `label` sert uniquement aux lignes de log (FEED_OK label=...) — le nom réellement
 * affiché sur la page vient toujours de l'ICS (X-WR-CALNAME) ou, à défaut, dérivé de l'URL.
 */

return [
    ['label' => 'travaux', 'url' => 'https://calendriers.suite.anct.gouv.fr/ical/XXXXXXXX/YYYYYYYY/travaux.ics'],
    // ['label' => 'les-elans', 'url' => 'https://calendriers.suite.anct.gouv.fr/ical/XXXXXXXX/YYYYYYYY/les-elans.ics'],
];
