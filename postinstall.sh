#!/bin/bash
# Weissware Cloud - postinstall
# command <TEMPFOLDER> <NAME> <FOLDER> <VERSION> <BASEFOLDER>
#
# Legt an: Konfigurations-, Daten- und Logordner, die Zugangsdatei mit Rechten
# 0600 und die virtuelle Python-Umgebung.
#
# Dieses Plugin braucht genau EINE fremde Bibliothek: requests. Alle drei
# Anbieter (Home Connect, Miele, SmartThings) werden ueber ihre dokumentierten
# REST-Schnittstellen angesprochen. Grund: die verbreiteten fertigen Pakete
# verlangen ein Python, das es auf keinem LoxBerry gibt - aiohomeconnect ab
# 0.31 verlangt 3.13, pymiele ab 0.6.2 sogar 3.14. So laeuft das Plugin ab
# Python 3.9, also auf Debian 12 UND 13.
#
# WICHTIG (PEP 668): Debian 12/13 kennzeichnen die System-Python-Umgebung als
# extern verwaltet. Ein systemweites "pip3 install" wird abgewiesen - auch mit
# --user, auch als root. Deshalb eine eigene venv, und der Shebang der Skripte
# zeigt direkt darauf. JEDER Rueckgabewert wird geprueft.

# [upgrade_daten] Gemeinsamer Baustein (Werkzeuge/gemeinsam/upgrade_daten.sh): vor allem anderen den Datenordner
# [upgrade_daten] aus der Sicherung von preupgrade.sh zurueckspielen, ohne eine Datei der neuen Installation zu
# [upgrade_daten] ueberschreiben. Ohne Sicherung (Neuinstallation) geschieht still nichts.
if [ -f "$(dirname "$0")/upgrade_daten.sh" ] && . "$(dirname "$0")/upgrade_daten.sh"; then
    upgrade_daten_zurueck "$3" "$5" "$(dirname "$0")" || :
else
    echo "<WARNING> Der Baustein upgrade_daten.sh fehlt neben $(basename "$0") - der Datenordner wurde nicht zurueckgespielt."
fi

ARGV3=$3
ARGV5=$5
PFOLDER="${ARGV3:-weissware}"
BASE="${ARGV5:-$LBHOMEDIR}"
# Ohne brauchbares $5/LBHOMEDIR wird aufwaerts GESUCHT, nicht gerechnet:
# Wurzel ist, was config/plugins, data/plugins UND config/system/general.json
# traegt (Regeln/06) - dieselbe Regel wie in uninstall/uninstall. Bis 0.9.28
# stand hier BASE=$(cd "$SELF/../.."), ungeprueft. Gemessen am 19.09.2026 in
# WSL (Pruefung-Weissware-0.9.29, messe_h2.sh): abgelegt unter
# <fremd>/pruef/weissware/ legte das Skript in <fremd> (ohne general.json)
# data/, log/ und config/plugins/weissware an und stellte dort eine
# weissware.json aus dessen Sicherung wieder her (Fall I1); abgelegt tief
# unter einer echten Wurzel richtete es alles zwei Ebenen ueber sich ein,
# nicht in der Wurzel (Fall I3). Ohne Wurzel wird nichts angelegt.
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
    echo "<WARNING> Es wurde kein LoxBerry-Wurzelverzeichnis gefunden - nichts angelegt, nichts eingerichtet."
    exit 1
fi

PBIN="$BASE/bin/plugins/$PFOLDER"
PDATA="$BASE/data/plugins/$PFOLDER"
PLOG="$BASE/log/plugins/$PFOLDER"
PCONFIG="$BASE/config/plugins/$PFOLDER"
VENV="$PBIN/venv"

