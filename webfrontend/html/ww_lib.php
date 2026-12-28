<?php
/**
 * Weissware Cloud - gemeinsame Bibliothek
 *
 * Liegt bewusst unter webfrontend/html/, weil der Miniserver-Endpunkt sie
 * ebenso braucht wie die Oberflaeche. Nur so gibt es EINE Datei statt zweier
 * Kopien, die auseinanderlaufen. Die Oberflaeche unter htmlauth/ laedt sie von
 * hier (drei Kandidatenpfade: installiert und im Archiv).
 *
 * Die Bibliothek spricht NIE mit der Hersteller-Schnittstelle. Sie liest den
 * Zwischenspeicher, den bin/weissware.py schreibt, und legt Schreibbefehle in
 * einer Warteschlange ab. Ein Plugin, das den Datenabruf in der Oberflaeche
 * oder im Endpunkt erledigt, ist falsch gebaut - auch wenn es funktioniert.
 *
 * Praefix 'ww_', weil LBWeb::lbheader() SDK-Globale setzt und gleichnamige
 * Plugin-Variablen ueberschreiben wuerde.
 * Kompatibel mit PHP 7.4 und PHP 8.x (LoxBerry 3.x/4.x).
 */

if (!function_exists('ww_e')) {
    function ww_e($s)
    {
        return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    }
}


/* Gemeinsame Sprachausgabe (Abschrift von Werkzeuge/gemeinsam/sprachausgabe.php,
 * Nr. 36 b, Stufe 1; seit 0.9.44 Stamm 1.2.1 mit weiteren Ausgabezielen, ww_mit_zielen(), Welle Mehrfach-Ziele).
 * Liegt neben dieser Datei; sie legt beim Einbinden nur Funktionen an und schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sprachausgabe.php';
require_once __DIR__ . '/meldung.php';     // Statusmeldungen an SignalBot (seit 0.9.62)

/* Gemeinsames Sicherungsmodul (Abschrift von Werkzeuge/gemeinsam/sicherung.php, seit 0.9.55): "Einstellungen
 * sichern" und "Einstellungen zurueckspielen" verhalten sich in allen Plugins des Hauses gleich. Liegt neben
 * dieser Datei und schuetzt sich selbst gegen doppeltes Laden. */
require_once __DIR__ . '/sicherung.php';
require_once __DIR__ . '/schaubild.php';
require_once __DIR__ . '/haus_bereiche.php';     // gemeinsame Bereiche unter haus/ (seit 0.9.62, Regeln/07)
require_once __DIR__ . '/uhrabgleich.php';   // gemeinsames Uhrmodul (Frage 95), Abschrift von Werkzeuge/gemeinsam/uhrabgleich.php
require_once __DIR__ . '/gesund.php';


/* Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.
 *
 * Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
 * config/plugins, webfrontend UND config/system/general.json enthaelt. Das
 * trifft die uebliche Installation genauso wie eine an einem anderen Ort -
 * und es trifft auch den Fall, dass das Plugin noch als entpacktes Archiv
 * daliegt (dann findet es nichts und gibt einen Leerstring zurueck, was der
 * Aufrufer ohnehin abfangen muss).
 *
 * general.json unterscheidet einen LoxBerry von einem Rest aus Pruefstaenden:
 * ein LoxBerry hat sie immer, ein solcher Rest nie (Regeln/06). Ohne sie galt
 * ein fremder Baum mit config/plugins und webfrontend als Wurzel, und
 * ww_paths() las dessen Konfiguration (gemessen am 18.09.2026 in WSL,
 * Pruefung-Weissware-0.9.28, Fall F6).
 *
 * Der Name traegt kein Plugin-Kuerzel und ist deshalb abgesichert: zwei
 * Bibliotheken landen nie im selben Prozess, aber die Pruefung kostet nichts.
 */
if (!function_exists('lb_wurzel_ermitteln')) {
    function lb_wurzel_ermitteln()
    {
        $d = __DIR__;
        for ($i = 0; $i < 8; $i++) {
            if (is_dir($d . '/config/plugins') && is_dir($d . '/webfrontend')
                && is_file($d . '/config/system/general.json')) {
                return $d;
            }
            $eltern = dirname($d);
            if ($eltern === $d) { break; }
            $d = $eltern;
        }
        return '';
    }
}

/* Die Wurzel: $LBHOMEDIR, wenn darunter config/plugins liegt, sonst die
 * Suche aufwaerts (mit general.json). Findet sie nichts, gibt es KEINE
 * Wurzel - ww_paths() arbeitet dann im Archivmodus auf dem eigenen Ordner,
 * ww_t() liest die Sprachdateien des eigenen Ordners.
 *
 * Bis 0.9.28 stand in ww_paths() und ww_t()
 *     foreach (array(lb_wurzel_ermitteln(), '/home/loxberry/loxberry') as $k)
 * hinter einem $LBHOMEDIR, das nur ein Verzeichnis sein musste. Gemessen am
 * 19.09.2026 in WSL (Pruefung-Weissware-0.9.29, messe_h2.sh): aus einem
 * ausgepackten Archiv las die Bibliothek die Konfiguration eines Baums unter
 * /home/loxberry/loxberry, schrieb dort aus dessen Zweitschrift eine
 * weissware.json und lud dessen Sprachdatei (B1-B4, B7); ein auf nichts
 * zeigendes $LBHOMEDIR blieb als Wurzel stehen (B5), ein beliebiges
 * Verzeichnis wurde Wurzel (B6, B8). Unter /home/loxberry/loxberry liegt auf
 * einem LoxBerry keine Wurzel - die Wurzel ist /home/loxberry selbst, auf
 * vielen Anlagen ueber einen Verweis erreichbar (Regeln/06, Z. 134) -, der
 * feste Pfad traf also nie die eigene Anlage.
 *
 * Fuer $LBHOMEDIR wird config/plugins verlangt, nicht general.json: die
 * Attrappe Werkzeuge/lb, gegen die rendern.py und wirkungstest.py die
 * Oberflaeche laufen lassen, traegt keine general.json. */
function ww_lbhome()
{
    $home = getenv('LBHOMEDIR');
    if ($home && is_dir($home . '/config/plugins')) {
        return $home;
    }
    return lb_wurzel_ermitteln();
}

function ww_paths()
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $home = ww_lbhome();
    // Der Pluginordner ergibt sich aus dem Ablageort dieser Datei. Der
    // MD5-Schluessel aus der plugindatabase.json wird bewusst NICHT benutzt -
    // er wird aus Autorenname, E-Mail und Plugin-Name gebildet und aendert
    // sich bei jedem Fork.
    $dir = basename(dirname(__FILE__));
    /* Frueher wurde hier auf den festen Namen "weissware" zurueckgefallen,
     * sobald config/plugins/<ordner> noch fehlte - etwa im Augenblick der
     * Installation. Haengt LoxBerry bei einer Zweitinstallation einen Zaehler
     * an (weissware_01, weil der Name schon belegt war), zeigten deren Pfade
     * damit auf die ERSTE Installation: gemeinsame zugang.json - und darin
     * stehen die Client-Geheimnisse dreier Anbieter -, gemeinsame
     * Warteschlange, gemeinsames Protokoll.
     *
     * LBPPLUGINDIR ist die Auskunft von LoxBerry selbst und bleibt deshalb.
     * Der feste Name greift nur noch dort, wo der ermittelte nachweislich kein
     * Plugin-Ordner sein kann: aus dem ausgepackten Archiv heraus heisst er
     * "html". */
    $lbp = getenv('LBPPLUGINDIR');
    if ($lbp) {
        $dir = $lbp;
    } elseif ($dir === '' || $dir === '.' || $dir === '/' || $dir === 'html') {
        $dir = 'weissware';
    }
    /* Muster 3 (Archiv unter echter Wurzel). Die Pfade DER ANLAGE gelten nur,
     * wenn diese Bibliothek dort installiert liegt
     * (<Wurzel>/webfrontend/html/plugins/<ordner>, physisch verglichen) oder
     * der Aufrufer Wurzel UND Ordner ausdruecklich nennt ($LBHOMEDIR und
     * $LBPPLUGINDIR). Sonst ist das ein ausgepacktes Archiv oder ein
     * Pruefordner: alles bleibt in dessen eigenem Ordner. Bis 0.9.31 nahm ein
     * Archiv unterhalb einer echten Wurzel diese Wurzel und den festen Namen
     * weissware - Konfiguration, Warteschlange, Daten der Anlage, und der
     * Knopf "Dienst anhalten" rief deren dienst.sh (in WSL gemessen,
     * Pruefung-Weissware-0.9.32, Faelle A6, A7). Dieselbe Regel wie
     * anlage_gilt() in bin/weissware.py. Vorbild Spotpreis-Tibber 0.9.19. */
    if ($home) {
        $soll = @realpath($home . '/webfrontend/html/plugins/' . basename(__DIR__));
        $ist = @realpath(__DIR__);
        $installiert = ($soll !== false && $ist !== false && $soll === $ist);
        $umg = (string) getenv('LBHOMEDIR');
        $ausdruecklich = $lbp && $umg !== '' && @realpath($umg) !== false
            && @realpath($umg) === @realpath($home);
        if (!$installiert && !$ausdruecklich) {
            $home = '';
        }
    }
    if ($home) {
        $p = array(
            'home'      => $home,
            'plugin'    => $dir,
            'configdir' => $home . '/config/plugins/' . $dir,
            'config'    => $home . '/config/plugins/' . $dir . '/weissware.json',
            'zugang'    => $home . '/config/plugins/' . $dir . '/zugang.json',
            'sicherung' => $home . '/config/plugins/' . $dir . '.backup.weissware.json',
            'zugang_sicherung' => $home . '/config/plugins/' . $dir . '.backup.zugang.json',
            'datadir'   => $home . '/data/plugins/' . $dir,
            'bindir'    => $home . '/bin/plugins/' . $dir,
            'logdir'    => $home . '/log/plugins/' . $dir,
            'log'       => $home . '/log/plugins/' . $dir . '/weissware.log',
        );
    } else {
        // Nicht installiert (Entwicklung, Attrappe): neben dem Plugin arbeiten.
        $basis = dirname(dirname(__DIR__));
        $p = array(
            'home'      => '',
            'plugin'    => $dir,
            'configdir' => $basis . '/config',
            'config'    => $basis . '/config/weissware.json',
            'zugang'    => $basis . '/config/zugang.json',
            'sicherung' => $basis . '/config/weissware.backup.json',
            'zugang_sicherung' => $basis . '/config/zugang.backup.json',
            'datadir'   => $basis . '/data',
            'bindir'    => $basis . '/bin',
            'logdir'    => $basis . '/log',
            'log'       => $basis . '/log/weissware.log',
        );
    }
    return $p;
}

/** Voreinstellungen. Muessen zu VORGABEN in bin/weissware.py passen. */
function ww_vorgaben()
{
    return array(
        'takt_ruhe'      => 300,
        'takt_betrieb'   => 60,
        'mqtt_ein'       => 0,
        'mqtt_topic'     => 'weissware',
        'steuerung_ein'  => 0,
        'hc_ein'         => 0,
        'hc_simulator'   => 0,
        'miele_ein'      => 0,
        'st_ein'         => 0,
        'sprache'        => 'de-DE',
        'aktionstoken'   => '',
        // 0.9.47 (Entscheidung Hausherr 01.11.): ab Werk EIN, auch nach einem Update, wenn nie gesetzt; gespeichert bleibt gespeichert. Nachts schweigt die Nachtruhe des Stamms.
        'ansage_ein'     => 1,
        'ansage_stoerung'  => 1,
        'ansage_fernstart' => 1,
        'meldung'          => meld_vorgaben(ww_meld_anlaesse(), ww_meld_haken_vorgabe()),   // 0.9.62: Meldungen an SignalBot, ab Werk aus
        'schaubild'        => schaubild_vorgaben(),
        // Ruhezeit. Bis 0.9.6 gab es keine: der Kommentar begruendete den
        // Vorgabewert ausdruecklich mit "womoeglich nachts", und genau dagegen
        // half nichts, sobald jemand die Ansage einschaltete.
        // Gleiche Werte = keine Ruhezeit.
        'ansage_ruhe_von'  => '22:00',
        'ansage_ruhe_bis'  => '07:00',
        'wartezeit'      => 12,
        // Mitschnitt: Unixzeit, bis zu der mitgeschrieben wird. 0 = aus, und
        // das ist die Werkseinstellung. Muss zu VORGABEN in bin/weissware.py
        // passen; der Reiter Test misst die Uebereinstimmung nach.
        'mitschnitt_bis' => 0,
        /* Fruehere MQTT-Praefixe (Bauliste I6, Entscheidung Nr. 26,
         * 02.10.2026): beim Praefixwechsel merkt die Oberflaeche das bisherige
         * hier vor - damit steht es auch in der Zweitschrift. Der Dienst raeumt
         * die retained Themen darunter mit Nachlesen ab, die Deinstallation
         * leert sie mit (bin/weissware.py, praefixe_raeumen()/mqtt_leeren()). */
        'mqtt_topic_alt' => array(),
        /* Gruppe 44 (0.9.44): Hausform. befehle_mqtt_ein: Befehle ueber die Befehlsbruecke (ab Werk und beim
         * Update aus). endpunkt_ein: der HTTP-Endpunkt mit Token - Neuinstallation aus; beim Update setzt
         * postinstall.sh 1, wenn der Schluessel fehlt (Bestand nutzt den HTTP-Weg). */
        'befehle_mqtt_ein' => 0,
        'endpunkt_ein'     => 0,
        /* Startlogik (E5): Geraetenummern mit Automatik als Text "1,3" (ab Werk keine), Quelle strompreis
         * (haus/strompreis) oder speicher (haus/speicher), Fenster auto_von bis auto_frist (volle Stunden),
         * die k guenstigsten Stunden, Speicherschwelle in %, an der Frist trotzdem starten. Werte wie die
         * Loxone-Seite "PV-Start" (8-20 Uhr, Rang <= 4, Hausakku > 60 %). */
        'auto_geraete'     => '',
        'auto_quelle'      => 'strompreis',
        'auto_von'         => 8,
        'auto_frist'       => 20,
        'auto_stunden'     => 4,
        'auto_soc'         => 60,
        'auto_frist_start' => 1,
        /* Sprachausgabe. Stand bis 0.9.17 NICHT in den Vorgaben, obwohl
         * die Oberflaeche den Schluessel bei jedem Speichern schreibt.
         * Folge: ww_sicherung_lesen() pruefte gegen diese Liste und wies
         * die vom Plugin selbst erzeugte Sicherungsdatei als "unbekannte
         * Einstellung: tts" ab - der Umzug auf einen zweiten LoxBerry,
         * der erklaerte Zweck der beiden Knoepfe, war nie moeglich. */
        'tts' => ansage_werk_block(),     // 0.9.47: nie gesetzt = ab Werk EIN mit drei Zielen; ein gespeicherter Block bleibt
        'ansage_regeln' => array(),     // leer: aus der alten Ruhezeit oder die Vorgaben des Stamms
        'ansage_token_herkunft' => array(),     // nie in einer Sicherung
    );
}

function ww_json_lesen($pfad)
{
    if (!is_file($pfad)) {
        return array();
    }
    $d = json_decode((string) @file_get_contents($pfad), true);
    return is_array($d) ? $d : array();
}

/**
 * Eine Datei mit Geheimnis schreiben: RECHTE VOR INHALT (Regeln/03 Abschnitt 8).
 *
 * Bauliste C12 (02.10.2026): Nebendatei <ziel>.tmp.<pid> mit fopen('c')
 * anlegen (leer), auf 0600 setzen, erst DANN den Inhalt schreiben, die Laenge
 * vergleichen und umbenennen. Bis 0.9.36 stand der Inhalt zuerst da und die
 * Rechte kamen danach: 3000 Speichervorgaenge unter umask 022 zeigten 1057-mal
 * eine Nebendatei mit Client-Geheimnissen und 0644 (weissware_agenten/code,
 * Befund 12, m8_beobachter.py). Rueckgabe: ob die Datei geschrieben ist.
 */
function ww_datei_geheim_schreiben($ziel, $inhalt)
{
    $inhalt = (string) $inhalt;
    $tmp = $ziel . '.tmp.' . getmypid();
    $fh = @fopen($tmp, 'c');
    if ($fh === false) {
        return false;
    }
    $bereit = @chmod($tmp, 0600) && @ftruncate($fh, 0);
    $n = $bereit ? @fwrite($fh, $inhalt) : -1;
    @fflush($fh);
    @fclose($fh);
    if (!$bereit || $n !== strlen($inhalt)) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $ziel)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Eine Zeile in weissware.log, mit Kappung wie ww_ansage_log().
 *
 * Bewusst dieselbe Datei, die der Dienst fuehrt und die der Reiter Logdateien
 * anzeigt: eine Selbstheilung, von der nur eine zweite Datei weiss, erfaehrt
 * der Bediener nicht.
 */
