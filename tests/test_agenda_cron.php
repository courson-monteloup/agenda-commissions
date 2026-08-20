<?php
/**
 * Tests CLI pour agenda_cron.php — fonctions de parsing ICS, dépliage RRULE, fusion.
 * Usage : php tests/test_agenda_cron.php
 *
 * Contrairement à canicule_test.php, ce fichier ne duplique pas les fonctions : il
 * require agenda_cron.php directement. Le fichier principal protège son exécution
 * (fetch réseau + écriture JSON) derrière un garde "lancé directement vs required",
 * pour permettre ce require sans effet de bord ni risque de dérive entre la logique
 * testée et la logique réellement déployée — le dépliage RRULE+overrides est trop
 * critique pour ce projet pour accepter une copie qui pourrait diverger silencieusement.
 */

require_once __DIR__ . '/../api/agenda_cron.php';

$pass = 0;
$fail = 0;

function test(string $name, bool $result): void {
    global $pass, $fail;
    if ($result) {
        echo "\033[32m[PASS]\033[0m $name\n";
        $pass++;
    } else {
        echo "\033[31m[FAIL]\033[0m $name\n";
        $fail++;
    }
}

function fixture(string $name): string {
    return file_get_contents(__DIR__ . '/fixtures/' . $name);
}

// ── 1. Line-folding RFC 5545 ─────────────────────────────────────────────────

// Le caractère replié (espace/tab) en tête de ligne continuée est un marqueur à retirer,
// pas du contenu — il en faut un second pour préserver un vrai espace entre les mots.
$folded = "BEGIN:VEVENT\r\nSUMMARY:Un titre\r\n  coupé sur deux lignes\r\nEND:VEVENT\r\n";
$unfolded = agenda_unfold_ics($folded);
test('unfold: rejoint une ligne repliée (espace)', in_array('SUMMARY:Un titre coupé sur deux lignes', $unfolded));
test('unfold: préserve les lignes non repliées', in_array('BEGIN:VEVENT', $unfolded));

$foldedTab = "SUMMARY:Titre\r\n\t avec tabulation\r\n";
test('unfold: rejoint une ligne repliée (tabulation)', in_array('SUMMARY:Titre avec tabulation', agenda_unfold_ics($foldedTab)));

$unixEol = "BEGIN:VEVENT\nSUMMARY:test\nEND:VEVENT\n";
test('unfold: tolère les fins de ligne LF seules (pas seulement CRLF)', count(agenda_unfold_ics($unixEol)) === 3);

// ── 2. Parsing d'une ligne de propriété ──────────────────────────────────────

$p1 = agenda_parse_property_line('DTSTART;TZID=Europe/Paris:20260910T100000');
test('parse_property_line: nom', $p1['name'] === 'DTSTART');
test('parse_property_line: paramètre TZID', $p1['params']['TZID'] === 'Europe/Paris');
test('parse_property_line: valeur', $p1['value'] === '20260910T100000');

$p2 = agenda_parse_property_line('SUMMARY:Simple, sans paramètre');
test('parse_property_line: sans paramètres', $p2['name'] === 'SUMMARY' && empty($p2['params']));

// ── 3. Parsing ICS complet sur fixtures ──────────────────────────────────────

$travaux = agenda_parse_ics(fixture('travaux.ics'));
test('parse_ics travaux: X-WR-CALNAME extrait', $travaux['calname'] === 'travaux');
test('parse_ics travaux: couleur extraite', $travaux['color'] === '#6f42c1');
test('parse_ics travaux: 14 VEVENT bruts', count($travaux['vevents']) === 14);

$vide = agenda_parse_ics(fixture('vide.ics'));
test('parse_ics calendrier vide: 0 VEVENT, pas d\'erreur', count($vide['vevents']) === 0);

$sansMeta = agenda_parse_ics(fixture('sans_calname_sans_couleur.ics'));
test('parse_ics sans metadata: calname absent (null)', $sansMeta['calname'] === null);
test('parse_ics sans metadata: color absent (null)', $sansMeta['color'] === null);
test('parse_ics sans metadata: le VEVENT est quand même lu', count($sansMeta['vevents']) === 1);