# ---------- Die Marke "Aktualisierung laeuft" faellt hier ----------
# preupgrade.sh legt sie als Erstes an (data/plugins/<ordner>.upgrade_laeuft);
# solange sie liegt, startet bin/dienst.sh keinen Dienst.
#
# Warum hier und nicht in postupgrade.sh: postupgrade.sh ruft nur dieses
# Skript ein zweites Mal auf. Der Dienststart steht HIER, weiter unten - und
# die Marke muss NACH ihm fallen, nicht davor: zwischen dem "touch
# soll_laufen" in bin/dienst.sh und dem Schreiben der PID-Datei ist ein
# Fenster offen, in dem der Minutentakt denselben Dienst ein zweites Mal
# startet, sobald die Marke weg ist. Der eigene Start bekommt deshalb die
# Ausnahme WW_START_TROTZ_MARKE=1. In WSL gegen eine Waechterschleife ohne
# Pause gemessen (Pruefung-Weissware-0.9.27, messe_reihenfolge.sh): ohne
# Marke in 3 von 200 Durchgaengen zwei oder drei Dienste, Marke vor dem
# Start 1 von 100, Marke nach dem Start 0 von 100.
#
# Entfernt wird sie ueber einen trap auf EXIT, nicht am Dateiende: dieses
# Skript steigt an mehreren Stellen mit "exit 1" aus (Python, venv, pip). Ohne
# trap bliebe der Dienst nach einer gescheiterten Installation eine Stunde
# gesperrt, ohne dass irgendwo stuende, warum (Fall C13).
MARKE="$BASE/data/plugins/$PFOLDER.upgrade_laeuft"
ww_marke_weg() { rm -f "$MARKE"; }
trap ww_marke_weg EXIT

# ---------- Nur einmal je Einbau (Bauliste I5, Regeln/06) ----------
# LoxBerry ruft beim Upgrade postinstall UND postupgrade auf, und
# postupgrade.sh leitet hierher weiter. Bis 0.9.36 lief dieses Skript zweimal:
# der zweite Lauf meldete "Der Dienst lief vor dem Upgrade nicht und wurde nicht
# gestartet", obwohl der erste ihn gerade gestartet hatte (weissware_agenten/
# installer I5, Fall L). Der Merker traegt Auspackordner ($1) UND Fassung ($4) -
# ein spaeterer Einbau hat eine andere Kennung. Er liegt im Datenordner (den
# purge_installation bei jedem Upgrade abraeumt) und wird erst am Ende eines
# GELUNGENEN Laufs geschrieben: bricht der erste ab, holt der zweite nach.
EINBAU="$PDATA/.postinstall_lauf"
KENNUNG="$(basename "${1:-ohne-tempordner}")|${4:-ohne-fassung}"
if [ -f "$EINBAU" ] && [ "$(cat "$EINBAU" 2>/dev/null)" = "$KENNUNG" ]; then
    echo "<INFO> postinstall lief in diesem Einbau bereits - der zweite Aufruf"
    echo "<INFO> aus postupgrade.sh wird uebersprungen."
    exit 0
fi

# ---------- Neuinstallation oder Aktualisierung? (Bauliste I1) ----------
# Entscheidung des Hausherrn vom 29.09.2026 (Nr. 1): zurueckgespielt wird nur
# bei einer AKTUALISIERUNG, erkannt an der Marke aus preupgrade.sh - ohne
# Altersvergleich (die 3600 s gelten nur fuer die Startsperre des Dienstes).
# Bei einer Neuinstallation hat preinstall.sh liegengebliebene Sicherungen
# schon nach <name>.alt gelegt; der Zweig unten ist der Rueckfall fuer einen
# Installer, der preinstall.sh nicht kennt, und schweigt sonst.
WW_MARKE=0
[ -f "$MARKE" ] && WW_MARKE=1
# Scheitert der erste Lauf (Python, venv, pip), ist die Marke fort; der zweite aus postupgrade.sh ist trotzdem eine Aktualisierung.
WW_UPDATE="$PDATA/.postinstall_update"
[ "$(cat "$WW_UPDATE" 2>/dev/null)" = "$KENNUNG" ] && WW_MARKE=1
if [ "$WW_MARKE" != "1" ]; then
    WW_BEISEITE=""
    for ww_bk in "$BASE/config/plugins/$PFOLDER.backup.weissware.json" \
                 "$BASE/config/plugins/$PFOLDER.backup.zugang.json" \
                 "$BASE/config/plugins/$PFOLDER.backup.token.json" \
                 "$BASE/config/plugins/$PFOLDER.backup.geraetenummern.json" \
                 "$BASE/config/plugins/$PFOLDER.backup.laeufe.json" \
                 "$BASE/config/plugins/$PFOLDER.backup.daten.tar" \
                 "$BASE/config/plugins/$PFOLDER.backup.lief"; do
        [ -f "$ww_bk" ] || continue
        if mv -f "$ww_bk" "$ww_bk.alt" 2>/dev/null; then
            chmod 600 "$ww_bk.alt" 2>/dev/null
            WW_BEISEITE="$WW_BEISEITE $ww_bk.alt"
        else
            echo "<WARNING> $ww_bk liess sich nicht beiseitelegen. Sie wurde NICHT eingespielt,"
            echo "<WARNING> liegt aber noch da; bitte von Hand entfernen."
        fi
    done
    if [ -n "$WW_BEISEITE" ]; then
        echo "<WARNING> Neuinstallation: Einstellungen einer frueheren Installation wurden nicht"
        echo "<WARNING> uebernommen, sondern beiseitegelegt:$WW_BEISEITE"
    fi
