<?php
/**
 * Weissware Cloud - die Aktionen des Reiters Test
 *
 * Die Selbstpruefung beantwortet OHNE Loxone und ohne Weissware-Konto, ob die
 * Einrichtung traegt. Was sich nur mit Geraet pruefen liesse, wird als
 * solches benannt statt geraten.
 */

/** Eine Zeile der Selbstpruefung. $stand: 1 = ja, 0 = nein, -1 = Hinweis. */
function ww_pruefzeile($stand, $frage, $antwort)
{
    return array('stand' => $stand, 'frage' => $frage, 'antwort' => $antwort);
}

/**
 * Die Themen, die zum LEBENSZEICHEN gehoeren.
 *
 * Regeln/07, Hausstandard vom 03.09.2026: "Das Lebenszeichen ist nie
 * retained - retained zeigte es immer 'lebt'; es traegt den Zeitstempel."
 * 'ok' gehoert dazu, seit der Hausherr am 18.09.2026 entschieden hat: ok
 * ist nie retained (Regeln/07 Abschnitt 3). Bis 0.9.27 stand hier nur 'ts',
 * weil die Regel sich ueber 'ok' widersprach und die Linie es retained
 * fuehrte (gemessen: "retain weissware/ok 1", Pruefung-Weissware-0.9.28,
 * Fall R1).
 *
 * Seit der Entscheidung vom 19.09.2026 (Hausherr, Regeln/07 Abschnitt 3)
 * gehoeren alle Aussagen ueber den Zustand des DIENSTES dazu: fehler_folge,
 * ausfaelle und die drei ausfall/<anbieter>. Bis 0.9.28 standen sie hier
 * nicht, und beide Tabellen fuehrten sie retained (gemessen: "retain
 * weissware/fehler_folge 0", Pruefung-Weissware-0.9.29, messe_retain.sh,
 * Fall R1). Die Geraetezustaende bleiben retained und gehoeren nicht hierher.
 */
function ww_lebenszeichen_themen()
{
    // geraetN/ok und geraetN/ts: je Geraet, fluechtig (Bauliste C5, 02.10.2026).
    // Gruppe 44 (0.9.44): zaehler (B1) und die Startlogik je Geraet (E5e) - Dienstaussagen, fluechtig.
    return array('ts', 'ok', 'fehler_folge', 'ausfaelle',
                 'ausfall/homeconnect', 'ausfall/miele', 'ausfall/smartthings',
                 'geraetN/ok', 'geraetN/ts', 'zaehler', 'geraetN/auto_wartet', 'geraetN/auto_grund');
}

/**
 * Geht das Lebenszeichen wirklich fluechtig hinaus - in BEIDEN Tabellen?
 *
 * Diese Zeile ist noetig, weil die Zeile "Stimmen die beiden Retain-Tabellen
 * ueberein?" nur die Tabellen GEGENEINANDER haelt: bis 0.9.25 sagten beide
 * dasselbe, und beide sagten es falsch. Am 18.09.2026 am UDP-Eingang gemessen
 * (Bestand-2026-09-18/klasse-E, Abschnitt 4a): "retain weissware/ts ...".
 *
 * Rueckgabe: 'ab' = die beanstandeten Stellen, 'unlesbar' = die Tabelle des
 * Dienstes war nicht zu lesen (dann ist die Antwort "nicht feststellbar",
 * nicht "in Ordnung").
 */
function ww_test_lebenszeichen()
{
    $php = ww_mqtt_retain();
    $py  = ww_py_retain();
    $ab = array();
    foreach (ww_lebenszeichen_themen() as $t) {
        if (!empty($php[$t])) {
            $ab[] = 'Oberflaeche: ' . $t;
        }
        if (is_array($py) && !empty($py[$t])) {
            $ab[] = 'Dienst: ' . $t;
        }
    }
    return array('ab' => $ab, 'unlesbar' => ($py === null));
}

/**
 * Liest eine Python-Tabelle statisch aus bin/weissware.py.
 *
 * Was statisch liest, muss auch statisch vergleichen - deshalb wird hier
 * NICHT das laufende Python befragt, sondern die Datei gelesen.
 * Rueckgabe: Liste der Schluessel, oder null wenn die Datei fehlt.
 */
function ww_py_tabelle($anfang, $muster)
{
    $datei = ww_paths()['bindir'] . '/weissware.py';
    if (!is_file($datei)) {
        return null;
    }
    $q = (string) @file_get_contents($datei);
    $i = strpos($q, $anfang);
    if ($i === false) {
        return null;
    }
    $rest = substr($q, $i);
    /* Der FRUEHERE der beiden Endmarker gilt. Wer nur auf "\n)" prueft und ihn
     * nimmt, wenn er da ist, laeuft bei einem Verzeichnis (das auf "\n}"
     * endet) bis zur naechsten schliessenden Klammer irgendwo weiter unten -
     * und liest dann die halbe Datei mit. Aufgefallen an einer Prueffzeile,
     * die daraufhin Zustandsnamen als fehlende Vorgabewerte meldete: ein rotes
     * Kreuz, das nichts bedeutet. */
    $kandidaten = array();
    foreach (array("\n)", "\n}") as $marke) {
        $pos = strpos($rest, $marke);
        if ($pos !== false) {
            $kandidaten[] = $pos;
        }
    }
    if (!$kandidaten) {
        return null;
    }
    $ende = min($kandidaten);
    preg_match_all($muster, substr($rest, 0, $ende), $m);
    return $m[1];
}

