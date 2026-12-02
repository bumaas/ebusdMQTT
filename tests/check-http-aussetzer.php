<?php

declare(strict_types=1);

/**
 * Eine einzelne ausgebliebene HTTP-Antwort von ebusd ist noch keine Störung.
 *
 * Anlass: Am nuc standen seit Wochen über 200 Warnungen je Tag im Log, „ebusd antwortet nicht unter
 * http://<Host>:8081/data/…“, jede nach 5 Sekunden wieder aufgehoben (02.12.2026). ebusd lief
 * die ganze Zeit und antwortete lokal in 5 ms. Der nuc brauchte nur gelegentlich über 2 Sekunden,
 * um den Namen aufzulösen (curl: „Resolving timed out after 2003 milliseconds“, 12 von 360
 * Abfragen), und readURL() liefert dann null. Jeder Aussetzer setzte den Status auf 205, schrieb
 * eine Warnung, hielt das Aktualisierungsintervall an und startete es danach neu.
 *
 * Erwartet:
 *  - Scheitert in 102 eine Prüfung des Timers, bleibt der Status, im Log steht nichts, der
 *    Abfrage-Timer läuft weiter. Die Prüfung wiederholt sich nach 5 Sekunden.
 *  - Antwortet ebusd dann, geht es im Minutentakt weiter, ohne „funktioniert wieder“.
 *  - Erst die zweite gescheiterte Prüfung in Folge ist 205, mit genau einer Warnung.
 *  - Eine gelungene Prüfung dazwischen setzt die Zählung zurück.
 *  - „Übernehmen“ wartet nicht: Wer eine falsche Adresse einträgt, sieht sofort 205.
 *  - Dasselbe in 209 (HTTP in Ordnung, MQTT still): ein Aussetzer kippt nicht auf 205.
 *
 * Fixture: fixtures/data_vwzio_2026-12-02.json, echte Antwort von ebusd 26.1 auf /data/vwzio.
 *
 * Aufruf: php tests/check-http-aussetzer.php
 */

require_once __DIR__ . '/harness.php';

$checks = 0;
$fails  = 0;

function check(bool $condition, string $label): void
{
    global $checks, $fails;
    $checks++;
    if ($condition) {
        echo "  ok    $label\n";
        return;
    }
    $fails++;
    echo "  FEHLER $label\n";
}

const HOST       = 'ebusd-pi'; // Kurzname ohne Domäne, wie am nuc
const STATUS_URL = 'http://' . HOST . ':8081/data/vwzio';
const T0         = 1_796_200_000;

function statusAntwort(): array
{
    return json_decode(file_get_contents(__DIR__ . '/fixtures/data_vwzio_2026-12-02.json'), true, 512, JSON_THROW_ON_ERROR);
}

/** Instanz in 102, Aktualisierungsintervall 5 Minuten wie die VWZIO-Instanz am nuc */
function instanz(): ebusdMQTTHarness
{
    $h               = neueInstanz();
    $h->uhr          = T0;
    $h->parentActive = true;
    $h->responses    = [STATUS_URL => statusAntwort()];
    $h->konfigurieren(['Host' => HOST, 'Port' => '8081', 'CircuitName' => 'vwzio', 'UpdateInterval' => 5]);
    $h->resetRecorded();
    return $h;
}

function status(ebusdMQTTHarness $h): int
{
    return IPS_GetInstance($h->id())['InstanceStatus'];
}

/** @return list<array{0: string, 1: int}> */
function logs(ebusdMQTTHarness $h): array
{
    return array_values(array_map(
        static fn(array $r): array => [$r[1], $r[2]],
        array_filter($h->recorded, static fn(array $r): bool => $r[0] === 'LogMessage')
    ));
}

/** Zeit vergeht, dann läuft die Verbindungsprüfung des Timers */
function nach(ebusdMQTTHarness $h, int $sekunden): void
{
    $h->uhr += $sekunden;
    $h->resetRecorded();
    $h->RequestAction('timerCheckConnection', '');
}

function ausfall(ebusdMQTTHarness $h): void
{
    $h->responses[STATUS_URL] = null; // wie readURL() nach „Resolving timed out“
}

function erreichbar(ebusdMQTTHarness $h): void
{
    $h->responses[STATUS_URL] = statusAntwort();
}

function timerMs(ebusdMQTTHarness $h, string $ident): int
{
    return $h->privat('GetTimerInterval', $ident);
}

/** @return list<array> SetTimerInterval-Aufrufe für einen Timer seit dem letzten resetRecorded() */
function timerGesetzt(ebusdMQTTHarness $h, string $ident): array
{
    return array_values(array_filter($h->recorded, static fn(array $r): bool => $r[0] === 'SetTimerInterval' && $r[1] === $ident));
}

function uptime(ebusdMQTTHarness $h): void
{
    $h->ReceiveData(json_encode([
        'DataID'  => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}',
        'Topic'   => 'ebusd/global/uptime',
        'Payload' => bin2hex((string)($h->uhr - T0 + 3600)),
    ], JSON_THROW_ON_ERROR));
}

