#!REPLACELBPBINDIR/venv/bin/python3
"""Weissware Cloud - Abrufdienst fuer LoxBerry.

Bindet vernetzte Hausgeraete dreier Oekosysteme an Loxone an und bringt sie auf
EIN gemeinsames Modell:

    Home Connect   Bosch, Siemens, Neff, Gaggenau, Constructa
    Miele          Miele@home ueber die 3rd-Party-API
    SmartThings    Samsung (mit Vorbehalt, siehe unten)

Warum ohne fertige Bibliothek: Die verbreiteten Pakete verlangen ein Python,
das es auf keinem LoxBerry gibt - aiohomeconnect ab 0.31 verlangt 3.13,
pymiele ab 0.6.2 sogar 3.14; Debian 12 liefert 3.11, Debian 13 liefert 3.13.
Alle drei Schnittstellen sind dokumentierte OAuth2-REST-Schnittstellen; der
eigene Zugriff laeuft ab Python 3.9, reicht jeden Rohwert unveraendert weiter
und laesst Token-Erneuerung und Takt selbst steuern.

Herkunft der Angaben: Endpunkte, Datenfelder und Antwortformen stammen aus den
Entwicklerdokumentationen (Home Connect api-docs.home-connect.com, Miele
developer.miele.com, SmartThings developer.smartthings.com), abgerufen am
06.08.2026. Sie sind NICHT an einem Geraet nachgemessen - wo geraten werden
musste, steht es im Kommentar.

Drei Aufgaben, drei Dateien - dieses Skript ist der Dienst. Die Oberflaeche
(webfrontend/htmlauth/index.php) und der Miniserver-Endpunkt
(webfrontend/html/index.php) rufen es nie direkt auf, sondern lesen den
Zwischenspeicher beziehungsweise legen Befehle ab.

Aufrufe:
    weissware.py                 Dienst (Dauerbetrieb)
    weissware.py --einmal        ein einzelner Abruf, dann Ende
    weissware.py --selbsttest    Pruefungen ohne Netz, Ausgabe als Klartext
"""

from __future__ import annotations

import json
import uhrabgleich  # gemeinsames Uhrmodul (Frage 95), Abschrift bin/uhrabgleich.py
from meld_merker import merker_lesen, merker_ort, merker_schreiben  # Abschrift bin/meld_merker.py
import logging
import os
import re
import signal
import socket
import sys
import time
from logging.handlers import RotatingFileHandler
from pathlib import Path


def lb_wurzel_ermitteln():
    """Den LoxBerry-Wurzelordner ohne festen Systempfad bestimmen.

    Vom eigenen Ablageort aufwaerts, bis ein Verzeichnis gefunden ist, das
    config/plugins, webfrontend UND config/system/general.json enthaelt.
    Trifft die uebliche Installation genauso wie eine an einem anderen Ort.

    general.json unterscheidet einen LoxBerry von einem Rest aus
    Pruefstaenden: ein LoxBerry hat sie immer, ein solcher Rest nie
    (Regeln/06). Ohne sie galt ein fremder Baum mit config/plugins und
    webfrontend als Wurzel (gemessen am 18.09.2026 in WSL,
    Pruefung-Weissware-0.9.28, Faelle F4 und F5).
    """
    d = os.path.dirname(os.path.abspath(__file__))
    for _ in range(8):
        if os.path.isdir(os.path.join(d, "config", "plugins")) \
                and os.path.isdir(os.path.join(d, "webfrontend")) \
                and os.path.isfile(os.path.join(d, "config", "system", "general.json")):
            return d
        eltern = os.path.dirname(d)
        if eltern == d:
            break
        d = eltern
    return ""


def mqtt_wert_saeubern(wert):
    """Einen Wert fuer den UDP-Eingang des MQTT-Gateways unschaedlich machen.

    Das Gateway liest zeilenweise. Ein Zeilenumbruch im Wert zerlegt die
    Uebertragung, und aus den Bruchstuecken bildet das Gateway erfundene
    Themen. Ein Tabulator schadet ebenso, weil Leerzeichen Thema und Wert
    trennt.
    """
    text = str(wert)
    for zeichen in ("\r\n", "\r", "\n", "\t"):
        text = text.replace(zeichen, " ")
    while "  " in text:
        text = text.replace("  ", " ")
    return text.strip()


# ---------------------------------------------------------------------------
# Wurzel und Ordnername werden GELESEN, nicht geraten.
#
# Nicht ueber LoxBerry::System: das leitet den Pluginordner aus dem Aufrufort
# ab und liefert bei einem Start aus postinstall.sh oder aus dem Cron ueberall
# Leerstring.
#
# Bis 0.9.25 stand hier "LBHOME = SELF.parents[2]" und "PNAME = SELF.name" -
# beides aus dem Ablageort, und ein GESETZTES $LBHOMEDIR wurde dabei
# uebergangen. Am 18.09.2026 nachgestellt (Pruefung-Weissware-0.9.26, Fall H3;
# Bauart H1 aus Bestand-2026-09-18/klasse-H): aus einem Pruefarchiv unter
# <Wurzel>/pruefung/<plugin>/bin heraus hiess der Ordner "bin", und alle Pfade
# zeigten auf data/plugins/bin - in der LAUFENDEN Installation.
#
# Reihenfolge nach Regeln/03, Stufe 1 ist die Umgebung:
#   Wurzel:      $LBHOMEDIR  ->  Aufwaertssuche (mit general.json)  ->  Abbruch
#   Ordnername:  $LBPPLUGINDIR  ->  Ablageort  ->  der vorgesehene Name
# Die letzte Stufe des Ordnernamens greift nur dort, wo der Ablageort
# nachweislich kein Pluginordner sein kann ("bin", "plugins") - dieselbe
# Abstufung wie in ww_paths() der Oberflaeche.
# ---------------------------------------------------------------------------
SELF = Path(__file__).resolve().parent            # <home>/bin/plugins/<ordner>


def _lbhome_ermitteln() -> Path:
    h = os.environ.get("LBHOMEDIR") or ""
    # Ein gesetztes LBHOMEDIR gilt nur mit config/plugins darunter - nicht
    # general.json, damit Attrappen ohne sie (Werkzeuge/lb) weiter tragen.
    # Bis 0.9.28 genuegte ein beliebiges Verzeichnis; gemessen am 19.09.2026
    # (Pruefung-Weissware-0.9.29, messe_h2.sh, Fall P1): LBHOME wurde ein
    # Ordner ohne jede LoxBerry-Struktur. Dieselbe Regel wie ww_lbhome() in
    # der Oberflaeche und ww_wurzel() in bin/dienst.sh.
    if h and os.path.isdir(os.path.join(h, "config", "plugins")):
        return Path(h)
    gefunden = lb_wurzel_ermitteln()
    if gefunden:
        return Path(gefunden)
    # Kein Rueckfall auf den Ablageort mehr (hier stand SELF.parents[2]). Er
    # fuehrte in den Baum zurueck, den die Suche gerade abgelehnt hatte -
    # installiert genau auf dessen Wurzel, aus einem Archiv darin auf einen
    # Ordner darin (Pruefung-Weissware-0.9.28, Faelle F4 und F5, Stufe A).
    # Ohne Wurzel wird nichts gelesen und nichts angelegt.
    sys.stderr.write(
        "FEHLER: Es wurde kein LoxBerry-Wurzelverzeichnis gefunden. "
        "LBHOMEDIR ist nicht gesetzt oder traegt kein config/plugins, und "
        "oberhalb von %s traegt kein "
        "Verzeichnis config/plugins, webfrontend und "
        "config/system/general.json. Es wurde nichts angelegt.\n" % SELF)
    raise SystemExit(1)


def _pname_ermitteln() -> str:
    # LBPPLUGINDIR steht am Geraet nicht in jeder Umgebung (Regeln/03, an 43
    # Linien gemessen) - deshalb die zweite Stufe.
    p = (os.environ.get("LBPPLUGINDIR") or "").strip("/")
    if p and p not in ("bin", "plugins"):
        return p
    if SELF.name not in ("", "/", "bin", "plugins"):
        return SELF.name
    return "weissware"


LBHOME = _lbhome_ermitteln()
PNAME = _pname_ermitteln()
# Die eigene Fassungsnummer wird GELESEN, nicht eingetragen.
#
# Bis 0.9.29 stand hier eine Konstante mit dem Satz, Werkzeuge/
# fassung_setzen.py ziehe sie mit. Das Werkzeug kennt aber nur plugin.cfg,
# release.cfg, prerelease.cfg und die Kopfzeile der README (Regeln/02,
# Abschnitt "Fassung"): die Zahl blieb auf 0.9.18 stehen und ging von 0.9.19
# bis 0.9.29 als User-Agent an alle drei Herstellerclouds (gemessen,
# Pruefung-Weissware-0.9.30, Faelle F1-F8). Bis 0.9.17 stand dort fest "0.9.1".
#
# Reihenfolge nach Regeln/03 ("Die Fassungsnummer als Konstante im
# Quelltext ..."):
#   1. data/system/plugindatabase.json, gesucht ueber den ORDNERNAMEN - die
#      plugin.cfg wird nirgendwohin installiert, und der MD5-Schluessel
#      aendert sich bei jedem Fork;
#   2. die plugin.cfg neben bin/ - nur im entpackten Archiv (dort heisst
#      dieser Ordner "bin"); installiert laege neben bin/plugins/<ordner>
#      keine eigene plugin.cfg;
#   3. sonst leer. Eine erfundene Nummer waere von einer echten nicht zu
#      unterscheiden.
# Angenommen wird nur eine Nummer der Form 1.2.3 (auch mit Buchstaben und
# Bindestrich): der Wert geht in eine Kopfzeile, ein Zeilenumbruch darin
# waere eine eingeschobene Kopfzeile (Fall F8).
_FASSUNG_FORM = re.compile(r"^[0-9][0-9A-Za-z.\-]{0,31}$")


def _fassung_ermitteln() -> tuple:
    try:
        with (LBHOME / "data" / "system" / "plugindatabase.json").open(
                "r", encoding="utf-8") as f:
            db = json.load(f)
    except (OSError, ValueError):
        db = {}
    eintraege = db.get("plugins") if isinstance(db, dict) else None
    if isinstance(eintraege, dict):
        eintraege = list(eintraege.values())
    for e in eintraege if isinstance(eintraege, list) else []:
        if isinstance(e, dict) and e.get("folder") == PNAME:
            v = str(e.get("version") or "").strip()
            if _FASSUNG_FORM.match(v):
                return v, "Plugin-Datenbank"
    if SELF.name == "bin":
        try:
            with (SELF.parent / "plugin.cfg").open(
                    "r", encoding="utf-8", errors="replace") as f:
                for zeile in f:
                    m = re.match(r"^\s*VERSION\s*=\s*(\S+)\s*$", zeile)
                    if m and _FASSUNG_FORM.match(m.group(1)):
                        return m.group(1), "plugin.cfg"
        except OSError:
            pass
    return "", ""


FASSUNG, FASSUNG_QUELLE = _fassung_ermitteln()
PDATA = LBHOME / "data" / "plugins" / PNAME
PLOG = LBHOME / "log" / "plugins" / PNAME
PCONFIG = LBHOME / "config" / "plugins" / PNAME

DATEI_CONFIG = PCONFIG / "weissware.json"
DATEI_ZUGANG = PCONFIG / "zugang.json"
DATEI_TOKEN = PDATA / "token.json"
DATEI_CACHE = PDATA / "cache.json"
DATEI_LOXONE = PDATA / "loxone.json"
DATEI_ZUSTAND = PDATA / "zustand.json"
DATEI_NUMMERN = PDATA / "geraetenummern.json"
DATEI_RETAIN_GERAEUMT = PDATA / "retain_ts_geraeumt"
ORDNER_BEFEHLE = PDATA / "befehle"
ORDNER_ANTWORTEN = PDATA / "antworten"
DATEI_LOG = PLOG / "weissware.log"
DATEI_MITSCHNITT = PLOG / "mitschnitt.log"

# Harte Obergrenze fuer den Mitschnitt. log/plugins liegt auf einem LoxBerry
# auf einer Ramdisk - eine Datei, die unbegrenzt waechst, ist dort kein
# Schoenheitsfehler.
MITSCHNITT_MAX = 512000

ANBIETER = ("homeconnect", "miele", "smartthings")

# Befehle, die den Zustand eines Geraets aendern. Nach ihnen wird nachgefasst;
# 'abruf' steht bewusst nicht darin - der IST der Abruf.
SCHALTAKTIONEN = ("start", "stop", "pause", "fortsetzen", "ein", "aus")

# Sekunden zwischen einem angenommenen Schaltbefehl und dem Nachfass-Abruf.
# Kein gemessener Wert, sondern eine gewaehlte Wartezeit: die Anbieter reichen
# den Befehl an das Geraet weiter, und der Zustand steht nicht in derselben
# Sekunde um. Zu kurz gewaehlt meldet der Nachfass den alten Zustand.
NACHFASS_S = 5

# Muessen zu ww_vorgaben() in webfrontend/html/ww_lib.php passen.
VORGABEN = {
    "takt_ruhe": 300,          # Abstand, wenn kein Geraet laeuft
    "takt_betrieb": 60,        # Abstand, solange mindestens eines laeuft
    "mqtt_ein": 0,
    "mqtt_topic": "weissware",
    "steuerung_ein": 0,
    # Mitschnitt: Unixzeit, bis zu der mitgeschrieben wird. 0 = aus, und das
    # ist die Werkseinstellung. Eine feste Frist statt eines Schalters, damit
    # er von selbst ablaeuft - ein vergessener Mitschnitt schreibt sonst
    # wochenlang auf die Speicherkarte.
    "mitschnitt_bis": 0,
    "hc_ein": 0,
    "hc_simulator": 0,
    "miele_ein": 0,
    "st_ein": 0,
    "sprache": "de-DE",
    # Gruppe 44 (0.9.44): Hausform. Befehle ueber MQTT (Befehlsbruecke) und HTTP-Endpunkt liest nur die
    # Oberflaeche; hier stehen sie, damit beide Tabellen dieselben Schluessel fuehren.
    "befehle_mqtt_ein": 0,
    "endpunkt_ein": 0,
    # Startlogik (E5): Geraetenummern mit Automatik ("1,3"; ab Werk keine), Quelle strompreis|speicher,
    # Fenster auto_von..auto_frist (volle Stunden), k guenstigste Stunden, Speicherschwelle in %, an der
    # Frist trotzdem starten.
    "auto_geraete": "",
    "auto_quelle": "strompreis",
    "auto_von": 8,
    "auto_frist": 20,
    "auto_stunden": 4,
    "auto_soc": 60,
    "auto_frist_start": 1,
}

# Basisadressen. An einer Stelle, damit sie sich nachziehen lassen, wenn ein
# Anbieter umzieht.
HC_HOST = "https://api.home-connect.com"
HC_HOST_SIM = "https://simulator.home-connect.com"
MIELE_HOST = "https://api.mcs3.miele.com"
ST_HOST = "https://api.smartthings.com/v1"

# Home Connect: Umfang der Berechtigung. IdentifyAppliance ist Pflicht;
# Monitor liest, Settings und Control schreiben.
HC_SCOPE = "IdentifyAppliance Monitor Settings Control"

# ---------------------------------------------------------------------------
# Das gemeinsame Geraetemodell
#
# Der ganze Zweck dieses Plugins: drei Oekosysteme, EIN Satz Felder. Fuer
# Loxone sieht ein Miele-Geschirrspueler genauso aus wie eine Bosch-
# Waschmaschine.
#
# Zustandsstufen - bewusst grob, weil jeder Hersteller sie anders benennt:
#     0 aus        Geraet ist ausgeschaltet oder im Standby
#     1 bereit     eingeschaltet, laeuft aber nicht
#     2 laeuft     Programm laeuft
#     3 pausiert   Programm angehalten
#     4 fertig     Programm beendet, noch nicht quittiert
#     5 stoerung   Fehler gemeldet
#     None         unbekannt - am Endpunkt ein Strich, NIE eine 0
# ---------------------------------------------------------------------------
AUS, BEREIT, LAEUFT, PAUSIERT, FERTIG, STOERUNG = 0, 1, 2, 3, 4, 5

ZUSTAND_TEXT = {
    AUS: "aus", BEREIT: "bereit", LAEUFT: "laeuft", PAUSIERT: "pausiert",
    FERTIG: "fertig", STOERUNG: "stoerung",
}

# Home Connect: BSH.Common.EnumType.OperationState.* -> Stufe
HC_ZUSTAND = {
    "Inactive": AUS, "Ready": BEREIT, "DelayedStart": BEREIT, "Run": LAEUFT,
    "Pause": PAUSIERT, "ActionRequired": PAUSIERT, "Finished": FERTIG,
    "Error": STOERUNG, "Aborting": LAEUFT,
}

# Miele: status.value_raw -> Stufe. Zahlen aus der Miele-Dokumentation
# (Device capabilities, Abschnitt "status").
MIELE_ZUSTAND = {
    1: AUS,        # OFF
    2: BEREIT,     # ON / STAND_BY
    3: BEREIT,     # PROGRAMMED
    4: BEREIT,     # WAITING_TO_START
    5: LAEUFT,     # RUNNING
    6: PAUSIERT,   # PAUSE
    7: FERTIG,     # END_PROGRAMMED
    8: FERTIG,     # FAILURE -> siehe unten, wird zu STOERUNG korrigiert
    9: FERTIG,     # PROGRAMME_INTERRUPTED
    10: BEREIT,    # IDLE
    11: LAEUFT,    # RINSE_HOLD
    12: LAEUFT,    # SERVICE
    13: LAEUFT,    # SUPERFREEZING
    14: LAEUFT,    # SUPERCOOLING
    15: LAEUFT,    # SUPERHEATING
    144: BEREIT,   # DEFAULT
    145: LAEUFT,   # LOCKED
    146: AUS,      # SUPERCOOLING_SUPERFREEZING
}
MIELE_ZUSTAND[8] = STOERUNG   # FAILURE ist eine Stoerung, kein Programmende

# SmartThings: der Zustand steckt je nach Geraet in einem anderen
# Capability-Attribut. Diese drei decken Waschmaschine, Trockner und
# Geschirrspueler ab.
ST_ZUSTAND = {
    "stop": BEREIT, "ready": BEREIT, "run": LAEUFT, "running": LAEUFT,
    "pause": PAUSIERT, "paused": PAUSIERT, "finish": FERTIG, "finished": FERTIG,
    "error": STOERUNG, "power off": AUS, "off": AUS, "on": BEREIT,
}

# Miele: -32768 heisst laut Dokumentation ausdruecklich "kein aktueller Wert",
# null heisst "kann das Geraet nicht". Beides wird zu None - eine 0 waere hier
# eine besonders heimtueckische Falschaussage (0 Minuten Restzeit = fertig).
MIELE_LEER = -32768

_LAUF = True
_LOG = logging.getLogger("weissware")
_LETZTE_MELDUNG: dict[str, float] = {}


class WachsameRotation(RotatingFileHandler):
    """Umlaufender Protokollhandler, der eine geloeschte Datei neu oeffnet.

    `log/plugins` liegt auf einer Ramdisk (zram). Wird sie geleert, raeumt
    LoxBerrys `log_maint` auf, oder loescht jemand die Datei von Hand, dann
    schreibt ein einmal geoeffneter Handler bis zum Prozessende in einen
    Inode, den es nicht mehr gibt - ohne Fehlermeldung, ohne Datei, ohne
    Hinweis. Am Geraet gemessen (06.09.2026, Python 3.13.5): FileHandler und
    RotatingFileHandler verlieren die Zeile, WatchedFileHandler nicht.

    Die Standardbibliothek hat den WatchedFileHandler, aber nicht zusammen
    mit dem Umlauf. Deshalb hier beides: vor jeder Zeile Geraetenummer und
    Inode vergleichen, bei Abweichung neu oeffnen, nach jedem Umlauf die
    Kennung nachfuehren.
    """

    def __init__(self, *args, **kwargs):
        super().__init__(*args, **kwargs)
        self._kennung = self._kennung_lesen()

    def _kennung_lesen(self):
        """(Geraetenummer, Inode) der Datei - None, wenn es sie nicht gibt."""
        try:
            s = os.stat(self.baseFilename)
        except OSError:
            return None
        return (s.st_dev, s.st_ino)

    def _nachfassen(self):
        """Neu oeffnen, wenn unter dem offenen Deskriptor eine andere (oder
        gar keine) Datei mehr liegt."""
        if self._kennung_lesen() == self._kennung:
            return
        if self.stream is not None:
            try:
                self.stream.flush()
            finally:
                self.stream.close()
                self.stream = None
        self.stream = self._open()
        self._kennung = self._kennung_lesen()

    def emit(self, record):
        try:
            self._nachfassen()
        except Exception:
            # Ein Fehlschlag beim Nachfassen darf die Zeile nicht kosten:
            # lieber in den alten Deskriptor schreiben als gar nicht.
            pass
        super().emit(record)

    def doRollover(self):
        super().doRollover()
        self._kennung = self._kennung_lesen()


# ---------------------------------------------------------------------------
# Protokollierung
# ---------------------------------------------------------------------------
def log_einrichten() -> None:
    PLOG.mkdir(parents=True, exist_ok=True)
    _LOG.setLevel(logging.INFO)
    try:
        h = WachsameRotation(DATEI_LOG, maxBytes=512000, backupCount=1, encoding="utf-8")
    except OSError as err:
        h = logging.StreamHandler(sys.stderr)
        print(f"Logdatei nicht beschreibbar ({err}) - schreibe nach stderr.", file=sys.stderr)
    h.setFormatter(logging.Formatter("[%(asctime)s] %(levelname)s %(message)s", "%Y-%m-%d %H:%M:%S"))
    _LOG.handlers = [h]
    _LOG.propagate = False
    for fremd in ("requests", "urllib3"):
        logging.getLogger(fremd).setLevel(logging.WARNING)


def melde_gebremst(schluessel: str, text: str, sekunden: int = 3600) -> None:
    """Dieselbe Meldung hoechstens einmal je Zeitfenster - sonst wird die
    Logdatei durch eine Dauerstoerung unlesbar."""
    jetzt = time.time()
    if jetzt - _LETZTE_MELDUNG.get(schluessel, 0) >= sekunden:
        _LETZTE_MELDUNG[schluessel] = jetzt
        _LOG.warning(text)


# ---------------------------------------------------------------------------
# Dateien
# ---------------------------------------------------------------------------
def json_lesen(pfad: Path) -> dict:
    try:
        with pfad.open("r", encoding="utf-8") as f:
            d = json.load(f)
        return d if isinstance(d, dict) else {}
    except (OSError, ValueError):
        return {}


def json_schreiben(pfad: Path, daten, rechte: int | None = None) -> bool:
    """Erst in eine Nebendatei, dann umbenennen. So liest die Oberflaeche nie
    eine halb geschriebene Datei."""
    try:
        pfad.parent.mkdir(parents=True, exist_ok=True)
        # Die Nebendatei traegt die Prozessnummer (Bauliste C13, 02.10.2026):
        # Dienst und Einmallaeufe aus der Oberflaeche (--hc-fertig,
        # --miele-code) schreiben dieselben Dateien. Bis 0.9.36 hiess die
        # Nebendatei fuer alle gleich; zwei Schreiber oeffneten sie mit O_TRUNC,
        # einer bekam beim Umbenennen "No such file" oder einen gemischten
        # Inhalt (weissware_agenten/code, Befund 13).
        tmp = pfad.with_name(pfad.name + ".tmp.%d" % os.getpid())
        # Die Rechte gehoeren an das ANLEGEN, nicht hinterher.
        #
        # Bis 0.9.0 wurde die Nebendatei mit tmp.open("w") angelegt und erst
        # nach dem Schreiben auf 0600 gesetzt. Nachgemessen mit umask 022:
        #     bisher: waehrend des Schreibens 0644, danach 0600
        #     jetzt:  waehrend des Schreibens 0600, danach 0600
        # In token.json steht ein gueltiger Zugang zu drei Herstellerclouds.
        # Ein Zeitfenster, in dem ihn jeder Systembenutzer lesen kann, ist
        # kurz - aber es gibt keinen Grund, es offen zu lassen.
        fd = os.open(str(tmp), os.O_WRONLY | os.O_CREAT | os.O_TRUNC,
                     rechte if rechte is not None else 0o644)
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            json.dump(daten, f, ensure_ascii=False, indent=1, default=str)
        if rechte is not None:
            # Falls die Datei schon bestand: O_CREAT setzt die Rechte dann
            # nicht, deshalb hier noch einmal ausdruecklich.
            os.chmod(tmp, rechte)
        os.replace(tmp, pfad)
        return True
    except (OSError, TypeError, ValueError) as err:
        _LOG.error("Datei %s konnte nicht geschrieben werden: %s", pfad, err)
        try:
            os.unlink(str(pfad.with_name(pfad.name + ".tmp.%d" % os.getpid())))
        except OSError:
            pass
        return False


def stand_lesen(pfad: Path) -> dict:
    """Abbild, Zustand oder Automatik; der Ersatz aus meld_merker.py, solange er gefuehrt wird."""
    try:
        d = json.loads(merker_lesen(pfad))
        return d if isinstance(d, dict) else {}
    except ValueError:
        return {}


def stand_schreiben(pfad: Path, daten, rechte: int = 0o644) -> bool:
    """False, wenn sich der Datenordner nicht beschreiben laesst - dann steht der Stand im Ersatz."""
    if merker_schreiben(pfad, json.dumps(daten, ensure_ascii=False, indent=1, default=str), rechte) == "daten":
        return True
    melde_gebremst("stand_" + pfad.name, "Datei %s laesst sich nicht schreiben - gefuehrt wird so lange %s. "
                   "Speicherkarte und Rechte pruefen." % (pfad, merker_ort(pfad)))
    return False


def ganz(wert, ersatz: int) -> int:
    try:
        return int(wert)
    except (TypeError, ValueError):
        return ersatz


def config() -> dict:
    c = dict(VORGABEN)
    c.update(json_lesen(DATEI_CONFIG))
    # Home Connect nennt in den Best Practices ausdruecklich, dass haeufiges
    # Abfragen zu HTTP 429 fuehrt. 60 s ist die Untergrenze, die dieses Plugin
    # zulaesst - darunter faengt man sich Sperren ein.
    c["takt_betrieb"] = max(60, min(3600, ganz(c.get("takt_betrieb"), 60)))
    c["takt_ruhe"] = max(60, min(7200, ganz(c.get("takt_ruhe"), 300)))
    if c["takt_ruhe"] < c["takt_betrieb"]:
        c["takt_ruhe"] = c["takt_betrieb"]
    if str(c.get("sprache") or "")[:2] not in ("de", "en"):
        c["sprache"] = "de-DE"
    return c


def zugang() -> dict:
    z = json_lesen(DATEI_ZUGANG)
    return {
        "hc_client_id": str(z.get("hc_client_id") or "").strip(),
        "hc_client_secret": str(z.get("hc_client_secret") or "").strip(),
        "miele_client_id": str(z.get("miele_client_id") or "").strip(),
        "miele_client_secret": str(z.get("miele_client_secret") or "").strip(),
        "st_token": str(z.get("st_token") or "").strip(),
    }