function ww_log($msg)
{
    $p = ww_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    clearstatcache(true, $p['log']);
    if (is_file($p['log']) && filesize($p['log']) > 512000) {
        $rest = array_slice(file($p['log'], FILE_IGNORE_NEW_LINES) ?: array(), -200);
        @file_put_contents($p['log'], implode("\n", $rest) . "\n");
    }
    @file_put_contents($p['log'],
        '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

/**
 * Eine Meldung hoechstens einmal je Zeitfenster ins Protokoll.
 *
 * Der Merker liegt in einer Datei, nicht im Prozess: Oberflaeche, Endpunkt
 * und der Minutenlauf aus cron/cron.01min sind kurzlebig, ein Merker im
 * Arbeitsspeicher haelt dort nichts still. Ohne ihn schriebe eine
 * Selbstheilung, die nicht greift, jede Minute eine Zeile.
 * Bauart: ak_log_wenn_neu() aus AnkerSolix 0.9.18.
 */
function ww_log_wenn_neu($schluessel, $text, $sekunden = 3600)
{
    $p = ww_paths();
    $merker = $p['datadir'] . '/.meldung_' . preg_replace('/[^a-z0-9_]/', '', $schluessel);
    if (time() - (int) meld_merker_lesen($merker) < $sekunden) {
        return false;
    }
    if (!is_dir($p['datadir']) && !@mkdir($p['datadir'], 0775, true) && !is_dir($p['datadir'])) {
        return false;
    }
    meld_merker_schreiben($merker, (string) time());
    ww_log($text);
    return true;
}

/**
 * Traegt diese Datei etwas, oder nur Zeichen?
 *
 * Gemessen an der Sprachsteuerung (17.09.2026) und ueber den Bestand
 * (Bestand-2026-09-18/klasse-A): eine ABGESCHNITTENE JSON-Datei - nicht
 * leer, nicht "{}", aber fuer json_decode unbrauchbar - ging an jedem
 * Heilungsentscheid vorbei, der nach der FORM fragte. ww_json_lesen() gab
 * daraufhin ein leeres Feld, ww_config() die blanken Vorgaben, ww_token()
 * wuerfelte ein NEUES Aktionstoken, und ww_config_speichern() kopierte es
 * ueber die Zweitschrift: jede Loxone-Adresse mit dem alten Token bekommt
 * danach HTTP 403. Bauart: sp_inhalt_oder_null() (Sprachsteuerung 0.11.7),
 * ic_config_hat_inhalt() (Intercom 2.2.11).
 *
 * Rueckgabe: die gelesenen Daten oder null, wenn die Datei nichts traegt.
 */
function ww_inhalt_oder_null($pfad)
{
    if (!is_file($pfad)) { return null; }
    $roh = trim((string) @file_get_contents($pfad));
    if ($roh === '') { return null; }
    $d = json_decode($roh, true);
    if (!is_array($d) || $d === array()) { return null; }
    return $d;
}

/**
 * Traegt diese Konfiguration das, was nur sie tragen kann?
 *
 * Das Aktionstoken. Es steht in JEDER Loxone-Adresse dieses Plugins
 * (?token=...&aktion=...); geht es verloren, scheitern alle virtuellen
 * Eingaenge und Ausgaenge im Miniserver, und es gibt keinen Weg, es
 * zurueckzurechnen. Alles andere - Takt, Anbieterhaken, MQTT-Stamm - laesst
 * sich in der Oberflaeche noch einmal eintragen.
 *
 * Eine Konfiguration OHNE Token gibt es auf keinem Weg der Oberflaeche:
 * ww_token() fuellt es beim ersten Seitenaufbau. Steht dort keines, ist die
 * Datei nicht aus einem gespeicherten Stand hervorgegangen.
 */
function ww_config_hat_inhalt($c)
{
    return is_array($c) && $c !== array()
        && trim((string) (isset($c['aktionstoken']) ? $c['aktionstoken'] : '')) !== '';
}

/**
 * Die zuerst festgestellte Lage der Konfiguration, fuer die Dauer des
 * Prozesses gemerkt.
 *
 * Regeln/05: "Eine Zeile, die den Zustand der Konfiguration meldet, merkt ihn
 * sich, bevor die Selbstheilung ihn beseitigt." Der erste Aufruf von
 * ww_config() heilt; der zweite - den die Selbstpruefung macht - saehe eine
 * heile Datei und meldete "in Ordnung". Ein geheilter Schaden ist kein
 * Nicht-Schaden: die Zweitschrift kann aelter sein als das, was verlorenging,
 * und die Ursache (volles Dateisystem, Stromausfall beim Schreiben) besteht
 * fort.
 *
 * Werte: ok | leer | neu | aus_zweitschrift | kaputt_geheilt |
 *        kaputt_ohne_zweitschrift | unbekannt
 */
function ww_konfig_lage($setzen = null)
{
    static $lage = 'unbekannt';
    if ($setzen !== null && ($lage === 'unbekannt' || $lage === 'ok')) {
        $lage = (string) $setzen;
    }
    return $lage;
}

/**
 * Der EINE Heilungsentscheid - nach INHALT, nicht nach Form.
 *
 * Nicht "fehlt die Datei, ist sie leer oder '{}'", sondern "traegt sie noch
 * das Aktionstoken". Geheilt wird nur aus einer Zweitschrift, die selbst
 * Inhalt traegt: ein Stand ohne Aktionstoken darf keinen anderen ersetzen,
 * in keiner der beiden Richtungen. Was vorher in der Datei stand, wird nicht
 * weggeworfen, sondern liegt als weissware.json.kaputt daneben - 0600, denn
 * in der Konfiguration steht das Aktionstoken. Der reine Aktualisierungsfall
 * "{}" hinterlaesst keine .kaputt-Datei; dort ging nichts verloren.
 *
 * Gemeldet wird EINMAL (ww_log_wenn_neu), nicht bei jedem Minutenlauf.
 *
 * Rueckgabe: true, wenn wirklich geheilt wurde.
 */
function ww_selbstheilung()
{
    $p = ww_paths();
    if (ww_config_hat_inhalt(ww_inhalt_oder_null($p['config']))) {
        ww_konfig_lage('ok');
        return false;
    }
    $alt = is_file($p['config']) ? (string) @file_get_contents($p['config']) : '';
    $rest = preg_replace('/\s+/', '', $alt);
    $verdraengt = ($rest !== '' && $rest !== '{}' && $rest !== '[]');
    if (!ww_config_hat_inhalt(ww_inhalt_oder_null($p['sicherung']))) {
        // Nichts zu holen. Eine beschaedigte Datei ohne Zweitschrift ist der
        // Fall, in dem wirklich etwas verloren ist - er wird benannt, nicht
        // stillschweigend zur Neuinstallation erklaert.
        if ($verdraengt) {
            ww_konfig_lage('kaputt_ohne_zweitschrift');
            ww_log_wenn_neu('kaputt_ohne_zweitschrift',
                'WARNUNG: Die Konfiguration ist unlesbar und es liegt keine brauchbare '
                . 'Zweitschrift daneben: ' . $p['config']);
        } else {
            ww_konfig_lage($rest === '' ? 'neu' : 'leer');
        }
        return false;
    }
    if (!is_dir($p['configdir'])) {
        // is_dir() davor: @mkdir mit einem vorhandenen Verzeichnis ruft den
        // Fehleraufnehmer trotzdem ("File exists") und faerbt jeden Pruef-
        // lauf mit einer Warnung, die keine ist.
        @mkdir($p['configdir'], 0775, true);
    }
    if ($verdraengt) {
        @copy($p['config'], $p['config'] . '.kaputt');
        @chmod($p['config'] . '.kaputt', 0600);
    }
    if (!@copy($p['sicherung'], $p['config'])) {
        ww_konfig_lage($verdraengt ? 'kaputt_ohne_zweitschrift' : 'leer');
        ww_log_wenn_neu('heilung_misslungen',
            'WARNUNG: Die Konfiguration liess sich nicht aus der Zweitschrift '
            . 'wiederherstellen (Schreibrecht? Platz?): ' . $p['config']);
        return false;
    }
    @chmod($p['config'], 0600);
    ww_konfig_lage($verdraengt ? 'kaputt_geheilt' : 'aus_zweitschrift');
    ww_log_wenn_neu('heilung',
        'Die Konfiguration trug kein Aktionstoken und wurde aus der Zweitschrift '
        . 'wiederhergestellt: ' . $p['sicherung']
        . ($verdraengt ? ' (der vorherige Inhalt liegt unter ' . $p['config'] . '.kaputt)' : '')
        . '.');
    return true;
}

/**
 * Was die Zweitschrift traegt und der neue Stand nicht.
 *
 * Leere Rueckgabe heisst: die Zweitschrift darf erneuert werden. Verglichen
 * wird, ob ein SCHLUESSEL fehlt oder leer ist, nicht ob sich ein Wert
 * geaendert hat. Ein leeres Aktionstoken gibt es auf keinem Weg der
 * Oberflaeche und gilt deshalb als fehlend.
 *
 * Bauart uebernommen aus Sprachsteuerung 0.11.7 / Intercom 2.2.11: eine
 * Zweitschrift MIT Inhalt wird nie durch einen Stand OHNE Inhalt ersetzt.
 * Das Speichern selbst wird nicht verhindert - nur der einzige Rueckweg
 * bleibt stehen, und das Protokoll sagt es.
 */
function ww_zweitschrift_fehlt($sicherung, array $neu, array $felder)
{
    $z = ww_inhalt_oder_null($sicherung);
    if ($z === null) { return array(); }
    $fehlt = array();
    foreach ($felder as $feld) {
        if (!array_key_exists($feld, $z)) { continue; }
        $hat_z = is_string($z[$feld]) ? (trim($z[$feld]) !== '') : !empty($z[$feld]);
        if (!$hat_z) { continue; }
        $hat_n = array_key_exists($feld, $neu)
               && (is_string($neu[$feld]) ? (trim($neu[$feld]) !== '') : true);
        if (!$hat_n) { $fehlt[] = $feld; }
    }
    return $fehlt;
}

/** Die Zweitschrift erneuern - oder begruendet nicht. */
function ww_zweitschrift_ziehen($quelle, $ziel, array $neu, array $felder, $rechte = null)
{
    $fehlt = ww_zweitschrift_fehlt($ziel, $neu, $felder);
    if ($fehlt) {
        ww_log_wenn_neu('zweitschrift',
            'WARNUNG: Die Zweitschrift bleibt unveraendert - der gespeicherte Stand '
            . 'traegt nicht, was dort steht (' . implode(', ', $fehlt) . '): ' . $ziel);
        return false;
    }
    if (!@copy($quelle, $ziel)) { return false; }
    if ($rechte !== null) { @chmod($ziel, $rechte); }
    return true;
}

/**
 * Darf ueberhaupt ein neues Aktionstoken entstehen?
 *
 * Der dritte Weg, und er ist gemessen: die Zweitschrift-Wache faengt diesen
 * Fall NICHT ab, weil ein frisch gewuerfeltes Token ein gueltiger Wert ist
 * und durch jede Wache hindurchgeht, die nur fragt "traegt der neue Stand
 * ein Token?". Aufgefallen an FerienFeiertage 1.2.13 (18.09.2026,
 * Messstelle "wache" mit zurueckgebauter Heilung).
 *
 * Ein neues Token gehoert zur ERSTEN Einrichtung. Liegt eine Zweitschrift
 * MIT Aktionstoken daneben, ist dies keine Erstinstallation, sondern eine
 * Anlage, deren Konfiguration unlesbar ist und deren Selbstheilung nicht
 * durchkam - kein Schreibrecht, volles Dateisystem. Ein NEUES Token waere
 * dann kein Anfang, sondern der endgueltige Verlust des alten. Der Schutz
 * faellt deshalb geschlossen aus: es wird nichts gewuerfelt und nichts
 * geschrieben, der Bediener bekommt den Grund zu lesen, und die naechste
 * gelungene Selbstheilung holt das alte Token zurueck.
 */
function ww_token_gesperrt()
{
    $p = ww_paths();
    return !ww_config_hat_inhalt(ww_inhalt_oder_null($p['config']))
        && ww_config_hat_inhalt(ww_inhalt_oder_null($p['sicherung']));
}

/**
 * Liest die Konfiguration und ergaenzt sie um die Vorgaben.
 *
 * $erzeugen = false schaltet die Selbstheilung ab. Der UNANGEMELDETE
 * Endpunkt ruft so - er darf nichts anlegen.
 *
 * Bis 0.9.17 heilte diese Funktion bedingungslos, und webfrontend/html/
 * index.php rief sie VOR der Tokenpruefung. Gemessen unter PHP 7.4.33 und
 * 8.4.24: ein Aufruf ohne Token wurde richtig mit GRUND=TOKEN abgewiesen -
 * und legte dabei config/plugins/<ordner>/weissware.json aus der
 * Zweitschrift an. Wer die Adresse kennt, schaltete damit eine alte
 * Sicherung wieder scharf, samt steuerung_ein und altem Aktionstoken.
 *
 * Bis 0.9.25 entschied die Heilung nach der FORM der Datei ("leer oder
 * '{}'"). Der Entscheid steht jetzt in ww_selbstheilung() und fragt nach
 * dem INHALT; alle vier Wege, die diese Funktion aufrufen (Oberflaeche,
 * Speichern, Endpunkt, Minutenlauf aus cron/cron.01min), benutzen denselben.
 */
function ww_config($erzeugen = true)
{
    $p = ww_paths();
    if ($erzeugen) {
        ww_selbstheilung();
    }
    $cfg = ww_json_lesen($p['config']);
    return array_merge(ww_vorgaben(), $cfg);
}

function ww_config_speichern($cfg)
{
    $p = ww_paths();
    if (!is_dir($p['configdir'])) {
        @mkdir($p['configdir'], 0775, true);
    }
    $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // json_encode liefert bei ungueltigem UTF-8 false, und file_put_contents
    // schriebe dann eine Datei mit NULL Bytes - und meldete das als Erfolg.
    if ($json === false) {
        return false;
    }
    /* Wie ww_zugang_speichern(): ww_datei_geheim_schreiben() - Rechte VOR
     * dem Inhalt (Bauliste C12), Laengenvergleich, Umbenennen. Diese Datei
     * traegt das Aktionstoken, mit dem der Endpunkt schaltende Befehle
     * annimmt - sie gehoert auf 0600, so wie zugang.json. */
    if (!ww_datei_geheim_schreiben($p['config'], $json)) {
        return false;
    }
    /* Die Zweitschrift wird NUR mitgezogen, wenn der Stand traegt, was dort
     * schon steht. Sonst ueberschreibt ein Stand ohne Token die einzige
     * Kopie, die ihn noch hat - und mit ihr jede im Miniserver eingetragene
     * Adresse, still.
     *
     * Bis 0.9.25 stand hier nur "traegt der neue Stand ein nicht leeres
     * Aktionstoken?". Das ist zu wenig: verglichen werden muss mit dem, was
     * die Zweitschrift fuehrt (ww_zweitschrift_fehlt()). Das Speichern selbst
     * wird nicht verhindert - nur der Rueckweg bleibt stehen. */
    ww_zweitschrift_ziehen($p['config'], $p['sicherung'], (array) $cfg,
                           array('aktionstoken'), 0600);
    return true;
}

/**
 * Zugangsdaten.
 *
 * Eigene Datei mit Rechten 0600, nicht in der Konfiguration, die die
 * Oberflaeche anzeigt. Passwort und S-PIN werden nie zurueckgegeben - nur
 * ihre Laenge.
 */
function ww_zugang()
{
    $z = ww_json_lesen(ww_paths()['zugang']);
    $l = function ($k) use ($z) {
        return isset($z[$k]) ? strlen((string) $z[$k]) : 0;
    };
    return array(
        // Die Client-ID ist keine Geheimzahl im engeren Sinne und wird
        // angezeigt; alles uebrige nur als Laenge. Ein Pruefknopf darf die
        // FORM eines Geheimnisses beurteilen, nie seinen Wert zeigen.
        'hc_client_id'     => isset($z['hc_client_id']) ? (string) $z['hc_client_id'] : '',
        'hc_secret_laenge' => $l('hc_client_secret'),
        'miele_client_id'  => isset($z['miele_client_id']) ? (string) $z['miele_client_id'] : '',
        'miele_secret_laenge' => $l('miele_client_secret'),
        'st_laenge'        => $l('st_token'),
    );
}

/**
 * Speichert die Zugangsdaten der drei Anbieter.
 *
 * Ein leer zurueckgegebenes Geheimfeld loescht nichts: sonst stuende
 * irgendwann ein leeres Geheimnis in der Datei, ohne dass es jemand merkt.
 * Genau dieser Fehler hat im ACTi-Plugin 21 vergebliche Anmeldeversuche
 * verursacht.
 */
function ww_zugang_speichern($neu)
{
    $p = ww_paths();
    if (!is_dir($p['configdir'])) {
        @mkdir($p['configdir'], 0775, true);
    }
    $alt = ww_json_lesen($p['zugang']);
    $felder = array('hc_client_id', 'hc_client_secret', 'miele_client_id',
                    'miele_client_secret', 'st_token');
    $aus = array();
    foreach ($felder as $f) {
        $wert = isset($neu[$f]) ? (string) $neu[$f] : '';
        $aus[$f] = ($wert !== '') ? $wert : (isset($alt[$f]) ? $alt[$f] : '');
    }
    $json = json_encode($aus, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    // json_encode liefert bei ungueltigem UTF-8 false, und file_put_contents
    // schriebe dann eine LEERE Datei - hier waeren das die Zugangsdaten.
    if ($json === false) {
        return false;
    }
    /* Ueber eine Nebendatei, und die Rechte stehen VOR dem Inhalt
     * (ww_datei_geheim_schreiben(), Bauliste C12). Bis 0.9.36 kam der Inhalt
     * zuerst und das chmod danach - trotz des Kommentars, der das Gegenteil
     * sagte (weissware_agenten/code, Befund 12). Darin stehen die
     * Client-Geheimnisse von Home Connect und Miele sowie das
     * SmartThings-Token. Ausserdem liest der Dienst diese Datei; ein
     * einfaches file_put_contents kuerzt sie zuerst auf null, und wer in
     * diesem Augenblick liest, sieht keine Zugangsdaten und meldet sich
     * vergeblich an. */
    if (!ww_datei_geheim_schreiben($p['zugang'], $json)) {
        return false;
    }
    ww_zugang_zweitschrift($aus);
    return true;
}

/** Die Zweitschrift der Zugangsdaten nachziehen, aber nie mit einem Stand, dem ein dort stehendes Geheimnis fehlt. */
function ww_zugang_zweitschrift(array $neu)
{
    $p = ww_paths();
    $alt = ww_json_lesen($p['zugang_sicherung']);
    $hat = function ($d, $k) { return isset($d[$k]) && is_scalar($d[$k]) && trim((string) $d[$k]) !== ''; };
    $etwas = false;
    foreach (array('hc_client_id', 'hc_client_secret', 'miele_client_id', 'miele_client_secret', 'st_token') as $k) {
        if ($hat($alt, $k) && !$hat($neu, $k)) {
            ww_log('Die Zweitschrift der Zugangsdaten bleibt auf dem vorigen Stand, weil im neuen ' . $k . ' fehlt.');
            return;
        }
        $etwas = $etwas || $hat($neu, $k);
    }
    if ($etwas) {
        ww_datei_geheim_schreiben($p['zugang_sicherung'], (string) @file_get_contents($p['zugang']));
    }
}

/** Fehlende, leere oder beschaedigte zugang.json aus der Zweitschrift zurueckholen. Nur aus der Oberflaeche rufen. */
function ww_zugang_heilen()
{
    $p = ww_paths();
    clearstatcache(true, $p['zugang']);
    $lage = gesund_konfig_lage($p['zugang']);
    if (($lage !== 0 && $lage !== 2) || gesund_konfig_lage($p['zugang_sicherung']) !== 1 || ww_upgrade_marke()[1] === 1) {
        return false;
    }
    if (!is_dir($p['configdir'])) {
        @mkdir($p['configdir'], 0775, true);
    }
    if ($lage === 2 && !is_file($p['zugang'] . '.kaputt')) {
        ww_datei_geheim_schreiben($p['zugang'] . '.kaputt', (string) @file_get_contents($p['zugang']));
    }
    $ok = ww_datei_geheim_schreiben($p['zugang'], (string) @file_get_contents($p['zugang_sicherung']));
    ww_log($ok
        ? 'Die Zugangsdaten fehlten oder waren unlesbar und wurden aus der Zweitschrift wiederhergestellt.'
        : 'Die Zugangsdaten fehlen oder sind unlesbar und liessen sich aus der Zweitschrift nicht wiederherstellen.');
    return $ok;
}

/** Ist ein Anbieter angemeldet? Liest die Markendatei des Dienstes. */
function ww_angemeldet($anbieter)
{
    $m = ww_json_lesen(ww_paths()['datadir'] . '/token.json');
    return !empty($m[$anbieter]['refresh_token']) ? 1 : 0;
}

/** Laeuft gerade eine Home-Connect-Anmeldung? Rueckgabe: array oder leer. */
function ww_hc_anmeldung()
{
    $a = ww_json_lesen(ww_paths()['datadir'] . '/hc_anmeldung.json');
    if (empty($a['user_code']) || time() > (int) $a['laeuft_ab']) {
        return array();
    }
    return $a;
}

/**
 * Angemeldet, aber die Erneuerung scheitert? 1 = ja, 0 = nein oder nicht
 * angemeldet.
 *
 * Nachfassung 30.10.2026 (am Geraet belegt): die Seite zeigte "angemeldet",
 * waehrend die Erneuerung seit rund 15 Tagen mit 400 scheiterte. Einen
 * eigenen Zaehler fuer gescheiterte Erneuerungen fuehrt der Dienst nicht;
 * _token_erneuern() in bin/weissware.py schreibt aber bei Erfolg ein neues
 * gueltig_bis in token.json und erneuert zehn Minuten VOR Ablauf. Liegt
 * gueltig_bis in der Vergangenheit, ist mindestens ein Versuch gescheitert -
 * oder der naechste Abruf stand noch aus. Darum gilt es als gescheitert, wenn
 *   - zustand.json fuer diesen Anbieter einen Ausfall fuehrt (mit abgelaufenem
 *     Zugriffstoken scheitert der Abruf genau an der Erneuerung), oder
 *   - der Dienst laeuft und die Marke laenger als 7800 s abgelaufen ist
 *     (laengster Ruhetakt 7200 s plus die zehn Minuten Vorlauf). Steht der
 *     Dienst, erneuert sie sein naechster Start.
 * Ohne gueltig_bis (0) bleibt es bei "angemeldet": das waere eine Vermutung.
 */
function ww_erneuerung_scheitert($anbieter)
{
    $m = ww_json_lesen(ww_paths()['datadir'] . '/token.json');
    if (!isset($m[$anbieter]) || !is_array($m[$anbieter]) || empty($m[$anbieter]['refresh_token'])) {
        return 0;
    }
    $bis = isset($m[$anbieter]['gueltig_bis']) ? (int) $m[$anbieter]['gueltig_bis'] : 0;
    $jetzt = time();
    if ($bis <= 0 || $bis >= $jetzt) {
        return 0;
    }
    $z = ww_zustand();
    $ausfall = isset($z['ausfaelle'][$anbieter]) && is_string($z['ausfaelle'][$anbieter]) ? $z['ausfaelle'][$anbieter] : '';
    if ($ausfall === '' && $jetzt - $bis <= 7800) { return 0; }
    // 1 = der Anbieter hat abgelehnt, 2 = keine Erneuerung moeglich, etwa ohne Internet
    if (preg_match('/invalid_grant|neu anmelden|Erneuerung abgewiesen/', $ausfall) === 1) { return 1; }
    return ww_dienst_pid() > 0 ? 2 : 0;
}

/**
 * Ein Argument fuer die Schale anfuehren, Byte fuer Byte: fuer Themen, Werte und Texte, nicht fuer Pfade.
 * Bis 0.9.46 stand hier escapeshellarg(). Es verwirft unter PHP 7.4 jedes Byte, das im LC_CTYPE kein gueltiges Zeichen ist; Apache startet mit LANG=C, eine
 * Befehlsbruecke ohne LANG: aus "Kueche" mit Umlaut wurde "Kche", ohne Fehler (am Geraet gemessen 01.11.2026). setlocale() fehlt, wo keine UTF-8-Locale
 * erzeugt ist, und aendert basename() und PCRE. Einfache Anfuehrungszeichen sind fuer sh und dash byte-erhaltend; ein Nullbyte kann kein Argument tragen.
 */
function ww_shell_arg($s)
{
    return "'" . str_replace("'", "'\\''", str_replace("\0", '', (string) $s)) . "'";
}

/**
 * Ruft das Dienstskript mit einem Schalter auf (Anmeldung, Selbsttest).
 *
 * Zugangsdaten werden NIE ueber die Kommandozeile uebergeben - Argumente
 * stehen in der Prozessliste. Der Miele-Code ist kein Dauergeheimnis, er
 * verfaellt nach einmaligem Einloesen; er wird trotzdem ueber eine Datei
 * gereicht (ww_miele_code_ablegen(), Bauliste C14), damit die Regel keine
 * Ausnahme bekommt. Bis 0.9.36 sagte dieser Kommentar das schon, der Code
 * haengte den Code aber als Argument an (weissware_agenten/code Befund 14).
 */
function ww_dienst_schalter($schalter, $wert = '')
{
    $p = ww_paths();
    $py = $p['bindir'] . '/venv/bin/python3';
    $skript = $p['bindir'] . '/weissware.py';
    if (!is_file($py) || !is_file($skript)) {
        // -1, nicht 0: die Aufrufer pruefen auf === 0 und meldeten sonst
        // "Home Connect ist angemeldet", waehrend gar nichts lief.
        return array(-1, 'Die virtuelle Python-Umgebung oder weissware.py fehlt.');
    }
    if (!function_exists('exec')) {
        return array(-1, 'Die PHP-Funktion exec ist auf diesem System gesperrt. '
                       . 'Anmeldung und Selbsttest lassen sich darueber nicht ausfuehren.');
    }
    $befehl = escapeshellcmd($py) . ' ' . escapeshellarg($skript) . ' ' . escapeshellarg($schalter);
    if ($wert !== '') {
        $befehl .= ' ' . ww_shell_arg($wert);
    }
    $ausgabe = array();
    // Vorbelegung -1: bleibt exec wirkungslos, ist das KEIN Erfolg.
    $code = -1;
    @exec($befehl . ' 2>&1', $ausgabe, $code);
    return array($code, implode("\n", $ausgabe));
}

/**
 * Den Miele-Code fuer "weissware.py --miele-code" ablegen: data/.../miele_code,
 * 0600, Rechte vor Inhalt. Der Dienst liest ihn und loescht die Datei.
 * Rueckgabe: ob er bereitliegt.
 */
function ww_miele_code_ablegen($code)
{
    $p = ww_paths();
    if (!is_dir($p['datadir']) && !@mkdir($p['datadir'], 0775, true) && !is_dir($p['datadir'])) {
        return false;
    }
    return ww_datei_geheim_schreiben($p['datadir'] . '/miele_code', (string) $code);
}

/* ---------------- Trockenlauf und Mitschnitt ---------------- */

/**
 * Trockenlauf: zeigt, WAS der Befehl taete. Sendet nichts.
 *
 * Laeuft ueber dasselbe Skript wie die Selbstpruefung, nicht ueber die
 * Warteschlange: der Trockenlauf soll gerade dann etwas sagen, wenn der Dienst
 * NICHT laeuft. Rueckgabe: array(rueckgabewert, ausgabe).
 */
function ww_trockenlauf($aktion, $nummer, $programm = '')
{
    $p = ww_paths();
    $py = $p['bindir'] . '/venv/bin/python3';
    $skript = $p['bindir'] . '/weissware.py';
    if (!is_file($py) || !is_file($skript)) {
        return array(1, ww_t('TEST.A_VENV_FEHLT'));
    }
    $befehl = escapeshellcmd($py) . ' ' . escapeshellarg($skript)
            . ' --trockenlauf ' . escapeshellarg($aktion) . ' ' . escapeshellarg($nummer);
    if ($programm !== '') {
        $befehl .= ' ' . ww_shell_arg($programm);
    }
    $ausgabe = array();
    // Vorbelegung -1, siehe ww_dienst_schalter().
    $code = -1;
    @exec($befehl . ' 2>&1', $ausgabe, $code);
    return array($code, implode("\n", $ausgabe));
}

/**
 * Die zuletzt beendeten Programmlaeufe, neueste zuerst.
 *
 * Geschrieben werden sie vom Dienst im Augenblick des Uebergangs
 * laeuft -> fertig; danach sind die Verbrauchswerte beim Anbieter fort.
 */
function ww_laeufe($anzahl = 20)
{
    $d = ww_json_lesen(ww_paths()['datadir'] . '/laeufe.json');
    $l = isset($d['laeufe']) && is_array($d['laeufe']) ? $d['laeufe'] : array();
    return array_slice(array_reverse($l), 0, max(1, (int) $anzahl));
}

/** Laeuft gerade ein Mitschnitt? Rueckgabe: verbleibende Sekunden oder 0. */
function ww_mitschnitt_rest()
{
    $cfg = ww_config();
    return max(0, (int) $cfg['mitschnitt_bis'] - time());
}

/**
 * Schaltet den Mitschnitt fuer $sekunden ein, 0 schaltet ihn ab.
 *
 * Eine FRIST, kein Schalter: ein vergessener Mitschnitt schriebe sonst
 * wochenlang auf die Speicherkarte, und log/plugins liegt auf einer Ramdisk.
 */
function ww_mitschnitt_schalten($sekunden)
{
    $sekunden = max(0, min(3600, (int) $sekunden));
    $cfg = ww_config();
    $cfg['mitschnitt_bis'] = $sekunden > 0 ? time() + $sekunden : 0;
    return ww_config_speichern($cfg) ? $sekunden : -1;
}

/** Die letzten Zeilen des Mitschnitts. */
function ww_mitschnitt_zeilen($anzahl = 200)
{
    $f = ww_paths()['logdir'] . '/mitschnitt.log';
    return is_file($f) ? array_reverse(ww_log_ende($f, $anzahl)) : array();
}

/* ---------------- Der eigene Endpunkt ----------------
 *
 * Alle uebrigen Pruefzeilen sehen sich Dateien an. Nur diese eine spricht die
 * Stelle an, die spaeter der Miniserver anspricht - und nur sie findet die
 * Klasse, bei der html/ und htmlauth/ installiert in getrennten Baeumen liegen
 * und der Endpunkt mit HTTP 500 antwortet, ohne dass es jemand merkt. Der
 * Miniserver liest kein Protokoll.
 *
 * Serverseitig ist 127.0.0.1 dabei die RICHTIGE Adresse. Das widerspricht
 * nicht der Regel "ein Knopf auf 127.0.0.1 kann nie funktionieren" - die gilt
 * fuer einen Verweis, den ein Mensch im Browser anklickt.
 *
 * Drei Ausgaenge, und der dritte ist der wichtige:
 *   1 geantwortet und plausibel
 *   0 geantwortet und falsch (mit Code und Rumpfanfang)
 *  -1 NICHT FESTSTELLBAR - weder allow_url_fopen noch curl, oder ein
 *     Webserver, der waehrend des Seitenaufbaus keine zweite Anfrage annimmt.
 *     "Ich kann es nicht messen" darf nicht wie "in Ordnung" aussehen.
 *
 * Das Ergebnis wird zwischengespeichert: alle Reiter werden bei jedem Klick
 * mitgerendert, und ohne Speicher riefe sich der Webserver bei jedem Klick
 * selbst auf.
 */
define('WW_ENDPUNKT_SPEICHER_S', 120);

function ww_endpunkt_pruefen($frisch = false)
{
    $p = ww_paths();
    $speicher = $p['datadir'] . '/endpunkt_pruefung.json';
    if (!$frisch) {
        $alt = ww_json_lesen($speicher);
        if (isset($alt['ts']) && abs(time() - (int) $alt['ts']) < WW_ENDPUNKT_SPEICHER_S) {
            $alt['alter'] = time() - (int) $alt['ts'];
            return $alt;
        }
    }
    /* Gruppe 44 (G3): ist der HTTP-Endpunkt ausgeschaltet (endpunkt_ein = 0), antwortet er 403 ENDPUNKT_AUS -
     * kein Aufruf, grau mit Satz. */
    if (empty(ww_config(false)['endpunkt_ein'])) {
        return array('stand' => -1, 'http' => 0, 'text' => ww_t('BEFEHL.T_ENDPUNKT_AUS'), 'ts' => time(), 'alter' => 0);
    }
    $geraete = ww_geraete();
    $nr = $geraete ? (string) array_keys($geraete)[0] : '1';
    $url = 'http://127.0.0.1/plugins/' . $p['plugin'] . '/index.php?token='
         . rawurlencode(ww_token()) . '&aktion=status&geraet=' . rawurlencode($nr);

    $rumpf = false;
    $stand = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
                                     CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_FOLLOWLOCATION => false));
        $rumpf = curl_exec($ch);
        $stand = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (PHP_VERSION_ID < 80000) { curl_close($ch); }
    } elseif (ini_get('allow_url_fopen')) {
        /* Bauliste C10 (02.10.2026): die Antwortzeile kommt aus den
         * Metadaten des Datenstroms, nicht aus der magischen Variablen, die
         * PHP 8.5 abkuendigt. Bis 0.9.36 meldete php -l unter 8.5 hier
         * "Deprecated", und ohne ini ging die Meldung in der CLI auf stdout
         * (weissware_agenten/code Befund 10). */
        $ctx = stream_context_create(array('http' => array(
            'timeout' => 5, 'ignore_errors' => true)));
        $fh = @fopen($url, 'rb', false, $ctx);
        if ($fh !== false) {
            $rumpf = stream_get_contents($fh);
            $meta = stream_get_meta_data($fh);
            fclose($fh);
            if (isset($meta['wrapper_data']) && is_array($meta['wrapper_data'])) {
                foreach ($meta['wrapper_data'] as $kz) {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $kz, $m)) {
                        $stand = (int) $m[1];
                    }
                }
            }
        }
    } else {
        $erg = array('stand' => -1, 'http' => 0, 'text' => ww_t('TEST.A_EP_UNMESSBAR'),
                     'ts' => time(), 'alter' => 0);
        ww_endpunkt_merken($speicher, $erg);
        return $erg;
    }

    if ($rumpf === false || $rumpf === '') {
        // Kein Kreuz: im Pruefaufbau faellt genau dieser Fall an.
        $erg = array('stand' => -1, 'http' => $stand,
                     'text' => sprintf(ww_t('TEST.A_EP_KEINE_ANTWORT'), $stand));
    } elseif ($stand === 200 && strpos($rumpf, 'WEISSWARE;OK=') === 0) {
        $erg = array('stand' => 1, 'http' => $stand,
                     'text' => substr(trim(strtok($rumpf, "\n")), 0, 120));
    } else {
        $erg = array('stand' => 0, 'http' => $stand,
                     'text' => sprintf(ww_t('TEST.A_EP_FALSCH'), $stand,
                                       substr(trim($rumpf), 0, 120)));
    }
    $erg['ts'] = time();
    $erg['alter'] = 0;
    ww_endpunkt_merken($speicher, $erg);
    return $erg;
}

function ww_endpunkt_merken($datei, $erg)
{
    $json = json_encode($erg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false) {
        if (!is_dir(dirname($datei))) {
            @mkdir(dirname($datei), 0775, true);
        }
        @file_put_contents($datei, $json);
    }
}

/**
 * Hat ein Aktionstoken die Form, die ww_token_erzeugen() erzeugt?
 * 24 Zeichen aus a-z ohne l und o und 2-9 (gelesen in 0.9.15 bis 0.9.36).
 * Bauliste C15/O7 (02.10.2026): eine Sicherung mit einem anderen Token wird
 * abgewiesen. Bis 0.9.36 nahm sie jedes Token mit 0 bis 64 Zeichen an - auch
 * "Array" (weissware_agenten/oberflaeche Befund 8).
 */
function ww_token_form_ok($t)
{
    return is_string($t) && preg_match('/^[a-kmnp-z2-9]{24}\z/', $t) === 1;
}

/** Zufallstoken fuer den unangemeldeten Endpunkt. */
function ww_token_erzeugen($laenge = 24)
{
    $zeichen = 'abcdefghijkmnpqrstuvwxyz23456789';
    $t = '';
    for ($i = 0; $i < $laenge; $i++) {
        $t .= $zeichen[random_int(0, strlen($zeichen) - 1)];
    }
    return $t;
}

/**
 * Sorgt dafuer, dass ein Token vorhanden ist, und gibt es zurueck.
 *
 * Es entsteht nur eines, wenn ww_token_gesperrt() es zulaesst - also nur
 * dort, wo nicht schon eine Zweitschrift MIT Aktionstoken danebenliegt.
 * Rueckgabe '' heisst: es gibt keines und es darf gerade keines geben; der
 * Aufrufer meldet das (webfrontend/htmlauth/index.php, WACHE.KEIN_TOKEN).
 */
function ww_token()
{
    $cfg = ww_config();
    if (trim((string) $cfg['aktionstoken']) === '') {
        if (ww_token_gesperrt()) {
            ww_log_wenn_neu('tokenschutz',
                'Die Konfiguration traegt kein Aktionstoken, die Zweitschrift aber '
                . 'schon - es wird KEIN neues erzeugt: ' . ww_paths()['sicherung']);
            return '';
        }
        $cfg['aktionstoken'] = ww_token_erzeugen();
        ww_config_speichern($cfg);
    }
    return (string) $cfg['aktionstoken'];
}

/** Leere Objekte des Rohtextes ($o, json_decode ohne true) im Feld $a wieder als Objekt fuehren (11.11.2026),
 *  damit json_encode() sie als {} und nicht als [] schreibt - oben wie verschachtelt, auch unter fremden
 *  Schluesseln. Nur fuer ww_config_vervollstaendigen(); das Speichern im Formular bleibt, wie es ist.
 *  Bauart Bewaesserung 0.9.56 (bw_json_leere_objekte()). */
