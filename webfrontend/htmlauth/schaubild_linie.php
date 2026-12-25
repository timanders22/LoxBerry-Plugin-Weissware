<?php
/** Schaubild der Linie: was gezeigt und bedient wird. Zeichnen, Pruefen und Senden macht schaubild.php. */
if (!function_exists('ww_config')) {
    $ww_sb = basename(dirname(__DIR__)) === 'plugins' ? dirname(__DIR__, 3) . '/html/plugins/' . basename(__DIR__) : dirname(__DIR__) . '/html';
    require_once $ww_sb . '/ww_lib.php';
}
if (PHP_SAPI !== 'cli' && realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)) { http_response_code(403); exit; }

if (!function_exists('ww_schaubild')) {

/** Stundenmittel ab der laufenden Stunde aus der gespeicherten Vorschau (haus/strompreis): Liste von array(Beginn, ct/kWh). */
function ww_schaubild_preise(array $zu, $jetzt)
{
    $r = isset($zu['haus']['strompreis']['preise']) ? $zu['haus']['strompreis']['preise'] : null;
    if (!is_array($r) || count($r) !== 3 || !is_numeric($r[0]) || !in_array((int) $r[1], array(900, 3600), true) || !is_string($r[2])) { return array(); }
    $std = array();
    foreach (explode(';', $r[2]) as $i => $x) {
        if (!is_numeric(trim($x))) { break; }
        $s = intdiv((int) $r[0] + $i * (int) $r[1], 3600) * 3600;
        $std[$s][] = (float) trim($x);
    }
    $aus = array();
    for ($s = intdiv($jetzt, 3600) * 3600; isset($std[$s]) && count($aus) < 36; $s += 3600) {
        if ($aus && count($std[$s]) !== intdiv(3600, (int) $r[1])) { break; }
        $aus[] = array($s, array_sum($std[$s]) / count($std[$s]));
    }
    return $aus;
}

function ww_schaubild_adresse($aktion, $nr, array $c)
{
    return 'http://' . ww_host() . '/plugins/' . ww_paths()['plugin'] . '/index.php?token=' . rawurlencode((string) $c['aktionstoken']) . '&aktion=' . $aktion . ($nr === '' ? '' : '&geraet=' . $nr);
}

function ww_schaubild()
{
    $L = ww_schaubild_linie();
    $c = ww_config(false);
    $lox = ww_loxone();
    $zu = ww_zustand();
    $jetzt = time();
    $offen = !empty($c['endpunkt_ein']) && (string) $c['aktionstoken'] !== '';
    $auto = ww_auto_geraete($c);
    $gruende = ww_auto_gruende();
    $worte = explode(',', ww_t('BILD.ZUSTAENDE'));
    $laeufe = ww_laeufe(200);
    $regler = array();
    $karten = array();
    $spuren = array();
    foreach (ww_geraete() as $nr => $g) {
        $nr = (string) $nr;
        if (!is_array($g)) { continue; }
        $z = isset($g['zustand']) && is_int($g['zustand']) && isset($worte[$g['zustand']]) ? $g['zustand'] : null;
        $da = !isset($g['ok']) || (int) $g['ok'] === 1;
        $name = isset($g['name']) && trim((string) $g['name']) !== '' ? (string) $g['name'] : sprintf(ww_t('BILD.GERAET'), $nr);
        $k = array('name' => $name, 'text' => $z === null ? ww_t('BILD.UNBEKANNT') : $worte[$z], 'werte' => array(), 'regler' => array(),
            'lage' => !$da || $z === null || (isset($g['verbunden']) && (int) $g['verbunden'] === 0) ? 'weg' : ($z === 5 ? 'fehler' : ($z === 3 || $z === 4 ? 'warn' : ($z === 2 ? 'an' : 'aus'))));
        $laeuft = $z === 2 || $z === 3;
        if ($laeuft && isset($g['fortschritt']) && is_numeric($g['fortschritt'])) {
            $k['anteil'] = (float) $g['fortschritt'];
            $k['anteil_text'] = sprintf(ww_t('BILD.FORTSCHRITT'), schaubild_mit((float) $g['fortschritt'], array('einheit' => '%'), $L));
        }
        if (isset($g['programm_text']) && trim((string) $g['programm_text']) !== '') { $k['werte'][] = array(ww_t('BILD.PROGRAMM'), (string) $g['programm_text']); }
        elseif (isset($g['gewaehlt_text']) && trim((string) $g['gewaehlt_text']) !== '') { $k['werte'][] = array(ww_t('BILD.GEWAEHLT'), (string) $g['gewaehlt_text']); }
        if ($laeuft && isset($g['restzeit_min']) && is_numeric($g['restzeit_min'])) {
            $k['werte'][] = array(ww_t('BILD.NOCH'), schaubild_dauer(60 * $g['restzeit_min'], $L));
            if (isset($lox['ts']) && $z === 2) { $k['werte'][] = array(ww_t('BILD.FERTIG_UM'), date('H:i', (int) $lox['ts'] + 60 * (int) $g['restzeit_min'])); }
        }
        if (isset($g['tuer_offen']) && (int) $g['tuer_offen'] === 1) { $k['werte'][] = array(ww_t('BILD.TUER'), ww_t('BILD.OFFEN')); }
        $strecken = array();
        $letzter = null;
        foreach ($laeufe as $l) {
            if (!is_array($l) || !isset($l['geraet'], $l['ts']) || (string) $l['geraet'] !== $nr) { continue; }
            if ($letzter === null) { $letzter = $l; }
            if (isset($l['laufmin']) && is_numeric($l['laufmin']) && $l['laufmin'] > 0 && $l['ts'] > $jetzt - 7 * 86400) {
                $strecken[] = array('von' => (int) $l['ts'] - 60 * (int) $l['laufmin'], 'bis' => (int) $l['ts'], 'art' => 'gut', 'text' => trim((string) $l['programm'] . ' ' . schaubild_dauer(60 * $l['laufmin'], $L)));
            }
        }
        if ($laeuft && isset($g['laufzeit_min'], $lox['ts']) && is_numeric($g['laufzeit_min'])) { $strecken[] = array('von' => (int) $lox['ts'] - 60 * (int) $g['laufzeit_min'], 'bis' => $jetzt, 'art' => 'plan', 'text' => ww_t('BILD.JETZT')); }
        if ($letzter !== null) {
            $v = array();
            foreach (array('energie_kwh' => array('kWh', 2), 'wasser_l' => array('l', 0)) as $f => $e) { if (isset($letzter[$f]) && is_numeric($letzter[$f])) { $v[] = schaubild_mit((float) $letzter[$f], array('einheit' => $e[0], 'stellen' => $e[1]), $L); } }
            if ($v) { $k['werte'][] = array(ww_t('BILD.LETZTER'), implode(', ', $v)); }
        }
        if ($strecken) { $spuren[] = array('name' => $name, 'strecken' => $strecken); }
        $a = isset($zu['auto'][$nr]['grund']) ? (int) $zu['auto'][$nr]['grund'] : 0;
        if (in_array($nr, $auto, true) && isset($gruende[$a])) { $k['werte'][] = array(ww_t('BILD.AUTOMATIK'), ww_t($gruende[$a])); }
        if (preg_match('/^[1-9]\z/', $nr) === 1 && count($regler) < 9) {
            $vor = $nr === '1' ? '' : '{nr}/';
            if ($z === 0) {
                $regler[] = array('id' => 'netz_' . $nr, 'name' => ww_t('BILD.R_NETZ'), 'befehl' => $vor . 'netz', 'wert' => 0) + ($vor === '' ? array() : array('teile' => array('nr' => $nr)));
                $k['regler'][] = 'netz_' . $nr;
            }
            foreach ($z === 2 ? array('pause', 'stop') : ($z === 3 ? array('fortsetzen', 'stop') : ($z === 0 ? array() : array('start'))) as $b) {
                $r = array('id' => $b . '_' . $nr, 'name' => ww_t('BEFEHL.K_' . strtoupper($b)), 'befehl' => $vor . $b, 'rueckmeldung' => false, 'gefahr' => true, 'frage' => sprintf(ww_t($b === 'stop' ? 'BILD.F_STOP' : 'BILD.F_BEFEHL'), $name));
                if ($vor !== '') { $r['teile'] = array('nr' => $nr); }
                if ($offen) { $r['http'] = ww_schaubild_adresse($b, $nr, $c); }
                if ($b === 'start' && isset($g['fernstart_frei']) && (int) $g['fernstart_frei'] === 0) { $r['sperre'] = ww_t('BILD.G_FERNSTART'); }
                $regler[] = $r;
                $k['regler'][] = $r['id'];
            }
        }
        $karten[] = $k;
    }
    $teile = array(array('art' => 'karten', 'id' => 'geraete', 'titel' => ww_t('BILD.T_GERAETE'), 'karten' => $karten, 'leer' => ww_t('BILD.LEER_GERAETE')));

    $balken = array();
    foreach (ww_schaubild_preise($zu, $jetzt) as $i => $p) {
        $balken[] = array('name' => date('G', $p[0]), 'text' => schaubild_wochentag($p[0], $L) . ', ' . sprintf(schaubild_t('UHR', $L), (int) date('G', $p[0])), 'wert' => $p[1], 'jetzt' => $i === 0);
    }
    $t = array('art' => 'balken', 'id' => 'preis', 'titel' => ww_t('BILD.T_PREIS'), 'text' => ww_t('BILD.X_PREIS'), 'einheit' => 'ct/kWh', 'stellen' => 1, 'balken' => $balken,
        'leer' => ww_t($auto && $c['auto_quelle'] === 'strompreis' ? 'BILD.LEER_PREIS' : 'BILD.OHNE_PREIS'));
    if ($balken) {
        $h = min(3, count($balken));
        $t['fenster'] = array('regler' => 'dauer', 'wert' => $h, 'je' => 1);
        $regler[] = array('id' => 'dauer', 'name' => ww_t('BILD.R_DAUER'), 'art' => 'ganz', 'min' => 1, 'max' => min(8, count($balken)), 'schritt' => 1, 'einheit' => 'h', 'wert' => $h, 'hilfe' => ww_t('BILD.H_DAUER'));
    }
    $teile[] = $t;
    $teile[] = array('art' => 'zeitleiste', 'id' => 'laeufe', 'titel' => ww_t('BILD.T_LAEUFE'), 'von' => $jetzt - 7 * 86400, 'bis' => $jetzt, 'spuren' => $spuren, 'leer' => ww_t('BILD.LEER_LAEUFE'));

    $regler[] = array('id' => 'auffrischen', 'name' => ww_t('BEFEHL.K_AUFFRISCHEN'), 'befehl' => 'auffrischen', 'rueckmeldung' => false) + ($offen ? array('http' => ww_schaubild_adresse('abruf', '', $c)) : array());
    if ($auto) {
        $regler[] = $c['auto_quelle'] === 'speicher'
            ? array('id' => 'auto_soc', 'name' => ww_t('BILD.R_SOC'), 'einstellung' => true, 'art' => 'ganz', 'min' => 1, 'max' => 100, 'einheit' => '%', 'wert' => (int) $c['auto_soc'])
            : array('id' => 'auto_stunden', 'name' => ww_t('BILD.R_STUNDEN'), 'einstellung' => true, 'art' => 'ganz', 'min' => 1, 'max' => 24, 'einheit' => 'h', 'wert' => (int) $c['auto_stunden'], 'hilfe' => ww_t('BILD.H_STUNDEN'));
    }
    return array('stand' => isset($lox['ts']) && is_numeric($lox['ts']) ? (int) $lox['ts'] : null, 'alt_ab' => 3 * max(60, min(7200, (int) $c['takt_ruhe'])), 'teile' => $teile, 'regler' => $regler);
}

function ww_schaubild_speichern($block)
{
    $c = ww_config(false);
    $c['schaubild'] = $block;
    return ww_config_speichern($c) ? true : ww_t('BILD.F_SPEICHERN');
}

function ww_schaubild_einstellen($id, $wert)
{
    if (!in_array($id, array('auto_soc', 'auto_stunden'), true) || !ww_wert_pruefen($id, $wert)) { return ww_t('AUTO.FEHLER_WERTE'); }
    $c = ww_config(false);
    $c[$id] = (int) $wert;
    return ww_config_speichern($c) ? true : ww_t('BILD.F_SPEICHERN');
}

function ww_schaubild_linie()
{
    static $L = null;
    if ($L !== null) { return $L; }
    $L = array(
        't' => 'ww_t',
        'titel' => 'Weissware Cloud',
        'bild' => 'ww_schaubild',
        'cfg' => function () { return ww_config(false); },
        'speichern' => 'ww_schaubild_speichern',
        'einstellen' => 'ww_schaubild_einstellen',
        'sperre' => function ($befehl, $wert) {
            if ($befehl !== 'auffrischen' && empty(ww_config(false)['steuerung_ein'])) { return ww_t('BILD.G_STEUERUNG'); }
            return ww_dienst_pid() === 0 ? ww_t('BILD.G_DIENST') : '';
        },
        'befehle' => function () {
            $f = ww_paths()['bindir'] . '/befehle_zuordnung.php';
            if (!is_file($f)) { return array(); }
            $z = require $f;
            foreach ($z['befehle'] as $b => $x) {
                $z['befehle'][$b]['tun'] = function ($w, $t) use ($b) {
                    $a = basename($b);
                    $a = $a === 'auffrischen' ? 'abruf' : ($a === 'netz' ? ((string) $w === '1' ? 'ein' : 'aus') : $a);
                    return ww_befehl_quittung(ww_befehl_annehmen($a, array(), $a === 'abruf' ? '' : (isset($t['nr']) ? (string) $t['nr'] : '1'), 'web'));
                };
            }
            return $z;
        },
    );
    return $L;
}

}
return ww_schaubild_linie();