def token_lesen() -> dict:
    return json_lesen(DATEI_TOKEN)


def token_eintragen(anbieter: str, marke) -> bool:
    """Die Anmeldemarke EINES Anbieters in token.json eintragen (None entfernt sie).

    Bauliste C13 (02.10.2026): unter einer Sperre wird token.json FRISCH gelesen
    und nur der eigene Anbieter ersetzt. Bis 0.9.36 schrieb der Dienst den
    ganzen Stand vom Anfang seines Durchlaufs zurueck: eine Miele-Anmeldung, die
    in der Zwischenzeit aus der Oberflaeche abgeschlossen wurde, ging bei der
    naechsten Home-Connect-Erneuerung verloren (weissware_agenten/code,
    Befund 13). Rueckgabe: ob die Datei geschrieben ist - ein Fehlschlag wird
    vom Aufrufer gemeldet, nicht verschluckt (Befund 3 C).
    """
    import fcntl
    try:
        PDATA.mkdir(parents=True, exist_ok=True)
        fd = os.open(str(PDATA / "token.lock"), os.O_RDWR | os.O_CREAT, 0o600)
    except OSError as err:
        _LOG.error("Sperrdatei fuer %s nicht zu oeffnen: %s", DATEI_TOKEN, err)
        return False
    try:
        fcntl.flock(fd, fcntl.LOCK_EX)
        frisch = token_lesen()
        if marke is None:
            frisch.pop(anbieter, None)
        else:
            frisch[anbieter] = marke
        return json_schreiben(DATEI_TOKEN, frisch, rechte=0o600)
    except OSError as err:
        _LOG.error("token.json: Sperre nicht zu bekommen: %s", err)
        return False
    finally:
        os.close(fd)


# ---------------------------------------------------------------------------
# MQTT ueber das LoxBerry-Gateway
#
# Das MQTT-Gateway ist seit LoxBerry 3 Bestandteil des Systems, kein Plugin.
# Mqtt.Brokerhost ist ab Werk gesetzt - massgeblich ist Gatewayautostart.
# ---------------------------------------------------------------------------
def ww_autostart(w):
    return w is None or str(w).strip().lower() in ("", "1", "true", "yes", "on", "enabled", "enable", "check",
                                                   "checked", "select", "selected")


def mqtt_zustand() -> dict:
    gen = json_lesen(LBHOME / "config" / "system" / "general.json")
    m = gen.get("Mqtt") or gen.get("mqtt") or {}
    autostart = m.get("Gatewayautostart", m.get("gatewayautostart"))
    try:
        udp = int(m.get("Udpinport", m.get("udpinport")))
    except (TypeError, ValueError):
        udp = 0
    return {
        "gefunden": bool(m),
        "autostart": 1 if m and ww_autostart(autostart) else 0,
        "udpport": udp,
        "broker": str(m.get("Brokerhost", m.get("brokerhost", ""))),
        "brokerport": str(m.get("Brokerport", m.get("brokerport", ""))),
    }


# ---------------------------------------------------------------------------
# Retain je THEMENSTAMM
#
# Hausstandard seit 03.09.2026 (Regeln/07): Zustaende retained, Messwerte mit
# Zeitbezug nicht, das Lebenszeichen nie. Bis 0.9.20 sendete dieses Plugin
# ALLES mit "publish" - nach einem Neustart von Miniserver oder Gateway stand
# in Loxone bis zum naechsten Takt (bis 300 s) der alte Wert.
#
# Die Entscheidung faellt je STAMM in dieser Tabelle, nicht am Aufruf. Der
# Grund steht in Regeln/07: ein Aufruf, der Lebenszeichen und Zustand zusammen
# schickt, kann nur eines von beiden richtig machen (ACTiKamera-Befund).
#
# Die Schluessel sind dieselben wie in ww_mqtt_themen() der PHP-Bibliothek;
# der Reiter Test haelt beide Tabellen und die wirklich gesendeten Staemme
# gegeneinander.
#
# ABWAEGUNGEN, die nicht auf der Hand liegen:
#
#   ts              NICHT retained - das Lebenszeichen geht nie
#                   zurueckbehalten hinaus. Regeln/07 laesst hier keinen
#                   Spielraum: "Das Lebenszeichen ist nie retained - retained
#                   zeigte es immer 'lebt'; es traegt den Zeitstempel"
#                   (Hausstandard vom 03.09.2026).
#                   Bis 0.9.25 stand hier True, begruendet damit, ts sei ein
#                   absoluter Zeitpunkt und koenne nicht "aktuell erscheinen".
#                   Am 18.09.2026 am UDP-Eingang gemessen: es ging wirklich
#                   als "retain weissware/ts ..." hinaus
#                   (Bestand-2026-09-18/klasse-E, Abschnitt 4a).
#                   Der Preis der Umstellung ist benannt, nicht verschwiegen:
#                   nach einem Neustart des Miniservers steht ALTER erst mit
#                   dem naechsten Takt wieder an (bis takt_ruhe Sekunden).
#                   Dafuer behauptet der Broker nie wieder etwas ueber einen
#                   Dienst, der laengst nicht mehr laeuft - und genau das ist
#                   der Schaden, den die Regel meint.
#                   Der Altwert im Broker verschwindet davon nicht von selbst:
#                   siehe ALTWERTE_LOESCHEN weiter unten.
#   ok              NICHT retained - entschieden am 18.09.2026 (Hausherr,
#                   Regeln/07 Abschnitt 3): ok ist nie retained. Ein
#                   zurueckbehaltenes ok=1 bliebe stehen, wenn der Dienst
#                   stirbt, und nach einem Neustart von Broker oder Gateway
#                   laese Loxone "in Ordnung" von einem toten Dienst. Bis
#                   0.9.27 stand hier True; am 18.09.2026 am UDP-Eingang
#                   gemessen: "retain weissware/ok 1"
#                   (Pruefung-Weissware-0.9.28, Fall R1). Der Altwert wird wie
#                   bei ts einmal abgeraeumt (ALTWERTE_LOESCHEN).
#   fehler_folge    NICHT retained - entschieden am 19.09.2026 (Hausherr,
#   ausfaelle       Regeln/07 Abschnitt 3): Aussagen ueber den Zustand des
#   ausfall/<anb.>  DIENSTES sind nie retained. Zurueckbehalten bliebe
#                   "keine Fehlversuche, kein Ausfall" stehen, wenn der
#                   Dienst stirbt, und nach einem Neustart von Broker oder
#                   Gateway laese Loxone es von einem toten Dienst. Bis
#                   0.9.28 stand hier True; am 19.09.2026 am UDP-Eingang
#                   gemessen: "retain weissware/fehler_folge 0", "retain
#                   weissware/ausfall/miele 0" (Pruefung-Weissware-0.9.29,
#                   messe_retain.sh, Fall R1). Die Altwerte werden wie bei ts
#                   und ok einmal abgeraeumt (ALTWERTE_LOESCHEN) - alle drei
#                   ausfall/*, auch fuer einen nicht eingerichteten Anbieter:
#                   ein Altwert kann aus einer frueheren Einrichtung stehen.
#                   Die Geraetezustaende (geraete, geraetN/...) bleiben
#                   retained - sie sagen etwas ueber die Geraete, nicht ueber
#                   den Dienst.
#   fertig_um       RETAINED: ein absoluter Zeitpunkt des GERAETS (wann wird
#                   dieser Waschgang fertig), kein Lebenszeichen des Dienstes.
#   restzeit_min    NICHT retained - eine DAUER altert von selbst. Sechzig
#   startzeit_min   Minuten Restzeit, eine Woche zurueckbehalten, waeren eine
#   laufzeit_min    stille Falschaussage.
#   fortschritt     NICHT retained - waechst mit der Zeit, altert also ebenso.
#   energie_kwh     NICHT retained. Beides sind Momentanwerte des LAUFENDEN
#   wasser_l        Programms aus ecoFeedback und sind nach dem Quittieren
#                   fort; zurueckbehalten stuende der Verbrauch des letzten
#                   Waschgangs dauerhaft da, als liefe er noch. Ein
#                   ZAEHLERSTAND waere ein Zustand - diese beiden sind keiner.
#   temperatur      NICHT retained - Messwert.
#   schleuderdrehzahl  RETAINED: keine Messung, sondern eine Einstellung des
#                   gewaehlten Programms.
#
# Ein LEERER Wert geht nie hinaus (Bauliste C11, Entscheidung Nr. 5, 02.10.2026):
# ein Feld ohne Aussage geht als "-" hinaus, bei retained Staemmen retained.
# Eine leere Nutzlast mit Retain LOESCHT das Thema im Broker (am 14.09.2026
# am Geraet gemessen) - bis 0.9.36 ging ein leerer Programmtext deshalb als
# publish hinaus, und der alte Text blieb retained stehen (Befund 11/MQTT 3).
#
# geraetN/ok und geraetN/ts (Bauliste C5, Festlegung zu MQTT Befund 1):
# je Geraet, ob sein Anbieter in diesem Lauf geantwortet hat, und der
# Zeitpunkt seines letzten erfolgreichen Abrufs - beide fluechtig wie ok/ts.
RETAIN = {
    # --- anlagenweit ---
    "ok":                         False,
    "ts":                         False,
    "fehler_folge":               False,
    "geraete":                    True,
    "ausfaelle":                  False,
    "ausfall/homeconnect":        False,
    "ausfall/miele":              False,
    "ausfall/smartthings":        False,
    # --- je Geraet ---
    "geraetN/name":               True,
    "geraetN/anbieter":           True,
    "geraetN/zustand":            True,
    "geraetN/zustand_text":       True,
    "geraetN/laeuft":             True,
    "geraetN/fertig":             True,
    "geraetN/verbunden":          True,
    "geraetN/tuer_offen":         True,
    "geraetN/fernstart_frei":     True,
    "geraetN/fernbedienung_frei": True,
    "geraetN/netz_ein":           True,
    "geraetN/schleuderdrehzahl":  True,
    "geraetN/programm_text":      True,
    "geraetN/gewaehlt_text":      True,
    "geraetN/fertig_um":          True,
    "geraetN/fortschritt":        False,
    "geraetN/restzeit_min":       False,
    "geraetN/startzeit_min":      False,
    "geraetN/laufzeit_min":       False,
    "geraetN/energie_kwh":        False,
    "geraetN/wasser_l":           False,
    "geraetN/temperatur":         False,
    "geraetN/ok":                 False,
    "geraetN/ts":                 False,
    # Gruppe 44 (0.9.44, B1): Lebenszeichen 0...999 je Durchgang; Startlogik je Geraet (E5e).
    "zaehler":                    False,
    "geraetN/auto_wartet":        False,
    "geraetN/auto_grund":         False,
}

# Themen, deren zurueckbehaltener ALTWERT einmal abgeraeumt werden muss.
#
# Eine Umstellung von retain auf publish loescht nichts: der alte Wert steht
# im Broker weiter und wird nach jedem Neustart wieder ausgeliefert. Fort ist
# er erst, wenn eine LEERE Nutzlast mit Retain-Kennzeichen auf dasselbe Thema
# faellt (mqttgateway.pl, sub udpin: "Delete ... from memory because of empty
# message"). Muster im Bestand: BatterieBMS 0.9.22 und APC-UPS 1.2.10, beide
# mit einem Merker im Datenordner, damit es genau EINMAL geschieht
# (Regeln/07).
#
# "Genau einmal" heisst seit 0.9.32: bis der BROKER bestaetigt, dass keines
# dieser Themen mehr zurueckbehalten steht - nicht bis die Loeschung gesendet
# ist. Der UDP-Eingang verwirft unter Last Datagramme, und sendto() meldet
# auch dann Erfolg (Regeln/07, Nachtrag vom 19.09.2026: Merker gesetzt,
# Altwert stand weiter im Broker). Einzelheiten und die Merkerkennung:
# altlast_lage() und mqtt_behalten_liste() weiter unten.
ALTWERTE_LOESCHEN = ("ts", "ok", "fehler_folge", "ausfaelle",
                     "ausfall/homeconnect", "ausfall/miele", "ausfall/smartthings")


def thema_stamm(thema: str) -> str:
    """Bildet aus einem gesendeten Thema seinen Stamm fuer die RETAIN-Tabelle.

    geraet3/zustand -> geraetN/zustand ;  ausfall/miele bleibt ;  ok bleibt.
    Die Nummer wird nur am ANFANG und nur hinter "geraet" ersetzt - ein Feld,
    das selbst auf eine Ziffer endet, bleibt unberuehrt.
    """
    t = str(thema).strip("/")
    if t.startswith("geraet"):
        rest = t[len("geraet"):]
        ziffern = ""
        for z in rest:
            if z.isdigit():
                ziffern += z
            else:
                break
        if ziffern and rest[len(ziffern):len(ziffern) + 1] == "/":
            return "geraetN" + rest[len(ziffern):]
    return t


def retain_fuer(thema: str) -> bool:
    """Fragt die Tabelle. Ein unbekannter Stamm geht als publish hinaus -
    fail safe: lieber fluechtig als eine falsche Dauerbehauptung im Broker."""
    return bool(RETAIN.get(thema_stamm(thema), False))


# ---------------------------------------------------------------------------
# Beim Broker nachlesen
#
# Das Abraeumen laeuft ueber den UDP-Eingang des Gateways, und dort meldet
# sendto() auch fuer ein verworfenes Datagramm Erfolg (Regeln/07, "Ein
# Absender merkt nichts davon": am Geraet 396 von 400 Datagrammen verworfen,
# 0 Fehler beim Senden). Nachtrag vom 19.09.2026 ebenda: Beschattungswaechter
# 0.9.19 und KODI-NG 1.2.7 setzten ihren Merker nach dem Senden, und der
# Altwert stand weiter im Broker. Bis 0.9.31 tat diese Linie dasselbe - erst
# sendto(), dann der Merker, und im zweiten Lauf ging nichts mehr hinaus, auch
# wenn die Loeschung am Eingang verloren war (in WSL gemessen,
# Pruefung-Weissware-0.9.32, Faelle R1d, R4a, R4b). Belegt ist das Abraeumen
# erst, wenn der Broker selbst sagt, dass nichts mehr dasteht.
#
# Diese Linie hat kein paho (sie braucht allein requests). Gefragt wird mit
# MQTT 3.1.1 von Hand - CONNECT, SUBSCRIBE mit QoS 0 auf genau die Themen,
# DISCONNECT -, nach tb_mqtt_behalten_liste() in Spotpreis-Tibber 0.9.19.
# Zurueckbehaltenes liefert der Broker unmittelbar nach dem SUBACK, mit
# gesetztem Retain-Merkmal. Der Zugang kommt aus der general.json
# (Brokerhost, Brokerport, Brokeruser, Brokerpass; Regeln/07 Abschnitt 2).
# Das Kennwort steht nur im CONNECT-Paket - nie in einem Protokoll, einer
# Ausgabe oder einer Befehlszeile.
#
# Ohne Brokerport in der general.json wird NICHT 1883 angenommen: dann ist
# der Broker "nicht zu fragen". Ein LoxBerry traegt den Port immer ein; ein
# Pruefstand ohne ihn soll nie an einen fremden Broker geraten.
# ---------------------------------------------------------------------------
def mqtt_zugang() -> dict:
    """Host, Port, Benutzer und Kennwort des Brokers aus der general.json.
    port 0 heisst: nicht angegeben oder unbrauchbar."""
    gen = json_lesen(LBHOME / "config" / "system" / "general.json")
    m = gen.get("Mqtt") or gen.get("mqtt") or {}
    if not isinstance(m, dict):
        m = {}

    def hol(gross: str, klein: str) -> str:
        v = m.get(gross, m.get(klein, ""))
        return "" if v is None else str(v)

    host = hol("Brokerhost", "brokerhost").strip()
    if host in ("", "localhost"):
        host = "127.0.0.1"
    try:
        port = int(hol("Brokerport", "brokerport").strip())
    except ValueError:
        port = 0
    if not 0 < port < 65536:
        port = 0
    return {"host": host, "port": port,
            "user": hol("Brokeruser", "brokeruser"),
            "pass": hol("Brokerpass", "brokerpass")}


def mqtt_behalten_liste(themen, werte=None) -> tuple:
    """Fragt den Broker in EINER Verbindung, welche der Themen er zurueckbehaelt.

    Rueckgabe (lage, belegt). lage "ok": der Broker hat das Abonnement
    bestaetigt (oder einen Wert geschickt) - was dann nicht in belegt steht,
    ist leer. "unbekannt": er war nicht zu fragen (kein Port, keine
    Verbindung, Anmeldung abgewiesen, keine Antwort).
    werte (ein Verzeichnis, wahlweise) bekommt je belegtem Thema die Nutzlast -
    gebraucht, um ein "-" nachzulesen (Bauliste M2).
    """
    soll = []
    for t in themen:
        t = str(t)
        if t and t not in soll:
            soll.append(t)
    if not soll:
        return "ok", set()
    z = mqtt_zugang()
    if not z["port"]:
        return "unbekannt", set()

    def zk(text: str) -> bytes:
        b = text.encode("utf-8")
        return len(b).to_bytes(2, "big") + b

    def laenge(n: int) -> bytes:
        o = b""
        while True:
            b = n % 128
            n //= 128
            if n:
                b |= 128
            o += bytes([b])
            if not n:
                return o

    try:
        s = socket.create_connection((z["host"], z["port"]), timeout=2)
    except OSError:
        return "unbekannt", set()
    belegt = set()
    bestaetigt = False
    puffer = b""

    def lies(n: int) -> bytes:
        nonlocal puffer
        while len(puffer) < n:
            d = s.recv(4096)
            if not d:
                raise OSError("Verbindung beendet")
            puffer += d
        aus, puffer = puffer[:n], puffer[n:]
        return aus

    def paket() -> tuple:
        k = lies(1)[0]
        n, mult = 0, 1
        for _ in range(4):
            b = lies(1)[0]
            n += (b & 127) * mult
            mult *= 128
            if not b & 128:
                break
        return k, (lies(n) if n else b"")

    try:
        s.settimeout(1.0)
        flags = 0x02                                   # saubere Sitzung
        nutz = zk("wwrueck%d" % os.getpid())
        if z["user"]:
            flags |= 0x80
            nutz += zk(z["user"])
            # Ein Kennwort ohne Benutzer laesst MQTT 3.1.1 nicht zu.
            if z["pass"]:
                flags |= 0x40
                nutz += zk(z["pass"])
        kopf = zk("MQTT") + bytes([4, flags]) + (10).to_bytes(2, "big")
        s.sendall(bytes([0x10]) + laenge(len(kopf) + len(nutz)) + kopf + nutz)
        k, r = paket()
        if k >> 4 == 2 and len(r) >= 2 and r[1] == 0:
            sub = (1).to_bytes(2, "big")
            for t in soll:
                sub += zk(t) + b"\x00"
            s.sendall(bytes([0x82]) + laenge(len(sub)) + sub)
            ende = time.monotonic() + 3.0
            while time.monotonic() < ende:
                try:
                    k, r = paket()
                except OSError:                        # Zeitablauf: nichts mehr gekommen
                    break
                art = k >> 4
                if art == 9:
                    # Je Filter ein Rueckgabebyte hinter der Paketkennung, in der
                    # Reihenfolge des SUBSCRIBE; ab 0x80 heisst abgelehnt (etwa durch
                    # eine ACL). Danach schickt der Broker nichts - ungeprueft hiesse
                    # das "nichts belegt", und der Merker laege auf einer Antwort, die
                    # keine war (in WSL gemessen, Pruefung-Weissware-0.9.33,
                    # Faelle S3, S4, S7, S9, S11). Bauart bw_mqtt_behalten_liste(),
                    # Beschattungswaechter 0.9.21.
                    rc = r[2:]
                    if len(rc) != len(soll):
                        break
                    if any(b >= 0x80 for b in rc):
                        break
                    bestaetigt = True
                    # Zurueckbehaltenes kommt unmittelbar nach dem SUBACK.
                    ende = min(ende, time.monotonic() + 1.0)
                elif art == 3 and len(r) >= 2:
                    tl = int.from_bytes(r[0:2], "big")
                    t = r[2:2 + tl].decode("utf-8", "replace")
                    versatz = 2 + tl + (2 if (k >> 1) & 3 else 0)
                    if t in soll and (k & 1) and r[versatz:]:
                        belegt.add(t)
                        if werte is not None:
                            werte[t] = r[versatz:].decode("utf-8", "replace")
                        if len(belegt) == len(soll):
                            break
            try:
                s.sendall(b"\xe0\x00")
            except OSError:
                pass
    except OSError:
        pass
    finally:
        s.close()
    return ("ok" if (bestaetigt or belegt) else "unbekannt"), belegt


def altlast_lage(praefix: str) -> tuple:
    """Welche Altwerte aus ALTWERTE_LOESCHEN muessen in diesem Lauf noch weg?

    Rueckgabe (lage, themen) - themen ohne Praefix:
      Merker mit passender Kennung      -> ("erledigt", []), der Broker wird
                                           nicht gefragt;
      der Broker bestaetigt: keines der
      Themen steht zurueckbehalten      -> Merker schreiben, ("erledigt", []);
      er nennt belegte Themen           -> ("belegt", genau diese), KEIN
                                           Merker - der naechste Lauf fragt
                                           wieder, das ist das Nachlesen;
      er ist nicht zu fragen            -> ("unbekannt", alle), kein Merker,
                                           einmal je Stunde ins Protokoll.
    Die Kennung ist "leer-bestaetigt <praefix>: <Themenliste>". Ein Merker
    aus 0.9.26 bis 0.9.31 ("<praefix> ts,ok,...") ist nach blossem Senden
    geschrieben worden und gilt deshalb nicht (Fall R6); ein anderes Praefix
    oder eine andere Liste ebenso. Der Dateiname bleibt, damit kein alter
    Merker daneben liegen bleibt. purge_installation raeumt ihn bei jedem
    Upgrade mit ab (Regeln/06); dann wird genau einmal nachgefragt.
    """
    liste = list(ALTWERTE_LOESCHEN)
    if not liste:
        return "erledigt", []
    kennung = "leer-bestaetigt %s: %s" % (praefix, " ".join(liste))
    try:
        schon = DATEI_RETAIN_GERAEUMT.read_text(encoding="utf-8").strip()
    except OSError:
        schon = ""
    if schon == kennung:
        return "erledigt", []
    lage, belegt = mqtt_behalten_liste(["%s/%s" % (praefix, t) for t in liste])
    if lage == "ok" and not belegt:
        try:
            DATEI_RETAIN_GERAEUMT.parent.mkdir(parents=True, exist_ok=True)
            DATEI_RETAIN_GERAEUMT.write_text(kennung + "\n", encoding="utf-8")
            _LOG.info("MQTT: unter %s/ steht keines der %d frueher zurueckbehaltenen "
                      "Themen mehr im Broker (vom Broker bestaetigt).", praefix, len(liste))
        except OSError as err:
            melde_gebremst("retain_merker",
                           "Der Merker {0} liess sich nicht schreiben ({1}); der Broker "
                           "wird im naechsten Lauf wieder gefragt.".format(
                               DATEI_RETAIN_GERAEUMT, err))
        return "erledigt", []
    if lage == "ok":
        return "belegt", [t for t in liste if "%s/%s" % (praefix, t) in belegt]
    grund = ("in der general.json steht kein Brokerport" if not mqtt_zugang()["port"]
             else "keine Verbindung, keine Antwort, Anmeldung abgewiesen oder Abonnement abgelehnt")
    melde_gebremst("mqtt_rueckfrage",
                   "MQTT: der Broker liess sich nicht befragen, ob unter {0}/ noch frueher "
                   "zurueckbehaltene Werte stehen ({1}). Sie werden deshalb unmittelbar vor "
                   "jedem Senden geloescht, bis er antwortet.".format(praefix, grund))
    return "unbekannt", liste


# M8 (Bauliste, Entscheidung Nr. 26): nur Geaendertes senden, das Lebenszeichen
# in jedem Lauf, den vollen Satz alle MQTT_VOLL_S Sekunden und nach dem Start.
# Bis 0.9.36 ging jeder Lauf mit dem vollen Satz hinaus - mit zwei Geraeten 46
# Datagramme je Minute in einen Eingang, der 17-70 % verwirft (MQTT Befund 8).
MQTT_VOLL_S = 1800
_MQTT_GESENDET: dict = {}
_MQTT_VOLL = {"praefix": None, "ts": 0.0}


def mqtt_voll_faellig(praefix: str) -> bool:
    """Ist der volle Satz faellig? Beim ersten Lauf, nach einem Praefixwechsel
    und nach MQTT_VOLL_S Sekunden - dann wird der Merker der gesendeten Werte
    geleert, und alles geht hinaus."""
    jetzt = time.time()
    if _MQTT_VOLL["praefix"] != praefix or not 0 <= jetzt - _MQTT_VOLL["ts"] < MQTT_VOLL_S:
        _MQTT_VOLL["praefix"] = praefix
        _MQTT_VOLL["ts"] = jetzt
        _MQTT_GESENDET.clear()
        return True
    return False


def mqtt_senden(paare: dict, praefix: str, immer=None) -> None:
    """immer: None = alles senden; sonst die Themen, die in jedem Lauf hinausgehen
    (Lebenszeichen) - die uebrigen nur, wenn sich Befehl oder Wert seit dem
    letzten Senden geaendert haben (M8)."""
    z = mqtt_zustand()
    if not z["udpport"]:
        melde_gebremst("mqtt_kein_port",
                       "MQTT: kein UDP-Eingangsport in general.json gefunden - nichts gesendet.")
        return
    if not z["autostart"]:
        melde_gebremst("mqtt_aus",
                       "MQTT: das Gateway ist nicht auf Autostart gestellt "
                       "(System -> MQTT Gateway). Es wird gesendet, aber vermutlich "
                       "hoert niemand zu.")
    # Die Altwerte frueher zurueckbehaltener Themen abraeumen, solange der
    # Broker sie noch haelt - altlast_lage() fragt ihn VORHER.
    lage, raeumen = altlast_lage(praefix)
    raeumen = list(raeumen)
    ziel = ("127.0.0.1", z["udpport"])
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    except OSError as err:
        melde_gebremst("mqtt_socket", f"MQTT: Socket nicht moeglich ({err}).")
        return
    try:
        for k, v in paare.items():
            if v is None:
                continue
            wert = mqtt_wert_saeubern(v)
            # Nie eine leere Nutzlast (Bauliste C11): ein leerer Text ist keine
            # Aussage und geht als "-" hinaus - retained auf retained Staemmen.
            if wert == "":
                wert = "-"
            # Die leere retain-Nutzlast loescht den zurueckbehaltenen Wert
            # (mqttgateway.pl:281, :311-315, :357; am Geraet am 19.09.2026
            # belegt, Regeln/07). Sie geht UNMITTELBAR vor dem gueltigen Wert
            # hinaus: wer das Thema abonniert hat, bekommt die Loeschung als
            # leere Nachricht, und der Wert steht gleich dahinter. Bis 0.9.31
            # gingen alle Loeschungen am Anfang der Sendefolge hinaus
            # (Fall R1b). Ein Leerzeichen hinter dem Thema, sonst keine
            # Nutzlast: die Form, die das Gateway als Loeschung liest.
            if k in raeumen:
                s.sendto("retain {0}/{1} ".format(praefix, k).encode("utf-8"), ziel)
                raeumen.remove(k)
            # Der UDP-Eingang des Gateways kennt "publish" und "retain"
            # (mqttgateway.pl:293, Ausfuehrung in :354-357). Leer ist hier
            # nichts mehr (siehe oben).
            befehl = "retain" if retain_fuer(k) else "publish"
            schluessel = "%s/%s" % (praefix, k)
            if immer is not None and k not in immer \
                    and _MQTT_GESENDET.get(schluessel) == (befehl, wert):
                continue
            s.sendto(f"{befehl} {praefix}/{k} {wert}".encode("utf-8"), ziel)
            _MQTT_GESENDET[schluessel] = (befehl, wert)
        # Was der Broker als belegt meldet, in diesem Lauf aber keinen Wert
        # hat, wird allein geloescht - der Altwert ist ohnehin falsch. Bei
        # unbekannter Lage nicht: dann gehen die Loeschungen nur unmittelbar
        # vor einem Wert hinaus.
        if lage == "belegt":
            for k in raeumen:
                s.sendto("retain {0}/{1} ".format(praefix, k).encode("utf-8"), ziel)
    except OSError as err:
        melde_gebremst("mqtt_senden", f"MQTT: Senden fehlgeschlagen ({err}).")
    finally:
        s.close()