function ww_json_leere_objekte($a, $o)
{
    if (!is_array($a)) { return $a; }
    if (is_object($o)) {
        if (!get_object_vars($o) && $a === array()) { return new stdClass(); }
        foreach ($a as $k => $v) {
            $ks = (string) $k;
            if (is_array($v) && property_exists($o, $ks)) { $a[$k] = ww_json_leere_objekte($v, $o->$ks); }
        }
    } elseif (is_array($o)) {
        foreach ($a as $k => $v) {
            if (is_array($v) && array_key_exists($k, $o)) { $a[$k] = ww_json_leere_objekte($v, $o[$k]); }
        }
    }
    return $a;
}

/**
 * Fehlende Einstellungen EINMAL mit ihrer Vorgabe in weissware.json schreiben (seit 0.9.53; Regeln/05, Bauform
 * Docker NG 1.3.7; Entscheidung des Hausherrn vom 11.11.2026).
 *
 * Bis 0.9.52 ergaenzten ww_config() (array_merge mit ww_vorgaben()) und config() in bin/weissware.py fehlende
 * Schluessel nur im Speicher; in die Datei kamen sie erst beim naechsten Speichern im Formular. Aufgerufen vom
 * Minutenlauf bin/ansage.php (cron/cron.01min), nach dessen Sperre und vor seinem ersten Lesen der Konfiguration.
 * Der Python-Dienst schreibt die Datei nicht; er liest sie bei jedem Takt neu.
 *
 *  - nur mit LoxBerry-Wurzel und nicht waehrend einer Aktualisierung: eine vorhandene Marke
 *    data/plugins/<ordner>.upgrade_laeuft haelt das Schreiben an, solange sie nicht nachweislich aelter als eine
 *    Stunde ist (unlesbar oder vorausdatiert: sie gilt - geschlossen ausfallen);
 *  - nur an einer Datei mit Merkwort: ein JSON-Objekt mit einem Aktionstoken in der Form, die diese Linie erzeugt
 *    (ww_config_hat_inhalt(), ww_token_form_ok()); eine fehlende, leere, kaputte oder tokenlose Datei ist Sache von
 *    ww_selbstheilung() bzw. ww_token();
 *  - geschrieben werden die WERTE AUS DER DATEI plus die fehlenden Vorgaben, nicht das, was eine Lesefunktion daraus
 *    macht; fremde Schluessel bleiben stehen; nur die Schluessel aus ww_vorgaben(), die das Speichern im Formular
 *    ebenfalls schreibt; die Zugangsdaten bleiben in zugang.json;
 *  - Lese-Regel: ww_config() kennt fuer Bestandsdateien keine eigene - ein fehlender Schluessel gilt als Vorgabe.
 *    endpunkt_ein traegt postinstall.sh beim Update mit 1 nach (Bestand nutzt den HTTP-Weg); fehlt er danach noch,
 *    gilt er beim Lesen als 0 und wird NICHT eingetragen (seit 11.11.2026, siehe Schleife unten) - das
 *    Vervollstaendigen schaltet keinen Endpunkt ein und schreibt auch kein "aus" fest.
 *    Ein leerer Block ansage_regeln gilt als "aus der alten Ruhezeit"; eingetragen wird der leere Block, die Regel
 *    bleibt damit erhalten;
 *  - geschrieben wird nur, wenn etwas fehlt; Weg wie beim Speichern (ww_config_speichern(): 0600, Rechte vor dem
 *    Inhalt, Zweitschrift ueber ww_zweitschrift_ziehen()); eine Protokollzeile mit den Namen, nie mit Werten.
 *
 * Rueckgabe: die Namen der eingetragenen Schluessel; leer, wenn nichts geschrieben wurde.
 */
function ww_config_vervollstaendigen()
{
    $p = ww_paths();
    if ($p['home'] === '') { return array(); }
    list($marke_da, , $marke_alter) = ww_upgrade_marke();
    if ($marke_da && !($marke_alter > 3600)) { return array(); }
    clearstatcache(true, $p['config']);
    if (!is_file($p['config']) || !is_readable($p['config'])) { return array(); }
    $roh = @file_get_contents($p['config']);
    if (!is_string($roh) || substr(ltrim($roh), 0, 1) !== '{') { return array(); }
    $datei = json_decode($roh, true);
    if (!ww_config_hat_inhalt($datei) || !ww_token_form_ok($datei['aktionstoken'])) { return array(); }
    // Ein leeres Objekt der Datei ({}) bliebe nach json_decode(..., true) ein leeres Feld und kaeme beim
    // Schreiben als [] zurueck - der Rohwert wird erhalten, bevor ergaenzt wird (11.11.2026).
    $datei = ww_json_leere_objekte($datei, json_decode($roh));
    $fehlend = array();
    foreach (ww_vorgaben() as $k => $w) {
        /* endpunkt_ein bleibt aussen vor (11.11.2026): den Uebergang fuer Bestandsanlagen setzt das
         * Update; ein hier festgeschriebenes "aus" koennte ein spaeteres Update nicht mehr berichtigen. */
        if ($k === 'endpunkt_ein') {
            continue;
        }
        if (!array_key_exists($k, $datei)) {
            $datei[$k] = $w;
            $fehlend[] = (string) $k;
        }
    }
    if (!$fehlend) { return array(); }
    if (!ww_config_speichern($datei)) { return array(); }
    ww_log('Konfiguration vervollstaendigt: ' . count($fehlend) . ' fehlende Einstellung(en) mit der Vorgabe '
        . 'eingetragen (' . implode(', ', $fehlend) . ').');
    return $fehlend;
}

/* ---------------- Zwischenspeicher lesen ---------------- */

/** Wo der Dienst seinen Stand gerade fuehrt: im Datenordner oder im Ersatz (bin/meld_merker.py). */
function ww_stand_ort($name)
{
    $f = ww_paths()['datadir'] . '/' . $name;
    return is_file(meld_merker_ersatz($f)) ? meld_merker_ersatz($f) : $f;
}

function ww_loxone()
{
    return ww_json_lesen(ww_stand_ort('loxone.json'));
}

function ww_zustand()
{
    return ww_json_lesen(ww_stand_ort('zustand.json'));
}

/** Geraete aus dem Abbild, 1-basiert. */
function ww_geraete()
{
    $l = ww_loxone();
    return isset($l['geraete']) && is_array($l['geraete']) ? $l['geraete'] : array();
}

/**
 * Gilt das Abbild als in Ordnung? Bauliste C2 (Entscheidung Nr. 4, 02.10.2026):
 * OK = 0, sobald der letzte erfolgreiche Abruf (ts) mehr als dreimal den
 * Ruhetakt zurueckliegt - der Dienst schreibt im Ruhetakt, das ist der
 * groessere - oder mehr als 5 s in der Zukunft liegt (Uhrsprung). ALTER bleibt
 * unveraendert daneben. Bis 0.9.36 meldete ein Abbild mit ok = 1 unbegrenzt
 * OK = 1, auch 25 h nach dem Ende des Dienstes (weissware_agenten/code
 * Befund 2, mqtt Befund 4).
 */
function ww_ok_jetzt($lox = null, $cfg = null)
{
    $lox = is_array($lox) ? $lox : ww_loxone();
    $cfg = is_array($cfg) ? $cfg : ww_config(false);
    if (empty($lox['ok']) || !isset($lox['ts']) || !is_numeric($lox['ts'])) {
        return 0;
    }
    $roh = time() - (int) $lox['ts'];
    if ($roh < -5) {
        return 0;
    }
    $takt = max(60, min(7200, (int) (isset($cfg['takt_ruhe']) ? $cfg['takt_ruhe'] : 300)));
    return ($roh > 3 * $takt) ? 0 : 1;
}

/**
 * Die als entfernt gefuehrten Geraete (Bauliste M2): Nummer => Eintrag mit
 * anbieter, id, name, seit. Der Dienst fuehrt die Datei (entfernte_merken()).
 */
function ww_entfernt()
{
    return ww_json_lesen(ww_paths()['datadir'] . '/entfernt.json');
}

/** Alter des Abbilds in Sekunden, oder -1 wenn es keines gibt. */
function ww_alter()
{
    $l = ww_loxone();
    return isset($l['ts']) ? max(0, time() - (int) $l['ts']) : -1;
}

/* ---------------- Dienst ---------------- */

function ww_dienst_pid()
{
    $f = ww_stand_ort('dienst.pid');
    if (!is_file($f)) {
        return 0;
    }
    $pid = (int) trim((string) @file_get_contents($f));
    if ($pid <= 0 || !is_dir('/proc/' . $pid)) {
        return 0;
    }
    // Nummernrecycling ausschliessen: der Prozess muss unser Skript sein.
    $cmd = (string) @file_get_contents('/proc/' . $pid . '/cmdline');
    return strpos($cmd, 'weissware.py') !== false ? $pid : 0;
}

/** Soll der Dienst laufen? Ja auch nach einem gescheiterten Start (Merker aus bin/dienst.sh). */
function ww_dienst_soll()
{
    $d = ww_paths()['datadir'];
    return is_file($d . '/soll_laufen') || is_file($d . '/start_gescheitert') ? 1 : 0;
}

/**
 * Liegt die Marke "Aktualisierung laeuft"?
 *
 * Rueckgabe array(liegt, gueltig, alter). "liegt" sagt, ob die Datei da ist,
 * "gueltig", ob bin/dienst.sh den Start deswegen abweist. Beides getrennt,
 * weil eine liegengebliebene Marke ein anderer Befund ist als eine laufende
 * Aktualisierung - im Reiter Test steht zu jedem Fall ein eigener Satz.
 *
 * Die Datei liegt NEBEN dem Datenordner (data/plugins/<ordner>.upgrade_laeuft),
 * weil purge_installation den Ordner beim Upgrade abraeumt. Die Grenzen 3600 s
 * und 300 s Vorlauf (seit 0.9.32; Fall M3) sind dieselben wie in
 * bin/dienst.sh, marke_sperrt(); wer eine der beiden aendert, aendert beide. preg_match statt ctype_digit: ctype ist eine
 * Erweiterung, die nicht garantiert geladen ist (Regeln/02).
 */
function ww_upgrade_marke()
{
    $p = ww_paths();
    if ($p['home'] === '') {
        return array(0, 0, -1);
    }
    $f = $p['home'] . '/data/plugins/' . $p['plugin'] . '.upgrade_laeuft';
    if (!is_file($f)) {
        return array(0, 0, -1);
    }
    $roh = trim((string) @file_get_contents($f));
    if ($roh === '' || !preg_match('/^[0-9]+$/', $roh)) {
        return array(1, 0, -1);
    }
    $alter = time() - (int) $roh;
    if ($alter < -300 || $alter > 3600) {
        return array(1, 0, $alter);
    }
    return array(1, 1, max(0, $alter));
}

/** Unter der Update-Marke: der Satz fuer die Seite, sonst ''. */
function ww_dienst_sperre($befehl = 'restart')
{
    $p = ww_paths();
    return gesund_dienst_sperre($p['home'], $p['plugin'], $befehl);
}

/** $befehl ist 'start', 'stop' oder 'restart'. Rueckgabe: array(ok, Ausgabe) */
function ww_dienst($befehl)
{
    if (!in_array($befehl, array('start', 'stop', 'restart'), true)) {
        return array(0, 'Unbekannter Befehl.');
    }
    $sperre = ww_dienst_sperre($befehl);
    if ($sperre !== '') { return array(0, $sperre); }
    $skript = ww_paths()['bindir'] . '/dienst.sh';
    if (!is_file($skript)) {
        return array(0, 'dienst.sh nicht gefunden: ' . $skript);
    }
    if (!function_exists('exec')) {
        return array(0, 'Die PHP-Funktion exec ist auf diesem System gesperrt - '
                      . 'der Dienst laesst sich von der Oberflaeche aus nicht schalten.');
    }
    $ausgabe = array();
    // Vorbelegung -1: sonst ergaebe ein wirkungsloses exec unten
    // ($code === 0 ? 1 : 0) eine gemeldete 1 - "Dienst gestartet", ohne dass
    // etwas gestartet wurde.
    $code = -1;
    @exec(escapeshellcmd($skript) . ' ' . escapeshellarg($befehl) . ' 2>&1', $ausgabe, $code);
    return array($code === 0 ? 1 : 0, implode("\n", $ausgabe));
}

/** Fassung von requests in der virtuellen Umgebung, oder ''. */
function ww_bibliothek_fassung()
{
    $py = ww_paths()['bindir'] . '/venv/bin/python3';
    if (!is_file($py)) {
        return '';
    }
    $ausgabe = array();
    @exec(escapeshellcmd($py) . ' -c ' . escapeshellarg(
        'import requests; print(requests.__version__)'
    ) . ' 2>/dev/null', $ausgabe);
    return trim(implode('', $ausgabe));
}

/** Fassung des Python in der virtuellen Umgebung, oder ''. */
function ww_python_fassung()
{
    $py = ww_paths()['bindir'] . '/venv/bin/python3';
    if (!is_file($py)) {
        return '';
    }
    $ausgabe = array();
    @exec(escapeshellcmd($py) . ' -c ' . escapeshellarg(
        'import sys; print("%d.%d.%d" % sys.version_info[:3])'
    ) . ' 2>/dev/null', $ausgabe);
    return trim(implode('', $ausgabe));
}

/** Ausgabe von weissware.py --selbsttest. */
function ww_selbsttest()
{
    $p = ww_paths();
    $py = $p['bindir'] . '/venv/bin/python3';
    $skript = $p['bindir'] . '/weissware.py';
    if (!is_file($py) || !is_file($skript)) {
        return "[FEHL] Die virtuelle Python-Umgebung oder weissware.py fehlt.\n"
             . "       Erwartet: " . $py . "\n"
             . "                 " . $skript . "\n"
             . "       Abhilfe: Plugin neu installieren; die Installation legt beides an.";
    }
    $ausgabe = array();
    @exec(escapeshellcmd($py) . ' ' . escapeshellarg($skript) . ' --selbsttest 2>&1', $ausgabe);
    return implode("\n", $ausgabe);
}

/* ---------------- Befehlswarteschlange ----------------
 *
 * Sowohl der Miniserver-Endpunkt als auch der Reiter Test setzen Befehle ueber
 * diese eine Funktion ab. Zwei Kopien derselben Logik laufen zwangslaeufig
 * auseinander.
 *
 * Rueckgabe: array(ok, meldung). ok = 1 erledigt, 0 abgelehnt,
 * 2 eingereiht, aber ohne Antwort in der Wartezeit - also Ergebnis unbekannt.
 * Es wird bewusst kein Erfolg gemeldet, den niemand geprueft hat.
 */
/** Obergrenze fuer eine Wartezeit, die aus einer Web-Anfrage kommt. */
define('WW_WARTEN_WEB', 12);

function ww_befehl_absetzen($befehl, $wartezeit = null)
{
    $p = ww_paths();
    $cfg = ww_config();
    if ($wartezeit === null) {
        $wartezeit = (int) $cfg['wartezeit'];
    }
    /* Bis 0.9.0 bei 30 Sekunden gedeckelt. Das ist fuer einen Aufruf aus dem
     * Webfrontend zu lang: ein Webserver bricht die Anfrage typischerweise
     * nach 15 bis 30 Sekunden mit 504 ab, und der Benutzer sieht einen
     * Serverfehler statt einer Auskunft.
     *
     * Der Dienst arbeitet den Befehl trotzdem zu Ende - die Warteschlange
     * liegt im Dateisystem, nicht in dieser Anfrage. Was danach geschah,
     * steht im Protokoll. */
    $wartezeit = max(0, min(WW_WARTEN_WEB, (int) $wartezeit));

    $ordner = $p['datadir'] . '/befehle';
    if (!is_dir($ordner) && !@mkdir($ordner, 0775, true) && !is_dir($ordner)) {
        return array(0, 'Der Ordner fuer die Warteschlange liess sich nicht anlegen: ' . $ordner);
    }
    $uhr = explode(' ', microtime());
    $kennung = sprintf('%08x%05x%03x', (int) $uhr[1], min(999999, (int) ((float) $uhr[0] * 1000000)), random_int(0, 4095));
    $datei = $ordner . '/' . $kennung . '.json';
    $tmp = $datei . '.tmp';
    /* json_encode gibt bei ungueltigem UTF-8 false zurueck. file_put_contents
     * macht daraus eine leere Zeichenkette, schreibt null Byte und meldet das
     * als Erfolg - der Rueckgabewert ist 0, nicht false, die Pruefung auf
     * "=== false" greift also nicht, und rename schiebt die leere Datei in die
     * Warteschlange. Der Dienst faende dort einen Befehl, den er nicht deuten
     * kann. Deshalb zuerst kodieren und den Rueckgabewert ansehen - so, wie es
     * ww_config_speichern() weiter oben schon tut. */
    /* Der Zeitpunkt reist mit: der Dienst verwirft beim Start, was aelter als
     * 60 s ist (alte_befehle_verwerfen() in bin/weissware.py; Fall B2b). */
    $befehl['ts'] = time();
    $ww_js = json_encode($befehl);
    if ($ww_js === false) {
        return array(0, 'Der Befehl liess sich nicht als JSON darstellen (ungueltiges UTF-8).');
    }
    if (@file_put_contents($tmp, $ww_js) !== strlen($ww_js) || !@rename($tmp, $datei)) {
        @unlink($tmp);
        return array(0, 'Der Befehl liess sich nicht ablegen: ' . $datei);
    }
    $antwort = $p['datadir'] . '/antworten/' . $kennung . '.json';
    for ($i = 0; $i < $wartezeit * 10; $i++) {
        if (is_file($antwort)) {
            $a = ww_json_lesen($antwort);
            /* Gelesen ist erledigt. Bis 0.9.0 blieb die Datei liegen und
             * sammelte sich im Datenordner an. */
            @unlink($antwort);
            /* Drittes Feld (Bauliste C7): 1, wenn der Dienst denselben
             * Sollwert binnen 60 s nicht noch einmal gesendet hat. */
            return array((int) (isset($a['ok']) ? $a['ok'] : 0),
                         (string) (isset($a['meldung']) ? $a['meldung'] : ''),
                         !empty($a['unveraendert']) ? 1 : 0);
        }
        usleep(100000);
    }
    return array(2, 'Eingereiht, aber der Dienst hat innerhalb von ' . $wartezeit . ' s nicht geantwortet.');
}

/* ---------------- MQTT-Gateway ----------------
 *
 * Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
 * Es wird nicht nachinstalliert, sondern unter System -> MQTT Gateway
 * eingeschaltet.
 *
 * Mqtt.Brokerhost ist ab Werk auf 'localhost' gesetzt. Eine Pruefung darauf
 * beantwortet also NICHT die Frage, ob Nachrichten ankommen koennen.
 * Massgeblich ist Gatewayautostart.
 */
function ww_mqtt_zustand()
{
    $p = ww_paths();
    $leer = array('gefunden' => 0, 'autostart' => 0, 'fassung' => 0, 'udpport' => 0,
                  'broker' => '', 'brokerport' => '', 'websocket' => '');
    if ($p['home'] === '') {
        return $leer;
    }
    $gen = ww_json_lesen($p['home'] . '/config/system/general.json');
    $m = array();
    if (isset($gen['Mqtt']) && is_array($gen['Mqtt'])) {
        $m = $gen['Mqtt'];
    } elseif (isset($gen['mqtt']) && is_array($gen['mqtt'])) {
        $m = $gen['mqtt'];
    }
    if (!$m) {
        return $leer;
    }
    $hol = function ($gross, $klein) use ($m) {
        if (isset($m[$gross])) {
            return $m[$gross];
        }
        return isset($m[$klein]) ? $m[$klein] : '';
    };
    $auto = $hol('Gatewayautostart', 'gatewayautostart');
    return array(
        'gefunden'   => 1,
        'autostart'  => gesund_autostart($auto) ? 1 : 0,
        /* Die FASSUNG des MQTT-Gateways, ab Werk 1. Sie entscheidet, was der
         * Anwender eintragen muss: unter V1 jedes Thema von Hand, ab V2
         * erscheint die Themengruppe von selbst in den Subscriptions.
         * 0 heisst "nicht feststellbar" - dann wird nichts behauptet,
         * sondern es werden beide Faelle genannt. */
        'fassung'    => (int) $hol('Gatewayversion', 'gatewayversion'),
        'udpport'    => (int) $hol('Udpinport', 'udpinport'),
        'broker'     => (string) $hol('Brokerhost', 'brokerhost'),
        'brokerport' => (string) $hol('Brokerport', 'brokerport'),
        'websocket'  => (string) $hol('Websocketport', 'websocketport'),
    );
}

/**
 * Der Hinweis zum MQTT-Abo - in der Fassung, die zum GATEWAY passt.
 *
 * Bis hierher stand an den Ausgabestellen unbedingt "Ohne diesen Eintrag
 * kommt am Miniserver nichts an". Das gilt fuer Gateway V1, wo jedes Thema
 * von Hand einzutragen ist. Ab V2 erscheint die Themengruppe von selbst in
 * den Subscriptions - der Satz schickte jeden V2-Anwender zu einem
 * Eingabeplatz, den es nicht gibt.
 *
 * Drei Ausgaenge, nicht zwei: ist die Fassung nicht feststellbar, werden
 * BEIDE Faelle genannt statt einer behauptet.
 */
function ww_abo_text()
{
    $m = ww_mqtt_zustand();
    $f = isset($m['fassung']) ? (int) $m['fassung'] : 0;
    if ($f <= 0) {
        return ww_t('MQTT.ABO_UNBEKANNT');
    }
    $gemessen = ' <span class="sm-mono">'
              . sprintf(ww_t('MQTT.ABO_GEMESSEN'), $f) . '</span>';
    return ww_t($f >= 2 ? 'MQTT.ABO_V2' : 'MQTT.ABO_WARNUNG') . $gemessen;
}


/** Alle Themen, die der Dienst veroeffentlicht, mit ihrer Bedeutung. */
/**
 * Retain je Themenstamm - dieselbe Entscheidung wie RETAIN in
 * bin/weissware.py, und dieselben Schluessel wie ww_mqtt_themen().
 *
 * Hausstandard seit 03.09.2026 (Regeln/07): Zustaende retained, Messwerte mit
 * Zeitbezug nicht, das Lebenszeichen nie. Bis 0.9.20 sendete dieses Plugin
 * ALLES mit "publish".
 *
 * Zwei Tabellen sind zwei Wahrheiten - deshalb haelt die Zeile
 * "Stimmen beide Retain-Tabellen ueberein?" im Reiter Test diese hier, die
 * Tabelle im Dienst UND die Themenliste gegeneinander. Wer hier etwas
 * aendert, aendert es in bin/weissware.py mit.
 *
 * Die Abwaegungen, die nicht auf der Hand liegen, stehen ausfuehrlich am
 * Kopf der Tabelle in bin/weissware.py: fertig_um ist ein absoluter Zeitpunkt
 * des GERAETS und damit retained; restzeit_min, startzeit_min, laufzeit_min
 * und fortschritt altern von selbst; energie_kwh und wasser_l sind
 * Momentanwerte des laufenden Programms, kein Zaehlerstand.
 *
 * ts ist das LEBENSZEICHEN und geht nie zurueckbehalten hinaus (Regeln/07,
 * Hausstandard vom 03.09.2026). Bis 0.9.25 stand hier true; am 18.09.2026 am
 * UDP-Eingang gemessen: es ging wirklich als "retain weissware/ts ..." hinaus
 * (Bestand-2026-09-18/klasse-E, Abschnitt 4a). Die Zeile "Geht das
 * Lebenszeichen nie zurueckbehalten hinaus?" im Reiter Test haelt beide
 * Tabellen daraufhin fest - die Zeile darueber vergleicht sie nur
 * gegeneinander und bliebe gruen, wenn beide dasselbe Falsche sagten.
 *
 * ok ist ebenfalls nie retained - entschieden am 18.09.2026 (Hausherr,
 * Regeln/07 Abschnitt 3). Bis 0.9.27 stand hier true; am 18.09.2026 am
 * UDP-Eingang gemessen: "retain weissware/ok 1" (Pruefung-Weissware-0.9.28,
 * Fall R1). Dieselbe Pruefzeile haelt es seitdem mit fest.
 *
 * fehler_folge, ausfaelle und ausfall/<anbieter> sind ebenfalls nie retained
 * - entschieden am 19.09.2026 (Hausherr, Regeln/07 Abschnitt 3): Aussagen
 * ueber den Zustand des DIENSTES gehen nie zurueckbehalten hinaus. Bis 0.9.28
 * stand hier true; am 19.09.2026 am UDP-Eingang gemessen:
 * "retain weissware/fehler_folge 0" (Pruefung-Weissware-0.9.29,
 * messe_retain.sh, Fall R1). Die Geraetezustaende (geraete, geraetN/...)
 * bleiben retained. Begruendung ausfuehrlich am Kopf von RETAIN in
 * bin/weissware.py.
 */
function ww_mqtt_retain()
{
    return array(
        'ok'                         => false,
        'ts'                         => false,
        'fehler_folge'               => false,
        'geraete'                    => true,
        'ausfaelle'                  => false,
        'ausfall/homeconnect'        => false,
        'ausfall/miele'              => false,
        'ausfall/smartthings'        => false,
        'geraetN/name'               => true,
        'geraetN/anbieter'           => true,
        'geraetN/zustand'            => true,
        'geraetN/zustand_text'       => true,
        'geraetN/laeuft'             => true,
        'geraetN/fertig'             => true,
        'geraetN/verbunden'          => true,
        'geraetN/tuer_offen'         => true,
        'geraetN/fernstart_frei'     => true,
        'geraetN/fernbedienung_frei' => true,
        'geraetN/netz_ein'           => true,
        'geraetN/schleuderdrehzahl'  => true,
        'geraetN/programm_text'      => true,
        'geraetN/gewaehlt_text'      => true,
        'geraetN/fertig_um'          => true,
        'geraetN/fortschritt'        => false,
        'geraetN/restzeit_min'       => false,
        'geraetN/startzeit_min'      => false,
        'geraetN/laufzeit_min'       => false,
        'geraetN/energie_kwh'        => false,
        'geraetN/wasser_l'           => false,
        'geraetN/temperatur'         => false,
        'geraetN/ok'                 => false,
        'geraetN/ts'                 => false,
        // Gruppe 44 (0.9.44): Lebenszeichen und Startlogik - fluechtig.
        'zaehler'                    => false,
        'geraetN/auto_wartet'        => false,
        'geraetN/auto_grund'         => false,
    );
}

/** Liest die RETAIN-Tabelle aus bin/weissware.py - statisch, ohne Python. */
function ww_py_retain()
{
    $datei = ww_paths()['bindir'] . '/weissware.py';
    if (!is_file($datei)) {
        return null;
    }
    $q = (string) @file_get_contents($datei);
    $a = strpos($q, "\nRETAIN = {");
    if ($a === false) {
        return null;
    }
    $e = strpos($q, "\n}", $a);
    if ($e === false) {
        return null;
    }
    $block = substr($q, $a, $e - $a);
    $aus = array();
    if (preg_match_all('/"([^"]+)"\s*:\s*(True|False)/', $block, $m, PREG_SET_ORDER)) {
        foreach ($m as $t) {
            $aus[$t[1]] = ($t[2] === 'True');
        }
    }
    return $aus ? $aus : null;
}

