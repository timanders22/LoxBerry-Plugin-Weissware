<?php
/**
 * Weissware Cloud - Bedienoberflaeche
 *
 * Reiter: Einstellungen | MQTT | Einbindung in Loxone | Test | Logdateien
 *
 * Diese Datei ist NUR Oberflaeche. Der Datenabruf laeuft im Dienst
 * (bin/weissware.py), der Miniserver spricht mit webfrontend/html/index.php.
 * Ein Plugin, das den Abruf hier erledigt, ist falsch gebaut - auch wenn es
 * funktioniert.
 *
 * Praefix 'ww_', weil LBWeb::lbheader() SDK-Globale setzt (unter anderem $cfg
 * aus der general.json als stdClass) und gleichnamige Plugin-Variablen
 * ueberschreiben wuerde.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

require_once __DIR__ . '/eingaben.php';
eingaben_pruefen(array('auto_nr' => 1, 'tts_ziel_art' => 1, 'tts_ziel_ein' => 1, 'tts_ziel_laut' => 1, 'tts_ziel_loeschen' => 1,
    'tts_ziel_sprache' => 1, 'tts_ziel_wo' => 1));
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

/* Bibliothek einbinden. Sie liegt unter webfrontend/html/, weil der
 * Miniserver-Endpunkt sie ebenfalls braucht - installiert unter
 * .../html/plugins/<ordner>/, im Archiv unter ../html/. */
$ww_gefunden = false;
foreach (array(
    // installiert: <home>/webfrontend/htmlauth/plugins/<ordner>  ->
    //              <home>/webfrontend/html/plugins/<ordner>
    dirname(dirname(__DIR__)) . '/html/plugins/' . basename(__DIR__) . '/ww_lib.php',
    dirname(dirname(dirname(__DIR__))) . '/html/plugins/' . basename(__DIR__) . '/ww_lib.php',
    // im Archiv: <plugin>/webfrontend/htmlauth -> <plugin>/webfrontend/html
    dirname(__DIR__) . '/html/ww_lib.php',
) as $ww_kandidat) {
    if (is_file($ww_kandidat)) {
        require_once $ww_kandidat;
        $ww_gefunden = true;
        break;
    }
}
if (!$ww_gefunden) {
    echo '<p><b>Fehler:</b> ww_lib.php wurde nicht gefunden. Bitte das Plugin neu installieren.</p>';
    exit;
}
require_once __DIR__ . '/ww_test.php';

$ww_p = ww_paths();
if ($ww_p['home'] !== '' && is_file($ww_p['home'] . '/libs/phplib/loxberry_system.php')) {
    require_once $ww_p['home'] . '/libs/phplib/loxberry_system.php';
    require_once $ww_p['home'] . '/libs/phplib/loxberry_web.php';
}

ww_zugang_heilen();

/* Aktiver Reiter. Wer einen Reiter hinzufuegt, muss diese Positivliste
 * mitziehen - sonst springt die Seite nach jedem Absenden zurueck auf
 * Einstellungen, obwohl der Reiter sichtbar und anklickbar ist. */
/* EINE Quelle fuer Reihenfolge, Positivliste und Beschriftung. Die Namen
 * standen bis 0.9.0 an drei Stellen: in diesem Muster, in der Reiterleiste
 * und in den fuenf Flaechen-ids. Wer einen Reiter ergaenzt und eine davon
 * vergisst, bekommt keinen Fehler, sondern eine Seite, die nach jedem
 * Absenden auf Einstellungen zurueckspringt. */
/* Die Positivliste steht AUSGESCHRIEBEN und mit dem Praefix da. Vorher war sie
 * ein aus implode() zusammengesetzter regulaerer Ausdruck - fuer
 * hausstandard_pruefen.py unsichtbar, weil im Quelltext weder die eine noch
 * die andere gesuchte Schreibweise steht. Die Spalte stand deshalb auf "Liste
 * 0". Verglichen wird jetzt mit in_array(..., true), also streng. */
$ww_reiter_ids = array('tab-settings', 'tab-schaubild', 'tab-mqtt', 'tab-loxone', 'tab-test', 'tab-log');
$ww_tab = 'tab-settings';
if (isset($_POST['activetab']) && in_array((string) $_POST['activetab'], $ww_reiter_ids, true)) {
    $ww_tab = (string) $_POST['activetab'];
} elseif (isset($_GET['form'])
          && in_array('tab-' . (string) $_GET['form'], $ww_reiter_ids, true)) {
    $ww_tab = 'tab-' . (string) $_GET['form'];
}

$ww_meldungen = array();   // Erfolgsmeldungen
$ww_fehler = array();      // Beanstandungen - gesammelt, nicht ueberschrieben
/* Die dritte Art (Bauliste O7, I6): eine Lage, die der Bediener lesen soll,
 * die aber weder Erfolg noch Beanstandung ist - gelb. */
$ww_hinweise = array();
/* Weissware-c1 (02.10.2026): die vierte Art - ein Vorgang, der nichts speichern
 * wollte, ist gescheitert (Testansage, Dienstknoepfe, Anmeldung ...). Eigene
 * Ueberschrift; bis 0.9.36 stand darueber "Es wurde nichts gespeichert". */
$ww_misslungen = array();
$ww_testausgabe = '';
/* X-2 (Bauliste O2, Regeln/04): nach einer Beanstandung reisen die Eingaben
 * des EINEN Formulars mit der Einmalmeldung zurueck - ohne Geheimnisse.
 * array('formular' => Name, 'werte' => Feld => Wert, 'falsch' => Felder) */
$ww_eingaben = array();
$ww_post = (isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') === 'POST';

/* ---------------- Schaubild (schaubild.php, schaubild_linie.php): Auffrischen, vor der Einmalmeldung ---------------- */
$ww_sb = require __DIR__ . '/schaubild_linie.php';
$ww_sb_felder = ww_fmt() . '<input data-role="none" type="hidden" name="activetab" value="tab-schaubild">';
if (!$ww_post) { schaubild_abruf($ww_sb, $ww_sb_felder); }

/* ---------------- Einmalmeldung (PRG, Bauliste O1) ----------------
 * Nur beim GET gelesen und dabei geloescht (ww_einmal_lesen()). Der Reiter
 * kommt aus der Adresse (?form=), auf die der POST umgeleitet hat. */
if (!$ww_post) {
    $ww_flash = ww_einmal_lesen();
    foreach (array('meldungen', 'fehler', 'hinweise', 'misslungen') as $ww_fk) {
        if (!isset($ww_flash[$ww_fk]) || !is_array($ww_flash[$ww_fk])) { continue; }
        foreach ($ww_flash[$ww_fk] as $ww_fz) {
            if (!is_string($ww_fz)) { continue; }
            if ($ww_fk === 'meldungen') { $ww_meldungen[] = $ww_fz; }
            elseif ($ww_fk === 'fehler') { $ww_fehler[] = $ww_fz; }
            elseif ($ww_fk === 'misslungen') { $ww_misslungen[] = $ww_fz; }
            else { $ww_hinweise[] = $ww_fz; }
        }
    }
    if (isset($ww_flash['testausgabe']) && is_string($ww_flash['testausgabe'])) {
        $ww_testausgabe = $ww_flash['testausgabe'];
    }
    if (isset($ww_flash['eingaben']) && is_array($ww_flash['eingaben'])) {
        $ww_eingaben = $ww_flash['eingaben'];
    }
}

/* ---- X-2: Werte und Markierung nach einer Beanstandung (Regeln/04) ----
 * Bauform tb_fa/tb_fw/tb_fh/tb_fm (Spotpreis Tibber, Durchgang 01.10.2026). */
/** Ist dieses Formular das beanstandete? */
function ww_fa($formular)
{
    global $ww_eingaben;
    return is_array($ww_eingaben) && isset($ww_eingaben['formular'])
        && $ww_eingaben['formular'] === $formular;
}
/** Wert eines Feldes: nach einer Beanstandung die Eingabe, sonst der gespeicherte. */
function ww_fw($formular, $feld, $gespeichert)
{
    global $ww_eingaben;
    if (ww_fa($formular) && isset($ww_eingaben['werte'][$feld])
        && is_string($ww_eingaben['werte'][$feld])) {
        return $ww_eingaben['werte'][$feld];
    }
    return is_scalar($gespeichert) ? (string) $gespeichert : '';
}
/** Haken: nach einer Beanstandung so, wie er abgeschickt wurde. */
function ww_fh($formular, $feld, $gespeichert)
{
    global $ww_eingaben;
    if (!ww_fa($formular)) { return !empty($gespeichert); }
    return isset($ww_eingaben['werte'][$feld]) && $ww_eingaben['werte'][$feld] === '1';
}
/** Markierung eines beanstandeten Feldes (Attribute, schon maskiert). */
function ww_fm($feld)
{
    global $ww_eingaben;
    return (is_array($ww_eingaben) && isset($ww_eingaben['falsch']) && is_array($ww_eingaben['falsch'])
            && in_array($feld, $ww_eingaben['falsch'], true))
        ? ' class="sm-beanstandet" aria-invalid="true"' : '';
}
/** Ein beanstandetes Zahlenfeld als Textfeld - sonst verwirft der Browser
 *  die Eingabe "abc", und X-2 zeigte ein leeres Feld. */
function ww_ftyp($feld)
{
    return ww_fm($feld) !== '' ? 'text' : 'number';
}
/** Die abgeschickten Werte eines Formulars fuer X-2 einsammeln (nur Zeichenketten,
 *  hoechstens 2100 Zeichen, gueltiges UTF-8). Geheimnisfelder stehen nie in
 *  $felder - sie reisen nicht zurueck. */
function ww_eingaben_sammeln($formular, array $felder, array $haken, array $falsch)
{
    $werte = array();
    foreach ($felder as $f) {
        if (isset($_POST[$f]) && is_string($_POST[$f]) && strlen($_POST[$f]) <= 2100
            && preg_match('//u', $_POST[$f])) {
            $werte[$f] = $_POST[$f];
        }
    }
    foreach ($haken as $f) {
        if (isset($_POST[$f])) { $werte[$f] = '1'; }
    }
    return array('formular' => $formular, 'werte' => $werte,
                 'falsch' => array_values(array_unique($falsch)));
}
/** Ein Feld als Zeichenkette, am Rand getrimmt (Leerraum am Rand bleibt still,
 *  Nr. 19); null, wenn es fehlt oder eine Liste ist. */
function ww_post_text($feld)
{
    return (isset($_POST[$feld]) && is_string($_POST[$feld])) ? trim($_POST[$feld]) : null;
}

/* ---------------------------------------------------------------- *
 * Der Wachposten - EIN Posten, vor allen Handlern.
 * Abgewiesen heisst gemeldet, und es wird NICHTS ausgefuehrt: $_POST
 * wird geleert, nur der aktive Reiter bleibt stehen, damit der Bediener
 * nach der Abweisung dort steht, wo er war. Auch die Abweisung endet mit
 * der Umleitung (PRG).
 * ---------------------------------------------------------------- */
$ww_wache = ww_wachposten();
if ($ww_wache !== '') {
    $ww_reiter_merk = isset($_POST['activetab']) && is_string($_POST['activetab'])
        ? (string) $_POST['activetab'] : null;
    $_POST = array();
    if ($ww_reiter_merk !== null) {
        $_POST['activetab'] = $ww_reiter_merk;
    }
    $ww_fehler[] = $ww_wache;
}

/* ==================================================================
 * DIE HANDLER STEHEN VOR lbheader() - DAS IST BAUVORSCHRIFT
 * ==================================================================
 *
 * Stand der Kopf davor, war er beim Aufruf von header() schon
 * geschrieben - "Cannot modify header information", und der Knopf
 * "Einstellungen sichern" lieferte eine Seite mit angehaengtem JSON
 * statt einer Datei.
 *
 * Am PHP-CLI ist das unsichtbar: header() ist dort wirkungslos und
 * headers_sent() immer falsch. Und wer OHNE gueltiges Formularmerkmal
 * misst, wird vom Wachposten abgewiesen, bevor der Handler anlaeuft.
 * Beides hat den Fehler lange verdeckt.
 *
 * Reihenfolge: Bibliothek, Konfiguration, Einmalmeldung, Wachposten,
 * Reiterwahl, ALLE Handler samt Downloads, die Umleitung (PRG), dann erst
 * lbheader(), dann HTML.
 * ================================================================== */
/* ---------------- Schaubild ---------------- */
if ($ww_post && isset($_POST['action']) && $_POST['action'] === 'schaubild') {
    list($ww_sb_ok, $ww_sb_satz) = schaubild_absenden($ww_sb, $_POST);
    if ($ww_sb_ok) { $ww_meldungen[] = ww_e($ww_sb_satz); } else { $ww_misslungen[] = ww_e($ww_sb_satz); }
    $ww_tab = 'tab-schaubild';
}

/* ---------------- Vorlage herunterladen ---------------- */
if ($ww_post && isset($_POST['vorlage'])) {
    /* Bis 0.9.6 gab es genau einen Knopf mit fest verdrahteter 1 - bei zwei
     * Geraeten musste die zweite Datei von Hand gebaut werden. Jetzt Art und
     * Nummer getrennt; was nicht ins Muster passt, wird abgewiesen. */
    $ww_art = (string) ww_post_text('vorlage');
    /* Gruppe 44: 'mqtt' (VirtualInHttp-Kunstgriff, E6) ist gestrichen; 'befehle' = Vorlage der Befehlsbruecke. */
    if (!in_array($ww_art, array('status', 'verbrauch', 'ausgang', 'befehle', 'dienst'), true)) {
        $ww_fehler[] = ww_t('LOX.FEHLER_VORLAGE');
    } else {
        $ww_rohnr = isset($_POST['vorlage_nr']) ? (string) ww_post_text('vorlage_nr') : '1';
        if (!preg_match('/^[0-9]{1,3}$/', $ww_rohnr)) {
            $ww_fehler[] = ww_t('LOX.FEHLER_VORLAGE');
        } else {
            $ww_v = ww_vorlage($ww_art, (int) $ww_rohnr);
            if (is_array($ww_v)) {
                list($ww_name, $ww_inhalt) = $ww_v;
                while (ob_get_level() > 0) { @ob_end_clean(); }
                header('Content-Type: application/xml; charset=utf-8');
                header('Content-Disposition: attachment; filename="' . $ww_name . '"');
                echo $ww_inhalt;
                exit;
            }
            $ww_fehler[] = ww_t('LOX.FEHLER_VORLAGE');
        }
    }
    $ww_tab = 'tab-loxone';
}

/* ---------------- Einstellungen speichern ----------------
 *
 * Bauliste O2-O4, A1 (02.10.2026; Entscheidungen Nr. 16 und 19): erst ALLES
 * pruefen, alle Maengel sammeln, dann - nur ohne Beanstandung - Zugangsdaten
 * und Konfiguration schreiben. Nichts wird geklemmt, ersetzt oder still
 * entfernt; still bleiben nur Leerraum am Rand und das Kleinschreiben des
 * Sprachkuerzels der Ansage (sinngemaess Nr. 21). Bis 0.9.36 wurde Port
 * 70000 zu 65535, Lautstaerke 150 zu 100, ein unbekannter Modus zu
 * musicserver, und aus Client-Geheimnissen verschwanden Anfuehrungszeichen
 * ohne ein Wort (weissware_agenten/oberflaeche Befund 3); bei einer
 * Beanstandung war das neue Miele-Geheimnis trotzdem gespeichert (Befund 4),
 * und die Eingaben waren fort (Befund 2). */
if ($ww_post && isset($_POST['speichern']) && !isset($_POST['meld_test'])) {     // 0.9.62: der Knopf Testmeldung (im selben Formular) speichert nicht
    $ww_cfg = ww_config();
    $ww_falsch = array();

    foreach (array(
        // Untergrenze 60 s: Home Connect nennt haeufiges Abfragen in seinen
        // Best Practices ausdruecklich als haeufigste Ursache fuer HTTP 429.
        'takt_betrieb' => array(60, 3600),
        'takt_ruhe'    => array(60, 7200),
        /* Obergrenze WW_WARTEN_WEB, nicht 60. Bis 0.9.6 nahm das Formular 60
         * an, und ww_befehl_absetzen() deckelte danach stillschweigend auf 12
         * - wer 45 eintrug, bekam 12 und erfuhr es nicht. Was nicht ins Muster
         * passt, wird gemeldet, nicht zurechtgebogen. */
        'wartezeit'    => array(0, WW_WARTEN_WEB),
    ) as $ww_feld => $ww_grenzen) {
        $ww_wert = (string) ww_post_text($ww_feld);
        if (!preg_match('/^[0-9]+$/', $ww_wert)) {
            $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_ZAHL'), ww_t('EINST.L_' . strtoupper($ww_feld)));
            $ww_falsch[] = $ww_feld;
            continue;
        }
        $ww_zahl = (int) $ww_wert;
        if ($ww_zahl < $ww_grenzen[0] || $ww_zahl > $ww_grenzen[1]) {
            $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_BEREICH'),
                ww_t('EINST.L_' . strtoupper($ww_feld)), $ww_grenzen[0], $ww_grenzen[1]);
            $ww_falsch[] = $ww_feld;
            continue;
        }
        $ww_cfg[$ww_feld] = $ww_zahl;
    }
    if (isset($ww_cfg['takt_ruhe'], $ww_cfg['takt_betrieb'])
        && $ww_cfg['takt_ruhe'] < $ww_cfg['takt_betrieb']) {
        $ww_fehler[] = ww_t('EINST.FEHLER_TAKT_TAUSCH');
        $ww_falsch[] = 'takt_ruhe';
        $ww_falsch[] = 'takt_betrieb';
    }

    /* 'mqtt_ein' steht hier NICHT mehr: der Haken wohnt im Reiter MQTT.
     * Bliebe er in dieser Liste, schaltete jedes Speichern der Einstellungen
     * MQTT stillschweigend ab. */
    $ww_haken_liste = array('steuerung_ein', 'hc_ein', 'hc_simulator',
                            'miele_ein', 'st_ein', 'ansage_ein',
                            'ansage_stoerung', 'ansage_fernstart');
    foreach ($ww_haken_liste as $ww_haken) {
        $ww_cfg[$ww_haken] = isset($_POST[$ww_haken]) ? 1 : 0;
    }

    /* Sprachausgabe (seit 0.9.39, Nr. 36 b Stufe 2): der Formular-Baustein der gemeinsamen Sprachausgabe
     * liest und prueft den ganzen Block - Adresse und Vorlage nur im Heimnetz (Entscheidung Nr. 40),
     * Sprechtoken wie ein Kennwort (leer = unveraendert, der Haken loescht, beides zugleich ist ein
     * Widerspruch), Alexa-NG/Google ohne Token ist beanstandet. Jede Beanstandung kommt in dieselbe Liste
     * wie die uebrigen (nichts gespeichert, Nr. 16; Eingaben zurueck, X-2, ohne Token). Still bleibt wie
     * bisher: die Sprache in Kleinbuchstaben, Leerraum am Rand. */
    $ww_tpost = $_POST;
    if (isset($ww_tpost['tts_lang']) && is_string($ww_tpost['tts_lang'])) {
        $ww_tpost['tts_lang'] = strtolower($ww_tpost['tts_lang']);
    }
    $ww_tmangel = array();
    $ww_tbean = array();
    $ww_thinw = array();     // Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Hinweise des Moduls, die das Speichern nicht verhindern
    $ww_cfg['tts'] = ansage_formular_lesen($ww_tpost, ww_tts(), $ww_tmangel, $ww_tbean,
        ww_ansage_opt() + array('ziele' => ww_mit_zielen(), 'token_vor_ort' => true, 'aus_gewinnt' => true), ww_ansage_k(), $ww_thinw);
    list($ww_cfg['ansage_regeln']) = ansage_regeln_formular($ww_tpost, ww_ansage_regeln(ww_config()), array(), $ww_tmangel, $ww_tbean, ww_ansage_k());     // S2: Wann gesprochen wird (Stamm)
    // 0.9.62: der Block 'Meldungen an SignalBot' (eine Beanstandung haelt das Speichern an, wie die Ansage)
    $ww_cfg['meldung'] = meld_formular_lesen($_POST, isset($ww_cfg['meldung']) ? $ww_cfg['meldung'] : null, ww_meld_anlaesse(), $ww_tmangel, $ww_tbean, ww_meld_k(), ww_meld_haken_vorgabe());
    // 0.9.50: ein eingetipptes oder geloeschtes Sprechtoken ist nicht mehr vom Nachbarn; bis 0.9.49 ueberschrieb es der naechste Abgleich.
    $ww_cfg['ansage_token_herkunft'] = ansage_token_herkunft_formular($_POST, isset($ww_cfg['ansage_token_herkunft']) ? $ww_cfg['ansage_token_herkunft'] : array());
    foreach ($ww_tmangel as $ww_tm) { $ww_fehler[] = ww_e($ww_tm['text']); }
    foreach ($ww_tbean as $ww_tb) { $ww_falsch[] = $ww_tb; }

    $ww_spr = (string) ww_post_text('sprache');
    if (!preg_match('/^[a-z]{2}-[A-Z]{2}$/', $ww_spr)) {
        $ww_fehler[] = ww_t('EINST.FEHLER_SPRACHE');
        $ww_falsch[] = 'sprache';
    } else {
        $ww_cfg['sprache'] = $ww_spr;
    }

    /* Zugangsdaten: eigene Datei mit Rechten 0600. Leere Felder loeschen
     * nichts - sonst stuende irgendwann ein leeres Geheimnis in der Datei,
     * ohne dass es jemand merkt. Nichts wird herausgeschnitten (Bauliste O3):
     * ein Geheimnis mit Steuerzeichen wird beanstandet, eines mit
     * Anfuehrungszeichen so gespeichert, wie es eingetippt ist. */
    $ww_zalt = ww_json_lesen($ww_p['zugang']);
    $ww_neu = array();
    foreach (array('hc_client_id' => 'EINST.N_HC_ID', 'hc_client_secret' => 'EINST.N_HC_SECRET',
                   'miele_client_id' => 'EINST.N_MIELE_ID', 'miele_client_secret' => 'EINST.N_MIELE_SECRET',
                   'st_token' => 'EINST.N_ST_TOKEN') as $ww_f2 => $ww_n2) {
        $ww_w2 = ww_post_text($ww_f2);
        if ($ww_w2 === null) {
            if (isset($_POST[$ww_f2])) {
                $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_ZEICHEN'), ww_t($ww_n2));
                $ww_falsch[] = $ww_f2;
            }
            $ww_neu[$ww_f2] = '';
            continue;
        }
        if ($ww_w2 !== '' && (strlen($ww_w2) > 512 || preg_match('//u', $ww_w2) !== 1
                              || preg_match('/[\x00-\x1F\x7F]/', $ww_w2) === 1)) {
            $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_ZEICHEN'), ww_t($ww_n2));
            $ww_falsch[] = $ww_f2;
            $ww_neu[$ww_f2] = '';
            continue;
        }
        $ww_neu[$ww_f2] = $ww_w2;
    }
    /* Bauliste O4 (Nr. 16): die Anbieterpruefung VOR dem Schreiben, gegen den
     * Stand, der danach gaelte - neuer Wert oder der gespeicherte. */
    $ww_eff = function ($k) use ($ww_neu, $ww_zalt) {
        if (isset($ww_neu[$k]) && $ww_neu[$k] !== '') { return $ww_neu[$k]; }
        return (isset($ww_zalt[$k]) && is_scalar($ww_zalt[$k])) ? (string) $ww_zalt[$k] : '';
    };
    if (!empty($ww_cfg['hc_ein']) && $ww_eff('hc_client_id') === '') {
        $ww_fehler[] = ww_t('EINST.WARN_HC_OHNE_ID');
        $ww_falsch[] = 'hc_client_id';
    }
    if (!empty($ww_cfg['miele_ein']) && $ww_eff('miele_client_id') === '') {
        $ww_fehler[] = ww_t('EINST.WARN_MIELE_OHNE_ID');
        $ww_falsch[] = 'miele_client_id';
    }
    if (!empty($ww_cfg['st_ein']) && $ww_eff('st_token') === '') {
        $ww_fehler[] = ww_t('EINST.WARN_ST_OHNE_TOKEN');
        $ww_falsch[] = 'st_token';
    }

    if (!$ww_fehler) {
        if (!ww_zugang_speichern($ww_neu)) {
            $ww_fehler[] = ww_t('EINST.FEHLER_ZUGANG_SPEICHERN');
        } elseif (ww_config_speichern($ww_cfg)) {
            $ww_meldungen[] = ww_t('EINST.GESPEICHERT');
            foreach ($ww_thinw as $ww_th) { $ww_hinweise[] = $ww_th['text']; }     // Welle Mehrfach-Ziele: erst nach dem Speichern
        } else {
            $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_SPEICHERN'), ww_e($ww_p['config']));
        }
    } else {
        $ww_ax2 = array();
        $ww_ahk = array();
        foreach (ansage_x2_felder(ww_ansage_opt()) as $ww_an) {
            if (substr($ww_an, -9) === '_loeschen') { $ww_ahk[] = $ww_an; } else { $ww_ax2[] = $ww_an; }
        }
        $ww_eingaben = ww_eingaben_sammeln('settings',
            array_merge(array('takt_ruhe', 'takt_betrieb', 'wartezeit', 'sprache', 'ansage_ruhe_von', 'ansage_ruhe_bis', 'ansage_ruhe_bis_frei' /* 0.9.61, Stamm 1.5.0 */, 'ansage_sperre_min',
                              'hc_client_id', 'miele_client_id', 'ansage_tafel_namen', 'ansage_homepod_geraet'), $ww_ax2),     // 0.9.50: Tafel und HomePod dazu
            array_merge($ww_haken_liste, $ww_ahk, array('ansage_ruhe_ein', 'ansage_tafel_ein', 'ansage_homepod_ein')), $ww_falsch);
        $ww_eingaben['werte'] += ww_ziele_x2_werte($_POST);     // Welle Mehrfach-Ziele (0.9.44): die Tabelle als name[N]
    }
    $ww_tab = 'tab-settings';

    /* mqtt_ein und mqtt_topic werden hier bewusst NICHT angefasst: sie wohnen im
     * Reiter MQTT und haben dort ein eigenes Formular. */
}

