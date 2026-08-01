# Agenda des commissions — design

## Contexte

Dans le cadre du chantier "rendre visible l'action municipale" (voir la page WordPress
"Nos projets", id 2537), le référent projet veut un affichage public agrégeant les événements des
différents agendas de commission (calendriers `.ics` hébergés sur
`calendriers.suite.anct.gouv.fr`), actualisé automatiquement par un cron, plutôt que
recopié à la main.

Deux flux vérifiés à la main pendant le brainstorm :
- `les-elans.ics` — calendrier valide mais vide (aucun `VEVENT`).
- `travaux.ics` — 2 événements réels (réunion ALEC diagnostic éclairage 23/07/2026,
  réunion commission travaux 28/07/2026).

Le nombre exact et la liste des flux à agréger seront fournis par le référent projet séparément
(hors scope de ce document) et ajoutés à la configuration du cron.

## Décisions du brainstorm

- **Nouveau projet séparé**, pas une extension de `ccpl_news` : agenda (réunions) et
  actualités (articles) sont fonctionnellement distincts, cohérent avec la scission du
  19/07/2026 des 3 apps existantes ("aucune dépendance fonctionnelle entre elles").
- **Affichage mélangé, pas par commission** : toutes les commissions dans une seule
  liste chronologique, distinguées par un code couleur.
- **Couleur et nom pris directement dans chaque `.ics`** (`X-APPLE-CALENDAR-COLOR`,
  `X-WR-CALNAME`), vérifié sur `travaux.ics` — pas de table de correspondance à
  maintenir à la main.