function ww_mqtt_themen()
{
    return array(
        'ok'                        => 'WW_MQTT.OK',
        // Der Zeitstempel des letzten ERFOLGREICHEN Abrufs und der Zaehler
        // fehlgeschlagener Versuche in Folge gehen bei jedem Durchlauf hinaus,
        // auch bei einer Stoerung. Ueber MQTT gibt es kein "Alter" - beim
        // Senden ist es immer null; die Gegenseite rechnet es aus ts.
        'ts'                        => 'WW_MQTT.TS',
        'fehler_folge'              => 'WW_MQTT.FEHLER_FOLGE',
        'geraete'                   => 'WW_MQTT.GERAETE',
        'geraetN/name'              => 'WW_MQTT.NAME',
        'geraetN/anbieter'          => 'WW_MQTT.ANBIETER',
        'geraetN/zustand'           => 'WW_MQTT.ZUSTAND',
        'geraetN/zustand_text'      => 'WW_MQTT.ZUSTAND_TEXT',
        'geraetN/laeuft'            => 'WW_MQTT.LAEUFT',
        'geraetN/fertig'            => 'WW_MQTT.FERTIG',
        'geraetN/verbunden'         => 'WW_MQTT.VERBUNDEN',
        'geraetN/tuer_offen'        => 'WW_MQTT.TUER',
        'geraetN/fortschritt'       => 'WW_MQTT.FORTSCHRITT',
        'geraetN/restzeit_min'      => 'WW_MQTT.RESTZEIT',
        'geraetN/startzeit_min'     => 'WW_MQTT.STARTZEIT',
        'geraetN/laufzeit_min'      => 'WW_MQTT.LAUFZEIT',
        'geraetN/fernstart_frei'    => 'WW_MQTT.FERNSTART',
        'geraetN/fernbedienung_frei' => 'WW_MQTT.FERNBED',
        'geraetN/netz_ein'          => 'WW_MQTT.NETZ',
        'geraetN/energie_kwh'       => 'WW_MQTT.ENERGIE',
        'geraetN/wasser_l'          => 'WW_MQTT.WASSER',
        'geraetN/temperatur'        => 'WW_MQTT.TEMPERATUR',
        'geraetN/schleuderdrehzahl' => 'WW_MQTT.SCHLEUDER',
        'geraetN/programm_text'     => 'WW_MQTT.PROGRAMM',
        'geraetN/fertig_um'         => 'WW_MQTT.FERTIGUM',
        'geraetN/gewaehlt_text'     => 'WW_MQTT.GEWAEHLT',
        'ausfaelle'                 => 'WW_MQTT.AUSFAELLE',
        'ausfall/homeconnect'       => 'WW_MQTT.AUSFALL_HC',
        'ausfall/miele'             => 'WW_MQTT.AUSFALL_MIELE',
        'ausfall/smartthings'       => 'WW_MQTT.AUSFALL_ST',
        // Bauliste C5: je Geraet, fluechtig, in jedem Lauf.
        'geraetN/ok'                => 'WW_MQTT.GERAET_OK',
        'geraetN/ts'                => 'WW_MQTT.GERAET_TS',
        // Gruppe 44 (0.9.44, B1, E5e)
        'zaehler'                   => 'WW_MQTT.ZAEHLER',
        'geraetN/auto_wartet'       => 'WW_MQTT.AUTO_WARTET',
        'geraetN/auto_grund'        => 'WW_MQTT.AUTO_GRUND',
    );
}

/**
 * Die Grenze, ab der ein Abbild als zu alt gilt.
 *
 * ACHTUNG, WER HIER AUFRAEUMT: diese Funktion wird von einem SHELL-Skript
 * gerufen, nicht nur aus PHP -
 *
 *     bin/dienst.sh, Waechterzweig:  php -r "require ...; echo ww_wache_grenze();"
 *
 * In 0.9.11 wurde sie als vermeintlich toter Helfer entfernt, weil das
 * Suchwerkzeug nur .php-Dateien durchsucht hatte. Der Fatalfehler des
 * php -r geht im Waechter nach /dev/null, die Grenze fiel auf die
 * Untergrenze zurueck, und der Waechter startete den Dienst im Ruhebetrieb
 * etwa alle drei Minuten neu. In JEDER fremden Anlage, per Auto-Update.
 *
 * Der zweite Verbraucher steht in webfrontend/htmlauth/ww_test.php und ist
 * absichtlich einer aus PHP: so sieht jedes Werkzeug und jeder Leser, dass
 * die Funktion benutzt wird - und die Pruefzeile misst gegen dieselbe Zahl
 * wie der Waechter, statt gegen eine zweite Formel.
 *
 * Fuenffacher Ruhetakt, mindestens 180 s: ein einzelner langsamer Durchlauf
 * soll nichts ausloesen.
 */
function ww_wache_grenze()
{
    $cfg = ww_config();
    return max(180, 5 * (int) $cfg['takt_ruhe']);
}

/**
 * Bis wann pausiert der Dienst ABSICHTLICH? Unixzeit, 0 = er pausiert nicht.
 *
 * Der Waechter misst das Alter des Abbilds und kann daran nicht erkennen, ob
 * ein Dienst haengt oder mit Absicht schlaeft. Bis 0.9.22 war das ein echter
 * Schaden und kein Schoenheitsfehler: die Fehlerbremse waechst auf
 * takt_ruhe * fehler_folge (gedeckelt bei 3600 s) und erreicht damit ab dem
 * fuenften Fehlversuch genau die Wachegrenze max(180, 5 * takt_ruhe). Der
 * Waechter startete also einen gesunden Dienst neu - und weil der Neustart
 * fehler_folge zuruecksetzt, wurde die Bremse im Takt der Wachegrenze
 * aufgehoben und konnte ihren Zweck nie erreichen. Am Geraet gemessen am
 * 15.09.2026: "seit 1508 s kein Abbild geschrieben (Grenze 1500 s)".
 *
 * Der Dienst schreibt den Wert bei JEDEM Zustandsschreiben mit, auch als 0.
 * zustand_schreiben() mischt in den Bestand - ein weggelassenes Feld bliebe
 * stehen, und eine liegengebliebene Pause wuerde den Waechter dauerhaft
 * stilllegen. Dieselbe Falle wie die Ausfallliste in 0.9.7.
 */
function ww_pause_bis()
{
    $z = ww_zustand();
    return isset($z['pause_bis']) ? (int) $z['pause_bis'] : 0;
}

/* ==================================================================
 * Loxone-Vorlagen
 *
 * Nachbau der Bausteine aus LoxBerry::LoxoneTemplateBuilder; das Modul gibt es
 * nur in Perl. Attributreihenfolge, CRLF als Zeilenende und der Tabulator vor
 * den Kindelementen entsprechen dem Original.
 *
 * Der Erzeuger stammte urspruenglich aus LoxBerry-Plugin-APC-UPS-1.0.0. Diese
 * Fassung ist auf den Stand von EVCC 0.9.18 (ev_xml_virtual_in_http /
 * ev_xml_virtual_out) gezogen; dort fehlten dieselben Bestandteile, und sie
 * wurden gegen Ausfuhren aus einer laufenden Anlage nachgetragen:
 *
 *   - HintText="" am Wurzelelement, bei VirtualOut zusaetzlich CmdInit=""
 *   - als erstes Kindelement <Info templateType="2" .../>, bei VirtualOut "3"
 *   - je Befehl Unit="<v.1> <Einheit>" und HintText=""
 *   - je VirtualOutCmd CmdOnMethod, CmdOffMethod, Repeat="0", RepeatRate="0"
 *   - eigene MinVal/MaxVal statt pauschal +/-2147483647: Loxone zieht daraus
 *     die Reglergrenzen und die Plausibilitaetspruefung.
 * ================================================================== */

function ww_x($s)
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function ww_xml_virtual_in_http($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualInHttp ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . ww_x($kopf['title']) . '" ';
    $o .= 'Comment="' . ww_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . ww_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'PollingTime="' . ww_x(isset($kopf['polling']) ? $kopf['polling'] : '60') . '"';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="2" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $min = isset($c['min']) ? (int) $c['min'] : -2147483647;
        $max = isset($c['max']) ? (int) $c['max'] : 2147483647;
        $einheit = isset($c['unit']) ? trim((string) $c['unit']) : '';
        $o .= "\t" . '<VirtualInHttpCmd ';
        $o .= 'Title="' . ww_x($c['title']) . '" ';
        $o .= 'Comment="' . ww_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'Check="' . ww_x(isset($c['check']) ? $c['check'] : ' ') . '" ';
        $o .= 'Signed="' . ($min < 0 ? 'true' : 'false') . '" ';
        // Ein Wert, der nur 0 oder 1 kennt, gehoert als DIGITALER Eingang nach
        // Loxone - dann laesst er sich unmittelbar an ein UND oder einen
        // Merker haengen, ohne Schwellwertschalter davor.
        $o .= 'Analog="' . (!empty($c['analog']) ? 'true' : 'false') . '" ';
        $o .= 'SourceValLow="0" ';
        $o .= 'DestValLow="0" ';
        $o .= 'SourceValHigh="1" ';
        $o .= 'DestValHigh="1" ';
        $o .= 'DefVal="0" ';
        $o .= 'MinVal="' . $min . '" ';
        $o .= 'MaxVal="' . $max . '" ';
        $o .= 'Unit="' . ww_x($einheit !== '' ? '<v.1> ' . $einheit : '<v.1>') . '" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualInHttp>' . $crlf;
    return $o;
}

/**
 * Virtuelle AUSGAENGE - die Befehle, die Loxone an das Plugin schickt.
 *
 * Ein Zustand gehoert an EINEN Ausgang mit Ein- UND Ausbefehl, nicht an zwei
 * Ausgaenge: "Programm starten" und "Programm abbrechen" sind die beiden
 * Flanken derselben Sache. Wo es keinen Ausbefehl gibt, bleibt CmdOff leer -
 * das Attribut fehlt nicht, es ist leer.
 *
 * Und: der Titel eines Ausgangs darf kein '=' tragen. Beim EVCC-Plugin wurde
 * aus '&lp=1' durch blosses Ersetzen von '&' der Name 'EVCC_MODUS_LP=1'.
 */
function ww_xml_virtual_out($kopf, $cmds)
{
    $crlf = "\r\n";
    $o = '<?xml version="1.0" encoding="utf-8"?>' . $crlf;
    $o .= '<VirtualOut ';
    $o .= 'HintText="" ';
    $o .= 'Title="' . ww_x($kopf['title']) . '" ';
    $o .= 'Comment="' . ww_x(isset($kopf['comment']) ? $kopf['comment'] : '') . '" ';
    $o .= 'Address="' . ww_x(isset($kopf['address']) ? $kopf['address'] : '') . '" ';
    $o .= 'CmdInit="" ';
    $o .= 'CloseAfterSend="false" ';
    $o .= 'CmdSep=""';
    $o .= '>' . $crlf;
    $o .= "\t" . '<Info templateType="3" minVersion="17010727"/>' . $crlf;
    foreach ($cmds as $c) {
        $o .= "\t" . '<VirtualOutCmd ';
        $o .= 'Title="' . ww_x($c['title']) . '" ';
        $o .= 'Comment="' . ww_x(isset($c['comment']) ? $c['comment'] : '') . '" ';
        $o .= 'CmdOnMethod="GET" ';
        $o .= 'CmdOn="' . ww_x(isset($c['on']) ? $c['on'] : '') . '" ';
        $o .= 'CmdOffMethod="GET" ';
        $o .= 'CmdOff="' . ww_x(isset($c['off']) ? $c['off'] : '') . '" ';
        $o .= 'Analog="false" ';
        $o .= 'Repeat="0" ';
        $o .= 'RepeatRate="0" ';
        $o .= 'HintText=""';
        $o .= '/>' . $crlf;
    }
    $o .= '</VirtualOut>' . $crlf;
    return $o;
}

/**
 * Die Werte des Status-Endpunkts mit Einheit und Bedeutung.
 *
 * Reihenfolge und Namen sind zugleich die Reihenfolge der Befehlserkennungen
 * in der Loxone-Vorlage. Wer hier etwas einfuegt, aendert die Vorlage mit.
 */
/*
 * Zu 'min' und 'max': das sind GEWAEHLTE Grenzen, keine gemessenen. Kein
 * Anbieter dokumentiert eine Obergrenze fuer eine Restzeit. Loxone zieht aus
 * ihnen die Reglergrenzen und die Plausibilitaetspruefung; pauschal
 * +/-2147483647 macht aus jedem Eingang einen, bei dem jeder Wert plausibel
 * aussieht. Wo eine Grenze knapp werden koennte, ist sie bewusst weit gesetzt.
 *
 * 'analog' => false heisst: DIGITALER Eingang in Loxone. Das gilt fuer jeden
 * Wert, der nur 0 oder 1 kennt - der laesst sich dann unmittelbar an ein UND
 * haengen, ohne Schwellwertschalter davor.
 *
 * 'feld' ist der Name im Abbild. Daran haengt die Filterung in
 * ww_vorlage_felder(): eine Vorlage soll nur anlegen, was das Geraet auch
 * liefert.
 */
