<?php

declare(strict_types=1);

/**
 * Ein MQTT-Paket, das während eines Modul-Updates ankommt, wird still verworfen.
 *
 * Anlass: Forum t/51854/489 (Slummi, 27.11.2026, Update über den Store unter Windows). Im Log stand
 *
 *   FlowHandler | Kann Daten nicht zur Instanz #11383 weiterleiten:
 *   Warning: Property CircuitName not found in …\ebusdMQTTDevice\module.php on line 446
 *   Fatal error: Uncaught TypeError: strtolower(): Argument #1 ($string) must be of type string, false given
 *   #1 …: ebusdMQTTDevice->ReceiveData('{"DataID":"{7F7...')
 *
 * Während des Updates sind die Eigenschaften der Instanz kurz nicht registriert. Der Kernel meldet
 * dann eine Warnung und liefert aus ReadPropertyString false statt eines Textes.
 *
 * Der Kernel-Stub kann das nicht nachstellen: Er wirft bei einer unbekannten Eigenschaft eine
 * Exception, und sein ReadPropertyString ist auf string typisiert. Deshalb läuft diese Prüfung auf
 * einer eigenen kleinen Attrappe, die sich wie der Kernel im Mitschnitt verhält (Warnung, dann false).
 * Jeder andere Kernel-Aufruf fehlt in der Attrappe mit Absicht: Ruft das Modul nach der fehlenden
 * Eigenschaft noch etwas auf, bricht der Test ab.
 *
 * Erwartet:
 *  - ReceiveData bricht nicht ab und liefert einen leeren Text.
 *  - Es entsteht keine Warnung (sonst stünde sie bei jedem Update im Log).
 *
 * Aufruf: php tests/check-receive-during-update.php
 */

class IPSModuleStrict
{
    protected int $InstanceID;

    /** @var list<string> gelesene Eigenschaften */
    public array $gelesen = [];

    public function __construct(int $InstanceID)
    {
        $this->InstanceID = $InstanceID;
    }

    /** wie der Kernel im Mitschnitt: Warnung, dann false */
    protected function ReadPropertyString(string $Name)
    {
        $this->gelesen[] = $Name;
        trigger_error(sprintf('Property %s not found', $Name), E_USER_WARNING);
        return false;
    }

    protected function ReadPropertyBoolean(string $Name)
    {
        $this->gelesen[] = $Name;
        trigger_error(sprintf('Property %s not found', $Name), E_USER_WARNING);
        return false;
    }
}

require_once dirname(__DIR__) . '/ebusdMQTTDevice/module.php';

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

/** @var list<string> Warnungen, die PHP anzeigen würde (ein mit @ unterdrückter Aufruf zählt nicht) */
$warnungen = [];
set_error_handler(static function (int $errno, string $errstr) use (&$warnungen): bool {
    if ((error_reporting() & $errno) !== 0) {
        $warnungen[] = $errstr;
    }
    return true;
});

/** Paket, wie es der MQTT Server weiterleitet */
function paket(string $topic, string $payload): string
{
    return json_encode([
        'DataID'  => '{7F7632D9-FA40-4F38-8DEA-C83CD4325A32}',
        'Topic'   => $topic,
        'Payload' => bin2hex($payload),
    ], JSON_THROW_ON_ERROR);
}

$pakete = [
    'ebusd/global/uptime' => '3600',
    'ebusd/hmu/State'     => '{"0": {"value": 0}}',
];

foreach ($pakete as $topic => $payload) {
    echo "Paket $topic, Eigenschaften nicht registriert:\n";
    $modul     = new ebusdMQTTDevice(11383);
    $warnungen = [];
    $ergebnis  = null;
    $abbruch   = null;
    try {
        $ergebnis = $modul->ReceiveData(paket($topic, $payload));
    } catch (Throwable $e) {
        $abbruch = get_class($e) . ': ' . $e->getMessage();
    }
    check($abbruch === null, 'ReceiveData bricht nicht ab' . ($abbruch === null ? '' : " ($abbruch)"));
    check($ergebnis === '', 'ReceiveData liefert einen leeren Text');
    check($warnungen === [], 'keine Warnung' . ($warnungen === [] ? '' : ' (' . implode(' | ', $warnungen) . ')'));
    check($modul->gelesen === ['CircuitName'], 'nach der fehlenden Eigenschaft liest das Modul nichts weiter (gelesen: ' . implode(', ', $modul->gelesen) . ')');
}

echo "\n$checks Prüfungen, $fails Fehler\n";
exit($fails === 0 ? 0 : 1);