/* ---------------- MQTT (eigener Reiter, eigenes Formular) ----------------
 *
 * Eigenes Formular UND eigener Handler gehoeren zusammen. Der Handler laedt
 * den Bestand und ruehrt ausschliesslich die MQTT-Werte an.
 *
 * Bauliste O3/O5/I6 (02.10.2026): das Thema wird geprueft und abgewiesen,
 * nicht zurechtgebogen (bis 0.9.36 wurden Anfuehrungszeichen und Steuerzeichen
 * still entfernt und Schraegstriche am Rand abgeschnitten, MQTT Befund 9);
 * ein gescheitertes Speichern wird gemeldet (Befund 5: weder Erfolg noch
 * Fehler); das bisherige Praefix wird bei einem Wechsel vorgemerkt, damit
 * Dienst und Deinstallation es abraeumen (MQTT Befunde 6/7). */
if ($ww_post && isset($_POST['save_mqtt'])) {
    $ww_mcfg = ww_config();
    $ww_falsch = array();
    $ww_alt_topic = (string) $ww_mcfg['mqtt_topic'];
    $ww_alt_ein = !empty($ww_mcfg['mqtt_ein']);
    $ww_mcfg['mqtt_ein'] = isset($_POST['mqtt_ein']) ? 1 : 0;
    $ww_mtopic = (string) ww_post_text('mqtt_topic');
    if (!ww_praefix_ok($ww_mtopic)) {
        $ww_fehler[] = ww_t('EINST.FEHLER_TOPIC');
        $ww_falsch[] = 'mqtt_topic';
    } elseif (hb_bereich($ww_mtopic) !== '' && $ww_mtopic !== (string) $ww_mcfg['mqtt_topic']) {   // nur NEUE Eingaben: ein schon gespeichertes Praefix sperrt das Speichern
        // des Reiters nicht (Regeln/07; Bauart Einspeisebremse 0.9.25)
        /* 0.9.62 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): kein Praefix auf einem
         * gemeinsamen Bereich unter haus/ - nur hier und beim Zurueckspielen, nicht in der Pruefung beim Lesen der
         * Konfiguration: ein schon gespeichertes bleibt in Betrieb, der Reiter Test meldet es. */
        $ww_fehler[] = sprintf(ww_t('HAUSBEREICH.FEHLER'), ww_e($ww_mtopic), ww_e(hb_bereich($ww_mtopic)));
        $ww_falsch[] = 'mqtt_topic';
    } else {
        $ww_mcfg['mqtt_topic'] = $ww_mtopic;
    }
    if (!$ww_fehler) {
        $ww_altliste = ww_praefixe_alt($ww_mcfg);
        $ww_wechsel = ($ww_mtopic !== $ww_alt_topic && ww_praefix_ok($ww_alt_topic));
        if ($ww_wechsel && !in_array($ww_alt_topic, $ww_altliste, true)) {
            $ww_altliste[] = $ww_alt_topic;
        }
        $ww_altliste = array_values(array_diff($ww_altliste, array($ww_mtopic)));
        if (count($ww_altliste) > 20) {
            $ww_altliste = array_slice($ww_altliste, -20);
        }
        $ww_mcfg['mqtt_topic_alt'] = $ww_altliste;
        if (ww_config_speichern($ww_mcfg)) {
            $ww_meldungen[] = ww_t('EINST.GESPEICHERT');
            if ($ww_wechsel) {
                $ww_hinweise[] = sprintf(ww_t('MQTT.PRAEFIX_VORGEMERKT'), ww_e($ww_alt_topic));
            }
            if ($ww_alt_ein && empty($ww_mcfg['mqtt_ein'])) {
                $ww_hinweise[] = sprintf(ww_t('MQTT.AUS_RAEUMEN'), ww_e($ww_mcfg['mqtt_topic']));
            }
        } else {
            $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_SPEICHERN'), ww_e($ww_p['config']));
        }
    } else {
        $ww_eingaben = ww_eingaben_sammeln('mqtt', array('mqtt_topic'), array('mqtt_ein'), $ww_falsch);
    }
    $ww_tab = 'tab-mqtt';
}

/* ---------------- Gruppe 44 (G2/G3): Reiter MQTT - Befehle ueber MQTT, HTTP-Endpunkt ----------------
 * Danach die Bruecke starten bzw. anhalten (der Waechter in cron.01min haelt sie danach). */
if ($ww_post && isset($_POST['save_bruecke'])) {
    $ww_g = ww_config();
    foreach (array('befehle_mqtt_ein', 'endpunkt_ein') as $ww_k) {
        $ww_g[$ww_k] = isset($_POST[$ww_k]) ? 1 : 0;
    }
    if (ww_config_speichern($ww_g)) {
        $ww_meldungen[] = ww_t('EINST.GESPEICHERT');
        list($ww_brc, $ww_bwas, $ww_baus) = ww_bruecke_schalten($ww_g);
        if ($ww_brc !== null && (int) $ww_brc !== 0) {
            $ww_fehler[] = sprintf(ww_t('BEFEHL.M_SCHALTEN_FEHL'), ww_e($ww_bwas), ww_e(is_array($ww_baus)
                ? implode(' ', $ww_baus) : (string) $ww_baus));
        }
    } else {
        $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_SPEICHERN'), ww_e($ww_p['config']));
    }
    $ww_tab = 'tab-mqtt';
}

/* ---------------- Gruppe 44 (E5): Startlogik speichern ----------------
 * Erst alles pruefen (ww_wert_pruefen(), dieselben Regeln wie die Sicherung), dann schreiben; bei einer
 * Beanstandung bleiben die Eingaben stehen (X-2). Die Geraete kommen als Haken auto_nr[] und werden zu "1,3". */
if ($ww_post && isset($_POST['save_auto'])) {
    $ww_a = ww_config();
    $ww_falsch = array();
    $ww_nrn = array();
    if (isset($_POST['auto_nr']) && is_array($_POST['auto_nr'])) {
        foreach ($_POST['auto_nr'] as $ww_x) {
            if (is_string($ww_x) && preg_match('/^[1-9][0-9]{0,2}$/', $ww_x) && !in_array($ww_x, $ww_nrn, true)) {
                $ww_nrn[] = $ww_x;
            }
        }
    }
    sort($ww_nrn, SORT_NUMERIC);
    $ww_neu = array('auto_geraete' => implode(',', array_slice($ww_nrn, 0, 20)),
                    'auto_quelle' => (string) ww_post_text('auto_quelle'),
                    'auto_von' => (string) ww_post_text('auto_von'),
                    'auto_frist' => (string) ww_post_text('auto_frist'),
                    'auto_stunden' => (string) ww_post_text('auto_stunden'),
                    'auto_soc' => (string) ww_post_text('auto_soc'),
                    'auto_frist_start' => isset($_POST['auto_frist_start']) ? '1' : '0');
    foreach ($ww_neu as $ww_k => $ww_w) {
        if (!ww_wert_pruefen($ww_k, $ww_w)) {
            $ww_falsch[] = $ww_k;
        }
    }
    if (!$ww_falsch && (int) $ww_neu['auto_von'] >= (int) $ww_neu['auto_frist']) {
        $ww_falsch[] = 'auto_von';
        $ww_falsch[] = 'auto_frist';
    }
    if ($ww_falsch) {
        $ww_fehler[] = ww_t('AUTO.FEHLER_WERTE');
        $ww_eingaben = ww_eingaben_sammeln('auto', array('auto_quelle', 'auto_von', 'auto_frist', 'auto_stunden',
            'auto_soc'), array('auto_frist_start'), $ww_falsch);
    } else {
        foreach ($ww_neu as $ww_k => $ww_w) {
            $ww_a[$ww_k] = ($ww_k === 'auto_geraete' || $ww_k === 'auto_quelle') ? $ww_w : (int) $ww_w;
        }
        if (ww_config_speichern($ww_a)) {
            $ww_meldungen[] = ww_t('EINST.GESPEICHERT');
            if ($ww_nrn && empty($ww_a['steuerung_ein'])) {
                $ww_hinweise[] = ww_t('AUTO.HINWEIS_STEUERUNG');
            }
        } else {
            $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_SPEICHERN'), ww_e($ww_p['config']));
        }
    }
    $ww_tab = 'tab-settings';
}

/* ---------------- Dienst starten, anhalten, neu starten ---------------- */
if ($ww_post && isset($_POST['dienst'])) {
    $ww_befehl = (string) ww_post_text('dienst');
    /* Der haeufigste Grund, aus dem der Start scheitert, ist der einzige, den
     * die Oberflaeche VORHER kennt: es ist kein Anbieter eingeschaltet. */
    $ww_cfg0 = ww_config();
    if (in_array($ww_befehl, array('start', 'restart'), true)
        && empty($ww_cfg0['hc_ein']) && empty($ww_cfg0['miele_ein']) && empty($ww_cfg0['st_ein'])) {
        $ww_misslungen[] = ww_t('EINST.FEHLER_KEIN_ANBIETER');
        $ww_tab = 'tab-settings';
        $ww_befehl = '';
    }
    if ($ww_befehl !== '') {
        list($ww_ok, $ww_ausgabe) = ww_dienst($ww_befehl);
        if ($ww_ok) {
            $ww_meldungen[] = ww_t('EINST.DIENST_' . strtoupper($ww_befehl)) . ' ' . ww_e($ww_ausgabe);
        } else {
            $ww_misslungen[] = ww_e($ww_ausgabe);
        }
        $ww_tab = 'tab-settings';
    }
}

/* ---------------- Anmeldung der Anbieter ----------------
 * Home Connect: Device Flow - der Dienst holt einen Benutzercode, der Mensch
 * gibt ihn in einem beliebigen Browser ein, dann wird das Token abgeholt.
 * Miele: Authorization Code Flow - es gibt keinen Device Flow. Der Mensch
 * oeffnet die Anmeldeadresse, meldet sich an und kopiert den Code aus der
 * Adresszeile zurueck. */