fi

# Auf eine Fassung festgenagelt, damit eine Installation von heute morgen und
# eine von heute abend dasselbe ergeben.
REQUESTS="2.32.3"

mkdir -p "$PDATA" "$PLOG" "$PCONFIG" "$PDATA/befehle" "$PDATA/antworten" || {
    echo "<FAIL> Ordner konnten nicht angelegt werden."
    exit 1
}
chmod 755 "$PDATA" "$PLOG" "$PCONFIG" 2>/dev/null
[ "$WW_MARKE" = 1 ] && printf '%s' "$KENNUNG" 2>/dev/null > "$WW_UPDATE"

# ---------- Konfiguration ----------
[ -f "$PCONFIG/weissware.json" ] || echo '{}' > "$PCONFIG/weissware.json"
[ -f "$PCONFIG/zugang.json" ] || echo '{}' > "$PCONFIG/zugang.json"
chmod 600 "$PCONFIG/zugang.json"

# Ist diese Datei gueltiges JSON UND traegt sie darin mindestens einen der
# genannten Schluessel mit einem nicht leeren Wert? Wortgleich mit
# preupgrade.sh - die beiden Skripte muessen dieselbe Frage gleich
# beantworten.
#
# Bis 0.9.25 stand hier "[ ! -s "$CF" ] || [ "$INHALT" = "{}" ]" - ein
# Entscheid nach der FORM. Eine abgeschnittene weissware.json ist weder leer
# noch "{}"; sie wurde also NICHT zurueckgeholt, und der erste Aufruf der
# Oberflaeche wuerfelte danach ein neues Aktionstoken (Regeln/05; gemessen
# 18.09.2026, Pruefung-Weissware-0.9.25, Messstelle postinstall).
ww_hat_wert() {
    D=$1
    shift
    [ -f "$D" ] || return 1
    if command -v php >/dev/null 2>&1; then
        php -r '$d=json_decode((string)@file_get_contents($argv[1]),true); $rc=1; if (is_array($d)) { for ($i=2;$i<$argc;$i++) { $k=$argv[$i]; if (isset($d[$k]) && trim((string)$d[$k]) !== "") { $rc=0; break; } } } exit($rc);' "$D" "$@" >/dev/null 2>&1
        return $?
    fi
    echo "<INFO> Kein PHP gefunden - die Konfiguration wird nur ueberschlaegig geprueft."
    [ "$(tr -d ' \t\n\r' < "$D" 2>/dev/null | tail -c 1)" = "}" ] || return 1
    for k in "$@"; do
        if grep -q "\"$k\"[[:space:]]*:[[:space:]]*\"[^\"]\{1,\}\"" "$D" 2>/dev/null; then
            return 0
        fi
    done
    return 1
}

for f in weissware.json zugang.json; do
    BK="$BASE/config/plugins/$PFOLDER.backup.$f"
    CF="$PCONFIG/$f"
    # Nur bei einer Aktualisierung (Bauliste I1, Nr. 1).
    if [ "$WW_MARKE" != "1" ]; then continue; fi
    [ -f "$BK" ] || continue
    case "$f" in
        weissware.json) SCHLUESSEL="aktionstoken" ;;
        *)              SCHLUESSEL="hc_client_secret miele_client_secret st_token" ;;
    esac
    # Zurueckgeholt wird, wenn die Sicherung traegt und die Konfiguration
    # nicht. Der verdraengte Stand wird nicht weggeworfen: er liegt als
    # <datei>.kaputt daneben (0600 - es koennen Zugangsdaten darin stehen),
    # wie in ww_selbstheilung().
    # Home Connect kommt ohne Client Secret aus: Auch eine Sicherung nur mit Client-ID wird zurueckgeholt.
    [ "$f" = zugang.json ] && BKS="$SCHLUESSEL hc_client_id miele_client_id" || BKS=$SCHLUESSEL
    if ww_hat_wert "$BK" $BKS && ! ww_hat_wert "$CF" $SCHLUESSEL; then
        if [ -s "$CF" ] && [ "$(tr -d ' \t\n\r' < "$CF" 2>/dev/null)" != "{}" ]; then
            cp -p "$CF" "$CF.kaputt" 2>/dev/null && chmod 600 "$CF.kaputt" 2>/dev/null
            echo "<INFO> Der bisherige Inhalt von $f liegt als $f.kaputt daneben."
        fi
        cp -p "$BK" "$CF" && echo "<OK> $f aus Sicherung wiederhergestellt."
    fi
