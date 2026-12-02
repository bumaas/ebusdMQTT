# ebusdMQTT — Projekt-Hinweise

Symcon-Modul zur Anbindung von [ebusd](https://github.com/john30/ebusd) (eBUS-Daemon für
Heizungs-/Lüftungs-/Solaranlagen, z. B. Vaillant) über den Symcon-eigenen MQTT Server.

## Struktur

- `ebusdMQTTDevice/module.php` — einziges Modul (`ebusdMQTTDevice extends IPSModuleStrict`);
  Prefix `EBM`, Parent ist der MQTT Server (TX-GUID `{043EA491-…}`)
- `libs/eBUS_MQTT_Helper.php` — Trait `ebusd2MQTTHelper`: eBUS-Datentyp-Definitionen,
  HTTP-Zugriff auf die ebusd-REST-Schnittstelle (`readURL`), Ident-/Label-Ableitung,
  Payload-Aufbau, Debug-Logging
- `ebusdMQTTDevice/form.json` — Konfigurationsformular; englische Captions dienen als
  Übersetzungsschlüssel
- `ebusdMQTTDevice/locale.json` — deutsche Übersetzungen (Schlüssel müssen exakt den
  form.json-Texten entsprechen; Prüfung: `php tests/check_locale.php`)
- `library.json` (Repo-Wurzel) — Version, Build, Datum (Build-Konvention siehe globale CLAUDE.md)

## Funktionsweise (Kurzfassung)

- Die Konfiguration (verfügbare Meldungen je Schaltkreis) wird per HTTP von der
  ebusd-REST-Schnittstelle gelesen (`ReadConfiguration` → `http://<Host>:<Port>/data/…`);
  der Anwender wählt in der Formularliste (`VariableList`-Attribut) die einzubindenden
  Meldungen und Poll-Prioritäten aus.
- Laufende Werte kommen per MQTT (`ebusd/<circuit>/<message>`) über `ReceiveData` herein;
  Schreiben geht per Publish auf `…/set`. Poll-Prioritäten werden ebenfalls per MQTT
  publiziert.
- Statusvariablen werden mit modernen Presentations angelegt
  (`VARIABLE_PRESENTATION_*`, siehe `RegisterVariablesOfMessage`); Min/Max/Digits/Suffix
  kommen aus den eBUS-Datentyp-Definitionen des Traits.
- Zwei Timer: `requestAllValues` (Update-Intervall) und `checkConnection`
  (Signal-Überwachung, Instanzstatus).

## Tests

- `php tests/check_locale.php` — Übersetzungs-Vollständigkeit (form.json, module.php,
  `libs/*.php`)
- `php tests/golden_regression.php` — Golden-File-Regressionstests der Verarbeitungskette
  (read/write-Ableitung, Formularliste, Variablen-Registrierung samt Presentations,
  Werte-Dekodierung, Publish-Payloads) auf Basis echter ebusd-REST-Fixtures
  (`tests/fixtures/`, Schaltkreise hmu = Wärmepumpe, 700 = Regler VRC700).
  Läuft ohne Netz auf dem Kernel-Stub (siehe unten). Bei **beabsichtigten**
  Verhaltensänderungen: `--update` und den Golden-Diff im Commit reviewen.
  Neue Fixtures einfangen: `http://<ebusd-host>:8081/data/<circuit>/?def&verbose&exact&write`.
- `php tests/check_presentations.php` — jede Darstellung im Quelltext setzt nur Parameter,
  die es in dieser Darstellung gibt (Symcon 9.1 validiert das selbst und wirft sonst
  Fehler); Parameterlisten aus `IPS_GetPresentation` vom 16.09.2026.
- `php tests/check_circuit_options.php` — Knöpfe „Ermittle Schaltkreisnamen" und „Lese
  Konfiguration aus": fragen die eingetippte Adresse ab und laufen ohne aktiven MQTT-Parent
  (Anlass Forum `t/51854/459`; Fixture `tests/fixtures/data_all.json`, echte
  `/data`-Antwort). Läuft ebenfalls auf dem Kernel-Stub.