function ww_status_felder()
{
    return array(
        'ZUSTAND'   => array('',    'WW_FELD.ZUSTAND',   'min' => 0, 'max' => 5,    'analog' => true,  'feld' => 'zustand'),
        'LAEUFT'    => array('',    'WW_FELD.LAEUFT',    'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'laeuft'),
        'FERTIG'    => array('',    'WW_FELD.FERTIG',    'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'fertig'),
        'VERBUNDEN' => array('',    'WW_FELD.VERBUNDEN', 'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'verbunden'),
        'TUER'      => array('',    'WW_FELD.TUER',      'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'tuer_offen'),
        'FORTSCHR'  => array('%',   'WW_FELD.FORTSCHR',  'min' => 0, 'max' => 100,  'analog' => true,  'feld' => 'fortschritt'),
        'RESTMIN'   => array('min', 'WW_FELD.RESTMIN',   'min' => 0, 'max' => 1440, 'analog' => true,  'feld' => 'restzeit_min'),
        'STARTMIN'  => array('min', 'WW_FELD.STARTMIN',  'min' => 0, 'max' => 1440, 'analog' => true,  'feld' => 'startzeit_min'),
        'LAUFMIN'   => array('min', 'WW_FELD.LAUFMIN',   'min' => 0, 'max' => 1440, 'analog' => true,  'feld' => 'laufzeit_min'),
        'FERNSTART' => array('',    'WW_FELD.FERNSTART', 'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'fernstart_frei'),
        'FERNBED'   => array('',    'WW_FELD.FERNBED',   'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'fernbedienung_frei'),
        'NETZ'      => array('',    'WW_FELD.NETZ',      'min' => 0, 'max' => 1,    'analog' => false, 'feld' => 'netz_ein'),
        // ALTER ist -1, solange es kein Abbild gibt - die Untergrenze muss das
        // zulassen, sonst wird aus "nie abgerufen" eine 0 und damit "frisch".
        'ALTER'     => array('s',   'WW_FELD.ALTER',     'min' => -1, 'max' => 2147483647, 'analog' => true,  'feld' => ''),
        'OK'        => array('',    'WW_FELD.OK',        'min' => 0, 'max' => 1,    'analog' => false, 'feld' => ''),
        /* Neue Groessen werden HINTEN angehaengt, nie dazwischen: Loxone sucht
         * den Suchtext woertlich und nimmt den ersten Treffer in der Zeile;
         * bestehende Projekte finden sonst nicht mehr, was sie suchen.
         *
         * Gegengeprueft, ob 'FERTIGUM=' als Zeichenfolge in einem anderen
         * Feldnamen dieser Zeile vorkommt: nein. Und 'FERTIG=' steckt NICHT
         * in 'FERTIGUM=', weil dort auf FERTIG ein U folgt und kein
         * Gleichheitszeichen. Beide Suchmuster bleiben eindeutig. */
        'FERTIGUM'  => array('s',   'WW_FELD.FERTIGUM',  'min' => 0, 'max' => 2147483647, 'analog' => true,  'feld' => 'fertig_um'),
    );
}

/** Die Werte des Verbrauchs-Endpunkts. Grenzen gewaehlt, siehe oben. */
function ww_verbrauch_felder()
{
    return array(
        'ENERGIE'   => array('kWh', 'WW_VFELD.ENERGIE',   'min' => 0, 'max' => 1000,  'analog' => true,  'feld' => 'energie_kwh'),
        'WASSER'    => array('l',   'WW_VFELD.WASSER',    'min' => 0, 'max' => 10000, 'analog' => true,  'feld' => 'wasser_l'),
        'TEMP'      => array('&deg;C', 'WW_VFELD.TEMP',   'min' => 0, 'max' => 300,   'analog' => true,  'feld' => 'temperatur'),
        'SCHLEUDER' => array('U/min', 'WW_VFELD.SCHLEUDER', 'min' => 0, 'max' => 2000, 'analog' => true, 'feld' => 'schleuderdrehzahl'),
        'OK'        => array('',    'WW_VFELD.OK',        'min' => 0, 'max' => 1,     'analog' => false, 'feld' => ''),
    );
}

/**
 * Die Sammelwerte des Endpunkts aktion=dienst (seit 0.9.6) - fuer EINEN virtuellen Eingang ueber alle Geraete:
 * wie viele laufen, wie viele sind fertig, wie oft scheiterte der Abruf in Folge, wie viele Anbieter schweigen.
 * Welle Bild 16 (0.9.42, Entwurf Welle 16 ww, E4): bis 0.9.41 gab es dafuer keine Vorlage. Die Suchtexte sind
 * eindeutig: FERTIG= steckt nicht in FEHLERFOLGE=. 'titel' ist der Schluessel fuer ww_titel() (ohne Nummer).
 * Kommentare GERAETE und OK wie die MQTT-Themen, die uebrigen in [WW_DFELD]. Grenzen gewaehlt wie bei den
 * Status-Feldern.
 */
function ww_dienst_felder()
{
    return array(
        'GERAETE'     => array('',  'WW_MQTT.GERAETE',       'min' => 0,  'max' => 99,         'analog' => true,  'titel' => 'D_GERAETE'),
        'LAEUFT'      => array('',  'WW_DFELD.LAEUFT',       'min' => 0,  'max' => 99,         'analog' => true,  'titel' => 'D_LAEUFT'),
        'FERTIG'      => array('',  'WW_DFELD.FERTIG',       'min' => 0,  'max' => 99,         'analog' => true,  'titel' => 'D_FERTIG'),
        'FEHLERFOLGE' => array('',  'WW_DFELD.FEHLERFOLGE',  'min' => 0,  'max' => 9999,       'analog' => true,  'titel' => 'D_FEHLERFOLGE'),
        'AUSFAELLE'   => array('',  'WW_DFELD.AUSFAELLE',    'min' => 0,  'max' => 3,          'analog' => true,  'titel' => 'D_AUSFAELLE'),
        'OK'          => array('',  'WW_MQTT.OK',            'min' => 0,  'max' => 1,          'analog' => false, 'titel' => 'D_OK'),
        'ALTER'       => array('s', 'WW_DFELD.ALTER',        'min' => -1, 'max' => 2147483647, 'analog' => true,  'titel' => 'D_ALTER'),
    );
}

/**
 * Filtert eine Feldtabelle auf das, was dieses Geraet wirklich liefert.
 *
 * Eine Importdatei, die alle Messgroessen anlegt, legt auch die an, die kein
 * Anbieter je fuellt: Home Connect liefert weder Energie noch Wasser,
 * SmartThings keinen Fortschritt und keine Schleuderdrehzahl. Loxone traegt
 * dort DefVal="0" ein - und eine 0 sieht aus wie ein Messwert.
 *
 * Massgeblich ist die letzte ERFOLGREICHE Messung, nicht eine handgepflegte
 * Liste: eine dritte Stelle liefe mit dem Code auseinander. Felder ohne
 * Geraetebezug (OK, ALTER) bleiben immer drin.
 *
 * Hat das Geraet noch NIE geantwortet, wird alles ausgeliefert - dann sagt der
 * Hinweis in der Oberflaeche, die Datei nach dem ersten Abruf erneut zu holen.
 *
 * Rueckgabe: array(gefilterte Tabelle, wie viele Felder weggefallen sind)
 */
function ww_vorlage_felder($tabelle, $nummer)
{
    $geraete = ww_geraete();
    $g = isset($geraete[(string) $nummer]) ? $geraete[(string) $nummer] : null;
    if (!is_array($g)) {
        return array($tabelle, -1);   // -1 = noch nie geantwortet
    }
    $aus = array();
    $weg = 0;
    foreach ($tabelle as $name => $info) {
        $feld = isset($info['feld']) ? $info['feld'] : '';
        if ($feld === '') {
            $aus[$name] = $info;
            continue;
        }
        if (array_key_exists($feld, $g) && $g[$feld] !== null && $g[$feld] !== '') {
            $aus[$name] = $info;
        } else {
            $weg++;
        }
    }
    return array($aus, $weg);
}

/**
 * Die letzten $anzahl Zeilen einer Datei, neueste zuerst.
 *
 * Bis 0.9.0 las die Oberflaeche das Protokoll mit file() vollstaendig ein.
 * Der Hinweis auf den Speicher war berechtigt - der vorgeschlagene Weg ueber
 * exec("tail") ist aber der langsamste der drei. An einer Datei an der
 * Rotationsgrenze gemessen, PHP 7.4 und 8.1:
 *
 *   file() ganz einlesen     rund 0,3 ms   Spitze rund 1,4 MB
 *   exec("tail -n 400")      rund 1,9 ms   Spitze rund  75 kB
 *   rueckwaerts mit fseek    rund 0,05 ms  Spitze rund 125 kB
 *
 * Ein Prozessstart kostet mehr, als das Einlesen je gespart hat.
 */
function ww_log_ende($datei, $anzahl = 400, $block = 8192)
{
    $fp = @fopen($datei, 'rb');
    if ($fp === false) {
        return array();
    }
    fseek($fp, 0, SEEK_END);
    $pos = ftell($fp);
    $puffer = '';
    $zeilen = array();
    while ($pos > 0 && count($zeilen) <= $anzahl) {
        $lese = (int) min($block, $pos);
        $pos -= $lese;
        fseek($fp, $pos, SEEK_SET);
        $puffer = fread($fp, $lese) . $puffer;
        $zeilen = explode("\n", $puffer);
    }
    fclose($fp);
    $zeilen = array_values(array_filter(array_map('rtrim', $zeilen), 'strlen'));
    return array_slice(array_reverse($zeilen), 0, $anzahl);
}

/**
 * Der Name, unter dem ein Baustein in Loxone Config steht.
 *
 * Bis 0.9.8 hiess er WW_1_CMD_NETZ - eindeutig, aber niemand liest das gern.
 * Der SUCHTEXT bleibt unveraendert; es aendert sich nur der Name. Das Praefix
 * bleibt, damit die Bausteine in der Bausteinsuche beieinander stehen.
 *
 * Ist ein Name unbekannt, wird der Rohschluessel genommen - dann faellt beim
 * Durchsehen auf, was fehlt, statt dass ein Baustein namenlos bleibt.
 */
function ww_titel($nummer, $schluessel)
{
    /* Welle Bild 16 (0.9.42, Entwurf Welle 16 ww, E11; Sprachregel 13.10.2026, Regeln/07): die Titel stehen fest
     * deutsch im Code. Bis 0.9.41 kamen sie aus [WW_NAME] der Sprachdatei, und eine englische Oberflaeche legte
     * "WW 1 State" oder "WW 1 Running" an - Baustein-Liste, Bild und Musterprojekt passten dann nicht mehr. Die
     * Werte sind die bisherigen deutschen [WW_NAME]-Texte (im Bauskript gegen die Sprachdatei geprueft); nur die
     * Kommentare der Vorlagen bleiben uebersetzt. Bestehende Projekte behalten ihre Bausteine, denn der Suchtext
     * aendert sich nicht. CMD_START/CMD_STOP: die Impulsbefehle (E3); D_*: die Sammelwerte des Dienstes (E4).
     * Reines ASCII: Umlaute als \u{..}. */
    $namen = array(
        'ZUSTAND' => 'Zustand',
        'LAEUFT' => "L\u{e4}uft",
        'FERTIG' => 'Fertig',
        'VERBUNDEN' => 'Verbunden',
        'TUER' => "T\u{fc}r",
        'FORTSCHR' => 'Fortschritt',
        'RESTMIN' => 'Restzeit',
        'STARTMIN' => 'Startvorwahl',
        'LAUFMIN' => 'Laufzeit',
        'FERNSTART' => 'Fernstart',
        'FERNBED' => 'Fernbedienung',
        'NETZ' => 'Netz',
        'ALTER' => 'Alter',
        'OK' => 'OK',
        'FERTIGUM' => 'Fertig um',
        'ENERGIE' => 'Energie',
        'WASSER' => 'Wasser',
        'TEMP' => 'Temperatur',
        'SCHLEUDER' => 'Schleuderdrehzahl',
        'VOK' => 'OK (Verbrauch)',
        'CMD_PROGRAMM' => 'Programm (Befehl)',
        'CMD_PAUSE' => 'Pause (Befehl)',
        'CMD_NETZ' => 'Ein/Aus (Befehl)',
        'CMD_ABRUF' => 'Sofort abrufen (Befehl)',
        'CMD_START' => 'Start (Befehl)',
        'CMD_STOP' => 'Abbrechen (Befehl)',
        'D_GERAETE' => "Ger\u{e4}te",
        'D_LAEUFT' => "Ger\u{e4}te laufen",
        'D_FERTIG' => "Ger\u{e4}te fertig",
        'D_FEHLERFOLGE' => 'Fehlversuche',
        'D_AUSFAELLE' => 'Anbieter still',
        'D_OK' => 'Dienst OK',
        'D_ALTER' => 'Dienst Alter',
    );
    $t = isset($namen[$schluessel]) ? $namen[$schluessel] : $schluessel;
    // Der Sofortabruf und die Sammelwerte des Dienstes gelten der Anlage, nicht einem Geraet - ohne Nummer.
    return ($schluessel === 'CMD_ABRUF' || strpos($schluessel, 'D_') === 0)
        ? 'WW ' . $t : 'WW ' . (int) $nummer . ' ' . $t;
}

/** Der Name, unter dem der Miniserver diesen LoxBerry erreicht. */
function ww_host()
{
    return isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== ''
        ? preg_replace('/[^A-Za-z0-9\.\-:]/', '', (string) $_SERVER['HTTP_HOST'])
        : (gethostname() ?: 'loxberry');
}

/**
 * Ein Text aus den Sprachdateien, wie er in eine XML-Datei gehoert.
 *
 * Er laeuft gleich durch ww_x() und wuerde dort ein zweites Mal maskiert.
 * Deshalb erst Auszeichnung entfernen und Entitaeten aufloesen - sonst stuende
 * in Loxone Config wortwoertlich 'l&auml;dt' statt 'laedt'.
 */
function ww_klartext($schluessel_oder_text)
{
    return trim(strip_tags(html_entity_decode(
        (string) $schluessel_oder_text, ENT_QUOTES, 'UTF-8')));
}

/** Gemeinsamer Kopftext aller erzeugten Importdateien. */
function ww_vorlage_fussnote($weg)
{
    /* KURZ halten. Am Geraet gemessen (18.08.2026): Loxone Config setzt den
     * Kommentar eines Rahmens als ANZEIGENAME ein - beim virtuellen Eingang
     * genauso wie beim Ausgang. Bei einem Anwender stand deshalb
     * "Erzeugt vom LoxBerry-Plugin Weissware Cloud (...)" als Name eines
     * Bausteins. Ein Dokumentationsfeld, das den Import uebersteht, gibt es
     * nicht; die ausfuehrlichen Hinweise stehen im Reiter "Einbindung in
     * Loxone". Hier nur ein Merkmal, das man als Namen lesen kann. */
    $t = 'vom LoxBerry-Plugin, ' . date('d.m.Y');
    if ($weg === -1) {
        $t .= ' - alle Felder, Geraet hat noch nie geantwortet';
    } elseif ($weg > 0) {
        $t .= ' - ohne ' . $weg . ' nicht gelieferte Felder';
    }
    return $t;
}

/**
 * Vorlage fuer die STATUS-Eingaenge eines Geraets.
 * Rueckgabe: array(dateiname, inhalt)
 */
function ww_vorlage_status($nummer = 1)
{
    $p = ww_paths();
    $nummer = (int) $nummer;
    list($tabelle, $weg) = ww_vorlage_felder(ww_status_felder(), $nummer);
    $cmds = array();
    foreach ($tabelle as $feld => $info) {
        $einheit = ww_klartext($info[0]);
        $cmds[] = array(
            // WW_, nicht AUDI_. Der Rest stammte aus dem Plugin, aus dem die
            // Vorlagenfunktion uebernommen wurde - in Loxone Config standen
            // die Bausteine damit unter fremdem Namen.
            'title'   => ww_titel($nummer, $feld),
            'comment' => ww_klartext(ww_t($info[1])) . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            'check'   => '\i' . $feld . '=\i\v',
            'unit'    => $einheit,
            'min'     => isset($info['min']) ? $info['min'] : 0,
            'max'     => isset($info['max']) ? $info['max'] : 2147483647,
            'analog'  => !empty($info['analog']),
        );
    }
    return array(
        'VI_weissware_geraet' . $nummer . '_status.xml',
        ww_xml_virtual_in_http(array(
            'title'   => 'Weissware ' . $nummer . ' Status',
            'address' => 'http://' . ww_host() . '/plugins/' . $p['plugin']
                       . '/index.php?token=' . ww_token() . '&aktion=status&geraet=' . $nummer,
            'polling' => '60',
            'comment' => ww_vorlage_fussnote($weg),
        ), $cmds),
    );
}

/** Vorlage fuer die VERBRAUCHS-Eingaenge eines Geraets. */
function ww_vorlage_verbrauch($nummer = 1)
{
    $p = ww_paths();
    $nummer = (int) $nummer;
    list($tabelle, $weg) = ww_vorlage_felder(ww_verbrauch_felder(), $nummer);
    $cmds = array();
    foreach ($tabelle as $feld => $info) {
        $einheit = ww_klartext($info[0]);
        /* 'OK' heisst in BEIDEN Zeilen so. Wer Status- und Verbrauchsvorlage
         * einliest, haette sonst zweimal den Eingang WW_1_OK im Projekt und
         * saehe keinem der beiden an, wozu er gehoert. Der Suchtext bleibt
         * derselbe - nur der Baustein heisst anders. */
        $titel = ww_titel($nummer, $feld === 'OK' ? 'VOK' : $feld);
        $cmds[] = array(
            'title'   => $titel,
            'comment' => ww_klartext(ww_t($info[1])) . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            'check'   => '\i' . $feld . '=\i\v',
            'unit'    => $einheit,
            'min'     => isset($info['min']) ? $info['min'] : 0,
            'max'     => isset($info['max']) ? $info['max'] : 2147483647,
            'analog'  => !empty($info['analog']),
        );
    }
    return array(
        'VI_weissware_geraet' . $nummer . '_verbrauch.xml',
        ww_xml_virtual_in_http(array(
            'title'   => 'Weissware ' . $nummer . ' Verbrauch',
            'address' => 'http://' . ww_host() . '/plugins/' . $p['plugin']
                       . '/index.php?token=' . ww_token() . '&aktion=verbrauch&geraet=' . $nummer,
            'polling' => '300',
            'comment' => ww_vorlage_fussnote($weg),
        ), $cmds),
    );
}

/**
 * Vorlage fuer die SAMMELWERTE des Dienstes (Welle Bild 16, 0.9.42, E4) - eine Datei fuer die ganze Anlage,
 * ohne Geraetenummer und ohne Filter (die Werte liefert immer der Endpunkt selbst, nie ein Anbieter).
 * Rueckgabe: array(dateiname, inhalt)
 */
function ww_vorlage_dienst()
{
    $p = ww_paths();
    $cmds = array();
    foreach (ww_dienst_felder() as $feld => $info) {
        $einheit = ww_klartext($info[0]);
        $cmds[] = array(
            'title'   => ww_titel(0, $info['titel']),
            'comment' => ww_klartext(ww_t($info[1])) . ($einheit !== '' ? ' [' . $einheit . ']' : ''),
            'check'   => '\i' . $feld . '=\i\v',
            'unit'    => $einheit,
            'min'     => $info['min'],
            'max'     => $info['max'],
            'analog'  => !empty($info['analog']),
        );
    }
    return array(
        'VI_weissware_dienst.xml',
        ww_xml_virtual_in_http(array(
            'title'   => 'Weissware Dienst',
            'address' => 'http://' . ww_host() . '/plugins/' . $p['plugin']
                       . '/index.php?token=' . ww_token() . '&aktion=dienst',
            'polling' => '60',
            'comment' => ww_vorlage_fussnote(0),
        ), $cmds),
    );
}

/**
 * Die Befehle als virtuelle AUSGAENGE.
 *
 * Drei Ausgaenge je Geraet, jeder mit Ein- UND Ausbefehl, weil das die beiden
 * Flanken derselben Sache sind. Zwei getrennte Ausgaenge fuer "start" und
 * "stop" waeren zwei Bausteine fuer einen Zustand.
 *
 * 'abruf' bekommt einen eigenen Ausgang ohne Ausbefehl: er loest nur aus.
 */
function ww_vorlage_ausgang($nummer = 1)
{
    $p = ww_paths();
    $nummer = (int) $nummer;
    $frage = '/plugins/' . $p['plugin'] . '/index.php?token=' . ww_token() . '&aktion=';
    $ziel = '&geraet=' . $nummer;

    /* Titel ohne '=' - siehe ww_xml_virtual_out(). Und mit dem Zusatz CMD:
     * WW_1_NETZ gibt es bereits als EINGANG (Geraet eingeschaltet ja/nein).
     * Ein Ausgang gleichen Namens waere ein zweiter Baustein, dem man nicht
     * ansieht, ob er misst oder schaltet. */
    $cmds = array(
        array('title' => ww_titel($nummer, 'CMD_PROGRAMM'),
              'comment' => ww_klartext(ww_t('LOX.VA_PROGRAMM')),
              'on'  => $frage . 'start' . $ziel,
              'off' => $frage . 'stop' . $ziel),
        array('title' => ww_titel($nummer, 'CMD_PAUSE'),
              'comment' => ww_klartext(ww_t('LOX.VA_PAUSE')),
              'on'  => $frage . 'pause' . $ziel,
              'off' => $frage . 'fortsetzen' . $ziel),
        array('title' => ww_titel($nummer, 'CMD_NETZ'),
              'comment' => ww_klartext(ww_t('LOX.VA_NETZ')),
              'on'  => $frage . 'ein' . $ziel,
              'off' => $frage . 'aus' . $ziel),
    );
    /* 'abruf' gilt fuer die ganze Anlage, nicht fuer ein Geraet - und der
     * Baustein heisst deshalb ohne Nummer. Er darf nur in EINE der Dateien,
     * sonst hat wer beide importiert den Ausgang WW_ABRUF zweimal im Projekt.
     * Genommen wird die kleinste bekannte Geraetenummer. */
    $ww_erste = ww_geraete();
    $ww_erste = $ww_erste ? (int) min(array_map('intval', array_keys($ww_erste))) : 1;
    if ($nummer === $ww_erste) {
        $cmds[] = array('title' => ww_titel(0, 'CMD_ABRUF'),
                        'comment' => ww_klartext(ww_t('LOX.VA_ABRUF')),
                        'on'  => $frage . 'abruf',
                        'off' => '');
    }
    /* Welle Bild 16 (0.9.42, Entwurf Welle 16 ww, E3): zwei Impulsbefehle, nur mit Einbefehl, hinten angehaengt
     * (bestehende Projekte finden ihre Befehle unveraendert). "Programm (Befehl)" sendet beim Abfallen 'stop':
     * ein Startimpuls aus einer Automatik oder eine App-Taste braeche das eben gestartete Programm wieder ab.
     * Der Endpunkt kann start und stop seit jeher einzeln; es fehlte nur die Vorlage. */
    $cmds[] = array('title' => ww_titel($nummer, 'CMD_START'),
                    'comment' => ww_klartext(ww_t('LOX.VA_START')),
                    'on'  => $frage . 'start' . $ziel,
                    'off' => '');
    $cmds[] = array('title' => ww_titel($nummer, 'CMD_STOP'),
                    'comment' => ww_klartext(ww_t('LOX.VA_STOP')),
                    'on'  => $frage . 'stop' . $ziel,
                    'off' => '');
    return array(
        'VQ_weissware_geraet' . $nummer . '_befehle.xml',
        ww_xml_virtual_out(array(
            'title'   => 'Weissware ' . $nummer . ' Befehle',
            'address' => 'http://' . ww_host(),
            /* KURZ halten. Loxone Config setzt den Kommentar eines virtuellen
             * AUSGANGS als Anzeigenamen ein - am Geraet gemessen am
             * 18.08.2026: dort stand der ganze Satz "Schreibende Befehle
             * muessen im Reiter Einstellungen freigegeben sein ..." als Name
             * des Bausteins. Bei einem virtuellen EINGANG landet derselbe Text
             * dagegen in der Beschreibung, wo er richtig aufgehoben ist.
             * Die ausfuehrliche Erklaerung steht deshalb an den einzelnen
             * Befehlen, nicht am Rahmen. */
            'comment' => ww_klartext(ww_t('LOX.VA_KURZ')),
        ), $cmds),
    );
}

/* Gruppe 44 (0.9.44, E6): ww_vorlage_mqtt() - die MQTT-Importvorlage mit dem VirtualInHttp-Kunstgriff
 * (Scheinadresse http://localhost, PollingTime 604800) - ist gestrichen. Regeln/07 R2_078: nur Bestand. Werte des
 * MQTT-Gateways sind Virtuelle Eingaenge, die das Gateway V2 anlegt; die Namen stehen in der Tabelle im Reiter MQTT
 * (ww_v2_haken()). Bestehende Projekte verlieren nichts: die Eingaenge stehen schon in Loxone. */

/** Waehlt die Vorlage nach Art. Rueckgabe: array(dateiname, inhalt) oder null. */
function ww_vorlage($art = 'status', $nummer = 1)
{
    if ($art === 'verbrauch') { return ww_vorlage_verbrauch($nummer); }
    if ($art === 'ausgang')   { return ww_vorlage_ausgang($nummer); }
    if ($art === 'befehle')   { return ww_vorlage_befehle(); }
    if ($art === 'dienst')    { return ww_vorlage_dienst(); }
    if ($art === 'status')    { return ww_vorlage_status($nummer); }
    return null;
}

/* ==================================================================
 * Sprache (Pflicht: Deutsch und Englisch)
 *
 * Englisch ist die Rueckfallebene, nicht Deutsch: wer eine dritte Sprache
 * eingestellt hat, versteht eher Englisch. Deshalb muss language_en.ini immer
 * vollstaendig sein.
 *
 * Die Funktion setzt kein ww_paths() voraus, damit derselbe Block in jedes
 * Plugin passt. Der Pfad wird zweistufig gesucht:
 *   installiert: <home>/templates/plugins/<ordner>/lang
 *   Archiv:      <pluginwurzel>/templates/lang
 * ================================================================== */

function ww_sprache()
{
    $sprache = 'de';
    if (class_exists('LBSystem', false) && method_exists('LBSystem', 'lblanguage')) {
        $sprache = LBSystem::lblanguage();
    } elseif (getenv('LBLANG')) {
        $sprache = getenv('LBLANG');
    }
    $sprache = strtolower(substr((string) $sprache, 0, 2));
    return in_array($sprache, array('de', 'en'), true) ? $sprache : 'en';
}

/**
 * Text zu einem Schluessel 'ABSCHNITT.SCHLUESSEL'.
 *
 * Ist der Schluessel unbekannt, wird er selbst zurueckgegeben - so faellt beim
 * Durchsehen sofort auf, was fehlt, statt dass die Seite leer bleibt.
 */
function ww_t($schluessel)
{
    static $texte = null;
    if ($texte === null) {
        // Wie in ww_paths() (siehe ww_lbhome(); Faelle B4 und B8 in
        // Pruefung-Weissware-0.9.29/messe_h2.sh).
        $home = ww_lbhome();
        $ordner = basename(dirname(__FILE__));
        /* Ohne Wurzel NUR die eigenen Sprachdateien. Bis 0.9.29 wurde der
         * Installationspfad auch mit leerer Wurzel gebildet und abgefragt -
         * also /templates/plugins/html/lang ab der Laufwerkswurzel; lag dort
         * etwas, zeigte die Oberflaeche fremde Texte (gemessen,
         * Pruefung-Weissware-0.9.30, Fall T1). */
        $pfad = '';
        if ($home !== '' && is_dir($home . '/templates/plugins/' . $ordner . '/lang')) {
            $pfad = $home . '/templates/plugins/' . $ordner . '/lang';
        }
        if ($pfad === '') {
            $pfad = dirname(dirname(dirname(__FILE__))) . '/templates/lang';
        }
        $texte = @parse_ini_file($pfad . '/language_' . ww_sprache() . '.ini', true, INI_SCANNER_RAW);
        if (!is_array($texte)) {
            $texte = array();
        }
        $rueck = @parse_ini_file($pfad . '/language_en.ini', true, INI_SCANNER_RAW);
        if (is_array($rueck)) {
            $texte = array_replace_recursive($rueck, $texte);
        }
        // INI_SCANNER_RAW liefert die Werte samt der Anfuehrungszeichen
        // zurueck, in die sie in der Datei stehen muessen. Die gehoeren nicht
        // in die Ausgabe.
        foreach ($texte as $ab => $paare) {
            if (!is_array($paare)) {
                continue;
            }
            foreach ($paare as $s => $w) {
                $texte[$ab][$s] = trim((string) $w, '"');
            }
        }
    }
    $teile = array_pad(explode('.', $schluessel, 2), 2, '');
    $a = $teile[0];
    $s = $teile[1];
    return isset($texte[$a][$s]) ? $texte[$a][$s] : $schluessel;
}

/* ==================================================================
 * Sprachausgabe (Ansage "Geraet ist fertig")
 *
 * Mechanismus 1:1 uebernommen aus AWM-Abfuhr 1.3.3 (dort seit 1.2.0 mit
 * dem Fix, dass die IP nur verlangt wird, wenn die Vorlage sie benutzt);
 * Kuerzel getauscht, Ansagetext und Ausloeser sind Weissware-eigen:
 * gesprochen wird beim Uebergang eines Geraets auf Stufe "fertig".
 * ================================================================== */

/** Sperre gegen parallele Cron-Laeufe - 1:1 nach fer_sperre (FerienFeiertage). */
function ww_sperre($name = 'ansage')
{
    $p = ww_paths();
    if (!is_dir($p['datadir'])) { @mkdir($p['datadir'], 0775, true); }
    $f = meld_ort($p['datadir'] . '/' . preg_replace('/[^a-z0-9_]/', '', $name) . '.lock');
    $fh = @fopen($f, 'c');
    if ($fh === false) {
        ww_ansage_log('WARNUNG: Sperrdatei ' . $f . ' laesst sich nicht oeffnen - '
              . 'Platz im Verzeichnis und Eigentuemer pruefen.');
        return false;
    }
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        fclose($fh);
        return false;
    }
    return $fh;
}

/** Protokollzeile der Ansage-Strecke. */
function ww_ansage_log($msg)
{
    $p = ww_paths();
    if (!is_dir($p['logdir'])) {
        @mkdir($p['logdir'], 0775, true);
    }
    $ww_al = $p['logdir'] . '/ansage.log';
    /* Kappung nach dem Hausmuster (fer_log, FerienFeiertage): ab 500 kB
     * bleiben die letzten 200 Zeilen stehen. Ohne sie waechst die Datei
     * unbegrenzt - auf einem LoxBerry mit SD-Karte ist das kein
     * Schoenheitsfehler. */
    clearstatcache(true, $ww_al);
    if (is_file($ww_al) && filesize($ww_al) > 512000) {
        $rest = array_slice(file($ww_al, FILE_IGNORE_NEW_LINES) ?: array(), -200);
        @file_put_contents($ww_al, implode("\n", $rest) . "\n");
    }
    @file_put_contents($ww_al,
        '[' . date('Y-m-d H:i:s') . '] ' . $msg . "\n", FILE_APPEND);
}

/* ---------------- Sprachausgabe (seit 0.9.39 in Hausform, Nr. 36 b Stufe 2) ----------------
 *
 * Gesprochen wird ueber die gemeinsame Sprachausgabe (sprachausgabe.php, Abschrift neben dieser Datei):
 * ansage_sprechen() fuer jede Ausgabeart - Loxone Music Server, MusicServer4Home, eigene Vorlage,
 * Original-Audioserver (spricht nicht selbst), Alexa-NG (Ordner alexang) und Google-Lautsprecher ueber
 * Chromecast 4 Lox NG (ab 1.3.15). Das Modul prueft vor jedem Senden, dass Adresse und Vorlage im Heimnetz
 * liegen (Entscheidung Nr. 40, F1), folgt keiner Umleitung, nimmt keinen Proxy und haelt 10 s ein. Das
 * Sprechtoken steht nur im POST-Koerper; vom Text kommt nur die Laenge ins Protokoll (ansage_kurz(), in
 * Zeichen). Das Ergebnis jeder Ansage (Zeit, ok, Kennung - nie Text oder Token) legt das Modul als
 * <art>_letzte.json im Datenordner ab; die Zeile im Reiter Test nennt es. Faellt die Gegenstelle aus,
 * entfaellt die Ansage - kein Wiederholen, kein Wechsel auf einen anderen Lautsprecher.
 *
 * Bis 0.9.38 standen hier eigene Zweige fuer Alexa-NG und Chromecast (die ww_ng-Familie) und eine eigene
 * Musterliste (ww_tts_feld_ok); sie prueften das Heimnetz nicht und sind entfallen.
 */

/** Ausgabearten dieser Linie: alle des Moduls ausser Sonos4Lox (bis 0.9.38 nicht angeboten). 'aus' ist
 *  neu waehlbar; ab Werk bleibt es musicserver (ww_tts()). Weitere Ausgabeziele (Tabelle, 'ziele') seit 0.9.44 mit
 *  Stamm 1.2.1 - ww_mit_zielen() unten; ohne Tabelle wie bisher. */
function ww_ansage_modi()
{
    /* Gruppe 44 (0.9.44, Sprachmodul 1.2.1, E7): aus ansage_modi() abgeleitet statt abgeschrieben - damit kommen
     * sonos4lox und (ab Modul 1.1.4) sonox dazu. Bis 0.9.43 stand hier eine feste Liste ohne Sonos. audioserver
     * bleibt wie bisher waehlbar. */
    $m = function_exists('ansage_modi') ? ansage_modi()
        : array('aus', 'musicserver', 'ms4h', 'audioserver', 'custom', 'alexang', 'cc4lox');
    $aus = array();
    foreach ($m as $x) {
        if ($x === 'sonox' && (!defined('ANSAGE_FASSUNG') || version_compare(ANSAGE_FASSUNG, '1.1.4', '<'))) {
            continue;
        }
        $aus[] = $x;
    }
    return $aus;
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): bietet diese Linie die Tabelle der weiteren Ausgabeziele an? Nur, wenn die
 *  geladene Abschrift sie kann - laden zwei Abschriften im selben Prozess, gilt die zuerst geladene. */
function ww_mit_zielen() {
    return version_compare(ANSAGE_FASSUNG, '1.2.0', '>=') && function_exists('ansage_ziele_html')
        && function_exists('ansage_ziele_pruefen') && function_exists('ansage_testknoepfe_html');
}

/** Welle Mehrfach-Ziele (Sprachmodul 1.2.1): die Schluessel des Ansageblocks, die diese Linie prueft und aus einer
 *  Sicherung annimmt - die des Moduls und, wenn die geladene Abschrift sie kann, die Liste der weiteren Ziele. */
function ww_ansage_schluessel() {
    $s = array_keys(ansage_vorgaben());
    if (ww_mit_zielen()) { $s[] = 'ziele'; }
    return $s;
}

/** Welle Mehrfach-Ziele (0.9.44), X-2: die Felder der Tabelle aus dem POST (name[N], N = 2..9) fuer die Einmalmeldung -
 *  ww_eingaben_sammeln() liest nur flache Zeichenketten. Nur, wenn die geladene Abschrift die Tabelle kann. */
function ww_ziele_x2_werte(array $post)
{
    $w = array();
    if (!ww_mit_zielen()) { return $w; }
    foreach (array('tts_ziel_art', 'tts_ziel_wo', 'tts_ziel_laut', 'tts_ziel_sprache', 'tts_ziel_ein', 'tts_ziel_loeschen') as $n) {
        if (!isset($post[$n]) || !is_array($post[$n])) { continue; }
        foreach ($post[$n] as $i => $v) {
            if (is_string($v) && preg_match('/^[2-9]\z/', (string) $i) && strlen($v) <= 2100 && preg_match('//u', $v)) {
                $w[$n . '[' . $i . ']'] = $v;
            }
        }
    }
    return $w;
}

/** Welle Mehrfach-Ziele (0.9.44), X-2: aus den Eingaben der Einmalmeldung (Schluessel name[N]) wieder das POST der Tabelle
 *  (ziele_post); null, wenn die Tabelle nicht darin steht (die gespeicherten Ziele bleiben sichtbar). */
function ww_ziele_x2_post(array $werte)
{
    $p = array();
    foreach ($werte as $k => $v) {
        if (is_string($v) && preg_match('/^(tts_ziel_[a-z]+)\[([2-9])\]\z/', (string) $k, $m)) { $p[$m[1]][(int) $m[2]] = $v; }
    }
    return isset($p['tts_ziel_art']) ? $p : null;
}

/** Optionen fuer Formular-Baustein und Formular-Lesen. Die POST-Namen des Moduls (tts_<x>,
 *  tts_<art>_token_loeschen) sind seit Ansage-2 auch die dieser Linie. */
function ww_ansage_opt()
{
    return array('modi' => ww_ansage_modi());
}

/** Der Block tts, vervollstaendigt mit den Vorgaben des Moduls - ab Werk musicserver wie bis 0.9.38. */
/* ---------------- Sprachansagen: Regeln aus dem Stamm (0.9.47, Welle S2, Stamm sprachausgabe.php 1.3.2) ----------------
 *
 * Nachtruhe, Sperre und Schalter "Ansagen aus" stehen im Stamm. Ab Werk EIN: ansage_werk_block() in den Vorgaben, also nur fuer einen
 * nie gespeicherten Block; ein gespeicherter bleibt, auch 'aus'. Ein Minutenlauf und ein Dienst sprechen nie selbst: Sie legen den Anlass
 * in <Daten>/ansage_warte.json, ein abgekoppelter Sender (php -r, eigene Sperre) spricht und wartet auf die Lautsprecher.
 */

/** So alt darf ein wartender Anlass werden (nach einem Update oder Hang wird nichts Aufgestautes angesagt). */
if (!defined('WW_ANSAGE_HOECHSTALTER')) { define('WW_ANSAGE_HOECHSTALTER', 600); }

/** Die Regeln: gespeichert und gueltig, sonst aus einer alten Einstellung dieser Linie, sonst die Vorgabe (mit Nachtruhe). */
function ww_ansage_regeln($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $g = '';
    if (!empty($cfg['ansage_regeln'])) {
        $r = ansage_regeln_wert($cfg['ansage_regeln'], $g);
        return $r === null ? ansage_regeln_vorgaben() : $r;
    }
    $r = ansage_regeln_vorgaben();
    /* Bis 0.9.46 hatte die Linie eine eigene Ruhezeit (gleiche Zeiten = keine). Gesetzte Werte gelten weiter, bis der Block gespeichert wird. */
    if (isset($cfg['ansage_ruhe_von'], $cfg['ansage_ruhe_bis']) && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string) $cfg['ansage_ruhe_von']) === 1 && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string) $cfg['ansage_ruhe_bis']) === 1) {
        if ((string) $cfg['ansage_ruhe_von'] === (string) $cfg['ansage_ruhe_bis']) { $r['nachtruhe'] = 0; }
        else { $r['von'] = (string) $cfg['ansage_ruhe_von']; $r['bis'] = (string) $cfg['ansage_ruhe_bis']; }
    }
    $p = ansage_regeln_wert($r, $g);
    return $p === null ? ansage_regeln_vorgaben() : $p;
}

/** Die Warteliste unter einer Dateisperre aendern: $fn(Liste) -> array(neue Liste, Ergebnis). */
function ww_ansage_warte($fn)
{
    $d = ww_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $h = meld_auf($d . '/ansage_warte.json');
    if ($h === null) { return null; }
    $alt = json_decode((string) stream_get_contents($h), true);
    list($neu, $erg) = call_user_func($fn, is_array($alt) ? $alt : array());
    meld_fuellen($h, $neu);
    fclose($h);
    return $erg;
}

/**
 * Anlaesse hinlegen und den Sender starten; wartet auf nichts. $l: Eintraege fuer ansage_regel_sprechen() (schluessel, text, dringend,
 * sperre_min, nur_nach). Die Schale schliesst vor dem exec jede Deskriptor-Nummer ueber 2, sonst erbte der Sender die Sperren des Rufers.
 */
function ww_ansage_legen(array $l, $jetzt = null)
{
    if (!$l) { return 'nichts'; }
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    ww_ansage_warte(function ($alt) use ($l, $jetzt) {
        foreach ($l as $e) { $alt[] = $e + array('zeit' => $jetzt); }
        return array(array_slice($alt, -50), null);
    });
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '' && is_executable(PHP_BINARY) && stripos(basename(PHP_BINARY), 'php') === 0 && stripos(basename(PHP_BINARY), 'fpm') === false) ? PHP_BINARY : 'php';
    $befehl = 'for f in /proc/$$/fd/*; do n=${f##*/}; [ "$n" -gt 2 ] 2>/dev/null && eval "exec $n>&-"; done; '
            . 'exec ' . escapeshellarg($php) . ' -r ' . escapeshellarg('chdir(dirname($argv[1])); $_SERVER["SCRIPT_FILENAME"] = $_SERVER["PHP_SELF"] = $argv[1]; require $argv[1]; ww_ansage_senden();') . ' -- ' . escapeshellarg(__FILE__);
    $aus = array();
    $rc = 1;
    @exec('bash -c ' . escapeshellarg($befehl) . ' </dev/null >/dev/null 2>&1 &', $aus, $rc);
    return $rc === 0 ? 'gestartet' : 'kein_start';
}

/** Das Sprechtoken aus Alexa-NG und Chromecast4lox uebernehmen (Stamm 1.3.1). Schreibt NUR bei einer Aenderung, nennt nie das Token. */
function ww_ansage_token_pflegen($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    list($neu, $her2, $g) = ansage_token_abgleich(ww_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), ww_ansage_k());
    if (!$g) { return false; }
    $cfg = ww_config();
    $cfg['tts'] = $neu;
    $cfg['ansage_token_herkunft'] = $her2;
    if (!ww_config_speichern($cfg)) { return false; }
    ww_ansage_log('Ansage: Sprechtoken uebernommen (' . implode(', ', $g) . ').');
    return true;
}

/** Der Block fuer Testansage und Pruefzeile: uebernommene Token aufgeloest. Nur im Speicher. */
function ww_ansage_vor_ort($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    return ansage_tafel_einreihen(ansage_token_fuer_lauf(ww_tts($cfg), isset($cfg['ansage_token_herkunft']) ? $cfg['ansage_token_herkunft'] : array(), ww_ansage_k()), ww_ansage_regeln($cfg), ww_ansage_k(), true);     // Stamm 1.4.0: die Tafel, wenn sie bereitsteht
}

/** Der Block fuer die Pruefzeile: nur die eingerichteten Ziele; ist keines eingerichtet, sagt die Zeile "aus" statt eines Kreuzes. */
function ww_ansage_pruefblock($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $t = ww_tts($cfg);
    if ($t['mode'] === 'aus') { return $t; }
    list($b) = ansage_ziele_bereit(ww_ansage_vor_ort($cfg), ww_ansage_k());
    if ($b === null) { $t['mode'] = 'aus'; return $t; }
    return $b;
}