done
chmod 600 "$PCONFIG/zugang.json"
# Eine Zweitschrift aus lauter leeren Werten hielte der Healthcheck fuer verlorene Zugangsdaten.
ZWZ="$BASE/config/plugins/$PFOLDER.backup.zugang.json"
if [ -f "$ZWZ" ] && tr -d ' \t\r\n' < "$ZWZ" | grep -Eq '^\{("[a-z_]+":"",?)+\}$'; then
    rm -f "$ZWZ"
fi
# weissware.json traegt das Aktionstoken, mit dem der Endpunkt schaltende
# Befehle annimmt. Bis 0.9.17 bekam nur zugang.json 0600 - wer auf dem
# LoxBerry lesen durfte, konnte damit Geraete schalten.
chmod 600 "$PCONFIG/weissware.json"

# Gruppe 44 (0.9.44, G3): beim UPDATE (Marke .upgrade_laeuft) bekommt eine Konfiguration ohne endpunkt_ein den
# Wert 1 - der Bestand nutzt den HTTP-Weg und soll nach dem Update nichts verlieren. Eine Neuinstallation bleibt bei
# der Vorgabe 0 (Gateway V2 und Befehlsbruecke). Konfiguration UND Zweitschrift; Rechte bleiben; ein vorhandener
# Wert bleibt unangetastet; leere oder kaputte Dateien auch. Form BYD 0.9.29 (perl JSON::PP).
if [ "$WW_MARKE" = "1" ] && command -v perl >/dev/null 2>&1; then
    for f in "$PCONFIG/weissware.json" "$BASE/config/plugins/$PFOLDER.backup.weissware.json"; do
        [ -s "$f" ] && [ ! -L "$f" ] || continue
        perl -MJSON::PP -e '
            my $f = shift; local $/;
            open my $fh, "<", $f or exit 1; my $r = <$fh>; close $fh;
            my $d = eval { JSON::PP->new->decode($r) };
            exit 1 unless ref $d eq "HASH";
            exit 3 unless %$d;
            exit 3 if exists $d->{endpunkt_ein};
            $d->{endpunkt_ein} = 1;
            my $mode = (stat $f)[2] & 07777;
            my $t = "$f.g44.$$";
            umask 077;
            open my $o, ">", $t or exit 1;
            (print $o JSON::PP->new->pretty->canonical->encode($d)) or exit 1;
            close $o or exit 1;
            chmod $mode, $t;
            rename $t, $f or exit 1;
            exit 0;
        ' "$f"
        case $? in
            0) echo "<OK> $(basename "$f"): HTTP-Endpunkt bleibt eingeschaltet (endpunkt_ein = 1, Bestand)." ;;
            3) ;;
            *) echo "<INFO> $(basename "$f"): endpunkt_ein liess sich nicht ergaenzen - der Endpunkt ist aus,"
               echo "<INFO> bis er im Reiter MQTT eingeschaltet wird." ;;
        esac
    done
fi
chmod 600 "$PCONFIG/weissware.json"