- `php tests/check-status-log.php` — Instanzstatus und Log-Klartexte (MCP-Tauglichkeit,
  Regeln 3/4/16): eigener Code je Störung (205 nicht erreichbar, 206 kein Signal,
  207 kein Schaltkreis), genau eine Warnung je Wechsel in einen Fehler, eine Meldung bei
  Behebung, kein Rauschen bei gleichbleibendem Zustand (`applyStatus`). Die CI führt alle
  `tests/check-*.php` aus.
- `php tests/check-request-action.php` — RequestAction meldet jeden Fehlschlag per
  `trigger_error` und publiziert dann nichts (Regel 8): Wert außerhalb Wertetabelle/Bereich,
  nur lesbar, Mehrfeld-Meldung (→ `EBM_publish`), unbekannter Ident, Parent inaktiv (interne
  Timer-Idents bleiben still). Dazu: Aktionen nur an schreibbaren Einfeld-Meldungen
  (`MaintainAction` bei der Registrierung) und `UpdateInterval` < 0 → Status 208. Bei `--update` der Golden-Dateien: Registrierung
  zeichnet `MaintainAction` statt `EnableAction` auf.
- `php tests/check-script-api.php` — Skript-API für alles hinter den Formular-Knöpfen
  (Regeln 5/7/9/15): `EBM_RunSelfTest` (Text, nachweislich ohne Wirkung), `EBM_FindMessages`
  (JSON, Suchfilter; `GetMessageList` ist als Kernel-Methode belegt), `EBM_UpdateConfiguration`,
  `EBM_SetMessageActive` (ausschalten lässt Variablen stehen), `EBM_ReadMessageValues`
  (höchstens 20 Meldungen). Knöpfe und Funktionen teilen sich die Logik
  (`ReadConfiguration` liefert bei Fehlschlag den Grund als Text).
- `php tests/check-hints-debug.php` — Regel 6: jede öffentliche Funktion hat genau einen
  unsichtbaren Formular-Hinweis (`visible: false`, am Ende von `actions`) mit Signatur und
  Rückgabetyp; Regel 1: sichtbares Label zu „Aktiv“/Poll-Priorität; Regel 10: keine
  Debug-Zeile ≥ 1000 Zeichen (auch nicht beim Empfang einer unbekannten Meldung), ein Publish = eine Zeile; Selbsttest behauptet bei Störung
  keine laufende Abfrage. **Neue öffentliche Funktion ⇒ Hinweis in `form.json` +
  `locale.json` nachtragen.** `actions[1]` (Liste) und `actions[2]` (Knöpfe) nicht
  verschieben — `GetConfigurationForm` greift per Index zu.
- `php tests/check-legacy.php` — Regel 14: schreibbare Zahlen ohne Wertetabelle bekommen
  einen Schieberegler nur bei ≤ 1000 Schritten im Typbereich (`MAX_SLIDER_STEPS`), sonst ein
  Eingabefeld mit Einheit (EXP ±3·10³⁸, UIN 0…65534 waren unbedienbar); der Selbsttest nennt
  Variablen ohne Meldung in der Konfiguration und gleich benannte Variablen, ohne etwas
  umzubenennen oder zu löschen. Erhebung am nuc 03.10.2026: die „Legacy-Darstellungen“ sind
  fast alle **eigene** Darstellungen des Anwenders (`EBM.*_my`) über moderner
  Modul-Darstellung — das Modul fasst `VariableCustomPresentation` nie an.