$malforme = agenda_parse_ics(fixture('vevent_malforme.ics'));
test('parse_ics malformé: le VEVENT sans UID est ignoré, l\'autre est gardé', count($malforme['vevents']) === 1);
test('parse_ics malformé: le VEVENT valide après le malformé est bien celui gardé', ($malforme['vevents'][0]['uid'] ?? null) === 'valide-apres-malforme@example.com');

$journee = agenda_parse_ics(fixture('journee_entiere.ics'));
test('parse_ics journée entière: all_day détecté', $journee['vevents'][0]['dtstart']['all_day'] === true);

// ── 4. Groupement par UID ────────────────────────────────────────────────────

$groupes = agenda_group_vevents_by_uid($travaux['vevents']);
test('group_by_uid: la série cassée a un maître + 2 overrides', (function () use ($groupes) {
    foreach ($groupes as $uid => $g) {
        if (count($g['overrides']) === 2 && $g['master'] !== null && ($g['master']['rrule'] ?? null)) {
            return true;
        }
    }
    return false;
})());

// ── 5. RRULE simple (FREQ=WEEKLY, sans override) ─────────────────────────────

$rrWeekly = agenda_parse_rrule('FREQ=WEEKLY;BYDAY=MO,WE;COUNT=6');
test('parse_rrule: FREQ', $rrWeekly['freq'] === 'WEEKLY');
test('parse_rrule: COUNT', $rrWeekly['count'] === 6);
test('parse_rrule: BYDAY sans ordinal (2 jours)', count($rrWeekly['byday']) === 2);

$dtstartLundi = new DateTimeImmutable('2026-09-07 10:00:00', new DateTimeZone('Europe/Paris')); // un lundi
$gen = agenda_rrule_date_generator($dtstartLundi, $rrWeekly);
$dates = [];
foreach ($gen as $d) { $dates[] = $d->format('Y-m-d (D)'); if (count($dates) >= 6) break; }
test('rrule_date_generator WEEKLY MO,WE: 6 dates, bons jours', $dates === [
    '2026-09-07 (Mon)', '2026-09-09 (Wed)', '2026-09-14 (Mon)',
    '2026-09-16 (Wed)', '2026-09-21 (Mon)', '2026-09-23 (Wed)',
]);

// ── 6. RRULE mensuelle avec ordinal (3e mardi) ───────────────────────────────

$troisiemeMardiJuin = agenda_nth_weekday_of_month(2026, 6, 3, 'TU');
test('nth_weekday_of_month: 3e mardi de juin 2026 = 16/06', $troisiemeMardiJuin->format('Y-m-d') === '2026-06-16');

$troisiemeMardiJuillet = agenda_nth_weekday_of_month(2026, 7, 3, 'TU');
test('nth_weekday_of_month: 3e mardi de juillet 2026 = 21/07', $troisiemeMardiJuillet->format('Y-m-d') === '2026-07-21');

$rrMonthly = agenda_parse_rrule('FREQ=MONTHLY;BYDAY=3TU;COUNT=600');
test('parse_rrule: BYDAY avec ordinal', $rrMonthly['byday'][0]['ordinal'] === 3 && $rrMonthly['byday'][0]['day'] === 'TU');
test('parse_rrule: COUNT=600 lu tel quel (le bornage se fait au dépliage, pas au parsing)', $rrMonthly['count'] === 600);

// ── 7. Cas de référence : dépliage RRULE + réconciliation des overrides ──────
// Cas réel du calendrier travaux.ics — maître DTSTART 2026-06-16, RRULE mensuelle
// 3e mardi COUNT=600, override juin -> 15/06 20h30, override juillet -> 23/07 20h15.
// C'est le test le plus important de ce projet : il vérifie qu'on ne reproduit PAS
// le bug documenté de l'app Calendars (composants qui disparaissent silencieusement).