# ---------- Daten aus dem Upgrade zuruecklegen ----------
# plugininstall.pl raeumt data/plugins/<ordner>/ beim Upgrade ab. preupgrade.sh
# hat diese drei Dateien danebengelegt; ohne sie waere nach jedem Update die
# Anmeldung an drei Herstellerclouds fort und die Geraetenummern - also die
# Adressen in Loxone - wuerden neu vergeben.
#
# Ist diese Datei gueltiges JSON mit mindestens einem Eintrag? Wortgleich mit
# preupgrade.sh - die beiden Skripte muessen dieselbe Frage gleich
# beantworten.
#
# Warum nicht ww_hat_wert(): fuer die drei Datendateien gibt es keinen festen
# Schluesselnamen, den man abfragen koennte - geraetenummern.json fuehrt die
# Geraetekennungen selbst als Schluessel, laeufe.json eine Liste. Gefragt wird
# deshalb nach dem, was sie gemeinsam haben: lesbares JSON, das etwas enthaelt.
#
# Bis 0.9.25 stand hier "[ -f "$BK" ] && [ ! -s "$DF" ]" - ein Entscheid nach
# der GROESSE. Eine abgeschnittene Datei ist nicht leer und bestand ihn.
# Gemessen 18.09.2026 (Bestand-2026-09-18/klasse-C, Fall 10; nachgestellt in
# Pruefung-Weissware-0.9.26, Faelle C1 bis C3): die Anmeldung an drei
# Herstellerclouds wurde nicht zurueckgeholt, und die Geraetenummern - also
# die Adressen in Loxone - wurden neu vergeben.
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

for f in token.json geraetenummern.json laeufe.json; do
    BK="$BASE/config/plugins/$PFOLDER.backup.$f"
    DF="$PDATA/$f"
    # Nur bei einer Aktualisierung (Bauliste I1, Nr. 1).
    if [ "$WW_MARKE" != "1" ]; then continue; fi
    # Zurueckgeholt wird, wenn die Sicherung Inhalt traegt und der Datenstand
    # nicht. Der verdraengte Stand wird nicht weggeworfen: er liegt als
    # <datei>.kaputt daneben (0600 - in token.json steht ein gueltiger Zugang
    # zu drei Herstellerclouds), wie in ww_selbstheilung().
    if ww_json_traegt "$BK" && ! ww_json_traegt "$DF"; then
        if [ -s "$DF" ]; then
            cp -p "$DF" "$DF.kaputt" 2>/dev/null && chmod 600 "$DF.kaputt" 2>/dev/null
            echo "<INFO> Der bisherige Inhalt von $f liegt als $f.kaputt daneben."
        fi
        cp -p "$BK" "$DF" && echo "<OK> $f aus Sicherung wiederhergestellt."
    fi
done
chmod 600 "$PDATA/token.json" 2>/dev/null || true

# ---------- Laufzeitdaten zurueckspielen (Gruppe 44, 0.9.44) ----------
# preupgrade.sh (Schritt 4b) hat Stand, Merker, Ansagestand und Startlogik neben den Konfigordner gelegt. Zurueck
# kommen NUR Namen dieser festen Liste (die Sicherung bestimmt nicht, was geschrieben wird), nur bei einem Update
# (Marke) und nur, was im Datenordner fehlt. Erst wenn alles angekommen ist, geht die Sicherung weg.
DSICHERUNG="$BASE/config/plugins/$PFOLDER.backup.daten.tar"
if [ "$WW_MARKE" = "1" ] && [ -f "$DSICHERUNG" ] && [ ! -L "$DSICHERUNG" ] && [ -s "$DSICHERUNG" ]; then
    if ! command -v tar >/dev/null 2>&1; then
        echo "<INFO> tar fehlt - die gesicherten Laufzeitdaten bleiben liegen unter $DSICHERUNG"
    else
        WW_DINHALT=$(tar -tf "$DSICHERUNG" 2>/dev/null)
        WW_DZURUECK=""
        WW_DFEHL=0
        for f in loxone.json entfernt.json mqtt_praefixe_geraeumt.json retain_ts_geraeumt ansage_stand.json auto.json; do
            printf '%s\n' "$WW_DINHALT" | grep -qx "$f" || continue
            if [ -e "$PDATA/$f" ] || [ -L "$PDATA/$f" ]; then
                continue
            fi
            if tar -xpf "$DSICHERUNG" -C "$PDATA" "$f" 2>/dev/null && [ -f "$PDATA/$f" ] && [ ! -L "$PDATA/$f" ]; then
                chmod 600 "$PDATA/$f" 2>/dev/null
                WW_DZURUECK="$WW_DZURUECK $f"
            else
                WW_DFEHL=1
            fi
        done
        if [ "$WW_DFEHL" = 0 ]; then
            [ -n "$WW_DZURUECK" ] && echo "<OK> Laufzeitdaten zurueckgespielt:$WW_DZURUECK"
            rm -f "$DSICHERUNG"
        else
            echo "<INFO> Nicht alle gesicherten Laufzeitdaten liessen sich zurueckspielen; die Sicherung"
            echo "<INFO> bleibt liegen unter $DSICHERUNG"
        fi
    fi
