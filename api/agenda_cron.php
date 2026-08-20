<?php
/**
 * Cron d'agrégation des agendas de commissions municipales (.ics) — CLI uniquement.
 * Usage : php api/agenda_cron.php
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

define('DEFAULT_TZID', 'Europe/Paris');

// ── Logging ───────────────────────────────────────────────────────────────

function agenda_log(string $message): void {
    $line = '[' . date('c') . '] ' . $message . "\n";
    file_put_contents(__DIR__ . '/agenda_cron.log', $line, FILE_APPEND | LOCK_EX);
}

// ── Parsing ICS bas niveau ────────────────────────────────────────────────

function agenda_unfold_ics(string $raw): array {
    $raw = str_replace("\r\n", "\n", $raw);
    $lines = explode("\n", $raw);
    $out = [];
    foreach ($lines as $line) {
        if ($line === '') continue;
        if (($line[0] === ' ' || $line[0] === "\t") && !empty($out)) {
            $out[count($out) - 1] .= substr($line, 1);
        } else {
            $out[] = $line;
        }
    }
    return $out;
}

function agenda_parse_property_line(string $line): array {
    $colonPos = strpos($line, ':');
    if ($colonPos === false) {
        return ['name' => $line, 'params' => [], 'value' => ''];
    }
    $head = substr($line, 0, $colonPos);
    $value = substr($line, $colonPos + 1);

    $parts = explode(';', $head);
    $name = strtoupper(array_shift($parts));
    $params = [];
    foreach ($parts as $part) {
        $eq = strpos($part, '=');
        if ($eq === false) continue;
        $params[strtoupper(substr($part, 0, $eq))] = substr($part, $eq + 1);
    }
    return ['name' => $name, 'params' => $params, 'value' => $value];
}

/**
 * Normalise une valeur DTSTART/DTEND/RECURRENCE-ID/EXDATE en DateTimeImmutable.
 * TZID absent + pas de suffixe Z -> repli DEFAULT_TZID. TZID invalide -> idem + log.
 */
function agenda_parse_ics_datetime(string $value, array $params): array {
    $allDay = ($params['VALUE'] ?? '') === 'DATE';

    if ($allDay) {
        $dt = DateTimeImmutable::createFromFormat('!Ymd', $value, new DateTimeZone(DEFAULT_TZID));
        return ['dt' => $dt, 'all_day' => true];
    }

    if (substr($value, -1) === 'Z') {
        $dt = DateTimeImmutable::createFromFormat('!Ymd\THis\Z', $value, new DateTimeZone('UTC'));
        return ['dt' => $dt->setTimezone(new DateTimeZone(DEFAULT_TZID)), 'all_day' => false];
    }

    $tzid = $params['TZID'] ?? DEFAULT_TZID;
    try {
        $tz = new DateTimeZone($tzid);
    } catch (Exception $e) {
        agenda_log("WARN tzid_invalide value={$tzid} -> repli " . DEFAULT_TZID);
        $tz = new DateTimeZone(DEFAULT_TZID);
    }
    $dt = DateTimeImmutable::createFromFormat('!Ymd\THis', $value, $tz);
    return ['dt' => $dt, 'all_day' => false];
}

/**
 * Parse un fichier .ics complet : en-tête (X-WR-CALNAME/X-APPLE-CALENDAR-COLOR) + blocs VEVENT bruts.
 * Un bloc VEVENT sans UID, sans DTSTART, ou jamais fermé par END:VEVENT est ignoré (log PARSE_FAIL),
 * sans faire planter le parsing du reste du fichier.
 */
