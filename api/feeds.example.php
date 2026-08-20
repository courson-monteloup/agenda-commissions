<?php
/**
 * Modèle de configuration des flux .ics à agréger.
 *
 * Copier ce fichier en `feeds.php` (jamais commité, gitignored) et y renseigner les
 * URLs réelles — chacune contient un token secret propre à son calendrier. Ajouter une
 * commission plus tard ne demande aucun changement de code, seulement une ligne ici.
 *
 * `label` sert uniquement aux lignes de log (FEED_OK label=...).
 * `display_name` (optionnel) : nom affiché sur la page publique (légende + badge de la
 * modale). S'il est omis, on retombe sur X-WR-CALNAME de l'ICS, puis sur un nom dérivé de
 * l'URL — utile quand le nom du calendrier ANCT est un identifiant technique bref
 * ("travaux") plutôt que le nom présentable voulu ("Commission travaux et grands projets").
 */

return [
    ['label' => 'travaux', 'url' => 'https://calendriers.suite.anct.gouv.fr/ical/XXXXXXXX/YYYYYYYY/travaux.ics',
     'display_name' => 'Commission travaux et grands projets'],
    // ['label' => 'les-elans', 'url' => 'https://calendriers.suite.anct.gouv.fr/ical/XXXXXXXX/YYYYYYYY/les-elans.ics'],
];