/** Die Lage im Reiter Test: Ziele, Nachtruhe, Schalter. Nur im geoeffneten Reiter (der Schalter fragt den Broker). */
function ww_ansage_lage_html($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $k = ww_ansage_k();
    $o = array();
    foreach (ansage_regel_lage(ww_tts($cfg), ww_ansage_regeln($cfg), $k, true) as $z) {
        $o[] = '<div class="sm-hilfe">' . htmlspecialchars((string) $z[1], ENT_QUOTES, 'UTF-8') . '</div>';
    }
    return implode("\n", $o) . "\n";
}

/** Die Felder der Regeln fuer die Einmalmeldung (X-2). */
function ww_ansage_regel_felder(array $anlaesse = array())
{
    return ansage_regeln_x2_felder($anlaesse);
}

/**
 * Im Vorgang sprechen, wo der Rufer das Ergebnis braucht (Antwort an Loxone, Befehl): Regeln aus dem Stamm mit "dringend, ohne Sperre" - es zaehlt nur der Schalter.
 * Schalter gesetzt: stand -1, Kennung SCHALTER. Nichts bereit oder Original-Audioserver: wie bisher ansage_sprechen(), damit die Antwort sagt, was fehlt.
 */
function ww_ansage_direkt($text, array $e = array(), $tts = null)
{
    $conf = ww_config();
    $k = ww_ansage_k();
    $t = $tts === null ? ww_tts($conf) : $tts;
    $a = ansage_regel_sprechen(array($e + array('schluessel' => 'direkt', 'text' => (string) $text, 'dringend' => true, 'sperre_min' => 0)), $t, ww_ansage_regeln($conf), $k);
    if ($a['r'] !== null) { return $a['r']; }
    if ($a['regel'] === 'SCHALTER') {
        return array('stand' => -1, 'kennung' => 'SCHALTER', 'art' => isset($t['mode']) ? (string) $t['mode'] : '-', 'http' => 0, 'zeile' => '', 'zeichen' => 0);
    }
    return ansage_sprechen((string) $text, $t, $k);
}

/**
 * Der Sender: eigene Sperre, nimmt die Warteliste und spricht nach den Regeln. "aus" und "kein Ziel eingerichtet" hinterlassen keine Zeile;
 * ein gescheitertes Ziel genau eine je Aenderung (ab Werk EIN darf kein Protokoll vollaufen). Text und Token stehen nie im Protokoll.
 */
function ww_ansage_senden($jetzt = null, $noch = 20)
{
    $d = ww_paths()['datadir'];
    if (!is_dir($d)) { @mkdir($d, 0775, true); }
    $fh = @fopen(meld_ort($d . '/ansage_senden.lock'), 'c');
    if ($fh === false || !flock($fh, LOCK_EX | LOCK_NB)) { return 'laeuft'; }
    $erg = 'nichts';
    $l = ww_ansage_warte(function ($alt) { return array(array(), $alt); });
    $jetzt = $jetzt === null ? time() : (int) $jetzt;
    $frisch = array();
    foreach (is_array($l) ? $l : array() as $e) {
        if (is_array($e) && isset($e['zeit']) && $jetzt - (int) $e['zeit'] <= WW_ANSAGE_HOECHSTALTER) { $frisch[] = $e; }
    }
    $frisch = meld_ueberholt($frisch);
    if ($frisch) {
        $conf = ww_config();
        ww_ansage_token_pflegen($conf);
        $conf = ww_config();
        ww_meld_senden($frisch, $conf);     // 0.9.62: dieselben Anlaesse an SignalBot (eigene Haken)
        $frisch = ww_meld_nur_ansage($frisch, $conf);     // die Ansage nur mit ihrem eigenen Haken
        $a = ansage_regel_sprechen($frisch, ww_tts($conf), ww_ansage_regeln($conf), ww_ansage_k());
        $erg = $a['regel'] !== '' ? $a['regel'] : 'gesprochen';
        if ($a['r'] !== null) {
            $merk = $d . '/ansage_lage.txt';
            $lage = $a['r']['stand'] === 1 ? 'gesprochen' : ansage_kurz($a['r']);
            if ($a['r']['stand'] === 1 || (string) @file_get_contents($merk) !== $lage) { ww_ansage_log('Ansage: ' . ansage_regel_kurz($a)); }
            @file_put_contents($merk, $lage);
        } elseif (!in_array($a['regel'], array('AUS', 'KEIN_ZIEL', 'KEIN_TEXT'), true)) {     // KEIN_TEXT: alles war nur fuer SignalBot
            ww_ansage_log('Ansage entfaellt: ' . ansage_regel_kurz($a));
        }
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    // was waehrend des Sendens dazukam, traf auf die Sperre
    if ($noch > 0 && ww_ansage_warte(function ($alt) { return array($alt, count($alt)); })) { ww_ansage_senden($jetzt, $noch - 1); }
    return $erg;
}

function ww_tts($cfg = null)
{
    if (!is_array($cfg)) { $cfg = ww_config(); }
    list($t) = ansage_unbekannte_verwerfen(isset($cfg['tts']) && is_array($cfg['tts']) ? $cfg['tts'] : array());
    return ansage_block_oder_aus($t + array('mode' => 'musicserver'), ww_ansage_modi());
}

/** Der Webport dieses LoxBerry: lbwebserverport() des SDK, sonst die general.json (Webserver, WEBSERVER
 *  oder webserver, je mit Port, port oder PORT), sonst 80. Seit 0.9.41 ueber das Modul (1.1.2,
 *  ansage_webport() mit der weiten Form $weit = true, Sprachmodul-2); bis 0.9.40 las die Linie die
 *  general.json selbst, in derselben Reihenfolge. */
function ww_webport()
{
    $p = ww_paths();
    if ($p['home'] === '') {
        return 80;
    }
    return ansage_webport($p['home'] . '/config/system/general.json', true);
}

/** Kontext der gemeinsamen Sprachausgabe: Webport, Kopfzeile, Datenordner fuer <art>_letzte.json (nur wenn
 *  es ihn gibt) und die Texte aus der Sprachdatei. $ua wie bis 0.9.38: der Music Server und die Vorlagen
 *  bekommen 'Mozilla/5.0 (LoxBerry Weissware)', Alexa-NG und Chromecast 'LoxBerry Weissware'. */
function ww_ansage_k($ua = 'LoxBerry Weissware')
{
    $d = ww_paths()['datadir'];
    return array('port' => ww_webport(), 'kopf' => array('User-Agent: ' . $ua),
                 'ordner' => @is_dir($d) ? $d : '',
                 't' => function ($s) { return ww_t($s); },
                 /* Ab Werk ist in dieser Linie der Music Server gewaehlt (ww_tts()). Seit Modul 1.1.2
                  * sagt das Modul es selbst ('werk'); die eigenen Saetze WW_ANSAGE.ART_HINWEIS und
                  * WW_ANSAGE.O_AUS (Entwurf F7) sind seit 0.9.41 gestrichen. */
                 'werk' => 'musicserver',
                 /* Gruppe 44 (Sprachmodul 1.2.1): Sprechfrist 25 s - gesprochen wird aus cron.01min
                  * (bin/ansage.php, eine Minute Abstand) und aus dem Knopf im Reiter Test (Webanfrage);
                  * Modul 1.2.1 wendet sie in jedem Weg an (ansage_frist()). */
                 'frist' => 25);
}

/**
 * Die Zeile "Sprachausgabe" im Reiter Test: array(Stand 1/0/-1, HTML). Alexa-NG bzw. Chromecast 4 Lox NG
 * werden nur gefragt, wenn der Reiter Test die geladene Seite ist (selftest=1, spricht nicht), der Music
 * Server nie (eine Probe dort spraeche). -2 (aus, nicht gefragt) wird ein Hinweis.
 */
function ww_ansage_pruefzeile($offen)
{
    $cfg = ww_config();
    $lage = ansage_block_pruefen(isset($cfg['tts']) && is_array($cfg['tts']) ? $cfg['tts'] : array(), ww_ansage_modi());
    if ($lage['block'] === null) { return array(0, ww_e(ansage_block_zeile($lage, ww_ansage_k()))); }
    list($st, $html) = ansage_pruefzeile(ww_ansage_pruefblock(), (bool) $offen, ww_ansage_k());
    return array($st === -2 ? -1 : $st, $html);
}

/** Die Form eines MQTT-Praefixes: Ebenen aus Buchstaben, Ziffern, _ und -,
 *  getrennt durch je einen Schraegstrich, hoechstens 64 Zeichen (Bauliste O3). */
function ww_praefix_ok($t)
{
    return is_string($t) && strlen($t) <= 64
        && preg_match('#^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*\z#', $t) === 1;
}

/** Die vorgemerkten frueheren Praefixe aus der Konfiguration (Bauliste I6). */
function ww_praefixe_alt($cfg = null)
{
    $cfg = is_array($cfg) ? $cfg : ww_config();
    $aus = array();
    if (isset($cfg['mqtt_topic_alt']) && is_array($cfg['mqtt_topic_alt'])) {
        foreach ($cfg['mqtt_topic_alt'] as $x) {
            if (ww_praefix_ok($x) && !in_array($x, $aus, true)) {
                $aus[] = $x;
            }
        }
    }
    return $aus;
}

/**
 * Eine Ansage ueber die eingestellte Ausgabeart. Rueckgabe: das Ergebnis von ansage_sprechen() - stand
 * (1 gesendet, 0 gescheitert, -1 nichts gesendet ohne Fehler: aus, Original-Audioserver, leerer Text),
 * kennung, art, http, zeile, zeichen; nie Text oder Token. Ins Protokoll (ansage.log) kommt genau eine Zeile.
 */
function ww_say_ergebnis($text)
{
    $tts = ww_ansage_vor_ort();
    $ng = ($tts['mode'] === 'alexang' || $tts['mode'] === 'cc4lox');
    $r = ansage_sprechen((string) $text, $tts, ww_ansage_k($ng ? 'LoxBerry Weissware' : 'Mozilla/5.0 (LoxBerry Weissware)'));
    ww_ansage_log('Ansage: ' . ansage_kurz($r));
    return $r;
}

/**
 * Minutenpruefung (Cron): sprechen, wenn ein Geraet auf "fertig" wechselt.
 *
 * Der letzte gesehene fertig-Stand je Geraet liegt in einer Merkdatei -
 * gesprochen wird nur beim Uebergang auf 1, nie bei jedem Cron-Lauf.
 * Ein unbekannter Vorzustand loest bewusst KEINE Ansage aus: wer nachts
 * hochfaehrt, soll nicht verkuenden, dass die Waschmaschine von gestern
 * fertig ist. Unbekannt ist er beim ersten Lauf, nach einer Pause von
 * mehr als WW_ANSAGE_LUECKE_S (LoxBerry aus, Ansage und Meldung aus) und
 * wenn das Geraet laenger als WW_ANSAGE_ALT_S nichts geliefert hat (Dienst
 * oder Anbieter still, Geraet ausgeschaltet).
 */
if (!defined('WW_ANSAGE_LUECKE_S')) { define('WW_ANSAGE_LUECKE_S', 900); }
if (!defined('WW_ANSAGE_ALT_S')) { define('WW_ANSAGE_ALT_S', 21600); }

/** Ansagetext zu einem Ereignis. */
function ww_ansage_text_zu($ereignis, $name)
{
    $name = trim((string) $name);
    $name = $name === '' ? ww_t('WW_ANSAGE.EIN_GERAET')
                         : preg_replace('/[^\p{L}\p{N} .,:!?\-]/u', ' ', $name);
    if ($ereignis === 'stoerung') {
        return sprintf(ww_t('WW_ANSAGE.T_STOERUNG'), $name);
    }
    if ($ereignis === 'fernstart') {
        return sprintf(ww_t('WW_ANSAGE.T_FERNSTART'), $name);
    }
    return sprintf(ww_t('WW_ANSAGE.T_FERTIG'), $name);
}

function ww_ansage_check()
{
    $cfg = ww_config();
    $merk = ww_paths()['datadir'] . '/ansage_stand.json';
    if (empty($cfg['ansage_ein']) && !ww_meld_aktiv($cfg)) {     // 0.9.62: auch fuer die Meldung an SignalBot
        if (meld_merker_lesen($merk) !== '{"aus":1}') { meld_merker_schreiben($merk, '{"aus":1}'); }
        return;
    }
    /* 0.9.47: Nachtruhe, Sperre und Schalter stehen im Stamm. Nachgeholt wird nur eine Stoerung, die in die Sperre fiel und anhaelt; gesprochen wird in einem eigenen Vorgang. */
    $ww_legen = array();
    clearstatcache();
    $erstlauf = abs(time() - (int) @filemtime(is_file(meld_merker_ersatz($merk)) ? meld_merker_ersatz($merk) : $merk)) > WW_ANSAGE_LUECKE_S;
    $alt = json_decode(meld_merker_lesen($merk), true);
    $bekannt = is_array($alt);     // nicht der erste Lauf: eine Stoerung, die schon besteht, gilt als neu
    $alt = is_array($alt) ? $alt : array();
    if ($erstlauf) {     // nach einer Pause gilt nur noch, welche Stoerung schon gemeldet ist
        $alt = array_filter($alt, function ($k) { return substr($k, -9) === '#stoerung'; }, ARRAY_FILTER_USE_KEY);
    }
    $neu = array();
    $frisch = max(WW_ANSAGE_LUECKE_S, 3 * (int) $cfg['takt_ruhe']);
    $lox = ww_loxone();

    // Je Ereignis: Merkfeld, Haken, und woran der Uebergang haengt.
    $ereignisse = array(
        'fertig'    => array('ansage_ein',       'fertig',         1),
        'stoerung'  => array('ansage_stoerung',  'zustand',        5),
        // Die Freigabe erlischt meist mit dem Programmende. Gesprochen wird
        // beim Uebergang 1 -> 0, also genau umgekehrt zu den anderen beiden.
        'fernstart' => array('ansage_fernstart', 'fernstart_frei', 0),
    );

    foreach (ww_geraete() as $nr => $g) {
        /* Bauliste C4 (02.10.2026): der Merkschluessel ist die dauerhafte
         * Kennung anbieter|id, wie geraet_schluessel() im Dienst. Bis 0.9.36
         * war es anbieter|name: zwei gleichnamige Geraete teilten sich einen
         * Merker, und die Fertigmeldung kam jede Minute neu
         * (weissware_agenten/code Befund 4). Der alte Schluessel gilt bei der
         * Umstellung EINMAL als Vorzustand - die Umstellung spricht nicht. */
        $kennung = (isset($g['anbieter'], $g['id']) && (string) $g['id'] !== '')
            ? $g['anbieter'] . '|' . $g['id'] : (string) $nr;
        $kennung_alt = isset($g['anbieter'], $g['name']) ? $g['anbieter'] . '|' . $g['name'] : null;
        $gesehen = (int) (isset($g['ts']) ? $g['ts'] : (isset($lox['ts']) ? $lox['ts'] : 0));
        // Die alten Werte eines getrennten Geraets traegt der Dienst mit neuem Zeitstempel weiter.
        if (isset($g['verbunden']) && in_array($g['verbunden'], array(0, '0', false), true)) {
            $gesehen = isset($alt[$kennung . '#gesehen']) ? (int) $alt[$kennung . '#gesehen'] : 0;
        }
        $neu[$kennung . '#gesehen'] = $gesehen;
        $alter = time() - $gesehen;
        foreach ($ereignisse as $ereignis => $wie) {
            list($haken, $feld, $ausloeser) = $wie;
            $wert = isset($g[$feld]) ? $g[$feld] : null;
            // Ein unbekannter Wert ist kein Ereignis - und auch kein Gegenteil.
            $ist = ($wert === null || $wert === '') ? null
                 : (((int) $wert === (int) $ausloeser) ? 1 : 0);
            $schluessel = $kennung . '#' . $ereignis;
            if (array_key_exists($schluessel, $alt)) {
                $vorher = $alt[$schluessel];
            } elseif ($kennung_alt !== null && array_key_exists($kennung_alt . '#' . $ereignis, $alt)) {
                $vorher = $alt[$kennung_alt . '#' . $ereignis];
            } else {
                $vorher = null;
            }
            if ($vorher === null && $bekannt && $ereignis === 'stoerung') { $vorher = 0; }
            $will = ww_meld_will($ereignis, $cfg)     // 0.9.62: Ansage (Hauptschalter und Haken) oder Meldung
                || ($ereignis === 'stoerung' && $vorher && !empty($cfg['ansage_ein']) && !empty($cfg['ansage_stoerung'])     // schon angesagt, gerade hoert niemand
                    && ansage_gesprochen('stoerung|' . $kennung, $vorher, ww_tts($cfg), ww_ansage_k()));
            // Ein Wert von vor der Pause ist kein Vorzustand.
            $neu[$schluessel] = ($vorher === null && $alter > $frisch) || $alter > WW_ANSAGE_ALT_S ? null : $ist;
            // Ausgeschaltet gilt eine Stoerung als nicht gemeldet; ein unbekannter oder alter Wert aendert ihren Stand nicht.
            if ($ereignis === 'stoerung') {
                $ist = !$will ? 0 : ($ist === 1 && $alter > $frisch ? null : $ist);
                $neu[$schluessel] = $ist === null ? $vorher : ($ist === 1 ? ($vorher === 0 ? time() : max(1, (int) $vorher)) : 0);     // gestoert seit
            }
            // Nur der echte Uebergang spricht. Ein unbekannter Vorzustand loest bewusst nichts aus.
            $stand = $ist !== 1 || !$will ? 0 : ($vorher === 0 ? 2 : 1);
            // Aus einem unbekannten oder alten Wert folgt nichts; Vorgemerktes bleibt dann vorgemerkt.
            $weg = $ereignis === 'stoerung' && ($stand === 2 || ($ist !== null && $alter <= $frisch))
                 ? ww_meld_nachholen($ereignis . '|' . $kennung, $stand, time()) : '';
            if ($stand === 2 || $weg !== '') {
                $ww_legen[] = array('schluessel' => $ereignis . '|' . $kennung, 'text' => ww_ansage_text_zu($ereignis, isset($g['name']) ? $g['name'] : ''))
                            + ($weg !== '' ? array('weg' => $weg) : array());
            }
        }
    }
    // Ein Geraet, das der Anbieter gerade nicht auffuehrt, behaelt seinen Stoerungsstand.
    $neu += array_filter($alt, function ($k) { return substr($k, -9) === '#stoerung'; }, ARRAY_FILTER_USE_KEY);
    // json_encode liefert bei ungueltigem UTF-8 false - dann lieber die alte
    // Merkdatei stehen lassen als eine leere schreiben (vgl. ww_config_speichern).
    $json = json_encode($neu, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json !== false) {
        meld_merker_schreiben($merk, $json);
    }
    if ($ww_legen) {
        ww_ansage_token_pflegen($cfg);
        ww_ansage_legen($ww_legen);
    }
}


/* Die beiden Stufen der Wertpruefung (Formular, Sicherung, Endpunkt). Das Lesen einer Sicherung macht seit
 * 0.9.55 das gemeinsame Sicherungsmodul (ww_sicherung_beschreibung() unten). */
/**
 * Taugt der Wert ueberhaupt fuer eine Konfigurationsdatei?
 *
 * Erste von zwei Stufen. Hier faellt heraus, was in KEINEN Schluessel passt:
 * Felder, Objekte, Wahrheitswerte, null, ueberlange Zeichenketten und
 * Steuerzeichen. 'tts' ist als einziger Schluessel ein Feld und wird gesondert
 * geprueft.
 */
function ww_wert_taugt($w)
{
    if (is_array($w) || is_object($w) || is_bool($w) || is_null($w)) {
        return false;
    }
    $s = (string) $w;
    if (strlen($s) > 4096) {
        return false;
    }
    return preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $s) !== 1;
}

/**
 * Ist der Wert fuer DIESEN Schluessel zulaessig?
 *
 * Zweite Stufe, mit denselben Mustern und Grenzen wie das Formular in
 * webfrontend/htmlauth/index.php. Bis 0.9.17 prueften beide Knoepfe nur die
 * SCHLUESSELNAMEN; jeder Wert wurde ungeprueft uebernommen. Gemessen unter 7.4
 * und 8.4: eine Sicherung mit takt_ruhe = {"a":1} und aktionstoken als Feld
 * ging ohne eine einzige Beanstandung durch, und aus dem Feld wurde im
 * Endpunkt die Zeichenkette "Array" - ein Token, das jeder kennt.
 */
function ww_wert_pruefen($schluessel, $w)
{
    if ($schluessel === 'meldung') {     // 0.9.62: Block der Meldungen an SignalBot (gemeinsames Modul meldung.php)
        return !meld_block_pruefen($w, ww_meld_anlaesse());
    }
    if ($schluessel === 'schaubild') { return schaubild_block_ok($w); }
    switch ($schluessel) {
        case 'takt_betrieb':
            return preg_match('/^[0-9]+$/', (string) $w) === 1
                   && (int) $w >= 60 && (int) $w <= 3600;
        case 'takt_ruhe':
            return preg_match('/^[0-9]+$/', (string) $w) === 1
                   && (int) $w >= 60 && (int) $w <= 7200;
        case 'wartezeit':
            return preg_match('/^[0-9]+$/', (string) $w) === 1
                   && (int) $w >= 0 && (int) $w <= WW_WARTEN_WEB;
        case 'mitschnitt_bis':
            return preg_match('/^[0-9]+$/', (string) $w) === 1;
        case 'mqtt_ein':
        case 'steuerung_ein':
        case 'hc_ein':
        case 'hc_simulator':
        case 'miele_ein':
        case 'st_ein':
        case 'ansage_ein':
        case 'ansage_stoerung':
        case 'ansage_fernstart':
        case 'befehle_mqtt_ein':
        case 'endpunkt_ein':
        case 'auto_frist_start':
            return (string) $w === '0' || (string) $w === '1';
        case 'auto_geraete':
            return preg_match('/^([1-9][0-9]{0,2}(,[1-9][0-9]{0,2}){0,19})?$/', (string) $w) === 1;
        case 'auto_quelle':
            return in_array((string) $w, array('strompreis', 'speicher'), true);
        case 'auto_von':
            return preg_match('/^[0-9]{1,2}$/', (string) $w) === 1 && (int) $w >= 0 && (int) $w <= 22;
        case 'auto_frist':
            return preg_match('/^[0-9]{1,2}$/', (string) $w) === 1 && (int) $w >= 1 && (int) $w <= 23;
        case 'auto_stunden':
            return preg_match('/^[0-9]{1,2}$/', (string) $w) === 1 && (int) $w >= 1 && (int) $w <= 24;
        case 'auto_soc':
            return preg_match('/^[0-9]{1,3}$/', (string) $w) === 1 && (int) $w >= 1 && (int) $w <= 100;
        case 'ansage_ruhe_von':
        case 'ansage_ruhe_bis':
            return preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', (string) $w) === 1;
        case 'mqtt_topic':
            return ww_praefix_ok((string) $w);
        case 'sprache':
            return preg_match('/^[a-z]{2}-[A-Z]{2}$/', (string) $w) === 1;
        case 'aktionstoken':
            /* Leer heisst "kein Token gesichert" - das entscheidet die
             * Lesefunktion unten (das geltende bleibt). Sonst nur die Form,
             * die ww_token_erzeugen() erzeugt (Bauliste C15/O7, 02.10.2026). */
            return (string) $w === '' || ww_token_form_ok((string) $w);
    }
    return true;
}

/**
 * 0.9.55: Die Schluessel, die eine aeltere Sicherung dieser Linie noch nicht
 * kennen konnte (gemessen an ww_vorgaben() jeder Fassung 0.9.18 bis 0.9.54 und
 * mit Werkzeuge/sicherung_pruefstand.py --alt alle). Fehlen sie in der Datei,
 * behalten sie den geltenden Wert, und die Meldung nennt sie (Regeln/05 Punkt
 * 6). Bis 0.9.54 begann das Zurueckspielen beim geltenden Stand; ein fehlender
 * Schluessel blieb deshalb schon dort stehen, aber ungenannt.
 */
function ww_sicherung_spaete_schluessel()
{
    return array('mqtt_topic_alt', 'befehle_mqtt_ein', 'endpunkt_ein', 'auto_geraete', 'auto_quelle', 'auto_von',
                 'auto_frist', 'auto_stunden', 'auto_soc', 'auto_frist_start', 'ansage_regeln', 'schaubild');
}

/**
 * Ist dieser Wert fuer diesen Schluessel zulaessig? '' = ja, sonst der Satz
 * (fertig maskiert). Dieselbe Pruefung wie bis 0.9.54 in ww_sicherung_lesen():
 * erst die Form (ww_wert_taugt()), dann die Regel des Formulars
 * (ww_wert_pruefen()); die Liste frueherer Praefixe hoechstens 20 Eintraege,
 * jeder in der Form von ww_praefix_ok(). Ein leeres Aktionstoken ist kein
 * Mangel: es heisst "keins gesichert", und das geltende bleibt (Regel 3 des
 * Moduls).
 */
function ww_sicherung_wert_mangel($k, $w)
{
    if ($k === 'mqtt_topic_alt') {
        $ok = is_array($w) && count($w) <= 20 && array_values($w) === $w;
        if ($ok) {
            foreach ($w as $x) {
                if (!ww_praefix_ok($x)) { $ok = false; }
            }
        }
        return $ok ? '' : sprintf(ww_t('EINST.SICH_WERT'), 'mqtt_topic_alt');
    }
    if (!ww_wert_taugt($w) || !ww_wert_pruefen($k, $w)) {
        return sprintf(ww_t('EINST.SICH_WERT'), ww_e((string) $k));
    }
    /* 0.9.62: kein Praefix auf einem gemeinsamen Bereich unter haus/ (Regeln/07) - wie im Formular. */
    if ($k === 'mqtt_topic' && is_string($w) && hb_bereich($w) !== '') {
        return sprintf(ww_t('EINST.SICH_WERT'), ww_e((string) $k)) . ' '
            . ww_e(sprintf(ww_t('HAUSBEREICH.SICH_W'), hb_bereich($w)));
    }
    return '';
}

/**
 * 0.9.55: Die Beschreibung dieser Linie fuer das gemeinsame Sicherungsmodul
 * (Werkzeuge/gemeinsam/sicherung.php, Abschrift sicherung.php neben dieser
 * Datei; Auftrag des Hausherrn 12.11.2026). Lesen, Pruefen und Zurueckspielen
 * macht das Modul. Bis 0.9.54 stand hier eine eigene Schleife
 * (ww_sicherung_lesen()): ein unbekannter Schluessel - oben wie in den Bloecken
 * tts und zugang - wies die ganze Datei ab, eine Datei ohne Kennzeichen oder
 * mit dem eines anderen Plugins wurde gelesen wie eine eigene, und ein leerer
 * Wert, der nicht leer sein darf, wies die Datei ab (gemessen 15.11.2026 an
 * 0.9.54 mit Werkzeuge/sicherung_pruefstand.py --profil ist, Klasse A).
 *
 * Seither: der Kopf traegt _plugin = 'LoxBerry-Plugin-Weissware' (Name des
 * Repositorys; bis 0.9.54 gab es kein Kennzeichen) und _fassung; eine Datei mit
 * fremdem Kennzeichen wird abgewiesen, eine ohne nur dann gelesen, wenn sie
 * eine aeltere eigene Sicherung ist (ww_sicherung_alt_erkennen(), ab 0.9.18);
 * unbekannte Schluessel oben und in den Bloecken werden verworfen und mit
 * Namen gemeldet; ein leerer Wert ueberschreibt keinen bestehenden.
 *
 * Wie bisher: jeder Wert geht durch ww_sicherung_wert_mangel() (dieselbe
 * Positivliste wie das Formular); der Block tts Feld fuer Feld durch
 * ansage_wert_pruefen(), eine Datei mit Sprechtoken wird abgewiesen; der Block
 * ansage_regeln durch ansage_regeln_wert() und in dessen Normalform
 * uebernommen; die Zugangsdaten der Anbieter stehen im Teil "zugang" und gehen
 * nach zugang.json, nicht in die Konfiguration; fehlt das Aktionstoken, wird
 * die Datei abgewiesen; eine halb gueltige Datei aendert nichts, alle
 * Beanstandungen werden gesammelt; der Vermerk ansage_token_herkunft kommt nie
 * aus einer Datei und behaelt seinen geltenden Wert (Modul 1.2.1).
 */