if ($ww_post && isset($_POST['anmelden'])) {
    $ww_was = (string) ww_post_text('anmelden');
    if ($ww_was === 'hc_start') {
        list($ww_c, $ww_a) = ww_dienst_schalter('--hc-anmelden');
        if ($ww_c === 0) {
            $ww_meldungen[] = ww_t('EINST.HC_BEGONNEN');
        } else {
            $ww_misslungen[] = ww_e($ww_a);
        }
    } elseif ($ww_was === 'hc_fertig') {
        list($ww_c, $ww_a) = ww_dienst_schalter('--hc-fertig');
        if ($ww_c === 0) {
            $ww_meldungen[] = ww_t('EINST.HC_FERTIG');
        } elseif ($ww_c === 2) {
            $ww_misslungen[] = ww_t('EINST.HC_NOCH_NICHT');
        } else {
            $ww_misslungen[] = ww_e($ww_a);
        }
    } elseif ($ww_was === 'miele_code') {
        $ww_code = (string) ww_post_text('miele_code');
        // Manche Browser geben die ganze Adresse zurueck - daraus wird der
        // Code herausgeholt, statt den Benutzer zum Ausschneiden zu zwingen.
        if (preg_match('/[?&]code=([^&\s]+)/', $ww_code, $ww_m)) {
            $ww_code = urldecode($ww_m[1]);
        }
        if (!preg_match('/^[A-Za-z0-9._~+\/-]{4,512}=*$/', $ww_code)) {
            $ww_fehler[] = ww_t('EINST.FEHLER_MIELE_CODE');
        } elseif (!ww_miele_code_ablegen($ww_code)) {
            /* Bauliste C14: der Code geht ueber eine 0600-Datei an den
             * Dienst, nie ueber die Befehlszeile. */
            $ww_misslungen[] = sprintf(ww_t('EINST.FEHLER_MIELE_ABLAGE'), ww_e($ww_p['datadir']));
        } else {
            list($ww_c, $ww_a) = ww_dienst_schalter('--miele-code');
            if ($ww_c === 0) {
                $ww_meldungen[] = ww_t('EINST.MIELE_FERTIG');
            } else {
                $ww_misslungen[] = ww_e($ww_a);
            }
            @unlink($ww_p['datadir'] . '/miele_code');
        }
    } elseif ($ww_was === 'verwerfen') {
        /* Bauliste O8 (02.10.2026): ein loeschender Knopf braucht den
         * Bestaetigungshaken (Regeln/04), und die Meldung nennt den
         * wirklichen Weg. Bis 0.9.36 loeschte ein Klick ohne Rueckfrage beide
         * Anmeldungen und versprach eine Anmeldung "mit Benutzername und
         * Passwort", die der Dienst gar nicht kennt (oberflaeche Befund 10).
         *
         * Auch die halb fertige Home-Connect-Anmeldung wird weggeraeumt:
         * bleibt hc_anmeldung.json liegen, versucht der naechste
         * Anmeldeversuch, die alte - laengst abgelaufene - Sitzung
         * abzuschliessen. */
        if (!isset($_POST['verwerfen_ok'])) {
            $ww_fehler[] = ww_t('EINST.SITZUNG_OHNE_HAKEN');
        } else {
            @unlink($ww_p['datadir'] . '/hc_anmeldung.json');
            $ww_datei = $ww_p['datadir'] . '/token.json';
            if (is_file($ww_datei) && @unlink($ww_datei)) {
                $ww_meldungen[] = ww_t('EINST.SITZUNG_VERWORFEN');
            } elseif (is_file($ww_datei)) {
                $ww_misslungen[] = sprintf(ww_t('EINST.SITZUNG_FEHLER'), ww_e($ww_datei));
            } else {
                $ww_meldungen[] = ww_t('EINST.SITZUNG_KEINE');
            }
        }
    }
    $ww_tab = 'tab-settings';
}

/* ---------------- Neues Token ----------------
 *
 * Der Knopf ist eine bewusste Entscheidung des Bedieners und tauscht das
 * Token auch dann, wenn alles heil ist. Er faellt aber geschlossen aus,
 * solange die Konfiguration unlesbar ist und eine Zweitschrift MIT
 * Aktionstoken danebenliegt. Mit der Umleitung (PRG) wuerfelt ein Neuladen
 * der Seite nicht noch einmal (Bauliste O1). */
if ($ww_post && isset($_POST['token_neu']) && ww_token_gesperrt()) {
    $ww_fehler[] = ww_t('WACHE.KEIN_TOKEN');
    $ww_tab = 'tab-loxone';
} elseif ($ww_post && isset($_POST['token_neu'])) {
    $ww_cfg = ww_config();
    $ww_cfg['aktionstoken'] = ww_token_erzeugen();
    if (ww_config_speichern($ww_cfg)) {
        $ww_meldungen[] = ww_t('LOX.TOKEN_NEU');
    } else {
        $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_SPEICHERN'), ww_e($ww_p['config']));
    }
    $ww_tab = 'tab-loxone';
}

/* ---------------- Log leeren ----------------
 * Bauliste O5: Erfolg nur bei wirklicher Wirkung. Bis 0.9.36 meldete die
 * Seite "Logdatei geleert", auch wenn an der Stelle ein Verzeichnis lag
 * (oberflaeche Befund 6). */
if ($ww_post && isset($_POST['log_leeren'])) {
    if (!is_dir(dirname($ww_p['log']))) {
        @mkdir(dirname($ww_p['log']), 0775, true);
    }
    $ww_lz = '[' . date('Y-m-d H:i:s') . '] ' . ww_t('LOG.GELEERT') . "\n";
    if (@file_put_contents($ww_p['log'], $ww_lz) === strlen($ww_lz)) {
        $ww_meldungen[] = ww_t('LOG.GELEERT');
    } else {
        $ww_misslungen[] = sprintf(ww_t('LOG.LEEREN_FEHLER'), ww_e($ww_p['log']));
    }
    $ww_tab = 'tab-log';
}

/* ---------------- Aktionen des Reiters Test ---------------- */
if ($ww_post && isset($_POST['test'])) {
    list($ww_stand, $ww_text) = ww_test_aktion((string) ww_post_text('test'));
    if ($ww_stand === 1) {
        $ww_meldungen[] = ww_e($ww_text);
    } else {
        $ww_misslungen[] = ww_e($ww_text);
    }
    $ww_tab = 'tab-test';
}
/* Trockenlauf: zeigt, was der Befehl taete. Loest nichts aus - deshalb grau
 * und nicht orange, und deshalb auch dann brauchbar, wenn der Dienst steht. */
if ($ww_post && isset($_POST['trockenlauf'])) {
    $ww_tnr = isset($_POST['test_geraet']) ? (string) ww_post_text('test_geraet') : '1';
    $ww_tprog = (string) ww_post_text('test_programm');
    if (!preg_match('/^[0-9]{1,3}$/', $ww_tnr)) {
        $ww_fehler[] = ww_t('TEST.M_GERAET_UNGUELTIG');
    } elseif ($ww_tprog !== '' && !preg_match('/^[A-Za-z0-9](?!.*\.\.)[A-Za-z0-9._-]{0,79}$/', $ww_tprog)) {
        $ww_fehler[] = ww_t('TEST.M_PROGRAMM_UNGUELTIG');
    } else {
        $ww_takt = (string) ww_post_text('trockenlauf');
        if (!in_array($ww_takt, array('start', 'stop', 'pause', 'fortsetzen', 'ein', 'aus'), true)) {
            $ww_fehler[] = ww_t('TEST.M_UNBEKANNT');
        } else {
            list($ww_c, $ww_testausgabe) = ww_trockenlauf($ww_takt, $ww_tnr, $ww_tprog);
        }
    }
    $ww_tab = 'tab-test';
}
/* Mitschnitt: eine Frist, kein Schalter - er laeuft von selbst ab. */
if ($ww_post && isset($_POST['mitschnitt'])) {
    $ww_sek = preg_match('/^[0-9]{1,4}\z/', (string) ww_post_text('mitschnitt'))
        ? (int) ww_post_text('mitschnitt') : 0;
    $ww_erg = ww_mitschnitt_schalten($ww_sek);
    if ($ww_erg < 0) {
        $ww_fehler[] = sprintf(ww_t('EINST.FEHLER_SPEICHERN'), ww_e($ww_p['config']));
    } elseif ($ww_erg > 0) {
        $ww_meldungen[] = sprintf(ww_t('TEST.M_MITSCHNITT_EIN'), $ww_erg);
    } else {
        $ww_meldungen[] = ww_t('TEST.M_MITSCHNITT_AUS');
    }
    $ww_tab = 'tab-test';
}
if ($ww_post && isset($_POST['selbsttest'])) {
    $ww_testausgabe = ww_selbsttest();
    $ww_tab = 'tab-test';
}
/* Testansage: spricht sofort ueber die eingestellte Ausgabeart (seit 0.9.39 ueber die gemeinsame
 * Sprachausgabe). Die Meldung nennt Ergebnis, Zeichenzahl und HTTP-Code - bei Alexa-NG und Chromecast 4
 * Lox NG mit deren Antwortzeile (ohne Token), nie den Text. POST, Einmalmeldung, 303 wie jeder Knopf. */
/* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): die Knoepfe "Testansage an Ziel n" schicken ansage_test_ziel=n - es spricht
 * nur dieses Ziel; der bisherige Knopf spricht an alle Ziele gleichzeitig. Eine unbrauchbare Nummer spricht nichts. */
/* 0.9.62: Testmeldung an SignalBot (Knopf unter den Ansage-Regeln). */
if ($ww_post && isset($_POST['meld_test'])) {
    list($meld_ok, $meld_satz) = ww_meld_test();
    if ($meld_ok) { $ww_meldungen[] = ww_e($meld_satz); } else { $ww_misslungen[] = ww_e($meld_satz); }
    $ww_tab = 'tab-test';
}
if ($ww_post && (isset($_POST['ansage_test']) || isset($_POST['ansage_test_ziel']))) {
    $ww_tk = ww_ansage_k();
    $ww_tnur = (isset($_POST['ansage_test_ziel']) && ww_mit_zielen()) ? ansage_test_ziel($_POST) : 0;
    if (isset($_POST['ansage_test_ziel']) && $ww_tnur === 0) {
        $ww_tr = array('stand' => 0, 'kennung' => 'ZIEL_UNBEKANNT|-', 'art' => '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    } elseif ($ww_tnur >= 1) {
        $ww_tr = ansage_testansage(ww_ansage_vor_ort(), $ww_tk, $ww_tnur);
    } else {
        $ww_tr = ww_say_ergebnis(ww_t('WW_ANSAGE.TESTTEXT'));
    }
    ww_log('Testansage' . ($ww_tnur >= 1 ? ' an Ziel ' . $ww_tnur : '') . ': ' . ansage_kurz($ww_tr));
    if ($ww_tr['stand'] === 1) {
        $ww_meldungen[] = ww_e(sprintf(ww_t('WW_ANSAGE.TEST_GESENDET'), sprintf(ww_t('WW_ANSAGE.TEST_WAS'),
            (int) $ww_tr['zeichen'], (int) $ww_tr['http']) . ($ww_tr['zeile'] !== '' ? ' ' . $ww_tr['zeile'] : '')));
    } elseif ($ww_tr['stand'] === -1) {
        $ww_hinweise[] = ww_e(sprintf(ww_t('WW_ANSAGE.TEST_NICHTS'), ansage_kennung_text($ww_tr['kennung'], $ww_tk)));
    } else {
        $ww_misslungen[] = ww_e(sprintf(ww_t('WW_ANSAGE.TEST_NICHT'), ansage_kennung_text($ww_tr['kennung'], $ww_tk)));
    }
    $ww_tab = 'tab-test';
}

/* ---------------- Einstellungen sichern ----------------
 *
 * Ausgegeben wird die VOLLE Konfiguration - samt Aktionstoken UND
 * Zugangsdaten, ohne die Sprechtoken (Bauliste A1). 0.9.55: Kopf (_hinweis,
 * _plugin, _fassung, _stand) und Inhalt baut das gemeinsame Sicherungsmodul
 * (ww_sicherung_bauen() -> sicherung_bauen()). Was beim Zurueckspielen
 * abgewiesen wuerde, nennt die Datei unter _warnung mit Namen (X-3,
 * Bauliste O6); die Seite zeigt denselben Hinweis gelb am Knopf. Ein Download
 * bleibt ohne Umleitung. */
if ($ww_post && isset($_POST['ww_sichern'])) {
    $ww_js = sicherung_json(ww_sicherung_bauen());
    if ($ww_js !== '') {
        while (ob_get_level() > 0) { @ob_end_clean(); }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="weissware_einstellungen_'
               . date('Ymd_His') . '.json"');
        echo $ww_js;
        exit;
    }
    $ww_fehler[] = ww_t('EINST.SICH_SCHREIBFEHLER');
    $ww_tab = 'tab-settings';
}

/* ---------------- Einstellungen zurueckspielen ----------------
 *
 * 0.9.55: den Eingang prueft das gemeinsame Sicherungsmodul (sicherung_eingang(), Modul 1.1.0,
 * Entscheidung des Hausherrn 12.11.2026) - in jeder Linie gleich: zuerst der Haken zurueck_ok (ohne
 * ihn wird nichts gelesen und nichts geaendert), dann is_uploaded_file() (sonst liesse sich jede
 * Datei des Servers unterschieben) und die Groessengrenze des Moduls (256 KB wie bisher hier).
 * Danach liest, prueft und spielt das Modul zurueck (sicherung_zurueckspielen(), Beschreibung
 * ww_sicherung_beschreibung()): Unbekanntes wird mit Namen verworfen, leere Werte lassen den
 * bisherigen stehen, eine Beanstandung aendert GAR NICHTS (alle Beanstandungen, nicht nur die
 * erste). ww_config_speichern() schreibt Konfiguration und Zweitschrift, ww_zugang_speichern() die
 * Zugangsdaten aus dem Teil "zugang"; das Modul misst danach, ob die Zweitschrift inhaltsgleich ist,
 * und ww_sicherung_nachziehen() sagt, was mit dem Dienst geschah. */
if ($ww_post && isset($_POST['ww_zurueck'])) {
    list($ww_roh, $ww_ab) = sicherung_eingang(ww_sicherung_beschreibung(), $_POST, $_FILES, 'ww_sicherung');
    if ($ww_ab !== null) {
        $ww_sm = sicherung_meldungen(ww_sicherung_beschreibung(), $ww_ab);
        foreach ($ww_sm['fehler'] as $ww_x) { $ww_fehler[] = $ww_x; }
    } else {
        $ww_b = ww_sicherung_beschreibung();
        $ww_b['speichern'] = function ($neu, $jetzt, $r) use (&$ww_misslungen) {
            if (!ww_config_speichern($neu)) { return false; }
            $z = isset($r['teile']['zugang']) ? $r['teile']['zugang'] : null;
            if (is_array($z) && $z && !ww_zugang_speichern($z)) {
                $ww_misslungen[] = ww_t('EINST.SICH_ZUGANG_FEHL');
            }
            return true;
        };
        $ww_b['zweitschrift'] = function () { $p = ww_paths(); return array($p['config'], $p['sicherung']); };
        $ww_b['nachziehen'] = 'ww_sicherung_nachziehen';
        $ww_b['log'] = 'ww_log';
        $ww_r = sicherung_zurueckspielen($ww_b, $ww_roh);
        $ww_sm = sicherung_meldungen($ww_b, $ww_r);
        foreach ($ww_sm['fehler'] as $ww_x) { $ww_fehler[] = $ww_x; }
        foreach ($ww_sm['hinweise'] as $ww_x) { $ww_meldungen[] = $ww_x; }
    }
    $ww_tab = 'tab-settings';
}

/* ---------------- Umleitung nach jedem POST (PRG, Bauliste O1) ----------------
 * Ergebnis, Testausgabe und - nach einer Beanstandung - die Eingaben reisen
 * in der Einmalmeldung; die Seite selbst kommt mit dem GET. Laesst sich die
 * Einmalmeldung nicht ablegen, wird die Seite unmittelbar gezeigt (mit einem
 * Satz, warum) - eine Meldung, die verloren geht, ist schlimmer als ein F5,
 * das wiederholt. */
if ($ww_post) {
    $ww_ziel = in_array($ww_tab, $ww_reiter_ids, true) ? $ww_tab : 'tab-settings';
    if (ww_einmal_schreiben(array('meldungen' => $ww_meldungen, 'fehler' => $ww_fehler,
                                  'misslungen' => $ww_misslungen,
                                  'hinweise' => $ww_hinweise, 'testausgabe' => $ww_testausgabe,
                                  'eingaben' => $ww_eingaben))) {
        header('Location: index.php?form=' . substr($ww_ziel, 4), true, 303);
        exit;
    }
    $ww_misslungen[] = sprintf(ww_t('ALLG.EINMAL_FEHLER'), ww_e($ww_p['datadir']));
}

/* ---------------- Laden ---------------- */
$ww_cfg = ww_config();
$ww_token = ww_token();
/* Leer heisst: die Konfiguration ist unlesbar, die Selbstheilung kam nicht
 * durch, und es wurde bewusst KEIN neues Token gewuerfelt (ww_token_gesperrt()).
 * Das gehoert dem Bediener gesagt - der Reiter "Einbindung in Loxone" zeigte
 * sonst Adressen mit leerem token= an, die niemand gebrauchen kann. */
if ($ww_token === '') {
    $ww_fehler[] = ww_t('WACHE.KEIN_TOKEN');
}
$ww_zg = ww_zugang();
$ww_geraete = ww_geraete();
$ww_zustand = ww_zustand();
$ww_alter = ww_alter();
$ww_pid = ww_dienst_pid();
$ww_mqtt = ww_mqtt_zustand();
$ww_pyv = ww_python_fassung();
$ww_hc_an = ww_hc_anmeldung();
$ww_ang = array('homeconnect' => ww_angemeldet('homeconnect'),
                'miele' => ww_angemeldet('miele'));
/* Nachfassung 30.10.2026 (am Geraet belegt): "angemeldet" hiess bisher nur
 * "es liegt ein Erneuerungstoken". Am Geraet scheiterte die Erneuerung seit
 * rund 15 Tagen mit 400, und die Seite zeigte trotzdem "angemeldet". Die
 * Bewertung steht in ww_erneuerung_scheitert() (ww_lib.php), damit Seite und
 * Selbsttest dieselbe Antwort geben. */
$ww_ang_fehl = array('homeconnect' => ww_erneuerung_scheitert('homeconnect'),
                     'miele' => ww_erneuerung_scheitert('miele'));
$ww_miele_adresse = 'https://api.mcs3.miele.com/thirdparty/login'
    . '?response_type=code&client_id=' . rawurlencode($ww_zg['miele_client_id'])
    . '&redirect_uri=' . rawurlencode('http://localhost')
    . '&scope=' . rawurlencode('openid mcs_thirdparty_read mcs_thirdparty_write')
    . '&state=loxberry';
$ww_libv = ww_bibliothek_fassung();
$ww_host = isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
    ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
    : (gethostname() ?: 'loxberry');
$ww_basis = 'http://' . $ww_host . '/plugins/' . $ww_p['plugin'] . '/index.php';
$ww_logzeilen = array();
if (is_file($ww_p['log'])) {
    $ww_logzeilen = array_slice(
        ww_log_ende($ww_p['log'], 400),
        0, 400);
}

$ww_rahmen = class_exists('LBWeb', false);


if ($ww_rahmen) {
    require_once __DIR__ . '/fassung.php';   // Fassung im Titel: gemeinsames Stueck fassung.php (21.11.2026)
    LBWeb::lbheader(plugin_kopftitel('Weissware Cloud', __DIR__), 'https://wiki.loxberry.de/', 'help.html');
}

?>
<style>
/* Hausstandard, wortgetreu aus VORLAGE_hausstandard.css.html uebernommen.
   Nicht neu erfinden: der Knopf-Fehler vom 30.07.2026 steckte in sieben
   Plugins gleichzeitig, weil jedes seine eigene Kopie hatte. */
