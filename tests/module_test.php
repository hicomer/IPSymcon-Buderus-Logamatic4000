<?php

declare(strict_types=1);

// Aufruf: php tests/module_test.php
// Prueft Logamatic4000/module.php ohne IP-Symcon: die benoetigten Kernel-Funktionen sind hier nachgebildet.

const KL_NOTIFY = 10203;
const KL_WARNING = 10204;
const KL_ERROR = 10206;

/** @var array<int, array{ident: string, value: mixed}> */
$GLOBALS['vars'] = [];

function IPS_GetChildrenIDs(int $id): array
{
    return $id === 1 ? array_keys($GLOBALS['vars']) : [];
}
function IPS_GetObject(int $id): array
{
    return ['ObjectIdent' => $GLOBALS['vars'][$id]['ident'], 'ObjectType' => 2];
}
function GetValue(int $id)
{
    return $GLOBALS['vars'][$id]['value'];
}
function SetValue(int $id, $value): void
{
    $GLOBALS['vars'][$id]['value'] = $value;
}
function IPS_SemaphoreEnter(string $name, int $ms): bool
{
    return true;
}
function IPS_SemaphoreLeave(string $name): void
{
}

class IPSModule
{
    protected int $InstanceID = 1;
    public array $properties = [];
    public array $attributes = [];
    public array $buffers = [];
    public array $log = [];

    protected function ReadPropertyBoolean(string $n): bool
    {
        return (bool) ($this->properties[$n] ?? false);
    }
    protected function ReadPropertyInteger(string $n): int
    {
        return (int) ($this->properties[$n] ?? 0);
    }
    protected function ReadAttributeString(string $n): string
    {
        return (string) ($this->attributes[$n] ?? '');
    }
    protected function WriteAttributeString(string $n, string $v): void
    {
        $this->attributes[$n] = $v;
    }
    protected function GetBuffer(string $n): string
    {
        return $this->buffers[$n] ?? '';
    }
    protected function SetBuffer(string $n, string $v): void
    {
        $this->buffers[$n] = $v;
    }
    protected function HasActiveParent(): bool
    {
        return true;
    }
    protected function SendDataToParent(string $json): void
    {
    }
    protected function SendDebug(string $a, string $b, int $c): void
    {
    }
    protected function LogMessage(string $msg, int $type): void
    {
        $this->log[] = [$type, $msg];
    }
}

require __DIR__ . '/../Logamatic4000/module.php';

function check(bool $ok, string $what): void
{
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        exit(1);
    }
}

/** Frische Instanz mit Warmwasser-Variablen; $version = [Vorkomma, Nachkomma] oder null (noch nicht gelesen). */
function instance(?array $version = [4, 17]): Logamatic4000
{
    $GLOBALS['vars'] = [
        10 => ['ident' => 'WW_Desinfektion', 'value' => false],
        11 => ['ident' => 'WW_DesinfTag', 'value' => 3],
        12 => ['ident' => 'Status', 'value' => ''],
    ];
    $m = new Logamatic4000();
    $m->properties = ['WW' => true, 'Address' => 0];
    if ($version !== null) {
        $m->attributes['Raw'] = json_encode([0x89 => [2 => $version[0], 3 => $version[1]]]);
    }
    return $m;
}

/** Parameter-Telegramme (0xB0) aller eingereihten Schreibauftraege als Hex. */
function frames(Logamatic4000 $m): array
{
    $st = json_decode($m->buffers['ST'] ?? '', true);
    if (!is_array($st)) {
        return [];
    }
    $jobs = array_merge($st['job'] === null ? [] : [$st['job']], $st['queue']);
    $out = [];
    foreach ($jobs as $job) {
        foreach ($job['steps'] as $step) {
            if (strncmp($step['p'], 'b0', 2) === 0) {
                $out[] = $step['p'];
            }
        }
    }
    return $out;
}

function warned(Logamatic4000 $m): bool
{
    return in_array(KL_WARNING, array_column($m->log, 0), true);
}

// Schalter liefert Bool
$m = instance();
$m->RequestAction('WW_Desinfektion', true);
check(frames($m) === ['b0000c00' . '650165656565'], 'Desinfektion ein (true) ergibt Schreibauftrag');
check($GLOBALS['vars'][10]['value'] === true, 'Variable steht danach auf ein');

$m->RequestAction('WW_Desinfektion', false);
check(in_array('b0000c00' . '650065656565', frames($m), true), 'Desinfektion aus (false) ergibt Schreibauftrag');
check($GLOBALS['vars'][10]['value'] === false, 'Variable steht danach auf aus');

// Abgelehnte Werte werden gemeldet
$m = instance();
$m->RequestAction('WW_Desinfektion', 'abc');
check(frames($m) === [] && warned($m), 'nicht numerischer Wert: kein Auftrag, Warnung im Log');

$write = new ReflectionMethod(Logamatic4000::class, 'WriteParam');
$write->setAccessible(true);
$m = instance();
check($write->invoke($m, 'Gibt_Es_Nicht', 1, 'Test') === false && warned($m), 'unbekannter Ident: Warnung im Log');

// Desinfektionstag "taeglich" erst ab Regelgeraeteversion 7.03
foreach ([[4, 17], [7, 2]] as $v) {
    $m = instance($v);
    $m->RequestAction('WW_DesinfTag', 7);
    check(frames($m) === [] && warned($m) && $GLOBALS['vars'][11]['value'] === 3, sprintf('taeglich bei Version %d.%02d abgelehnt', $v[0], $v[1]));
}
$m = instance([4, 17]);
$m->RequestAction('WW_DesinfTag', 4);
check(frames($m) === ['b0000c00' . '656565046565'], 'einzelner Wochentag bleibt bei 4.17 moeglich');
foreach ([[7, 3], [8, 0]] as $v) {
    $m = instance($v);
    $m->RequestAction('WW_DesinfTag', 7);
    check(frames($m) === ['b0000c00' . '656565076565'], sprintf('taeglich bei Version %d.%02d erlaubt', $v[0], $v[1]));
}
$m = instance(null);
$m->RequestAction('WW_DesinfTag', 7);
check(frames($m) === ['b0000c00' . '656565076565'] && warned($m), 'Version unbekannt: geschrieben, aber Hinweis im Log');

echo "alle Tests bestanden\n";