function agenda_parse_ics(string $raw): array {
    $lines = agenda_unfold_ics($raw);

    $calname = null;
    $color = null;
    $vevents = [];

    $inVevent = false;
    $current = [];

    foreach ($lines as $line) {
        $prop = agenda_parse_property_line($line);

        if ($prop['name'] === 'BEGIN' && $prop['value'] === 'VEVENT') {
            $inVevent = true;
            $current = ['uid' => null, 'summary' => '', 'description' => '', 'location' => '',
                        'dtstart' => null, 'dtend' => null, 'rrule' => null,
                        'recurrence_id' => null, 'exdates' => []];
            continue;
        }

        if ($prop['name'] === 'END' && $prop['value'] === 'VEVENT') {
            if ($current['uid'] !== null && $current['dtstart'] !== null) {
                if ($current['dtend'] === null) {
                    $current['dtend'] = $current['dtstart'];
                }
                $vevents[] = $current;
            } else {
                agenda_log('PARSE_FAIL vevent_incomplet uid=' . ($current['uid'] ?? '?'));
            }
            $inVevent = false;
            continue;
        }

        if (!$inVevent) {
            if ($prop['name'] === 'X-WR-CALNAME') $calname = $prop['value'];
            if ($prop['name'] === 'X-APPLE-CALENDAR-COLOR') $color = $prop['value'];
            continue;
        }

        switch ($prop['name']) {
            case 'UID': $current['uid'] = $prop['value']; break;
            case 'SUMMARY': $current['summary'] = $prop['value']; break;
            case 'DESCRIPTION': $current['description'] = str_replace(['\\n', '\\,', '\\;'], ["\n", ',', ';'], $prop['value']); break;
            case 'LOCATION': $current['location'] = str_replace(['\\n', '\\,', '\\;'], ["\n", ',', ';'], $prop['value']); break;
            case 'DTSTART': $current['dtstart'] = agenda_parse_ics_datetime($prop['value'], $prop['params']); break;
            case 'DTEND': $current['dtend'] = agenda_parse_ics_datetime($prop['value'], $prop['params']); break;
            case 'RRULE': $current['rrule'] = $prop['value']; break;
            case 'RECURRENCE-ID': $current['recurrence_id'] = agenda_parse_ics_datetime($prop['value'], $prop['params']); break;
            case 'EXDATE': $current['exdates'][] = agenda_parse_ics_datetime($prop['value'], $prop['params']); break;
        }
    }

    if ($inVevent) {
        agenda_log('PARSE_FAIL vevent_non_ferme uid=' . ($current['uid'] ?? '?'));
    }

    return ['calname' => $calname, 'color' => $color, 'vevents' => $vevents];
}

// ── Groupement par UID ────────────────────────────────────────────────────

/**
 * Groupe les VEVENT bruts par UID. Le VEVENT sans recurrence_id est le maître ;
 * les autres sont des instances détachées, indexées par le timestamp UTC de leur RECURRENCE-ID.
 */
function agenda_group_vevents_by_uid(array $vevents): array {
    $groups = [];
    foreach ($vevents as $v) {
        $uid = $v['uid'];
        if (!isset($groups[$uid])) {
            $groups[$uid] = ['master' => null, 'overrides' => []];
        }
        if ($v['recurrence_id'] === null) {
            if ($groups[$uid]['master'] !== null) {
                agenda_log("WARN duplicate_master uid={$uid}");
            } else {
                $groups[$uid]['master'] = $v;
            }
        } else {
            $ts = $v['recurrence_id']['dt']->getTimestamp();
            $groups[$uid]['overrides'][$ts] = $v;
        }
    }
    return $groups;
}

// ── RRULE ─────────────────────────────────────────────────────────────────

const RRULE_DAY_MAP = ['MO' => 'Monday', 'TU' => 'Tuesday', 'WE' => 'Wednesday', 'TH' => 'Thursday', 'FR' => 'Friday', 'SA' => 'Saturday', 'SU' => 'Sunday'];
const RRULE_SUPPORTED_FREQ = ['WEEKLY', 'MONTHLY'];

function agenda_parse_rrule(string $rruleValue): ?array {
    $parts = [];
    foreach (explode(';', $rruleValue) as $pair) {
        $eq = strpos($pair, '=');
        if ($eq === false) continue;
        $parts[strtoupper(substr($pair, 0, $eq))] = substr($pair, $eq + 1);
    }

    $freq = $parts['FREQ'] ?? null;
    if (!in_array($freq, RRULE_SUPPORTED_FREQ, true)) {
        agenda_log("WARN unsupported_rrule_freq freq=" . ($freq ?? '?'));
        return null;
    }

    $byday = [];
    if (!empty($parts['BYDAY'])) {
        foreach (explode(',', $parts['BYDAY']) as $token) {
            if (preg_match('/^(-?\d+)?(MO|TU|WE|TH|FR|SA|SU)$/', $token, $m)) {
                $byday[] = ['ordinal' => $m[1] !== '' ? (int)$m[1] : null, 'day' => $m[2]];
            }
        }
    }

    $until = null;
    if (!empty($parts['UNTIL'])) {
        $untilParsed = agenda_parse_ics_datetime($parts['UNTIL'], []);
        $until = $untilParsed['dt'];
    }

    return [
        'freq' => $freq,
        'interval' => isset($parts['INTERVAL']) ? (int)$parts['INTERVAL'] : 1,
        'byday' => $byday,
        'count' => isset($parts['COUNT']) ? (int)$parts['COUNT'] : null,
        'until' => $until,
    ];
}