$serieGroup = null;
foreach ($groupes as $g) {
    if ($g['master'] !== null && ($g['master']['rrule'] ?? null) && count($g['overrides']) === 2) {
        $serieGroup = $g;
        break;
    }
}
test('cas de référence: le groupe maître+2 overrides est bien trouvé dans travaux.ics', $serieGroup !== null);

$expansionStart = new DateTimeImmutable('2026-06-01', new DateTimeZone('Europe/Paris'));
$expansionEnd   = new DateTimeImmutable('2026-12-31', new DateTimeZone('Europe/Paris'));
$occurrences = agenda_expand_recurrence($serieGroup, $expansionStart, $expansionEnd);
$occurrencesByMonth = [];
foreach ($occurrences as $occ) { $occurrencesByMonth[$occ['start']->format('Y-m')] = $occ; }

test('cas de référence: 7 occurrences produites (juin à décembre)', count($occurrences) === 7);
test('cas de référence: juin -> 15/06 20h30 (override), pas le 16/06 nominal', $occurrencesByMonth['2026-06']['start']->format('Y-m-d H:i') === '2026-06-15 20:30');
test('cas de référence: juin est bien marqué comme override', $occurrencesByMonth['2026-06']['recurrence_override'] === true);
test('cas de référence: juillet -> 23/07 20h15 (override)', $occurrencesByMonth['2026-07']['start']->format('Y-m-d H:i') === '2026-07-23 20:15');
test('cas de référence: août -> 18/08 20h30 (nominal, pas d\'override)', $occurrencesByMonth['2026-08']['start']->format('Y-m-d H:i') === '2026-08-18 20:30');
test('cas de référence: août n\'est pas marqué override', $occurrencesByMonth['2026-08']['recurrence_override'] === false);
test('cas de référence: septembre -> 15/09 (nominal)', $occurrencesByMonth['2026-09']['start']->format('Y-m-d') === '2026-09-15');
test('cas de référence: décembre -> 15/12 (nominal)', $occurrencesByMonth['2026-12']['start']->format('Y-m-d') === '2026-12-15');

$uidsUniques = array_unique(array_map(fn($o) => $o['start']->format('c'), $occurrences));
test('cas de référence: aucune date en double', count($uidsUniques) === count($occurrences));

// ── 8. RRULE non supportée (FREQ=DAILY) ──────────────────────────────────────

$rrDaily = agenda_parse_rrule('FREQ=DAILY;COUNT=10');
test('parse_rrule: FREQ non supportée retourne null', $rrDaily === null);

$masterSeul = ['master' => ['uid' => 'x', 'summary' => 'Test', 'dtstart' => ['dt' => new DateTimeImmutable('2026-10-01 10:00:00'), 'all_day' => false], 'dtend' => ['dt' => new DateTimeImmutable('2026-10-01 11:00:00'), 'all_day' => false], 'rrule' => 'FREQ=DAILY;COUNT=10', 'description' => '', 'location' => '', 'exdates' => []], 'overrides' => []];
$occDaily = agenda_expand_recurrence($masterSeul, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));
test('expand_recurrence: FREQ non supportée replie sur une occurrence unique (DTSTART du maître)', count($occDaily) === 1 && $occDaily[0]['start']->format('Y-m-d') === '2026-10-01');

// ── 9. COUNT respecté, jamais matérialisé au-delà ────────────────────────────

$rrCount3 = ['freq' => 'WEEKLY', 'interval' => 1, 'byday' => [['ordinal' => null, 'day' => 'MO']], 'count' => 3, 'until' => null];
$masterCount3 = ['master' => ['uid' => 'y', 'summary' => 'Test count', 'dtstart' => ['dt' => new DateTimeImmutable('2026-01-05 10:00:00'), 'all_day' => false], 'dtend' => ['dt' => new DateTimeImmutable('2026-01-05 11:00:00'), 'all_day' => false], 'rrule' => 'FREQ=WEEKLY;BYDAY=MO;COUNT=3', 'description' => '', 'location' => '', 'exdates' => []], 'overrides' => []];
$occCount3 = agenda_expand_recurrence($masterCount3, new DateTimeImmutable('2020-01-01'), new DateTimeImmutable('2030-01-01'));
test('expand_recurrence: COUNT=3 -> jamais plus de 3 occurrences même avec une fenêtre large', count($occCount3) === 3);