fi

# ---------- Python suchen ----------
PY=""
for k in python3.13 python3.12 python3.11 python3.10 python3.9; do
    if command -v "$k" >/dev/null 2>&1; then PY="$k"; break; fi
done
if [ -z "$PY" ] && command -v python3 >/dev/null 2>&1; then
    if python3 -c 'import sys; sys.exit(0 if sys.version_info >= (3,9) else 1)'; then
        PY="python3"
    fi
fi
if [ -z "$PY" ]; then
    HAVE=$(python3 -V 2>&1 || echo "kein python3")
    echo "<FAIL> Es wurde kein Python 3.9 oder neuer gefunden (gefunden: $HAVE)."
    echo "<FAIL> Das Plugin bleibt installiert, der Dienst kann aber nicht starten."
    exit 1
fi
echo "<INFO> Verwendetes Python: $PY ($($PY -V 2>&1))"

# ---------- virtuelle Umgebung ----------
BRAUCHBAR=0
if [ -x "$VENV/bin/python3" ]; then
    if "$VENV/bin/python3" -c 'import sys; sys.exit(0 if sys.version_info >= (3,9) else 1)' 2>/dev/null; then
        BRAUCHBAR=1
    fi
fi
if [ "$BRAUCHBAR" -eq 0 ]; then
    rm -rf "$VENV"
    if ! "$PY" -m venv "$VENV"; then
        echo "<FAIL> Virtuelle Umgebung konnte nicht angelegt werden ($VENV)."
        echo "<FAIL> Fehlt das Paket python3-venv? (apt install python3-venv)"
        exit 1
    fi
    echo "<OK> Virtuelle Umgebung angelegt: $VENV"
fi
if [ ! -x "$VENV/bin/python3" ]; then
    echo "<FAIL> $VENV/bin/python3 fehlt - Abbruch."
    exit 1
fi

timeout 900 "$VENV/bin/python3" -m pip install --disable-pip-version-check --upgrade pip setuptools wheel >/dev/null 2>&1 || \
    echo "<INFO> pip liess sich nicht aktualisieren - wird mit der vorhandenen Fassung versucht."

echo "<INFO> Installiere requests $REQUESTS (benoetigt eine Internetverbindung) ..."
if ! timeout 2400 "$VENV/bin/python3" -m pip install --disable-pip-version-check --no-cache-dir "requests==$REQUESTS"; then
    echo "<INFO> Feste Fassung nicht installierbar - versuche die neueste."
    if ! timeout 2400 "$VENV/bin/python3" -m pip install --disable-pip-version-check --no-cache-dir "requests"; then
        echo "<FAIL> requests konnte nicht installiert werden."
        echo "<FAIL> Haeufigste Ursachen: keine Internetverbindung, oder PyPI war"
        echo "<FAIL> nicht erreichbar."
        exit 1
    fi
    echo "<INFO> ERSATZWEG: Es wurde die neueste Fassung statt $REQUESTS installiert."
fi

if ! "$VENV/bin/python3" -c 'import requests' 2>/dev/null; then
    echo "<FAIL> requests ist installiert, laesst sich aber nicht laden."
    exit 1
fi
IST=$("$VENV/bin/python3" -c 'import requests; print(requests.__version__)' 2>/dev/null || echo "unbekannt")
echo "<OK> requests geladen, Fassung $IST"

# ---------- Rechte ----------
chmod 755 "$PBIN/weissware.py" 2>/dev/null
chmod 755 "$PBIN/dienst.sh" 2>/dev/null
# Gruppe 44: Healthcheck (sbin/healthcheck.pl ruft die Datei direkt) und Befehlsbruecke.
chmod 755 "$PBIN/healthcheck" "$PBIN/befehlsbruecke.sh" 2>/dev/null
chown -R loxberry:loxberry "$PBIN" "$PDATA" "$PLOG" "$PCONFIG" 2>/dev/null
chmod 600 "$PCONFIG/zugang.json"
chmod 600 "$PDATA/token.json" 2>/dev/null