const RRULE_ISO_WEEKDAY = ['MO' => 1, 'TU' => 2, 'WE' => 3, 'TH' => 4, 'FR' => 5, 'SA' => 6, 'SU' => 7];

/**
 * Calcule le n-ième jour de semaine d'un mois par arithmétique pure (pas de dépendance
 * au parseur de dates relatives de PHP, dont la syntaxe ordinale textuelle est fragile).
 * ordinal 1..5 = n-ième depuis le début du mois ; -1 = dernier du mois.
 */
function agenda_nth_weekday_of_month(int $year, int $month, int $ordinal, string $isoDay): ?DateTimeImmutable {
    $targetDow = RRULE_ISO_WEEKDAY[$isoDay] ?? null;
    if ($targetDow === null) return null;

    $daysInMonth = (int)(new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t');

    if ($ordinal > 0) {
        $firstOfMonth = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month));
        $firstDow = (int)$firstOfMonth->format('N');
        $offsetToFirstTarget = ($targetDow - $firstDow + 7) % 7;
        $day = 1 + $offsetToFirstTarget + ($ordinal - 1) * 7;
        if ($day > $daysInMonth) return null; // ex. 5e lundi d'un mois qui n'en a que 4
        return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }

    // ordinal négatif (-1 = dernier, -2 = avant-dernier, ...)
    $lastOfMonth = new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $daysInMonth));
    $lastDow = (int)$lastOfMonth->format('N');
    $offsetFromLast = ($lastDow - $targetDow + 7) % 7;
    $day = $daysInMonth - $offsetFromLast - (abs($ordinal) - 1) * 7;
    if ($day < 1) return null;
    return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
}

/**
 * Générateur paresseux des dates nominales successives d'une RRULE (heure/minute/seconde
 * du dtstart appliquées à chaque date générée). Le consommateur arrête l'itération.
 */
function agenda_rrule_date_generator(DateTimeImmutable $dtstart, array $rrule): Generator {
    $time = $dtstart->format('H:i:s');

    if ($rrule['freq'] === 'WEEKLY') {
        $days = !empty($rrule['byday']) ? array_column($rrule['byday'], 'day') : [array_flip(RRULE_DAY_MAP)[$dtstart->format('l')] ?? 'MO'];
        // 'monday this week' peut retomber à minuit (y compris quand dtstart est déjà un
        // lundi) — seule la DATE nous intéresse ici, l'heure est réappliquée avant toute
        // comparaison avec dtstart, sinon un lundi à 10h se ferait exclure par erreur
        // (00:00 < 10:00) alors qu'il s'agit bien du même jour que dtstart.
        $weekStart = $dtstart->modify('monday this week');
        $weekIndex = 0;
        while (true) {
            $week = $weekStart->modify('+' . ($weekIndex * $rrule['interval']) . ' week');
            $occurrencesThisWeek = [];
            foreach (RRULE_DAY_MAP as $code => $name) {
                if (!in_array($code, $days, true)) continue;
                $dayDate = $week->modify($name . ' this week')->format('Y-m-d');
                $occ = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $dayDate . ' ' . $time, $dtstart->getTimezone());
                if ($occ < $dtstart) continue;
                $occurrencesThisWeek[] = $occ;
            }
            usort($occurrencesThisWeek, fn($a, $b) => $a <=> $b);
            foreach ($occurrencesThisWeek as $occ) {
                yield $occ;
            }
            $weekIndex++;
        }
    }

    if ($rrule['freq'] === 'MONTHLY') {
        $monthIndex = 0;
        while (true) {
            $cursor = $dtstart->modify('first day of this month')->modify('+' . ($monthIndex * $rrule['interval']) . ' month');
            $year = (int)$cursor->format('Y');
            $month = (int)$cursor->format('n');

            if (!empty($rrule['byday'])) {
                $candidates = [];
                foreach ($rrule['byday'] as $bd) {
                    $d = agenda_nth_weekday_of_month($year, $month, $bd['ordinal'] ?? (int)$dtstart->format('j'), $bd['day']);
                    if ($d !== null) $candidates[] = $d;
                }
                usort($candidates, fn($a, $b) => $a <=> $b);
                foreach ($candidates as $d) {
                    if ($d < $dtstart) continue;
                    yield DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $d->format('Y-m-d') . ' ' . $time, $dtstart->getTimezone());
                }
            } else {
                $d = new DateTimeImmutable(sprintf('%04d-%02d-%02d %s', $year, $month, (int)$dtstart->format('d'), $time), $dtstart->getTimezone());
                if ($d >= $dtstart) yield $d;
            }
            $monthIndex++;
        }
    }
}