- `php tests/check-blindtest-findings.php` — Befunde des Blindtests vom 04.10.2026 (frischer
  Agent nur über MCP, Bericht `E:\Desktop\Smart Home\Eigenes\nuc\checks\2026-10-04_ebusdmqtt-blindtest-ergebnis.md`):
  Selbsttest prüft Eigenschaften vor der HTTP-Abfrage (`getPropertyError`, gemeinsam mit
  dem Instanzstatus) und sagt „noch kein Wert“ statt 01.01.1970; `EBM_SetMessageActive`
  fordert den Wert gleich an; unbekannte Meldung bei leerer Konfiguration kein Log, sonst
  eine Warnung je Meldung (Buffer `ReportedUnknownMessages`, beim Einlesen geleert);
  `EBM_FindMessages` mit `fields` (Typ, Einheit, `values`, `min`/`max` nur bei ≤ 1000
  Schritten, `variableID`), `EBM_ReadMessageValues` mit `lastUpdate`.
- `php tests/check-review-findings.php` — Befunde aus dem Code-Review vom 04.10.2026:
  leerer Schaltkreis bleibt bei jeder Verbindungsprüfung 207 (steht in `getPropertyError`,
  keine Abfrage von `/data/`); `EBM_FindMessages` meldet einen eBUS-Typ außerhalb der
  Typtabelle als `unknown` statt mit TypeError abzubrechen; ganzzahlige Typen ohne Divisor
  lehnen Kommazahlen ab; UCH reicht bis 254 (0xFF = Ersatzwert, ebusd-Wiki 4.3); Topics mit
  Unterpfad (`…/<msg>/set`, `…/get`) werden still übersprungen; `EBM_ReadMessageValues` prüft
  erst die Eigenschaften und bricht wie der Knopf „Lese aktuelle Werte“ bei der ersten fehlenden
  HTTP-Antwort mit Warnung ab (`getCurrentValueAndTime` liefert dann `null`, „antwortet ohne
  Wert“ dagegen `[null, 0]` — echter Mitschnitt `fixtures/value_700_errorhistory.json`);
  „Lese Konfiguration aus“ ist in jedem Status bedienbar (nur HTTP), die übrigen Knöpfe nur
  bei 102 (`GetConfigurationForm` und `SetStatus`). **Zeitstempel aus `VariableUpdated` nie
  ungeprüft formatieren** — 0 heißt „noch kein Wert“, nicht 01.01.1970 (Selbsttest, beide Stellen).
  „Verbindung funktioniert wieder“ (`applyStatus`) nur nach Betriebsstörungen 104/203/205/206/209,
  nicht nach Eingabe-/Einrichtungsfehlern 202/204/207/208.
- `php tests/check-mqtt-rueckweg.php` — Status 209, wenn ebusd per HTTP antwortet, per MQTT aber
  nichts zurückkommt (Verdacht aus der PN froema, Forum t/144582, 08.10.2026; dort war die Ursache am
  Ende der `SetValue`-Override, siehe unten, die Erkennung bleibt trotzdem sinnvoll). ebusd sendet
  `ebusd/global/uptime` alle ~15 s (`mqtthandler.cpp`), ein gescheitertes Lesen sendet nichts. 209
  heißt deshalb Stille: nichts von ebusd länger als `MQTT_SILENCE_LIMIT` (120 s); kam von diesem Ziel
  nie uptime (Topic ohne `%name`), gilt `max(120 s, 2 × Intervall)`, sonst spränge der Status. Buffer
  `MqttWatch` (Ziel und Beginn der Beobachtung, neu nach jeder anderen Störung und bei Zielwechsel),
  `LastMqttReceive`, `MqttUptimeTarget`. Uhr über `now()`, im Harness `$uhr`. Die Verbindungsprüfung
  läuft in 102 alle 60 s mit HTTP (vorher stand sie in 102 still) und setzt Timer nur bei Änderung
  (`setTimerIntervalIfChanged`): Ob `SetTimerInterval` mit gleichem Wert den Countdown neu startet,
  sagt die Doku nicht. 205/206 gehen vor 209 (Heizung aus = 206, uptime läuft weiter). In 209 läuft
  das Intervall weiter; das eigene Echo `…/get` zählt nicht als Meldung.