# ---------------------------------------------------------------------------
# Zurueckbehaltene Themen leeren - fuer die Deinstallation
#
# Regeln/07, Abschnitt 3: die Deinstallation raeumt die retained Themen der
# Linie ab. Bis 0.9.29 tat uninstall/uninstall das nicht; die Geraetezustaende
# (und aus 0.9.21-0.9.28 ok, ts, fehler_folge, ausfaelle, ausfall/*) blieben
# nach dem Entfernen fuer immer im Broker stehen und wurden nach jedem
# Neustart von Broker oder Gateway wieder an den Miniserver ausgeliefert.
#
# Aufgerufen wird "weissware.py --mqtt-leeren" aus uninstall/uninstall, NACH
# dem Anhalten des Dienstes (sonst schriebe er die Werte gleich wieder
# hinein) und VOR dem Loeschen der Ordner durch den Installer
# (plugininstall.pl, purge_installation: erst das Skript, dann die Ordner).
#
# Geleert wird jedes Thema, das eine veroeffentlichte Fassung je retained
# gesendet hat: die Staemme mit True in RETAIN und die Liste
# ALTWERTE_LOESCHEN. Ueber die Archive 0.9.21-0.9.29 gelesen ist das genau
# die Vereinigung aller je retained gesendeten Staemme (Pruefung-Weissware-
# 0.9.30, soll_menge.py). geraetN steht fuer jede je vergebene Nummer
# (geraetenummern.json - eine Nummer wird nie neu vergeben) und fuer jede
# Nummer im letzten Abbild (loxone.json). Was nie retained ging
# (fortschritt, restzeit_min, ...), bleibt unberuehrt: eine leere Nachricht
# darauf loeschte nichts, kaeme aber am Miniserver als leerer Wert an.
#
# Geloescht wird ueber den UDP-Eingang des Gateways - "retain <thema> " mit
# leerer Nutzlast (mqttgateway.pl, am Geraet belegt: die leere Nachricht geht
# als Loeschung an den Broker, Regeln/07). Der Eingang bestaetigt nichts und
# verwirft unter Last Datagramme (an dieser Anlage gemessen bis etwa 70 %).
# Deshalb wird VOR der ersten Runde und nach jeder Runde beim Broker
# nachgelesen (mqtt_behalten_liste()); hinaus geht nur, was dort noch steht,
# hoechstens LEEREN_RUNDEN Runden. Steht nichts da, geht nichts hinaus. Bis
# 0.9.31 gingen alle Themen dreimal blind hinaus, und die Ausgabe konnte nur
# sagen, dass gesendet wurde (Faelle U1b bis U3b). Ist der Broker nicht zu
# fragen, gehen alle Themen in jeder Runde hinaus, und die Ausgabe sagt, dass
# nicht nachgelesen wurde. Bauart Tibber 0.9.19 (tb_mqtt_leeren()).
# ---------------------------------------------------------------------------
LEEREN_RUNDEN = 3
LEEREN_PAUSE_S = 1.0


def mqtt_leer_themen() -> list:
    """Die Themen (ohne Praefix), die die Deinstallation leert."""
    nummern = set()
    for v in json_lesen(DATEI_NUMMERN).values():
        n = ganz(v, 0)
        if n > 0:
            nummern.add(n)
    for k in (stand_lesen(DATEI_LOXONE).get("geraete") or {}):
        n = ganz(k, 0)
        if n > 0:
            nummern.add(n)
    staemme = [k for k, v in RETAIN.items() if v]
    for t in ALTWERTE_LOESCHEN:
        if t not in staemme:
            staemme.append(t)
    themen = []
    for st in staemme:
        if st.startswith("geraetN/"):
            themen += ["geraet%d/%s" % (n, st[len("geraetN/"):]) for n in sorted(nummern)]
        else:
            themen.append(st)
    return themen


def mqtt_leeren(runden: int = LEEREN_RUNDEN, pause: float = LEEREN_PAUSE_S) -> int:
    """Rueckgabe 0 geleert (vom Broker bestaetigt) oder nicht nachpruefbar,
    1 es steht noch etwas bzw. das Senden scheiterte, 2 nicht moeglich.
    Schreibt kein Protokoll und legt nichts an - es laeuft aus der
    Deinstallation.

    Bauliste I6 (Entscheidung Nr. 26, 02.10.2026): geleert wird das aktuelle
    Praefix UND jedes vorgemerkte fruehere (mqtt_topic_alt in weissware.json).
    Bis 0.9.36 blieben nach einem Praefixwechsel alle retained Themen unter dem
    alten Praefix fuer immer im Broker, auch ueber die Deinstallation hinaus
    (weissware_agenten/mqtt Befund 6, installer I6). Der schlechteste Ausgang
    der einzelnen Praefixe gilt."""
    cfg = config()
    aktuell = str(cfg.get("mqtt_topic") or "weissware").strip("/") or "weissware"
    rc = 0
    for p in [aktuell] + [x for x in praefixe_alt(cfg) if x != aktuell]:
        rc = max(rc, _mqtt_leeren_praefix(p, runden, pause))
    return rc


def _mqtt_leeren_praefix(praefix: str, runden: int, pause: float) -> int:
    """Leert die zurueckbehaltenen Themen unter EINEM Praefix (Rueckgabe wie
    mqtt_leeren()), mit Nachlesen beim Broker."""
    if any(z in praefix for z in "#+ \t\r\n"):
        print("<WARNING> MQTT: das Themenpraefix '%s' enthaelt einen Platzhalter oder "
              "ein Leerzeichen - zurueckbehaltene Themen wurden nicht geleert."
              % mqtt_wert_saeubern(praefix))
        return 2
    z = mqtt_zustand()
    if not z["udpport"]:
        print("<INFO> MQTT: in general.json steht kein UDP-Eingangsport des Gateways - "
              "zurueckbehaltene Themen unter %s/ wurden nicht geleert." % praefix)
        return 2
    alle = ["%s/%s" % (praefix, t) for t in mqtt_leer_themen()]
    lage, belegt = mqtt_behalten_liste(alle)
    nachgelesen = (lage == "ok")
    offen = [t for t in alle if t in belegt] if nachgelesen else list(alle)
    if nachgelesen and not offen:
        print("<OK> MQTT: der Broker bestaetigt: keines der %d Themen unter %s/ steht "
              "zurueckbehalten - nichts zu leeren." % (len(alle), praefix))
        return 0
    zu_leeren = len(offen)
    gesendet = 0
    runde = 0
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    except OSError as err:
        print("<WARNING> MQTT: kein Socket (%s) - zurueckbehaltene Themen unter %s/ "
              "wurden nicht geleert." % (err, praefix))
        return 2
    try:
        while offen and runde < max(1, int(runden)):
            if runde:
                time.sleep(pause)
            runde += 1
            for t in offen:
                # Ein Leerzeichen hinter dem Thema, sonst keine Nutzlast: die
                # Form, die das Gateway als Loeschung liest.
                s.sendto(("retain %s " % t).encode("utf-8"), ("127.0.0.1", z["udpport"]))
                gesendet += 1
            if nachgelesen:
                time.sleep(0.3)             # dem Gateway Zeit bis zum Broker lassen
                lage, belegt = mqtt_behalten_liste(offen)
                if lage == "ok":
                    offen = [t for t in offen if t in belegt]
                else:
                    nachgelesen = False
    except OSError as err:
        print("<WARNING> MQTT: Senden an den UDP-Eingang %d gescheitert (%s) - "
              "zurueckbehaltene Themen unter %s/ stehen womoeglich noch im Broker."
              % (z["udpport"], err, praefix))
        return 1
    finally:
        s.close()
    print("<INFO> MQTT: %d von %d Themen unter %s/ mit leerer Nutzlast an den UDP-Eingang "
          "%d des Gateways gesendet (%d Runde(n), %d Datagramme)."
          % (zu_leeren, len(alle), praefix, z["udpport"], runde, gesendet))
    if not z["autostart"]:
        print("<INFO> MQTT: das Gateway steht nicht auf Autostart - vermutlich hat "
              "niemand zugehoert.")
    if nachgelesen and not offen:
        print("<OK> MQTT: der Broker bestaetigt: keines der %d Themen steht mehr "
              "zurueckbehalten." % len(alle))
        return 0
    if nachgelesen:
        print("<WARNING> MQTT: %d Themen stehen noch zurueckbehalten im Broker (%s%s). "
              "Von Hand: mosquitto_pub -r -n -t <thema>"
              % (len(offen), ", ".join(offen[:5]), ", ..." if len(offen) > 5 else ""))
        return 1
    print("<INFO> MQTT: der Broker liess sich nicht befragen - Nachlesen war nicht "
          "moeglich. Der UDP-Eingang verwirft unter Last Datagramme; was stehen "
          "bleibt, laesst sich mit mosquitto_pub -r -n -t <thema> von Hand loeschen.")
    return 0


# ===========================================================================
# Mitschnitt des Datenverkehrs
#
# Traegt eine Zuordnung nicht, ist der Rohwert das einzige Mittel: die Antwort
# des Anbieters ansehen, statt zu raten, wie sie heisst. Drei Bedingungen aus
# den Hausregeln, alle drei umgesetzt:
#   ab Werk AUS, eine feste Frist, die von selbst ablaeuft, und eine harte
#   Obergrenze fuer die Datei.
#
# Und: kein Geheimnis darf hineingeraten. Der Mitschnitt liegt im Protokoll,
# das die Oberflaeche anzeigt und das in einer Fehlermeldung weitergereicht
# wird - ein Zugriffstoken darin waere ein Zugang zu drei Herstellerclouds.
# ===========================================================================
_MITSCHNITT_VOLL = False

_GEHEIM = re.compile(
    r"(?i)(Bearer\s+|(?:access_token|refresh_token|client_secret|device_code|"
    r"code|token)[\"'=: ]+)([A-Za-z0-9._~+/-]{6,})")


def mitschnitt_maskieren(text: str) -> str:
    """Ersetzt alles, was ein Geheimnis sein koennte, durch seine Laenge."""
    def weg(m):
        return m.group(1) + "<%d Zeichen entfernt>" % len(m.group(2))
    return _GEHEIM.sub(weg, str(text))


def mitschnitt_aktiv(cfg: dict) -> bool:
    return time.time() < ganz(cfg.get("mitschnitt_bis"), 0)


def mitschnitt_zeile(methode: str, url: str, kwargs: dict, antwort) -> None:
    global _MITSCHNITT_VOLL
    try:
        PLOG.mkdir(parents=True, exist_ok=True)
        if DATEI_MITSCHNITT.is_file() and DATEI_MITSCHNITT.stat().st_size > MITSCHNITT_MAX:
            if not _MITSCHNITT_VOLL:
                _MITSCHNITT_VOLL = True
                _LOG.warning("Mitschnitt: Obergrenze von %d Byte erreicht - es wird "
                             "nichts mehr angehaengt.", MITSCHNITT_MAX)
            return
        rumpf = kwargs.get("data") or kwargs.get("json") or ""
        stand = getattr(antwort, "status_code", "?")
        text = (getattr(antwort, "text", "") or "")[:2000]
        zeit = time.strftime("%Y-%m-%d %H:%M:%S")
        block = (f"[{zeit}] --> {methode} {url}\n"
                 f"[{zeit}]     Rumpf: {rumpf}\n"
                 f"[{zeit}] <-- HTTP {stand}\n"
                 f"[{zeit}]     {text}\n")
        with DATEI_MITSCHNITT.open("a", encoding="utf-8") as f:
            f.write(mitschnitt_maskieren(block))
    except OSError as err:
        melde_gebremst("mitschnitt", f"Mitschnitt nicht schreibbar: {err}", 3600)


class Mitschnittsitzung:
    """Legt sich um die echte Sitzung und schreibt mit, solange die Frist laeuft.

    Alles andere wird durchgereicht. Der Mitschnitt haengt an der Konfiguration
    und nicht an einem Merker im Speicher: so wirkt das Einschalten sofort und
    ueberlebt keinen Neustart laenger als die Frist.
    """

    def __init__(self, echt, cfg_holen):
        self._echt = echt
        self._cfg_holen = cfg_holen

    def __getattr__(self, name):
        echt = getattr(self._echt, name)
        if name not in ("get", "put", "post", "delete"):
            return echt

        def rufen(url, **kw):
            antwort = echt(url, **kw)
            try:
                if mitschnitt_aktiv(self._cfg_holen()):
                    mitschnitt_zeile(name.upper(), url, kw, antwort)
            except Exception:  # noqa: BLE001
                pass          # ein Mitschnitt darf den Abruf nie stoeren
            return antwort

        return rufen


# ===========================================================================
# Trockenlauf
#
# Die Stufe vor dem ersten echten Befehl: was WUERDE gesendet, welche Sperre
# greift? Er oeffnet keine Verbindung und braucht keinen laufenden Dienst -
# gerade dann will man es wissen.
#
# Er laeuft durch DENSELBEN Code wie ein echter Befehl. Eine zweite
# Beschreibung dessen, was gesendet wuerde, liefe mit dem Sendecode
# auseinander - das ist die Fehlerklasse, die bei Renault fuenf Themennamen
# falsch stehen liess.
# ===========================================================================
class TrockenAntwort:
    status_code = 204
    text = ""
    content = b"{}"

    def raise_for_status(self):
        return None

    def json(self):
        # Nur fuer einen Fall gebraucht: Home Connect liest vor einem Start
        # ohne Programmschluessel das am Geraet gewaehlte Programm.
        return {"data": {"key": "<das am Geraet gewaehlte Programm>"}}


class Trockensitzung:
    """Nimmt Anfragen entgegen, statt sie zu senden."""

    def __init__(self):
        self.schritte = []

    def _merken(self, methode, url, kw):
        self.schritte.append({
            "methode": methode, "url": url,
            "rumpf": str(kw.get("data") or kw.get("json") or ""),
        })
        return TrockenAntwort()

    def get(self, url, **kw):
        return self._merken("GET", url, kw)

    def put(self, url, **kw):
        return self._merken("PUT", url, kw)

    def post(self, url, **kw):
        return self._merken("POST", url, kw)

    def delete(self, url, **kw):
        return self._merken("DELETE", url, kw)

    def close(self):
        return None


def trockenlauf(aktion: str, geraet: str, programm: str = "") -> int:
    """Zeigt, was der Befehl taete. Sendet nichts."""
    cfg = config()
    z = zugang()
    marken = token_lesen()
    lox = stand_lesen(DATEI_LOXONE)
    geraete = []
    for nr, g in sorted((lox.get("geraete") or {}).items(), key=lambda kv: ganz(kv[0], 0)):
        g = dict(g)
        g["nummer"] = ganz(nr, 0)
        geraete.append(g)

    zeilen = ["Trockenlauf: es wird NICHTS gesendet.", ""]
    zeilen.append(f"[INFO] Aktion '{aktion}', Geraet '{geraet}'"
                  + (f", Programm '{programm}'" if programm else ""))
    zeilen.append(f"[INFO] Bekannte Geraete aus dem letzten Abbild: {len(geraete)}")
    if not geraete:
        zeilen.append("[INFO] Ohne Abbild laesst sich kein Geraet aufloesen - erst einen "
                      "Abruf abwarten. Die Sperren unten gelten trotzdem.")

    zeilen.append(f"[{'OK]    ' if cfg.get('steuerung_ein') else 'SPERRE]'} Schreibende Befehle "
                  + ("zugelassen" if cfg.get("steuerung_ein") else
                     "GESPERRT (Reiter Einstellungen, Haken 'Schreibende Befehle zulassen')"))

    b = {"aktion": aktion, "geraet": geraet}
    if programm:
        b["programm"] = programm
    sitzung = Trockensitzung()
    try:
        ok, meldung, _ = befehl_ausfuehren(sitzung, cfg, z, marken, geraete, b)
    except Exception as err:  # noqa: BLE001
        ok, meldung = 0, fehlertext(err)

    zeilen.append("")
    # Die Meldung stammt aus dem echten Codepfad und sagt dort "gesendet".
    # In einem Trockenlauf waere das eine Falschaussage - deshalb steht davor,
    # was wirklich geschehen ist: nichts.
    zeilen.append(f"[{'OK]    ' if ok else 'FEHL]  '} Der Befehl WUERDE "
                  + ("angenommen." if ok else "abgewiesen."))
    zeilen.append(f"         Wortlaut eines echten Laufs: {meldung}")
    zeilen.append("")
    if sitzung.schritte:
        zeilen.append("Diese Anfragen gingen hinaus, wenn es kein Trockenlauf waere:")
        for i, s in enumerate(sitzung.schritte, start=1):
            zeilen.append(f"  {i}. {s['methode']} {mitschnitt_maskieren(s['url'])}")
            if s["rumpf"]:
                zeilen.append(f"     Rumpf: {mitschnitt_maskieren(s['rumpf'])}")
    else:
        zeilen.append("Es waere keine einzige Anfrage hinausgegangen - eine Sperre hat "
                      "vorher gegriffen. Genau dafuer ist der Trockenlauf da.")
    print("\n".join(zeilen))
    return 0


# ---------------------------------------------------------------------------
# Hilfsfunktionen
# ---------------------------------------------------------------------------
def zahl(wert, nachkomma: int | None = 0):
    """Zahl oder None. Nie 0 als Ersatz fuer 'weiss nicht'."""
    if wert is None or wert == "" or wert is True or wert is False:
        return None if not isinstance(wert, bool) else (1 if wert else 0)
    try:
        f = float(str(wert).replace(",", "."))
    except (TypeError, ValueError):
        return None
    if nachkomma is None:
        return f
    return round(f, nachkomma) if nachkomma else int(round(f))


def miele_zahl(wert, nachkomma: int = 0):
    """Miele-Zahl. null = kann das Geraet nicht, -32768 = gerade kein Wert."""
    if wert is None:
        return None
    try:
        f = float(wert)
    except (TypeError, ValueError):
        return None
    if int(f) == MIELE_LEER:
        return None
    return round(f, nachkomma) if nachkomma else int(round(f))


def miele_dauer(paar) -> int | None:
    """Miele fuehrt Zeiten als [Stunden, Minuten]."""
    if not isinstance(paar, (list, tuple)) or len(paar) < 2:
        return None
    h, m = miele_zahl(paar[0]), miele_zahl(paar[1])
    if h is None and m is None:
        return None
    return (h or 0) * 60 + (m or 0)


def hc_kurz(wert) -> str:
    """Aus 'BSH.Common.EnumType.OperationState.Run' wird 'Run'."""
    s = str(wert or "")
    return s.rsplit(".", 1)[-1] if "." in s else s


def kopfzeilen(token: str, sprache: str = "") -> dict:
    """Vor mancher Schnittstelle sitzt ein Waechter, der die Vorgabe von
    python-requests als User-Agent abweist. An jede Anfrage gehoeren
    User-Agent, Accept, Accept-Language und Accept-Encoding."""
    h = {
        "Authorization": "Bearer " + token,
        "Accept": "application/vnd.bsh.sdk.v1+json, application/json",
        "Accept-Encoding": "gzip, deflate",
        # Ohne ermittelte Fassung ohne Nummer - nie eine geratene.
        "User-Agent": ("LoxBerry-Weissware/" + FASSUNG) if FASSUNG else "LoxBerry-Weissware",
    }
    if sprache:
        h["Accept-Language"] = sprache
    return h


# ---------------------------------------------------------------------------
# Fehlermeldungen, die sagen, wer geantwortet hat
# ---------------------------------------------------------------------------
class AnmeldungAbgewiesen(RuntimeError):
    """Bauliste C3: der Token-Endpunkt weist das Erneuerungstoken ab (invalid_grant)."""


def fehlertext(err: Exception) -> str:
    if isinstance(err, AnmeldungAbgewiesen):
        return str(err)
    name = type(err).__name__
    inhalt = str(err) or name
    klein = inhalt.lower()

    status = getattr(getattr(err, "response", None), "status_code", None)
    if status == 429:
        return ("Der Anbieter hat wegen zu vieler Anfragen abgewiesen (429). Den Takt in "
                "den Einstellungen vergroessern. Home Connect nennt das in seinen Best "
                "Practices ausdruecklich als haeufigsten Fehler.")
    if status == 401:
        return ("Die Anmeldung wurde abgewiesen (401). Das Zugriffstoken ist abgelaufen oder "
                "zurueckgezogen worden - im Reiter Einstellungen neu anmelden.")
    if status == 403:
        return ("Zugriff verweigert (403). Meist fehlt eine Berechtigung: bei Home Connect "
                "der Umfang 'Control' oder 'Settings', bei Miele der Umfang "
                "'mcs_thirdparty_write'.")
    if status == 404:
        return ("Der Anbieter kennt diesen Abruf fuer dieses Geraet nicht (404). Meist "
                "beherrscht das Geraet die Funktion nicht.")
    if status == 409:
        return ("Der Anbieter hat den Befehl abgelehnt (409). Bei Home Connect heisst das fast "
                "immer: die Fernstart-Freigabe ist am Geraet nicht gedrueckt, oder das Geraet "
                "ist gerade nicht in einem Zustand, in dem der Befehl erlaubt ist.")
    if status and 500 <= int(status) < 600:
        return f"Der Anbieter meldet einen eigenen Fehler (HTTP {status}). Das liegt nicht am LoxBerry."

    if "timed out" in klein or name in ("Timeout", "ReadTimeout", "ConnectTimeout"):
        return ("Zeitueberlauf: der Anbieter hat nicht geantwortet. Meist eine gestoerte "
                "Internetverbindung oder eine Stoerung beim Anbieter.")
    if name in ("ConnectionError", "NewConnectionError"):
        if "name or service not known" in klein or "nodename" in klein:
            return ("Namensaufloesung fehlgeschlagen: der DNS-Server des LoxBerry antwortet "
                    "nicht.")
        return f"Verbindung nicht moeglich: {inhalt}"
    if "<html" in klein or "<!doctype" in klein:
        return ("Es kam HTML statt JSON zurueck - geantwortet hat also ein vorgelagerter "
                "Dienst (Proxy, Portal, Fehlerseite), nicht die Schnittstelle des Anbieters.")
    return f"{name}: {inhalt}"


# ===========================================================================
# Anbieter: Home Connect
#
# Anmeldung ueber den Device Flow. Der passt zu einem Geraet ohne Bildschirm:
# der Dienst holt einen Benutzercode, der Mensch tippt ihn in einem beliebigen
# Browser ein, der Dienst fragt derweil im Sekundentakt nach dem Token.
# Belegt: api-docs.home-connect.com/authorization (Device Flow).
# ===========================================================================
def hc_host(cfg: dict) -> str:
    return HC_HOST_SIM if cfg.get("hc_simulator") else HC_HOST


def hc_geraete_anfordern(sitzung, cfg: dict, token: str) -> list:
    """GET /api/homeappliances -> data.homeappliances[]"""
    a = sitzung.get(hc_host(cfg) + "/api/homeappliances",
                    headers=kopfzeilen(token, cfg["sprache"]), timeout=30)
    a.raise_for_status()
    return ((a.json() or {}).get("data") or {}).get("homeappliances") or []


def hc_abschnitt(sitzung, cfg: dict, token: str, haid: str, pfad: str, schluessel: str) -> dict:
    """Einen Abschnitt lesen und als {key: value} zurueckgeben.

    Ein Geraet, das gerade kein Programm faehrt, antwortet auf
    /programs/active mit 404. Das ist KEIN Fehler, sondern die Antwort
    'laeuft nichts' - deshalb wird sie hier zu einem leeren Verzeichnis und
    nicht zu einer Stoerung.
    """
    a = sitzung.get(hc_host(cfg) + "/api/homeappliances/" + haid + pfad,
                    headers=kopfzeilen(token, cfg["sprache"]), timeout=30)
    if a.status_code in (404, 409):
        return {}
    a.raise_for_status()
    d = (a.json() or {}).get("data") or {}
    if schluessel == "":            # /programs/active liefert ein einzelnes Objekt
        out = {"__key": d.get("key")}
        for o in d.get("options") or []:
            out[str(o.get("key"))] = o.get("value")
        return out
    return {str(e.get("key")): e.get("value") for e in (d.get(schluessel) or [])}