// ── 10. EXDATE exclut bien une occurrence ────────────────────────────────────

$exdateFixture = agenda_parse_ics(fixture('exdate.ics'));
$exdateGroups = agenda_group_vevents_by_uid($exdateFixture['vevents']);
$exdateGroup = array_values($exdateGroups)[0];
$occExdate = agenda_expand_recurrence($exdateGroup, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));
$exdateDates = array_map(fn($o) => $o['start']->format('Y-m-d'), $occExdate);
test('expand_recurrence: EXDATE exclut bien le 15/09', !in_array('2026-09-15', $exdateDates));
test('expand_recurrence: les 5 autres occurrences restent (6 - 1 exclue)', count($occExdate) === 5);

// ── 11. Filet de sécurité anti-bug-ANCT : override hors fenêtre d'expansion ──
// mais dont la date redéfinie tombe dans la fenêtre d'affichage -> doit apparaître quand même.

$groupOverrideOrphelin = [
    'master' => ['uid' => 'z', 'summary' => 'Série', 'dtstart' => ['dt' => new DateTimeImmutable('2026-03-03 10:00:00'), 'all_day' => false], 'dtend' => ['dt' => new DateTimeImmutable('2026-03-03 11:00:00'), 'all_day' => false], 'rrule' => 'FREQ=MONTHLY;BYDAY=1TU;COUNT=12', 'description' => '', 'location' => '', 'exdates' => []],
    'overrides' => [(new DateTimeImmutable('2026-03-03 10:00:00'))->getTimestamp() => ['uid' => 'z', 'summary' => 'Séance déplacée', 'dtstart' => ['dt' => new DateTimeImmutable('2026-06-15 09:00:00'), 'all_day' => false], 'dtend' => ['dt' => new DateTimeImmutable('2026-06-15 10:00:00'), 'all_day' => false], 'description' => '', 'location' => '']],
];
$occOrphelin = agenda_expand_recurrence($groupOverrideOrphelin, new DateTimeImmutable('2026-06-01'), new DateTimeImmutable('2026-06-30'));
$occOrphelinDates = array_map(fn($o) => $o['start']->format('Y-m-d'), $occOrphelin);
test('filet de sécurité: un override dont le RECURRENCE-ID nominal tombe hors fenêtre reste visible via sa propre date', in_array('2026-06-15', $occOrphelinDates));

// ── 12. Fenêtre de rétention/expansion ────────────────────────────────────────

$now = new DateTimeImmutable('2026-08-20 12:00:00', new DateTimeZone('Europe/Paris'));
$window = agenda_compute_window($now);
test('compute_window: display_start = now - 90 jours', $window['display_start']->format('Y-m-d') === '2026-05-22');
test('compute_window: display_end = now + 12 mois', $window['display_end']->format('Y-m-d') === '2027-08-20');

$now2 = new DateTimeImmutable('2027-01-01 00:00:00', new DateTimeZone('Europe/Paris'));
$window2 = agenda_compute_window($now2);
test('compute_window: recalculée pour un autre "now", pas de valeur figée', $window2['display_start']->format('Y-m-d') !== $window['display_start']->format('Y-m-d'));