echo "Ausgangslage:\n";
$h = instanz();
check(status($h) === IS_ACTIVE, 'Instanz steht auf 102 (ist ' . status($h) . ')');
check(timerMs($h, 'checkConnection') === 60_000 && timerMs($h, 'requestAllValues') === 300_000, 'Prüfung alle 60 s, Abfrage alle 5 min');

echo "Ein Aussetzer:\n";
ausfall($h);
nach($h, 60);
check(status($h) === IS_ACTIVE, 'Status bleibt 102 (ist ' . status($h) . ')');
check(logs($h) === [], 'kein Log-Eintrag (' . json_encode(logs($h), JSON_UNESCAPED_UNICODE) . ')');
check(timerGesetzt($h, 'requestAllValues') === [] && timerMs($h, 'requestAllValues') === 300_000, 'der Abfrage-Timer läuft unberührt weiter (' . json_encode(timerGesetzt($h, 'requestAllValues')) . ')');
check(timerMs($h, 'checkConnection') === 5_000, 'die Prüfung wiederholt sich nach 5 s (ist ' . timerMs($h, 'checkConnection') . ' ms)');

echo "Danach antwortet ebusd wieder:\n";
erreichbar($h);
nach($h, 5);
check(status($h) === IS_ACTIVE, 'Status 102');
check(logs($h) === [], 'keine Meldung „funktioniert wieder“ (' . json_encode(logs($h), JSON_UNESCAPED_UNICODE) . ')');
check(timerMs($h, 'checkConnection') === 60_000, 'die Prüfung läuft wieder im Minutentakt (ist ' . timerMs($h, 'checkConnection') . ' ms)');
check(timerGesetzt($h, 'requestAllValues') === [], 'der Abfrage-Timer wurde nicht neu gestartet');

echo "Aussetzer, Antwort, Aussetzer:\n";
ausfall($h);
nach($h, 60);
erreichbar($h);
nach($h, 5);
ausfall($h);
nach($h, 60);
check(status($h) === IS_ACTIVE && logs($h) === [], 'die Zählung beginnt nach einer Antwort neu: 102 ohne Log (ist ' . status($h) . ')');

echo "Zwei gescheiterte Prüfungen in Folge:\n";
nach($h, 5);
check(status($h) === 205, 'Status 205 (ist ' . status($h) . ')');
$l = logs($h);
check(count($l) === 1 && $l[0][1] === KL_WARNING && str_contains($l[0][0], STATUS_URL), 'genau eine Warnung mit der Adresse (' . json_encode($l, JSON_UNESCAPED_UNICODE) . ')');
check(timerMs($h, 'requestAllValues') === 0, 'in 205 ruht die Abfrage');
nach($h, 5);
check(status($h) === 205 && logs($h) === [], 'die Störung hält an: 205, kein weiterer Log-Eintrag');

echo "Behebung:\n";
erreichbar($h);
nach($h, 10);
check(status($h) === IS_ACTIVE, 'Status wieder 102');
$l = logs($h);
check(count($l) === 1 && $l[0][1] === KL_MESSAGE, 'genau eine Meldung zur Behebung (' . json_encode($l, JSON_UNESCAPED_UNICODE) . ')');
check(timerMs($h, 'checkConnection') === 60_000 && timerMs($h, 'requestAllValues') === 300_000, 'beide Timer laufen wieder');
ausfall($h);
nach($h, 60);
check(status($h) === IS_ACTIVE && logs($h) === [], 'nach der Behebung gilt wieder: ein Aussetzer ändert nichts');

echo "Übernehmen wartet nicht:\n";
$h = instanz();
ausfall($h);
$h->resetRecorded();
$h->ApplyChanges();
check(status($h) === 205, 'ebusd beim Übernehmen nicht erreichbar: sofort 205 (ist ' . status($h) . ')');
check(count(logs($h)) === 1, 'mit Warnung');

echo "Aussetzer, dann Übernehmen mit Antwort:\n";
$h = instanz();
ausfall($h);
nach($h, 60);
erreichbar($h);
$h->resetRecorded();
$h->ApplyChanges();
check(status($h) === IS_ACTIVE && timerMs($h, 'checkConnection') === 60_000, '102, Prüfung im Minutentakt (ist ' . timerMs($h, 'checkConnection') . ' ms)');
ausfall($h);
nach($h, 60);
check(status($h) === IS_ACTIVE && logs($h) === [], 'der nächste Aussetzer zählt wieder als erster');

echo "Aussetzer in 209:\n";
$h = instanz();
uptime($h);
nach($h, 121);
check(status($h) === 209, 'Ausgangslage: MQTT still, Status 209 (ist ' . status($h) . ')');
ausfall($h);
nach($h, 5);
check(status($h) === 209 && logs($h) === [], 'ein Aussetzer: 209 bleibt, kein Log (ist ' . status($h) . ')');
nach($h, 5);
check(status($h) === 205, 'zweite gescheiterte Prüfung in Folge: 205 (ist ' . status($h) . ')');

echo "\n$checks Prüfungen, $fails Fehler\n";
exit($fails === 0 ? 0 : 1);