def hc_abbilden(geraet: dict, status: dict, settings: dict, aktiv: dict,
                gewaehlt: dict | None = None) -> dict:
    """Home-Connect-Antworten auf das gemeinsame Modell.

    Die Schluesselnamen stammen aus der Dokumentation (States, Settings,
    Programs and Options).
    """
    zustand = HC_ZUSTAND.get(hc_kurz(status.get("BSH.Common.Status.OperationState")))
    # Ein ausgeschaltetes Geraet meldet oft gar keinen OperationState; dann
    # entscheidet der Netzschalter.
    if zustand is None and "BSH.Common.Setting.PowerState" in settings:
        zustand = AUS if hc_kurz(settings["BSH.Common.Setting.PowerState"]) != "On" else BEREIT
    tuer = hc_kurz(status.get("BSH.Common.Status.DoorState"))
    rest = zahl(aktiv.get("BSH.Common.Option.RemainingProgramTime"))
    start = zahl(aktiv.get("BSH.Common.Option.StartInRelative"))
    return {
        "anbieter": "homeconnect",
        "id": str(geraet.get("haId") or ""),
        "name": str(geraet.get("name") or ""),
        "marke": str(geraet.get("brand") or ""),
        "typ": str(geraet.get("type") or ""),
        "verbunden": 1 if geraet.get("connected") else 0,
        "zustand": zustand,
        "zustand_text": hc_kurz(status.get("BSH.Common.Status.OperationState")),
        "tuer_offen": None if tuer == "" else (1 if tuer == "Open" else 0),
        "programm": str(aktiv.get("__key") or ""),
        "programm_text": str(aktiv.get("__key") or "").rsplit(".", 1)[-1],
        # Das am Geraet GEWAEHLTE Programm - gelesen, solange keines laeuft.
        # Nur Home Connect fuehrt es getrennt; bei Miele und SmartThings
        # bleibt es leer, und leer heisst hier "nicht verfuegbar", nicht
        # "keines gewaehlt".
        "gewaehlt": str((gewaehlt or {}).get("__key") or ""),
        "gewaehlt_text": str((gewaehlt or {}).get("__key") or "").rsplit(".", 1)[-1],
        "fortschritt": zahl(aktiv.get("BSH.Common.Option.ProgramProgress")),
        # Home Connect liefert Zeiten in SEKUNDEN. Fuer Loxone sind Minuten
        # brauchbarer, und die uebrigen Anbieter liefern ohnehin Minuten.
        "restzeit_min": None if rest is None else int(round(rest / 60)),
        "startzeit_min": None if start is None else int(round(start / 60)),
        "laufzeit_min": (lambda v: None if v is None else int(round(v / 60)))(
            zahl(aktiv.get("BSH.Common.Option.ElapsedProgramTime"))),
        "fernstart_frei": (lambda v: None if v is None else (1 if v else 0))(
            status.get("BSH.Common.Status.RemoteControlStartAllowed")),
        "fernbedienung_frei": (lambda v: None if v is None else (1 if v else 0))(
            status.get("BSH.Common.Status.RemoteControlActive")),
        "netz_ein": (lambda v: None if v == "" else (1 if v == "On" else 0))(
            hc_kurz(settings.get("BSH.Common.Setting.PowerState"))),
        # Home Connect liefert weder Energie- noch Wasserverbrauch.
        "energie_kwh": None,
        "wasser_l": None,
        "temperatur": zahl(aktiv.get("LaundryCare.Washer.Option.Temperature")
                           or aktiv.get("Cooking.Oven.Option.SetpointTemperature")),
        "schleuderdrehzahl": zahl(str(aktiv.get("LaundryCare.Washer.Option.SpinSpeed") or "")
                                  .rsplit(".", 1)[-1].replace("RPM", "")),
        "roh": {"status": status, "settings": settings, "programm": aktiv},
    }


def hc_lesen(sitzung, cfg: dict, token: str) -> list:
    geraete = []
    for g in hc_geraete_anfordern(sitzung, cfg, token):
        haid = str(g.get("haId") or "")
        if not haid:
            continue
        if not g.get("connected"):
            # Ein getrenntes Geraet nach Werten zu fragen kostet nur Anfragen
            # und liefert 409. Der Eintrag bleibt trotzdem bestehen, damit in
            # Loxone nicht ploetzlich ein Geraet verschwindet.
            geraete.append(hc_abbilden(g, {}, {}, {}))
            continue
        status = hc_abschnitt(sitzung, cfg, token, haid, "/status", "status")
        settings = hc_abschnitt(sitzung, cfg, token, haid, "/settings", "settings")
        aktiv = hc_abschnitt(sitzung, cfg, token, haid, "/programs/active", "")
        gewaehlt = {}
        if not aktiv.get("__key"):
            # Laeuft nichts, antwortet /programs/active mit 404 - und
            # 'programm' blieb bis 0.9.6 leer, solange das Geraet still stand.
            # Wer einen gezielten Start bauen will, braucht aber genau dann den
            # Schluessel. Gelesen wird deshalb ERSATZWEISE das am Geraet
            # gewaehlte Programm: derselbe eine Abruf, nur ein anderer Pfad,
            # also keine zusaetzliche Last auf der Ratengrenze.
            gewaehlt = hc_abschnitt(sitzung, cfg, token, haid, "/programs/selected", "")
        geraete.append(hc_abbilden(g, status, settings, aktiv, gewaehlt))
    return geraete


def hc_befehl(sitzung, cfg: dict, token: str, haid: str, aktion: str, wert=None):
    """Schreibende Befehle. 204 heisst laut Dokumentation: angenommen."""
    kopf = kopfzeilen(token, cfg["sprache"])
    kopf["Content-Type"] = "application/vnd.bsh.sdk.v1+json"
    basis = hc_host(cfg) + "/api/homeappliances/" + haid
    if aktion == "start":
        # Ohne Programmschluessel wird das am Geraet gewaehlte Programm
        # gestartet - dafuer muss es dort ausgewaehlt sein.
        if not wert:
            a = sitzung.get(basis + "/programs/selected", headers=kopf, timeout=30)
            a.raise_for_status()
            wert = ((a.json() or {}).get("data") or {}).get("key")
            if not wert:
                raise ValueError("Am Geraet ist kein Programm gewaehlt.")
        return sitzung.put(basis + "/programs/active", headers=kopf,
                           data=json.dumps({"data": {"key": wert, "options": []}}), timeout=30)
    if aktion == "stop":
        return sitzung.delete(basis + "/programs/active", headers=kopf, timeout=30)
    if aktion in ("pause", "fortsetzen"):
        schluessel = ("BSH.Common.Command.PauseProgram" if aktion == "pause"
                      else "BSH.Common.Command.ResumeProgram")
        return sitzung.put(basis + "/commands/" + schluessel, headers=kopf,
                           data=json.dumps({"data": {"key": schluessel, "value": True}}),
                           timeout=30)
    if aktion in ("ein", "aus"):
        z = ("BSH.Common.EnumType.PowerState.On" if aktion == "ein"
             else "BSH.Common.EnumType.PowerState.Off")
        return sitzung.put(basis + "/settings/BSH.Common.Setting.PowerState", headers=kopf,
                           data=json.dumps({"data": {"key": "BSH.Common.Setting.PowerState",
                                                     "value": z}}), timeout=30)
    raise ValueError("Home Connect kennt die Aktion '%s' nicht." % aktion)


# ===========================================================================
# Anbieter: Miele
#
# Anmeldung ueber den Authorization Code Grant Flow - einen Device Flow gibt
# es bei Miele nicht. Der Mensch oeffnet die Anmeldeadresse im Browser, meldet
# sich an und wird auf die redirect_uri umgeleitet; aus deren Adresse kopiert
# er den Code zurueck in die Oberflaeche. Umstaendlich, aber der einzige Weg,
# der ohne oeffentlich erreichbaren LoxBerry auskommt.
# Belegt: developer.miele.com/docs/authorization2.
# ===========================================================================
def miele_lesen(sitzung, cfg: dict, token: str) -> list:
    a = sitzung.get(MIELE_HOST + "/v1/devices",
                    params={"language": str(cfg["sprache"])[:2]},
                    headers=kopfzeilen(token), timeout=30)
    a.raise_for_status()
    roh = a.json() or {}
    geraete = []
    for kennung, g in (roh.items() if isinstance(roh, dict) else []):
        geraete.append(miele_abbilden(str(kennung), g or {}))
    return geraete


def miele_abbilden(kennung: str, g: dict) -> dict:
    ident = g.get("ident") or {}
    zustand_roh = g.get("state") or {}
    typ = (ident.get("type") or {})
    status = zustand_roh.get("status") or {}
    stufe = MIELE_ZUSTAND.get(miele_zahl(status.get("value_raw")))
    fern = zustand_roh.get("remoteEnable") or {}
    eco = zustand_roh.get("ecoFeedback") or {}
    # ecoFeedback kann null sein - dann gibt es keinen Verbrauch, keine 0.
    if not isinstance(eco, dict):
        eco = {}
    return {
        "anbieter": "miele",
        "id": kennung,
        "name": str(ident.get("deviceName") or typ.get("value_localized") or kennung),
        "marke": "Miele",
        "typ": str(typ.get("value_localized") or ""),
        "verbunden": 0 if stufe is None else 1,
        "zustand": stufe,
        "zustand_text": str(status.get("value_localized") or ""),
        "tuer_offen": (lambda v: None if v is None else (1 if v else 0))(
            zustand_roh.get("signalDoor")),
        "programm": str((zustand_roh.get("ProgramID") or {}).get("value_raw") or ""),
        "programm_text": str((zustand_roh.get("ProgramID") or {}).get("value_localized") or ""),
        # Miele fuehrt kein getrenntes "gewaehltes" Programm - das Feld
        # bleibt leer, damit alle drei Anbieter denselben Satz Felder haben.
        "gewaehlt": "",
        "gewaehlt_text": "",
        "fortschritt": miele_fortschritt(zustand_roh),
        "restzeit_min": miele_dauer(zustand_roh.get("remainingTime")),
        "startzeit_min": miele_dauer(zustand_roh.get("startTime")),
        "laufzeit_min": miele_dauer(zustand_roh.get("elapsedTime")),
        # Miele nennt drei Freigaben; mobileStart ist die, die einen Start
        # aus der Ferne ueberhaupt erlaubt.
        "fernstart_frei": (lambda v: None if v is None else (1 if v else 0))(
            fern.get("mobileStart")),
        "fernbedienung_frei": (lambda v: None if v is None else (1 if v else 0))(
            fern.get("fullRemoteControl")),
        "netz_ein": None if stufe is None else (0 if stufe == AUS else 1),
        "energie_kwh": miele_zahl(eco.get("currentEnergyConsumption", {}).get("value")
                                  if isinstance(eco.get("currentEnergyConsumption"), dict)
                                  else None, 2),
        "wasser_l": miele_zahl(eco.get("currentWaterConsumption", {}).get("value")
                               if isinstance(eco.get("currentWaterConsumption"), dict)
                               else None, 1),
        "temperatur": miele_temperatur(zustand_roh.get("targetTemperature")),
        "schleuderdrehzahl": miele_zahl((zustand_roh.get("spinningSpeed") or {}).get("value_raw")),
        "roh": g,
    }


def miele_fortschritt(zustand_roh: dict):
    """Miele liefert keinen Fortschritt in Prozent - er wird aus verstrichener
    und verbleibender Zeit gerechnet. Fehlt eine der beiden, gibt es keinen
    Wert; eine 0 waere geraten."""
    vergangen = miele_dauer(zustand_roh.get("elapsedTime"))
    rest = miele_dauer(zustand_roh.get("remainingTime"))
    if vergangen is None or rest is None or (vergangen + rest) <= 0:
        return None
    return int(round(100.0 * vergangen / (vergangen + rest)))


def miele_temperatur(liste):
    """targetTemperature ist eine Liste von Zonen. Genommen wird die erste,
    die einen Wert hat. Miele fuehrt Temperaturen in Hundertstel Grad."""
    if not isinstance(liste, (list, tuple)):
        return None
    for eintrag in liste:
        if not isinstance(eintrag, dict):
            continue
        v = miele_zahl(eintrag.get("value_raw"))
        if v is None:
            continue
        return round(v / 100.0, 1)
    return None


# Miele-Aktionen: processAction. Zahlen aus der Dokumentation.
MIELE_AKTION = {"start": 1, "stop": 2, "pause": 3, "fortsetzen": 1}


def miele_befehl(sitzung, cfg: dict, token: str, kennung: str, aktion: str, wert=None):
    # 'wert' (der Programmschluessel) wird hier bewusst nicht ausgewertet:
    # processAction kennt keinen. befehl_ausfuehren() weist einen Start mit
    # Programmschluessel fuer Miele deshalb schon vorher ab, statt ihn
    # stillschweigend fallen zu lassen.
    kopf = kopfzeilen(token)
    kopf["Content-Type"] = "application/json"
    if aktion in ("ein", "aus"):
        # powerOn/powerOff sind eigene Felder, nicht processAction.
        rumpf = {"powerOn": True} if aktion == "ein" else {"powerOff": True}
    elif aktion in MIELE_AKTION:
        rumpf = {"processAction": MIELE_AKTION[aktion]}
    else:
        raise ValueError("Miele kennt die Aktion '%s' nicht." % aktion)
    return sitzung.put(MIELE_HOST + "/v1/devices/" + kennung + "/actions",
                       headers=kopf, data=json.dumps(rumpf), timeout=30)


# ===========================================================================
# Anbieter: SmartThings
#
# ACHTUNG - der Vorbehalt zu diesem Anbieter:
# Samsung hat die Lebensdauer neu ausgestellter Personal Access Tokens am
# 30.12.2024 auf 24 Stunden verkuerzt und die Ratengrenzen gesenkt. Fuer
# Dauerbetrieb verlangt Samsung eine "Service Integration" - eine registrierte
# SmartApp mit oeffentlich erreichbarem Webhook, was ein LoxBerry hinter einem
# Router nicht ohne Weiteres kann.
#
# Dieses Plugin unterstuetzt deshalb nur den PAT-Weg, und die Oberflaeche sagt
# ausdruecklich, dass das Token taeglich erneuert werden muss. Ein Plugin, das
# so etwas verschweigt, waere schlimmer als keins.
# ===========================================================================
ST_TYPEN = {
    "washer": "Waschmaschine", "dryer": "Trockner", "dishwasher": "Geschirrspueler",
    "oven": "Backofen", "refrigerator": "Kuehlschrank", "microwave": "Mikrowelle",
}


def st_lesen(sitzung, cfg: dict, token: str) -> list:
    a = sitzung.get(ST_HOST + "/devices", headers=kopfzeilen(token), timeout=30)
    a.raise_for_status()
    geraete = []
    for g in (a.json() or {}).get("items") or []:
        kennung = str(g.get("deviceId") or "")
        if not kennung:
            continue
        z = sitzung.get(ST_HOST + "/devices/" + kennung + "/status",
                        headers=kopfzeilen(token), timeout=30)
        if z.status_code == 404:
            zustand = {}
        else:
            z.raise_for_status()
            zustand = z.json() or {}
        geraete.append(st_abbilden(g, zustand))
    return geraete


def st_wert(zustand: dict, faehigkeit: str, feld: str):
    """SmartThings schachtelt: components -> main -> capability -> attribut."""
    haupt = ((zustand.get("components") or {}).get("main") or {})
    return ((haupt.get(faehigkeit) or {}).get(feld) or {}).get("value")


def st_abbilden(g: dict, zustand: dict) -> dict:
    haupt = ((zustand.get("components") or {}).get("main") or {})
    # Der Betriebszustand steckt je nach Geraeteart in einer anderen
    # Faehigkeit. Genommen wird die erste, die etwas liefert.
    roh_zustand = None
    # Welche Faehigkeit geantwortet hat, wird GEMERKT: bis 0.9.6 las das
    # Plugin aus vier Geraetefamilien, schaltete aber ausnahmslos ueber
    # washerOperatingState. Ein Geschirrspueler wurde damit gelesen und nicht
    # geschaltet, und Samsung antwortete mit einem Fehler, dessen Grund in der
    # Meldung unterging.
    st_faehigkeit = ""
    for faehigkeit, feld in (("washerOperatingState", "machineState"),
                             ("dryerOperatingState", "machineState"),
                             ("dishwasherOperatingState", "machineState"),
                             ("ovenOperatingState", "machineState"),
                             ("switch", "switch")):
        v = st_wert(zustand, faehigkeit, feld)
        if v:
            roh_zustand = str(v)
            st_faehigkeit = faehigkeit
            break
    rest = None
    for faehigkeit in ("washerOperatingState", "dryerOperatingState",
                       "dishwasherOperatingState", "ovenOperatingState"):
        v = st_wert(zustand, faehigkeit, "completionTime")
        if v:
            rest = st_restzeit(v)
            break
    typ = str((g.get("deviceTypeName") or g.get("name") or "")).lower()
    return {
        "anbieter": "smartthings",
        "id": str(g.get("deviceId") or ""),
        "name": str(g.get("label") or g.get("name") or ""),
        "marke": str((g.get("manufacturerName") or "Samsung")),
        "typ": next((v for k, v in ST_TYPEN.items() if k in typ), typ),
        "verbunden": 1 if roh_zustand is not None else 0,
        "zustand": ST_ZUSTAND.get((roh_zustand or "").lower()),
        "zustand_text": roh_zustand or "",
        "tuer_offen": (lambda v: None if v is None else (1 if str(v) == "open" else 0))(
            st_wert(zustand, "contactSensor", "contact")),
        "programm": str(st_wert(zustand, "washerOperatingState", "washerJobState")
                        or st_wert(zustand, "dryerOperatingState", "dryerJobState") or ""),
        "programm_text": str(st_wert(zustand, "washerOperatingState", "washerJobState")
                             or st_wert(zustand, "dryerOperatingState", "dryerJobState") or ""),
        # SmartThings fuehrt kein getrenntes "gewaehltes" Programm.
        "gewaehlt": "",
        "gewaehlt_text": "",
        # SmartThings liefert keinen Fortschritt in Prozent.
        "fortschritt": None,
        "restzeit_min": rest,
        "startzeit_min": None,
        "laufzeit_min": None,
        "fernstart_frei": (lambda v: None if v is None else (1 if str(v) == "on" else 0))(
            st_wert(zustand, "remoteControlStatus", "remoteControlEnabled")),
        "fernbedienung_frei": (lambda v: None if v is None else (1 if str(v) == "on" else 0))(
            st_wert(zustand, "remoteControlStatus", "remoteControlEnabled")),
        "netz_ein": (lambda v: None if v is None else (1 if str(v) == "on" else 0))(
            st_wert(zustand, "switch", "switch")),
        "energie_kwh": zahl(st_wert(zustand, "powerConsumptionReport", "powerConsumption"), 2)
                       if isinstance(st_wert(zustand, "powerConsumptionReport",
                                             "powerConsumption"), (int, float)) else None,
        "wasser_l": None,
        "temperatur": zahl(st_wert(zustand, "temperatureMeasurement", "temperature"), 1),
        "schleuderdrehzahl": None,
        "st_faehigkeit": st_faehigkeit,
        "roh": {"geraet": g, "zustand": haupt},
    }


def st_restzeit(zeitpunkt) -> int | None:
    """SmartThings meldet einen Fertigzeitpunkt (ISO 8601), keine Restzeit."""
    from datetime import datetime, timezone
    try:
        s = str(zeitpunkt).replace("Z", "+00:00")
        ende = datetime.fromisoformat(s)
        if ende.tzinfo is None:
            ende = ende.replace(tzinfo=timezone.utc)
        rest = (ende - datetime.now(timezone.utc)).total_seconds() / 60.0
    except (TypeError, ValueError):
        return None
    return max(0, int(round(rest)))


# Die Zustands-Aktionen laufen ueber DIE Faehigkeit, die das Geraet fuehrt -
# sie steht als 'st_faehigkeit' im Abbild. Nur ein/aus geht immer ueber
# 'switch'. Ein leerer Eintrag heisst: nimm die Faehigkeit des Geraets.
ST_BEFEHL = {
    "start": ("", "setMachineState", ["run"]),
    "stop": ("", "setMachineState", ["stop"]),
    "pause": ("", "setMachineState", ["pause"]),
    "fortsetzen": ("", "setMachineState", ["run"]),
    "ein": ("switch", "on", []),
    "aus": ("switch", "off", []),
}

# Faehigkeiten, die setMachineState kennen. 'switch' steht bewusst nicht
# darin: ein Geraet, das nur einen Schalter fuehrt, kann kein Programm starten.
ST_ZUSTANDSFAEHIG = ("washerOperatingState", "dryerOperatingState",
                     "dishwasherOperatingState", "ovenOperatingState")


def st_befehl(sitzung, cfg: dict, token: str, kennung: str, aktion: str, wert=None,
              geraet_faehigkeit: str = ""):
    # 'wert' (der Programmschluessel) wird hier bewusst nicht ausgewertet -
    # setMachineState kennt nur run/stop/pause. befehl_ausfuehren() weist
    # einen Start mit Programmschluessel fuer SmartThings vorher ab.
    if aktion not in ST_BEFEHL:
        raise ValueError("SmartThings kennt die Aktion '%s' nicht." % aktion)
    faehigkeit, befehl, argumente = ST_BEFEHL[aktion]
    if faehigkeit == "":
        faehigkeit = str(geraet_faehigkeit or "")
        if faehigkeit not in ST_ZUSTANDSFAEHIG:
            # Abweisen statt an die falsche Faehigkeit senden: Samsung
            # antwortet sonst mit einem Fehler, dessen Grund niemand sieht.
            raise ValueError(
                "Dieses SmartThings-Geraet fuehrt keine Betriebszustands-Faehigkeit "
                "(gemeldet: '%s'). Programme lassen sich daran nicht starten, "
                "anhalten oder abbrechen; 'ein' und 'aus' gehen." % (geraet_faehigkeit or "keine"))
    kopf = kopfzeilen(token)
    kopf["Content-Type"] = "application/json"
    rumpf = {"commands": [{"component": "main", "capability": faehigkeit,
                           "command": befehl, "arguments": argumente}]}
    return sitzung.post(ST_HOST + "/devices/" + kennung + "/commands",
                        headers=kopf, data=json.dumps(rumpf), timeout=30)


# ===========================================================================
# Token verwalten
# ===========================================================================
def oauth_antwort(a) -> tuple:
    """Wertet die Antwort eines Token-Endpunkts aus, ohne an Nicht-JSON zu scheitern.

    Nachfassung 30.10.2026 (0.9.44 am Geraet): "Anmeldung abschliessen" endete
    in einem Traceback (requests JSONDecodeError in a.json()) - Home Connect
    hatte am Token-Endpunkt KEIN JSON geliefert, und was es statt dessen war,
    stand nirgends. Die Erneuerung meldete seit Tagen nur "400 Bad Request"
    ohne den Grund aus der Antwort.

    Rueckgabe: (Verzeichnis, Beschreibung). Das Verzeichnis ist {}, wenn kein
    JSON-Objekt kam. Die Beschreibung lautet "HTTP <n>, Inhaltstyp <t>, Text:
    <hoechstens 200 Zeichen>" und geht durch mitschnitt_maskieren(): ein Token
    im Antworttext erscheint nur als seine Laenge.
    """
    stand = getattr(a, "status_code", 0)
    try:
        art = str((getattr(a, "headers", None) or {}).get("Content-Type") or "")
    except Exception:  # noqa: BLE001
        art = ""
    try:
        roh = str(getattr(a, "text", "") or "")
    except Exception:  # noqa: BLE001
        roh = ""
    d = {}
    if roh.strip():
        try:
            d = a.json()
        except ValueError:
            # requests.exceptions.JSONDecodeError ist ein ValueError - der
            # Fall vom 30.10.: HTML, Klartext oder ein abgeschnittener Rumpf.
            d = {}
    if not isinstance(d, dict):
        d = {}
    # HTML ohne Marken: lesbar bleibt der Titel ("403 Forbidden" o. a.), und
    # fehlertext() ersetzt die Meldung dann nicht durch den allgemeinen
    # HTML-Hinweis, der Status und Inhaltstyp verschluckte.
    kurz = " ".join(re.sub(r"<[^>]{0,500}>", " ", roh).split())
    if len(kurz) > 200:
        kurz = kurz[:200] + " ..."
    return d, "HTTP %s, Inhaltstyp %s, Text: %s" % (
        stand, art.split(";")[0].strip() or "(keiner)",
        mitschnitt_maskieren(kurz) if kurz else "(leer)")


def oauth_fehler(d: dict) -> tuple:
    """error und error_description einer OAuth-Antwort (RFC 6749 5.2), gekuerzt und maskiert."""
    grund = " ".join(str(d.get("error") or "").split())[:80]
    erkl = " ".join(str(d.get("error_description") or "").split())[:200]
    return mitschnitt_maskieren(grund), mitschnitt_maskieren(erkl)


def _token_erneuern(sitzung, anbieter: str, titel: str, url: str, daten: dict,
                    vorgabe_s: int, marken: dict) -> str:
    """Gibt ein gueltiges Zugriffstoken zurueck, erneuert es bei Bedarf.

    Bauliste C3 (02.10.2026; weissware_agenten/code Befunde 3 und 16):
      * eine Antwort ohne nicht leeres access_token ist ein Fehlschlag mit Grund
        (bis 0.9.36: "Zugriffstoken erneuert" und null in token.json);
      * laesst sich token.json nicht schreiben, gilt die Erneuerung als
        gescheitert - gemeldet, nicht als Erfolg protokolliert;
      * 400/401 mit invalid_grant heisst: Anmeldung abgelaufen oder
        zurueckgezogen, bitte neu anmelden (AnmeldungAbgewiesen);
      * solange das alte Zugriffstoken gilt, wird mit ihm weitergelesen - ein
        einzelner gescheiterter Versuch im Vorlauf laesst den Anbieter nicht
        mehr ausfallen.
    Erneuert wird zehn Minuten vor Ablauf - wer bis zur letzten Sekunde
    wartet, faengt sich bei jeder Uhrabweichung eine 401 ein.
    """
    alt = marken.get(anbieter) or {}
    jetzt = time.time()
    bis = ganz(alt.get("gueltig_bis"), 0)
    alt_token = alt.get("access_token") if isinstance(alt.get("access_token"), str) else ""
    if alt_token and jetzt < bis - 600:
        return alt_token
    if not alt.get("refresh_token"):
        raise RuntimeError("%s ist nicht angemeldet." % titel)
    try:
        a = sitzung.post(url, data=daten, timeout=30)
        # Nachfassung 30.10.2026: die Antwort laeuft ueber oauth_antwort() - bei 400
        # steht der Grund (error, error_description) im Protokoll statt nur
        # "400 Bad Request" (so am Geraet seit rund 15 Tagen); Nicht-JSON mit
        # Status, Inhaltstyp und gekuerztem, maskiertem Text. Nie ein Token.
        neu, beschreibung = oauth_antwort(a)
        grund, erkl = oauth_fehler(neu)
        if a.status_code in (400, 401) and (grund == "invalid_grant" or
                                            "invalid_grant" in str(getattr(a, "text", "") or "")):
            raise AnmeldungAbgewiesen(
                "%s: Anmeldung ungueltig - bitte neu anmelden (HTTP %d, invalid_grant%s). Das "
                "Erneuerungstoken ist abgelaufen oder zurueckgezogen - im Reiter Einstellungen "
                "neu anmelden." % (titel, a.status_code, (": " + erkl) if erkl else ""))
        if a.status_code == 400 or (a.status_code == 401 and grund):
            if grund:
                raise RuntimeError("%s hat die Erneuerung abgewiesen (HTTP %d): %s%s.%s"
                                   % (titel, a.status_code, grund, (" - " + erkl) if erkl else "",
                                      _client_hinweis(grund)))
            raise RuntimeError("%s hat die Erneuerung abgewiesen, ohne OAuth-Fehlerangabe (%s)."
                               % (titel, beschreibung))
        a.raise_for_status()
        zugriff = neu.get("access_token")
        if not isinstance(zugriff, str) or not zugriff.strip():
            raise RuntimeError("%s: Antwort ohne Zugriffstoken (%s) - die Erneuerung gilt "
                               "als gescheitert." % (titel, beschreibung))
        erneuerung = neu.get("refresh_token")
        marke = {
            "access_token": zugriff,
            "refresh_token": erneuerung if isinstance(erneuerung, str) and erneuerung
            else alt["refresh_token"],
            "gueltig_bis": int(time.time()) + ganz(neu.get("expires_in"), vorgabe_s),
        }
        if not token_eintragen(anbieter, marke):
            raise RuntimeError("%s: das erneuerte Zugriffstoken liess sich nicht in %s schreiben "
                               "- die Erneuerung gilt als gescheitert." % (titel, DATEI_TOKEN))
    except Exception as err:  # noqa: BLE001
        if alt_token and jetzt < bis:
            melde_gebremst("erneuern_" + anbieter,
                           "%s: Erneuerung gescheitert (%s) - es wird mit dem bisherigen "
                           "Zugriffstoken weitergelesen, gueltig noch %d s."
                           % (titel, fehlertext(err), int(bis - jetzt)), 900)
            return alt_token
        raise
    marken[anbieter] = marke
    _LOG.info("%s: Zugriffstoken erneuert.", titel)
    return zugriff