function ww_sicherung_beschreibung()
{
    $p = ww_paths();
    $tts_s = array_merge(ww_ansage_schluessel(), ansage_geheim());
    $tts_knoten = array();
    if (ww_mit_zielen()) {
        $tts_knoten['ziele'] = sicherung_liste(array('art', 'wo', 'laut', 'sprache', 'ein')) + array('fehlt' => 'behalten');
    }
    $schluessel = array(
        'tts' => sicherung_block($tts_s, $tts_knoten) + array(
            'sichern' => 'ansage_sicherung_bereinigen',
            'pruefen' => function ($w, $k = '', $neu = null, $roh = null) {
                /* Bauliste A1: eine Sicherung dieses Plugins traegt nie ein Sprechtoken - traegt die Datei eines,
                 * wird sie abgewiesen. Gemessen am Block der DATEI, denn Regel 3 des Moduls setzt ein leeres Feld
                 * vorher auf den geltenden Wert. */
                $m = array();
                foreach (ansage_sicherung_mangel($roh) as $n) {
                    $m[] = sprintf(ww_t('EINST.SICH_SPRECHTOKEN'), ww_e($n));
                }
                if ($m) { return $m; }
                if (!is_array($w)) { return sprintf(ww_t('EINST.SICH_WERT'), 'tts'); }
                foreach ($w as $f => $wert) {
                    if (in_array((string) $f, ansage_geheim(), true)) { continue; }
                    $g = '';
                    if (ansage_wert_pruefen(array($f => $wert), $g, ww_ansage_modi()) === null) {
                        $m[] = sprintf(ww_t('EINST.SICH_WERT'), ww_e('tts.' . $f));
                    }
                }
                return $m;
            }),
        'ansage_regeln' => sicherung_block(array_keys(ansage_regeln_vorgaben())) + array(
            'pruefen' => function ($w) {
                $g = '';
                return ansage_regeln_wert($w, $g) === null ? sprintf(ww_t('EINST.SICH_WERT'), 'ansage_regeln') : '';
            },
            'wandeln' => function ($w) {
                $g = '';
                return ansage_regeln_wert($w, $g);
            }),
        'meldung' => meld_sicherung_knoten(ww_meld_anlaesse(), ww_meld_k()),     // 0.9.62
        'schaubild' => schaubild_sicherung_knoten(array('t' => 'ww_t')),
        'zugang' => sicherung_block(array('hc_client_id', 'hc_client_secret', 'miele_client_id',
                                          'miele_client_secret', 'st_token')),
    );
    foreach (ww_sicherung_spaete_schluessel() as $s) {
        if (!isset($schluessel[$s])) { $schluessel[$s] = array(); }
        $schluessel[$s]['fehlt'] = 'behalten';
    }
    return array(
        'kennzeichen' => 'LoxBerry-Plugin-Weissware',
        /* Der Kopftext wie bis 0.9.54: ww_sicherung_alt_erkennen() erkennt aeltere Sicherungen an seinem Anfang. */
        'hinweis' => 'Sicherung des Plugins Weissware Cloud. Enthaelt das '
                   . 'Aktionstoken und die Zugangsdaten der Anbieter - wie ein '
                   . 'Passwort behandeln. Die Sprechtoken fuer Alexa-NG und '
                   . 'Chromecast 4 Lox NG sind nicht enthalten; nach dem '
                   . 'Zurueckspielen bleiben die geltenden.',
        /* Die Fassung im Kopf kommt aus der Plugin-Datenbank bzw. plugin.cfg - keine fuenfte Stelle neben den
         * vier, die Werkzeuge/fassung_setzen.py pflegt. */
        'home' => (string) $p['home'], 'ordner' => (string) $p['plugin'],
        'plugin_cfg' => dirname(dirname(__DIR__)) . '/plugin.cfg',
        'vorgaben' => ww_vorgaben(),
        'schluessel' => $schluessel,
        'nie_aus_datei' => array('ansage_token_herkunft'),
        'teile' => array('zugang' => 'ww_sicherung_zugang_teil'),
        'teile_jetzt' => array('zugang' => function () { return ww_json_lesen(ww_paths()['zugang']); }),
        'pruefen' => function ($k, $w) {
            return ww_sicherung_wert_mangel($k, $w);
        },
        'uebersetzer' => 'ww_sicherung_alt_erkennen',
        'vorbereiten' => 'ww_sicherung_vorbereiten',
        'jetzt' => function () { return ww_config(); },
        't' => 'ww_t',
        'e' => 'ww_e',
    );
}

/**
 * 0.9.55: Der Teil "zugang" der Sicherung (die Zugangsdaten der drei Anbieter,
 * gespeichert in zugang.json). Jeder Wert wie bis 0.9.54: Form nach
 * ww_wert_taugt(), hoechstens 512 Zeichen. Rueckgabe array(Werte|null,
 * Beanstandungen). Unbekannte Felder hat das Modul vorher verworfen und
 * genannt, ein leeres Feld traegt dort schon den geltenden Wert.
 */
function ww_sicherung_zugang_teil($w, $jetzt = null)
{
    if (!is_array($w)) {
        return array(null, array(sprintf(ww_t('EINST.SICH_WERT'), 'zugang')));
    }
    $m = array();
    $z = array();
    foreach ($w as $zk => $zw) {
        if (!ww_wert_taugt($zw) || strlen((string) $zw) > 512) {
            $m[] = sprintf(ww_t('EINST.SICH_WERT'), ww_e('zugang.' . $zk));
            continue;
        }
        $z[(string) $zk] = (string) $zw;
    }
    return $m ? array(null, $m) : array($z, array());
}

/**
 * 0.9.55: Eine Sicherung dieser Linie aus der Zeit vor dem Kennzeichen _plugin
 * (0.9.18 bis 0.9.54) traegt den lesbaren Kopf _hinweis, den nur der
 * Sichern-Knopf dieser Linie schreibt, fest im Code und in jeder Sprache gleich.
 * Gemessen 15.11.2026 an allen Fassungen 0.9.15 bis 0.9.54 (Ordner und
 * Archive): ab 0.9.18 ein einziger Wortlaut, er beginnt mit "Sicherung des
 * Plugins Weissware Cloud. Enthaelt das". Daran wird sie erkannt. 0.9.15 bis
 * 0.9.17 schrieben keinen Kopf; eine solche Datei ist nicht sicher von einer
 * fremden zu unterscheiden und wird abgewiesen (Entscheidung des Hausherrn
 * 12.11.2026). Rueckgabe: die Daten oder null.
 */
function ww_sicherung_alt_erkennen($d)
{
    return (is_array($d) && isset($d['_hinweis']) && is_string($d['_hinweis'])
            && strpos($d['_hinweis'], 'Sicherung des Plugins Weissware Cloud. Enthaelt das') === 0)
        ? $d : null;
}

/**
 * Die Sicherung, die "Einstellungen sichern" ausgibt: der lesbare Kopf
 * (_hinweis, _plugin, _fassung, _stand, bei Bedarf _warnung), alle Schluessel
 * der Vorgaben aus der geltenden Konfiguration und der Teil "zugang" aus
 * zugang.json, gebaut vom gemeinsamen Sicherungsmodul (sicherung_bauen()).
 *
 * Zweck der beiden Knoepfe ist der UMZUG auf einen zweiten LoxBerry. Deshalb
 * gehoeren Aktionstoken und Zugangsdaten hinein; die Sprechtoken nicht (Bauliste
 * A1), der Vermerk ansage_token_herkunft auch nicht, der Formulartoken nicht.
 * X-3 wie bisher: wuerde das eigene Zurueckspielen die Datei abweisen, nennt
 * _warnung die Namen, nie Werte; geliefert wird sie trotzdem.
 */
function ww_sicherung_bauen()
{
    $cfg = ww_config();
    $cfg['tts'] = ww_tts($cfg);
    return sicherung_bauen(ww_sicherung_beschreibung(), $cfg,
                           array('zugang' => ww_json_lesen(ww_paths()['zugang'])));
}

/**
 * Welche Schluessel der eigenen Sicherung wuerden beim Zurueckspielen
 * abgewiesen? Nur die NAMEN (X-3, Bauliste O6). Seit 0.9.55 dieselbe Pruefung
 * wie beim Zurueckspielen ueber das Modul (sicherung_selbstpruefung()) an genau
 * der Datei, die "Einstellungen sichern" liefert.
 */
function ww_sicherung_warnung()
{
    $daten = ww_sicherung_bauen();
    unset($daten['_warnung']);
    return sicherung_selbstpruefung(ww_sicherung_beschreibung(), $daten, ww_config());
}

/**
 * 0.9.55: Vor dem Speichern (Rueckruf 'vorbereiten' des Moduls). Der Block tts
 * wird wie bis 0.9.54 gebildet: was die Datei nicht traegt, kommt aus dem
 * Werksblock (ohne dessen Ziele - die erbt keine Datei, 0.9.47), und die
 * geltenden Sprechtoken bleiben (die Sicherung traegt keine). Fehlt die Liste
 * der weiteren Ziele, hat das Modul vorher die geltende eingesetzt und nennt
 * sie (tts.ziele).
 */
function ww_sicherung_vorbereiten($neu, $jetzt, $r)
{
    if (isset($neu['tts']) && is_array($neu['tts'])) {
        $werk = ww_vorgaben();
        $werk = is_array($werk['tts']) ? $werk['tts'] : array();
        $neu['tts'] = array_merge(array_diff_key($werk, array('ziele' => 1)), $neu['tts']);
        $neu['tts'] = ansage_sicherung_tokens_behalten($neu['tts'], ww_tts(is_array($jetzt) ? $jetzt : array()));
    }
    return $neu;
}

/**
 * 0.9.55: Nach dem Zurueckspielen: Zugangsdaten schreiben, Dienst nachziehen
 * und SAGEN, was geschah (Regeln/05). Rueckgabe array(Hinweise, Fehler),
 * fertig maskiert.
 *  - Ein leeres Aktionstoken in der Datei liess das geltende stehen (Regel 3
 *    des Moduls); der Satz dazu wie bis 0.9.54 (Bauliste O7).
 *  - Der Dienst liest die Konfiguration bei jedem Takt; laeuft er, wird er mit
 *    den neuen Einstellungen neu gestartet, sonst bleibt er aus.
 */
function ww_sicherung_nachziehen($neu, $jetzt, $r)
{
    $hinweise = array();
    if (in_array('aktionstoken', $r['leer_behalten'], true)) {
        $hinweise[] = ww_t('EINST.SICH_TOKEN_LEER');
    }
    if (ww_dienst_pid() > 0) {
        list($ok, ) = ww_dienst('restart');
        $hinweise[] = $ok ? ww_t('EINST.SICH_DIENST_NEU') : ww_t('EINST.SICH_DIENST_FEHL');
    } else {
        $hinweise[] = ww_t('EINST.SICH_DIENST_AUS');
    }
    return $hinweise;
}

/* ==================================================================
 * EINMALMELDUNG (PRG, Bauliste O1, 02.10.2026)
 *
 * Bis 0.9.36 antwortete jeder POST mit 200 und der fertigen Seite: F5
 * wuerfelte "Neues Token" erneut, startete den Dienst erneut, sprach die
 * Testansage erneut und schickte die Schaltbefehle des Reiters Test erneut an
 * das Hausgeraet (weissware_agenten/oberflaeche Befund 1). Jetzt endet jeder
 * POST mit 303; das Ergebnis reist in data/plugins/<ordner>/einmalmeldung.json
 * (0600, Rechte vor Inhalt, hoechstens 120 s alt, NUR beim GET gelesen und
 * dabei geloescht - Regeln/04). Downloads liefern weiter unmittelbar ihre Datei.
 * ================================================================== */
function ww_einmal_schreiben(array $daten)
{
    $p = ww_paths();
    if (!is_dir($p['datadir']) && !@mkdir($p['datadir'], 0775, true) && !is_dir($p['datadir'])) {
        return false;
    }
    $daten['ts'] = time();
    $json = json_encode($daten, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    return ww_datei_geheim_schreiben($p['datadir'] . '/einmalmeldung.json', $json);
}

/** Die Einmalmeldung lesen und loeschen - leer, wenn keine da oder zu alt. */
function ww_einmal_lesen()
{
    $f = ww_paths()['datadir'] . '/einmalmeldung.json';
    if (!is_file($f)) {
        return array();
    }
    $d = ww_json_lesen($f);
    @unlink($f);
    $alter = isset($d['ts']) ? time() - (int) $d['ts'] : 9999;
    return ($alter >= -5 && $alter <= 120) ? $d : array();
}


/* ==================================================================
 * WACHPOSTEN GEGEN FREMDE FORMULARE
 * ==================================================================
 *
 * htmlauth/ schuetzt gegen den UNANGEMELDETEN Aufruf. Es schuetzt nicht
 * dagegen, dass der Browser eines angemeldeten Bedieners ein Formular
 * abschickt, das auf einer fremden Seite steht - die Anmeldung schickt er
 * automatisch mit.
 *
 * Gemessen an Schwesterlinien (Skoda Connect 0.9.12, Midea 4.2.12, beide
 * am 27.08.2026): ein einziger fremder POST genuegte, um das Aktionstoken
 * neu zu wuerfeln. Danach beantwortet der Endpunkt jeden Virtuellen Eingang
 * mit 403 - und ein Virtueller Eingang wertet die Antwort NICHT aus. Der
 * Ausfall bleibt still.
 *
 * Der leere Fall wird eigens abgefangen: hash_equals('', '') ist in PHP
 * TRUE. Wer das Feld nicht vor dem Vergleich auf leer prueft, hat einen
 * Posten gebaut, den jeder passiert, der das Feld leer laesst.
 *
 * Das Merkmal wird aus $_POST und $_GET gelesen, nie aus $_REQUEST:
 * $_REQUEST enthaelt je nach variables_order auch Cookies.
 * ================================================================== */

function ww_merkwort()
{
    static $wort = null;
    if ($wort !== null) {
        return $wort;
    }
    $pfade = ww_paths();
    $verz  = isset($pfade['datadir']) ? $pfade['datadir'] : '';
    if ($verz === '') {
        return '';
    }
    $datei = $verz . '/formmerkwort';
    if (is_readable($datei)) {
        $roh = trim((string) @file_get_contents($datei));
        if (preg_match('/^[0-9a-f]{32,64}$/', $roh)) {
            $wort = $roh;
            return $wort;
        }
    }
    if (function_exists('random_bytes')) {
        $neu = bin2hex(random_bytes(24));
    } else {
        $neu = substr(hash('sha256', uniqid((string) mt_rand(), true) . microtime(true)), 0, 48);
    }
    if (!is_dir($verz)) {
        @mkdir($verz, 0775, true);
    }
    /* Rechte VOR dem Inhalt (ww_datei_geheim_schreiben(), Bauliste C12):
     * bis 0.9.36 stand der Kommentar hier, der Code schrieb aber erst den
     * Inhalt und setzte die Rechte danach. */
    ww_datei_geheim_schreiben($datei, $neu);
    $wort = $neu;
    return $wort;
}

function ww_formtoken()
{
    $grund = ww_merkwort();
    return $grund === '' ? '' : hash_hmac('sha256', 'formular-v1', $grund);
}

/* Das versteckte Feld. Bewusst OHNE den Escape-Helfer des Plugins: der
 * steht bei einigen Linien in index.php und waere von hier aus nicht da.
 * Der Wert ist hexadezimal. */
function ww_fmt()
{
    return '<input data-role="none" type="hidden" name="fmt" value="'
         . htmlspecialchars(ww_formtoken(), ENT_QUOTES, 'UTF-8') . '">';
}

/** Rueckgabe: '' wenn die Anfrage durchgelassen wird, sonst der Grund. */
function ww_wachposten()
{
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return '';
    }
    $soll = ww_formtoken();
    $ist = isset($_POST['fmt']) ? $_POST['fmt']
         : (isset($_GET['fmt']) ? $_GET['fmt'] : null);
    if (!is_string($ist) || $ist === '' || $soll === '') {
        return ww_t('WACHE.FEHLT');
    }
    if (!hash_equals($soll, $ist)) {
        return ww_t('WACHE.FALSCH');
    }
    return '';
}

/* ==================================================================
 * Gruppe 44 (0.9.44): Hausform - Gateway V2, Befehlsbruecke 1.0.2,
 * endpunkt_ein, Startlogik (Anzeige), Healthcheck. Bauvorschrift
 * Pruefung-Durchgang-2026-09-29/wz_bild/GRUPPE44_BAUVORSCHRIFT.md,
 * Vorlage BYD Autos 0.9.29 (by_v2_*, by_befehl_annehmen(), by_bruecke_*)
 * und MGiSmart 1.1.28.
 * ================================================================== */

/** Ist ein Anbieter eingeschaltet? Ohne ihn gibt es keine Werte - "noch nicht eingerichtet". */
function ww_eingerichtet($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    return !empty($cfg['hc_ein']) || !empty($cfg['miele_ein']) || !empty($cfg['st_ein']);
}

/* ---------------- G1: MQTT-Gateway V2 ---------------- */

/** Der Name, den das MQTT-Gateway vergibt: '/', '%' und Leerzeichen werden '_' (Regeln/07 :69). Rein. */
function ww_gateway_name($thema)
{
    return str_replace(array('/', '%', ' '), '_', (string) $thema);
}

/** Die Geraetenummern fuer die Hakenliste: aus dem Abbild, ohne Abbild Geraet 1. */
function ww_v2_geraetenummern()
{
    $n = array();
    foreach (array_keys(ww_geraete()) as $k) {
        if (preg_match('/^[0-9]{1,3}$/', (string) $k) && (int) $k >= 1) {
            $n[] = (int) $k;
        }
    }
    sort($n);
    return $n ? array_values(array_unique($n)) : array(1);
}

/** Textthemen und Zeitstempel: nicht in der Hakenliste (das Musterprojekt hat keinen Texteingang; ts wechselt je Lauf). */
function ww_v2_ohne()
{
    return array('ts', 'geraetN/ts', 'geraetN/name', 'geraetN/anbieter', 'geraetN/zustand_text',
                 'geraetN/programm_text', 'geraetN/gewaehlt_text');
}

/**
 * Namenstabelle und V2-Hakenliste - EINE Quelle fuer Reiter MQTT, Reiter Test, Healthcheck und Messskript (G1).
 * Die Themen kommen aus der RETAIN-Tabelle in bin/weissware.py (ww_py_retain(), dieselbe Tabelle, nach der der
 * Dienst sendet) - keine zweite Liste. Noncached genau: ok, zaehler, geraetN/ok und status/befehle (Lebenszeichen
 * der Bruecke). Rueckgabe Liste von array(thema, name, noncached, bez); leer -> "nicht feststellbar".
 * $themen nur fuer Proben (sonst ww_py_retain()).
 */
function ww_v2_haken($cfg = null, $themen = null, $nummern = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    $pf = trim((string) (isset($cfg['mqtt_topic']) ? $cfg['mqtt_topic'] : ''), '/ ');
    if ($pf === '') {
        $pf = 'weissware';
    }
    if ($themen === null) {
        $py = ww_py_retain();
        $themen = is_array($py) ? array_keys($py) : array();
    }
    if (!$themen) {
        return array();
    }
    $bez = ww_mqtt_themen();
    $b = function ($k) use ($bez) {
        return isset($bez[$k]) ? (string) $bez[$k] : '';
    };
    $ohne = ww_v2_ohne();
    $aus = array();
    $je = array();
    foreach ($themen as $th) {
        $th = (string) $th;
        if (in_array($th, $ohne, true)) {
            continue;
        }
        if (strpos($th, 'geraetN/') === 0) {
            $je[] = $th;
            continue;
        }
        $t = $pf . '/' . $th;
        $aus[] = array('thema' => $t, 'name' => ww_gateway_name($t),
                       'noncached' => in_array($th, array('ok', 'zaehler'), true), 'bez' => $b($th));
    }
    if (!$je) {
        return array();
    }
    foreach (($nummern === null ? ww_v2_geraetenummern() : $nummern) as $nr) {
        foreach ($je as $th) {
            $t = $pf . '/geraet' . (int) $nr . '/' . substr($th, strlen('geraetN/'));
            $aus[] = array('thema' => $t, 'name' => ww_gateway_name($t), 'noncached' => $th === 'geraetN/ok',
                           'bez' => $b($th));
        }
    }
    $t = $pf . '/status/befehle';
    $aus[] = array('thema' => $t, 'name' => ww_gateway_name($t), 'noncached' => true, 'bez' => 'BEFEHL.STATUS_BEFEHLE');
    return $aus;
}

/** Die angehakten Themen des MQTT-Gateways V2 (gesund.php): Thema => Noncached, null = nicht lesbar. */
function ww_v2_abos($daten)
{
    return gesund_abos($daten);
}

/** Soll gegen Ist (gesund.php): array(1|0, fehlt, noncached_fehlt, noncached_zu_viel, angehakt, soll). */
function ww_v2_haken_abgleich(array $soll, array $abo)
{
    return gesund_haken_abgleich($soll, $abo);
}

/**
 * Pruefzeile "Gateway V2: alle Datenpunkte angehakt?" (einheitliche Pruefzeile, Nachtwelle 29.10.):
 * array(1|0|2, Text) - 2 = grau (nicht feststellbar, Gateway V1, noch nicht eingerichtet). Liest nur.
 * Die Argumente nach $cfg nur fuer Proben; sonst aus weissware.py, general.json und subscriptions.json.
 */
function ww_v2_haken_lage($cfg = null, $soll = null, $abo = false, $fassung = null, $eingerichtet = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    if ($fassung === null) {
        $m = ww_mqtt_zustand();
        $fassung = !empty($m['gefunden']) ? (int) $m['fassung'] : 0;
    }
    if ((int) $fassung <= 0) {
        return array(2, ww_t('PRUEF.V2_UNKLAR'));
    }
    if ((int) $fassung < 2) {
        return array(2, ww_t('PRUEF.V2_V1'));
    }
    if ($soll === null) {
        $soll = ww_v2_haken($cfg);
    }
    if (!$soll) {
        return array(2, ww_t('PRUEF.V2_LEER'));
    }
    if ($eingerichtet === null) {
        $eingerichtet = ww_eingerichtet($cfg);
    }
    if (!$eingerichtet) {
        return array(2, ww_t('PRUEF.V2_NICHT_EINGERICHTET'));
    }
    if ($abo === false) {
        $p = ww_paths();
        $f = $p['home'] !== '' ? $p['home'] . '/config/system/subscriptions.json' : '';
        $abo = ($f !== '' && is_file($f)) ? ww_v2_abos(json_decode((string) @file_get_contents($f), true)) : null;
    }
    if ($abo === null) {
        return array(2, ww_t('PRUEF.V2_UNKLAR'));
    }
    list($ok, $fehlt, $nc_fehlt, $nc_zuviel, $da, $zahl) = ww_v2_haken_abgleich($soll, $abo);
    $txt = sprintf(ww_t('PRUEF.V2_ZAHL'), $da, $zahl);
    if ($fehlt) {
        $txt .= ' ' . sprintf(ww_t('PRUEF.V2_FEHLT'), implode(', ', array_slice($fehlt, 0, 12))
            . (count($fehlt) > 12 ? ' ...' : ''));
    }
    if ($nc_fehlt) {
        $txt .= ' ' . gesund_t('HAKEN_NC', gesund_aufzaehlung($nc_fehlt));
    }
    if ($nc_zuviel) {
        $txt .= ' ' . gesund_t('HAKEN_NC_ZUVIEL', gesund_aufzaehlung($nc_zuviel));
    }
    return array($ok, $txt);
}

/* ---------------- G2: eine Annahmefunktion fuer HTTP und MQTT ---------------- */

/** Die schaltenden Aktionen des Endpunkts (dieselbe Liste wie $ww_schaltend in index.php). */
function ww_schaltende()
{
    return array('start', 'stop', 'pause', 'fortsetzen', 'ein', 'aus', 'abruf');
}

/**
 * Einen schaltenden Befehl annehmen - DIESELBE Funktion fuer den HTTP-Endpunkt und die Befehlsbruecke
 * (Regeln/07 Abschnitt 3a). Reihenfolge wie der Endpunkt bis 0.9.43 (dort inline): Aktion bekannt -> Muster der
 * Zusatzwerte -> Geraet angegeben (ausser abruf) -> Steuerung (ausser abruf) -> nur MQTT: Geraet im Abbild
 * (GERAET_UNBEKANNT) und bei start die Fernstart-Freigabe (FERNSTART_FEHLT) - der HTTP-Weg bekommt beides als
 * Absage des Dienstes in der Wartezeit, MQTT wartet nie und saehe sie nicht -> Dienst laeuft -> Einreihen. HTTP wartet
 * wie bisher (wartezeit, Antwortzeile byte-gleich); MQTT wartet nie (Quittung "uebergeben"). Die 60-s-Sollwertbremse
 * (ein/aus, X-7) und die Fernstart-Pruefung des Dienstes gelten fuer beide Wege (eine Warteschlange).
 * $geraet: '' = nicht angegeben. Rueckgabe array('ok' => 0|1|2, 'grund', 'http', 'zeilen' => Zeilen der
 * Endpunktantwort, 'art' => abgewiesen|gesetzt|unveraendert).
 */
