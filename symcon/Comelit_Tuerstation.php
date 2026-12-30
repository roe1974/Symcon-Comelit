<?php
/*
 * Comelit Türstation – Klingelsignal und Türöffner über die ICONA-Bridge (Docker-Container „comelit-bridge“)
 * Ablage: Administration\Scripte\   Name: „Comelit Türstation“
 *
 * Die Bridge läuft auf derselben NAS und ist nur lokal erreichbar (127.0.0.1:8099). Sie kann nichts von sich
 * aus melden, deshalb fragt dieses Skript sie alle ABFRAGE Sekunden ab (GET /status).
 *
 * Variablen in der Kategorie „Stiegenhaus“ (wird angelegt, falls es sie nicht gibt):
 *   Haustür Klingel            – geht bei jedem Läuten auf ein und nach KLINGEL_DAUER Sekunden wieder auf aus
 *   Haustür letztes Klingeln   – Zeitpunkt
 *   Comelit Bridge verbunden   – aus, wenn die Bridge nicht antwortet oder keine Verbindung zum Monitor hat
 *                                (erst nach AB_FEHLERN Abfragen hintereinander, kurze Aussetzer zählen nicht)
 *   Haustür öffnen             – schaltbar, wirkt als Taster: öffnet die Haustür und springt wieder auf aus
 *
 * Einrichtung: einmal manuell „Ausführen“ → legt Kategorie, Variablen und den Timer an.
 * Schreibt nichts ins Symcon-Log.
 */

const BRIDGE        = 'http://127.0.0.1:8099';   // ICONA-Bridge auf der NAS
const TUER          = 'Schloss';                 // Name des Türöffners in der Bridge (siehe "doors" in /status)
const KATEGORIE     = 'Stiegenhaus';             // Kategorie auf oberster Ebene
const ABFRAGE       = 2;                         // Sekunden zwischen zwei Abfragen
const KLINGEL_DAUER = 10;                        // Sekunden, die „Haustür Klingel“ nach einem Läuten auf ein bleibt
const AB_FEHLERN    = 3;                         // so viele Abfragen hintereinander ohne Verbindung, bevor „verbunden“ auf aus geht
const MAX_ALTER     = 30;                        // Sekunden: ein älteres Läuten wird nicht mehr als neu gewertet

$SELF = $_IPS['SELF'];

// HTTP-Aufruf an die Bridge. Rückgabe: dekodiertes JSON oder null (Bridge nicht erreichbar / keine gültige Antwort).
if (!function_exists('comelit_http')) {
    function comelit_http(string $pfad, string $methode = 'GET', float $timeout = 1.5): ?array
    {
        $ctx = stream_context_create(['http' => ['method' => $methode, 'timeout' => $timeout, 'ignore_errors' => true, 'header' => "Connection: close\r\n"]]);
        $antwort = @file_get_contents(BRIDGE . $pfad, false, $ctx);
        if ($antwort === false) { return null; }
        $o = @json_decode($antwort, true);
        return is_array($o) ? $o : null;
    }
}

// Variable unter $parent suchen bzw. anlegen
function comelit_variable(int $parent, string $ident, string $name, int $typ, bool $versteckt = false, string $profil = '', int $position = 0): int
{
    $id = @IPS_GetObjectIDByIdent($ident, $parent);
    if ($id === false) {
        $id = IPS_CreateVariable($typ);
        IPS_SetParent($id, $parent);
        IPS_SetIdent($id, $ident);
        IPS_SetName($id, $name);
        IPS_SetHidden($id, $versteckt);
        IPS_SetPosition($id, $position);
        if ($profil !== '') { IPS_SetVariableCustomProfile($id, $profil); }
    }
    return $id;
}

// Kategorie „Stiegenhaus“; $anlegen = true legt sie bei Bedarf an. Rückgabe: ID oder 0
function comelit_kategorie(bool $anlegen): int
{
    $id = @IPS_GetObjectIDByName(KATEGORIE, 0);
    if ($id !== false && $id > 0) { return $id; }
    if (!$anlegen) { return 0; }
    $id = IPS_CreateCategory();
    IPS_SetParent($id, 0);
    IPS_SetName($id, KATEGORIE);
    return $id;
}

// Variable in der Kategorie suchen (ohne anzulegen). Rückgabe: ID oder 0
function comelit_var(int $kat, string $ident): int
{
    $id = $kat > 0 ? @IPS_GetObjectIDByIdent($ident, $kat) : false;
    return $id === false ? 0 : $id;
}

// Wert nur schreiben, wenn er sich ändert (hält die Variablen ruhig)
function comelit_setze(int $id, $wert): void
{
    if ($id > 0 && GetValue($id) !== $wert) { SetValue($id, $wert); }
}