def hc_token_erneuern(sitzung, cfg: dict, z: dict, marken: dict) -> str:
    """Home Connect: das Zugriffstoken laeuft laut Dokumentation nach 86400 s ab."""
    # client_secret NUR mitsenden, wenn eines hinterlegt ist.
    #
    # Eine Anwendung, die bei Home Connect mit dem Device Flow angelegt wurde,
    # ist ein oeffentlicher Client: das Portal vergibt ihr eine Client-ID und
    # KEIN Geheimnis. Bis 0.9.21 ging das Feld bedingungslos mit, bei leerem
    # Feld also "client_secret=" - und eine leere Client-Anmeldung ist etwas
    # anderes als gar keine; sie kann mit 400 abgewiesen werden. Die Anmeldung
    # selbst (Device Flow) haette weiter funktioniert, die ERNEUERUNG nach
    # Ablauf des Zugriffstokens nicht: das Plugin haette rund einen Tag
    # gearbeitet und dann aufgehoert.
    #
    # ABGELEITET, NICHT GEMESSEN: hier gibt es kein Home-Connect-Konto. Der
    # Weg ist trotzdem der sichere - ein weggelassener optionaler Parameter
    # ist nie schlechter als ein leerer -, und fuer Anwendungen MIT Geheimnis
    # aendert sich nichts.
    hc = marken.get("homeconnect") or {}
    daten = {"grant_type": "refresh_token",
             "refresh_token": hc.get("refresh_token"),
             "client_id": z["hc_client_id"]}
    if z["hc_client_secret"]:
        daten["client_secret"] = z["hc_client_secret"]
    return _token_erneuern(sitzung, "homeconnect", "Home Connect",
                           hc_host(cfg) + "/security/oauth/token", daten, 86400, marken)


def miele_token_erneuern(sitzung, cfg: dict, z: dict, marken: dict) -> str:
    mi = marken.get("miele") or {}
    return _token_erneuern(sitzung, "miele", "Miele", MIELE_HOST + "/thirdparty/token",
                           {"grant_type": "refresh_token",
                            "refresh_token": mi.get("refresh_token"),
                            "client_id": z["miele_client_id"],
                            "client_secret": z["miele_client_secret"]},
                           2592000, marken)


# ===========================================================================
# Abruf ueber alle eingeschalteten Anbieter
# ===========================================================================
def alle_lesen(sitzung, cfg: dict, z: dict, marken: dict) -> tuple:
    """Rueckgabe: (Liste der Geraete, Verzeichnis der Ausfaelle je Anbieter).

    Faellt ein Anbieter aus, bleiben die uebrigen gueltig. Was ausgefallen
    ist, wird benannt - schweigend eine kurze Liste zu liefern waere
    schlimmer als ein benannter Fehler.
    """
    geraete = []
    ausfaelle = {}

    if cfg.get("hc_ein"):
        try:
            token = hc_token_erneuern(sitzung, cfg, z, marken)
            geraete += hc_lesen(sitzung, cfg, token)
        except Exception as err:  # noqa: BLE001
            ausfaelle["homeconnect"] = fehlertext(err)
            melde_gebremst("ab_hc", "Home Connect: " + ausfaelle["homeconnect"], 900)

    if cfg.get("miele_ein"):
        try:
            token = miele_token_erneuern(sitzung, cfg, z, marken)
            geraete += miele_lesen(sitzung, cfg, token)
        except Exception as err:  # noqa: BLE001
            ausfaelle["miele"] = fehlertext(err)
            melde_gebremst("ab_miele", "Miele: " + ausfaelle["miele"], 900)

    if cfg.get("st_ein"):
        try:
            if not z["st_token"]:
                raise RuntimeError("Es ist kein SmartThings-Token hinterlegt.")
            geraete += st_lesen(sitzung, cfg, z["st_token"])
        except Exception as err:  # noqa: BLE001
            text = fehlertext(err)
            if "401" in text or "abgewiesen" in text:
                text += (" Bei SmartThings ist das fast immer das 24-Stunden-Ende des "
                         "Personal Access Token: Samsung laesst neu ausgestellte Token seit "
                         "dem 30.12.2024 nur noch einen Tag gelten.")
            ausfaelle["smartthings"] = text
            melde_gebremst("ab_st", "SmartThings: " + text, 900)

    # Stabile Reihenfolge, damit die laufenden Nummern in Loxone nicht bei
    # jedem Abruf springen.
    geraete.sort(key=lambda g: (g.get("anbieter") or "", g.get("id") or ""))
    return geraete, ausfaelle


def geraet_schluessel(g: dict) -> str:
    """Die dauerhafte Kennung eines Geraets: Anbieter und dessen eigene Id."""
    return (str(g.get("anbieter") or "") + "|" + str(g.get("id") or ""))


def nummern_zuordnen(liste: list) -> dict:
    """Vergibt feste Geraetenummern und haelt sie in einer Datei fest.

    Eine Nummer aus enumerate() ist keine Adresse: faellt ein Geraet weg oder
    antwortet ein Anbieter nicht, rueckt jedes nachfolgende um eins vor - und
    der virtuelle Eingang, das MQTT-Thema und die Ausgangsadresse zeigen still
    auf ein anderes Geraet. Kein Fehler, keine Meldung, nur falsche Werte.

    Deshalb:
      * Beim ERSTEN Lauf wird genau so nummeriert, wie die bisherige Zaehlung
        ausfiel (sortierte Liste, 1-basiert). Bestehende Anlagen behalten damit
        ihre Adressen - ein Update darf keine Loxone-Verdrahtung umlegen.
      * Danach behaelt jedes bekannte Geraet seine Nummer.
      * Neue Geraete bekommen die naechste freie Nummer.
      * Eine einmal vergebene Nummer wird NICHT neu vergeben, auch wenn das
        Geraet verschwindet. Sonst erbte ein neues Geraet die Adresse des
        alten.

    Rueckgabe: {schluessel: nummer} fuer die Geraete dieses Durchgangs.
    """
    roh = json_lesen(DATEI_NUMMERN)
    bekannt = {}
    for k, v in roh.items():
        n = ganz(v, 0)
        if n > 0:
            bekannt[str(k)] = n

    schluessel = [geraet_schluessel(g) for g in liste]
    geaendert = False
    if not bekannt:
        for i, s in enumerate(schluessel, start=1):
            if s not in bekannt:
                bekannt[s] = i
                geaendert = True
    else:
        frei = max(bekannt.values()) + 1
        for s in schluessel:
            if s not in bekannt:
                bekannt[s] = frei
                frei += 1
                geaendert = True
    if geaendert:
        if not json_schreiben(DATEI_NUMMERN, bekannt):
            # Ohne die Datei waeren die Nummern beim naechsten Start wieder
            # anders. Das gehoert gemeldet, nicht verschwiegen.
            melde_gebremst("nummern",
                           "Die Geraetenummern liessen sich nicht nach {0} schreiben. "
                           "Bis das behoben ist, koennen sich die Nummern nach einem "
                           "Neustart verschieben.".format(DATEI_NUMMERN), 3600)
        else:
            _LOG.info("Geraetenummern vergeben: %s",
                      ", ".join("%s=%d" % (s, bekannt[s]) for s in schluessel))
    return {s: bekannt[s] for s in schluessel}


def befehl_senden(sitzung, cfg: dict, z: dict, marken: dict, geraet: dict,
                  aktion: str, wert=None):
    anbieter = geraet.get("anbieter")
    if anbieter == "homeconnect":
        return hc_befehl(sitzung, cfg, hc_token_erneuern(sitzung, cfg, z, marken),
                         geraet["id"], aktion, wert)
    if anbieter == "miele":
        return miele_befehl(sitzung, cfg, miele_token_erneuern(sitzung, cfg, z, marken),
                            geraet["id"], aktion, wert)
    if anbieter == "smartthings":
        return st_befehl(sitzung, cfg, z["st_token"], geraet["id"], aktion, wert,
                         geraet.get("st_faehigkeit", ""))
    raise ValueError("Unbekannter Anbieter '%s'." % anbieter)


# ===========================================================================
# Warteschlange
# ===========================================================================
def antwort_schreiben(kennung: str, ok: int, meldung: str, zusatz: dict | None = None) -> None:
    ORDNER_ANTWORTEN.mkdir(parents=True, exist_ok=True)
    d = {"ok": ok, "meldung": meldung, "ts": int(time.time())}
    if zusatz:
        d.update(zusatz)
    json_schreiben(ORDNER_ANTWORTEN / f"{kennung}.json", d)
    grenze = time.time() - 900
    for alt in ORDNER_ANTWORTEN.glob("*.json"):
        try:
            if alt.stat().st_mtime < grenze:
                alt.unlink()
        except OSError:
            pass


def geraet_waehlen(geraete: list, schluessel):
    """Nimmt die feste Geraetenummer oder die Kennung des Anbieters.

    Bis 0.9.6 stand hier geraete[n - 1], also die POSITION in der Liste des
    laufenden Durchgangs. Faellt ein Anbieter aus, waehrend ein anderer
    liefert, ruecken die uebrigen Geraete auf; derselbe Aufruf traf dann ein
    anderes Geraet. Massgeblich ist jetzt die Nummer aus geraetenummern.json,
    die nummern_zuordnen() an jedes Geraet haengt.
    """
    s = str(schluessel or "").strip()
    for g in geraete:
        if str(g.get("id") or "").upper() == s.upper():
            return g
    try:
        n = int(s)
    except (TypeError, ValueError):
        # Nicht auf 1 raten: was nicht ins Muster passt, wird gemeldet.
        return None
    for g in geraete:
        if ganz(g.get("nummer"), 0) == n:
            return g
    return None


def befehl_ausfuehren(sitzung, cfg: dict, z: dict, marken: dict, geraete: list,
                      b: dict) -> tuple:
    """Rueckgabe: (ok, Meldung, Zusatzfelder).

    ok = 1 angenommen, 0 abgelehnt. "Angenommen" heisst: der Anbieter hat die
    Anfrage mit 2xx quittiert. Ob das Geraet den Befehl ausfuehrt, zeigt erst
    der naechste Abruf - das steht so in jeder Antwort.
    """
    aktion = str(b.get("aktion") or "")

    if aktion == "abruf":
        return (1, "Sofortabruf eingeplant.", {})

    if not cfg.get("steuerung_ein"):
        return (0, "Die Steuerung ist ausgeschaltet. Reiter Einstellungen, "
                   "Haken 'Schreibende Befehle zulassen'.", {})
    if not geraete:
        return (0, "Es ist noch kein Geraet bekannt. Erst einen Abruf abwarten.", {})

    g = geraet_waehlen(geraete, b.get("geraet"))
    if g is None:
        return (0, f"Geraet '{b.get('geraet')}' gibt es nicht. Bekannt sind "
                   f"{len(geraete)} Geraete.", {})

    if aktion == "start" and g.get("fernstart_frei") == 0:
        # Abweisen statt senden: der Anbieter antwortet sonst mit 409, und der
        # Grund - die fehlende Freigabe am Geraet - geht in der Fehlermeldung
        # unter. So steht er in der Antwort.
        return (0, f"'{g.get('name')}' hat keine Fernstart-Freigabe. Diese Freigabe wird am "
                   f"Geraet selbst gegeben (bei Home Connect die Taste 'Fernstart', bei Miele "
                   f"'MobileStart') und gilt meist nur bis zum Programmende.", {})

    if aktion == "start" and b.get("programm") and g.get("anbieter") != "homeconnect":
        # Einen Programmschluessel wertet NUR Home Connect aus: hc_befehl()
        # setzt ihn in den Rumpf von PUT /programs/active ein. miele_befehl()
        # und st_befehl() nehmen den Wert zwar als Parameter entgegen, lesen
        # ihn aber nirgends - bis 0.9.6 startete ein Befehl mit Programm dort
        # stillschweigend das am Geraet gewaehlte Programm und meldete OK=1.
        # Das ist die stille Falschaussage: der Anwender bekommt eine
        # Bestaetigung fuer etwas, das nicht geschehen ist. Was nicht ins
        # Muster passt, wird gemeldet und nicht zurechtgebogen.
        return (0, f"Ein Programmschluessel laesst sich nur bei Home Connect angeben. "
                   f"'{g.get('name')}' gehoert zu {g.get('anbieter')}; dort startet der "
                   f"Befehl ausschliesslich das am Geraet gewaehlte Programm. Den Parameter "
                   f"'programm' weglassen.", {})

    if aktion in SOLLWERT_AKTIONEN:
        # Bauliste C7 (X-7, Entscheidung Nr. 19, 02.10.2026): Ein/Aus ist ein
        # Sollwert. Derselbe Wert an dasselbe Geraet binnen SOLLWERT_FENSTER_S,
        # verglichen mit dem zuletzt GESENDETEN, geht nicht noch einmal hinaus.
        # Start, Stopp und Pause sind Auftraege und bleiben ungebremst (Nr. 28).
        # Bis 0.9.36 gingen drei gleiche "aus" als drei PUT an Home Connect
        # (weissware_agenten/code, Befund 7).
        letzte = _LETZTER_SOLLWERT.get(geraet_schluessel(g))
        if letzte and letzte[0] == aktion and 0 <= time.time() - letzte[1] <= SOLLWERT_FENSTER_S:
            return (1, f"'{aktion}' an '{g.get('name')}' wurde vor {int(time.time() - letzte[1])} s "
                       f"gesendet - derselbe Wert geht binnen {SOLLWERT_FENSTER_S} s nicht noch "
                       f"einmal hinaus (unveraendert).",
                    {"geraet": g.get("id"), "anbieter": g.get("anbieter"), "unveraendert": 1})
    nachsatz = (" Der Anbieter hat die Anfrage angenommen; ob das Geraet den Befehl "
                "ausfuehrt, zeigt der naechste Abruf.")
    try:
        antwort = befehl_senden(sitzung, cfg, z, marken, g, aktion, b.get("programm") or None)
    except ValueError as err:
        return (0, str(err), {})
    if antwort is None:
        return (0, "Der Anbieter hat nicht geantwortet.", {})
    if 200 <= antwort.status_code < 300:
        if aktion in SOLLWERT_AKTIONEN:
            _LETZTER_SOLLWERT[geraet_schluessel(g)] = (aktion, time.time())
        return (1, f"'{aktion}' an '{g.get('name')}' gesendet." + nachsatz,
                {"geraet": g.get("id"), "anbieter": g.get("anbieter"),
                 "http": antwort.status_code})
    kurz = (antwort.text or "")[:300].replace("\n", " ")
    if antwort.status_code == 409:
        kurz += (" - bei Home Connect heisst 409 fast immer: Fernstart am Geraet nicht "
                 "freigegeben, oder der Befehl passt nicht zum aktuellen Zustand.")
    return (0, f"Der Anbieter hat '{aktion}' abgelehnt (HTTP {antwort.status_code}): {kurz}",
            {"geraet": g.get("id"), "http": antwort.status_code})


# Ein Auftrag, der beim Dienststart aelter ist, hat niemanden mehr, der auf
# ihn wartet: wer einreiht, wartet hoechstens WW_WARTEN_WEB = 12 s auf die
# Antwort (ww_lib.php). 60 s wie BatterieBMS 0.9.25 und ZendureSolarFlow
# 0.9.26 (Entscheidung des Hausherrn vom 18.09.2026).
BEFEHL_VERFALL_S = 60

# Bauliste C7: Ein/Aus eines Geraets ist ein Sollwert (X-7, Nr. 19).
SOLLWERT_AKTIONEN = ("ein", "aus")
SOLLWERT_FENSTER_S = 60
_LETZTER_SOLLWERT: dict = {}


def befehl_alter(b: dict, datei: Path):
    """Alter eines Auftrags in Sekunden: aus seinem "ts", sonst aus der Datei;
    None, wenn beides fehlt."""
    ts = str(b.get("ts", ""))
    if re.fullmatch(r"[0-9]{1,12}", ts):
        return time.time() - int(ts)
    try:
        return time.time() - datei.stat().st_mtime
    except OSError:
        return None


def alte_befehle_verwerfen() -> None:
    """Beim Dienststart: liegende Auftraege, die aelter als BEFEHL_VERFALL_S
    sind, verwerfen statt ausfuehren.

    Bis 0.9.31 fuehrte ein frisch gestarteter Dienst jeden liegenden Auftrag
    aus, gleich wie alt - der Reiter Test reihte auch ohne laufenden Dienst
    ein. Ein "start" fuer die Waschmaschine lief damit Stunden spaeter
    ungefragt an (in WSL gemessen, Pruefung-Weissware-0.9.32, Faelle B1, B3).
    Der Zeitpunkt kommt aus dem Auftrag ("ts", seit 0.9.32 von
    ww_befehl_absetzen() gesetzt), sonst aus der Datei. Mehr als 5 s in der
    Zukunft (Uhr zurueckgesprungen) gilt ebenfalls als veraltet. Nur beim
    Start; im Betrieb holt der Dienst jeden Auftrag im naechsten Durchlauf ab.
    """
    try:
        dateien = sorted(ORDNER_BEFEHLE.glob("*.json"))
    except OSError:
        return
    jetzt = time.time()
    for datei in dateien:
        b = json_lesen(datei)
        ts = str(b.get("ts", ""))
        if re.fullmatch(r"[0-9]{1,12}", ts):
            alter = jetzt - int(ts)
        else:
            try:
                alter = jetzt - datei.stat().st_mtime
            except OSError:
                continue
        if -5 <= alter <= BEFEHL_VERFALL_S:
            continue
        try:
            datei.unlink()
        except OSError as err:
            melde_gebremst("queue_alt_" + datei.stem,
                           "Veralteter Auftrag {0} liess sich nicht entfernen ({1}).".format(
                               datei.name, err), 900)
            continue
        antwort_schreiben(datei.stem, 0, "Beim Dienststart verworfen: veraltet.")
        _LOG.warning("Warteschlange beim Start: Auftrag %s, %d s alt - VERWORFEN, nicht "
                     "ausgefuehrt.", re.sub(r"[^a-z0-9_]", "", str(b.get("aktion") or "?")),
                     int(alter))


def warteschlange(sitzung, cfg: dict, z: dict, marken: dict, geraete: list) -> int:
    """Arbeitet die Warteschlange ab.

    Rueckgabe: -1 kein Sofortabruf, sonst die Zahl der Sekunden, die noch
    gewartet wird, bevor der naechste Abruf laeuft (0 = sofort).
    """
    ORDNER_BEFEHLE.mkdir(parents=True, exist_ok=True)
    sofort = -1
    for datei in sorted(ORDNER_BEFEHLE.glob("*.json")):
        b = json_lesen(datei)
        kennung = datei.stem
        # Bauliste C8: das Alter VOR dem Loeschen bestimmen (die Datei ist der
        # Rueckfall, wenn der Auftrag kein ts traegt).
        alter = befehl_alter(b, datei)
        # ERST loeschen, DANN ausfuehren - und wenn das Loeschen scheitert,
        # gar nicht ausfuehren.
        #
        # Bis 0.9.0 wurde ein Fehler beim Loeschen verschluckt und der Befehl
        # trotzdem abgearbeitet. Die Datei bleibt dann liegen und wird in
        # JEDEM weiteren Durchgang erneut ausgefuehrt. Bei einem Abruf waere
        # das nur Last; bei "Waschmaschine starten" laeuft das Geraet jede
        # Runde neu an. Lieber ein gemeldeter Stillstand als eine Schleife,
        # die Geraete schaltet.
        try:
            datei.unlink()
        except OSError as err:
            melde_gebremst("queue_" + kennung,
                           "Befehlsdatei {0} liess sich nicht entfernen ({1}) - der "
                           "Befehl wird NICHT ausgefuehrt, sonst liefe er endlos "
                           "erneut. Schreibrechte auf {2} pruefen.".format(
                               datei.name, err, ORDNER_BEFEHLE), 900)
            continue
        if not b:
            antwort_schreiben(kennung, 0, "Befehlsdatei war leer oder unlesbar.")
            continue
        if alter is None or not -5 <= alter <= BEFEHL_VERFALL_S:
            # Bauliste C8 (02.10.2026): die Verfallspruefung gilt auch im
            # laufenden Betrieb, nicht nur beim Dienststart. Hing der Dienst in
            # einem Abruf, lief ein "start" bis 0.9.36 Minuten spaeter ungefragt
            # an (weissware_agenten/code, Befund 8). Fehlt jede Zeitangabe,
            # faellt die Pruefung geschlossen aus.
            antwort_schreiben(kennung, 0, "Verworfen: veraltet - der Auftrag lag %s in der "
                              "Warteschlange (Grenze %d s)." % (
                                  "unbestimmt lange" if alter is None else "%d s" % int(alter),
                                  BEFEHL_VERFALL_S))
            _LOG.warning("Warteschlange: Auftrag %s, %s alt - VERWORFEN, nicht ausgefuehrt.",
                         re.sub(r"[^a-z0-9_]", "", str(b.get("aktion") or "?")),
                         "?" if alter is None else "%d s" % int(alter))
            continue
        try:
            ok, meldung, zusatz = befehl_ausfuehren(sitzung, cfg, z, marken, geraete, b)
        except Exception as err:  # noqa: BLE001
            ok, meldung, zusatz = 0, fehlertext(err), {}
        antwort_schreiben(kennung, ok, meldung, zusatz)
        _LOG.info("Befehl %s (%s): ok=%s %s", kennung, b.get("aktion"), ok, meldung)
        if not ok:
            continue
        if b.get("aktion") == "abruf":
            sofort = 0
        elif b.get("aktion") in SCHALTAKTIONEN and (sofort < 0 or sofort > NACHFASS_S) \
                and not (zusatz or {}).get("unveraendert"):
            # Nachfass-Abruf: ohne ihn stehen LAEUFT und ZUSTAND bis zum
            # naechsten regulaeren Takt auf dem alten Wert - ab Werk 300 s,
            # einstellbar bis 7200 s. Die eigene Anleitung verlangt aber vom
            # Anwender, nach einem Start LAEUFT auszuwerten; die Antwort darauf
            # muss also kommen, solange jemand hinsieht.
            sofort = NACHFASS_S
    return sofort


# ===========================================================================
# Abbild schreiben
# ===========================================================================
MQTT_FELDER = (
    "name", "anbieter",
    "zustand", "zustand_text", "laeuft", "fertig", "verbunden", "tuer_offen",
    "fortschritt", "restzeit_min", "startzeit_min", "laufzeit_min",
    "fernstart_frei", "fernbedienung_frei", "netz_ein", "energie_kwh",
    "wasser_l", "temperatur", "schleuderdrehzahl", "programm_text",
    # Hinten angehaengt, nie dazwischen: bestehende Anlagen finden sonst nicht
    # mehr, was sie suchen. fertig_um wurde bis 0.9.6 zwar gerechnet, kam aber
    # an keinem Ausgabeweg an.
    "fertig_um",
    # Das am Geraet gewaehlte Programm - nur Home Connect fuehrt es.
    "gewaehlt_text",
    # Bauliste C5: ob der Anbieter dieses Geraets im letzten Lauf geantwortet
    # hat, und wann es zuletzt gelesen wurde - beide fluechtig, in jedem Lauf.
    "ok", "ts",
)


def ableiten(g: dict) -> dict:
    """Zwei Felder, die aus dem Zustand folgen und in Loxone am meisten
    gebraucht werden."""
    z = g.get("zustand")
    g["laeuft"] = None if z is None else (1 if z == LAEUFT else 0)
    g["fertig"] = None if z is None else (1 if z == FERTIG else 0)
    if not g.get("zustand_text"):
        g["zustand_text"] = ZUSTAND_TEXT.get(z, "")
    rest = g.get("restzeit_min")
    # Bauliste C11 (Festlegung fertig_um, 02.10.2026): der Fertigzeitpunkt gilt
    # nur, solange ein Programm laeuft (laeuft oder pausiert). Danach hat er
    # keine Aussage und geht einmal als "-" hinaus - ein vergangener Zeitpunkt
    # bleibt nie stehen. Bis 0.9.36 blieb er nach dem Programmende retained
    # stehen (weissware_agenten/mqtt Befund 3).
    g["fertig_um"] = (int(time.time() + rest * 60)
                      if rest is not None and z in (LAEUFT, PAUSIERT) else None)
    return g


# Weissware-c1 (02.10.2026): die Felder, die bei einem getrennten Geraet aus dem
# letzten Stand stehen bleiben - alle Zustandsfelder der Ausgabewege. Nicht
# dabei: Name, Anbieter, verbunden (die liefert der Anbieter auch fuer ein
# getrenntes Geraet) sowie ok und ts (die setzt der Dienst je Lauf).
GETRENNT_STEHEN = tuple(f for f in MQTT_FELDER
                        if f not in ("name", "anbieter", "verbunden", "ok", "ts")) + ("programm", "gewaehlt")


def getrennt_fortschreiben(vorher: dict, jetzt: dict) -> None:
    """Ein Geraet, das sein Anbieter als getrennt fuehrt (verbunden = 0), liefert
    keine Zustaende. Seine zuletzt gemessenen bleiben stehen (Entscheidung 8) -
    wie die retained Themen ueber MQTT; verbunden = 0 sagt, dass sie alt sind.

    Bis 0.9.36 standen im Abbild None, und der Endpunkt antwortete
    ZUSTAND=-;LAEUFT=-;..., waehrend MQTT die Zustaende stehen liess
    (Baubericht vb_ww, Frage 3; VERBESSERUNGEN_OFFEN, Weissware-c1).

    Uebernommen wird nur von DEMSELBEN Geraet (Anbieter und Kennung) unter
    derselben Nummer, und nur, was der Anbieter in diesem Lauf nicht liefert.
    Gab es nie einen Stand (getrennt seit dem ersten Abruf), bleibt es beim
    Strich: dann liegt der Wert nicht vor."""
    for nr, g in jetzt.items():
        if g.get("verbunden") != 0:
            continue
        alt = vorher.get(nr)
        if not isinstance(alt, dict) or geraet_schluessel(alt) != geraet_schluessel(g):
            continue
        for feld in GETRENNT_STEHEN:
            if g.get(feld) is None or g.get(feld) == "":
                if alt.get(feld) is not None and alt.get(feld) != "":
                    g[feld] = alt[feld]