function ww_befehl_annehmen($aktion, array $param, $geraet, $quelle)
{
    $mqtt = ($quelle === 'mqtt');
    $aktion = is_string($aktion) ? $aktion : '';
    $raus = function ($grund, $http, $zeile, $zusatz = '') {
        return array('ok' => 0, 'grund' => $grund, 'http' => $http,
                     'zeilen' => $zusatz === '' ? array($zeile) : array($zeile, $zusatz), 'art' => 'abgewiesen');
    };
    if (!in_array($aktion, ww_schaltende(), true)) {
        return $raus('UNBEKANNTE_AKTION', 400, 'FEHLER;OK=0;GRUND=UNBEKANNTE_AKTION');
    }
    $geraet = is_string($geraet) || is_int($geraet) ? (string) $geraet : '';
    $programm = isset($param['programm']) && is_string($param['programm']) ? $param['programm'] : '';
    if (($geraet !== '' && !preg_match('/^[A-Za-z0-9](?!.*\.\.)[A-Za-z0-9._-]{0,63}$/', $geraet))
        || ($programm !== '' && !preg_match('/^[A-Za-z0-9](?!.*\.\.)[A-Za-z0-9._-]{0,79}$/', $programm))) {
        return $raus('PARAMETER', 400, 'FEHLER;OK=0;GRUND=PARAMETER');
    }
    $cfg = ww_config(false);
    if ($aktion !== 'abruf' && $geraet === '') {
        return $raus('GERAET_FEHLT', 400, 'SET;OK=0;GRUND=GERAET_FEHLT',
                     'Schaltende Befehle brauchen geraet=<Nummer oder Kennung>.');
    }
    if ($aktion !== 'abruf' && empty($cfg['steuerung_ein'])) {
        return $raus('STEUERUNG_AUS', 403, 'SET;OK=0;GRUND=STEUERUNG_AUS',
                     "Schreibende Befehle sind gesperrt. Reiter Einstellungen, Haken 'Schreibende Befehle zulassen'.");
    }
    if ($mqtt && $aktion !== 'abruf') {
        $g = null;
        foreach (ww_geraete() as $nr => $x) {
            if ((string) $nr === $geraet) {
                $g = $x;
                break;
            }
        }
        if ($g === null) {
            return $raus('GERAET_UNBEKANNT', 404, 'SET;OK=0;GRUND=GERAET_UNBEKANNT');
        }
        if ($aktion === 'start' && isset($g['fernstart_frei']) && $g['fernstart_frei'] !== null
            && (int) $g['fernstart_frei'] === 0) {
            return $raus('FERNSTART_FEHLT', 409, 'SET;OK=0;GRUND=FERNSTART_FEHLT');
        }
    }
    if (ww_dienst_pid() === 0) {
        return $raus('DIENST_LAEUFT_NICHT', 503, 'SET;OK=0;GRUND=DIENST_LAEUFT_NICHT',
                     "Der Abrufdienst laeuft nicht. Reiter Einstellungen, Knopf 'Dienst starten'.");
    }
    $befehl = array('aktion' => $aktion, 'geraet' => $geraet === '' ? '1' : $geraet);
    if ($aktion === 'start' && $programm !== '') {
        $befehl['programm'] = $programm;
    }
    if ($mqtt) {
        $b = $befehl;
        $b['quelle'] = 'mqtt';
        $antw = ww_befehl_absetzen($b, 0);
        if ((int) $antw[0] === 0) {
            return $raus('NICHT_EINGEREIHT', 503, 'SET;OK=0;GRUND=NICHT_EINGEREIHT');
        }
        return array('ok' => 1, 'grund' => '', 'http' => 200, 'zeilen' => array('SET;OK=1;AKTION=' . $aktion),
                     'art' => 'gesetzt');
    }
    $antw = ww_befehl_absetzen($befehl);
    list($erg, $meldung) = $antw;
    return array('ok' => (int) $erg, 'grund' => (int) $erg === 0 ? 'ABGELEHNT' : '',
                 'http' => (int) $erg === 0 ? 500 : 200,
                 'zeilen' => array(sprintf('SET;OK=%d;AKTION=%s;UNVERAENDERT=%d;MELDUNG=%s', $erg, $aktion,
                     !empty($antw[2]) ? 1 : 0, str_replace(array("\r", "\n", ';'), ' ', $meldung))),
                 'art' => !empty($antw[2]) ? 'unveraendert' : 'gesetzt');
}

/** Quittung fuer die Bruecke: array(true, '') bei ok >= 1, sonst array(false, Grund). */
function ww_befehl_quittung($erg)
{
    if (is_array($erg) && isset($erg['ok']) && (int) $erg['ok'] >= 1) {
        return array(true, '');
    }
    return array(false, (is_array($erg) && isset($erg['grund']) && $erg['grund'] !== '') ? (string) $erg['grund'] : 'FEHLER');
}

/* ---------------- G2: Befehlsbruecke fuer die Oberflaeche (Abschrift by_bruecke_*) ---------------- */

/** Die Bruecke als Bibliothek laden (BB_NUR_LADEN). Rueckgabe true, wenn bb_waechter() danach da ist. */
function ww_bruecke_laden()
{
    if (function_exists('bb_waechter')) {
        return true;
    }
    $p = ww_paths();
    $kand = array();
    if ($p['home'] !== '') {
        $kand[] = $p['home'] . '/bin/plugins/' . $p['plugin'] . '/befehlsbruecke.php';
    }
    $kand[] = dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    foreach ($kand as $k) {
        if (is_file($k)) {
            if (!defined('BB_NUR_LADEN')) {
                define('BB_NUR_LADEN', true);
            }
            require_once $k;
            return function_exists('bb_waechter');
        }
    }
    return false;
}

/** Die Befehlsliste der Bruecke (bb_liste()). array(Liste oder null, Fehlertext). */
function ww_bruecke_liste()
{
    if (!ww_bruecke_laden()) {
        return array(null, ww_t('BEFEHL.T_NICHT_DA'));
    }
    list($z, $fehler) = bb_zuordnung_laden();
    if ($z === null) {
        return array(null, $fehler);
    }
    $GLOBALS['bb_zuordnung'] = $z;
    list($fehl) = bb_zuordnung_pruefen($z);
    if ($fehl) {
        return array(null, $fehl[0]);
    }
    return array(bb_liste($z, bb_einstellungen($z)), '');
}

/** Nach dem Speichern im Reiter MQTT: start (Haken an) bzw. stop. array(rc|null, start|stop|'', Ausgabe). */
function ww_bruecke_schalten($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    if (!ww_bruecke_laden()) {
        return array(1, '', ww_t('BEFEHL.T_NICHT_DA'));
    }
    $p = bb_pfade();
    if (!$p) {
        return array(1, '', 'keine LoxBerry-Installation erkannt');
    }
    if (!empty($cfg['befehle_mqtt_ein'])) {
        list($rc, $aus) = bb_sh($p, 'start');
        return array($rc, 'start', $aus);
    }
    if (!bb_dienste()) {
        return array(null, '', '');
    }
    list($rc, $aus) = bb_sh($p, 'stop');
    return array($rc, 'stop', $aus);
}

/** Lage der Bruecke (Reiter Test, Reiter MQTT): array(true|false|null, Text); null = aus (Haken). */
function ww_bruecke_lage()
{
    if (!ww_bruecke_laden()) {
        return array(false, ww_t('BEFEHL.T_NICHT_DA'));
    }
    list($soll, $grund) = bb_soll_ermitteln();
    if ($soll === 1) {
        return array(null, ww_t('BEFEHL.T_AUS'));
    }
    if ($soll !== 0) {
        return array(false, sprintf(ww_t('BEFEHL.T_DEFEKT'), $grund));
    }
    $zu = bb_zustand_lesen();
    $pids = bb_dienste();
    $alter = (is_array($zu) && isset($zu['ts'])) ? time() - (int) $zu['ts'] : null;
    if ($pids && $alter !== null && $alter <= BB_WACHE_GRENZE && !empty($zu['abo'])) {
        $zl = (isset($zu['zaehler']) && is_array($zu['zaehler'])) ? $zu['zaehler'] : array();
        $txt = sprintf(ww_t('BEFEHL.T_LAEUFT'), count($pids),
            isset($zl['angenommen']) ? (int) $zl['angenommen'] : 0, isset($zl['abgelehnt']) ? (int) $zl['abgelehnt'] : 0);
        $lz = isset($zu['letzter']) && is_array($zu['letzter']) ? $zu['letzter'] : null;
        if ($lz !== null && isset($lz['name'])) {
            $txt .= ' ' . sprintf(ww_t('BEFEHL.T_LETZTER'), (string) $lz['name'],
                isset($lz['ergebnis']) ? (string) $lz['ergebnis'] : '-',
                isset($lz['zeit']) ? max(0, time() - (int) $lz['zeit']) : 0);
        } else {
            $txt .= ' ' . ww_t('BEFEHL.T_KEINER');
        }
        return array(true, $txt);
    }
    $wie = !$pids ? 'kein Dienst' : ($alter === null ? 'kein Zustand' : ($alter > BB_WACHE_GRENZE
        ? 'Zustand ' . $alter . ' s alt' : 'ohne Abo'));
    return array(false, sprintf(ww_t('BEFEHL.T_STEHT'), $wie));
}

/** befehlsbruecke.php --pruefen: array(rc, Zeilen). */
function ww_bruecke_pruefen()
{
    if (!ww_bruecke_laden()) {
        return array(1, array(ww_t('BEFEHL.T_NICHT_DA')));
    }
    $p = bb_pfade();
    $skript = $p ? $p['bin'] . '/befehlsbruecke.php' : dirname(dirname(__DIR__)) . '/bin/befehlsbruecke.php';
    $php = (defined('PHP_BINARY') && PHP_BINARY !== '') ? PHP_BINARY : 'php';
    $aus = array();
    $rc = 1;
    @exec(escapeshellarg($php) . ' ' . escapeshellarg($skript) . ' --pruefen 2>&1', $aus, $rc);
    return array((int) $rc, $aus);
}

/** Der Rechnername fuer UDP-Adressen in der Brueckenvorlage: nie die Rueckschleife (Regeln/07). */
function ww_rechnername()
{
    $h = ww_host();
    if (substr_count($h, ':') === 1) {
        $h = substr($h, 0, strpos($h, ':'));
    }
    if (in_array(strtolower($h), array('', '127.0.0.1', 'localhost', '::1', '[::1]'), true)) {
        $g = gethostname();
        $h = ($g !== false && $g !== '') ? $g : 'loxberry';
    }
    return $h;
}

/** Die Vorlage der Befehlsbruecke fuer Loxone (bb_vorlage(), CRLF, UDP an den LoxBerry). array(Name, Inhalt). */
function ww_vorlage_befehle()
{
    list($l) = ww_bruecke_liste();
    if ($l === null) {
        return null;
    }
    $bp = bb_pfade();
    $port = $bp ? bb_broker($bp)['udpin'] : 11884;
    return array('VQ_weissware_mqtt.xml', bb_vorlage($l, ww_rechnername(), $port));
}

/* ---------------- E5: Startlogik (Anzeige; gerechnet wird im Dienst) ---------------- */

/** Kennzahl -> Sprachschluessel; dieselbe Liste wie AUTO_GRUENDE in bin/weissware.py. */
function ww_auto_gruende()
{
    return array(0 => 'AUTO.G0', 1 => 'AUTO.G1', 2 => 'AUTO.G2', 3 => 'AUTO.G3', 4 => 'AUTO.G4', 5 => 'AUTO.G5',
                 6 => 'AUTO.G6', 7 => 'AUTO.G7', 8 => 'AUTO.G8', 9 => 'AUTO.G9', 10 => 'AUTO.G10', 11 => 'AUTO.G11',
                 12 => 'AUTO.G12');
}

/** '1,3' -> array('1', '3'); dieselbe Pruefung wie auto_geraete() im Dienst. */
function ww_auto_geraete($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    $s = trim((string) (isset($cfg['auto_geraete']) ? $cfg['auto_geraete'] : ''));
    if (!preg_match('/^([1-9][0-9]{0,2}(,[1-9][0-9]{0,2}){0,19})?$/', $s)) {
        return array();
    }
    return $s === '' ? array() : explode(',', $s);
}

/** Die Haus-Themen, die der Dienst liest - dieselbe Bedingung wie haus_themen() in bin/weissware.py. */
function ww_haus_themen($cfg = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    if (!ww_auto_geraete($cfg)) {
        return array();
    }
    if (isset($cfg['auto_quelle']) && $cfg['auto_quelle'] === 'speicher') {
        return array('haus/speicher/soc', 'haus/speicher/richtung', 'haus/speicher/zaehler', 'haus/speicher/anbieter');
    }
    return array('haus/strompreis/vorschau', 'haus/strompreis/ab', 'haus/strompreis/raster',
                 'haus/strompreis/zaehler', 'haus/strompreis/anbieter');
}

/**
 * Zeile "Haus-Quelle der Startlogik" im Reiter Test: array(Stand 1/0/-1, Text). Aus zustand.json des laufenden
 * Dienstes - nie Preise oder Speicherwerte, nur frisch/schweigt, Alter und der Name des Anbieters (geprueft).
 */
function ww_haus_lage($cfg = null, $zu = null, $pid = null)
{
    if (!is_array($cfg)) {
        $cfg = ww_config(false);
    }
    if (!ww_haus_themen($cfg)) {
        return array(-1, ww_t('AUTO.Q_AUS'));
    }
    $q = (isset($cfg['auto_quelle']) && $cfg['auto_quelle'] === 'speicher') ? 'speicher' : 'strompreis';
    if (!is_array($zu)) {
        $zu = ww_zustand();
    }
    if (($pid === null ? ww_dienst_pid() : (int) $pid) === 0) {
        return array(-1, ww_t('AUTO.Q_KEIN_DIENST'));
    }
    if (empty($zu['horcher_verbunden'])) {
        $fe = isset($zu['horcher_fehler']) ? trim((string) $zu['horcher_fehler']) : '';
        return array(0, sprintf(ww_t('AUTO.Q_KEINE_VERBINDUNG'), $fe !== '' ? $fe : '-'));
    }
    $e = (isset($zu['haus'][$q]) && is_array($zu['haus'][$q])) ? $zu['haus'][$q] : array();
    $an = isset($e['anbieter']) && preg_match('/^([a-z0-9_-]{1,32}|-|\?)$/', (string) $e['anbieter'])
        ? (string) $e['anbieter'] : '';
    $an = $an === '' ? '' : ' ' . sprintf(ww_t('AUTO.Q_ANBIETER'), $an);
    if (!empty($e['frisch'])) {
        return array(1, sprintf(ww_t('AUTO.Q_FRISCH'), 'haus/' . $q, (int) $e['alter']) . $an);
    }
    $alter = isset($e['alter']) ? (int) $e['alter'] : -1;
    return array(0, ($alter < 0 ? sprintf(ww_t('AUTO.Q_NIE'), 'haus/' . $q)
        : sprintf(ww_t('AUTO.Q_SCHWEIGT'), 'haus/' . $q, $alter)) . $an);
}

/* ---------------- Healthcheck (bin/healthcheck, gesund.php) ---------------- */

/** Die Fakten fuer den Healthcheck (gesund.php); schreibt nichts, kein Netz. */
function ww_gesund_lage()
{
    $p = ww_paths();
    $d = $p['datadir'];
    $cfg = ww_config(false);
    $zg = ww_zugang();
    $soll = ww_dienst_soll() === 1;
    $laeuft = ww_dienst_pid() > 0;
    $kaputt = is_file($p['zugang']) && gesund_json($p['zugang']) === null;
    $zu = (array) gesund_json(ww_stand_ort('zustand.json'));
    $lox = (array) gesund_json(ww_stand_ort('loxone.json'));
    $geraete = isset($lox['geraete']) && is_array($lox['geraete']) ? $lox['geraete'] : array();
    $bekannt = $geraete || gesund_json($d . '/geraetenummern.json');
    $vor = function ($ts) { return is_numeric($ts) && (int) $ts > 0 ? max(0, time() - (int) $ts) : -1; };
    $seit = $laeuft ? gesund_dateialter(ww_stand_ort('dienst.pid')) : -1;
    $zu_alter = $vor($zu['ts'] ?? 0);
    $frisch = $laeuft && $zu_alter >= 0 && ($seit < 0 || $zu_alter <= $seit);     // vom laufenden Dienst geschrieben
    $erfolg = $vor($lox['ts'] ?? 0);
    $takt = max(60, (int) $cfg['takt_ruhe']);
    $warn = max(900, 3 * $takt);
    $bereit = ww_eingerichtet($cfg) && ($soll || $laeuft);

    $b = array(gesund_b_konfig($kaputt));
    if (!ww_eingerichtet($cfg)) {
        $b[] = $kaputt ? null : gesund_b_einrichten(ww_t('GESUND.ANBIETER'));
    } else {
        $b[] = gesund_b_dienst($soll, $laeuft);
    }
    $fehlt = array();
    $anmelden = array();
    $erneuern = array();
    $stumm = array();
    foreach ($bereit ? array(
        array('hc_ein', 'homeconnect', 'Home Connect', $zg['hc_client_id'] === '', 'EINST.L_HC_ID'),
        array('miele_ein', 'miele', 'Miele', $zg['miele_client_id'] === '', 'EINST.L_MIELE_ID'),
        array('st_ein', 'smartthings', 'SmartThings', $zg['st_laenge'] === 0, 'EINST.L_ST_TOKEN')) : array() as $a) {
        list($ein, $id, $titel, $ohne, $feld) = $a;
        if (empty($cfg[$ein])) { continue; }
        if ($ohne) {
            $fehlt[] = $titel . ' – ' . ww_t($feld);
        } elseif ($id !== 'smartthings' && (!ww_angemeldet($id) || ww_erneuerung_scheitert($id) === 1)) {
            $anmelden[] = $titel;
        } elseif ($id !== 'smartthings' && ww_erneuerung_scheitert($id) === 2) {
            $erneuern[] = $titel;
        } elseif ($frisch && !empty($zu['ausfaelle'][$id])) {
            $ts = 0;
            foreach ($geraete as $g) { if (($g['anbieter'] ?? '') === $id) { $ts = max($ts, (int) ($g['ts'] ?? 0)); } }
            $alter = $ts > 0 ? min($vor($ts), $seit) : $seit;
            if ($alter > $warn) { $stumm[] = $titel; }
        }
    }
    $b[] = gesund_b_fehlt($kaputt ? array() : $fehlt);
    $b[] = $anmelden ? array(4, sprintf(ww_t('GESUND.ANMELDEN'), gesund_aufzaehlung($anmelden))) : null;
    $b[] = $erneuern ? array(4, sprintf(ww_t('GESUND.ERNEUERN'), gesund_aufzaehlung($erneuern))) : null;
    if ($bereit && $laeuft) {
        $pause = max(0, (int) ($zu['pause_bis'] ?? 0) - (int) ($zu['ts'] ?? 0));     // gewollte Pause nach Fehlversuchen
        $b[] = gesund_b_alter('LEBEN', $zu_alter, max(600, 3 * $takt) + min(3600, $pause), null, $seit);
        $abruf = gesund_b_alter('ABRUF', $erfolg, max(3600, 6 * $takt), $warn, $seit);
        $leer = $vor($zu['konto_leer_ts'] ?? 0);
        $jetzt_leer = $frisch && !empty($zu['konto_leer']);
        if (!$bekannt && $jetzt_leer) {
            $abruf = array(4, ww_t('GESUND.KONTO_LEER'));
        } elseif (!$bekannt && $leer >= 0 && $leer <= max(10800, 6 * $takt)) {
            $abruf = array(4, sprintf(ww_t('GESUND.KONTO_WAR_LEER'), gesund_dauer($leer)));
        } elseif ($abruf !== null && $jetzt_leer) {
            $abruf[1] .= ' ' . ww_t('GESUND.KEIN_GERAET_MEHR');
        }
        $b[] = $abruf;
        $b[] = gesund_b_stumm($stumm);
        $getrennt = !empty($zu['horcher']) && (trim((string) ($zu['horcher_fehler'] ?? '')) !== ''
            || (empty($zu['horcher_verbunden']) && min($seit, gesund_dateialter($p['config'])) > 2 * $takt));
        $b[] = $frisch && $getrennt ? array(4, ww_t('GESUND.HAUS_THEMEN')) : null;
    }
    $mqtt = !empty($cfg['mqtt_ein']);
    return array('bereit' => $bereit, 'befunde' => $b, 'gut' => gesund_gut('ABRUF', $erfolg),
        'mqtt' => $mqtt ? 'udp' : '', 'haken' => $mqtt && $bekannt ? ww_v2_haken($cfg) : null);
}

/**
 * 0.9.62 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): Zeile im Reiter Test -
 * faellt das gespeicherte Themen-Praefix auf einen gemeinsamen Bereich unter haus/? Speichern und Zurueckspielen
 * weisen ein solches Praefix ab; ein schon gespeichertes bleibt in Betrieb und ist hier rot, grau bei ausgeschaltetem MQTT.
 * Dazu der Vergleich der Liste mit der, die der Dienst in seinen Zustand schreibt (haus_bereiche).
 * Liste und Pruefung aus dem gemeinsamen Modul haus_bereiche.php. Rueckgabe array(stand, html).
 */
function ww_pruef_praefix_haus($cfg)
{
    $p = (trim((string) $cfg['mqtt_topic'], '/') !== '' ? trim((string) $cfg['mqtt_topic'], '/') : 'weissware');
    $b = hb_bereich($p);
    if ($b !== '') {
        if (!(!empty($cfg['mqtt_ein']))) {
            return array(-1, sprintf(ww_t('HAUSBEREICH.A_AUS'), ww_e($p), ww_e($b)));
        }
        return array(0, sprintf(ww_t('HAUSBEREICH.A_NEIN'), ww_e($p), ww_e($b)));
    }
    $z = (is_array(ww_zustand()) && isset(ww_zustand()['haus_bereiche'])) ? ww_zustand()['haus_bereiche'] : null;
    if (!is_array($z)) {
        return array(-1, sprintf(ww_t('HAUSBEREICH.A_UNBEKANNT'), ww_e($p)));
    }
    if ($z !== hb_bereiche()) {
        return array(0, sprintf(ww_t('HAUSBEREICH.A_LISTE'), ww_e(implode(', ', hb_bereiche())),
            ww_e(implode(', ', array_map('strval', $z)))));
    }
    return array(1, sprintf(ww_t('HAUSBEREICH.A_JA'), ww_e($p)));
}

if (!function_exists('ww_meld_block')) {

/* ---------------- Statusmeldungen an SignalBot (0.9.62, gemeinsames Modul meldung.php) ----------------
 *
 * Auftrag des Hausherrn 23.11.2026, Entscheidungen 23./24.11.2026: dieselben Anlaesse wie die Ansage, eigener Haken je
 * Anlass, ab Werk aus; Sperre, Bremse und Versand im Modul. Die Erkennung laeuft auch ohne Ausgabeart, wenn eine Meldung
 * eingeschaltet ist (ww_meld_aktiv()), und legt einen Anlass hin, wenn Ansage ODER Meldung ihn will
 * (ww_meld_will()); der Sender trennt die Wege wieder (ww_meld_nur_ansage()).
 */

/** Die meldbaren Anlaesse: Name => Beschriftung (dieselben wie die Ansage). */
function ww_meld_anlaesse()
{
    return array('fertig' => ww_t('WW_ANSAGE.N_FERTIG'), 'stoerung' => ww_t('WW_ANSAGE.N_STOERUNG'), 'fernstart' => ww_t('WW_ANSAGE.N_FERNSTART'));
}

/** Die ab-Werk-Haken der Ansage dieser Linie: so stehen auch die Haken der Meldung, solange der Block nie gespeichert ist. */
function ww_meld_haken_vorgabe()
{
    return array('fertig' => 1, 'stoerung' => 1, 'fernstart' => 1);
}

/** Ist der Haken dieses Anlasses fuer die ANSAGE gesetzt? */
function ww_ansage_anlass_sprache($a, $cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $h = array('fertig' => 'ansage_ein', 'stoerung' => 'ansage_stoerung', 'fernstart' => 'ansage_fernstart');
    return isset($h[$a]) && is_array($cfg) && !empty($cfg['ansage_ein']) && !empty($cfg[$h[$a]])
        && ansage_hoerbar(ww_tts($cfg), ww_ansage_regeln($cfg), ww_ansage_k());
}

/** Der wirksame Block 'meldung' fuer den Betrieb (ungueltig gespeichert gilt als aus und wird im Formular genannt). */
function ww_meld_block($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    list($b) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, ww_meld_anlaesse(), ww_meld_haken_vorgabe());
    return $b;
}

/** Die Beanstandungen eines gespeicherten Blocks (leer = gueltig). */
function ww_meld_bean($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    list(, $f) = meld_block(is_array($cfg) && array_key_exists('meldung', $cfg) ? $cfg['meldung'] : null, ww_meld_anlaesse(), ww_meld_haken_vorgabe());
    return $f;
}

/** Ist irgendein Anlass zur Meldung eingeschaltet? Dann laeuft die Erkennung auch ohne Ausgabeart. */
function ww_meld_aktiv($cfg = null)
{
    return meld_irgendein_an(ww_meld_block($cfg));
}

/** Will die Ansage ODER die Meldung diesen Anlass? */
function ww_meld_will($a, $cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    return ww_ansage_anlass_sprache($a, $cfg) || meld_anlass_an(ww_meld_block($cfg), (string) $a);
}

/** Der Kontext des Moduls: Datenordner (data/plugins/<ordner>, daraus der Absender) und Texte - wie bei der Ansage. */
function ww_meld_k()
{
    return ww_ansage_k();
}

/** Fiel eine Stoerung in die Sperre und haelt sie an: die Wege, auf denen sie jetzt noch einmal zu legen ist (meld_nachholen()). */
function ww_meld_nachholen($s, $stand, $jetzt)
{
    if (!function_exists('meld_nachholen')) { return ''; }
    $d = ww_paths()['datadir'];
    return meld_nachholen($s, $stand, $jetzt, $d, function () use ($d, $s) {
        $c = ww_config(false);
        $a = strtok($s, '|');
        return array('block' => ww_meld_block($c), 'm' => ww_meld_block($c)['sperre_min'], 'a' => ww_ansage_regeln($c)['sperre_min'], 'ordner' => $d,
            'ansage' => ww_ansage_anlass_sprache($a, $c));
    });
}

/** Fuer die Ansage nur Eintraege, deren Ansage-Haken gesetzt ist; ein Eintrag ohne bekannten Anlass bleibt wie bisher. */
function ww_meld_nur_ansage(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $anl = ww_meld_anlaesse();
    $aus = array();
    foreach ($l as $e) {
        if (is_array($e) && array_key_exists(meld_anlass_von($e), $anl) && !ww_ansage_anlass_sprache(meld_anlass_von($e), $cfg)) { continue; }
        $aus[] = $e;
    }
    return $aus;
}

/** Die Eintraege an SignalBot melden. Protokoll: eine Zeile, wenn gesendet oder gescheitert (nie der Text). */
function ww_meld_senden(array $l, $cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $b = ww_meld_block($cfg);
    if (empty($b['ein']) || !$l) { return null; }
    $a = meld_regel_senden($l, $b, ww_meld_k());
    if ($a['regel'] === '' || in_array($a['regel'], array('BREMSE', 'STAND', 'ORDNER'), true)) {
        ww_ansage_log(meld_regel_kurz($a));
    }
    return $a;
}

/** Der Knopf "Testmeldung senden": array(angenommen, Satz). Geht an Haken, Sperre und Bremse vorbei. */
function ww_meld_test()
{
    $r = meld_testmeldung(ww_meld_k());
    ww_ansage_log('Testmeldung an SignalBot: ' . ($r[0] ? 'angenommen' : 'nicht angenommen'));
    return $r;
}

/** Der Block im Einstellungsformular (unter den Ansage-Regeln, im selben Formular), mit Lage und Knopf. */
function ww_meld_form_html($cfg = null)
{
    if ($cfg === null) { $cfg = ww_config(); }
    $e = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
    $k = ww_meld_k();
    $o = array();
    /* 0.9.62: unsichtbarer Doppel des Speicherknopfs VOR dem Knopf Testmeldung - die Eingabetaste in einem Textfeld
     * loest den ersten Absendeknopf des Formulars aus; sie soll speichern wie bisher, nicht die Testmeldung senden. */
    $o[] = '<button data-role="none" type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-10000px;top:auto;width:1px;height:1px;overflow:hidden"></button>';
    $o[] = '<h3>' . $e(meld_t('TITEL', $k)) . '</h3>';
    $o[] = meld_formular_html(ww_meld_block($cfg), ww_meld_anlaesse(), array(), $k);
    list(, $lage) = meld_pruefzeile(ww_meld_block($cfg), ww_meld_bean($cfg), $k);
    $o[] = '<div class="sm-hilfe">' . $e(meld_t('F_TEST', $k) . ' ' . $lage) . '</div>';
    $o[] = '<div class="sm-knopfreihe"><button data-role="none" class="sm-btn sm-b-aktion" type="submit" name="meld_test" value="1">'
         . $e(meld_t('K_TEST', $k)) . '</button></div>';
    return implode("\n", $o) . "\n";
}
}