/**
 * Développe un groupe (maître + overrides) en occurrences concrètes, bornées à
 * [expansionStart, expansionEnd]. COUNT/UNTIL sont respectés en comptant TOUTES les
 * occurrences depuis le tout début de la série (pas seulement celles dans la fenêtre) —
 * seule la matérialisation est bornée à la fenêtre, jamais le calcul de position.
 *
 * Priorité : override > EXDATE > nominal. Filet de sécurité anti-bug-ANCT : un override
 * dont le RECURRENCE-ID nominal ne tombe pas dans l'expansion est quand même ajouté si SA
 * PROPRE date (après redéfinition) est dans la fenêtre — un doublon visible est préférable
 * à une disparition silencieuse.
 */
function agenda_expand_recurrence(array $group, DateTimeImmutable $expansionStart, DateTimeImmutable $expansionEnd, int $hardCap = 2000): array {
    $master = $group['master'];
    $overrides = $group['overrides'];

    if ($master === null) {
        // Overrides orphelins sans maître (flux incohérent) : les inclure quand même.
        $out = [];
        foreach ($overrides as $ov) {
            if ($ov['dtstart']['dt'] >= $expansionStart && $ov['dtstart']['dt'] <= $expansionEnd) {
                $out[] = agenda_occurrence_from_vevent($ov, true);
            }
        }
        return $out;
    }

    $matchedOverrideKeys = [];

    if (empty($master['rrule'])) {
        $occurrences = [];
        if ($master['dtstart']['dt'] >= $expansionStart && $master['dtstart']['dt'] <= $expansionEnd) {
            $occurrences[] = agenda_occurrence_from_vevent($master, false);
        }
        return array_merge($occurrences, agenda_unmatched_overrides($overrides, $matchedOverrideKeys, $expansionStart, $expansionEnd));
    }

    $rrule = agenda_parse_rrule($master['rrule']);
    if ($rrule === null) {
        $occurrences = [];
        if ($master['dtstart']['dt'] >= $expansionStart && $master['dtstart']['dt'] <= $expansionEnd) {
            $occurrences[] = agenda_occurrence_from_vevent($master, false);
        }
        return array_merge($occurrences, agenda_unmatched_overrides($overrides, $matchedOverrideKeys, $expansionStart, $expansionEnd));
    }

    $exdateTimestamps = array_map(fn($ex) => $ex['dt']->getTimestamp(), $master['exdates']);
    $duration = $master['dtend']['dt']->getTimestamp() - $master['dtstart']['dt']->getTimestamp();

    $occurrences = [];
    $countSeen = 0;
    $iterations = 0;

    foreach (agenda_rrule_date_generator($master['dtstart']['dt'], $rrule) as $nominal) {
        if ($rrule['until'] !== null && $nominal > $rrule['until']) break;
        if ($rrule['count'] !== null && $countSeen >= $rrule['count']) break;
        $countSeen++;

        if (++$iterations > $hardCap) {
            agenda_log("WARN hard_cap_atteint uid={$master['uid']}");
            break;
        }

        // Le générateur produit des dates en ordre chronologique : une fois la fenêtre
        // dépassée, plus aucune date suivante ne pourra jamais y retomber. Peu importe que
        // COUNT/UNTIL ne soit pas encore épuisé — savoir si la série continue au-delà de la
        // fenêtre n'a aucune utilité ici, puisque rien de plus ne sera jamais matérialisé.
        // (Sans ce break immédiat, une série à COUNT très élevé comme le COUNT=2600 réel
        // rencontré en production itère inutilement jusqu'au hard cap à chaque exécution.)
        if ($nominal > $expansionEnd) break;
        if ($nominal < $expansionStart) continue;

        $ts = $nominal->getTimestamp();

        if (isset($overrides[$ts])) {
            $occurrences[] = agenda_occurrence_from_vevent($overrides[$ts], true, $master);
            $matchedOverrideKeys[$ts] = true;
            continue;
        }

        if (in_array($ts, $exdateTimestamps, true)) {
            continue;
        }

        $occ = $master;
        $occ['dtstart'] = ['dt' => $nominal, 'all_day' => $master['dtstart']['all_day']];
        $occ['dtend'] = ['dt' => $nominal->modify("+{$duration} seconds"), 'all_day' => $master['dtend']['all_day']];
        $occurrences[] = agenda_occurrence_from_vevent($occ, false);
    }

    $occurrences = array_merge($occurrences, agenda_unmatched_overrides($overrides, $matchedOverrideKeys, $expansionStart, $expansionEnd));

    usort($occurrences, fn($a, $b) => $a['start'] <=> $b['start']);
    return $occurrences;
}