- **Forme visuelle** : liste chronologique colorée, pas de grille de calendrier mensuel
  (complexité de rendu non justifiée vu le faible volume d'événements actuel).
- **Fréquence du cron** : une fois par jour.
- **Page dédiée "Agenda"**, séparée de la page "Nos projets" (objets différents :
  avancement par thème de programme vs agenda des réunions).
- **Dépôt GitHub privé** (pas public comme `ccpl-news`) : les URLs `.ics` contiennent
  chacune un token secret dans le chemin, cf. [[feedback-depots-github-public]].

## Architecture retenue

Approche A parmi 3 comparées (B = cron qui pousse directement via l'API REST WP, écarté
car il faudrait stocker le mot de passe d'application WordPress sur le serveur cron et
ça accumule des révisions de page ; C = rendu live via plugin/shortcode WP, écarté car
nécessite une capacité de développement sur WordPress non confirmée et va à l'encontre du
choix "pas de développement sur WordPress" déjà pris pour ce chantier) :

- Un **cron PHP** (`api/agenda_cron.php`) récupère chaque `.ics` par cURL (jamais
  `file_get_contents`, cf. piège OVH connu — [[canicule-ovh-gotchas]]), parse, fusionne,
  écrit `data/agenda.json`.
- La **page WordPress "Agenda"** contient un bloc HTML/CSS/JS statique collé une fois,
  qui charge ce JSON en `fetch()` côté client et l'affiche. Même origine
  (`courson-monteloup.fr`), donc pas de souci CORS.
- Le **cron OVH** lui-même (planification) est configuré à la main par le référent projet dans le
  manager OVH — pas d'accès API à cette interface (même contrainte que `ccpl_news`).

Repris du dépôt `ccpl-news` (pattern déjà en prod, cf. `api/ccpl_news_cron.php`) :
garde CLI-only, options cURL (timeout, user-agent dédié), logging par fichier
(`FEED_OK`/`FETCH_FAIL`/`PARSE_FAIL`/`RUN_OK`), fusion existant+entrant par identifiant
stable pour rester résilient à une panne temporaire d'un flux.

### Arborescence (dépôt + déploiement OVH `www/apps/agenda-commissions/`)

```
agenda-commissions/
├── api/
│   ├── agenda_cron.php      # cron CLI-only
│   └── .htaccess            # deny *.log
├── data/
│   ├── agenda.json          # sortie, lisible publiquement (fetch JS)
│   └── .htaccess            # deny tout sauf agenda.json
├── tests/
│   ├── test_agenda_cron.php
│   └── fixtures/            # travaux.ics réel + fixtures synthétiques (cas limites)
└── README.md
```

## Modèle de données

Par événement (`VEVENT`) extrait d'un flux :

```
{
  "id": "<nom_calendrier>:<UID>",
  "commission": "<X-WR-CALNAME, ou nom dérivé de l'URL si absent>",
  "color": "<X-APPLE-CALENDAR-COLOR, ou gris par défaut #888 si absent>",
  "title": "<SUMMARY>",
  "start": "<ISO 8601>",
  "end": "<ISO 8601>",
  "all_day": <bool>
}
```

Sortie `agenda.json` :

```
{ "generated_at": "<ISO 8601>", "events": [ ... ] }
```

**Hors périmètre v1** : les événements récurrents (`RRULE` sur un `VEVENT`) ne sont pas
dépliés en occurrences — aucun cas rencontré dans les flux vérifiés à ce jour. À ajouter
si un flux en introduit.

**Fenêtre retenue** : tout le futur (pas de plafond, volume faible) + passé glissant de
90 jours (sert le volet "activité quotidienne" de la démarche d'ensemble). Tri
chronologique croissant côté données ; le tri affiché (à venir croissant / récent
décroissant) est recalculé côté JS.

## Cron : comportement et gestion d'erreurs

- Garde `php_sapi_name() !== 'cli'` → HTTP 403, comme `ccpl_news_cron.php`.
- Fetch par cURL par flux : `CURLOPT_RETURNTRANSFER`, `CONNECTTIMEOUT` 10s, `TIMEOUT`
  15s, `FOLLOWLOCATION`, `USERAGENT` dédié (`AgendaCommissionsAggregator/1.0`).
- Parseur ICS maison (pas de lib PHP standard) : gestion du *line folding* RFC 5545,
  découpage par blocs `VEVENT`, lecture des en-têtes `X-WR-CALNAME` /
  `X-APPLE-CALENDAR-COLOR`, extraction `UID`/`SUMMARY`/`DTSTART`/`DTEND` avec gestion
  `TZID` et des événements journée entière (`VALUE=DATE`).
- Échec de fetch (erreur cURL, HTTP ≥ 400, corps vide) → log `FETCH_FAIL`, le flux est
  ignoré pour ce run ; les événements déjà connus de cette commission restent affichés
  (portés par `data/agenda.json` existant, fusionné avec l'entrant).
- Échec de parsing → log `PARSE_FAIL`, même comportement de repli.
- Fusion par identifiant stable (`commission:UID`) entre existant et entrant, comme
  `ccpl_news_merge`.
- Log dans `agenda_cron.log` : une ligne par flux + une ligne `RUN_OK` récapitulative.

## Affichage (page WordPress "Agenda")

Bloc HTML/CSS/JS autonome, même échelle de police que "Nos projets" (texte ≥1.15rem) :

- `fetch('/apps/agenda-commissions/data/agenda.json')` au chargement, JS vanilla, sans
  dépendance externe.
- Légende des couleurs générée dynamiquement à partir des commissions présentes dans le
  JSON (pas de liste codée en dur).
- Deux sections : **Prochains rendez-vous** (croissant, le plus proche en premier) et
  **Réunions récentes** (décroissant, fenêtre 90 jours).
- Chaque ligne : pastille de couleur + date/heure en français + titre.
- États : "Chargement de l'agenda…" pendant le fetch ; "Agenda temporairement
  indisponible" si le fetch échoue (JSON absent ou erreur réseau) — jamais de page
  cassée si le cron n'a pas encore tourné une première fois.

## Tests

- `tests/test_agenda_cron.php` (script CLI, sans framework, même esprit que les tests
  existants du projet) :
  - Parsing sur fixtures : le contenu réel de `travaux.ics` + fixtures synthétiques
    (événement journée entière, calendrier sans `X-WR-CALNAME`/sans couleur, bloc
    `VEVENT` malformé).
  - Fusion/dédoublonnage existant+entrant avec identifiants qui se recoupent.
  - Fenêtre de rétention : fonction de filtre paramétrée par un "maintenant" injecté
    (pas d'appel direct à `date()` à l'intérieur), pour un test déterministe.
  - Replis : nom dérivé de l'URL si `X-WR-CALNAME` absent, gris par défaut si couleur
    absente.
- Front-end : test JS minimal sur la fonction de tri/regroupement futur-vs-récent
  (pas besoin d'un harnais headless complet comme `contrat_rural`, la logique est
  simple).
- Suite lancée avant tout commit touchant le parsing ou la fusion.

## Hors périmètre de ce document

- La liste définitive des flux `.ics` à agréger (le référent projet la fournit séparément).
- La création effective du dépôt GitHub privé et le déploiement OVH (couverts par le
  plan d'implémentation, pas par ce design).
- La configuration du cron dans le manager OVH (toujours manuelle, hors accès API).
- Le déploiement des événements récurrents (`RRULE` sur `VEVENT`).