- `php tests/check-setvalue-update.php` — ein unveränderter Wert von ebusd rückt `VariableUpdated`
  vor, `VariableChanged` bleibt. Das Modul hat **keinen eigenen `SetValue`-Override** mehr: Der alte
  übersprang gleiche Werte, die Variablen sahen dann aus wie stehengeblieben (Anlass PN froema,
  t/144582, 08.10.2026; die Werte kamen per MQTT, sie änderten sich nur nicht).
- **Wertebereich eines Zahlenfeldes nur über `getValueRange()`** (Trait): Schreibprüfung,
  `EBM_FindMessages` und Darstellung nutzen dieselbe Berechnung; die Grenze
  `MAX_SLIDER_STEPS` wenden nur FindMessages und Darstellung an, die Schreibprüfung nie.
  `getPayload()` bekommt die Felddefinition von `getWritableMessage()`, dekodiert also nicht neu. **Die Typtabelle im Trait ist
  zugleich Schreibprüfung** — Grenzen dort aus dem ebusd-Wiki übernehmen, nicht schätzen.
- `php tests/check-circuit-case.php` — „Ermittle Schaltkreisnamen“ mit der neuen ebusd-Standardkonfiguration
  (ebus.github.io): Sie schreibt die gemeinsamen Schaltkreise groß (`Broadcast`, `Scan.08` neben ebusds eigenem
  `scan.08`), der Filter für global/broadcast/scan.* vergleicht deshalb klein. Fixture
  `fixtures/data_all_2026-10-27.json` (echte `/data`-Antwort, ebusd 26.1); erwartet 700, hmu, vwzio.
- `php tests/check-created-count.php` — „neu angelegt“ zählt nur Variablen, die es vorher nicht gab
  (`GetIDForIdent` vor `MaintainVariable`). Der Kernel 9.1 rust-796c023 liefert aus `MaintainVariable`
  auch für bestehende Variablen `true`, mit und ohne Darstellung (Doku: „ob die Variable erstellt
  wurde“); `RegisterVariable*` verhält sich korrekt (Testmodul am nuc, 27.10.2026). Harness-Schalter
  `maintainVariableImmerTrue` stellt das nach. Anlass: „79 Variablen neu angelegt“ bei 2 neuen.
- `php tests/check-presentation-subparams.php` — Einträge in `INTERVALS` (Wertanzeige) und `OPTIONS`
  (Wertanzeige, Aufzählung) setzen nur Felder, die `IPS_GetPresentation` kennt (Stand 27.10.2026,
  nuc). Anlass: 9.1 lehnte `ColorDisplay`/`ContentColorDisplay` in Intervallen und `Icon` in
  Aufzählungsoptionen ab („Entry in parameter INTERVALS includes unknown sub-parameters“), die neue
  Variable blieb ohne Darstellung. `check_presentations.php` sieht nur die oberste Ebene.
- `php tests/check-suffix.php` — jede Einheit im `SUFFIX` mit normalem Leerzeichen davor, auch `%`. Bis build 53
  stand vor `%` ein U+200B, weil Profile einen Suffix `%`/` %` als Anteil am Bereich darstellen (Gegenprobe nuc
  27.10.2026: Profil 0…255, Wert 128 → „50 %“). Darstellungen (Wertanzeige, Schieberegler, Werteingabe) rechnen
  nicht um („128 %“), das Modul legt nur noch Darstellungen an.
- `php tests/check-ebus-types.php` — die Typtabelle enthält jeden eingebauten Typ von ebusd 26.1
  außer IGN (Liste aus `src/lib/ebus/datatype.cpp`, Tag 26.1; bei neuen ebusd-Versionen dort
  nachsehen und Liste wie Tabelle nachziehen). Bereiche der Typen ohne Ersatzwert (`U1L` … `S4B`,
  ab ebusd 25.1) reichen bis zur Grenze; `U4L/U4B` wie `ULG` ohne Bereich. Ein Typ außerhalb der
  Tabelle: `getIPSVariableType()` liefert `null`, die Registrierung überspringt das Feld mit einer
  Warnung, `getFieldValues()` still (vorher `TypeError`, der Registrierung und Empfang abbrach).