function agenda_unmatched_overrides(array $overrides, array $matchedKeys, DateTimeImmutable $expansionStart, DateTimeImmutable $expansionEnd): array {
    $out = [];
    foreach ($overrides as $ts => $ov) {
        if (isset($matchedKeys[$ts])) continue;
        if ($ov['dtstart']['dt'] >= $expansionStart && $ov['dtstart']['dt'] <= $expansionEnd) {
            $out[] = agenda_occurrence_from_vevent($ov, true);
        }
    }
    return $out;
}

function agenda_occurrence_from_vevent(array $v, bool $isOverride, ?array $master = null): array {
    return [
        'uid' => $v['uid'],
        'summary' => $v['summary'] !== '' ? $v['summary'] : ($master['summary'] ?? ''),
        'description' => $v['description'] !== '' ? $v['description'] : ($master['description'] ?? ''),
        'location' => $v['location'] !== '' ? $v['location'] : ($master['location'] ?? ''),
        'start' => $v['dtstart']['dt'],
        'end' => $v['dtend']['dt'],
        'all_day' => $v['dtstart']['all_day'],
        'recurring' => $master !== null || $isOverride,
        'recurrence_override' => $isOverride,
    ];
}

// ── Fenêtre ───────────────────────────────────────────────────────────────

function agenda_compute_window(DateTimeImmutable $now, int $pastDays = 90, string $futureSpec = 'P12M', int $bufferDays = 7): array {
    $displayStart = $now->modify("-{$pastDays} days");
    $displayEnd = $now->add(new DateInterval($futureSpec));
    return [
        'display_start' => $displayStart,
        'display_end' => $displayEnd,
        'expansion_start' => $displayStart->modify("-{$bufferDays} days"),
        'expansion_end' => $displayEnd->modify("+{$bufferDays} days"),
    ];
}

/** Filtre final sur des tableaux (start = string ISO ou DateTimeImmutable), appliqué à TOUS les événements. */
function agenda_filter_window(array $events, DateTimeImmutable $now, int $pastDays = 90, string $futureSpec = 'P12M'): array {
    $start = $now->modify("-{$pastDays} days");
    $end = $now->add(new DateInterval($futureSpec));
    return array_values(array_filter($events, function ($e) use ($start, $end) {
        $d = $e['start'] instanceof DateTimeImmutable ? $e['start'] : new DateTimeImmutable($e['start']);
        return $d >= $start && $d <= $end;
    }));
}

// ── Fetch, fusion, orchestrateur ──────────────────────────────────────────

function agenda_fetch_feed(string $label, string $url): ?string {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_USERAGENT => 'AgendaCommissionsAggregator/1.0 (+https://courson-monteloup.fr/)',
    ]);
    $body = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    // Pas de curl_close() : sans effet depuis PHP 8.0, ne fait que produire un
    // avertissement de dépréciation en PHP 8.5+ (le handle est libéré par le GC).

    if ($body === false || $httpCode >= 400 || trim((string)$body) === '') {
        agenda_log("FETCH_FAIL label={$label} url={$url} httpCode={$httpCode} curlError={$curlError}");
        return null;
    }
    return $body;
}

function agenda_derive_commission_name_from_url(string $url): string {
    $base = basename(parse_url($url, PHP_URL_PATH) ?? $url);
    $base = preg_replace('/\.ics$/i', '', $base);
    $base = str_replace(['-', '_'], ' ', $base);
    return ucfirst($base);
}

