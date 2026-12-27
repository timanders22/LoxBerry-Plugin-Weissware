#!/bin/bash
# Weissware Cloud - preupgrade
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# Vor dem Upgrade: laufenden Dienst anhalten und alles, was das Upgrade nicht
# ueberlebt, ausserhalb des Plugin-Ordners sichern.
#
# WARUM SO VIEL: plugininstall.pl raeumt beim Upgrade BEIDE Verzeichnisse ab -
# config/plugins/<ordner>/ UND data/plugins/<ordner>/. Bis 0.9.17 sicherte
# dieses Skript nur die zwei Dateien aus config/. Damit gingen bei jedem
# Auto-Update verloren:
#
#   data/.../token.json           die Anmeldung an ALLEN DREI Herstellerclouds.
#                                 Home Connect verlangt danach den Geraetecode
#                                 neu, Miele den Browsergang von Hand.
#   data/.../geraetenummern.json  die feste Zuordnung Geraet -> Nummer. Ohne
#                                 sie nummeriert der erste Lauf neu, und zwar
#                                 nach dem, was in diesem Augenblick antwortet:
#                                 faellt ein Anbieter aus, verschieben sich
#                                 genau die Adressen, gegen die die Zuordnung
#                                 gebaut wurde.
#   data/.../laeufe.json          die beendeten Programmlaeufe.
#   data/.../soll_laufen          der Merker "der Dienst soll laufen". Ohne ihn
#                                 startet auch der Waechter nicht mehr
#                                 (bin/dienst.sh, Zweig 'waechter'): das Plugin
#                                 schaltete sich beim Update still selbst ab.
# [upgrade_daten] Argumente des Installers festhalten - unten sichert der gemeinsame Baustein
# [upgrade_daten] upgrade_daten.sh (neben diesem Skript) den ganzen Datenordner.
UPGD_ORDNER="$3"; UPGD_WURZEL="$5"
[ -f "$(dirname "$0")/upgrade_daten.sh" ] || { echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - das Paket ist unvollstaendig, nichts angefasst."; exit 2; }
# [upgrade_daten] Einstellungen und Dienstmerker festhalten; nach einem abgebrochenen Update zuerst dessen Stand herstellen.
. "$(dirname "$0")/upgrade_daten.sh" && upgrade_daten_anfang "$UPGD_ORDNER" "$UPGD_WURZEL" "$(dirname "$0")"

ARGV3=$3
ARGV5=$5
PFOLDER="${ARGV3:-weissware}"
# 05.11.2026: ein Ordnername mit "/" oder "." waere ein Pfad hinaus (dieselbe Formel wie MGiSmart und Govee).
case "$PFOLDER" in
    ''|.|..|*/*) echo "<FAIL> Unbrauchbarer Ordnername '$PFOLDER' - nichts angefasst."; exit 2 ;;
esac
BASE="${ARGV5:-$LBHOMEDIR}"
# Ohne brauchbares $5/LBHOMEDIR aufwaerts suchen, sonst nichts tun - dieselbe
# Regel wie in postinstall.sh und uninstall/uninstall (Regeln/06). Bis 0.9.28
# lief das Skript hier ungeprueft weiter: ohne $5 und LBHOMEDIR begannen alle
# Pfade bei / (Marke /data/plugins/..., Sicherung /config/plugins/...), mit
# LBHOMEDIR auf einem beliebigen Ordner legte es dort die Marke an (gemessen
# am 19.09.2026, Pruefung-Weissware-0.9.29, messe_h2.sh, Faelle V1 und V2).
ww_wurzel_suchen() {
    v=$(cd "$(dirname "$(readlink -f "$0")")" 2>/dev/null && pwd)
    i=0
    while [ -n "$v" ] && [ "$v" != "/" ] && [ $i -lt 8 ]; do
        if [ -d "$v/config/plugins" ] && [ -d "$v/data/plugins" ] \
           && [ -f "$v/config/system/general.json" ]; then
            printf '%s\n' "$v"; return 0
        fi
        v=$(dirname "$v"); i=$((i + 1))
    done
    return 1
}
if [ -z "$BASE" ] || [ ! -d "$BASE/config/plugins" ]; then
    BASE=$(ww_wurzel_suchen)
fi
if [ -z "$BASE" ]; then
    echo "<WARNING> Es wurde kein LoxBerry-Wurzelverzeichnis gefunden - nichts gesichert, nichts angehalten."
    exit 2
fi

CFGDIR="$BASE/config/plugins/$PFOLDER"
PDATA="$BASE/data/plugins/$PFOLDER"
SICHER="$BASE/config/plugins"

# ---------- Zuerst die Marke "Aktualisierung laeuft" ----------
# Sie steht VOR allem anderen, damit sie auch dann liegt, wenn weiter unten
# etwas schiefgeht. Zwischen diesem Skript und postinstall.sh loescht
# purge_installation data/plugins/<ordner>/ samt soll_laufen und bin/ samt
# venv, legt die neuen Dateien und die Cron-Datei hin, und postinstall.sh
# baut die venv neu (Regeln/06). Solange die Marke liegt, startet bin/dienst.sh
# keinen Dienst - weder ueber den Minutentakt noch ueber die Knoepfe der
# Oberflaeche. Gemessen (Pruefung-Weissware-0.9.27, Faelle P2/P3): ohne sie
# lief ein vor dem Upgrade bewusst angehaltener Dienst danach wieder, weil ein
# Knopfdruck im pip-Fenster soll_laufen anlegte.
#
# Die Marke liegt NEBEN dem Datenordner - im Ordner loeschte purge_installation
# sie mit. Im Inhalt steht die Unixzeit; bin/dienst.sh nimmt sie nur, solange
# sie hoechstens eine Stunde alt ist. postinstall.sh entfernt sie.
mkdir -p "$BASE/data/plugins" 2>/dev/null
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
# Gruppe 44: lag die Marke schon VOR diesem Lauf, ist ein frueheres Update nicht zu Ende gekommen (Schritt 4b).
WW_VORHER_MARKE=0
[ -f "$MARKE" ] && WW_VORHER_MARKE=1
date +%s > "$MARKE" 2>/dev/null
if [ -s "$MARKE" ]; then
    echo "<OK> Dienststart bis zum Ende der Aktualisierung gesperrt."
else
    # 05.11.2026: ohne Marke haelt die Installation das Update fuer eine Neuinstallation und legt die Einstellungen beiseite; bis hierher nur eine Warnung.
    [ "$WW_VORHER_MARKE" = 1 ] || rm -f "$MARKE" 2>/dev/null
    echo "<FAIL> Die Marke $MARKE liess sich nicht anlegen - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt unveraendert installiert."
    exit 2
fi

# ZUERST merken, ob der Dienst laufen soll - 'dienst.sh stop' entfernt den
# Merker selbst, und danach waere die Antwort nicht mehr zu bekommen.
if [ -f "$PDATA/soll_laufen" ]; then
    : > "$SICHER/$PFOLDER.backup.lief" || true
    echo "<INFO> Der Dienst lief - er wird nach dem Upgrade wieder gestartet."
else
    rm -f "$SICHER/$PFOLDER.backup.lief" 2>/dev/null || true
fi

# Anhalten ueber dienst.sh: dessen laeuft() prueft argumentweise gegen
# /proc/<pid>/cmdline, ob die Nummer wirklich unser Dienst ist. Ein blankes
# kill auf den Inhalt der PID-Datei traefe nach Nummernrecycling einen
# fremden Prozess - erst TERM, zwei Sekunden spaeter KILL.
DIENST="$BASE/bin/plugins/$PFOLDER/dienst.sh"
# Die Meldung haengt am Merker, den der Abschnitt darueber setzt.
#
# `anhalten()` in dienst.sh gibt auch ohne laufenden Dienst 0 zurueck,
# und hier stand die Zeile ohnehin unbedingt: das Protokoll meldete bei
# jedem Update einen angehaltenen Dienst. Gemessen 11.09.2026 ueber den
# Bestand; derselbe Fehler steckte in vier Linien.
if [ -x "$DIENST" ]; then
    GESCHEITERT=$(cat "$PDATA/start_gescheitert" 2>/dev/null)
    "$DIENST" stop >/dev/null 2>&1 || true
    [ -z "$GESCHEITERT" ] || echo "$GESCHEITERT" > "$PDATA/start_gescheitert"
    if [ -f "$SICHER/$PFOLDER.backup.lief" ]; then
        echo "<INFO> Laufender Dienst angehalten."
    else
        echo "<INFO> Der Dienst lief nicht - es war nichts anzuhalten."
    fi
elif [ -f "$PDATA/dienst.pid" ]; then
    P=$(cat "$PDATA/dienst.pid" 2>/dev/null)
    case "$P" in
        ''|*[!0-9]*) P="" ;;
    esac
    # cat statt Umlenkung: gibt es /proc/<n> nicht (mehr), meldete die Schale
    # die gescheiterte Umlenkung selbst ins Protokoll des Installers
    # ("line 117: /proc/<n>/cmdline: No such file", gemessen
    # Pruefung-Weissware-0.9.30, Fall C3).
    if [ -n "$P" ] && cat "/proc/$P/cmdline" 2>/dev/null | tr '\0' '\n' \
         | sed -n '2p' | grep -q 'weissware\.py$'; then
        kill "$P" 2>/dev/null || true
        sleep 2
        kill -9 "$P" 2>/dev/null || true
        echo "<INFO> Laufender Dienst angehalten (Rueckfallweg)."
    fi
    rm -f "$PDATA/dienst.pid"
fi

# Dazu jeder eigene Dienst OHNE PID-Datei. Das "dienst.sh stop" oben ist das
# der INSTALLIERTEN, also der alten Fassung - und das fand bis 0.9.26 nur den
# Dienst aus der PID-Datei. Ein Dienst ohne sie (von Hand gestartet, PID-Datei
# verloren) lief durch das ganze Upgrade weiter, und postinstall.sh stellte
# einen zweiten daneben: zwei Abrufe gegen dieselben Herstellerclouds mit
# derselben Anmeldung. In WSL gemessen (Pruefung-Weissware-0.9.27, Fall R3):
# 2 Dienste nach dem Upgrade.
#
# Argumentweise und nur fuer den Dienstbenutzer, vor JEDEM Signal - wortgleich
# mit ist_dienst() in bin/dienst.sh.
WW_SKRIPT="$BASE/bin/plugins/$PFOLDER/weissware.py"
WW_UID=$(id -u loxberry 2>/dev/null || id -u)
ww_ist_dienst() {   # $1 PID
    [ -r "/proc/$1/cmdline" ] || return 1
    [ "$(stat -c %u "/proc/$1" 2>/dev/null)" = "$WW_UID" ] || return 1
    # cat statt Umlenkung: endet der Prozess zwischen Auflistung und Lesen,
    # meldete die Schale die fehlgeschlagene Umlenkung selbst - mitten in das
    # Protokoll des Installers.
    ww_roh=$(cat "/proc/$1/cmdline" 2>/dev/null | tr '\0' '\n')
    [ -n "$ww_roh" ] || return 1
    ww_a0=$(printf '%s\n' "$ww_roh" | sed -n '1p')
    ww_a1=$(printf '%s\n' "$ww_roh" | sed -n '2p')
    ww_a2=$(printf '%s\n' "$ww_roh" | sed -n '3p')
    [ -n "$ww_a0" ] && [ -n "$ww_a1" ] && [ -z "$ww_a2" ] || return 1
    case "${ww_a0##*/}" in python|python[0-9.]*) ;; *) return 1 ;; esac
    case "$ww_a1" in
        /*) ww_ziel=$ww_a1 ;;
        *)  ww_wd=$(readlink "/proc/$1/cwd" 2>/dev/null) || return 1
            ww_ziel="${ww_wd% (deleted)}/$ww_a1" ;;
    esac
    [ "$ww_ziel" = "$WW_SKRIPT" ]
}
ww_dienste_suchen() {
    for ww_d in /proc/[0-9]*; do
        ww_ist_dienst "${ww_d#/proc/}" && echo "${ww_d#/proc/}"
    done
    return 0
}
WW_LISTE=$(ww_dienste_suchen)
if [ -n "$WW_LISTE" ]; then
    kill $WW_LISTE 2>/dev/null
    ww_i=0
    while [ $ww_i -lt 10 ] && [ -n "$(ww_dienste_suchen)" ]; do
        sleep 1
        ww_i=$((ww_i + 1))
    done
    WW_REST=$(ww_dienste_suchen)
    [ -n "$WW_REST" ] && kill -9 $WW_REST 2>/dev/null
    echo "<INFO> Ein Dienst ohne PID-Datei lief und wurde beendet (PID $(echo $WW_LISTE))."
fi

# Ist diese Datei gueltiges JSON UND traegt sie darin mindestens einen der
# genannten Schluessel mit einem nicht leeren Wert?
#
# "[ -s DATEI ]" heisst nur "nicht leer" und ist zu schwach: eine
# abgeschnittene weissware.json ist nicht leer, aber fuer jeden JSON-Leser
# unbrauchbar - und wenn sie ueber die Zweitschrift kopiert wird, ist das
# Aktionstoken endgueltig fort (Regeln/05, "Die Selbstheilung entscheidet
# nach Inhalt"; gemessen 18.09.2026, Pruefung-Weissware-0.9.25,
# Messstelle preupgrade).
#
# Ein blosses grep nach dem Schluessel genuegt ebenfalls nicht: die
# abgeschnittene Datei traegt den Text "aktionstoken":"..." weiterhin. Eine
# Mustersuche misst das Muster, nicht die Aussage - mit grep allein blieben
# am 18.09.2026 zwei Zeilen des Pruefstands rot. Deshalb wird wirklich
# gelesen. PHP ist auf jedem LoxBerry da (die gesamte Oberflaeche ist PHP);
# fehlt es doch, bleibt nur die schwaechere Antwort, und sie wird als solche
# gemeldet statt fuer eine Messung ausgegeben.
ww_hat_wert() {
    D=$1
    shift
    [ -f "$D" ] || return 1
    if command -v php >/dev/null 2>&1; then
        php -r '$d=json_decode((string)@file_get_contents($argv[1]),true); $rc=1; if (is_array($d)) { for ($i=2;$i<$argc;$i++) { $k=$argv[$i]; if (isset($d[$k]) && trim((string)$d[$k]) !== "") { $rc=0; break; } } } exit($rc);' "$D" "$@" >/dev/null 2>&1
        return $?
    fi
    echo "<INFO> Kein PHP gefunden - die Konfiguration wird nur ueberschlaegig geprueft."
    # Schwaecherer Ersatz: Schluessel vorhanden UND die Datei endet auf eine
    # schliessende Klammer. Sie erkennt die uebliche abgeschnittene Datei,
    # aber nicht eine, die zufaellig hinter einem verschachtelten Block
    # endet (in weissware.json waere das der tts-Abschnitt).
    [ "$(tr -d ' \t\n\r' < "$D" 2>/dev/null | tail -c 1)" = "}" ] || return 1
    for k in "$@"; do
        if grep -q "\"$k\"[[:space:]]*:[[:space:]]*\"[^\"]\{1,\}\"" "$D" 2>/dev/null; then
            return 0
        fi
    done
    return 1
}

# Ist diese Datei lesbares JSON (auch das leere Objekt)? Fuer die Pruefung
# der frisch kopierten Nebendatei (Bauliste I3): sie muss sich lesen lassen
# wie die Quelle.
ww_json_lesbar() {
    D=$1
    [ -f "$D" ] || return 1
    if command -v php >/dev/null 2>&1; then
        php -r '$d=json_decode((string)@file_get_contents($argv[1]),true); exit(is_array($d) ? 0 : 1);' "$D" >/dev/null 2>&1
        return $?
    fi
    I=$(tr -d ' \t\n\r' < "$D" 2>/dev/null)
    case "$I" in
        '{'*'}'|'['*']') return 0 ;;
    esac
    return 1
}

# Eine Sicherung anlegen - erst in eine Nebendatei, pruefen, dann ersetzen
# (Bauliste I3, 02.10.2026). Bis 0.9.36 stand hier "cp -p QUELLE ZIEL || true":
# cp kuerzt das Ziel zuerst, und auf einer vollen Karte blieb eine
# abgeschnittene Sicherung UND danach kein Original (purge), waehrend das
# Protokoll "<OK> preupgrade abgeschlossen" meldete - die Anmeldung an drei
# Clouds war fort (weissware_agenten/installer I3, Fall P). Jetzt: Nebendatei
# <ziel>.neu, gleiche Groesse wie die Quelle, lesbares JSON, dann mv. Scheitert
# ein Schritt, bleibt das bisherige Ziel unberuehrt. Rueckgabe 0 = gesichert.
WW_GESCHEITERT=""
ww_sichern() {   # $1 Quelle  $2 Ziel
    q=$1; z=$2; n="$z.neu.$$"
    rm -f "$n" 2>/dev/null
    # 05.11.2026: Rechte vor Inhalt, cmp statt Groessenvergleich (Bauart Govee 0.9.34).
    if ! { : > "$n"; } 2>/dev/null || ! chmod 600 "$n" 2>/dev/null; then rm -f "$n" 2>/dev/null; return 1; fi
    if ! cp "$q" "$n" 2>/dev/null || ! cmp -s "$q" "$n"; then rm -f "$n" 2>/dev/null; return 1; fi
    if ! ww_json_lesbar "$n"; then rm -f "$n" 2>/dev/null; return 1; fi
    if ! mv -f "$n" "$z" 2>/dev/null; then rm -f "$n" 2>/dev/null; return 1; fi
    return 0
}

# Konfiguration
#
# Die Zweitschrift wird NUR erneuert, wenn der neue Stand traegt, was dort
# schon steht. Sonst bleibt sie stehen, und das Protokoll sagt es - das
# Upgrade laeuft trotzdem weiter. Sie ist zugleich die Zweitschrift der
# Selbstheilung (ww_paths()['sicherung']) und wird deshalb nicht vorher
# weggeraeumt: scheitert das neue Anlegen, bleibt sie stehen (I3).
for f in weissware.json zugang.json; do
    [ -f "$CFGDIR/$f" ] || continue
    case "$f" in
        weissware.json) SCHLUESSEL="aktionstoken" ;;
        *)              SCHLUESSEL="hc_client_secret miele_client_secret st_token" ;;
    esac
    # Home Connect kommt ohne Client Secret aus (postinstall.sh, BKS).
    [ "$f" = zugang.json ] && ALLE="$SCHLUESSEL hc_client_id miele_client_id" || ALLE=$SCHLUESSEL
    if { ww_hat_wert "$SICHER/$PFOLDER.backup.$f" $SCHLUESSEL && ! ww_hat_wert "$CFGDIR/$f" $SCHLUESSEL; } \
       || { ww_hat_wert "$SICHER/$PFOLDER.backup.$f" $ALLE && ! ww_hat_wert "$CFGDIR/$f" $ALLE; }; then
        echo "<INFO> $f traegt nicht mehr, was die vorhandene Sicherung fuehrt -"
        echo "<INFO> die Sicherung bleibt unveraendert ($ALLE)."
        continue
    fi
    if ! ww_sichern "$CFGDIR/$f" "$SICHER/$PFOLDER.backup.$f"; then
        WW_GESCHEITERT="$WW_GESCHEITERT $f"
        echo "<WARNING> $f liess sich nicht sichern (Platz auf der Karte? Schreibrecht?) - die bisherige"
        echo "<WARNING> Sicherung bleibt unveraendert stehen: $SICHER/$PFOLDER.backup.$f"
    fi
done

# Ist diese Datei gueltiges JSON mit mindestens einem Eintrag? Wortgleich mit
# postinstall.sh - die beiden Skripte muessen dieselbe Frage gleich
# beantworten.
#
# Warum nicht ww_hat_wert(): fuer die drei Datendateien gibt es keinen festen
# Schluesselnamen, den man abfragen koennte - geraetenummern.json fuehrt die
# Geraetekennungen selbst als Schluessel, laeufe.json eine Liste. Gefragt wird
# deshalb nach dem, was sie gemeinsam haben: lesbares JSON, das etwas enthaelt.
ww_json_traegt() {
    D=$1
    [ -f "$D" ] || return 1
    if command -v php >/dev/null 2>&1; then
        php -r '$d=json_decode((string)@file_get_contents($argv[1]),true); exit((is_array($d) && count($d) > 0) ? 0 : 1);' "$D" >/dev/null 2>&1
        return $?
    fi
    echo "<INFO> Kein PHP gefunden - die Datendatei wird nur ueberschlaegig geprueft."
    # Schwaecherer Ersatz: nicht leer, nicht das leere Objekt, und sie endet
    # auf eine schliessende Klammer. Erkennt die uebliche abgeschnittene
    # Datei, aber nicht eine, die zufaellig hinter einem verschachtelten
    # Block endet.
    I=$(tr -d ' \t\n\r' < "$D" 2>/dev/null)
    case "$I" in
        ''|'{}'|'[]') return 1 ;;
    esac
    case "$I" in
        *'}'|*']') return 0 ;;
    esac
    return 1
}

# Daten, die ein Upgrade sonst nicht ueberleben
#
# Bauliste I2 (Entscheidung Nr. 1, letzter Satz; 02.10.2026): ein Bestand aus
# einem FRUEHEREN Vorgang wird weggeraeumt, BEVOR der neue angelegt wird - bei
# einem Upgrade wird nie ein alter Bestand eingespielt. Bis 0.9.36 blieb
# .backup.token.json nach dem Upgrade liegen; drueckte der Bediener danach
# "Anmeldung neu erzwingen", holte das naechste Update die verworfene
# Anmeldung zurueck (weissware_agenten/installer I2, Fall A2). Fehlt die
# Quelle, gibt es also auch keine Sicherung. Die Wache "eine abgeschnittene
# Datei verdraengt die heile Sicherung nicht" galt fuer einen Bestand aus
# einem frueheren Lauf und entfaellt damit: eine unlesbare Quelle wird nicht
# gesichert, und das Protokoll sagt es.
for f in token.json geraetenummern.json laeufe.json; do
    BK="$SICHER/$PFOLDER.backup.$f"
    rm -f "$BK" "$BK.neu" 2>/dev/null
    [ -f "$PDATA/$f" ] || continue
    if ! ww_json_traegt "$PDATA/$f"; then
        echo "<WARNING> $f traegt keinen lesbaren Inhalt - es wird nicht gesichert und nach"
        echo "<WARNING> dem Upgrade nicht zurueckgespielt."
        continue
    fi
    if ! ww_sichern "$PDATA/$f" "$BK"; then
        WW_GESCHEITERT="$WW_GESCHEITERT $f"
        echo "<WARNING> $f liess sich nicht sichern (Platz auf der Karte? Schreibrecht?)."
        echo "<WARNING> Abhilfe: Platz schaffen und das Upgrade wiederholen."
    fi
done

# Beide Geheimnisdateien auf 0600 - weissware.json traegt das Aktionstoken,
# mit dem der Endpunkt schaltende Befehle annimmt, token.json die Anmeldung.
# ---------- 4b. Laufzeitdaten herausretten (Gruppe 44, 0.9.44) ----------
# Bis 0.9.43 gingen nur token.json, geraetenummern.json und laeufe.json (oben) ueber ein Update. Bestandsaufnahme
# aller Dateien, die Dienst, Oberflaeche, Bruecke und Sprachmodul in data/plugins/<ordner>/ schreiben (Bericht
# Gruppe 44). Zusaetzlich gerettet wird, was nach dem Update gebraucht wird:
#   loxone.json                 der zuletzt abgelegte Stand - der Dienst beginnt damit (stand_laden(), Bauliste C6):
#                               getrennte Geraete behalten ihre Zustaende, ALTER springt nicht auf -1
#   entfernt.json               entfernte Geraete (Bauliste M2) - sonst antwortet HTTP GERAET_UNBEKANNT statt
#                               GERAET_ENTFERNT und das Abraeumen ihrer retained Themen begaenne neu
#   mqtt_praefixe_geraeumt.json abgeraeumte fruehere MQTT-Praefixe (Merker, Nachlesen beim Broker)
#   retain_ts_geraeumt          Merker der einmaligen Altwert-Abraeumung (ALTWERTE_LOESCHEN)
#   ansage_stand.json           Stand der Ansage "Geraet fertig" - sonst kaeme die Meldung nach dem Update erneut
#   auto.json                   die Startlogik je Geraet (Freigabe, Frist, erledigt) - sonst startete ein Geraet nach
#                               dem Update ein zweites Mal in derselben Freigabe
# Bewusst NICHT: cache.json, zustand.json (entstehen im naechsten Lauf), dienst.pid, dienst.lock, start.lock,
# token.lock, soll_laufen (dafuer .backup.lief), wache_* (Laufzeit des alten Waechters), befehle/ und antworten/
# (ein Befehl von vor dem Update soll danach nicht mehr laufen; auch die Bruecke befehle/zustand.json,
# waechter.json, waechter.lock), hc_anmeldung.json und miele_code (eine Anmeldung gilt Minuten), einmalmeldung.json,
# endpunkt_pruefung.json, .meldung_* (kurzlebig), <art>_letzte.json (Ergebnis der letzten Ansage fuer den Reiter).
# Bauart BYD 0.9.29: unter .neu packen, Zahl der Eintraege gegen die Liste halten, dann umbenennen; die vorhandene
# Sicherung faellt erst, wenn die neue steht; ohne Datenordner (zweiter Anlauf) bleibt sie; ohne Marke vor diesem
# Lauf stammt eine liegende aus einem frueheren Vorgang und geht nach .alt. Der Name liegt NEBEN dem Konfigordner.
DSICHERUNG="$SICHER/$PFOLDER.backup.daten.tar"
DNEU="$DSICHERUNG.neu"
rm -f "$DNEU" 2>/dev/null
WW_DLISTE=""
for f in loxone.json entfernt.json mqtt_praefixe_geraeumt.json retain_ts_geraeumt ansage_stand.json auto.json; do
    [ -f "$PDATA/$f" ] && [ ! -L "$PDATA/$f" ] && WW_DLISTE="$WW_DLISTE $f"
done
if [ -n "$WW_DLISTE" ]; then
    WW_DSOLL=$(echo $WW_DLISTE | wc -w | tr -d ' ')
    if command -v tar >/dev/null 2>&1 \
       && ( umask 077; tar -cf "$DNEU" -C "$PDATA" $WW_DLISTE ) 2>/dev/null \
       && [ "$(tar -tf "$DNEU" 2>/dev/null | grep -c .)" = "$WW_DSOLL" ] \
       && mv -f "$DNEU" "$DSICHERUNG" 2>/dev/null; then
        chmod 600 "$DSICHERUNG" 2>/dev/null
        echo "<OK> Laufzeitdaten gesichert:$WW_DLISTE - sie werden nach dem Update zurueckgespielt."
    else
        rm -f "$DNEU" 2>/dev/null
        WW_GESCHEITERT="$WW_GESCHEITERT daten.tar"
        if [ -f "$DSICHERUNG" ]; then
            echo "<WARNING> Die Laufzeitdaten liessen sich nicht neu sichern; die vorhandene Sicherung bleibt: $DSICHERUNG"
        else
            echo "<WARNING> Die Laufzeitdaten (Stand, Merker, Startlogik) liessen sich nicht sichern."
        fi
    fi
elif [ -f "$DSICHERUNG" ] && [ "$WW_VORHER_MARKE" = "1" ]; then
    echo "<INFO> Im Datenordner liegen keine Laufzeitdaten, wohl aber die Sicherung eines frueheren, nicht zu"
    echo "<INFO> Ende gebrachten Updates - sie bleibt und wird nach dem Update zurueckgespielt: $DSICHERUNG"
elif [ -f "$DSICHERUNG" ]; then
    rm -f "${DSICHERUNG:?}.alt" 2>/dev/null
    if mv -f "$DSICHERUNG" "$DSICHERUNG.alt" 2>/dev/null; then
        chmod 600 "$DSICHERUNG.alt" 2>/dev/null
        echo "<WARNING> Gesicherte Laufzeitdaten aus einem frueheren Vorgang werden NICHT eingespielt und liegen"
        echo "<WARNING> beiseite: $DSICHERUNG.alt (die Deinstallation raeumt sie ab)."
    else
        echo "<WARNING> Gesicherte Laufzeitdaten aus einem frueheren Vorgang liessen sich nicht beiseitelegen: $DSICHERUNG"
    fi
fi

# Gruppe 44 (0.9.44): die Befehlsbruecke anhalten - der Waechter startet sie nach dem Update wieder, wenn der Haken
# gesetzt ist. Die Marke .upgrade_laeuft (oben) haelt ihn bis dahin an.
BBSH="$BASE/bin/plugins/$PFOLDER/befehlsbruecke.sh"
if [ -f "$BBSH" ]; then
    if bash "$BBSH" stop >/dev/null 2>&1; then
        echo "<INFO> Befehlsbruecke angehalten (der Waechter startet sie nach dem Update, wenn der Haken gesetzt ist)."
    else
        echo "<INFO> Befehlsbruecke: stop meldete einen Fehler - sie lief vermutlich nicht."
    fi
else
    echo "<INFO> Keine Befehlsbruecke installiert (Fassung vor 0.9.44) - nichts anzuhalten."
fi

for f in zugang.json weissware.json token.json; do
    chmod 600 "$SICHER/$PFOLDER.backup.$f" 2>/dev/null || true
done
# "abgeschlossen" nur, wenn jede Sicherung traegt (Bauliste I3).
if [ -n "$WW_GESCHEITERT" ]; then
    # 05.11.2026: bis hierher exit 0 - der Purge loeschte das Original.
    echo "<FAIL> Nicht gesichert:$WW_GESCHEITERT - die Aktualisierung wird abgebrochen, damit der Purge die Originale nicht loescht."
    echo "<FAIL> Die bisherige Fassung bleibt installiert. Bitte Platz und Rechte unter $SICHER pruefen."
    [ "$WW_VORHER_MARKE" = 1 ] || rm -f "$MARKE" 2>/dev/null
    [ -f "$SICHER/$PFOLDER.backup.lief" ] && : > "$PDATA/soll_laufen"
    exit 2
fi
echo "<OK> preupgrade abgeschlossen."
# Baustein upgrade_daten.sh 1.1.0 (15.11.2026): was dieses Update bewusst NICHT ueberlebt - befehle/ und
# antworten/ (ein Auftrag oder eine Antwort von vor dem Update soll danach nicht mehr wirken; mit Baustein 1.0.0
# kam ein vier Sekunden alter Auftrag zurueck, der Dienst verwirft erst ab 60 s), hc_anmeldung.json und
# miele_code (eine begonnene Anmeldung gilt Minuten; geschrieben von weissware.py bzw. ww_miele_code_ablegen()).
# Alles andere im Datenordner traegt der Baustein ueber das Update.
UPGD_OHNE="befehle antworten hc_anmeldung.json miele_code"
# Der Fehlerweg, wenn der Baustein den Datenordner nicht sichern kann: die Aktualisierung bricht ab, die
# bisherige Fassung bleibt installiert - und der Dienstmerker kommt zurueck wie im eigenen Fehlerweg oben,
# sonst bliebe der Dienst aus (bin/dienst.sh, Zweig waechter, startet nur mit soll_laufen). Die Marke
# entfernt der Baustein selbst, bevor er diese Funktion ruft.
upgd_bei_fehler() {
    if [ -f "$SICHER/$PFOLDER.backup.lief" ]; then
        : > "$PDATA/soll_laufen"
        echo "<INFO> Der Dienst lief vor dem Update - der Merker soll_laufen ist wieder gesetzt, der Waechter im Minutentakt startet ihn."
    fi
    return 0
}
# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): den ganzen Datenordner
# [upgrade_daten] neben den Ordner sichern; misslingt das, bricht die Aktualisierung mit Rueckgabe 2 ab.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_sichern "$UPGD_ORDNER" "$UPGD_WURZEL" || exit 2
else
    echo "<FAIL> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - die Aktualisierung wird abgebrochen,"
    echo "<FAIL> die bisherige Fassung bleibt installiert."
    exit 2
fi
exit 0