def _haus_bereiche():
    """0.9.62 (Entscheidung des Hausherrn 23.11.2026 "Nur gemeinsame Bereiche", Regeln/07): das gemeinsame
    Modul haus_bereiche.py neben dem Dienst, beim ersten Aufruf geladen."""
    hier = os.path.dirname(os.path.abspath(__file__))
    if hier not in sys.path:
        sys.path.insert(0, hier)
    import haus_bereiche  # noqa: E402
    return haus_bereiche


def praefix_haus_melden(praefix):
    """0.9.62: einmal je Aenderung eine Protokollzeile, solange das Praefix auf einen gemeinsamen Bereich unter
    haus/ faellt; der Versand bleibt, wie er ist. Rueckgabe der gemeldete Bereich oder ""."""
    hb = _haus_bereiche()
    bereich = hb.hb_melden_faellig(praefix)
    if bereich:
        _LOG.warning("%s", hb.hb_logtext(praefix, bereich))
    return bereich


def abbild_schreiben(stand: dict, cfg: dict, ok: int, fehler: str, ausfaelle: dict,
                     fehler_folge: int = 0) -> dict:
    """Bei einem fehlgeschlagenen Abruf bleiben die zuletzt gueltigen Werte
    stehen, und der Zeitstempel wird NICHT aufgefrischt - sonst bliebe ALTER
    klein, woran aber die Ausfallerkennung in Loxone haengt."""
    geraete = stand.get("geraete") or {}
    lox = {
        "ok": ok,
        "fehler": fehler,
        "ausfaelle": ausfaelle,
        "letzter_versuch": int(time.time()),
        "anzahl_geraete": len(geraete),
        "geraete": geraete,
    }
    if stand.get("ts"):
        lox["ts"] = int(stand["ts"])
    if stand_schreiben(DATEI_LOXONE, lox):
        json_schreiben(DATEI_CACHE, {"ts": int(time.time()), "ok": ok, "fehler": fehler,
                                     "ausfaelle": ausfaelle, "geraete": geraete})

    praefix = str(cfg.get("mqtt_topic") or "weissware").strip("/") or "weissware"
    praefix_haus_melden(praefix)   # 0.9.62: im gemeinsamen Bereich? melden, nicht anhalten
    # Ueber MQTT gibt es kein "Alter": beim Senden ist es immer null. Wer die
    # Ausfallerkennung auch auf diesem Weg haben will, braucht den ZEITSTEMPEL
    # des letzten erfolgreichen Abrufs und rechnet auf der Gegenseite. Ohne ihn
    # ist ein toter Dienst von einem gesunden nicht zu unterscheiden: es kommt
    # schlicht nichts mehr, die letzten Werte stehen weiter im Broker, und
    # geraetN/laeuft behaelt die 1, die es zuletzt hatte.
    #
    # In Loxone: Alter = (Loxone-Zeit + 1230768000) - ts.
    #
    # fehler_folge trennt "hakt kurz" von "seit Stunden tot"; ok allein tut das
    # nicht. Beides geht auch bei einem FEHLGESCHLAGENEN Abruf hinaus - sonst
    # kaeme auf dem Regelweg bei einer Stoerung gar nichts an.
    grund = {"ok": ok, "ts": ganz(stand.get("ts"), 0), "fehler_folge": int(fehler_folge)}
    # Je Anbieter ein Ausfallmerker. Feste Themen fuer alle drei, auch fuer die
    # ausgeschalteten: ein Thema, das mal da ist und mal nicht, taugt in Loxone
    # nicht als Eingang. Ein Text als Wert waere hier falsch - die Begruendung
    # steht im Protokoll und im Reiter Test, in Loxone gehoert eine Zahl hin.
    for a in ANBIETER:
        grund["ausfall/" + a] = 1 if a in (ausfaelle or {}) else 0
    grund["ausfaelle"] = len(ausfaelle or {})
    # Gruppe 44 (B1): das Lebenszeichen zaehler geht in jedem Lauf hinaus, fluechtig (Regeln/07 :256).
    grund["zaehler"] = zaehler_weiter()
    # Bauliste C5 (Festlegung zu MQTT Befund 1, 02.10.2026): je Geraet ein
    # eigenes ok und ts, fluechtig, in jedem Lauf. ok bleibt das Gesamtzeichen;
    # schweigt nur ein Anbieter, gehen seine Geraete auf 0, ihre Zustaende
    # bleiben stehen (Nr. 8). Faellt alles aus, sind alle Geraete 0.
    for nummer, g in geraete.items():
        grund["geraet%s/ok" % nummer] = 1 if ok and ganz(g.get("ok"), 1) == 1 else 0
        grund["geraet%s/ts" % nummer] = ganz(g.get("ts"), ganz(stand.get("ts"), 0))
        # Gruppe 44 (E5e): Startlogik je Geraet - fluechtig, in jedem Lauf (0/0 ohne Automatik).
        aw, ag = (_G44.get("auto") or {}).get(str(nummer), (0, 0))
        grund["geraet%s/auto_wartet" % nummer] = int(aw)
        grund["geraet%s/auto_grund" % nummer] = int(ag)
    if cfg.get("mqtt_ein"):
        immer = None if mqtt_voll_faellig(praefix) else set(grund)
        if not ok:
            mqtt_senden(grund, praefix, immer)
        else:
            paare = dict(grund)
            paare["geraete"] = len(geraete)
            for nummer, g in geraete.items():
                if ganz(g.get("ok"), 1) == 0:
                    # Anbieter schweigt: die Zustaende bleiben stehen (Nr. 8),
                    # es geht nur geraetN/ok = 0 hinaus (oben).
                    continue
                # Ein Feld, das ein erfolgreicher Abruf nicht liefert, geht als
                # "-" hinaus (Bauliste C11, Nr. 5). Ein getrenntes Geraet
                # (verbunden = 0) liefert gar nichts - seine Zustaende bleiben
                # stehen (Nr. 8, weissware_agenten/code: ohne Befund). Seit
                # Weissware-c1 traegt das Abbild sie (getrennt_fortschreiben());
                # was es nie gab, geht auch hier nicht als "-" hinaus.
                ohne = None if g.get("verbunden") == 0 else "-"
                for feld in MQTT_FELDER:
                    if feld in ("ok", "ts"):
                        continue
                    v = g.get(feld)
                    # Gruppe 44: -1-Regel - ein MESSWERT ohne Aussage geht als -1 (temperatur -999)
                    # hinaus, ein Zustand weiter als "-" (mqtt_messwert(), MESSWERT_FEHLWERT).
                    paare[f"geraet{nummer}/{feld}"] = ((mqtt_messwert(feld, v) if ohne == "-" else ohne)
                                                       if (v is None or v == "") else v)
            mqtt_senden(paare, praefix, immer)
            entfernte_raeumen(praefix)
    praefixe_raeumen(cfg, praefix)
    return lox


# ===========================================================================
# Entfernte Geraete (Bauliste M2, Entscheidungen Nr. 8/16, 02.10.2026)
#
# Fuehrt ein Anbieter, der fehlerfrei geantwortet hat, ein Geraet nicht mehr,
# gilt es als entfernt: seine retained Themen bekommen EINMAL "-" retained, mit
# Merker in entfernt.json und Nachlesen beim Broker; der Endpunkt antwortet
# fuer diese Nummer GRUND=GERAET_ENTFERNT. Kommt das Geraet zurueck, bekommt es
# seine alte Nummer (geraetenummern.json) und der Eintrag faellt weg. Bis
# 0.9.36 blieben alle retained geraetN/* stehen, und HTTP sagte
# GERAET_UNBEKANNT wie bei einem Ausfall (weissware_agenten/mqtt Befund 2).
# ===========================================================================
DATEI_ENTFERNT = PDATA / "entfernt.json"


def entfernte_merken(vorher: dict, jetzt: dict, antwortend) -> None:
    """vorher/jetzt: Geraete nach Nummer; antwortend: Anbieter, die in diesem
    Lauf fehlerfrei geantwortet haben (nur deren Geraete koennen entfernt sein)."""
    d = json_lesen(DATEI_ENTFERNT)
    geaendert = False
    for nr in list(d):
        if nr in jetzt:
            del d[nr]
            geaendert = True
            _LOG.info("Geraet %s wird wieder gefuehrt - es gilt nicht mehr als entfernt.", nr)
    for nr, g in sorted(vorher.items(), key=lambda kv: ganz(kv[0], 0)):
        if nr in jetzt or nr in d or not isinstance(g, dict):
            continue
        if str(g.get("anbieter") or "") not in antwortend:
            continue
        d[nr] = {"anbieter": str(g.get("anbieter") or ""), "id": str(g.get("id") or ""),
                 "name": str(g.get("name") or ""), "seit": int(time.time()),
                 "geraeumt": 0, "versuche": 0}
        geaendert = True
        _LOG.warning("Geraet %s (%s, %s) wird vom Anbieter nicht mehr gefuehrt und gilt als "
                     "entfernt - seine zurueckbehaltenen MQTT-Themen bekommen einmal '-'.",
                     nr, d[nr]["anbieter"], mqtt_wert_saeubern(d[nr]["name"]))
    if geaendert:
        json_schreiben(DATEI_ENTFERNT, d)


def entfernte_raeumen(praefix: str) -> None:
    """Fuer jedes entfernte Geraet ohne Bestaetigung: alle retained Staemme
    einmal mit "-" retained senden, danach beim Broker nachlesen. Bestaetigt
    ist es erst, wenn der Broker auf jedem Thema "-" fuehrt (geraeumt 1). Ist
    der Broker nicht zu fragen, wird hoechstens dreimal gesendet (geraeumt 2,
    unbestaetigt); widerspricht er, hoechstens zehnmal (geraeumt 3)."""
    d = json_lesen(DATEI_ENTFERNT)
    offen = [nr for nr, e in d.items() if isinstance(e, dict) and ganz(e.get("geraeumt"), 0) == 0]
    if not offen:
        return
    z = mqtt_zustand()
    if not z["udpport"]:
        return
    staemme = [k[len("geraetN/"):] for k, v in RETAIN.items() if v and k.startswith("geraetN/")]
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
    except OSError as err:
        melde_gebremst("mqtt_socket", f"MQTT: Socket nicht moeglich ({err}).")
        return
    try:
        for nr in offen:
            themen = ["%s/geraet%s/%s" % (praefix, nr, st) for st in staemme]
            for t in themen:
                s.sendto(("retain %s -" % t).encode("utf-8"), ("127.0.0.1", z["udpport"]))
            for k in list(_MQTT_GESENDET):
                if k.startswith("%s/geraet%s/" % (praefix, nr)):
                    del _MQTT_GESENDET[k]
            time.sleep(0.3)
            werte: dict = {}
            lage, _ = mqtt_behalten_liste(themen, werte)
            e = d[nr]
            e["versuche"] = ganz(e.get("versuche"), 0) + 1
            if lage == "ok" and all(werte.get(t) == "-" for t in themen):
                e["geraeumt"] = 1
                _LOG.info("MQTT: Geraet %s gilt als entfernt - der Broker bestaetigt '-' auf "
                          "%d Themen.", nr, len(themen))
            elif lage != "ok" and e["versuche"] >= 3:
                e["geraeumt"] = 2
                _LOG.warning("MQTT: Geraet %s gilt als entfernt - '-' dreimal gesendet, der Broker "
                             "liess sich nicht befragen (unbestaetigt).", nr)
            elif e["versuche"] >= 10:
                e["geraeumt"] = 3
                _LOG.warning("MQTT: Geraet %s - der Broker fuehrt nach zehn Versuchen nicht auf allen "
                             "Themen '-'. Von Hand: mosquitto_pub -r -t <thema> -m -", nr)
    except OSError as err:
        melde_gebremst("mqtt_senden", f"MQTT: Senden fehlgeschlagen ({err}).")
    finally:
        s.close()
    json_schreiben(DATEI_ENTFERNT, d)


# ===========================================================================
# Fruehere Praefixe und "MQTT aus" (Bauliste I6, Entscheidung Nr. 26, 02.10.2026)
#
# Die Oberflaeche merkt beim Praefixwechsel das bisherige Praefix in
# weissware.json (mqtt_topic_alt) vor - damit steht es auch in der Zweitschrift.
# Der Dienst raeumt die retained Themen darunter ab, mit Nachlesen beim Broker,
# und haelt das Ergebnis in mqtt_praefixe_geraeumt.json fest; ist MQTT aus,
# raeumt er so EINMAL das aktuelle Praefix ab. Schaltet MQTT wieder ein, faellt
# der Merker des aktuellen Praefixes weg. Bis 0.9.36 blieben die Themen in beiden
# Faellen fuer immer stehen (weissware_agenten/mqtt Befunde 6 und 7).
# ===========================================================================
DATEI_PRAEFIXE_GERAEUMT = PDATA / "mqtt_praefixe_geraeumt.json"
PRAEFIX_FORM = re.compile(r"^[A-Za-z0-9_\-]+(/[A-Za-z0-9_\-]+)*$")


def praefixe_alt(cfg: dict) -> list:
    """Die vorgemerkten frueheren Praefixe - nur, was die Form eines Praefixes hat."""
    roh = cfg.get("mqtt_topic_alt")
    aus = []
    for p in (roh if isinstance(roh, list) else []):
        p = str(p).strip()
        if 0 < len(p) <= 64 and PRAEFIX_FORM.match(p) and p not in aus:
            aus.append(p)
    return aus


def praefix_raeumen_einmal(praefix: str) -> str:
    """Eine Runde: nachlesen, was retained steht, leere Nutzlast darauf, wieder
    nachlesen. Rueckgabe bestaetigt | offen | unbekannt."""
    z = mqtt_zustand()
    if not z["udpport"]:
        return "unbekannt"
    alle = ["%s/%s" % (praefix, t) for t in mqtt_leer_themen()]
    lage, belegt = mqtt_behalten_liste(alle)
    if lage == "ok" and not belegt:
        return "bestaetigt"
    senden = [t for t in alle if t in belegt] if lage == "ok" else alle
    try:
        s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        try:
            for t in senden:
                s.sendto(("retain %s " % t).encode("utf-8"), ("127.0.0.1", z["udpport"]))
        finally:
            s.close()
    except OSError as err:
        melde_gebremst("mqtt_senden", f"MQTT: Senden fehlgeschlagen ({err}).")
        return "unbekannt"
    if lage != "ok":
        return "unbekannt"
    time.sleep(0.3)
    lage2, belegt2 = mqtt_behalten_liste(senden)
    if lage2 == "ok":
        return "bestaetigt" if not belegt2 else "offen"
    return "unbekannt"


def praefixe_raeumen(cfg: dict, praefix: str) -> None:
    ziele = [p for p in praefixe_alt(cfg) if p != praefix]
    aus = not cfg.get("mqtt_ein")
    if aus:
        ziele.append(praefix)
    merk = json_lesen(DATEI_PRAEFIXE_GERAEUMT)
    geaendert = False
    if not aus and praefix in merk:
        # MQTT ist (wieder) an: der naechste Ausschalter raeumt erneut ab.
        del merk[praefix]
        geaendert = True
    jetzt = int(time.time())
    for p in ziele:
        e = merk.get(p) if isinstance(merk.get(p), dict) else {}
        if e.get("stand") == "bestaetigt":
            continue
        if e.get("stand") == "unbekannt" and 0 <= jetzt - ganz(e.get("ts"), 0) < 3600:
            continue
        neu = praefix_raeumen_einmal(p)
        merk[p] = {"stand": neu, "ts": jetzt}
        geaendert = True
        if neu == "bestaetigt":
            _LOG.info("MQTT: unter %s/ steht nichts mehr zurueckbehalten (vom Broker bestaetigt; %s).",
                      p, "MQTT aus" if p == praefix else "frueheres Praefix")
        elif neu == "offen":
            _LOG.warning("MQTT: unter %s/ stehen nach dem Abraeumen noch zurueckbehaltene Themen - "
                         "der naechste Lauf versucht es wieder.", p)
        else:
            melde_gebremst("praefix_" + p, "MQTT: unter %s/ wurde abgeraeumt, der Broker liess sich "
                           "aber nicht befragen - wiederholt wird in einer Stunde." % p)
    if geaendert:
        json_schreiben(DATEI_PRAEFIXE_GERAEUMT, merk)


DATEI_LAEUFE = PDATA / "laeufe.json"
LAEUFE_MAX = 200


def laeufe_fortschreiben(vorher: dict, jetzt: dict) -> None:
    """Haelt einen beendeten Programmlauf fest.

    energie_kwh und wasser_l sind Momentanwerte aus ecoFeedback und werden bei
    jedem Takt ueberschrieben; nach dem Quittieren sind sie fort. Wer wissen
    will, was der letzte Waschgang gekostet hat - die Kernfrage einer
    PV-gesteuerten Weissware -, braucht den Wert im Augenblick des Uebergangs.

    Festgehalten wird beim Uebergang laeuft -> fertig. Ein unbekannter
    Vorzustand loest nichts aus, sonst schriebe jeder Neustart einen Lauf mit,
    der laengst vorbei ist.

    Was der Anbieter nicht liefert, bleibt LEER - nie 0. Home Connect liefert
    weder Energie noch Wasser, SmartThings kein Wasser.
    """
    if not vorher:
        return
    neu = []
    for nummer, g in jetzt.items():
        alt = vorher.get(nummer)
        if not isinstance(alt, dict):
            continue
        if not (alt.get("laeuft") == 1 and g.get("fertig") == 1):
            continue
        def letzter(feld):
            return g.get(feld) if g.get(feld) is not None else alt.get(feld)
        neu.append({
            "ts": int(time.time()),
            "geraet": ganz(nummer, 0),
            "name": g.get("name") or "",
            "anbieter": g.get("anbieter") or "",
            "programm": g.get("programm_text") or alt.get("programm_text") or "",
            "laufmin": letzter("laufzeit_min"),
            "energie_kwh": letzter("energie_kwh"),
            "wasser_l": letzter("wasser_l"),
            "temperatur": letzter("temperatur"),
        })
    if not neu:
        return
    bestand = json_lesen(DATEI_LAEUFE).get("laeufe") or []
    if not isinstance(bestand, list):
        bestand = []
    bestand.extend(neu)
    # Harte Obergrenze: die aeltesten fallen heraus.
    json_schreiben(DATEI_LAEUFE, {"laeufe": bestand[-LAEUFE_MAX:]})
    for e in neu:
        _LOG.info("Lauf beendet: Geraet %s (%s), Programm '%s', %s min, %s kWh, %s l",
                  e["geraet"], e["name"], e["programm"],
                  e["laufmin"] if e["laufmin"] is not None else "-",
                  e["energie_kwh"] if e["energie_kwh"] is not None else "-",
                  e["wasser_l"] if e["wasser_l"] is not None else "-")


def zustand_schreiben(**felder) -> None:
    z = stand_lesen(DATEI_ZUSTAND)
    z.update(felder)
    z["ts"] = int(time.time())
    stand_schreiben(DATEI_ZUSTAND, z)


# ===========================================================================
# Gruppe 44 (0.9.44): Hausform - Lebenszeichen zaehler, -1-Regel, Startlogik
# (Automatik) mit den Haus-Themen haus/strompreis bzw. haus/speicher.
# Bauvorschrift Pruefung-Durchgang-2026-09-29/wz_bild/GRUPPE44_BAUVORSCHRIFT.md,
# Entscheidungen Musterprojekt/ENTSCHEIDUNGEN_GRUPPEN42_44.md (je Vorschlag 1)
# mit ENTWURF_GRUPPE44_WEISSWARE_FUNKWACHT.md (E5a-f, B1, B3).
#
# Startlogik (E5): je Geraet anhakbar (auto_geraete, ab Werk leer), nur mit
# "Schreibende Befehle zulassen" (steuerung_ein), nur mit Fernstart-Freigabe
# am Geraet (fernstart_frei = 1), EINMAL je Freigabe, frueh-estens auto_von
# (8 Uhr), spaetestens zur Frist auto_frist (20 Uhr). Quelle waehlbar:
#   strompreis (Vorgabe): Start, sobald die laufende Stunde zu den
#       auto_stunden (4) guenstigsten Stunden zwischen jetzt und der Frist
#       gehoert (Viertelstunden zu Stundenmitteln, wie Marstek N1/BYD E9a);
#   speicher: Start, sobald haus/speicher/soc >= auto_soc (60 %) und der
#       Speicher nicht entlaedt (richtung != 2).
# Eine Quelle gilt nur, solange ihr Zaehler binnen HAUS_FRIST s LIVE wechselt
# (Regeln/07 Nr. 15); ein retained Wert wird angenommen, zaehlt aber nie als
# Wechsel. Schweigt die Quelle oder passt bis zur Frist nichts, startet die
# Automatik AN der Frist (auto_frist_start, ab Werk an; E5d) - hoechstens
# AUTO_FRIST_NACHLAUF s danach, damit ein Dienst, der erst nachts wieder
# anlaeuft, nicht nachts startet. Gelesen wird ueber eine eigene Dauerverbindung
# zum Broker (HausLeser, E5f): diese Linie hat kein paho - MQTT 3.1.1 von Hand
# wie mqtt_behalten_liste(). Der Dienst schreibt nichts unter haus/. Den
# PV-Ueberschuss kennt nur Loxone - wer ihn nutzen will, bleibt je Geraet bei
# der Loxone-Seite "PV-Start" (E5e); Plugin-Automatik und Loxone-Seite
# schliessen sich je Geraet aus.
# An Loxone (fluechtig, in jedem Lauf): geraetN/auto_wartet (1 = die
# Automatik wartet auf ihre Stunde) und geraetN/auto_grund (Kennzahl, siehe
# AUTO_GRUENDE; eine Zahl statt eines Textes, weil das Musterprojekt keinen
# Texteingang hat).
# ===========================================================================
HAUS_FRIST = 120                 # Nr. 15: ein Wert gilt, solange der Zaehler der Quelle binnen 120 s live wechselt
AUTO_FRIST_NACHLAUF = 3600       # an der Frist starten nur bis 1 h nach ihr
AUTO_VERSUCHE = 2                # hoechstens zwei Startversuche je Freigabe
AUTO_ABSTAND = 300               # Sekunden zwischen zwei Startversuchen
AUTO_TAKT = 60                   # die Automatik prueft im Wartetakt alle 60 s
DATEI_AUTO = PDATA / "auto.json"  # je Geraet: Freigabe, Frist, erledigt, Versuche (uebersteht Neustart und Update)
# Kennzahlen fuer geraetN/auto_grund (dieselbe Liste wie ww_auto_gruende() in ww_lib.php):
AUTO_GRUENDE = {
    0: "aus",                    # Automatik fuer dieses Geraet nicht angehakt
    1: "keine_freigabe",         # keine Fernstart-Freigabe am Geraet
    2: "vor_fenster",            # wartet: vor dem Fensterbeginn (auto_von)
    3: "preis_wartet",           # wartet: eine guenstigere Stunde kommt noch
    4: "speicher_wartet",        # wartet: Speicher unter der Schwelle oder entlaedt
    5: "quelle_schweigt",        # wartet: Quelle schweigt oder ohne Aussage - an der Frist wird gestartet
    6: "gestartet",              # gestartet (guenstige Stunde bzw. Speicher voll genug)
    7: "gestartet_frist",        # an der Frist gestartet
    8: "frist_verstrichen",      # Frist verstrichen, nicht gestartet (Frist-Start aus oder > 1 h danach)
    9: "erledigt",               # Geraet laeuft schon bzw. die Freigabe ist verbraucht
    10: "steuerung_aus",         # Schreibende Befehle nicht zugelassen
    11: "abgelehnt",             # Start vom Anbieter abgelehnt (zwei Versuche)
    12: "geraet_schweigt",       # der Anbieter des Geraets hat im letzten Lauf nicht geantwortet
}
AUTO_WARTEND = (2, 3, 4, 5)
# -1-Regel (Hausform, wie BYD 0.9.29): ein MESSWERT (nicht retained) ohne Aussage geht als -1 hinaus, nicht als "-"
# (in Loxone stand sonst der letzte Wert und sah gemessen aus). temperatur -999: -1 Grad ist eine echte Temperatur
# (Kuehlgeraete bei Miele). Zustaende (retained) ohne Aussage bleiben "-" (Entscheidung Nr. 5). HTTP unveraendert.
MESSWERT_FEHLWERT = {"fortschritt": -1, "restzeit_min": -1, "startzeit_min": -1, "laufzeit_min": -1,
                     "energie_kwh": -1, "wasser_l": -1, "temperatur": -999}
_G44 = {"zaehler": -1, "auto": {}, "leser": None, "letzt_ok": 0, "auto_zeit": 0.0}


def zaehler_weiter() -> int:
    """B1: das Lebenszeichen <p>/zaehler - 0...999, je Durchgang eins weiter, nie retained."""
    _G44["zaehler"] = (int(_G44["zaehler"]) + 1) % 1000
    return _G44["zaehler"]


def mqtt_messwert(feld: str, v, ohne="-"):
    """-1-Regel: ein Messwert ohne Aussage -> -1 (temperatur -999), ein Zustand ohne Aussage -> ohne ("-");
    mit Aussage unveraendert."""
    if v is None or v == "":
        return MESSWERT_FEHLWERT.get(feld, ohne)
    return v


# ---- Haus-Themen (rein) ----
def haus_quelle(thema: str) -> str:
    """'haus/strompreis/vorschau' -> 'strompreis'."""
    teile = str(thema).split("/")
    if len(teile) < 3 or teile[0] != "haus":
        return ""
    return teile[1]


def haus_merken(stand: dict, thema: str, wert: str, retained: bool, jetzt: float) -> None:
    """Eine Nachricht unter haus/ einarbeiten (Form BYD 0.9.29/MG). Ein retained Wert wird angenommen, gilt aber
    erst, wenn der Zaehler seiner Quelle LIVE wechselt; ein retained Zaehler zaehlt nie."""
    q = haus_quelle(thema)
    if not q:
        return
    e = stand.setdefault(q, {"werte": {}, "zaehler": None, "seit": 0})
    if str(thema).endswith("/zaehler"):
        if not retained and str(wert) != str(e.get("zaehler")):
            e["zaehler"] = str(wert)
            e["seit"] = int(jetzt)
    else:
        e.setdefault("werte", {})[thema] = str(wert)


def haus_frisch(stand: dict, q: str, jetzt: float) -> bool:
    """Frisch: 0 <= jetzt - seit <= HAUS_FRIST, seit gesetzt und nicht in der Zukunft (Uhr zurueck -> nicht frisch)."""
    seit = int((stand.get(q) or {}).get("seit") or 0)
    return 0 < seit <= int(jetzt) and int(jetzt) - seit <= HAUS_FRIST


def auto_quelle(cfg: dict) -> str:
    return "speicher" if str(cfg.get("auto_quelle") or "") == "speicher" else "strompreis"