- `php tests/check-receive-during-update.php` — ein MQTT-Paket, das während eines Modul-Updates ankommt,
  wird still verworfen. In diesem Fenster sind die Eigenschaften nicht registriert, der Kernel warnt
  („Property CircuitName not found“) und liefert aus `ReadPropertyString` `false`; `strtolower(false)`
  brach `ReceiveData` mit `TypeError` ab (Forum `t/51854/489`, Slummi, 27.11.2026, Store-Update unter
  Windows). Der Test läuft auf einer eigenen kleinen Attrappe statt auf dem Kernel-Stub, weil der Stub
  an der Stelle eine Exception wirft und `ReadPropertyString` auf `string` typisiert. Das `@` vor dem
  Lesen in `ReceiveData` ist Absicht, sonst stünde die Warnung bei jedem Update im Log.
- `php tests/check-http-aussetzer.php` — eine einzelne ausgebliebene HTTP-Antwort in der zyklischen Prüfung
  ändert weder Status noch Log noch den Abfrage-Timer, die Prüfung wiederholt sich nach 5 s
  (`HTTP_RETRY_SECONDS`); erst die zweite in Folge ist 205 (`HTTP_FAILURES_BEFORE_ERROR`, Buffer
  `HttpFailures`). Gilt in 102 und 209, auch für die Prüfung nach einer MQTT-Meldung in 209. „Übernehmen“
  meldet 205 sofort (`checkConnection()` ohne Argument). Anlass am nuc, 02.12.2026: über 200 Warnungen
  „ebusd antwortet nicht“ je Tag, jede nach 5 s aufgehoben, weil die Auflösung des Kurznamens gelegentlich
  über den 2 s `CURLOPT_CONNECTTIMEOUT` lag (curl „Resolving timed out“, 12 von 360 Abfragen; der volle
  Name mit Domäne löste in 1 ms auf). Jeder Aussetzer hielt zudem das Aktualisierungsintervall an und
  startete es neu. Fixture `fixtures/data_vwzio_2026-12-02.json` (echte Antwort auf `/data/vwzio`).
  Tests, die 205 aus dem Betrieb heraus brauchen, lassen den Timer zweimal laufen.
- **Kernel-Stub:** offizieller `symcon/SymconStubs` als Submodul `tests/stubs`, gepinnt auf
  `bf2950f` (nie `submodule update --remote`; nach dem Klonen `git submodule update --init`).
  `tests/harness.php` bindet das Modul daran (`neueInstanz()`), zeichnet
  `MaintainVariable`/`EnableAction`/`SetValue`/`SetStatus`/`LogMessage`/`SendDataToParent`
  auf und ersetzt die Außenverbindungen: HTTP (`readURL` → `$responses`) und den
  MQTT-Parent (`HasActiveParent` → `$parentActive`, `SendDataToParent` nur aufgezeichnet).

## Texte pflegen

Bei Änderungen an Formulartexten immer synchron halten:

1. `form.json` — englischer Text (zugleich Übersetzungsschlüssel)
2. `locale.json` — deutscher Text unter exakt diesem Schlüssel
3. `README.md` — falls die Stelle dort ebenfalls dokumentiert ist

CI (`.github/workflows/check.yml`, PHP 8.4) prüft PHP-Syntax, Code-Stil (php-cs-fixer
`--dry-run` gegen das Regelwerk im Submodul `.style` = `bumaas/SymconStylePHP`, gepinnt;
lokal per `modul_build.php`), JSON-Validität,
Übersetzungs-Vollständigkeit, Darstellungsparameter (`check_presentations.php`), die
Golden-Regressionstests und die Schaltkreis-Auswahl (`check_circuit_options.php`).

## Support-Kontext

Fehlerberichte kommen aus dem Symcon-Forum. Fixes gehen als Beta über `master` raus
(Store-Konvention siehe globale CLAUDE.md); Antworttexte fürs Forum auf Deutsch.