function agenda_process_feed(string $label, string $url, array $window, ?string $displayName = null): ?array {
    $raw = agenda_fetch_feed($label, $url);
    if ($raw === null) return null;

    $parsed = agenda_parse_ics($raw);
    if ($parsed === null) {
        agenda_log("PARSE_FAIL label={$label} url={$url}");
        return null;
    }

    // display_name (configuré dans feeds.php) prime sur X-WR-CALNAME : le nom du calendrier
    // ANCT est souvent un identifiant technique bref ("travaux"), pas le nom présentable
    // voulu sur la page publique ("Commission travaux et grands projets").
    $commission = $displayName ?? $parsed['calname'] ?? agenda_derive_commission_name_from_url($url);
    $color = $parsed['color'] ?? '#888888';

    $groups = agenda_group_vevents_by_uid($parsed['vevents']);
    $events = [];
    foreach ($groups as $uid => $group) {
        $occurrences = agenda_expand_recurrence($group, $window['expansion_start'], $window['expansion_end']);
        foreach ($occurrences as $occ) {
            $events[] = [
                // L'id et le suivi de résilience s'appuient sur $label (stable, défini dans
                // feeds.php), jamais sur $commission (nom d'AFFICHAGE, qui peut être renommé
                // à tout moment sans que ça doive faire réapparaître/dupliquer un événement).
                'id' => "{$label}:{$uid}:" . $occ['start']->format('c'),
                'uid' => $uid,
                'feed_label' => $label,
                'commission' => $commission,
                'color' => $color,
                'title' => $occ['summary'],
                'start' => $occ['start']->format('c'),
                'end' => $occ['end']->format('c'),
                'all_day' => $occ['all_day'],
                'location' => $occ['location'],
                'description' => $occ['description'],
                'recurring' => $occ['recurring'],
                'recurrence_override' => $occ['recurrence_override'],
                '_start_dt' => $occ['start'],
            ];
        }
    }

    return ['commission' => $commission, 'color' => $color, 'label' => $label, 'events' => $events];
}

/**
 * Fusionne existant + entrant. Les événements existants dont le FLUX (feed_label, stable —
 * jamais le nom d'affichage "commission", qui peut être renommé sans changer d'identité) a
 * échoué ce run sont conservés (résilience). Dédoublonnage par id, l'entrant écrase
 * l'existant en cas de collision.
 */
function agenda_merge(array $existingEvents, array $incomingEvents, array $succeededLabels, DateTimeImmutable $now): array {
    $kept = array_filter($existingEvents, fn($e) => !in_array($e['feed_label'] ?? null, $succeededLabels, true));

    $byId = [];
    foreach (array_merge($kept, $incomingEvents) as $e) {
        $byId[$e['id']] = $e;
    }

    return agenda_filter_window(array_values($byId), $now);
}

function agenda_run(string $dataFile, string $feedsFile): void {
    $now = new DateTimeImmutable('now', new DateTimeZone(DEFAULT_TZID));
    $window = agenda_compute_window($now);

    $existing = [];
    if (file_exists($dataFile)) {
        $decoded = json_decode(file_get_contents($dataFile), true);
        if (is_array($decoded) && isset($decoded['events'])) $existing = $decoded['events'];
    }

    $feeds = file_exists($feedsFile) ? require $feedsFile : [];

    $incoming = [];
    $succeeded = [];
    foreach ($feeds as $feed) {
        $result = agenda_process_feed($feed['label'], $feed['url'], $window, $feed['display_name'] ?? null);
        if ($result === null) continue;
        $succeeded[] = $result['label'];
        $incoming = array_merge($incoming, $result['events']);
        agenda_log("FEED_OK label={$feed['label']} commission={$result['commission']} events=" . count($result['events']));
    }

    // '_start_dt' ne sert qu'en interne (tri), jamais écrit dans le JSON final.
    $stripInternal = function (array $events): array {
        return array_map(function ($e) { unset($e['_start_dt']); return $e; }, $events);
    };

    $merged = agenda_merge($stripInternal($existing), $stripInternal($incoming), $succeeded, $now);
    usort($merged, fn($a, $b) => $a['start'] <=> $b['start']);

    $commissions = [];
    foreach ($merged as $e) {
        $key = $e['commission'] . '|' . $e['color'];
        $commissions[$key] = ['name' => $e['commission'], 'color' => $e['color']];
    }

    $output = [
        'generated_at' => $now->format('c'),
        'window' => [
            'past_days' => 90,
            'future_months' => 12,
            'start' => $window['display_start']->format('Y-m-d'),
            'end' => $window['display_end']->format('Y-m-d'),
        ],
        'commissions' => array_values($commissions),
        'events' => $merged,
    ];

    file_put_contents($dataFile, json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    agenda_log('RUN_OK events=' . count($merged));
}

// ── Point d'entrée : seulement si le fichier est exécuté directement (jamais au require) ──

$isDirectRun = isset($_SERVER['argv'][0]) && realpath($_SERVER['argv'][0]) === __FILE__;
if ($isDirectRun) {
    agenda_run(__DIR__ . '/../data/agenda.json', __DIR__ . '/feeds.php');
}