def auto_geraete(cfg: dict) -> list:
    """'1,3' -> ['1', '3']; was nicht ins Muster passt, zaehlt nicht (nie geraten)."""
    s = str(cfg.get("auto_geraete") or "").strip()
    if not re.fullmatch(r"([1-9][0-9]{0,2}(,[1-9][0-9]{0,2}){0,19})?", s):
        return []
    return [x for x in s.split(",") if x]


def haus_themen(cfg: dict) -> list:
    """Die Haus-Themen, die der HausLeser abonniert - nur, wenn ein Geraet die Automatik hat (dieselbe Bedingung
    wie ww_haus_themen() in ww_lib.php). <stamm>/anbieter nur zur Anzeige (Anbieterregel, Gruppe 43)."""
    if not auto_geraete(cfg):
        return []
    if auto_quelle(cfg) == "speicher":
        return ["haus/speicher/" + x for x in ("soc", "richtung", "zaehler", "anbieter")]
    return ["haus/strompreis/" + x for x in ("vorschau", "ab", "raster", "zaehler", "anbieter")]


def anbieter_anzeige(name) -> str:
    """Ein Name aus dem Broker erscheint nie ungeprueft: gueltig (a-z, 0-9, _ und -, 1-32) oder '-', sonst '?'."""
    s = str(name if name is not None else "").strip()
    if s == "":
        return ""
    return s if (s == "-" or re.fullmatch(r"[a-z0-9_-]{1,32}", s)) else "?"


def auto_preisrang(vorschau, ab, raster, jetzt, frist_ts):
    """Rang der laufenden Stunde (1 = guenstigste) unter den Stunden von ihr bis VOR die Frist, und deren Zahl
    (rein; Form haus_preisrang() BYD 0.9.29). Viertelstunden werden zu Stundenmitteln; die laufende Stunde darf
    angebrochen sein, jede spaetere zaehlt nur vollstaendig und ohne Luecke ('-'). Rueckgabe (rang, von) oder
    (None, None) ohne Aussage - nie geraten."""
    try:
        a = int(float(str(ab).strip()))
        r = int(float(str(raster).strip()))
    except (TypeError, ValueError):
        return (None, None)
    if r not in (900, 3600) or a <= 0 or a % r:
        return (None, None)
    teile = [x.strip() for x in str(vorschau or "").split(";")] if str(vorschau or "").strip() not in ("", "-") else []
    if not teile:
        return (None, None)
    je = 3600 // r
    std = {}
    for i, x in enumerate(teile):
        s = (a + i * r) // 3600 * 3600
        std.setdefault(s, []).append(zahl(x, None))
    s = int(jetzt) // 3600 * 3600
    mittel = []
    while s in std and s < int(frist_ts) and len(mittel) < 36:
        werte = std[s]
        if any(w is None for w in werte) or (mittel and len(werte) != je):
            break
        mittel.append(sum(werte) / float(len(werte)))
        s += 3600
    if not mittel:
        return (None, None)
    return (1 + sum(1 for m in mittel if m < mittel[0]), len(mittel))


def auto_stunde(t: float, stunde: int, tag_dazu: int = 0) -> int:
    """Unix-Zeit von <stunde>:00 Ortszeit am Tag von t (+ tag_dazu)."""
    lt = time.localtime(int(t))
    return int(time.mktime((lt.tm_year, lt.tm_mon, lt.tm_mday + tag_dazu, int(stunde), 0, 0, 0, 0, -1)))


def auto_frist_ts(t: float, frist_h: int) -> int:
    """Die Frist einer Freigabe: heute frist_h:00, wenn das noch vor uns liegt, sonst morgen."""
    heute = auto_stunde(t, frist_h)
    return heute if int(t) < heute else auto_stunde(t, frist_h, 1)


def auto_beginn_ts(frist_ts: int, von_h: int) -> int:
    """Fensterbeginn am Tag der Frist (von_h:00)."""
    return auto_stunde(frist_ts, von_h)


def auto_schritt(e: dict, g: dict, cfg: dict, quelle: dict, jetzt: float):
    """Ein Schritt der Startlogik fuer EIN Geraet (rein). e = gemerkter Stand des Geraets (auto.json),
    g = Geraet aus dem Abbild, quelle = {'art': strompreis|speicher, 'frisch': bool, 'werte': Thema -> Text}.
    Rueckgabe (aktion 'nichts'|'start', grund, neuer Stand). Gestartet wird erst vom Aufrufer; das Ergebnis
    traegt auto_ergebnis() ein."""
    e = dict(e or {})
    jetzt = int(jetzt)
    if g.get("fernstart_frei") is None and e.get("freigabe") == 1:
        # 0.9.50 (WW-1): None ist KEINE Aussage (hc_abschnitt macht aus 404/409 ein leeres Verzeichnis), kein Rueckzug
        # der Freigabe. Bis 0.9.49 war der Stand danach weg, und "einmal je Freigabe" galt nicht mehr: gestartet, fertig,
        # Aussetzer, Flag wieder 1 -> zweiter Start. Der Stand bleibt unveraendert, auch sein Grund.
        return ("nichts", 12, e)
    if g.get("fernstart_frei") != 1:
        # Ohne Freigabe wartet nichts; eine neue Freigabe beginnt von vorn (einmal je Freigabe).
        return ("nichts", 1, {"freigabe": 0, "grund": 1})
    if e.get("freigabe") != 1:
        try:
            frist_h = max(1, min(23, int(cfg.get("auto_frist", 20))))
        except (TypeError, ValueError):
            frist_h = 20
        e = {"freigabe": 1, "frist": auto_frist_ts(jetzt, frist_h), "erledigt": 0, "versuche": 0, "letzter": 0,
             "seit": jetzt}
    if g.get("zustand") in (LAEUFT, PAUSIERT) or g.get("laeuft") == 1:
        if not e.get("erledigt"):
            e["erledigt"] = 1
            e["grund"] = 9
        return ("nichts", int(e.get("grund") or 9), e)
    if e.get("erledigt"):
        return ("nichts", int(e.get("grund") or 9), e)
    if ganz(g.get("ok"), 1) == 0:
        e["grund"] = 12
        return ("nichts", 12, e)
    if not cfg.get("steuerung_ein"):
        e["grund"] = 10
        return ("nichts", 10, e)
    if int(e.get("versuche") or 0) >= 1 and 0 <= jetzt - int(e.get("letzter") or 0) < AUTO_ABSTAND:
        return ("nichts", int(e.get("grund") or 11), e)
    frist = int(e.get("frist") or 0)
    if jetzt >= frist:
        if cfg.get("auto_frist_start", 1) and jetzt - frist <= AUTO_FRIST_NACHLAUF:
            return ("start", 7, e)
        e["erledigt"] = 1
        e["grund"] = 8
        return ("nichts", 8, e)
    try:
        von_h = max(0, min(23, int(cfg.get("auto_von", 8))))
    except (TypeError, ValueError):
        von_h = 8
    if jetzt < auto_beginn_ts(frist, von_h):
        e["grund"] = 2
        return ("nichts", 2, e)
    werte = quelle.get("werte") or {}
    if not quelle.get("frisch"):
        e["grund"] = 5
        return ("nichts", 5, e)
    if quelle.get("art") == "speicher":
        soc = zahl(werte.get("haus/speicher/soc"), None)
        ri = zahl(werte.get("haus/speicher/richtung"), None)
        if soc is None or ri is None or soc < 0 or ri < 0:
            e["grund"] = 5
            return ("nichts", 5, e)
        try:
            schwelle = float(cfg.get("auto_soc", 60))
        except (TypeError, ValueError):
            schwelle = 60.0
        if soc >= schwelle and int(ri) != 2:
            return ("start", 6, e)
        e["grund"] = 4
        return ("nichts", 4, e)
    rang, von = auto_preisrang(werte.get("haus/strompreis/vorschau"), werte.get("haus/strompreis/ab"),
                               werte.get("haus/strompreis/raster"), jetzt, frist)
    if rang is None:
        e["grund"] = 5
        return ("nichts", 5, e)
    try:
        k = max(1, min(24, int(cfg.get("auto_stunden", 4))))
    except (TypeError, ValueError):
        k = 4
    e["rang"] = [int(rang), int(von)]
    if rang <= k:
        return ("start", 6, e)
    e["grund"] = 3
    return ("nichts", 3, e)


def auto_ergebnis(e: dict, ok: int, grund: int, jetzt: float) -> dict:
    """Ergebnis eines Startversuchs eintragen (rein). Angenommen -> erledigt mit grund (6/7); abgelehnt ->
    grund 11, nach AUTO_VERSUCHE Versuchen erledigt."""
    e = dict(e or {})
    e["versuche"] = int(e.get("versuche") or 0) + 1
    e["letzter"] = int(jetzt)
    if ok:
        e["erledigt"] = 1
        e["grund"] = int(grund)
    else:
        e["grund"] = 11
        if e["versuche"] >= AUTO_VERSUCHE:
            e["erledigt"] = 1
    return e


# ---- MQTT 3.1.1 von Hand fuer die Dauerverbindung (rein) ----
def mqtt_zk(text: str) -> bytes:
    b = str(text).encode("utf-8")
    return len(b).to_bytes(2, "big") + b


def mqtt_laenge(n: int) -> bytes:
    o = b""
    while True:
        b = n % 128
        n //= 128
        if n:
            b |= 128
        o += bytes([b])
        if not n:
            return o


def mqtt_pakete(puffer: bytes):
    """Zerlegt den Puffer in vollstaendige Pakete (rein). Rueckgabe (liste von (kopfbyte, rumpf), rest)."""
    aus = []
    while len(puffer) >= 2:
        n, mult, i = 0, 1, 1
        fertig = False
        while i < len(puffer) and i <= 4:
            b = puffer[i]
            n += (b & 127) * mult
            mult *= 128
            i += 1
            if not b & 128:
                fertig = True
                break
        if not fertig or len(puffer) < i + n:
            break
        aus.append((puffer[0], puffer[i:i + n]))
        puffer = puffer[i + n:]
    return aus, puffer


def mqtt_publish_lesen(k: int, r: bytes):
    """PUBLISH-Rumpf -> (thema, nutzlast, retained) oder None (rein)."""
    if k >> 4 != 3 or len(r) < 2:
        return None
    tl = int.from_bytes(r[0:2], "big")
    t = r[2:2 + tl].decode("utf-8", "replace")
    versatz = 2 + tl + (2 if (k >> 1) & 3 else 0)
    return (t, r[versatz:].decode("utf-8", "replace"), bool(k & 1))


class HausLeser:
    """Dauerverbindung zum Broker fuer die Haus-Themen (E5f) - eigener Faden, nur lesend. Abonniert genau
    haus_themen(cfg); aendert sich die Liste, wird neu verbunden. Ohne Liste keine Verbindung."""

    def __init__(self):
        import threading
        self._lock = threading.Lock()
        self.stand: dict = {}
        self.soll: list = []
        self.verbunden = False
        self.fehler = ""
        self._faden = threading.Thread(target=self._lauf, name="hausleser", daemon=True)

    def starten(self) -> None:
        self._faden.start()

    def setze(self, themen) -> None:
        with self._lock:
            self.soll = list(themen or [])

    def abbild(self):
        with self._lock:
            return json.loads(json.dumps(self.stand)), bool(self.verbunden), str(self.fehler), list(self.soll)

    def _lauf(self) -> None:
        while _LAUF:
            with self._lock:
                soll = list(self.soll)
            if not soll:
                with self._lock:
                    self.verbunden, self.fehler = False, ""
                time.sleep(2)
                continue
            try:
                self._sitzung(soll)
            except OSError as err:
                with self._lock:
                    self.fehler = "Broker: %s" % err.__class__.__name__
            with self._lock:
                self.verbunden = False
            for _ in range(30):
                if not _LAUF:
                    return
                time.sleep(1)

    def _sitzung(self, soll: list) -> None:
        z = mqtt_zugang()
        if not z["port"]:
            with self._lock:
                self.fehler = "kein Brokerport in general.json"
            return
        s = socket.create_connection((z["host"], z["port"]), timeout=5)
        try:
            flags = 0x02
            nutz = mqtt_zk("wwhaus%d" % os.getpid())
            if z["user"]:
                flags |= 0x80
                nutz += mqtt_zk(z["user"])
                if z["pass"]:
                    flags |= 0x40
                    nutz += mqtt_zk(z["pass"])
            kopf = mqtt_zk("MQTT") + bytes([4, flags]) + (60).to_bytes(2, "big")
            s.sendall(bytes([0x10]) + mqtt_laenge(len(kopf) + len(nutz)) + kopf + nutz)
            s.settimeout(1.0)
            puffer = b""
            ende = time.monotonic() + 5
            angemeldet = False
            abonniert = False
            letzter_ping = time.monotonic()
            while _LAUF:
                with self._lock:
                    if self.soll != soll:
                        break
                if not angemeldet and time.monotonic() > ende:
                    with self._lock:
                        self.fehler = "Broker antwortet nicht (CONNACK)"
                    break
                if time.monotonic() - letzter_ping > 30:
                    s.sendall(b"\xc0\x00")
                    letzter_ping = time.monotonic()
                try:
                    d = s.recv(4096)
                except socket.timeout:
                    continue
                if not d:
                    raise OSError("Verbindung beendet")
                pakete, puffer = mqtt_pakete(puffer + d)
                for k, r in pakete:
                    art = k >> 4
                    if art == 2:
                        if len(r) < 2 or r[1] != 0:
                            with self._lock:
                                self.fehler = "Anmeldung am Broker abgewiesen"
                            return
                        angemeldet = True
                        sub = (1).to_bytes(2, "big")
                        for t in soll:
                            sub += mqtt_zk(t) + b"\x00"
                        s.sendall(bytes([0x82]) + mqtt_laenge(len(sub)) + sub)
                    elif art == 9:
                        if any(b >= 0x80 for b in r[2:]):
                            with self._lock:
                                self.fehler = "Abonnement abgelehnt"
                            return
                        abonniert = True
                        with self._lock:
                            self.verbunden, self.fehler = True, ""
                    elif art == 3:
                        m = mqtt_publish_lesen(k, r)
                        if m is not None and abonniert:
                            with self._lock:
                                haus_merken(self.stand, m[0], m[1], m[2], time.time())
            try:
                s.sendall(b"\xe0\x00")
            except OSError:
                pass
        finally:
            s.close()


def auto_lauf(sitzung, cfg: dict, z: dict, marken: dict, geraete: dict) -> bool:
    """Die Startlogik fuer alle Geraete eines Laufs. Rueckgabe True, wenn ein Start angenommen wurde (Nachfass)."""
    leser = _G44.get("leser")
    if leser is not None:
        leser.setze(haus_themen(cfg))
    _G44["auto_zeit"] = time.time()
    jetzt = time.time()
    nummern = auto_geraete(cfg)
    daten = stand_lesen(DATEI_AUTO)
    stand = leser.abbild()[0] if leser is not None else {}
    art = auto_quelle(cfg)
    quelle = {"art": art, "frisch": haus_frisch(stand, art, jetzt),
              "werte": (stand.get(art) or {}).get("werte") or {}}
    aus = {}
    gestartet = False
    geaendert = False
    for nr, g in (geraete or {}).items():
        if not isinstance(g, dict):
            continue
        if str(nr) not in nummern:
            aus[str(nr)] = (0, 0)
            continue
        schl = geraet_schluessel(g)
        alt = daten.get(schl) if isinstance(daten.get(schl), dict) else {}
        aktion, grund, neu = auto_schritt(alt, g, cfg, quelle, jetzt)
        if aktion == "start":
            try:
                ok, meldung, _zus = befehl_ausfuehren(sitzung, cfg, z, marken, list(geraete.values()),
                                                      {"aktion": "start", "geraet": str(nr)})
            except Exception as err:  # noqa: BLE001
                ok, meldung = 0, fehlertext(err)
            neu = auto_ergebnis(neu, ok, grund, jetzt)
            grund = int(neu.get("grund") or grund)
            _LOG.info("Automatik: Geraet %s %s (%s) - ok=%s %s", nr,
                      "an der Frist gestartet" if grund == 7 else "gestartet", art, ok, meldung)
            gestartet = gestartet or bool(ok)
        if neu != alt:
            daten[schl] = neu
            geaendert = True
        aus[str(nr)] = (1 if grund in AUTO_WARTEND else 0, int(grund))
    if geaendert:
        stand_schreiben(DATEI_AUTO, daten, 0o600)
    _G44["auto"] = aus
    return gestartet


def haus_zustand_g44(jetzt: float) -> dict:
    """Fuer zustand.json (Reiter Test, Healthcheck, Schaubild): Lage des HausLesers und je Quelle frisch/Alter/
    Anbieter, bei strompreis dazu die Vorschau - nie Speicherwerte."""
    leser = _G44.get("leser")
    if leser is None:
        return {"horcher": [], "horcher_verbunden": 0, "horcher_fehler": "", "haus": {}, "auto": {}}
    stand, verb, fehler, soll = leser.abbild()
    haus = {}
    for q, e in stand.items():
        seit = int((e or {}).get("seit") or 0)
        an = ((e or {}).get("werte") or {}).get("haus/%s/anbieter" % q)
        haus[q] = {"frisch": 1 if haus_frisch(stand, q, jetzt) else 0, "seit": seit,
                   "alter": int(jetzt) - seit if seit else -1, "anbieter": anbieter_anzeige(an)}
        if q == "strompreis":
            w = (e or {}).get("werte") or {}
            haus[q]["preise"] = [str(w.get("haus/strompreis/" + x) or "")[:2000] for x in ("ab", "raster", "vorschau")]
    return {"horcher": soll, "horcher_verbunden": 1 if verb else 0, "horcher_fehler": fehler, "haus": haus,
            "auto": {nr: {"wartet": w, "grund": gr} for nr, (w, gr) in (_G44.get("auto") or {}).items()}}


# ===========================================================================
# Dienst
# ===========================================================================
def signal_behandeln(*_):
    global _LAUF
    _LAUF = False
    _LOG.info("Beendigungssignal erhalten - Dienst haelt an.")


def dienst_sperre():
    """Bauliste C1 (02.10.2026): eine Einzelinstanz-Sperre im Dienst selbst.

    fcntl.flock auf data/plugins/<ordner>/dienst.lock, ohne zu warten. Der
    Deskriptor ist nicht vererbbar (Python oeffnet ihn mit O_CLOEXEC) - ein
    Kindprozess haelt die Sperre also nie fest (Regeln, Erfahrung
    Einspeisebremse). Bis 0.9.36 gab es keine: zwei Waechter in derselben
    Sekunde ergaben in 10 von 10 Versuchen zwei Dienste (weissware_agenten/code
    Befund 1, installer I4). Rueckgabe: der Deskriptor oder None.
    """
    import fcntl
    try:
        PDATA.mkdir(parents=True, exist_ok=True)
        fd = os.open(str(PDATA / "dienst.lock"), os.O_RDWR | os.O_CREAT, 0o644)
    except OSError as err:
        _LOG.error("Die Dienstsperre %s laesst sich nicht oeffnen: %s", PDATA / "dienst.lock", err)
        return None
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        os.close(fd)
        return None
    return fd


def dienst(einmal: bool = False) -> int:
    sperre = dienst_sperre()
    if sperre is None:
        _LOG.warning("Ein anderer Abrufdienst haelt die Sperre %s - dieser Aufruf endet, ohne "
                     "abzurufen (nie zwei Dienste zugleich).", PDATA / "dienst.lock")
        return 1
    try:
        return _dienst_lauf(einmal)
    finally:
        os.close(sperre)


def stand_laden() -> dict:
    """Bauliste C6 (02.10.2026): der Stand beim Dienststart ist der zuletzt
    abgelegte (loxone.json), nicht leer. Bis 0.9.36 begann jeder Start mit
    {"ts": 0, "geraete": {}}; ein Neustart ohne Netz ueberschrieb die zuletzt
    gemessenen Werte, ALTER sprang auf -1 und das retained ts auf 0
    (weissware_agenten/code Befund 6, mqtt Befund 5)."""
    lox = stand_lesen(DATEI_LOXONE)
    g = lox.get("geraete")
    ts = ganz(lox.get("ts"), 0)
    if isinstance(g, dict) and ts > 0:
        return {"ts": ts, "geraete": {str(k): v for k, v in g.items() if isinstance(v, dict)}}
    return {"ts": 0, "geraete": {}}


def _dienst_lauf(einmal: bool = False) -> int:
    import requests

    cfg = config()
    z = zugang()
    marken = token_lesen()
    # Vor allem anderen: was beim Start schon liegt und veraltet ist, faellt
    # heraus (alte_befehle_verwerfen(); Fall B3a).
    alte_befehle_verwerfen()
    if not any(cfg.get(k) for k in ("hc_ein", "miele_ein", "st_ein")):
        _LOG.error("Es ist kein Anbieter eingeschaltet. Reiter Einstellungen oeffnen.")
        # ausfaelle MUSS mitgeschrieben werden, auch leer.
        # zustand_schreiben() mischt in den Bestand: was hier fehlt, bleibt
        # stehen. Bis 0.9.7 blieb so die Ausfallliste eines FRUEHEREN Laufs
        # ewig in zustand.json - die Oberflaeche zeigte dann "Anbieter, die
        # nicht geantwortet haben: miele", waehrend gar kein Anbieter
        # eingeschaltet war und seit Tagen niemand mehr gefragt hatte. Eine
        # Aussage ueber die Vergangenheit, die aussieht wie eine ueber die
        # Gegenwart.
        zustand_schreiben(ok=0, ausfaelle={}, anzahl_geraete=0, pause_bis=0,
                          fehler="Kein Anbieter eingeschaltet. Reiter Einstellungen: Haken beim Anbieter setzen und speichern.")
        return 1

    _LOG.info("Dienst startet (Takt %s s in Ruhe, %s s im Betrieb, Steuerung %s).",
              cfg["takt_ruhe"], cfg["takt_betrieb"],
              "ein" if cfg.get("steuerung_ein") else "aus")

    # Der Mitschnitt liegt UM die Sitzung, nicht in den einzelnen Aufrufen:
    # sonst muesste jede der vierzehn Stellen daran denken.
    _uhr_echt = requests.Session()
    _uhr_echt.hooks["response"].append(uhrabgleich.uhr_requests_haken(str(PDATA)))  # Uhrmodul (Frage 95), nur lesend
    sitzung = Mitschnittsitzung(_uhr_echt, config)
    # Bauliste C6: der zuletzt abgelegte Stand, nicht leer (stand_laden()).
    stand = stand_laden()
    # Beendete Laeufe werden nur gegen einen Stand DIESES Dienstes gezaehlt:
    # gegen den von der Platte entstuende bei jedem Neustart ein Lauf, der
    # laengst vorbei ist (wie bis 0.9.36: der erste Lauf zaehlte nie).
    stand_von_platte = bool(stand["geraete"])
    # Gruppe 44 (E5f): die Dauerverbindung fuer die Haus-Themen - verbindet nur, wenn ein Geraet die
    # Automatik hat (haus_themen()); bei --einmal nie.
    if not einmal and _G44.get("leser") is None:
        _G44["leser"] = HausLeser()
        _G44["leser"].setze(haus_themen(cfg))
        _G44["leser"].starten()
    fehler_folge = 0
    befehl_liste: list = list(stand["geraete"].values())

    try:
        while _LAUF:
            cfg = config()
            z = zugang()
            marken = token_lesen()
            ok = 0
            konto_leer = 0
            fehler = ""
            geraete: dict = {}
            ausfaelle: dict = {}
            try:
                liste, ausfaelle = alle_lesen(sitzung, cfg, z, marken)
                # Feste Nummern statt enumerate(): siehe nummern_zuordnen().
                # Die Nummer haengt danach am Geraet selbst, damit die
                # Warteschlange dieselbe Zuordnung benutzt wie der Endpunkt.
                nummern = nummern_zuordnen(liste)
                jetzt_ts = int(time.time())
                for g in liste:
                    g["nummer"] = nummern[geraet_schluessel(g)]
                    g["ok"] = 1
                    g["ts"] = jetzt_ts
                for g in sorted(liste, key=lambda x: x["nummer"]):
                    geraete[str(g["nummer"])] = ableiten(g)
                # Weissware-c1 (02.10.2026, Entscheidung 8): ein getrenntes Geraet
                # behaelt seine zuletzt gemessenen Zustaende (getrennt_fortschreiben()).
                getrennt_fortschreiben(stand.get("geraete") or {}, geraete)
                # Bauliste C5 (02.10.2026): die Geraete eines Anbieters, der in
                # diesem Lauf schweigt, bleiben mit ihrem letzten Stand im Abbild,
                # gekennzeichnet mit ok = 0. Bis 0.9.36 verschwanden sie: HTTP sagte
                # GERAET_UNBEKANNT, geraete zaehlte sie nicht mehr, und die
                # Fertigmeldung nach seiner Rueckkehr fiel aus (weissware_agenten/
                # code Befund 5, mqtt Befund 1).
                for nr, alt in sorted((stand.get("geraete") or {}).items(),
                                      key=lambda kv: ganz(kv[0], 0)):
                    if nr in geraete or not isinstance(alt, dict):
                        continue
                    if str(alt.get("anbieter") or "") in ausfaelle:
                        kopie = dict(alt)
                        kopie["ok"] = 0
                        geraete[nr] = kopie
                geraete = dict(sorted(geraete.items(), key=lambda kv: ganz(kv[0], 0)))
                ok = 1 if liste else 0
                if not liste and not ausfaelle:
                    fehler = "Die eingeschalteten Anbieter fuehren kein Geraet."
                    konto_leer = 1
                elif ausfaelle and not liste:
                    fehler = "; ".join(f"{a}: {t}" for a, t in ausfaelle.items())
                fehler_folge = 0 if ok else fehler_folge + 1
            except Exception as err:  # noqa: BLE001
                ausfaelle = {}
                fehler = fehlertext(err)
                fehler_folge += 1
                melde_gebremst("abruf", f"Abruf fehlgeschlagen: {fehler}", 900)

            if ok:
                # Vor dem Ueberschreiben: der beendete Lauf ist nur im
                # Vergleich mit dem vorigen Stand zu sehen.
                if not stand_von_platte:
                    laeufe_fortschreiben(stand.get("geraete") or {}, geraete)
                stand_von_platte = False
                # Bauliste M2: was ein fehlerfrei antwortender Anbieter nicht
                # mehr fuehrt, gilt als entfernt.
                antwortend = {a for a, k in (("homeconnect", "hc_ein"), ("miele", "miele_ein"),
                                             ("smartthings", "st_ein"))
                              if cfg.get(k) and a not in ausfaelle}
                entfernte_merken(stand.get("geraete") or {}, geraete, antwortend)
                stand = {"ts": int(time.time()), "geraete": geraete}
            # Gruppe 44 (E5): die Startlogik nach einem gelungenen Abruf (die Freigabe am Geraet ist dann
            # hoechstens einen Takt alt), vor dem Senden - damit geraetN/auto_* den Stand dieses Laufs tragen.
            _G44["letzt_ok"] = ok
            auto_nachfass = False
            if ok and not einmal:
                try:
                    auto_nachfass = auto_lauf(sitzung, cfg, z, marken, stand.get("geraete") or {})
                except Exception as err:  # noqa: BLE001
                    _LOG.error("Automatik: %s", fehlertext(err))
            abbild_schreiben(stand, cfg, ok, fehler, ausfaelle, fehler_folge)
            # Die Warteschlange kennt alle Geraete des Abbilds (auch die eines
            # schweigenden Anbieters - ein Befehl an sie scheitert dann mit Grund).
            befehl_liste = list(stand["geraete"].values())
            # Adaptiver Takt: laeuft ein Geraet, wird enger abgefragt. Das ist
            # der Grund, warum ein Plugin hier besser ist als ein starrer
            # Abfragezyklus - man bekommt eine brauchbare Restzeit, ohne im
            # Leerlauf Anfragen zu verbrennen.
            #
            # Die Wartezeit steht seit 0.9.23 VOR dem Zustandsschreiben fest:
            # der Waechter liest daraus pause_bis und weiss dann, dass ein
            # stilles Abbild Absicht ist und kein Stillstand.
            laeuft_etwas = any(g.get("laeuft") for g in stand["geraete"].values())
            rest = cfg["takt_betrieb"] if laeuft_etwas else cfg["takt_ruhe"]
            gebremst = fehler_folge >= 3
            if gebremst:
                rest = min(3600, rest * min(8, fehler_folge))
            if auto_nachfass:
                rest = min(rest, NACHFASS_S)

            # pause_bis geht IMMER mit, auch als 0. zustand_schreiben() mischt
            # in den Bestand: ein weggelassenes Feld bliebe stehen, und eine
            # liegengebliebene Pause wuerde den Waechter dauerhaft stilllegen -
            # dieselbe Falle, die 0.9.7 mit der Ausfallliste hatte. Bei
            # --einmal gibt es keine Pause, dort ist der Wert 0.
            zustand_schreiben(haus_bereiche=list(_haus_bereiche().HB_BEREICHE),   # 0.9.62
                              ok=ok, fehler=fehler, fehler_folge=fehler_folge,
                              konto_leer=konto_leer,
                              **({"konto_leer_ts": int(time.time())} if konto_leer else {}),
                              pid=os.getpid(), anzahl_geraete=len(stand["geraete"]),
                              ausfaelle=ausfaelle,
                              pause_bis=(int(time.time()) + rest
                                         if gebremst and not einmal else 0),
                              **haus_zustand_g44(time.time()))
            if einmal:
                return 0 if ok else 1

            if gebremst:
                melde_gebremst("bremse",
                               f"{fehler_folge} Fehlversuche - naechster Abruf erst in {rest} s.",
                               1800)
            while rest > 0 and _LAUF:
                try:
                    nachfass = warteschlange(sitzung, cfg, z, marken, befehl_liste)
                    # Gruppe 44 (E5): im Wartetakt alle AUTO_TAKT s - eine guenstige Stunde beginnt nicht
                    # mit dem Abruftakt. Nur nach einem gelungenen Abruf; ein Start holt den Nachfass.
                    if _G44["letzt_ok"] and time.time() - float(_G44["auto_zeit"]) >= AUTO_TAKT:
                        if auto_lauf(sitzung, cfg, z, marken, stand.get("geraete") or {}) \
                                and (nachfass < 0 or nachfass > NACHFASS_S):
                            nachfass = NACHFASS_S
                    if nachfass == 0:
                        break
                    if nachfass > 0:
                        # Nicht sofort: das Geraet bekommt ein paar Sekunden zum
                        # Anlaufen. Sonst meldet der Nachfass-Abruf noch den
                        # Zustand von vor dem Befehl - und das saehe aus, als
                        # haette der Befehl nicht gewirkt.
                        rest = nachfass
                except Exception as err:  # noqa: BLE001
                    _LOG.error("Warteschlange: %s", fehlertext(err))
                time.sleep(1)
                rest -= 1
    finally:
        try:
            sitzung.close()
        except Exception:  # noqa: BLE001
            pass
    _LOG.info("Dienst beendet.")
    return 0