/**
 * Themenliste gegen Sendecode (NEU 0.9.46 als eigene Funktion).
 *
 * Der Dienst sendet die Themen je Geraet auf ZWEI Wegen: die Zustaende ueber
 * MQTT_FELDER, das Lebenszeichen je Geraet und die Startlogik ueber das
 * Grund-Verzeichnis (grund["geraet%s/auto_wartet" % nummer] = ...). Bis
 * 0.9.45 las die Pruefzeile nur MQTT_FELDER und meldete deshalb seit der
 * Gruppe 44 "Abweichung: auto_wartet, auto_grund", obwohl beide gesendet
 * werden. Dieselbe Nachrechnung steht in Werkzeuge/ww_pruefen.py.
 *
 * Rueckgabe: null = bin/weissware.py nicht lesbar; sonst 'ab' (Themen, die
 * nur eine Seite kennt) und 'anzahl' (Themen je Geraet im Sendecode).
 */
function ww_test_themen()
{
    $py_felder = ww_py_tabelle('MQTT_FELDER = (', '/"([a-z_]+)"/');
    if ($py_felder === null) {
        return null;
    }
    $q = (string) @file_get_contents(ww_paths()['bindir'] . '/weissware.py');
    /* Nur Zeilen, die mit der Zuweisung BEGINNEN - eine auskommentierte
     * Zeile ("# grund[...] = ...") sendet nichts und darf nicht zaehlen
     * (geeicht: auskommentiertes auto_grund -> "Abweichung: auto_grund"). */
    preg_match_all('/^[ \t]*grund\["geraet%s\/([a-z_]+)" % nummer\]\s*=/m', $q, $m);
    $gesendet = array_values(array_unique(array_merge($py_felder, $m[1])));
    $doku = array();
    foreach (array_keys(ww_mqtt_themen()) as $t) {
        if (strpos($t, 'geraetN/') === 0) {
            $doku[] = substr($t, strlen('geraetN/'));
        }
    }
    $ab = array_values(array_merge(array_diff($gesendet, $doku), array_diff($doku, $gesendet)));
    return array('ab' => $ab, 'anzahl' => count($gesendet));
}

/** $offen: ist der Reiter Test die geladene Seite? Nur dann fragen die
 *  Zeilen der Ausgabearten Alexa-NG und Chromecast 4 Lox NG die Gegenstelle
 *  (Bauliste A1) - sonst kostete jeder Seitenaufbau bis zu 10 s. */