# ---------- Dienst wieder anwerfen ----------
# Der Merker stammt aus preupgrade.sh und sagt, dass der Dienst vor dem
# Upgrade laufen sollte. Bis 0.9.17 gab es ihn nicht: nach jedem Auto-Update
# lag das Plugin still, bis jemand von Hand auf "Dienst starten" drueckte -
# und weil 'soll_laufen' im abgeraeumten Datenordner lag, griff auch der
# minuetliche Waechter nicht.
LIEF="$BASE/config/plugins/$PFOLDER.backup.lief"
# Liegt die Marke, laeuft gerade ein Upgrade: dann darf hier KEIN Dienst mehr
# laufen - auch keiner ohne PID-Datei, die hat purge_installation mit dem
# Datenordner geloescht. Gemessen (Pruefung-Weissware-0.9.27, Fall R4): ein
# Knopfdruck "Dienst starten" zwischen preupgrade.sh und purge_installation -
# dort ist noch die ALTE Fassung installiert, die keine Marke kennt - liess
# einen Dienst ohne PID-Datei zurueck, und nach dem Upgrade liefen zwei.
# bin/dienst.sh stop beendet seit dieser Fassung auch Dienste ohne PID-Datei,
# argumentweise (waisen_beenden).
if [ -f "$MARKE" ] && [ -x "$PBIN/dienst.sh" ]; then
    GESCHEITERT=$(cat "$PDATA/start_gescheitert" 2>/dev/null)
    WW_HALT=$("$PBIN/dienst.sh" stop 2>&1)
    [ -z "$GESCHEITERT" ] || echo "$GESCHEITERT" > "$PDATA/start_gescheitert"
    case "$WW_HALT" in
        angehalten*) echo "<INFO> Waehrend des Upgrades lief ein Dienst: $WW_HALT" ;;
    esac
fi
DIENST_LIEF=0
if [ "$WW_MARKE" = "1" ] && [ -f "$LIEF" ]; then
    DIENST_LIEF=1
    if [ -x "$PBIN/dienst.sh" ] && WW_START_TROTZ_MARKE=1 "$PBIN/dienst.sh" start >/dev/null 2>&1; then
        echo "<OK> Der Dienst wurde wieder gestartet."
    else
        echo "<INFO> Der Dienst lief vor dem Upgrade, liess sich aber nicht"
        echo "<INFO> starten. Bitte im Reiter Einstellungen nachsehen."
    fi
    rm -f "$LIEF"
fi

# ---------- Schlusszeile ----------
# Dieses Skript laeuft bei der Erstinstallation UND bei jedem Upgrade
# (plugininstall.pl uebergibt kein Kennzeichen). Bis 0.9.30 standen hier nach
# jedem Upgrade die "Naechsten Schritte" samt "Zugangsdaten eintragen",
# obwohl sie oben gerade zurueckgespielt worden waren - wer das liest, haelt
# sie fuer verloren, und der Fall, in dem sie es wirklich sind, sieht
# genauso aus.
# Entschieden wird nach dem INHALT von zugang.json nach dem Zurueckspielen,
# mit derselben Pruefung wie fuer die Sicherung oben (ww_hat_wert mit
# hc_client_secret, miele_client_secret, st_token), nicht nach der
# Upgrade-Marke. Traegt die Datei keines davon, erscheint die Anleitung.
# Gemessen am 24.09.2026: Pruefung-Weissware-0.9.31/postinstall_hinweis.md.
if ww_hat_wert "$PCONFIG/zugang.json" hc_client_id hc_client_secret miele_client_id miele_client_secret st_token; then
    echo "<OK> Aktualisierung abgeschlossen, Einstellungen uebernommen (Zugangsdaten vorhanden)."
    if [ "$DIENST_LIEF" = 0 ]; then
        echo "<INFO> Der Dienst lief vor dem Upgrade nicht und wurde nicht gestartet"
        echo "<INFO> (Reiter Einstellungen)."
    fi
else
    echo "<OK> Installation abgeschlossen."
    echo "<INFO> Naechste Schritte in der Plugin-Oberflaeche, Reiter Einstellungen:"
    echo "<INFO>   1. Anbieter einschalten, die Sie haben"
    echo "<INFO>   2. Zugangsdaten eintragen (Home Connect und Miele brauchen ein"
    echo "<INFO>      kostenloses Entwicklerkonto), speichern"
    echo "<INFO>   3. Anmelden (Home Connect ueber Code, Miele ueber Browser)"
    echo "<INFO>   4. Dienst starten"
fi
# Einbau-Merker (I5) erst am Ende eines gelungenen Laufs.
printf '%s' "$KENNUNG" > "$EINBAU" 2>/dev/null || true
rm -f "$WW_UPDATE"
exit 0