# ===========================================================================
# Anmeldung - wird von der Oberflaeche ueber die Warteschlange angestossen
# ===========================================================================
def _anmeldung_fehl(text: str) -> None:
    """[FEHL]-Zeile fuer die Oberflaeche UND ins Protokoll (Nachfassung 30.10.2026:
    der Traceback vom Geraet stand nur in der Oberflaeche, das Protokoll schwieg)."""
    print("[FEHL] " + text)
    _LOG.warning("Anmeldung: %s", text)


def _client_hinweis(grund: str) -> str:
    if grund in ("invalid_client", "unauthorized_client"):
        return (" Client-ID und Client Secret im Reiter Einstellungen pruefen (sie muessen zur "
                "Anwendung im Entwicklerportal passen).")
    return ""


def hc_anmeldung_starten() -> int:
    """Device Flow, Schritt 1: Benutzercode holen und ablegen.

    Nachfassung 30.10.2026: die Antwort wird ueber oauth_antwort() gelesen -
    eine Nicht-JSON-Antwort oder ein Netzfehler endet in einer [FEHL]-Zeile mit
    Status, Inhaltstyp und gekuerztem, maskiertem Text, nicht in einem Traceback.
    """
    import requests
    cfg, z = config(), zugang()
    if not z["hc_client_id"]:
        print("[FEHL] Es ist keine Home-Connect-Client-ID hinterlegt.")
        return 1
    try:
        a = requests.post(hc_host(cfg) + "/security/oauth/device_authorization",
                          data={"client_id": z["hc_client_id"], "scope": HC_SCOPE}, timeout=30)
    except requests.RequestException as err:
        _anmeldung_fehl("Home Connect ist nicht erreichbar: %s" % mitschnitt_maskieren(fehlertext(err)))
        return 1
    d, beschreibung = oauth_antwort(a)
    if a.status_code != 200:
        grund, erkl = oauth_fehler(d)
        if grund:
            _anmeldung_fehl("Home Connect hat den Anmeldebeginn abgelehnt (HTTP %d): %s%s.%s"
                            % (a.status_code, grund, (" - " + erkl) if erkl else "",
                               _client_hinweis(grund)))
        else:
            _anmeldung_fehl("Home Connect hat den Anmeldebeginn abgelehnt (%s)." % beschreibung)
        return 1
    if not str(d.get("device_code") or "").strip() or not str(d.get("user_code") or "").strip():
        _anmeldung_fehl("Home Connect hat mit HTTP 200 geantwortet, aber ohne Geraete- und "
                        "Benutzercode (%s). Bitte spaeter erneut beginnen." % beschreibung)
        return 1
    # Leerraum abstreifen: ein Tabulator oder Zeilenumbruch im Benutzercode
    # macht die fertige Adresse ungueltig - Home Connect antwortet dann mit
    # "invalid_request: Illegal URI reference ... expected query-char".
    json_schreiben(PDATA / "hc_anmeldung.json", {
        "device_code": str(d.get("device_code") or "").strip(),
        "user_code": str(d.get("user_code") or "").strip(),
        "verification_uri": str(d.get("verification_uri") or "").strip(),
        "verification_uri_complete": str(d.get("verification_uri_complete") or "").strip(),
        "laeuft_ab": int(time.time()) + ganz(d.get("expires_in"), 300),
        "intervall": ganz(d.get("interval"), 5),
    }, rechte=0o600)
    print("[OK]   Anmeldung begonnen. Code: %s" % d.get("user_code"))
    print("[OK]   Adresse: %s" % (d.get("verification_uri_complete") or d.get("verification_uri")))
    return 0


def hc_anmeldung_abschliessen() -> int:
    """Device Flow, Schritt 2: einmal nach dem Token fragen.

    Nachfassung 30.10.2026 (0.9.44 am Geraet, Traceback JSONDecodeError):
      * client_secret geht mit, wenn eines hinterlegt ist - wie bei der
        Erneuerung (hc_token_erneuern). Eine Anwendung MIT Geheimnis ist ein
        vertraulicher Client und muss sich am Token-Endpunkt ausweisen; bis
        hierher ging nur client_id hinaus. Bei leerem Feld geht es weiter nicht
        mit (Device-Flow-Anwendung ohne Geheimnis, 0.9.22).
      * die Antwort wird ueber oauth_antwort() gelesen: Nicht-JSON ergibt eine
        [FEHL]-Zeile mit Status, Inhaltstyp und gekuerztem, maskiertem Text.
      * slow_down (RFC 8628 3.5): kein Fehler - einige Sekunden warten und
        erneut druecken. Rueckgabe 3: die Oberflaeche zeigt dann diesen Text
        (2 bleibt "noch nicht bestaetigt").
    """
    import requests
    cfg, z = config(), zugang()
    an = json_lesen(PDATA / "hc_anmeldung.json")
    if not an.get("device_code"):
        print("[FEHL] Es laeuft keine Anmeldung. Erst 'Anmeldung beginnen' druecken.")
        return 1
    if time.time() > ganz(an.get("laeuft_ab"), 0):
        print("[FEHL] Die Anmeldung ist abgelaufen (fuenf Minuten). Bitte neu beginnen.")
        return 1
    daten = {"grant_type": "device_code",
             "device_code": an["device_code"],
             "client_id": z["hc_client_id"]}
    if z["hc_client_secret"]:
        daten["client_secret"] = z["hc_client_secret"]
    try:
        a = requests.post(hc_host(cfg) + "/security/oauth/token", data=daten, timeout=30)
    except requests.RequestException as err:
        _anmeldung_fehl("Home Connect ist nicht erreichbar: %s" % mitschnitt_maskieren(fehlertext(err)))
        return 1
    d, beschreibung = oauth_antwort(a)
    if a.status_code != 200:
        grund, erkl = oauth_fehler(d)
        if grund == "authorization_pending":
            print("[INFO] Noch nicht bestaetigt. Code im Browser eingeben und dann erneut "
                  "auf 'Anmeldung abschliessen' druecken.")
            return 2
        if grund == "slow_down":
            print("[INFO] Home Connect bittet, langsamer nachzufragen (slow_down). Bitte einige "
                  "Sekunden warten und dann erneut auf 'Anmeldung abschliessen' druecken.")
            return 3
        if grund == "expired_token":
            print("[FEHL] Die Anmeldung ist abgelaufen. Bitte neu beginnen.")
            return 1
        if grund == "access_denied":
            _anmeldung_fehl("Die Anmeldung wurde im Browser abgelehnt (access_denied). Bitte neu beginnen.")
            return 1
        if grund:
            _anmeldung_fehl("Home Connect hat abgelehnt (HTTP %d): %s%s.%s"
                            % (a.status_code, grund, (" - " + erkl) if erkl else "",
                               _client_hinweis(grund)))
        else:
            _anmeldung_fehl("Home Connect hat am Token-Endpunkt ohne OAuth-Fehlerangabe "
                            "geantwortet (%s). Bitte einige Sekunden warten und erneut "
                            "druecken; bleibt es dabei, die Anmeldung neu beginnen." % beschreibung)
        return 1
    zugriff = d.get("access_token")
    if not isinstance(zugriff, str) or not zugriff.strip():
        _anmeldung_fehl("Home Connect hat mit HTTP 200 geantwortet, aber ohne Zugriffstoken (%s) - "
                        "die Anmeldung ist NICHT gespeichert." % beschreibung)
        return 1
    if not token_eintragen("homeconnect", {
            "access_token": zugriff,
            "refresh_token": d.get("refresh_token"),
            "gueltig_bis": int(time.time()) + ganz(d.get("expires_in"), 86400)}):
        print("[FEHL] Home Connect hat angemeldet, aber %s liess sich nicht schreiben - "
              "die Anmeldung ist NICHT gespeichert (Schreibrecht? Platz?)." % DATEI_TOKEN)
        return 1
    try:
        (PDATA / "hc_anmeldung.json").unlink()
    except OSError:
        pass
    print("[OK]   Home Connect ist angemeldet.")
    _LOG.info("Anmeldung: Home Connect ist angemeldet.")
    return 0


def miele_anmeldung_abschliessen(code: str) -> int:
    """Authorization Code Flow: den vom Browser zurueckgegebenen Code eintauschen.

    Nachfassung 30.10.2026: dieselbe Auswertung wie bei Home Connect
    (oauth_antwort) - kein Traceback bei Nicht-JSON, der Antworttext nur
    gekuerzt und maskiert (bis hierher ungefiltert 300 Zeichen).
    """
    import requests
    z = zugang()
    cfg = config()
    if not z["miele_client_id"] or not z["miele_client_secret"]:
        print("[FEHL] Es sind keine Miele-Zugangsdaten hinterlegt.")
        return 1
    try:
        a = requests.post(MIELE_HOST + "/thirdparty/token",
                          data={"grant_type": "authorization_code",
                                "code": code,
                                "client_id": z["miele_client_id"],
                                "client_secret": z["miele_client_secret"],
                                "redirect_uri": str(cfg.get("miele_redirect")
                                                    or "http://localhost")}, timeout=30)
    except requests.RequestException as err:
        _anmeldung_fehl("Miele ist nicht erreichbar: %s" % mitschnitt_maskieren(fehlertext(err)))
        return 1
    d, beschreibung = oauth_antwort(a)
    if a.status_code != 200:
        grund, erkl = oauth_fehler(d)
        if grund:
            _anmeldung_fehl("Miele hat den Code abgelehnt (HTTP %d): %s%s.%s"
                            % (a.status_code, grund, (" - " + erkl) if erkl else "",
                               _client_hinweis(grund)))
        else:
            _anmeldung_fehl("Miele hat den Code abgelehnt (%s)." % beschreibung)
        return 1
    zugriff = d.get("access_token")
    if not isinstance(zugriff, str) or not zugriff.strip():
        _anmeldung_fehl("Miele hat mit HTTP 200 geantwortet, aber ohne Zugriffstoken (%s) - "
                        "die Anmeldung ist NICHT gespeichert." % beschreibung)
        return 1
    if not token_eintragen("miele", {
            "access_token": zugriff,
            "refresh_token": d.get("refresh_token"),
            "gueltig_bis": int(time.time()) + ganz(d.get("expires_in"), 2592000)}):
        print("[FEHL] Miele hat angemeldet, aber %s liess sich nicht schreiben - "
              "die Anmeldung ist NICHT gespeichert (Schreibrecht? Platz?)." % DATEI_TOKEN)
        return 1
    print("[OK]   Miele ist angemeldet.")
    _LOG.info("Anmeldung: Miele ist angemeldet.")
    return 0


# ===========================================================================
# Selbsttest
# ===========================================================================
def selbsttest() -> int:
    zeilen = []
    fehler = 0

    v = sys.version_info
    if v >= (3, 9):
        zeilen.append(f"[OK]   Python {v.major}.{v.minor}.{v.micro} (dieses Plugin verlangt 3.9)")
    else:
        fehler += 1
        zeilen.append(f"[FEHL] Python {v.major}.{v.minor}.{v.micro} ist zu alt")

    # Woher die Fassung kommt, mit drei Ausgaengen (Regeln/03): Datenbank,
    # plugin.cfg, nicht ermittelt. Ein Hinweis, kein Fehler - sie geht nur
    # als User-Agent an die Herstellerclouds.
    if FASSUNG:
        zeilen.append(f"[INFO] Fassung {FASSUNG} (gelesen aus: {FASSUNG_QUELLE})")
    else:
        zeilen.append("[INFO] Fassung nicht ermittelt - weder die Plugin-Datenbank des "
                      "LoxBerry noch eine plugin.cfg neben bin/ nennt sie; der "
                      "User-Agent geht ohne Nummer hinaus")

    venv = SELF / "venv" / "bin" / "python3"
    zeilen.append(f"[{'OK]  ' if venv.exists() else 'FEHL]'} Virtuelle Umgebung: {venv}")
    if not venv.exists():
        fehler += 1
    try:
        import requests
        zeilen.append(f"[OK]   Bibliothek requests geladen, Fassung {requests.__version__}")
    except Exception as err:  # noqa: BLE001
        fehler += 1
        zeilen.append(f"[FEHL] Bibliothek requests laesst sich nicht laden: {err}")

    for name, pfad in (("Konfiguration", PCONFIG), ("Daten", PDATA), ("Log", PLOG)):
        schreibbar = os.access(pfad, os.W_OK) if pfad.exists() else False
        zeilen.append(f"[{'OK]  ' if schreibbar else 'FEHL]'} Ordner {name} beschreibbar: {pfad}")
        if not schreibbar:
            fehler += 1

    cfg = config()
    z = zugang()
    marken = token_lesen()

    ein = [a for a in ANBIETER if cfg.get({"homeconnect": "hc_ein", "miele": "miele_ein",
                                           "smartthings": "st_ein"}[a])]
    if ein:
        zeilen.append("[OK]   Eingeschaltete Anbieter: " + ", ".join(ein))
    else:
        fehler += 1
        zeilen.append("[FEHL] Es ist kein Anbieter eingeschaltet")

    if cfg.get("hc_ein"):
        # Ein Pruefknopf darf die FORM eines Geheimnisses beurteilen, nie
        # seinen Wert anzeigen.
        zeilen.append(f"[{'OK]  ' if z['hc_client_id'] else 'FEHL]'} Home Connect: Client-ID "
                      f"hinterlegt ({len(z['hc_client_id'])} Zeichen)")
        if not z["hc_client_id"]:
            fehler += 1
        hc = marken.get("homeconnect") or {}
        if hc.get("refresh_token"):
            rest = ganz(hc.get("gueltig_bis"), 0) - int(time.time())
            zeilen.append(f"[OK]   Home Connect: angemeldet, Zugriffstoken noch {max(0, rest)} s "
                          f"gueltig (wird selbst erneuert)")
        else:
            fehler += 1
            zeilen.append("[FEHL] Home Connect: nicht angemeldet - Reiter Einstellungen")
    if cfg.get("miele_ein"):
        zeilen.append(f"[{'OK]  ' if z['miele_client_id'] else 'FEHL]'} Miele: Client-ID "
                      f"hinterlegt ({len(z['miele_client_id'])} Zeichen)")
        if not z["miele_client_id"]:
            fehler += 1
        mi = marken.get("miele") or {}
        if mi.get("refresh_token"):
            zeilen.append("[OK]   Miele: angemeldet")
        else:
            fehler += 1
            zeilen.append("[FEHL] Miele: nicht angemeldet - Reiter Einstellungen")
    if cfg.get("st_ein"):
        if z["st_token"]:
            zeilen.append(f"[OK]   SmartThings: Token hinterlegt ({len(z['st_token'])} Zeichen)")
        else:
            fehler += 1
            zeilen.append("[FEHL] SmartThings: kein Token hinterlegt")
        zeilen.append("[INFO] SmartThings: seit dem 30.12.2024 laufen neu ausgestellte Personal "
                      "Access Tokens nach 24 Stunden ab. Das Token muss dann von Hand "
                      "erneuert werden - das ist kein Fehler dieses Plugins.")

    for name, p in (("Zugangsdatei", DATEI_ZUGANG), ("Markendatei", DATEI_TOKEN)):
        try:
            rechte = p.stat().st_mode & 0o777
            passt = (rechte & 0o077) == 0
            zeilen.append(f"[{'OK]  ' if passt else 'FEHL]'} Rechte {name}: {oct(rechte)} "
                          f"(erwartet 0o600)")
            if not passt:
                fehler += 1
        except OSError:
            zeilen.append(f"[INFO] {name} noch nicht angelegt: {p}")

    zeilen.append(f"[INFO] Takt {cfg['takt_ruhe']} s in Ruhe, {cfg['takt_betrieb']} s im Betrieb")
    zeilen.append(f"[INFO] Schreibende Befehle: "
                  f"{'zugelassen' if cfg.get('steuerung_ein') else 'gesperrt'}")

    m = mqtt_zustand()
    if not m["gefunden"]:
        fehler += 1
        zeilen.append("[FEHL] Im general.json des LoxBerry ist kein MQTT-Abschnitt zu finden")
    elif m["autostart"]:
        zeilen.append(f"[OK]   MQTT-Gateway auf Autostart, Broker {m['broker']}:{m['brokerport']}, "
                      f"UDP-Eingang {m['udpport']}")
    else:
        fehler += 1
        zeilen.append("[FEHL] Das MQTT-Gateway ist nicht auf Autostart gestellt "
                      "(System -> MQTT Gateway). Ohne das kommt am Miniserver nichts an.")

    lox = stand_lesen(DATEI_LOXONE)
    if lox:
        alter = int(time.time()) - ganz(lox.get("ts"), 0)
        zeilen.append(f"[INFO] Letzter erfolgreicher Abruf vor {alter} s, "
                      f"{lox.get('anzahl_geraete')} Geraet(e)")
        for nummer, g in (lox.get("geraete") or {}).items():
            zeilen.append(f"[INFO] Geraet {nummer}: {g.get('name')} ({g.get('anbieter')}, "
                          f"{g.get('typ')}), Zustand {g.get('zustand_text') or '?'}")
        for anbieter, text in (lox.get("ausfaelle") or {}).items():
            zeilen.append(f"[FEHL] Anbieter {anbieter} hat nicht geantwortet: {text}")
    else:
        zeilen.append("[INFO] Es hat noch kein Abruf stattgefunden")

    zeilen.append("")
    zeilen.append("Nicht geprueft, weil dafuer Entwicklerkonten und Geraete noetig sind:")
    zeilen.append("  - ob die Anmeldung bei den Anbietern gelingt")
    zeilen.append("  - ob die Feldnamen der Antworten zu der Zuordnung hier passen")
    zeilen.append("  - ob die schreibenden Befehle am Geraet die erwartete Wirkung haben")
    print("\n".join(zeilen))
    return 1 if fehler else 0


def anlage_gilt() -> bool:
    """Gilt die gefundene Wurzel als Anlage DIESES Aufrufs?

    Ja, wenn diese Datei in deren bin/plugins/<ordner> liegt (physisch
    verglichen) oder der Aufrufer Wurzel UND Ordner ausdruecklich nennt
    ($LBHOMEDIR und $LBPPLUGINDIR, und config/plugins/<ordner> ist dort
    eingerichtet - so ruft uninstall/uninstall). Sonst kommt der Aufruf aus
    einem ausgepackten Archiv oder einem Pruefordner.

    Bis 0.9.31 nahm ein Archiv unter einer echten Wurzel diese Wurzel und -
    weil der Ablageort dort "bin" heisst - den festen Namen weissware: der
    Selbsttest las Fassung und Einrichtung der Anlage und legte deren
    Protokollordner an, ein Dienst aus dem Archiv haette ihre Daten
    geschrieben und ihre Themen gesendet (in WSL gemessen,
    Pruefung-Weissware-0.9.32, Fall A1; Muster 3 der Nachlese, Vorbild
    Spotpreis-Tibber 0.9.19). Geprueft wird in main(), nicht beim Laden:
    Pruefwerkzeuge laden das Modul, um Tabellen und Fassung zu lesen.
    """
    try:
        if (LBHOME / "bin" / "plugins" / PNAME).resolve() == SELF:
            return True
    except OSError:
        pass
    h = os.environ.get("LBHOMEDIR") or ""
    p = (os.environ.get("LBPPLUGINDIR") or "").strip("/")
    if not h or not p or p != PNAME:
        return False
    try:
        return (Path(h).resolve() == LBHOME.resolve()
                and (LBHOME / "config" / "plugins" / PNAME).is_dir())
    except OSError:
        return False


def main() -> int:
    # Muster 3: aus einem Archiv heraus nichts an der Anlage (anlage_gilt()).
    # Als Erstes - vor dem Protokoll und vor --mqtt-leeren.
    if not anlage_gilt():
        text = ("%s ist nicht der bin-Ordner von '%s' unter %s, und LBHOMEDIR und "
                "LBPPLUGINDIR nennen die Anlage nicht beide. Der Aufruf kommt offenbar "
                "aus einem ausgepackten Archiv oder einem Pruefordner - es wurde nichts "
                "gelesen, angelegt oder gesendet. Abhilfe: aus <LoxBerry-Wurzel>/bin/"
                "plugins/<ordner> aufrufen oder LBHOMEDIR und LBPPLUGINDIR setzen."
                % (SELF, PNAME, LBHOME))
        if "--selbsttest" in sys.argv:
            print("[FEHL] " + text)
        else:
            sys.stderr.write("FEHLER: " + text + "\n")
        return 1
    # VOR log_einrichten(): --mqtt-leeren laeuft aus der Deinstallation, und
    # dort soll kein Protokollordner mehr entstehen (Fall U15; Vorbild
    # VolkswagenID, vw.py --mqtt-leeren).
    if "--mqtt-leeren" in sys.argv:
        return mqtt_leeren()
    log_einrichten()
    if "--selbsttest" in sys.argv:
        return selbsttest()
    if "--hc-anmelden" in sys.argv:
        return hc_anmeldung_starten()
    if "--hc-fertig" in sys.argv:
        return hc_anmeldung_abschliessen()
    if "--trockenlauf" in sys.argv:
        # Aufruf: --trockenlauf <aktion> <geraet> [programm]
        i = sys.argv.index("--trockenlauf")
        rest = sys.argv[i + 1:]
        if len(rest) < 2:
            print("[FEHL] Aufruf: --trockenlauf <aktion> <geraet> [programm]")
            return 1
        return trockenlauf(rest[0], rest[1], rest[2] if len(rest) > 2 else "")
    if "--miele-code" in sys.argv:
        # Bauliste C14 (02.10.2026): der Code kommt aus einer 0600-Datei im
        # Datenordner, die die Oberflaeche ablegt, und wird nach dem Lesen
        # geloescht. Bis 0.9.36 stand er als Argument in der Befehlszeile und
        # damit fuer jeden Systembenutzer in /proc/<pid>/cmdline
        # (weissware_agenten/code Befund 14, oberflaeche Befund 11).
        datei = PDATA / "miele_code"
        try:
            code = datei.read_text(encoding="utf-8").strip()
        except OSError:
            code = ""
        try:
            datei.unlink()
        except OSError:
            pass
        if not code:
            print("[FEHL] Es liegt kein Miele-Code bereit (%s)." % datei)
            return 1
        return miele_anmeldung_abschliessen(code)
    signal.signal(signal.SIGTERM, signal_behandeln)
    signal.signal(signal.SIGINT, signal_behandeln)
    try:
        return dienst(einmal="--einmal" in sys.argv)
    except KeyboardInterrupt:
        return 0
    except Exception as err:  # noqa: BLE001
        _LOG.error("Dienst abgebrochen: %s", fehlertext(err))
        # pause_bis=0: der Dienst bricht ab, er pausiert nicht. Ohne diese
        # Null bliebe eine Pause aus dem letzten Durchlauf stehen und der
        # Waechter liesse einen abgestuerzten Dienst liegen.
        zustand_schreiben(ok=0, fehler=fehlertext(err), pause_bis=0)
        return 1


if __name__ == "__main__":
    sys.exit(main())