function ww_pruefungen($offen = false)
{
    $p = ww_paths();
    $cfg = ww_config();
    $z = ww_zugang();
    $zeilen = array();

    /* Erste Zeile: ein ECHTER Aufruf des eigenen Endpunkts. Alle uebrigen
     * Zeilen sehen sich Dateien an; nur diese spricht die Stelle an, an der
     * das Plugin bei getrennten Baeumen mit HTTP 500 stirbt, ohne dass es
     * jemand merkt. Drei Ausgaenge - "nicht feststellbar" ist ein Hinweis,
     * kein Kreuz. */
    $ep = ww_endpunkt_pruefen();
    $zeilen[] = ww_pruefzeile((int) $ep['stand'], ww_t('TEST.F_ENDPUNKT'),
        ww_e($ep['text']) . ($ep['alter'] > 0
            ? ' <span class="sm-hilfe">(' . sprintf(ww_t('TEST.A_EP_ALTER'), (int) $ep['alter']) . ')</span>'
            : ''));

    /* Oberflaeche und Dienst muessen dieselben Vorgabewerte fuehren. Ein
     * Schluessel, den nur eine Seite kennt, faellt sonst erst auf, wenn ein
     * Wert unerklaerlich auf die Werkseinstellung zurueckspringt. */
    $py_vorgaben = ww_py_tabelle('VORGABEN = {', '/"([a-z_]+)":/');
    if ($py_vorgaben === null) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_VORGABEN'), ww_t('TEST.A_VORGABEN_UNLESBAR'));
    } else {
        $fehlen = array_diff($py_vorgaben, array_keys(ww_vorgaben()));
        $zeilen[] = ww_pruefzeile($fehlen ? 0 : 1, ww_t('TEST.F_VORGABEN'),
            $fehlen ? sprintf(ww_t('TEST.A_VORGABEN_FEHLEN'), ww_e(implode(', ', $fehlen)))
                    : sprintf(ww_t('TEST.A_VORGABEN_OK'), count($py_vorgaben)));
    }

    /* Themenliste gegen Sendecode. Bei Renault nannten Oberflaeche, Baustein-
     * Liste und Importdatei fuenf Themen, die der Sendecode nie
     * veroeffentlicht hat - der Anwender bekam virtuelle Eingaenge, die
     * dauerhaft auf 0 standen, ohne Fehlermeldung. Seit 0.9.46 zaehlen die
     * Themen aus dem Grund-Verzeichnis mit (ww_test_themen()). */
    $th = ww_test_themen();
    if ($th === null) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_THEMEN'), ww_t('TEST.A_THEMEN_UNLESBAR'));
    } else {
        $zeilen[] = ww_pruefzeile($th['ab'] ? 0 : 1, ww_t('TEST.F_THEMEN'),
            $th['ab'] ? sprintf(ww_t('TEST.A_THEMEN_AB'), ww_e(implode(', ', $th['ab'])))
                      : sprintf(ww_t('TEST.A_THEMEN_OK'), $th['anzahl']));
    }

    /* Stimmen die beiden Retain-Tabellen ueberein?
     *
     * Retain wird je Themenstamm entschieden (Regeln/07). Die Entscheidung
     * steht an ZWEI Stellen - in ww_mqtt_retain() hier und in RETAIN in
     * bin/weissware.py -, weil die Oberflaeche sie anzeigen und der Dienst
     * sie anwenden muss. Zwei Tabellen sind zwei Wahrheiten; diese Zeile
     * haelt sie samt der Themenliste gegeneinander.
     *
     * Geeicht durch Rueckbau: ein entfernter Eintrag und ein gekippter Wert
     * machen sie rot und nennen den Namen. */
    $rt_php = ww_mqtt_retain();
    $rt_py  = ww_py_retain();
    $rt_th  = array_keys(ww_mqtt_themen());
    if ($rt_py === null) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_RETAIN'), ww_t('TEST.A_RETAIN_UNLESBAR'));
    } else {
        $rt_ab = array_merge(
            array_diff(array_keys($rt_php), array_keys($rt_py)),
            array_diff(array_keys($rt_py), array_keys($rt_php)),
            array_diff($rt_th, array_keys($rt_php)),
            array_diff(array_keys($rt_php), $rt_th));
        foreach ($rt_php as $rt_k => $rt_v) {
            if (array_key_exists($rt_k, $rt_py) && $rt_py[$rt_k] !== $rt_v) {
                $rt_ab[] = $rt_k;
            }
        }
        $rt_ab = array_values(array_unique($rt_ab));
        $zeilen[] = ww_pruefzeile($rt_ab ? 0 : 1, ww_t('TEST.F_RETAIN'),
            $rt_ab ? sprintf(ww_t('TEST.A_RETAIN_AB'), ww_e(implode(', ', $rt_ab)))
                   : sprintf(ww_t('TEST.A_RETAIN_OK'),
                             count(array_filter($rt_php)), count($rt_php)));
    }

    /* Geht das Lebenszeichen nie zurueckbehalten hinaus?
     *
     * Die Zeile darueber vergleicht die beiden Tabellen nur miteinander und
     * bleibt gruen, wenn beide dasselbe Falsche sagen - genau so war es bis
     * 0.9.25 bei 'ts'. Diese Zeile misst gegen die Regel, nicht gegen die
     * andere Tabelle. Geeicht durch Rueckbau: 'ts' => true in einer der
     * beiden Tabellen macht sie rot und nennt, welche. */
    $lz = ww_test_lebenszeichen();
    if ($lz['unlesbar']) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_LEBENSZEICHEN'),
            ww_t('TEST.A_RETAIN_UNLESBAR'));
    } else {
        $zeilen[] = ww_pruefzeile($lz['ab'] ? 0 : 1, ww_t('TEST.F_LEBENSZEICHEN'),
            $lz['ab'] ? sprintf(ww_t('TEST.A_LEBENSZEICHEN_AB'),
                                ww_e(implode(', ', $lz['ab'])))
                      : sprintf(ww_t('TEST.A_LEBENSZEICHEN_OK'),
                                ww_e(implode(', ', ww_lebenszeichen_themen()))));
    }

    list($sb_ok, $sb_satz) = schaubild_pruefzeile(require __DIR__ . '/schaubild_linie.php');
    $zeilen[] = ww_pruefzeile($sb_ok ? 1 : 0, ww_t('SCHAUBILD.PRUEFUNG'), ww_e($sb_satz));

    /* Reiterleiste, Bereiche und Positivliste fuehren dieselben Namen.
     * Fehlt einer in der Positivliste, ist der Reiter sichtbar und anklickbar
     * - aber nach jedem Absenden springt die Seite zurueck auf Einstellungen.
     * Die Leiste steht ausgeschrieben da, damit hausstandard_pruefen.py sie
     * sieht; diese Zeile misst nach, dass die drei Stellen zusammenpassen. */
    $eig = @file_get_contents(__DIR__ . '/index.php');
    if ($eig === false) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_REITER'), ww_t('TEST.A_REITER_UNLESBAR'));
    } else {
        preg_match_all('/data-ziel="tab-([a-z0-9]+)"/', $eig, $mL);
        preg_match_all('/class="sm-seite[^"]*"[^>]*id="tab-([a-z0-9]+)"/', $eig, $mB);
        // Die Positivliste steht als erzeugtes Muster in der Datei.
        preg_match('/\$ww_reiter_ids\s*=\s*array\(([^)]*)\)/', $eig, $mP);
        preg_match_all("/'tab-([a-z0-9]+)'/", isset($mP[1]) ? $mP[1] : '', $mPl);
        $leiste = $mL[1];
        $flaechen = $mB[1];
        $liste = $mPl[1];
        sort($leiste); sort($flaechen); sort($liste);
        $gleich = ($leiste === $flaechen && $leiste === $liste && $leiste !== array());
        $zeilen[] = ww_pruefzeile($gleich ? 1 : 0, ww_t('TEST.F_REITER'),
            $gleich ? sprintf(ww_t('TEST.A_REITER_OK'), count($leiste))
                    : sprintf(ww_t('TEST.A_REITER_AB'), count($leiste),
                              count($flaechen), count($liste)));
    }

    /* Vorlage und Statuszeile fuehren dieselben Feldnamen.
     * Die Statuszeile ist ein von Hand geschriebenes printf, die Vorlage
     * entsteht aus ww_status_felder() - zwei Stellen, die auseinanderlaufen
     * koennen. Bei der Waermepumpe legte die Vorlage 20 Eingaenge an, die
     * Zeile lieferte 17, und die drei fehlenden standen dauerhaft auf 0. */
    /* Kandidatenliste, keine feste Ebenenzahl. Installiert liegen
     * htmlauth/ und html/ in GETRENNTEN Baeumen:
     *   <home>/webfrontend/htmlauth/plugins/<ordner>/ww_test.php
     *   <home>/webfrontend/html/plugins/<ordner>/index.php
     * dirname(__DIR__).'/html/index.php' trifft nur im ausgepackten
     * Archiv. Bis 0.9.17 stand genau das hier - diese Pruefzeile
     * konnte auf keiner Installation je etwas messen und meldete
     * dort dauerhaft "nicht feststellbar". */
    $ep_p = ww_paths();
    $ep_datei = '';
    /* Der Installationspfad nur MIT Wurzel. Bis 0.9.29 stand er ohne
     * Pruefung an erster Stelle; ohne Wurzel hiess er
     * /webfrontend/html/plugins/<ordner>/index.php ab der Laufwerkswurzel,
     * und die Pruefzeile las eine fremde Datei (gemessen,
     * Pruefung-Weissware-0.9.30, Fall T4). */
    $ep_kandidaten = array();
    if ($ep_p['home'] !== '') {
        $ep_kandidaten[] = $ep_p['home'] . '/webfrontend/html/plugins/' . $ep_p['plugin'] . '/index.php';
    }
    $ep_kandidaten[] = dirname(dirname(__DIR__)) . '/html/plugins/' . basename(__DIR__) . '/index.php';
    $ep_kandidaten[] = dirname(__DIR__) . '/html/index.php';
    foreach ($ep_kandidaten as $ep_k) {
        if (is_file($ep_k)) {
            $ep_datei = $ep_k;
            break;
        }
    }
    $ep_q = ($ep_datei !== '') ? (string) @file_get_contents($ep_datei) : '';
    if ($ep_q === '') {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_FELDER'), ww_t('TEST.A_FELDER_UNLESBAR'));
    } else {
        // Nur die Formatzeichenkette der Statuszeile ansehen, nicht die Datei.
        $zeile = '';
        if (preg_match('/printf\("(WEISSWARE;.*?)\\\\n"/s', $ep_q, $mZ)) {
            $zeile = preg_replace('/"\s*\.\s*"/', '', $mZ[1]);
        }
        preg_match_all('/([A-Z]+)=%/', $zeile, $mF);
        $inZeile = $mF[1];
        $inVorlage = array_keys(ww_status_felder());
        $fehlt = array_merge(array_diff($inVorlage, $inZeile), array_diff($inZeile, $inVorlage));
        $zeilen[] = ww_pruefzeile($zeile === '' ? -1 : ($fehlt ? 0 : 1), ww_t('TEST.F_FELDER'),
            $zeile === '' ? ww_t('TEST.A_FELDER_UNLESBAR')
                : ($fehlt ? sprintf(ww_t('TEST.A_FELDER_AB'), ww_e(implode(', ', $fehlt)))
                          : sprintf(ww_t('TEST.A_FELDER_OK'), count($inVorlage))));

        /* Jedes Suchmuster ist eindeutig. Loxone sucht woertlich und nimmt den
         * ERSTEN Treffer: steckt 'ALTER=' auch in 'SOLLALTER=', bekommt der
         * Baustein den falschen Wert. Geprueft wird paarweise. */
        $doppelt = array();
        foreach ($inVorlage as $a) {
            foreach ($inVorlage as $b) {
                if ($a !== $b && strpos($b . '=', $a . '=') !== false) {
                    $doppelt[] = $a . ' in ' . $b;
                }
            }
        }
        $zeilen[] = ww_pruefzeile($doppelt ? 0 : 1, ww_t('TEST.F_MUSTER'),
            $doppelt ? sprintf(ww_t('TEST.A_MUSTER_AB'), ww_e(implode(', ', $doppelt)))
                     : sprintf(ww_t('TEST.A_MUSTER_OK'), count($inVorlage)));
    }

    /* War die Konfiguration heil, als dieser Seitenaufbau begann?
     *
     * Gefragt wird ww_konfig_lage(), nicht die Datei: der erste Aufruf von
     * ww_config() in diesem Prozess heilt sie aus der Zweitschrift, und eine
     * Zeile, die danach nachsieht, faende immer eine heile Datei und meldete
     * "in Ordnung". Der Bediener erfuehre nie, dass etwas war - nur das
     * Protokoll wuesste es. Ein geheilter Schaden ist kein Nicht-Schaden:
     * die Zweitschrift kann aelter sein als das, was verlorenging, und die
     * Ursache (volles Dateisystem, Stromausfall beim Schreiben) besteht fort.
     * Regeln/05, Anlass Robonect 1.1.0. */
    $lagen = array(
        'ok'                       => array(1,  'TEST.A_KONFIG_OK'),
        'neu'                      => array(-1, 'TEST.A_KONFIG_NEU'),
        'leer'                     => array(-1, 'TEST.A_KONFIG_LEER'),
        'aus_zweitschrift'         => array(-1, 'TEST.A_KONFIG_AUS_ZWEITSCHRIFT'),
        'kaputt_geheilt'           => array(0,  'TEST.A_KONFIG_KAPUTT_GEHEILT'),
        'kaputt_ohne_zweitschrift' => array(0,  'TEST.A_KONFIG_KAPUTT_OHNE'),
    );
    $lage = ww_konfig_lage();
    if (isset($lagen[$lage])) {
        list($stand, $schluessel) = $lagen[$lage];
        $text = ww_t($schluessel);
        if ($lage === 'kaputt_geheilt' || $lage === 'kaputt_ohne_zweitschrift') {
            $text = sprintf($text, ww_e(basename($p['config']) . '.kaputt'));
        }
        $zeilen[] = ww_pruefzeile($stand, ww_t('TEST.F_KONFIG'), $text);
    } else {
        // 'unbekannt' - die Lage wird in ww_selbstheilung() gesetzt, und die
        // laeuft nur bei ww_config(true). "Konnte nicht pruefen" ist ein
        // eigener Ausgang, kein gruener Haken.
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_KONFIG'), ww_t('TEST.A_KONFIG_UNBEKANNT'));
    }

    /* Gibt es eine Zweitschrift? Sie liegt NEBEN dem Konfigordner, damit sie
     * ein Update uebersteht. Eine Neuinstallation legt sie beiseite
     * (preinstall.sh, Bauliste I1, Entscheidung Nr. 1). */
    $zw = is_file($p['sicherung']);
    $zeilen[] = ww_pruefzeile($zw ? 1 : -1, ww_t('TEST.F_ZWEITSCHRIFT'),
        $zw ? sprintf(ww_t('TEST.A_ZWEITSCHRIFT_DA'), ww_e(basename($p['sicherung'])))
            : ww_t('TEST.A_ZWEITSCHRIFT_FEHLT'));

    // Laeuft gerade ein Mitschnitt? Ein Hinweis, kein Befund - aber er darf
    // nicht unbemerkt weiterlaufen.
    $rest = ww_mitschnitt_rest();
    if ($rest > 0) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_MITSCHNITT'),
            sprintf(ww_t('TEST.A_MITSCHNITT_LAEUFT'), $rest));
    }

    $venv = $p['bindir'] . '/venv/bin/python3';
    $zeilen[] = ww_pruefzeile(is_file($venv) ? 1 : 0, ww_t('TEST.F_VENV'),
        is_file($venv) ? $venv : ww_t('TEST.A_VENV_FEHLT'));

    // requests verlangt Python 3.9 oder neuer. Das ist auf jedem
    // LoxBerry erfuellt, den es heute gibt (Debian 12 liefert 3.11) - die
    // Zeile bleibt trotzdem stehen, damit man es schwarz auf weiss hat.
    $pyv = ww_python_fassung();
    $pyok = 0;
    if ($pyv !== '') {
        $teile = explode('.', $pyv);
        $pyok = ((int) $teile[0] > 3 || ((int) $teile[0] === 3 && (int) $teile[1] >= 9)) ? 1 : 0;
    }
    $zeilen[] = ww_pruefzeile($pyv === '' ? 0 : $pyok, ww_t('TEST.F_PYTHON'),
        $pyv !== '' ? ww_e($pyv) . ($pyok ? '' : ' &mdash; ' . ww_t('TEST.A_PYTHON_ZU_ALT'))
                    : ww_t('TEST.A_PYTHON_UNBEKANNT'));

    $fassung = ww_bibliothek_fassung();
    $zeilen[] = ww_pruefzeile($fassung !== '' ? 1 : 0, ww_t('TEST.F_LIB'),
        $fassung !== '' ? 'requests ' . ww_e($fassung) : ww_t('TEST.A_LIB_FEHLT'));

    $pid = ww_dienst_pid();
    $zeilen[] = ww_pruefzeile($pid > 0 ? 1 : (ww_dienst_soll() ? 0 : -1), ww_t('TEST.F_DIENST'),
        $pid > 0 ? ww_t('TEST.A_DIENST_LAEUFT') . ' ' . $pid
                 : (ww_dienst_soll() ? ww_t('TEST.A_DIENST_SOLL_TOT') : ww_t('TEST.A_DIENST_GESTOPPT')));

    /* Laeuft gerade eine Aktualisierung? Solange die Marke liegt, weist
     * bin/dienst.sh jeden Start ab - auch den ueber die Knoepfe im Reiter
     * Einstellungen. Ohne diese Zeile gaebe es die Regel, aber nichts, was
     * sie sichtbar macht (Hausregeln 6). Drei Ausgaenge, drei Saetze; die
     * liegengebliebene Marke ist ein Kreuz, die laufende Aktualisierung nur
     * ein Hinweis. */
    list($mk_liegt, $mk_gueltig, $mk_alter) = ww_upgrade_marke();
    if (!$mk_liegt) {
        $zeilen[] = ww_pruefzeile(1, ww_t('TEST.F_UPGRADE_MARKE'), ww_t('TEST.A_UPGRADE_KEINE'));
    } elseif ($mk_gueltig) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_UPGRADE_MARKE'),
            sprintf(ww_t('TEST.A_UPGRADE_LAEUFT'), (int) $mk_alter));
    } else {
        $zeilen[] = ww_pruefzeile(0, ww_t('TEST.F_UPGRADE_MARKE'),
            sprintf(ww_t('TEST.A_UPGRADE_ALT'), ww_e(ww_paths()['plugin'] . '.upgrade_laeuft')));
    }

    // Je Anbieter eine Zeile - eingeschaltet, Zugangsdaten da, angemeldet.
    $anbieter = array(
        array('hc_ein', 'homeconnect', 'Home Connect', $z['hc_client_id'] !== '', 1),
        array('miele_ein', 'miele', 'Miele', $z['miele_client_id'] !== '', 1),
        array('st_ein', 'smartthings', 'SmartThings', $z['st_laenge'] > 0, 0),
    );
    $eins = 0;
    foreach ($anbieter as $a) {
        list($schalter, $schluessel, $titel, $hat_daten, $braucht_anmeldung) = $a;
        if (empty($cfg[$schalter])) {
            continue;
        }
        $eins++;
        $zeilen[] = ww_pruefzeile($hat_daten ? 1 : 0,
            sprintf(ww_t('TEST.F_ZUGANG'), $titel),
            $hat_daten ? ww_t('TEST.A_ZUGANG_DA') : ww_t('TEST.A_ZUGANG_FEHLT'));
        if ($braucht_anmeldung) {
            $an = ww_angemeldet($schluessel);
            /* Nachfassung 30.10.2026: "ja, der Dienst erneuert sich selbst"
             * stand auch da, als die Erneuerung seit Tagen scheiterte - dieselbe
             * Bewertung wie im Abschnitt Anmeldung (ww_erneuerung_scheitert()). */
            $fehl = $an ? ww_erneuerung_scheitert($schluessel) : 0;
            $zeilen[] = ww_pruefzeile(($an && !$fehl) ? 1 : 0,
                sprintf(ww_t('TEST.F_ANGEMELDET'), $titel),
                $fehl ? ww_t($fehl === 2 ? 'EINST.ERNEUERUNG_RUHT' : 'EINST.ERNEUERUNG_SCHEITERT')
                    : ($an ? ww_t('TEST.A_ANGEMELDET') : ww_t('TEST.A_NICHT_ANGEMELDET')));
        } else {
            $zeilen[] = ww_pruefzeile(-1, sprintf(ww_t('TEST.F_ANGEMELDET'), $titel),
                ww_t('TEST.A_ST_TOKEN'));
        }
    }
    $zeilen[] = ww_pruefzeile($eins > 0 ? 1 : 0, ww_t('TEST.F_ANBIETER'),
        $eins > 0 ? sprintf(ww_t('TEST.A_ANBIETER'), $eins) : ww_t('TEST.A_KEIN_ANBIETER'));

    /* Angemeldet UND eingeschaltet sind zwei Dinge. Wer sich anmeldet und den
     * Haken vergisst, sieht in den Zeilen darueber nichts davon - die Schleife
     * oben ueberspringt ausgeschaltete Anbieter -, und der Dienst weigert sich
     * zu starten mit "kein Anbieter eingeschaltet". Diese Zeile nennt den Fall
     * beim Namen. Ein Hinweis, kein Kreuz: es kann Absicht sein. */
    $stumm = array();
    foreach (array('homeconnect' => 'hc_ein', 'miele' => 'miele_ein') as $ww_a => $ww_s) {
        if (empty($cfg[$ww_s]) && ww_angemeldet($ww_a)) {
            $stumm[] = $ww_a;
        }
    }
    if ($stumm) {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_ANGEMELDET_AUS'),
            sprintf(ww_t('TEST.A_ANGEMELDET_AUS'), ww_e(implode(', ', $stumm))));
    }

    $rechte = is_file($p['zugang']) ? (fileperms($p['zugang']) & 0777) : -1;
    $zeilen[] = ww_pruefzeile(($rechte >= 0 && ($rechte & 0077) === 0) ? 1 : 0,
        ww_t('TEST.F_RECHTE'),
        $rechte >= 0 ? '0' . decoct($rechte) : ww_t('TEST.A_ZUGANGSDATEI_FEHLT'));

    // In der Markendatei der Bibliothek stehen Anmeldemarken. Sie darf
    // niemandem sonst lesbar sein; die Bibliothek setzt die Rechte nicht
    // selbst, der Dienst holt es nach.
    $marke = $p['datadir'] . '/token.json';
    if (is_file($marke)) {
        $mr = fileperms($marke) & 0777;
        $zeilen[] = ww_pruefzeile(($mr & 0077) === 0 ? 1 : 0, ww_t('TEST.F_MARKE'),
            '0' . decoct($mr));
    } else {
        $zeilen[] = ww_pruefzeile(-1, ww_t('TEST.F_MARKE'), ww_t('TEST.A_MARKE_FEHLT'));
    }

    $geraete = ww_geraete();
    $zeilen[] = ww_pruefzeile(count($geraete) > 0 ? 1 : 0, ww_t('TEST.F_GERAETE'),
        count($geraete) > 0 ? sprintf(ww_t('TEST.A_GERAETE'), count($geraete))
                              : ww_t('TEST.A_KEINE_GERAETE'));

    // Ausgefallene Anbieter benennen, statt sie zu verschweigen. Ein Anbieter,
    // der schweigt, ist kein leeres Ergebnis - er ist ein Befund.
    $zu = ww_zustand();
    $aus = (isset($zu['ausfaelle']) && is_array($zu['ausfaelle'])) ? $zu['ausfaelle'] : array();
    if ($aus) {
        foreach ($aus as $anb => $grund) {
            $zeilen[] = ww_pruefzeile(0, sprintf(ww_t('TEST.F_AUSFALL'), ww_e($anb)),
                ww_e($grund));
        }
    } elseif ($geraete) {
        $zeilen[] = ww_pruefzeile(1, ww_t('TEST.F_AUSFAELLE'), ww_t('TEST.A_KEINE_AUSFAELLE'));
    }
    /* Hier stand derselbe Block ein zweites Mal. Ohne Ausfaelle erschien die
     * Zeile "keine Ausfaelle" doppelt; mit Ausfaellen wurden sie erst einzeln
     * je Anbieter und danach noch einmal gesammelt aufgefuehrt. Die
     * Einzelaufstellung oben ist die brauchbarere - sie nennt den Grund. */

    $alter = ww_alter();
    if ($alter < 0) {
        $zeilen[] = ww_pruefzeile(0, ww_t('TEST.F_ABRUF'), ww_t('TEST.A_NIE_ABGERUFEN'));
    } else {
        /* Bis 0.9.6 stand hier $cfg['intervall'] - einen solchen Schluessel
         * kennt weder ww_vorgaben() noch VORGABEN in bin/weissware.py. Der
         * Ausdruck wurde damit zu 0, die Schwelle lag unabhaengig vom
         * eingestellten Takt immer bei 600 s. Wer den Ruhetakt hoeher stellt,
         * bekam ein rotes Kreuz, das nichts bedeutet - und sucht dann dort.
         * Massgeblich ist der Ruhetakt: laeuft nichts, wird in diesem Abstand
         * abgerufen, und ein Abbild darf entsprechend alt sein. */
        /* DIESELBE Grenze wie der Waechter in bin/dienst.sh, aus DERSELBEN
         * Funktion. Bis 0.9.11 stand hier eine zweite Formel (dreifacher
         * Takt, mindestens 600 s), waehrend der Waechter mit dem fuenffachen
         * rechnete: die Zeile konnte gruen sein, waehrend der Waechter den
         * Dienst neu startete - und umgekehrt.
         *
         * Und dieser Aufruf ist der Grund, warum ww_wache_grenze() sichtbar
         * benutzt wird. Ein Helfer, den nur ein Shell-Skript ruft, sieht fuer
         * jedes Suchwerkzeug tot aus. Genau so ist er in 0.9.11 entfernt
         * worden.
         */
        $grenze = ww_wache_grenze();
        $frisch = $alter <= $grenze;
        $zeilen[] = ww_pruefzeile($frisch ? 1 : 0, ww_t('TEST.F_ABRUF'),
            sprintf(ww_t('TEST.A_ABRUF_ALTER'), $alter));
    }

    $zu = ww_zustand();
    if (!empty($zu['fehler'])) {
        $zeilen[] = ww_pruefzeile(0, ww_t('TEST.F_LETZTER_FEHLER'), ww_e($zu['fehler']));
    }

    /* Veroeffentlicht DIESES Plugin ueberhaupt? (Regeln/04, B46 aus
     * BatterieBMS 0.9.17, 06.09.2026)
     *
     * Die Zeile darunter liest den Autostart des GATEWAYS aus der
     * general.json - das ist eine Aussage ueber LoxBerry, nicht ueber dieses
     * Plugin. Steht der eigene Schalter auf aus, geht nichts an den Broker
     * und damit nichts an Loxone; der Reiter zeigte dazu trotzdem einen
     * gruenen Haken und konnte die beiden Faelle gar nicht unterscheiden.
     * Am Geraet gemessen (BatterieBMS, 06.09.2026): Dienst lief, Gateway
     * lief, 35 s Mithoeren am Broker bei 30 s Takt - keine einzige Nachricht.
     *
     * Grau statt rot: ausgeschaltet ist eine Entscheidung, kein Fehler. */
    $mqttEin = !empty($cfg['mqtt_ein']);
    $zeilen[] = ww_pruefzeile($mqttEin ? 1 : -1, ww_t('TEST.F_MQTT_EIN'),
        ww_t($mqttEin ? 'TEST.A_MQTT_EIN_JA' : 'TEST.A_MQTT_EIN_NEIN'));

    // 0.9.62: faellt das Themen-Praefix auf einen gemeinsamen Bereich unter haus/ (Regeln/07)?
    $ww_hb = ww_pruef_praefix_haus($cfg);
    $zeilen[] = ww_pruefzeile($ww_hb[0], ww_e(ww_t('HAUSBEREICH.F_TEST')), $ww_hb[1]);
    $m = ww_mqtt_zustand();
    if (!$m['gefunden']) {
        $zeilen[] = ww_pruefzeile(0, ww_t('TEST.F_MQTT'), ww_t('TEST.A_MQTT_NICHT_GEFUNDEN'));
    } elseif ($m['autostart']) {
        $zeilen[] = ww_pruefzeile(1, ww_t('TEST.F_MQTT'),
            ww_e($m['broker']) . ':' . ww_e($m['brokerport']) . ' (UDP ' . (int) $m['udpport'] . ')');
    } else {
        $zeilen[] = ww_pruefzeile(0, ww_t('TEST.F_MQTT'), ww_t('TEST.A_MQTT_AUS'));
    }

    $zeilen[] = ww_pruefzeile(!empty($cfg['steuerung_ein']) ? 1 : -1, ww_t('TEST.F_STEUERUNG'),
        !empty($cfg['steuerung_ein']) ? ww_t('TEST.A_STEUERUNG_EIN') : ww_t('TEST.A_STEUERUNG_AUS'));

    /* Sprachausgabe (seit 0.9.39 die Zeile der gemeinsamen Sprachausgabe, ansage_pruefzeile()): Alexa-NG
     * bzw. Chromecast 4 Lox NG mit selftest=1 nur bei offenem Reiter Test (spricht nicht), der Music Server
     * nie; dazu das Ergebnis der letzten Ansage. Die Zeile steht, wenn die Ansage eingeschaltet oder
     * Alexa-NG/Google gewaehlt ist - ohne Ansage gibt es nichts zu beurteilen. */
    $tts = ww_tts();
    if (!empty($cfg['ansage_ein']) || $tts['mode'] === 'alexang' || $tts['mode'] === 'cc4lox') {
        list($st, $tx) = ww_ansage_pruefzeile($offen);
        $zeilen[] = ww_pruefzeile($st, ww_t('TEST.F_ANSAGE'), $tx);
    }

    /* Gruppe 44 (0.9.44): Gateway V2 (einheitliche Pruefzeile), Befehlsbruecke, HTTP-Endpunkt, Startlogik. */
    list($st, $tx) = ww_v2_haken_lage($cfg);
    $zeilen[] = ww_pruefzeile($st === 2 ? -1 : (int) $st, ww_t('PRUEF.V2_FRAGE'), ww_e($tx));
    list($st, $tx) = ww_bruecke_lage();
    $zeilen[] = ww_pruefzeile($st === null ? -1 : ($st ? 1 : 0), ww_t('BEFEHL.F_BRUECKE'), ww_e($tx));
    if (!empty($cfg['befehle_mqtt_ein'])) {
        list($rc, $aus) = ww_bruecke_pruefen();
        $fe = array_values(array_filter($aus, function ($z) { return strpos($z, '[FEHL]') !== false; }));
        $zeilen[] = ww_pruefzeile((int) $rc === 0 ? 1 : 0, ww_t('BEFEHL.F_PRUEFEN'),
            (int) $rc === 0 ? ww_t('BEFEHL.T_PRUEFEN_OK') : ww_e(implode(' ', array_slice($fe ? $fe : $aus, 0, 4))));
    }
    $zeilen[] = ww_pruefzeile(!empty($cfg['endpunkt_ein']) ? 1 : -1, ww_t('G44.F_ENDPUNKT_HAKEN'),
        ww_t(!empty($cfg['endpunkt_ein']) ? 'G44.A_ENDPUNKT_AN' : 'G44.A_ENDPUNKT_AUS'));
    list($st, $tx) = ww_haus_lage($cfg);
    $zeilen[] = ww_pruefzeile($st, ww_t('AUTO.F_QUELLE'), ww_e($tx));
    $zu = ww_zustand();
    $gr = ww_auto_gruende();
    foreach (ww_auto_geraete($cfg) as $nr) {
        $al = (isset($zu['auto'][$nr]) && is_array($zu['auto'][$nr])) ? $zu['auto'][$nr] : null;
        $g = $al !== null && isset($al['grund']) ? (int) $al['grund'] : -1;
        $zeilen[] = ww_pruefzeile($al === null ? -1 : (in_array($g, array(8, 10, 11, 12), true) ? 0 : 1),
            sprintf(ww_t('AUTO.F_GERAET'), ww_e($nr)),
            $al === null ? ww_t('AUTO.NOCH_KEIN_LAUF') : ww_e(ww_t(isset($gr[$g]) ? $gr[$g] : 'AUTO.G0')));
    }

    /* Gemeinsames Uhrmodul (Frage 95): Systemuhr gegen die Kopfzeile Date der Cloud - nur melden. */
    list($uhr_s, $uhr_t) = uhr_pruefzeile(array('ordner' => $p['datadir'], 'dienst' => 'Hersteller-Cloud', 't' => 'ww_t'));
    $uhr_z = ww_pruefzeile($uhr_s === 1 ? 1 : -1, htmlspecialchars(uhr_frage(array('t' => 'ww_t')), ENT_QUOTES, 'UTF-8'),
        htmlspecialchars($uhr_t, ENT_QUOTES, 'UTF-8'));
    $uhr_z['uhr'] = $uhr_s;
    $zeilen[] = $uhr_z;

    return $zeilen;
}