// Merker (unsichtbar unter diesem Skript)
$mRing   = comelit_variable($SELF, 'ring_ts', 'Zuletzt gewertetes Läuten', 3, true);   // Zeitstempel der Bridge als Text
$mFehler = comelit_variable($SELF, 'fehler', 'Abfragen ohne Verbindung', 1, true);

// Bridge abfragen und Variablen nachführen. Rückgabe: Kurzbeschreibung für die manuelle Ausgabe.
function comelit_abfragen(int $kat, int $mRing, int $mFehler): string
{
    $vKlingel   = comelit_var($kat, 'comelit_klingel');
    $vZeit      = comelit_var($kat, 'comelit_klingel_zeit');
    $vVerbunden = comelit_var($kat, 'comelit_verbunden');
    if ($vKlingel === 0 || $vZeit === 0 || $vVerbunden === 0) { return 'Variablen fehlen – Skript einmal manuell ausführen'; }

    // Klingel nach KLINGEL_DAUER wieder auf aus
    if (GetValueBoolean($vKlingel) && time() - GetValueInteger($vZeit) >= KLINGEL_DAUER) { SetValueBoolean($vKlingel, false); }

    $s = comelit_http('/status');
    if ($s === null || empty($s['connected'])) {
        $n = GetValueInteger($mFehler) + 1;
        SetValueInteger($mFehler, min($n, 1000000));
        if ($n >= AB_FEHLERN) { comelit_setze($vVerbunden, false); }
        return $s === null ? 'Bridge antwortet nicht' : 'Bridge läuft, hat aber keine Verbindung zum Monitor';
    }
    if (GetValueInteger($mFehler) !== 0) { SetValueInteger($mFehler, 0); }
    comelit_setze($vVerbunden, true);

    // Neues Läuten? Die Bridge führt in last_ring.ts den Zeitpunkt des letzten Läutens.
    $ts  = $s['last_ring']['ts'] ?? null;
    $neu = is_numeric($ts) ? sprintf('%.3f', (float)$ts) : '';
    $alt = GetValueString($mRing);
    if ($neu !== '' && $neu !== $alt) {
        SetValueString($mRing, $neu);
        if (time() - (int)$ts <= MAX_ALTER) {             // frisches Läuten (kein alter Stand nach einem Neustart)
            SetValueInteger($vZeit, (int)$ts);
            SetValueBoolean($vKlingel, true);
            return 'Es hat geläutet';
        }
    }
    return 'Verbunden, Türöffner: ' . implode(', ', (array)($s['doors'] ?? []));
}

// Haustür öffnen. Rückgabe: true, wenn die Bridge den Befehl bestätigt hat.
function comelit_oeffnen(): bool
{
    $r = comelit_http('/door?name=' . rawurlencode(TUER), 'POST', 8.0);
    return is_array($r) && !empty($r['ok']);
}

$sender = $_IPS['SENDER'];

if ($sender === 'TimerEvent') {
    comelit_abfragen(comelit_kategorie(false), $mRing, $mFehler);
    return;
}

if ($sender === 'Execute') {
    // manuell: Kategorie, Variablen und Timer einrichten, aktuellen Stand anzeigen
    $kat = comelit_kategorie(true);
    comelit_variable($kat, 'comelit_klingel',      'Haustür Klingel',          0, false, '',               10);
    comelit_variable($kat, 'comelit_klingel_zeit', 'Haustür letztes Klingeln', 1, false, '~UnixTimestamp', 20);
    comelit_variable($kat, 'comelit_verbunden',    'Comelit Bridge verbunden', 0, false, '',               30);
    $vOeffnen = comelit_variable($kat, 'comelit_oeffnen', 'Haustür öffnen',    0, false, '~Switch',        40);
    IPS_SetVariableCustomAction($vOeffnen, $SELF);
    IPS_SetScriptTimer($SELF, ABFRAGE);
    echo 'Kategorie „' . KATEGORIE . "“ ($kat), Variablen und Timer (alle " . ABFRAGE . " s) eingerichtet.\n";
    echo comelit_abfragen($kat, $mRing, $mFehler) . "\n";
    return;
}

// Schaltaktion (Visualisierung, RequestAction, Dashboard): nur „Haustür öffnen“ mit Wert ein löst etwas aus
if (isset($_IPS['VARIABLE'], $_IPS['VALUE']) && $sender !== 'Variable') {
    $vid = (int)$_IPS['VARIABLE'];
    if ($vid === comelit_var(comelit_kategorie(false), 'comelit_oeffnen') && $_IPS['VALUE']) {
        SetValueBoolean($vid, true);
        $ok = comelit_oeffnen();
        SetValueBoolean($vid, false);
        if (!$ok) { echo 'Haustür: Öffnen fehlgeschlagen – Bridge nicht erreichbar oder Befehl abgelehnt.'; }   // Anzeige in der Visualisierung, kein Log
    }
}