$evtRecent = ['start' => new DateTimeImmutable('2026-05-25')]; // now - 87j
$evtTropVieux = ['start' => new DateTimeImmutable('2026-05-15')]; // now - 97j
$evtFutureOk = ['start' => new DateTimeImmutable('2027-07-20')]; // now + ~11 mois
$evtTropLoin = ['start' => new DateTimeImmutable('2027-09-01')]; // now + ~12 mois + 12j
$filtres = agenda_filter_window([$evtRecent, $evtTropVieux, $evtFutureOk, $evtTropLoin], $now);
$filtresStarts = array_map(fn($e) => $e['start']->format('Y-m-d'), $filtres);
test('filter_window: événement récent (87j) gardé', in_array('2026-05-25', $filtresStarts));
test('filter_window: événement trop vieux (97j) exclu', !in_array('2026-05-15', $filtresStarts));
test('filter_window: événement futur proche (11 mois) gardé', in_array('2027-07-20', $filtresStarts));
test('filter_window: événement trop lointain (12 mois+) exclu', !in_array('2027-09-01', $filtresStarts));

// ── 13. Fusion / résilience ───────────────────────────────────────────────────
// La résilience et le dédoublonnage s'appuient sur feed_label (stable, défini dans
// feeds.php), jamais sur "commission" (nom d'AFFICHAGE, modifiable à tout moment).

$existants = [
    ['id' => 'travaux:uid1:2026-08-01', 'feed_label' => 'travaux', 'commission' => 'Travaux', 'start' => '2026-08-01T10:00:00+02:00', 'title' => 'Ancien titre'],
    ['id' => 'alec:uid2:2026-08-05', 'feed_label' => 'alec', 'commission' => 'ALEC', 'start' => '2026-08-05T10:00:00+02:00', 'title' => 'Réunion ALEC (flux en échec ce run)'],
];
$entrants = [
    ['id' => 'travaux:uid1:2026-08-01', 'feed_label' => 'travaux', 'commission' => 'Travaux', 'start' => '2026-08-01T10:00:00+02:00', 'title' => 'Titre mis à jour'],
];
$fusion = agenda_merge($existants, $entrants, ['travaux'], new DateTimeImmutable('2026-08-20'));
$parId = [];
foreach ($fusion as $e) { $parId[$e['id']] = $e; }
test('merge: le flux qui réussit remplace ses événements (pas de doublon)', count(array_filter($fusion, fn($e) => $e['id'] === 'travaux:uid1:2026-08-01')) === 1);
test('merge: l\'entrant écrase l\'existant sur collision d\'id', $parId['travaux:uid1:2026-08-01']['title'] === 'Titre mis à jour');
test('merge: le flux en échec ce run garde ses événements déjà connus', isset($parId['alec:uid2:2026-08-05']));

// Cas de régression : renommer l'affichage (display_name) ne doit jamais dupliquer les
// événements du même flux — seul feed_label identifie une même commission entre deux runs.
$existantsAvantRenommage = [
    ['id' => 'travaux:uid1:2026-08-01', 'feed_label' => 'travaux', 'commission' => 'travaux', 'start' => '2026-08-01T10:00:00+02:00', 'title' => 'Réunion'],
];
$entrantsApresRenommage = [
    ['id' => 'travaux:uid1:2026-08-01', 'feed_label' => 'travaux', 'commission' => 'Commission travaux et grands projets', 'start' => '2026-08-01T10:00:00+02:00', 'title' => 'Réunion'],
];
$fusionRenommage = agenda_merge($existantsAvantRenommage, $entrantsApresRenommage, ['travaux'], new DateTimeImmutable('2026-08-20'));
test('merge: renommer le nom d\'affichage ne duplique pas l\'événement', count($fusionRenommage) === 1);
test('merge: le nom d\'affichage renommé est bien celui qui ressort', $fusionRenommage[0]['commission'] === 'Commission travaux et grands projets');

// ── 14. Replis (nom, couleur) ─────────────────────────────────────────────────

test('derive_commission_name_from_url: dérive un nom lisible', agenda_derive_commission_name_from_url('https://example.com/ical/xxx/les-elans.ics') === 'Les elans');

// ── Résultat ──────────────────────────────────────────────────────────────────

$total = $pass + $fail;
echo "\n=== Résultat : $pass/$total tests passés ===\n";
if ($fail > 0) {
    echo "\033[31m$fail test(s) échoué(s)\033[0m\n";
    exit(1);
} else {
    echo "\033[32mTous les tests sont passés.\033[0m\n";
}