/**
 * Fuehrt eine Aktion des Reiters Test aus.
 * Rueckgabe: array(stand, Meldung) - stand wie bei ww_befehl_absetzen.
 */
function ww_test_aktion($aktion)
{
    $nr = isset($_POST['test_geraet']) ? (string) $_POST['test_geraet'] : '1';
    if (!preg_match('/^[0-9]{1,3}$/', $nr)) {
        return array(0, ww_t('TEST.M_GERAET_UNGUELTIG'));
    }
    if ($aktion !== 'abruf'
        && !in_array($aktion, array('start', 'stop', 'pause', 'fortsetzen', 'ein', 'aus'), true)) {
        return array(0, ww_t('TEST.M_UNBEKANNT'));
    }
    /* Ohne laufenden Dienst nicht einreihen - wie der Miniserver-Endpunkt
     * (webfrontend/html/index.php, DIENST_LAEUFT_NICHT). Bis 0.9.31 lag der
     * Auftrag sonst bis zum naechsten Start in der Warteschlange und lief dann
     * ungefragt an (in WSL gemessen, Pruefung-Weissware-0.9.32, Fall B1). */
    if (ww_dienst_pid() === 0) {
        return array(0, ww_t('TEST.M_DIENST_AUS'));
    }
    if ($aktion === 'abruf') {
        return ww_befehl_absetzen(array('aktion' => 'abruf'), 15);
    }
    $b = array('aktion' => $aktion, 'geraet' => $nr);
    if ($aktion === 'start') {
        $prog = isset($_POST['test_programm']) ? trim((string) $_POST['test_programm']) : '';
        if ($prog !== '') {
            // Der Programmschluessel wird abgewiesen, wenn er nicht ins
            // Muster passt - nicht zurechtgebogen. Bei undurchsichtigen
            // Kennungen weiss niemand, welche Zeichen bedeutungstragend sind.
            if (!preg_match('/^[A-Za-z0-9](?!.*\.\.)[A-Za-z0-9._-]{0,79}$/', $prog)) {
                return array(0, ww_t('TEST.M_PROGRAMM_UNGUELTIG'));
            }
            $b['programm'] = $prog;
        }
    }
    return ww_befehl_absetzen($b);
}