.sm-wrap { max-width: 980px; margin: 0 auto; font-family: -apple-system, 'Segoe UI', Roboto, sans-serif; color: #333; }
.sm-wrap, .sm-wrap *, .sm-tabs, .sm-tabs * { text-shadow: none !important; }
.sm-wrap h2 { color: #6dac20; margin: 24px 0 10px; font-size: 1.15em; border-bottom: 2px solid #e0e0e0; padding-bottom: 6px; }
.sm-wrap h3 { color: #4f7d17; font-size: 1.0em; font-weight: 700; margin: 16px 0 2px; }
.sm-tabs { display: flex; gap: 4px; margin: 14px 0 0; border-bottom: 2px solid #6dac20; flex-wrap: wrap; }
.sm-tab { background: #eee; border: 1px solid #ccc; border-bottom: 0; border-radius: 8px 8px 0 0;
          padding: 9px 18px; font-size: 0.95em; color: #444 !important; text-decoration: none; display: inline-block; }
.sm-tab.sm-active { background: #6dac20; color: #fff !important; border-color: #6dac20; font-weight: 600; }
.sm-feld { margin: 14px 0; }
.sm-feld > label { display: block; font-weight: 600; font-size: 0.9em; color: #555; margin: 0 0 4px; }
.sm-feld .ui-input-text, .sm-feld .ui-select, .sm-feld .ui-textinput { max-width: 520px; }
.sm-feld .ui-input-text input, .sm-feld .ui-input-text textarea { font-size: 0.95em; }
.sm-hilfe { font-size: 0.85em; color: #555; margin: 4px 0 0; max-width: 640px; }
.sm-step { border: 1px solid #ddd; border-left: 4px solid #6dac20; background: #fafafa;
    border-radius: 6px; padding: 12px 14px; margin: 12px 0; font-size: 0.92em; line-height: 1.5; }
.sm-tbl { border-collapse: collapse; width: 100%; margin: 8px 0; font-size: 0.9em; }
.sm-tbl th, .sm-tbl td { border: 1px solid #ccc; padding: 5px 7px; text-align: left; vertical-align: top; }
.sm-tbl th { background: #eef3e6; font-weight: 600; }
.sm-mono { font-family: Consolas, "Courier New", monospace; background: #f0f0f0;
    padding: 1px 4px; border-radius: 3px; font-size: 0.94em; word-break: break-all; }
.sm-pre { background: #f4f4f4; border: 1px solid #ccc; padding: 10px; font-size: 0.85em;
    overflow: auto; margin: 8px 0; white-space: pre-wrap; }
.sm-knopfreihe { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0 4px; align-items: stretch; }
.sm-knopfreihe form { margin: 0; display: flex; flex-wrap: wrap; gap: 10px; max-width: 100%; }
.sm-knopfreihe form > label, .sm-knopfreihe form > input { align-self: center; }
@media (max-width: 640px) {
    .sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn { min-width: 0; max-width: 100%; box-sizing: border-box; white-space: normal; flex-shrink: 1; }
    .sm-wrap select[data-role], .sm-wrap textarea[data-role], .sm-wrap input[data-role] { max-width: 100%; box-sizing: border-box; }
    .sm-wrap label { white-space: normal; }
    .sm-wrap code, .sm-wrap .sm-mono { overflow-wrap: anywhere; }
}
.sm-wrap .sm-knopfreihe .sm-btn, .sm-wrap a.sm-btn, .sm-wrap button.sm-btn {
    flex: 0 0 auto; min-width: 250px; text-align: center; display: inline-flex;
    align-items: center; justify-content: center; line-height: 1.25;
    padding: 10px 14px !important; border-radius: 6px !important;
    color: #fff !important; text-decoration: none !important; font-size: 0.92em;
    border: 0 !important; cursor: pointer; font-weight: 600 !important;
    text-shadow: none !important; box-shadow: none !important;
    opacity: 1 !important; margin: 0 !important; width: auto !important; }
.sm-kacheln { display: flex; flex-wrap: wrap; gap: 10px; margin: 10px 0; }
.sm-kachel { border: 1px solid #ddd; border-radius: 10px; padding: 10px 14px; min-width: 130px; }
.sm-kachel b { display: block; font-size: 1.35em; color: #33691e; }
.sm-legende { display: flex; flex-wrap: wrap; gap: 14px; margin: 10px 0 2px; font-size: 0.86em; color: #555; }
.sm-legende span { display: inline-flex; align-items: center; gap: 6px; }
.sm-punkt { width: 13px; height: 13px; border-radius: 3px; display: inline-block; }
.sm-wrap .sm-btn.sm-b-lesen   { background: #6dac20 !important; }
.sm-wrap .sm-btn.sm-b-technik { background: #546e7a !important; }
.sm-wrap .sm-btn.sm-b-aktion  { background: #e0620d !important; }
.sm-wrap .sm-btn.sm-b-lesen:hover,   .sm-wrap .sm-btn.sm-b-lesen:focus   { background: #5c9219 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-technik:hover, .sm-wrap .sm-btn.sm-b-technik:focus { background: #435962 !important; color: #fff !important; }
.sm-wrap .sm-btn.sm-b-aktion:hover,  .sm-wrap .sm-btn.sm-b-aktion:focus  { background: #b84f0a !important; color: #fff !important; }
.sm-punkt.sm-b-lesen   { background: #6dac20; }
.sm-punkt.sm-b-technik { background: #546e7a; }
.sm-punkt.sm-b-aktion  { background: #e0620d; }
.sm-seite { display: none; padding-top: 4px; }
.sm-seite.sm-active { display: block; }
.sm-hinweis { border: 1px solid #cfe3b0; background: #f2f8ea; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-warnung { border: 1px solid #f0c9a0; background: #fdf4ec; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-fehler { border: 1px solid #ef9a9a; background: #ffebee; border-radius: 6px;
    padding: 10px 12px; margin: 12px 0; font-size: 0.9em; }
.sm-an  { color: #1a7f1a; font-weight: 700; }
.sm-aus { color: #b00000; font-weight: 700; }
.sm-log { background: #1e1e1e; color: #d4d4d4; font-family: Consolas, "Courier New", monospace;
    font-size: 0.82em; padding: 12px; border-radius: 8px; max-height: 480px; overflow: auto;
    white-space: pre-wrap; }

/* Nachgetragene Definitionen (CSS-Luecken-Durchgang 13.08.2026):
   benutzt, aber nie definiert - wortgleich aus der Hausstandard-Vorlage
   bzw. der Referenzimplementierung uebernommen. */
.sm-row { display: flex; gap: 12px; }
.sm-row > div { flex: 1; }

/* Der Ansage- und der MQTT-Abschnitt stehen in .sm-row, nicht in .sm-feld.
   Ohne eigene Regeln bekommen ihre Beschriftungen kein display:block und
   ihre Eingabefelder keine Breite: die drei Spalten wurden unterschiedlich
   breit und standen nicht untereinander. AWM-Abfuhr und Abfahrtsassistent
   stylen dafuer global unter .sm-wrap; hier ist es auf .sm-row begrenzt,
   damit die uebrigen Reiter unveraendert bleiben. */
.sm-row > div > label { display: block; font-weight: 600; font-size: 0.9em; color: #555; margin: 0 0 4px; }
.sm-row > div input[type=text], .sm-row > div input[type=number],
.sm-row > div select, .sm-row > div textarea,
.sm-feld input[type=text], .sm-feld input[type=number], .sm-feld input[type=password],
.sm-feld select, .sm-feld textarea {
  width: 100%; padding: 8px 10px; border: 1px solid #ccc; border-radius: 6px;
  font-size: 0.95em; box-sizing: border-box; }
.sm-feld input[type=text], .sm-feld input[type=number], .sm-feld input[type=password],
.sm-feld select, .sm-feld textarea { max-width: 520px; }
/* Ein Auswahlfeld muss man als Auswahlfeld erkennen. Nachgezogen am
   05.09.2026 nach Regeln/04; Wortlaut aus VORLAGE_hausstandard.css.html.

   Am Geraet gemessen (LoxBerry 4.0.0.15, components.css): die Rahmen-CSS
   zeichnet seit der neuen Oberflaeche selbst einen Pfeil - Regel
   ".lb-content select". Darauf kann sich eine Plugin-Oberflaeche nicht
   verlassen: die Regel gibt es erst seit dieser Fassung, und die eigene
   Feldregel loescht sie, sobald sie die Kurzform "background:" benutzt.
   Dann steht ein Auswahlfeld da, das aussieht wie ein Textfeld.

   Die Raute im SVG wird als %23 geschrieben: eine rohe Raute beendet in
   einer CSS-Adresse den Wert. */
.sm-wrap select, .sm-row > div select {
    appearance: none; -webkit-appearance: none; -moz-appearance: none;
    background-image: url("data:image/svg+xml;charset=UTF-8,%3Csvg xmlns='http://www.w3.org/2000/svg' width='14' height='9' viewBox='0 0 14 9'%3E%3Cpath d='M1 1l6 6 6-6' fill='none' stroke='%234f7d17' stroke-width='2'/%3E%3C/svg%3E");
    background-repeat: no-repeat; background-position: right 10px center;
    padding-right: 32px; cursor: pointer; }
.sm-tbl select { padding-right: 28px; background-position: right 7px center; }

/* Markierung eines beanstandeten Feldes (X-2, Regeln/04; Bauliste O2) -
   Bauform Spotpreis Tibber 0.9.25. */
.sm-wrap .sm-beanstandet { border: 2px solid #c62828 !important; background: #fff5f5 !important; }
.sm-wrap input[type=checkbox].sm-beanstandet { outline: 2px solid #c62828; outline-offset: 2px; }

/* Welle Bild 16 (0.9.42): drei Seiten aus dem Musterprojekt in Schritt 8 - Bild, Ueberschrift, Schritte und
   Hinweise je Seite (wie Funkwacht 1.0.15). */
.sm-bild { margin: 12px 0; }
.sm-bild img { max-width: 100%; height: auto; border: 1px solid #ccc; border-radius: 4px; background: #fff; }
.sm-bild figcaption { font-size: .9em; color: #555; margin-top: 4px; }
.sm-wrap h4.sm-h4 { color: #4f7d17; font-size: 0.98em; font-weight: 700; margin: 22px 0 4px;
    padding-top: 10px; border-top: 1px solid #e0e0e0; }
.sm-schritte { margin: 6px 0 0 18px; padding: 0; }
.sm-schritte li { margin: 3px 0; }

</style>
<div class="sm-wrap">

<?php foreach ($ww_meldungen as $ww_m) { ?>
<div class="sm-hinweis"><?= $ww_m ?></div>
<?php } ?>
<?php foreach ($ww_hinweise as $ww_h) { ?>
<div class="sm-warnung"><?= $ww_h ?></div>
<?php } ?>
<?php if ($ww_fehler) { ?>
<div class="sm-fehler"><b><?= ww_e(ww_t('ALLG.BEANSTANDUNG')) ?></b>
<ul style="margin:6px 0 0 18px;padding:0;">
<?php foreach ($ww_fehler as $ww_f) { ?><li><?= $ww_f ?></li><?php } ?>
</ul></div>
<?php } ?>
<?php if ($ww_misslungen) { ?>
<div class="sm-fehler"><b><?= ww_e(ww_t('ALLG.MISSLUNGEN')) ?></b>
<ul style="margin:6px 0 0 18px;padding:0;">
<?php foreach ($ww_misslungen as $ww_f) { ?><li><?= $ww_f ?></li><?php } ?>
</ul></div>
<?php } ?>

<!-- ================= Statuskacheln ================= -->
<div class="sm-kacheln">
  <div class="sm-kachel"><?= ww_e(ww_t('ALLG.DIENST')) ?>
    <b class="<?= $ww_pid ? 'sm-an' : 'sm-aus' ?>"><?= $ww_pid ? ww_e(ww_t('ALLG.LAEUFT')) : ww_e(ww_t('ALLG.GESTOPPT')) ?></b>
    <span class="sm-hilfe"><?= $ww_pid ? 'PID ' . (int) $ww_pid : ww_e(ww_t('ALLG.KEINE_PID')) ?></span>
  </div>
  <div class="sm-kachel"><?= ww_e(ww_t('ALLG.LETZTER_ABRUF')) ?>
    <b><?= $ww_alter < 0 ? '&ndash;' : (int) $ww_alter . ' s' ?></b>
    <span class="sm-hilfe"><?= $ww_alter < 0 ? ww_e(ww_t('ALLG.NIE')) : ww_e(date('d.m.Y H:i:s', time() - $ww_alter)) ?></span>
  </div>
  <div class="sm-kachel"><?= ww_e(ww_t('ALLG.GERAETE')) ?>
    <b><?= count($ww_geraete) ?></b>
    <span class="sm-hilfe"><?= (int) count(array_filter($ww_geraete, function ($g) { return !empty($g['laeuft']); })) ?> <?= ww_e(ww_t('ALLG.IN_BETRIEB')) ?></span>
  </div>
  <!-- Der grosse Wert ist die MQTT-Veroeffentlichung DIESES Plugins (mqtt_ein),
       der Autostart des Gateways steht klein darunter. Bis 0.9.29 stand hier
       der Autostart des Gateways; "MQTT ein" las sich, als sende das Plugin,
       auch wenn es gar nicht veroeffentlichte.
       Vorbild ZendureSolarFlow 0.9.21 und BatterieBMS 0.9.22. Ohne
       MQTT-Abschnitt in general.json heisst der Autostart "nicht feststellbar"
       statt "aus". -->
  <div class="sm-kachel">MQTT
    <b class="<?= !empty($ww_cfg['mqtt_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($ww_cfg['mqtt_ein']) ? ww_e(ww_t('ALLG.EIN')) : ww_e(ww_t('ALLG.AUS')) ?></b>
    <span class="sm-hilfe"><?= ww_e(sprintf(ww_t('ALLG.KACHEL_MQTT_HILFE'),
        !$ww_mqtt['gefunden'] ? ww_t('ALLG.NICHT_FESTSTELLBAR')
        : ($ww_mqtt['autostart'] ? ww_t('ALLG.EIN') : ww_t('ALLG.AUS')))
        . '; ' . sprintf(ww_t('G44.KACHEL_FASSUNG'), (int) $ww_mqtt['fassung'] > 0
            ? 'V' . (int) $ww_mqtt['fassung'] : ww_t('ALLG.NICHT_FESTSTELLBAR'))) ?></span>
  </div>
</div>

<?php
/* Eine Stoerung OHNE Zeitangabe sieht immer aus, als waere sie von eben.
 * zustand.json fuehrt den Zeitpunkt seit jeher mit; angezeigt wurde er nicht.
 * Wer den Dienst anhaelt, sieht die letzte Stoerung sonst noch tagelang so,
 * als bestuende sie fort. */
$ww_st_alter = isset($ww_zustand['ts']) ? max(0, time() - (int) $ww_zustand['ts']) : -1;
if (!empty($ww_zustand['fehler'])) { ?>
<div class="sm-warnung"><b><?= ww_e(ww_t('ALLG.LETZTE_STOERUNG')) ?></b> <?= ww_e($ww_zustand['fehler']) ?>
<?php if ($ww_st_alter >= 0) { ?>
<span class="sm-hilfe"><?= ww_e(sprintf(ww_t('ALLG.STOERUNG_ALTER'), $ww_st_alter)) ?></span>
<?php } ?>
</div>
<?php } ?>

<?php foreach ($ww_geraete as $ww_nr => $ww_fz) { ?>
<div class="sm-hinweis">
<b><?= ww_e($ww_fz['name'] ? $ww_fz['name'] : ww_t('ALLG.OHNE_NAMEN')) ?></b>
(<?= ww_e($ww_nr) ?>, <?= ww_e($ww_fz['anbieter']) ?><?= !empty($ww_fz['typ']) ? ', ' . ww_e($ww_fz['typ']) : '' ?>)
&middot; <?= ww_e(ww_t('ALLG.ZUSTAND')) ?>
<?php if ($ww_fz['zustand'] === null) { ?><span class="sm-aus">&ndash;</span><?php
      } elseif (!empty($ww_fz['laeuft'])) { ?><span class="sm-an"><?= ww_e($ww_fz['zustand_text']) ?></span><?php
      } else { ?><?= ww_e($ww_fz['zustand_text']) ?><?php } ?>
<?php if ($ww_fz['restzeit_min'] !== null) { ?>
&middot; <?= ww_e(ww_t('ALLG.RESTZEIT')) ?> <b><?= (int) $ww_fz['restzeit_min'] ?> min</b>
<?php } ?>
<?php if ($ww_fz['fortschritt'] !== null) { ?>
&middot; <?= (int) $ww_fz['fortschritt'] ?> %
<?php } ?>
<?php if ($ww_fz['fernstart_frei'] === 0) { ?>
&middot; <span class="sm-aus"><?= ww_e(ww_t('ALLG.KEIN_FERNSTART')) ?></span>
<?php } ?>
</div>
<?php } ?>
<?php if ($ww_zustand && !empty($ww_zustand['ausfaelle'])) { ?>
<div class="sm-warnung"><b><?= ww_e(ww_t('ALLG.AUSFAELLE')) ?></b>
<?php foreach ($ww_zustand['ausfaelle'] as $ww_a => $ww_g2) { ?>
<br><span class="sm-mono"><?= ww_e($ww_a) ?></span>: <?= ww_e($ww_g2) ?>
<?php } ?>
</div>
<?php } ?>

<!-- Reiterleiste: echte Links, JavaScript faengt den Klick ab. So bleibt jeder
     Reiter verlinkbar, Eingaben in anderen Reitern gehen nicht verloren, und
     faellt das Skript aus, ist die Seite weiterhin bedienbar. -->
<?php
/* Die Leiste steht AUSGESCHRIEBEN da, nicht als Schleife.
 *
 * hausstandard_pruefen.py sucht die Reiter woertlich am Ziel-Attribut der
 * Verweise. Aus einer Schleife erzeugt findet es keinen einzigen und meldet
 * "nicht gemessen" - ein Strich in der Spalte, der leicht wie ein Haken
 * aussieht.
 *
 * Dieser Kommentar nennt die gesuchte Form deshalb NICHT im Wortlaut: ein
 * Beispiel in derselben Schreibweise wird mitgezaehlt, und die Pruefung
 * meldet dann einen Reiter zu viel. Genau das ist hier beim Schreiben
 * passiert.
 * Bis 0.9.6 war das hier so, und die Spalte stand deshalb dauerhaft auf "-".
 * Genau dieser Fehler steht in REGELN_1 zweimal in der Liste eigener Fehler.
 *
 * Der Preis ist eine zweite Stelle, die zu $ww_reiter_ids passen muss. Die
 * Uebereinstimmung prueft der Reiter Test nach - ausgeschrieben UND
 * nachgemessen, nicht ausgeschrieben und gehofft. */
?>
<div class="sm-tabs">
	<a class="sm-tab<?= $ww_tab === 'tab-settings' ? ' sm-active' : '' ?>" data-ziel="tab-settings" href="index.php?form=settings"><?= ww_e(ww_t('REITER.EINSTELLUNGEN')) ?></a>
	<a class="sm-tab<?= $ww_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" data-ziel="tab-schaubild" href="index.php?form=schaubild"><?= ww_e(ww_t('SCHAUBILD.REITER')) ?></a>
	<a class="sm-tab<?= $ww_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" data-ziel="tab-mqtt" href="index.php?form=mqtt">MQTT</a>
	<a class="sm-tab<?= $ww_tab === 'tab-loxone' ? ' sm-active' : '' ?>" data-ziel="tab-loxone" href="index.php?form=loxone"><?= ww_e(ww_t('REITER.LOXONE')) ?></a>
	<a class="sm-tab<?= $ww_tab === 'tab-test' ? ' sm-active' : '' ?>" data-ziel="tab-test" href="index.php?form=test"><?= ww_e(ww_t('REITER.TEST')) ?></a>
	<a class="sm-tab<?= $ww_tab === 'tab-log' ? ' sm-active' : '' ?>" data-ziel="tab-log" href="index.php?form=log"><?= ww_e(ww_t('REITER.LOG')) ?></a>
</div>

<!-- ================= Reiter: Einstellungen ================= -->
<div class="sm-seite<?= $ww_tab === 'tab-settings' ? ' sm-active' : '' ?>" id="tab-settings">
<div class="sm-hinweis"><?= ww_t('EINST.WAS_IST_DAS') ?></div>

<?php if ($ww_pyv !== '' && version_compare($ww_pyv, '3.9.0', '<')) { ?>
<div class="sm-fehler"><?= ww_t('EINST.PYTHON_ZU_ALT') ?></div>
<?php } ?>

<h2><?= ww_e(ww_t('EINST.H_DIENST')) ?></h2>
<p class="sm-hilfe"><?= ww_t('EINST.DIENST_ERKLAERUNG') ?></p>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= ww_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION') ?></span>
</div>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="dienst" value="start"><?= ww_e(ww_t('EINST.K_START')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="dienst" value="restart"><?= ww_e(ww_t('EINST.K_NEUSTART')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="dienst" value="stop"><?= ww_e(ww_t('EINST.K_STOPP')) ?></button>
  </form>
  <form action="index.php" method="post" style="flex-direction:column;align-items:flex-start;gap:4px;">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="anmelden" value="verwerfen"><?= ww_e(ww_t('EINST.K_SITZUNG')) ?></button>
    <label style="display:inline-flex;align-items:center;gap:6px;font-size:0.85em;">
      <input data-role="none" type="checkbox" name="verwerfen_ok" value="1"> <?= ww_e(ww_t('EINST.L_SITZUNG_OK')) ?>
    </label>
  </form>
</div>
<p class="sm-hilfe"><?= ww_t('EINST.SITZUNG_ERKLAERUNG') ?></p>

<form action="index.php" method="post" autocomplete="off">
  <?php echo ww_fmt(); ?>
<input data-role="none" type="hidden" name="speichern" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-settings">

<h2><?= ww_e(ww_t('EINST.H_ANBIETER')) ?></h2>
<div class="sm-hinweis"><?= ww_t('EINST.ANBIETER_ERKLAERUNG') ?></div>

<h3>Home Connect &mdash; Bosch, Siemens, Neff, Gaggenau, Constructa</h3>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="hc_ein" value="1" <?= ww_fh('settings', 'hc_ein', $ww_cfg['hc_ein']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('EINST.L_HC_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="hc_client_id"><?= ww_e(ww_t('EINST.L_HC_ID')) ?></label>
  <input data-role="none" type="text" id="hc_client_id" name="hc_client_id" value="<?= ww_e(ww_fw('settings', 'hc_client_id', $ww_zg['hc_client_id'])) ?>"<?= ww_fm('hc_client_id') ?>>
  <div class="sm-hilfe"><?= ww_t('EINST.H_HC_ID') ?></div>
</div>
<div class="sm-feld">
  <label for="hc_client_secret"><?= ww_e(ww_t('EINST.L_HC_SECRET')) ?></label>
  <input data-role="none" type="password" id="hc_client_secret" name="hc_client_secret" value=""<?= ww_fm('hc_client_secret') ?> placeholder="<?= $ww_zg['hc_secret_laenge'] > 0 ? ww_e(sprintf(ww_t('EINST.GESETZT'), $ww_zg['hc_secret_laenge'])) : ww_e(ww_t('EINST.LEER')) ?>">
  <div class="sm-hilfe"><?= ww_t('EINST.H_HC_SECRET') ?></div>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="hc_simulator" value="1" <?= ww_fh('settings', 'hc_simulator', $ww_cfg['hc_simulator']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('EINST.L_HC_SIMULATOR')) ?>
  </label>
  <div class="sm-hilfe"><?= ww_t('EINST.H_HC_SIMULATOR') ?></div>
</div>

<h3>Miele</h3>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="miele_ein" value="1" <?= ww_fh('settings', 'miele_ein', $ww_cfg['miele_ein']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('EINST.L_MIELE_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="miele_client_id"><?= ww_e(ww_t('EINST.L_MIELE_ID')) ?></label>
  <input data-role="none" type="text" id="miele_client_id" name="miele_client_id" value="<?= ww_e(ww_fw('settings', 'miele_client_id', $ww_zg['miele_client_id'])) ?>"<?= ww_fm('miele_client_id') ?>>
  <div class="sm-hilfe"><?= ww_t('EINST.H_MIELE_ID') ?></div>
</div>
<div class="sm-feld">
  <label for="miele_client_secret"><?= ww_e(ww_t('EINST.L_MIELE_SECRET')) ?></label>
  <input data-role="none" type="password" id="miele_client_secret" name="miele_client_secret" value=""<?= ww_fm('miele_client_secret') ?> placeholder="<?= $ww_zg['miele_secret_laenge'] > 0 ? ww_e(sprintf(ww_t('EINST.GESETZT'), $ww_zg['miele_secret_laenge'])) : ww_e(ww_t('EINST.LEER')) ?>">
</div>

<h3>SmartThings &mdash; Samsung</h3>
<div class="sm-warnung"><?= ww_t('EINST.ST_WARNUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="st_ein" value="1" <?= ww_fh('settings', 'st_ein', $ww_cfg['st_ein']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('EINST.L_ST_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="st_token"><?= ww_e(ww_t('EINST.L_ST_TOKEN')) ?></label>
  <input data-role="none" type="password" id="st_token" name="st_token" value=""<?= ww_fm('st_token') ?> placeholder="<?= $ww_zg['st_laenge'] > 0 ? ww_e(sprintf(ww_t('EINST.GESETZT'), $ww_zg['st_laenge'])) : ww_e(ww_t('EINST.LEER')) ?>">
  <div class="sm-hilfe"><?= ww_t('EINST.H_ST_TOKEN') ?></div>
</div>

<h2><?= ww_e(ww_t('EINST.H_TAKT')) ?></h2>
<div class="sm-hinweis"><?= ww_t('EINST.TAKT_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label for="takt_ruhe"><?= ww_e(ww_t('EINST.L_TAKT_RUHE')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('takt_ruhe') ?>" id="takt_ruhe" name="takt_ruhe" value="<?= ww_e(ww_fw('settings', 'takt_ruhe', $ww_cfg['takt_ruhe'])) ?>" min="60" max="7200"<?= ww_fm('takt_ruhe') ?>>
  <div class="sm-hilfe"><?= ww_t('EINST.H_TAKT_RUHE') ?></div>
</div>
<div class="sm-feld">
  <label for="takt_betrieb"><?= ww_e(ww_t('EINST.L_TAKT_BETRIEB')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('takt_betrieb') ?>" id="takt_betrieb" name="takt_betrieb" value="<?= ww_e(ww_fw('settings', 'takt_betrieb', $ww_cfg['takt_betrieb'])) ?>" min="60" max="3600"<?= ww_fm('takt_betrieb') ?>>
  <div class="sm-hilfe"><?= ww_t('EINST.H_TAKT_BETRIEB') ?></div>
</div>
<div class="sm-feld">
  <label for="sprache"><?= ww_e(ww_t('EINST.L_SPRACHE')) ?></label>
  <?php $ww_spr_w = ww_fw('settings', 'sprache', $ww_cfg['sprache']); ?>
  <select data-role="none" id="sprache" name="sprache"<?= ww_fm('sprache') ?>>
    <option value="de-DE" <?= $ww_spr_w === 'de-DE' ? 'selected' : '' ?>>de-DE</option>
    <option value="en-GB" <?= $ww_spr_w === 'en-GB' ? 'selected' : '' ?>>en-GB</option>
    <option value="en-US" <?= $ww_spr_w === 'en-US' ? 'selected' : '' ?>>en-US</option>
  </select>
  <div class="sm-hilfe"><?= ww_t('EINST.H_SPRACHE') ?></div>
</div>

<h2><?= ww_e(ww_t('EINST.H_STEUERUNG')) ?></h2>
<div class="sm-warnung"><?= ww_t('EINST.STEUERUNG_ERKLAERUNG') ?></div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="steuerung_ein" value="1" <?= ww_fh('settings', 'steuerung_ein', $ww_cfg['steuerung_ein']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('EINST.L_STEUERUNG_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="wartezeit"><?= ww_e(ww_t('EINST.L_WARTEZEIT')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('wartezeit') ?>" id="wartezeit" name="wartezeit" value="<?= ww_e(ww_fw('settings', 'wartezeit', $ww_cfg['wartezeit'])) ?>" min="0" max="<?= (int) WW_WARTEN_WEB ?>"<?= ww_fm('wartezeit') ?>>
  <div class="sm-hilfe"><?= ww_t('EINST.H_WARTEZEIT') ?></div>
</div>

<h2><?= ww_e(ww_t('WW_ANSAGE.H')) ?></h2>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="ansage_ein" value="1" <?= ww_fh('settings', 'ansage_ein', $ww_cfg['ansage_ein']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('WW_ANSAGE.L_EIN')) ?>
  </label>
  <div class="sm-hilfe"><?= ww_t('WW_ANSAGE.H_EIN') ?></div>
</div>
<?php /* Je Ereignis ein eigener Haken, alle ab Werk aus. */ ?>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="ansage_stoerung" value="1" <?= ww_fh('settings', 'ansage_stoerung', $ww_cfg['ansage_stoerung']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('WW_ANSAGE.L_STOERUNG')) ?>
  </label>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="ansage_fernstart" value="1" <?= ww_fh('settings', 'ansage_fernstart', $ww_cfg['ansage_fernstart']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('WW_ANSAGE.L_FERNSTART')) ?>
  </label>
  <div class="sm-hilfe"><?= ww_t('WW_ANSAGE.H_FERNSTART') ?></div>
</div>
<div class="sm-hinweis"><?= ww_e(ww_t('WW_ANSAGE.HAUSFORM')) ?></div>
<?php /* Seit 0.9.39 der Formular-Baustein der gemeinsamen Sprachausgabe (ansage_formular_html()): Klassen
         sm-feld, sm-hilfe, sm-hinweis aus der Vorlage; X-2 ueber ww_fw/ww_fm/ww_fh wie die uebrigen Felder
         (die Sprechtoken reisen nie zurueck); das Umschalt-Skript des Bausteins blendet ein Feld mit
         .sm-beanstandet nie aus. */ ?>
<?= ansage_formular_html(ww_tts(), array(
    'w' => function ($n, $g) { return ww_fw('settings', $n, $g); },
    'm' => function ($n) { return ww_fm($n); },
    'c' => function ($n, $g) { return ww_fh('settings', $n, $g); },
    'modi' => ww_ansage_modi(),
    /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): Tabelle der weiteren Ausgabeziele; nach einer Beanstandung traegt sie das Eingetippte. */
    'ziele' => ww_mit_zielen(),
    'ziele_post' => (ww_fa('settings') && isset($ww_eingaben['werte']) && is_array($ww_eingaben['werte'])) ? ww_ziele_x2_post($ww_eingaben['werte']) : null), ww_ansage_k()); ?>
<?= ansage_regeln_html(ww_ansage_regeln(), array(), array(), array(
    'w' => function ($n, $g) { return ww_fw('settings', $n, $g); },
    'm' => function ($n) { return ww_fm($n); },
    'c' => function ($n, $g) { return ww_fh('settings', $n, $g); },
    'token_vor_ort' => true), ww_ansage_k()) ?>
<?= ww_meld_form_html($ww_cfg) ?>

<?php /* MQTT stand hier bis zu dieser Fassung. Es wohnt jetzt
         vollstaendig im Reiter MQTT - eine Sache, eine Stelle. */ ?>

<div class="sm-legende"><span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION') ?></span></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= ww_e(ww_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>
<?php /* Das Einstellungsformular endet HIER. Bis zu dieser Fassung fehlte
         das schliessende </form>: alle folgenden Formulare der Seite lagen
         dadurch verschachtelt darin. HTML verbietet das, der Browser wirft
         die inneren weg - ihre Knoepfe sendeten also an das Einstellungs-
         formular. Ein Klick auf "Anmeldung verwerfen" oder auf einen
         Testknopf loeste damit ein Speichern der Einstellungen aus. */ ?>

<h2><?= ww_e(ww_t('EINST.H_ANMELDUNG')) ?></h2>
<p class="sm-hilfe"><?= ww_t('EINST.ANMELDUNG_ERKLAERUNG') ?></p>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= ww_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION') ?></span>
</div>

<div class="sm-step"><b>Home Connect</b><br>
<?php
/* Nachfassung 30.10.2026 (am Geraet belegt): bis hierher stand die Abfrage
 * "angemeldet?" VOR der laufenden Anmeldung. Lag noch eine alte Marke in
 * token.json (am Geraet: Erneuerung scheitert seit rund 15 Tagen), zeigte die
 * Seite "angemeldet" und verschluckte Code und Adresse einer gerade begonnenen
 * Anmeldung - die Meldung "Code und Adresse stehen unten" zeigte ins Leere.
 * Eine laufende, nicht abgelaufene Anmeldung (ww_hc_anmeldung() prueft
 * laeuft_ab) hat deshalb Vorrang; die alte Marke wird nur noch genannt. */
if ($ww_hc_an) { ?>
<?php if ($ww_ang['homeconnect']) { ?>
<p><?php if ($ww_ang_fehl['homeconnect']) { ?><span class="sm-aus"><?= ww_e(ww_t($ww_ang_fehl['homeconnect'] === 2 ? 'EINST.ERNEUERUNG_RUHT' : 'EINST.ERNEUERUNG_SCHEITERT')) ?></span><?php } else { ?><span class="sm-an"><?= ww_e(ww_t('EINST.ANGEMELDET')) ?></span><?php } ?>&#32;
&middot; <?= ww_e(ww_t('EINST.HC_ERSETZT')) ?></p>
<?php } ?>
<?= ww_t('EINST.HC_SCHRITT2') ?>
<table class="sm-tbl">
<tr><td><?= ww_e(ww_t('EINST.HC_CODE')) ?></td><td><b class="sm-mono" style="font-size:1.3em;"><?= ww_e($ww_hc_an['user_code']) ?></b></td></tr>
<tr><td><?= ww_e(ww_t('EINST.HC_ADRESSE')) ?></td><td><span class="sm-mono"><?= ww_e($ww_hc_an['verification_uri']) ?></span></td></tr>
<?php
/*
 * Die FERTIGE Adresse, wenn Home Connect eine mitgeschickt hat - sie traegt
 * den Benutzercode bereits in sich.
 *
 * Bis 0.9.21 stand sie nur in hc_anmeldung.json und wurde nie angezeigt; wer
 * sich anmelden wollte, musste den Code aus der Zelle darueber von Hand
 * herausklauben. Markiert man dabei ueber die Zellgrenze, kopiert der Browser
 * einen TABULATOR mit, und Home Connect weist die Adresse ab:
 * "invalid_request: Illegal URI reference ... user_code=\tXXXX-9999".
 * Genau so ist es am 15.09.2026 passiert.
 *
 * Kein Kopieren mehr noetig: ein Klick genuegt. Angezeigt wird sie nur, wenn
 * sie mit http:// oder https:// beginnt - eine Adresse aus fremder Hand
 * gehoert geprueft, bevor sie in ein href geht.
 */
$ww_hc_fertig = isset($ww_hc_an['verification_uri_complete'])
    ? trim((string) $ww_hc_an['verification_uri_complete']) : '';
if ($ww_hc_fertig !== '' && preg_match('#^https?://#', $ww_hc_fertig)) { ?>
<tr><td><?= ww_e(ww_t('EINST.HC_ADRESSE_DIREKT')) ?></td><td><a class="sm-mono" href="<?= ww_e($ww_hc_fertig) ?>" target="_blank" rel="noopener noreferrer"><?= ww_e($ww_hc_fertig) ?></a></td></tr>
<?php } ?>
<tr><td><?= ww_e(ww_t('EINST.HC_GUELTIG')) ?></td><td><?= max(0, (int) $ww_hc_an['laeuft_ab'] - time()) ?> <?= ww_e(ww_t('ALLG.SEKUNDEN')) ?></td></tr>
</table>
<?php } elseif ($ww_ang['homeconnect'] && !$ww_ang_fehl['homeconnect']) { ?>
<span class="sm-an"><?= ww_e(ww_t('EINST.ANGEMELDET')) ?></span>
<?php } else { ?>
<?php if ($ww_ang['homeconnect']) { ?>
<p><span class="sm-aus"><?= ww_e(ww_t($ww_ang_fehl['homeconnect'] === 2 ? 'EINST.ERNEUERUNG_RUHT' : 'EINST.ERNEUERUNG_SCHEITERT')) ?></span></p>
<?php } ?>
<?= ww_t('EINST.HC_SCHRITT1') ?>
<?php } ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="anmelden" value="hc_start"><?= ww_e(ww_t('EINST.K_HC_START')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="anmelden" value="hc_fertig"><?= ww_e(ww_t('EINST.K_HC_FERTIG')) ?></button>
  </form>
</div>
</div>

<div class="sm-step"><b>Miele</b><br>
<?php
/* Bis 0.9.7 stand hier das Wort "angemeldet" als kurze Einblendung, und
 * unmittelbar dahinter - ohne Punkt, ohne Absatz - die vollstaendige
 * Anleitung zum Anmelden. Wer angemeldet war, las trotzdem drei Zeilen
 * darueber, wie man sich anmeldet, und der eine entscheidende Hinweis ging
 * darin unter. Home Connect macht es zwei Kaesten weiter oben richtig: eine
 * Verzweigung, nicht eine Einblendung vor unveraendertem Text. */
if ($ww_ang['miele'] && !$ww_ang_fehl['miele']) { ?>
<p><span class="sm-an"><?= ww_e(ww_t('EINST.ANGEMELDET')) ?></span>
&middot; <?= ww_t('EINST.MIELE_SCHON_ANGEMELDET') ?></p>
<?php } else { ?>
<?php /* Nachfassung 30.10.2026: eine Marke, deren Erneuerung scheitert, ist
         kein "angemeldet" - dann stehen die Schritte zum Neuanmelden da.
         (Miele hat keine laufende Anmeldung, die verschluckt werden koennte:
         Adresse und Codefeld stehen unten in jedem Fall.) */ ?>
<?php if ($ww_ang['miele']) { ?>
<p><span class="sm-aus"><?= ww_e(ww_t($ww_ang_fehl['miele'] === 2 ? 'EINST.ERNEUERUNG_RUHT' : 'EINST.ERNEUERUNG_SCHEITERT')) ?></span></p>
<?php } ?>
<?= ww_t('EINST.MIELE_SCHRITTE') ?>
<?php } ?>
<?php /* Die Anmeldeadresse steht in beiden Faellen da: auch wer angemeldet
         ist, braucht sie zum erneuten Anmelden. */ ?>
<?php if ($ww_zg['miele_client_id'] !== '') { ?>
<p><span class="sm-mono"><?= ww_e($ww_miele_adresse) ?></span></p>
<?php } else { ?>
<div class="sm-warnung"><?= ww_t('EINST.MIELE_OHNE_ID') ?></div>
<?php } ?>
<form action="index.php" method="post">
  <?php echo ww_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-settings">
<div class="sm-feld">
  <label for="miele_code"><?= ww_e(ww_t('EINST.L_MIELE_CODE')) ?></label>
  <input data-role="none" type="text" id="miele_code" name="miele_code" value="">
  <div class="sm-hilfe"><?= ww_t('EINST.H_MIELE_CODE') ?></div>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="anmelden" value="miele_code"><?= ww_e(ww_t('EINST.K_MIELE_CODE')) ?></button>
</div>
</form>
</div>

<div class="sm-step"><b>SmartThings</b><br>
<?= ww_t('EINST.ST_SCHRITTE') ?>
</div>

<h2><?= ww_e(ww_t('EINST.H_ERKANNT')) ?></h2>
<?php if (!$ww_geraete) { ?>
<div class="sm-warnung"><?= ww_t('EINST.KEINE_GERAETE') ?></div>
<?php } else { ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('EINST.T_NR')) ?></th><th><?= ww_e(ww_t('EINST.T_ANBIETER')) ?></th>
    <th><?= ww_e(ww_t('EINST.T_NAME')) ?></th><th><?= ww_e(ww_t('EINST.T_TYP')) ?></th>
    <th><?= ww_e(ww_t('EINST.T_MARKE')) ?></th><th><?= ww_e(ww_t('EINST.T_ZUSTAND')) ?></th>
    <th><?= ww_e(ww_t('EINST.T_FERNSTART')) ?></th><th><?= ww_e(ww_t('EINST.T_KENNUNG')) ?></th></tr>
<?php foreach ($ww_geraete as $ww_nr => $ww_fz) { ?>
<tr><td><?= ww_e($ww_nr) ?></td><td><?= ww_e($ww_fz['anbieter']) ?></td>
    <td><?= ww_e($ww_fz['name']) ?></td><td><?= ww_e($ww_fz['typ']) ?></td>
    <td><?= ww_e($ww_fz['marke']) ?></td>
    <td><?= $ww_fz['zustand'] === null ? '&ndash;' : ww_e($ww_fz['zustand_text']) ?></td>
    <td class="<?= !empty($ww_fz['fernstart_frei']) ? 'sm-an' : 'sm-aus' ?>"><?php
        if ($ww_fz['fernstart_frei'] === null) { echo '&ndash;'; }
        else { echo $ww_fz['fernstart_frei'] ? ww_e(ww_t('ALLG.JA')) : ww_e(ww_t('ALLG.NEIN')); }
    ?></td>
    <td><span class="sm-mono"><?= ww_e($ww_fz['id']) ?></span></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe"><?= ww_t('EINST.KENNUNG_HINWEIS') ?></p>
<?php } ?>

<?php /* ================= Gruppe 44 (0.9.44, E5): Startlogik je Geraet ================= */
$ww_anr = ww_auto_geraete($ww_cfg);
$ww_azu = ww_zustand();
$ww_aq = ww_fw('auto', 'auto_quelle', $ww_cfg['auto_quelle']); ?>
<h2><?= ww_e(ww_t('AUTO.H_TITEL')) ?></h2>
<div class="sm-hinweis"><?= ww_t('AUTO.ERKLAERUNG') ?></div>
<div class="sm-warnung"><?= ww_t('AUTO.PV_START') ?></div>
<form action="index.php" method="post">
  <?php echo ww_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-settings">
<input data-role="none" type="hidden" name="save_auto" value="1">
<?php if (!$ww_geraete) { ?>
<p class="sm-hilfe"><?= ww_t('AUTO.KEINE_GERAETE') ?></p>
<?php } else { ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('AUTO.T_AUTO')) ?></th><th><?= ww_e(ww_t('EINST.T_NR')) ?></th><th><?= ww_e(ww_t('EINST.T_NAME')) ?></th><th><?= ww_e(ww_t('AUTO.T_LAGE')) ?></th></tr>
<?php $ww_ag = ww_auto_gruende();
foreach ($ww_geraete as $ww_nr => $ww_fz) {
    $ww_al = (isset($ww_azu['auto'][(string) $ww_nr]) && is_array($ww_azu['auto'][(string) $ww_nr])) ? $ww_azu['auto'][(string) $ww_nr] : array();
    $ww_gr = isset($ww_al['grund']) ? (int) $ww_al['grund'] : 0; ?>
<tr><td><input data-role="none" type="checkbox" name="auto_nr[]" value="<?= ww_e($ww_nr) ?>" <?= in_array((string) $ww_nr, $ww_anr, true) ? 'checked' : '' ?>></td>
    <td><?= ww_e($ww_nr) ?></td><td><?= ww_e(isset($ww_fz['name']) ? $ww_fz['name'] : '') ?></td>
    <td><?= in_array((string) $ww_nr, $ww_anr, true) ? ww_e(ww_t(isset($ww_ag[$ww_gr]) ? $ww_ag[$ww_gr] : 'AUTO.G0')) : '&ndash;' ?></td></tr>
<?php } ?>
</table>
<?php } ?>
<div class="sm-feld">
  <label for="auto_quelle"><?= ww_e(ww_t('AUTO.L_QUELLE')) ?></label>
  <select data-role="none" id="auto_quelle" name="auto_quelle"<?= ww_fm('auto_quelle') ?>>
    <option value="strompreis" <?= $ww_aq !== 'speicher' ? 'selected' : '' ?>><?= ww_e(ww_t('AUTO.Q_STROMPREIS')) ?></option>
    <option value="speicher" <?= $ww_aq === 'speicher' ? 'selected' : '' ?>><?= ww_e(ww_t('AUTO.Q_SPEICHER')) ?></option>
  </select>
  <div class="sm-hilfe"><?= ww_t('AUTO.H_QUELLE') ?></div>
</div>
<div class="sm-feld">
  <label for="auto_von"><?= ww_e(ww_t('AUTO.L_VON')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('auto_von') ?>" id="auto_von" name="auto_von" min="0" max="22" value="<?= ww_e(ww_fw('auto', 'auto_von', $ww_cfg['auto_von'])) ?>"<?= ww_fm('auto_von') ?>>
</div>
<div class="sm-feld">
  <label for="auto_frist"><?= ww_e(ww_t('AUTO.L_FRIST')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('auto_frist') ?>" id="auto_frist" name="auto_frist" min="1" max="23" value="<?= ww_e(ww_fw('auto', 'auto_frist', $ww_cfg['auto_frist'])) ?>"<?= ww_fm('auto_frist') ?>>
  <div class="sm-hilfe"><?= ww_t('AUTO.H_FENSTER') ?></div>
</div>
<div class="sm-feld">
  <label for="auto_stunden"><?= ww_e(ww_t('AUTO.L_STUNDEN')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('auto_stunden') ?>" id="auto_stunden" name="auto_stunden" min="1" max="24" value="<?= ww_e(ww_fw('auto', 'auto_stunden', $ww_cfg['auto_stunden'])) ?>"<?= ww_fm('auto_stunden') ?>>
</div>
<div class="sm-feld">
  <label for="auto_soc"><?= ww_e(ww_t('AUTO.L_SOC')) ?></label>
  <input data-role="none" type="<?= ww_ftyp('auto_soc') ?>" id="auto_soc" name="auto_soc" min="1" max="100" value="<?= ww_e(ww_fw('auto', 'auto_soc', $ww_cfg['auto_soc'])) ?>"<?= ww_fm('auto_soc') ?>>
</div>
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="auto_frist_start" value="1" <?= ww_fh('auto', 'auto_frist_start', $ww_cfg['auto_frist_start']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('AUTO.L_FRIST_START')) ?>
  </label>
  <div class="sm-hilfe"><?= ww_t('AUTO.H_FRIST_START') ?></div>
</div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= ww_e(ww_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>

<h2><?= ww_t('EINST.H_SICHERUNG') ?></h2>
<div class="sm-hinweis"><?= ww_t('EINST.SICH_ERKLAERUNG') ?></div>
<div class="sm-warnung"><?= ww_t('EINST.SICH_WARNUNG') ?></div>
<?php $ww_sich_namen = ww_sicherung_warnung();
if ($ww_sich_namen) { ?>
<div class="sm-warnung"><?= ww_e(sprintf(ww_t('EINST.SICH_WARN_STAND'), implode(', ', $ww_sich_namen))) ?></div>
<?php } ?>
<div class="sm-knopfreihe">
  <!-- ZWEI GETRENNTE Formulare. Das Sichern schickt einen Download und ruft
       exit auf; das Zurueckspielen braucht enctype="multipart/form-data".
       Wer beides in ein Formular legt, bekommt entweder keinen Upload oder
       einen Download, der das Speichern verschluckt. -->
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="ww_sichern" value="1"><?= ww_t('EINST.K_SICHERN') ?></button>
  </form>
  <form action="index.php" method="post" enctype="multipart/form-data">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-settings">
    <input data-role="none" type="file" name="ww_sicherung" accept=".json">
    <?= sicherung_haken_zeile(ww_sicherung_beschreibung()) ?>
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ww_zurueck" value="1"><?= ww_t('EINST.K_ZURUECK') ?></button>
  </form>
</div>
</div>

<!-- ================= Reiter: Schaubild ================= -->
<div class="sm-seite<?= $ww_tab === 'tab-schaubild' ? ' sm-active' : '' ?>" id="tab-schaubild">
<h2><?= ww_e(ww_t('SCHAUBILD.REITER')) ?></h2>
<?= schaubild_reiter_html($ww_sb, $ww_sb_felder) ?>
</div>

<!-- ================= Reiter: MQTT ================= -->
<div class="sm-seite<?= $ww_tab === 'tab-mqtt' ? ' sm-active' : '' ?>" id="tab-mqtt">

<h2>MQTT</h2>
<form action="index.php" method="post">
  <?php echo ww_fmt(); ?>
<input data-role="none" type="hidden" name="save_mqtt" value="1">
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<div class="sm-feld">
  <label style="display:inline-flex;align-items:center;gap:8px;">
    <input data-role="none" type="checkbox" name="mqtt_ein" value="1" <?= ww_fh('mqtt', 'mqtt_ein', $ww_cfg['mqtt_ein']) ? 'checked' : '' ?>>
    <?= ww_e(ww_t('EINST.L_MQTT_EIN')) ?>
  </label>
</div>
<div class="sm-feld">
  <label for="mqtt_topic"><?= ww_e(ww_t('EINST.L_MQTT_TOPIC')) ?></label>
  <input data-role="none" type="text" id="mqtt_topic" name="mqtt_topic" value="<?= ww_e(ww_fw('mqtt', 'mqtt_topic', $ww_cfg['mqtt_topic'])) ?>" placeholder="weissware"<?= ww_fm('mqtt_topic') ?>>
  <div class="sm-hilfe"><?= ww_t('EINST.H_MQTT_TOPIC') ?></div>
<?php $ww_palt = ww_praefixe_alt($ww_cfg); if ($ww_palt) { ?>
  <div class="sm-hilfe"><?= ww_e(sprintf(ww_t('MQTT.ALT_LISTE'), implode(', ', $ww_palt))) ?></div>
<?php } ?>
</div>
<div class="sm-legende"><span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION') ?></span>
<span><i class="sm-punkt sm-b-lesen"></i> <?= ww_t('LEGENDE.LESEN') ?></span></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= ww_e(ww_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>
<h2><?= ww_e(ww_t('MQTT.H_ZUSTAND')) ?></h2>
<p class="sm-hilfe"><?= ww_t('MQTT.GATEWAY_ERKLAERUNG') ?></p>

<?php if (!$ww_mqtt['gefunden']) { ?>
<div class="sm-fehler"><?= ww_t('MQTT.NICHT_GEFUNDEN') ?></div>
<?php } elseif (!$ww_mqtt['autostart']) { ?>
<div class="sm-fehler"><?= ww_t('MQTT.AUTOSTART_AUS') ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= ww_t('MQTT.AUTOSTART_EIN') ?></div>
<?php } ?>

<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('ALLG.EIGENSCHAFT')) ?></th><th><?= ww_e(ww_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= ww_e(ww_t('MQTT.T_AUTOSTART')) ?></td><td class="<?= $ww_mqtt['autostart'] ? 'sm-an' : 'sm-aus' ?>"><?= $ww_mqtt['autostart'] ? ww_e(ww_t('ALLG.EIN')) : ww_e(ww_t('ALLG.AUS')) ?></td></tr>
<tr><td><?= ww_e(ww_t('MQTT.T_BROKER')) ?></td><td><span class="sm-mono"><?= ww_e($ww_mqtt['broker']) ?>:<?= ww_e($ww_mqtt['brokerport']) ?></span></td></tr>
<tr><td><?= ww_e(ww_t('MQTT.T_UDP')) ?></td><td><span class="sm-mono"><?= (int) $ww_mqtt['udpport'] ?></span></td></tr>
<tr><td><?= ww_e(ww_t('MQTT.T_PLUGIN')) ?></td><td class="<?= !empty($ww_cfg['mqtt_ein']) ? 'sm-an' : 'sm-aus' ?>"><?= !empty($ww_cfg['mqtt_ein']) ? ww_e(ww_t('ALLG.EIN')) : ww_e(ww_t('ALLG.AUS')) ?></td></tr>
</table>

<h2><?= ww_e(ww_t('MQTT.H_ABO')) ?></h2>
<div class="sm-warnung"><?= ww_abo_text() ?></div>
<div class="sm-step">
<?= ww_t('MQTT.ABO_SCHRITTE') ?>
<p><span class="sm-mono"><?= ww_e($ww_cfg['mqtt_topic']) ?>/#</span></p>
</div>

<h2><?= ww_e(ww_t('MQTT.H_THEMEN')) ?></h2>
<p class="sm-hilfe"><?= ww_t('MQTT.THEMEN_ERKLAERUNG') ?></p>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('MQTT.T_THEMA')) ?></th><th><?= ww_e(ww_t('MQTT.T_BEDEUTUNG')) ?></th><th><?= ww_e(ww_t('MQTT.T_RETAIN')) ?></th></tr>
<?php $ww_rt = ww_mqtt_retain();
foreach (ww_mqtt_themen() as $ww_thema => $ww_schluessel) { ?>
<tr><td><span class="sm-mono"><?= ww_e($ww_cfg['mqtt_topic'] . '/' . $ww_thema) ?></span></td>
    <td><?= ww_t($ww_schluessel) ?></td>
    <td><?= ww_e(ww_t(!empty($ww_rt[$ww_thema]) ? 'MQTT.RETAIN_JA' : 'MQTT.RETAIN_NEIN')) ?></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe"><?= ww_t('MQTT.RETAIN_ERKLAERUNG') ?></p>
<p class="sm-hilfe"><?= ww_t('MQTT.PLATZHALTER') ?></p>
<?php /* ================= Gruppe 44 (0.9.44): Gateway V2, Befehlsbruecke, HTTP-Endpunkt ================= */ ?>
<h2><?= ww_e(ww_t('G44.H_V2')) ?></h2>
<?php if ((int) $ww_mqtt['fassung'] === 1) { ?>
<p class="sm-hilfe"><?= ww_t('G44.V2_NUR_V1') ?></p>
<?php } else { $ww_v2 = ww_v2_haken($ww_cfg); ?>
<p class="sm-hilfe"><?= ww_t('G44.V2_TEXT') ?></p>
<?php if (!$ww_v2) { ?><div class="sm-warnung"><?= ww_e(ww_t('PRUEF.V2_LEER')) ?></div><?php } else { ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('MQTT.T_THEMA')) ?></th><th><?= ww_e(ww_t('G44.T_NAME')) ?></th><th>Noncached</th><th><?= ww_e(ww_t('MQTT.T_BEDEUTUNG')) ?></th></tr>
<?php foreach ($ww_v2 as $ww_h) { ?>
<tr><td><span class="sm-mono"><?= ww_e($ww_h['thema']) ?></span></td><td><span class="sm-mono"><?= ww_e($ww_h['name']) ?></span></td>
    <td><?= ww_e(ww_t($ww_h['noncached'] ? 'ALLG.JA' : 'ALLG.NEIN')) ?></td><td><?= $ww_h['bez'] !== '' ? ww_t($ww_h['bez']) : '' ?></td></tr>
<?php } ?>
</table>
<?php } } ?>

<h2><?= ww_e(ww_t('BEFEHL.H_TITEL')) ?></h2>
<div class="sm-warnung"><?= ww_t('BEFEHL.UDP_HINWEIS') ?></div>
<form action="index.php" method="post">
  <?php echo ww_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
<input data-role="none" type="hidden" name="save_bruecke" value="1">
<div class="sm-feld"><label style="display:inline-flex;align-items:center;gap:8px;">
  <input data-role="none" type="checkbox" name="befehle_mqtt_ein" value="1" <?= !empty($ww_cfg['befehle_mqtt_ein']) ? 'checked' : '' ?>>
  <?= ww_e(ww_t('BEFEHL.L_ANNEHMEN')) ?></label><div class="sm-hilfe"><?= ww_t('BEFEHL.H_ANNEHMEN') ?></div></div>
<div class="sm-feld"><label style="display:inline-flex;align-items:center;gap:8px;">
  <input data-role="none" type="checkbox" name="endpunkt_ein" value="1" <?= !empty($ww_cfg['endpunkt_ein']) ? 'checked' : '' ?>>
  <?= ww_e(ww_t('BEFEHL.L_ENDPUNKT')) ?></label><div class="sm-hilfe"><?= ww_t('BEFEHL.H_ENDPUNKT') ?></div></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit"><?= ww_e(ww_t('ALLG.SPEICHERN')) ?></button>
</div>
</form>
<?php list($ww_bl, $ww_blf) = ww_bruecke_liste(); if ($ww_bl === null) { ?>
<div class="sm-warnung"><?= ww_e($ww_blf) ?></div>
<?php } else { ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('MQTT.T_THEMA')) ?></th><th><?= ww_e(ww_t('BEFEHL.T_ART')) ?></th><th><?= ww_e(ww_t('BEFEHL.T_TITEL')) ?></th></tr>
<?php foreach ((isset($ww_bl['befehle']) && is_array($ww_bl['befehle']) ? $ww_bl['befehle'] : array()) as $ww_be) { ?>
<tr><td><span class="sm-mono"><?= ww_e(isset($ww_be['thema']) ? $ww_be['thema'] : '') ?></span></td>
    <td><?= ww_e(isset($ww_be['art']) ? $ww_be['art'] : '') ?></td><td><?= ww_e(isset($ww_be['titel']) ? $ww_be['titel'] : '') ?></td></tr>
<?php } ?>
</table>
<p class="sm-hilfe"><?= ww_t('BEFEHL.H_GERAETE') ?></p>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-mqtt">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="vorlage" value="befehle"><?= ww_e(ww_t('BEFEHL.K_VORLAGE')) ?></button>
  </form>
</div>
<?php } ?>
</div>

<!-- ================= Reiter: Einbindung in Loxone ================= -->
<div class="sm-seite<?= $ww_tab === 'tab-loxone' ? ' sm-active' : '' ?>" id="tab-loxone">
<?php /* Gruppe 44 (G3): die HTTP-Vorlagen sind der bisherige Weg. */ ?>
<div class="sm-hinweis"><?= ww_t('G44.LOX_BISHER') ?><?= empty($ww_cfg['endpunkt_ein']) ? ' ' . ww_t('G44.LOX_AUS') : '' ?></div>
<h2><?= ww_e(ww_t('LOX.H_TITEL')) ?></h2>
<p><?= ww_t('LOX.EINLEITUNG') ?></p>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S1_TITEL')) ?></b><br>
<?= ww_t('LOX.S1_TEXT') ?>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S2_TITEL')) ?></b><br>
<?= ww_t('LOX.S2_TEXT') ?>
<p><span class="sm-mono"><?= ww_e($ww_cfg['mqtt_topic']) ?>/#</span></p>
<div class="sm-warnung"><?= ww_abo_text() ?></div>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S3_TITEL')) ?></b><br>
<?= ww_t('LOX.S3_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('ALLG.EIGENSCHAFT')) ?></th><th><?= ww_e(ww_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= ww_e(ww_t('LOX.T_ADRESSE')) ?></td>
    <td><span class="sm-mono"><?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=status&amp;geraet=1</span></td></tr>
<?php /* Welle Bild 16 (0.9.42, B5): 60 s wie die Vorlage (ww_vorlage_status() 'polling' => '60'); bis 0.9.41
         stand hier 300. */ ?>
<tr><td><?= ww_e(ww_t('LOX.T_ZYKLUS')) ?></td><td>60 <?= ww_e(ww_t('ALLG.SEKUNDEN')) ?></td></tr>
</table>
<?= ww_t('LOX.S3_BEFEHLE') ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('LOX.T_TITEL')) ?></th><th><?= ww_e(ww_t('LOX.T_BEFEHL')) ?></th>
    <th><?= ww_e(ww_t('LOX.T_EINHEIT')) ?></th><th><?= ww_e(ww_t('LOX.T_BEDEUTUNG')) ?></th></tr>
<?php foreach (ww_status_felder() as $ww_feld => $ww_info) { ?>
<tr><td><span class="sm-mono"><?= ww_e(ww_titel(1, $ww_feld)) ?></span></td>
    <td><span class="sm-mono">\i<?= ww_e($ww_feld) ?>=\i\v</span></td>
    <td><?= $ww_info[0] ?></td><td><?= ww_t($ww_info[1]) ?></td></tr>
<?php } ?>
</table>
<div class="sm-warnung"><?= ww_t('LOX.S3_STRICH') ?></div>
<?php if (count($ww_geraete) > 1) { ?>
<p><b><?= ww_e(ww_t('LOX.MEHRERE_GERAETE')) ?></b></p>
<table class="sm-tbl">
<?php /* Spalte 2 fuehrte bis 0.9.6 das Feld 'modell'. Das gibt es im
         gemeinsamen Geraetemodell nicht - dort heissen die Felder 'name',
         'typ' und 'marke' (bin/weissware.py, hc_abbilden/miele_abbilden/
         st_abbilden). Die Spalte blieb deshalb leer, und PHP 8 schrieb je
         Geraet eine Warnung in die Zelle. Sichtbar war das nur mit mehr als
         einem Geraet. Gezeigt wird jetzt der Name, denn diese Tabelle
         beantwortet: welche Adresse gehoert zu welchem Geraet. */ ?>
<tr><th><?= ww_e(ww_t('ALLG.GERAET')) ?></th><th><?= ww_e(ww_t('EINST.T_NAME')) ?></th><th><?= ww_e(ww_t('LOX.T_ADRESSE')) ?></th></tr>
<?php foreach ($ww_geraete as $ww_nr => $ww_fz) { ?>
<tr><td><?= ww_e($ww_nr) ?></td><td><?= ww_e(isset($ww_fz['name']) ? $ww_fz['name'] : '') ?></td>
    <td><span class="sm-mono"><?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=status&amp;geraet=<?= ww_e($ww_nr) ?></span></td></tr>
<?php } ?>
</table>
<?php } ?>
<?php
/* Je erkanntem Geraet eine Knopfreihe. Ist noch keines erkannt, wird die Reihe
 * fuer Geraet 1 angeboten - dann enthaelt die Datei alle Felder, und der
 * Hinweis in der Datei sagt, sie nach dem ersten Abruf erneut zu holen. */
$ww_vnrn = $ww_geraete ? array_keys($ww_geraete) : array('1');
foreach ($ww_vnrn as $ww_vnr) {
    $ww_vname = isset($ww_geraete[$ww_vnr]['name']) ? $ww_geraete[$ww_vnr]['name'] : '';
?>
<p><b><?= ww_e(sprintf(ww_t('LOX.VORLAGEN_FUER'), $ww_vnr)) ?></b><?= $ww_vname !== '' ? ' &middot; ' . ww_e($ww_vname) : '' ?></p>
<div class="sm-knopfreihe">
<?php /* Ausgeschrieben, nicht als Schleife ueber Schluesselnamen: der
         Sprachpruefer sucht woertliche Aufrufe und meldete die drei sonst als
         "definiert, aber nie benutzt" - dieselbe Blindstelle wie bei der
         Reiterleiste. */ ?>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <input data-role="none" type="hidden" name="vorlage_nr" value="<?= ww_e($ww_vnr) ?>">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="vorlage" value="status"><?= ww_e(ww_t('LOX.K_VORLAGE_STATUS')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <input data-role="none" type="hidden" name="vorlage_nr" value="<?= ww_e($ww_vnr) ?>">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="vorlage" value="verbrauch"><?= ww_e(ww_t('LOX.K_VORLAGE_VERBRAUCH')) ?></button>
  </form>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <input data-role="none" type="hidden" name="vorlage_nr" value="<?= ww_e($ww_vnr) ?>">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="vorlage" value="ausgang"><?= ww_e(ww_t('LOX.K_VORLAGE_BEFEHLE')) ?></button>
  </form>
</div>
<?php } ?>
<p><b><?= ww_e(ww_t('LOX.VORLAGEN_DIENST')) ?></b></p>
<div class="sm-knopfreihe">
<?php /* Welle Bild 16 (0.9.42, E4): die Sammelwerte des Dienstes - eine Datei fuer die ganze Anlage, daher
         ohne vorlage_nr (der Handler nimmt dann 1, ww_vorlage_dienst() braucht keine Nummer). */ ?>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <button data-role="none" class="sm-btn sm-b-lesen" type="submit" name="vorlage" value="dienst"><?= ww_e(ww_t('LOX.K_VORLAGE_DIENST')) ?></button>
  </form>
</div>
<p><b><?= ww_e(ww_t('LOX.VORLAGEN_MQTT')) ?></b></p>
<?php /* Gruppe 44 (E6): die MQTT-Importvorlage mit dem VirtualInHttp-Kunstgriff ist gestrichen (Regeln/07
         R2_078). Die Eingaenge legt das Gateway V2 an; die Namen stehen im Reiter MQTT. */ ?>
<p class="sm-hilfe"><?= ww_t('G44.LOX_MQTT_WEG') ?></p>
<div class="sm-hilfe"><?= ww_t('LOX.VORLAGEN_HINWEIS') ?></div>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= ww_t('LEGENDE.LESEN') ?></span>
</div>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S4_TITEL')) ?></b><br>
<?= ww_t('LOX.S4_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('ALLG.EIGENSCHAFT')) ?></th><th><?= ww_e(ww_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= ww_e(ww_t('LOX.T_ADRESSE')) ?></td><td><span class="sm-mono"><?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=verbrauch&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_ZYKLUS')) ?></td><td>300 <?= ww_e(ww_t('ALLG.SEKUNDEN')) ?></td></tr>
</table>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('LOX.T_BEFEHL')) ?></th><th><?= ww_e(ww_t('LOX.T_EINHEIT')) ?></th><th><?= ww_e(ww_t('LOX.T_BEDEUTUNG')) ?></th></tr>
<?php foreach (ww_verbrauch_felder() as $ww_feld => $ww_info) { ?>
<tr><td><span class="sm-mono">\i<?= ww_e($ww_feld) ?>=\i\v</span></td>
    <td><?= $ww_info[0] ?></td><td><?= ww_t($ww_info[1]) ?></td></tr>
<?php } ?>
</table>
<div class="sm-warnung"><?= ww_t('LOX.S4_LEER') ?></div>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S5_TITEL')) ?></b><br>
<?= ww_t('LOX.S5_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('ALLG.EIGENSCHAFT')) ?></th><th><?= ww_e(ww_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_ADRESSE')) ?></td><td><span class="sm-mono">http://<?= ww_e($ww_host) ?></span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_START')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=start&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_START_PROG')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=start&amp;geraet=1&amp;programm=LaundryCare.Washer.Program.Cotton</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_STOP')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=stop&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_PAUSE')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=pause&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_FORTSETZEN')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=fortsetzen&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_EIN')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=ein&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_AUS')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=aus&amp;geraet=1</span></td></tr>
<tr><td><?= ww_e(ww_t('LOX.T_VA_ABRUF')) ?></td>
    <td><span class="sm-mono">/plugins/<?= ww_e($ww_p['plugin']) ?>/index.php?token=<?= ww_e($ww_token) ?>&amp;aktion=abruf</span></td></tr>
</table>
<div class="sm-warnung"><?= ww_t('LOX.S5_WARNUNG') ?></div>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S6_TITEL')) ?></b><br>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('ALLG.EIGENSCHAFT')) ?></th><th><?= ww_e(ww_t('ALLG.WERT')) ?></th></tr>
<tr><td><?= ww_e(ww_t('LOX.T_TOKEN')) ?></td><td><span class="sm-mono"><?= ww_e($ww_token) ?></span></td></tr>
</table>
<?= ww_t('LOX.S6_TEXT') ?>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-loxone">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="token_neu" value="1"><?= ww_e(ww_t('LOX.K_TOKEN_NEU')) ?></button>
  </form>
</div>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION_TOKEN') ?></span>
</div>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S7_TITEL')) ?></b><br>
<?= ww_t('LOX.S7_TEXT') ?>
</div>

<?php
/**
 * Die Baustein-Listen fuer Schritt 8 (Welle Bild 16, 0.9.42; Hausherr 11.10.2026: Vollausstattung, ein
 * absoluter Laie soll das Maximum leicht uebernehmen koennen; Entwurf Welle 16 ww, Entscheidungen 10 und 12).
 * Drei Seiten aus dem LoxBerry-Plugins Musterprojekt, dort in Loxone Config gebaut und verbunden
 * (Musterprojekt/baustein_listen.txt, Abschnitte "Weissware" 30, "Weissware PV-Start" 32 und "Weissware
 * Steuerung und Verbrauch" 20 Zeilen, wortgleich). Je Tabellenzeile EIN Sprachschluessel BAUSTEIN.Z<seite>_<nn>
 * = "Typ | Name | Parameter | Eingaenge" ohne Auszeichnung; jede Zelle und jeder Satz wird maskiert ausgegeben.
 * Die Namen gelten fuer Geraet 1, so wie die Vorlagen sie anlegen (ww_titel(), fest deutsch).
 *
 * Bis 0.9.41 stand hier ww_bausteine() mit 34 Zeilen "Waschen, wenn die Sonne scheint". Dort hing ein
 * Impulsgeber ohne Ausloeser vor "WW 1 Programm (Befehl)", der beim Abfallen stop sendet (B1), und
 * Schwellwertschalter hinter abgefragten Eingaengen meldeten je Abfrage (B2).
 *
 * Rueckgabe: je Seite 'kopf' (Name der Musterseite), 'bild', 'schritte' und 'hinweise' (Saetze), 'zeilen'
 * (je ein Text mit vier Zellen) - alles reiner Text.
 */
function ww_bausteinseiten()
{
    return array(
        array('kopf' => 'Weissware', 'bild' => 'einbindung_loxone.png',
              'schritte' => array(
                  sprintf(ww_t('BAUSTEIN.S1_SCHRITT1'), ww_t('REITER.EINSTELLUNGEN'), ww_t('EINST.H_ERKANNT'), ww_t('REITER.TEST'), ww_t('TEST.K_STATUS')),
                  sprintf(ww_t('BAUSTEIN.S1_SCHRITT2'), ww_t('REITER.LOXONE'), ww_t('LOX.K_VORLAGE_STATUS')),
                  ww_t('BAUSTEIN.S1_SCHRITT3'),
                  ww_t('BAUSTEIN.S1_SCHRITT4'),
                  ww_t('BAUSTEIN.S1_SCHRITT5'),
                  ww_t('BAUSTEIN.S1_SCHRITT6')),
              'zeilen' => array(
                  ww_t('BAUSTEIN.Z1_01'),
                  ww_t('BAUSTEIN.Z1_02'),
                  ww_t('BAUSTEIN.Z1_03'),
                  ww_t('BAUSTEIN.Z1_04'),
                  ww_t('BAUSTEIN.Z1_05'),
                  ww_t('BAUSTEIN.Z1_06'),
                  ww_t('BAUSTEIN.Z1_07'),
                  ww_t('BAUSTEIN.Z1_08'),
                  ww_t('BAUSTEIN.Z1_09'),
                  ww_t('BAUSTEIN.Z1_10'),
                  ww_t('BAUSTEIN.Z1_11'),
                  ww_t('BAUSTEIN.Z1_12'),
                  ww_t('BAUSTEIN.Z1_13'),
                  ww_t('BAUSTEIN.Z1_14'),
                  ww_t('BAUSTEIN.Z1_15'),
                  ww_t('BAUSTEIN.Z1_16'),
                  ww_t('BAUSTEIN.Z1_17'),
                  ww_t('BAUSTEIN.Z1_18'),
                  ww_t('BAUSTEIN.Z1_19'),
                  ww_t('BAUSTEIN.Z1_20'),
                  ww_t('BAUSTEIN.Z1_21'),
                  ww_t('BAUSTEIN.Z1_22'),
                  ww_t('BAUSTEIN.Z1_23'),
                  ww_t('BAUSTEIN.Z1_24'),
                  ww_t('BAUSTEIN.Z1_25'),
                  ww_t('BAUSTEIN.Z1_26'),
                  ww_t('BAUSTEIN.Z1_27'),
                  ww_t('BAUSTEIN.Z1_28'),
                  ww_t('BAUSTEIN.Z1_29'),
                  ww_t('BAUSTEIN.Z1_30')),
              'hinweise' => array(
                  ww_t('BAUSTEIN.S1_H1'),
                  ww_t('BAUSTEIN.S1_H2'),
                  ww_t('BAUSTEIN.S1_H3'),
                  ww_t('BAUSTEIN.S1_H4'),
                  ww_t('BAUSTEIN.S1_H5'),
                  ww_t('BAUSTEIN.S1_H6'),
                  ww_t('BAUSTEIN.S1_H7'),
                  ww_t('BAUSTEIN.S1_H8'))),
        array('kopf' => 'Weissware PV-Start', 'bild' => 'einbindung_loxone_pv_start.png',
              'schritte' => array(
                  sprintf(ww_t('BAUSTEIN.S2_SCHRITT1'), ww_t('REITER.EINSTELLUNGEN'), ww_t('EINST.L_STEUERUNG_EIN')),
                  sprintf(ww_t('BAUSTEIN.S2_SCHRITT2'), ww_t('REITER.LOXONE'), ww_t('LOX.K_VORLAGE_BEFEHLE')),
                  ww_t('BAUSTEIN.S2_SCHRITT3'),
                  ww_t('BAUSTEIN.S2_SCHRITT4'),
                  ww_t('BAUSTEIN.S2_SCHRITT5'),
                  ww_t('BAUSTEIN.S2_SCHRITT6')),
              'zeilen' => array(
                  ww_t('BAUSTEIN.Z2_01'),
                  ww_t('BAUSTEIN.Z2_02'),
                  ww_t('BAUSTEIN.Z2_03'),
                  ww_t('BAUSTEIN.Z2_04'),
                  ww_t('BAUSTEIN.Z2_05'),
                  ww_t('BAUSTEIN.Z2_06'),
                  ww_t('BAUSTEIN.Z2_07'),
                  ww_t('BAUSTEIN.Z2_08'),
                  ww_t('BAUSTEIN.Z2_09'),
                  ww_t('BAUSTEIN.Z2_10'),
                  ww_t('BAUSTEIN.Z2_11'),
                  ww_t('BAUSTEIN.Z2_12'),
                  ww_t('BAUSTEIN.Z2_13'),
                  ww_t('BAUSTEIN.Z2_14'),
                  ww_t('BAUSTEIN.Z2_15'),
                  ww_t('BAUSTEIN.Z2_16'),
                  ww_t('BAUSTEIN.Z2_17'),
                  ww_t('BAUSTEIN.Z2_18'),
                  ww_t('BAUSTEIN.Z2_19'),
                  ww_t('BAUSTEIN.Z2_20'),
                  ww_t('BAUSTEIN.Z2_21'),
                  ww_t('BAUSTEIN.Z2_22'),
                  ww_t('BAUSTEIN.Z2_23'),
                  ww_t('BAUSTEIN.Z2_24'),
                  ww_t('BAUSTEIN.Z2_25'),
                  ww_t('BAUSTEIN.Z2_26'),
                  ww_t('BAUSTEIN.Z2_27'),
                  ww_t('BAUSTEIN.Z2_28'),
                  ww_t('BAUSTEIN.Z2_29'),
                  ww_t('BAUSTEIN.Z2_30'),
                  ww_t('BAUSTEIN.Z2_31'),
                  ww_t('BAUSTEIN.Z2_32')),
              'hinweise' => array(
                  ww_t('BAUSTEIN.S2_H1'),
                  ww_t('BAUSTEIN.S2_H2'),
                  ww_t('BAUSTEIN.S2_H3'),
                  ww_t('BAUSTEIN.S2_H4'),
                  ww_t('BAUSTEIN.S2_H5'),
                  ww_t('BAUSTEIN.S2_H6'),
                  ww_t('BAUSTEIN.S2_H7'))),
        array('kopf' => 'Weissware Steuerung und Verbrauch', 'bild' => 'einbindung_loxone_steuerung_verbrauch.png',
              'schritte' => array(
                  sprintf(ww_t('BAUSTEIN.S3_SCHRITT1'), ww_t('REITER.LOXONE'), ww_t('LOX.K_VORLAGE_VERBRAUCH'), ww_t('LOX.K_VORLAGE_DIENST')),
                  ww_t('BAUSTEIN.S3_SCHRITT2'),
                  ww_t('BAUSTEIN.S3_SCHRITT3')),
              'zeilen' => array(
                  ww_t('BAUSTEIN.Z3_01'),
                  ww_t('BAUSTEIN.Z3_02'),
                  ww_t('BAUSTEIN.Z3_03'),
                  ww_t('BAUSTEIN.Z3_04'),
                  ww_t('BAUSTEIN.Z3_05'),
                  ww_t('BAUSTEIN.Z3_06'),
                  ww_t('BAUSTEIN.Z3_07'),
                  ww_t('BAUSTEIN.Z3_08'),
                  ww_t('BAUSTEIN.Z3_09'),
                  ww_t('BAUSTEIN.Z3_10'),
                  ww_t('BAUSTEIN.Z3_11'),
                  ww_t('BAUSTEIN.Z3_12'),
                  ww_t('BAUSTEIN.Z3_13'),
                  ww_t('BAUSTEIN.Z3_14'),
                  ww_t('BAUSTEIN.Z3_15'),
                  ww_t('BAUSTEIN.Z3_16'),
                  ww_t('BAUSTEIN.Z3_17'),
                  ww_t('BAUSTEIN.Z3_18'),
                  ww_t('BAUSTEIN.Z3_19'),
                  ww_t('BAUSTEIN.Z3_20')),
              'hinweise' => array(
                  ww_t('BAUSTEIN.S3_H1'),
                  ww_t('BAUSTEIN.S3_H2'),
                  ww_t('BAUSTEIN.S3_H3'),
                  ww_t('BAUSTEIN.S3_H4'))),
    );
}
?>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S8_TITEL')) ?></b><br>
<?= ww_t('LOX.S8_TEXT') ?>
<?php foreach (ww_bausteinseiten() as $ww_bs) { ?>
<h4 class="sm-h4"><?= ww_e($ww_bs['kopf']) ?></h4>
<div class="sm-hinweis"><b><?= ww_e(ww_t('BAUSTEIN.SCHRITTE_TITEL')) ?></b>
<ol class="sm-schritte">
<?php foreach ($ww_bs['schritte'] as $ww_bx) { ?>
<li><?= ww_e($ww_bx) ?></li>
<?php } ?>
</ol></div>
<table class="sm-tbl">
<tr><th>#</th><th><?= ww_e(ww_t('LOX.T_BAUSTEIN')) ?></th><th><?= ww_e(ww_t('LOX.T_NAMENSVORSCHLAG')) ?></th>
    <th><?= ww_e(ww_t('LOX.T_PARAMETER')) ?></th><th><?= ww_e(ww_t('LOX.T_EINGAENGE')) ?></th></tr>
<?php foreach ($ww_bs['zeilen'] as $ww_i => $ww_bz) {
    $ww_c = array_pad(explode(' | ', $ww_bz, 4), 4, ''); ?>
<tr><td><?= (int) $ww_i + 1 ?></td><td><?= ww_e($ww_c[0]) ?></td><td><?= ww_e($ww_c[1]) ?></td>
    <td><?= ww_e($ww_c[2]) ?></td><td><?= ww_e($ww_c[3]) ?></td></tr>
<?php } ?>
</table>
<div class="sm-warnung"><b><?= ww_e(ww_t('BAUSTEIN.HINWEISE_TITEL')) ?></b>
<ul class="sm-schritte">
<?php foreach ($ww_bs['hinweise'] as $ww_bx) { ?>
<li><?= ww_e($ww_bx) ?></li>
<?php } ?>
</ul></div>
<figure class="sm-bild">
<img src="<?= ww_e($ww_bs['bild']) ?>" alt="<?= ww_e(ww_t('LOX.BILD_ALT')) ?>" loading="lazy">
<figcaption><?= ww_e(sprintf(ww_t('LOX.BILD_UNTERSCHRIFT'), $ww_bs['kopf'])) ?></figcaption>
</figure>
<div class="sm-hilfe"><?= ww_t('LOX.MUSTERPROJEKT') ?></div>
<?php } ?>
</div>

<div class="sm-step"><b><?= ww_e(ww_t('LOX.S9_TITEL')) ?></b><br>
<?= ww_t('LOX.S9_TEXT') ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('LOX.T_PRUEFUNG')) ?></th><th><?= ww_e(ww_t('LOX.T_ERWARTUNG')) ?></th></tr>
<tr><td><span class="sm-mono"><?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=status</span></td>
    <?php /* Hier stand bis 0.9.6 "WEISSWARE;OK=1;SOC=..." - SOC ist ein
             Batteriewert und kommt in diesem Plugin nirgends vor. Eine
             Altlast wie das AUDI_-Praefix. Der Anwender haette gegen eine
             Erwartung geprueft, die es nie gab. */ ?>
    <td><span class="sm-mono">WEISSWARE;OK=1;ZUSTAND=...</span></td></tr>
<tr><td><span class="sm-mono"><?= ww_e($ww_basis) ?>?aktion=status</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=TOKEN</span> (HTTP 403)</td></tr>
<tr><td><span class="sm-mono"><?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=quatsch</span></td>
    <td><span class="sm-mono">FEHLER;OK=0;GRUND=UNBEKANNTE_AKTION</span> (HTTP 400)</td></tr>
</table>
</div>
</div>

<!-- ================= Reiter: Test ================= -->
<div class="sm-seite<?= $ww_tab === 'tab-test' ? ' sm-active' : '' ?>" id="tab-test">
<h2><?= ww_e(ww_t('TEST.H_SELBSTPRUEFUNG')) ?></h2>
<p class="sm-hilfe"><?= ww_t('TEST.EINLEITUNG') ?></p>
<table class="sm-tbl">
<tr><th style="width:36px;">&nbsp;</th><th><?= ww_e(ww_t('TEST.T_FRAGE')) ?></th><th><?= ww_e(ww_t('TEST.T_BEFUND')) ?></th></tr>
<?php foreach (ww_pruefungen($ww_tab === 'tab-test') as $ww_z) { ?>
<tr><td style="text-align:center;"><?php
    if (isset($ww_z['uhr'])) { echo uhr_zeichen($ww_z['uhr']); }
    elseif ($ww_z['stand'] === 1) { echo '<span class="sm-an">&#10004;</span>'; }
    elseif ($ww_z['stand'] === 0) { echo '<span class="sm-aus">&#10008;</span>'; }
    else { echo '<span style="color:#888;">&#9679;</span>'; }
?></td><td><?= $ww_z['frage'] ?></td><td><?= $ww_z['antwort'] ?></td></tr>
<?php } ?>
</table>

<div class="sm-legende">
<span><i class="sm-punkt sm-b-lesen"></i> <?= ww_t('LEGENDE.LESEN') ?></span>
<span><i class="sm-punkt sm-b-technik"></i> <?= ww_t('LEGENDE.TECHNIK') ?></span>
<span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION') ?></span>
</div>

<h3><?= ww_e(ww_t('TEST.H_LESEN')) ?></h3>
<div class="sm-knopfreihe">
  <a class="sm-btn sm-b-lesen" href="<?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=status&amp;geraet=1" target="_blank"><?= ww_e(ww_t('TEST.K_STATUS')) ?></a>
  <a class="sm-btn sm-b-lesen" href="<?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=verbrauch&amp;geraet=1" target="_blank"><?= ww_e(ww_t('TEST.K_VERBRAUCH')) ?></a>
  <a class="sm-btn sm-b-lesen" href="<?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=geraete" target="_blank"><?= ww_e(ww_t('TEST.K_GERAETE')) ?></a>
</div>

<h3><?= ww_e(ww_t('TEST.H_TECHNIK')) ?></h3>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="selbsttest" value="1"><?= ww_e(ww_t('TEST.K_SELBSTTEST')) ?></button>
  </form>
  <a class="sm-btn sm-b-technik" href="<?= ww_e($ww_basis) ?>?token=<?= ww_e($ww_token) ?>&amp;aktion=roh" target="_blank"><?= ww_e(ww_t('TEST.K_ROH')) ?></a>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="mitschnitt" value="300"><?= ww_e(ww_t('TEST.K_MITSCHNITT_EIN')) ?></button>
  </form>
<?php if (ww_mitschnitt_rest() > 0) { ?>
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="mitschnitt" value="0"><?= ww_e(ww_t('TEST.K_MITSCHNITT_AUS')) ?></button>
  </form>
<?php } ?>
</div>
<div class="sm-hilfe"><?= ww_t('TEST.H_MITSCHNITT') ?></div>
<?php $ww_mz = ww_mitschnitt_zeilen(120); if ($ww_mz) { ?>
<div class="sm-log"><?= ww_e(implode("\n", $ww_mz)) ?></div>
<?php } ?>

<h3><?= ww_e(ww_t('WW_ANSAGE.H_TEST')) ?></h3>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-test">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="ansage_test" value="1"><?= ww_e(ww_t('WW_ANSAGE.K_TEST')) ?></button>
<?php /* Welle Mehrfach-Ziele (Sprachmodul 1.2.1): je weiteres Ziel ein Knopf "Testansage an Ziel n (Geraet (Plugin))";
   ohne weitere Ziele nichts. */
if (ww_mit_zielen()) { echo ansage_testknoepfe_html(ww_tts(), ww_ansage_k(), array('klasse' => 'sm-btn sm-b-aktion')); } ?>
  </form>
<?= ww_ansage_lage_html() ?>
</div>
<div class="sm-hilfe"><?= ww_t('WW_ANSAGE.H_TEST_TEXT') ?></div>
<?php if ($ww_testausgabe !== '') { ?>
<div class="sm-pre"><?= ww_e($ww_testausgabe) ?></div>
<?php } ?>

<h3><?= ww_e(ww_t('TEST.H_SCHALTEN')) ?></h3>
<div class="sm-warnung"><?= ww_t('TEST.SCHALTEN_WARNUNG') ?></div>
<?php if (empty($ww_cfg['steuerung_ein'])) { ?>
<div class="sm-hinweis"><?= ww_t('TEST.SCHALTEN_GESPERRT') ?></div>
<?php } ?>
<form action="index.php" method="post">
  <?php echo ww_fmt(); ?>
<input data-role="none" type="hidden" name="activetab" value="tab-test">
<div class="sm-feld">
  <label for="test_geraet"><?= ww_e(ww_t('TEST.L_GERAET')) ?></label>
  <input data-role="none" type="number" id="test_geraet" name="test_geraet" value="1" min="1" max="99">
</div>
<div class="sm-feld">
  <label for="test_programm"><?= ww_e(ww_t('TEST.L_PROGRAMM')) ?></label>
  <input data-role="none" type="text" id="test_programm" name="test_programm" value="">
  <div class="sm-hilfe"><?= ww_t('TEST.H_PROGRAMM') ?></div>
</div>
<?php /* Der Trockenlauf steht in einer EIGENEN Reihe ueber den orangen Knoepfen:
         lesende und schaltende Knoepfe werden nie gemischt. Er benutzt
         dieselben beiden Felder darueber, deshalb steht er im selben
         Formular. */ ?>
<div class="sm-legende"><span><i class="sm-punkt sm-b-technik"></i> <?= ww_t('LEGENDE.TECHNIK') ?></span></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-technik" type="submit" name="trockenlauf" value="start"><?= ww_e(ww_t('TEST.K_TROCKEN')) ?></button>
</div>
<div class="sm-hilfe"><?= ww_t('TEST.H_TROCKEN') ?></div>
<div class="sm-legende"><span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION') ?></span></div>
<div class="sm-knopfreihe">
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="abruf"><?= ww_e(ww_t('TEST.K_ABRUF')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="start"><?= ww_e(ww_t('TEST.K_START')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="stop"><?= ww_e(ww_t('TEST.K_STOP')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="pause"><?= ww_e(ww_t('TEST.K_PAUSE')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="fortsetzen"><?= ww_e(ww_t('TEST.K_FORTSETZEN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="ein"><?= ww_e(ww_t('TEST.K_EIN')) ?></button>
  <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="test" value="aus"><?= ww_e(ww_t('TEST.K_AUS')) ?></button>
</div>
</form>

<h3><?= ww_e(ww_t('LAUF.H')) ?></h3>
<p class="sm-hilfe"><?= ww_t('LAUF.ERKLAERUNG') ?></p>
<?php $ww_laeufe = ww_laeufe(20); if (!$ww_laeufe) { ?>
<div class="sm-hinweis"><?= ww_t('LAUF.LEER') ?></div>
<?php } else { ?>
<table class="sm-tbl">
<tr><th><?= ww_e(ww_t('LAUF.T_ENDE')) ?></th><th><?= ww_e(ww_t('ALLG.GERAET')) ?></th>
    <th><?= ww_e(ww_t('LAUF.T_PROGRAMM')) ?></th><th><?= ww_e(ww_t('LAUF.T_DAUER')) ?></th>
    <th><?= ww_e(ww_t('LAUF.T_ENERGIE')) ?></th><th><?= ww_e(ww_t('LAUF.T_WASSER')) ?></th></tr>
<?php foreach ($ww_laeufe as $ww_l) {
    // Ein Strich heisst: dieser Wert lag nicht vor. Nie eine 0.
    $ww_w = function ($v) { return ($v === null || $v === '') ? '&ndash;' : ww_e($v); }; ?>
<tr><td><?= ww_e(date('d.m.Y H:i', (int) $ww_l['ts'])) ?></td>
    <td><?= ww_e($ww_l['name'] !== '' ? $ww_l['name'] : $ww_l['geraet']) ?></td>
    <td><?= $ww_w(isset($ww_l['programm']) ? $ww_l['programm'] : null) ?></td>
    <td><?= $ww_w(isset($ww_l['laufmin']) ? $ww_l['laufmin'] : null) ?></td>
    <td><?= $ww_w(isset($ww_l['energie_kwh']) ? $ww_l['energie_kwh'] : null) ?></td>
    <td><?= $ww_w(isset($ww_l['wasser_l']) ? $ww_l['wasser_l'] : null) ?></td></tr>
<?php } ?>
</table>
<?php } ?>

<div class="sm-warnung"><b><?= ww_e(ww_t('TEST.H_UNGEPRUEFT')) ?></b><br><?= ww_t('TEST.UNGEPRUEFT') ?></div>
</div>

<!-- ================= Reiter: Logdateien ================= -->
<div class="sm-seite<?= $ww_tab === 'tab-log' ? ' sm-active' : '' ?>" id="tab-log">
<?php /* Gruppe 44: Protokoll der Befehlsbruecke und Fehlerausgabe des Waechters (je die letzten 40 Zeilen). */
foreach (array('befehle_start.log' => 'G44.LOG_BRUECKE', 'cron.err' => 'G44.LOG_CRONERR') as $ww_lf => $ww_lt) {
    $ww_lp = $ww_p['logdir'] . '/' . $ww_lf;
    if (is_file($ww_lp) && filesize($ww_lp) > 0) { ?>
<h3><?= ww_e(ww_t($ww_lt)) ?></h3>
<div class="sm-log"><?= ww_e(implode("\n", ww_log_ende($ww_lp, 40))) ?></div>
<?php } } ?>
<h2><?= ww_e(ww_t('LOG.H_TITEL')) ?></h2>
<?php
if (class_exists('LBWeb', false) && method_exists('LBWeb', 'loglist_html')) {
    echo LBWeb::loglist_html();
}
?>
<p class="sm-hilfe"><?= ww_t('LOG.ERKLAERUNG') ?><br>
<span class="sm-mono"><?= ww_e($ww_p['log']) ?></span></p>
<?php if ($ww_logzeilen) { ?>
<div class="sm-log"><?= ww_e(implode("\n", $ww_logzeilen)) ?></div>
<?php } else { ?>
<div class="sm-hinweis"><?= ww_t('LOG.LEER') ?></div>
<?php } ?>
<div class="sm-legende">
<span><i class="sm-punkt sm-b-aktion"></i> <?= ww_t('LEGENDE.AKTION_LOG') ?></span>
</div>
<div class="sm-knopfreihe">
  <form action="index.php" method="post">
    <?php echo ww_fmt(); ?>
    <input data-role="none" type="hidden" name="activetab" value="tab-log">
    <button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="log_leeren" value="1"><?= ww_e(ww_t('LOG.K_LEEREN')) ?></button>
  </form>
</div>
</div>

</div><!-- /sm-wrap -->

<script>
(function () {
	var reiter = document.querySelectorAll('.sm-tab');
	function zeige(id) {
		reiter.forEach(function (r) { r.classList.toggle('sm-active', r.dataset.ziel === id); });
		document.querySelectorAll('.sm-seite').forEach(function (s) { s.classList.toggle('sm-active', s.id === id); });
		document.querySelectorAll('input[name="activetab"]').forEach(function (f) { f.value = id; });
		if (history.replaceState) { history.replaceState(null, '', 'index.php?form=' + id.replace('tab-', '')); }
	}
	reiter.forEach(function (r) {
		r.addEventListener('click', function (e) { e.preventDefault(); zeige(r.dataset.ziel); });
	});
	zeige(<?= json_encode($ww_tab) ?>);
})();
</script>
<script src="beschriftung.js?v=<?= (int) @filemtime(__DIR__ . '/beschriftung.js') ?>" defer></script>
<?php
if ($ww_rahmen) {
    LBWeb::lbfooter();
}
