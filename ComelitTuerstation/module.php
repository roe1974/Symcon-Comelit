<?php

/*
 * Comelit Türstation 1.1 – Klingelsignal und Türöffner einer Comelit-Innenstelle (z. B. 6741W)
 *
 * Das Modul spricht nicht selbst mit dem Monitor, sondern mit der ICONA-Bridge, die als Docker-Container
 * daneben läuft (siehe Ordner docs/docker/ und README). Die Bridge kann nichts von sich aus melden, deshalb
 * fragt das Modul sie regelmäßig ab (GET /status) und öffnet die Tür mit POST /door.
 *
 * Schreibt nichts ins Symcon-Meldungslog, nur in die Debug-Ausgabe der Instanz.
 */
class ComelitTuerstation extends IPSModule
{
    private const AB_FEHLERN = 3;      // so viele Abfragen hintereinander ohne Verbindung, bevor „Bridge verbunden“ auf aus geht
    private const MAX_ALTER = 30;      // s: ein älteres Läuten wird nicht mehr als neu gewertet (z. B. nach einem Neustart)
    private const ENTRIEGELT = 5;      // s: so lange zeigt „Schloss“ nach dem Öffnen „entriegelt“, dann wieder „verriegelt“

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Active', true);
        $this->RegisterPropertyString('BridgeURL', 'http://127.0.0.1:8099');
        $this->RegisterPropertyString('Door', '');
        $this->RegisterPropertyInteger('Interval', 2);
        $this->RegisterPropertyInteger('RingDuration', 10);

        $this->RegisterTimer('PollTimer', 0, 'Comelit_Poll($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        parent::ApplyChanges();

        $this->RegisterVariableBoolean('Ring', 'Klingel', '', 10);
        $this->RegisterVariableInteger('LastRing', 'Letztes Klingeln', '~UnixTimestamp', 20);
        $this->RegisterVariableBoolean('Connected', 'Bridge verbunden', '', 30);
        $this->RegisterVariableBoolean('OpenDoor', 'Tür öffnen', '~Switch', 40);
        $this->EnableAction('OpenDoor');
        // Für HomeKit, Alexa & Co.: ein = verriegelt, aus = entriegelt. Entriegeln öffnet die Tür, danach verriegelt es sich selbst.
        $this->RegisterVariableBoolean('Lock', 'Schloss', '~Lock', 50);
        $this->EnableAction('Lock');

        $this->SetSummary($this->ReadPropertyString('BridgeURL'));

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;                                                  // weiter in MessageSink nach dem Start
        }

        $this->SetBuffer('Fehler', '0');
        $this->SetBuffer('Verriegeln', '0');
        $this->SetzeWert('Lock', true);                              // Grundstellung: verriegelt
        if (!$this->ReadPropertyBoolean('Active') || trim($this->ReadPropertyString('BridgeURL')) === '') {
            $this->SetTimerInterval('PollTimer', 0);
            $this->SetStatus(IS_INACTIVE);
            return;
        }
        $this->SetStatus(IS_ACTIVE);
        $this->SetTimerInterval('PollTimer', max(1, $this->ReadPropertyInteger('Interval')) * 1000);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
        }
    }

    // ------------------------------------------------------------------ Abfragen

    // Bridge abfragen und die Variablen nachführen (Timer; kann auch von Hand aufgerufen werden).
    // Rückgabe: Kurzbeschreibung des Stands.
    public function Poll()
    {
        if (!$this->ReadPropertyBoolean('Active') || IPS_GetKernelRunlevel() !== KR_READY) {
            return 'Die Instanz ist nicht aktiv.';
        }
        $sem = 'Comelit_Poll_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($sem, 100)) {
            return 'Es läuft gerade eine Abfrage.';
        }
        try {
            return $this->Auswerten($this->Anfrage('GET', '/status', 1500));
        } finally {
            IPS_SemaphoreLeave($sem);
        }
    }

    private function Auswerten(?array $s): string
    {
        // „Klingel“ nach der eingestellten Zeit wieder auf aus
        if ($this->GetValue('Ring') && time() - $this->GetValue('LastRing') >= max(2, $this->ReadPropertyInteger('RingDuration'))) {
            $this->SetValue('Ring', false);
        }

        // „Schloss“ nach dem Öffnen wieder auf verriegelt
        if (!$this->GetValue('Lock') && time() >= (int) $this->GetBuffer('Verriegeln')) {
            $this->SetValue('Lock', true);
        }

        if ($s === null || empty($s['connected'])) {
            // kurze Aussetzer (die Bridge meldet sich regelmäßig neu am Monitor an) zählen nicht
            $n = min((int) $this->GetBuffer('Fehler') + 1, 1000000);
            $this->SetBuffer('Fehler', (string) $n);
            if ($n === self::AB_FEHLERN) {                           // einmal je Störung, nicht bei jeder Abfrage
                $this->SendDebug('Bridge', $s === null ? 'antwortet nicht' : 'hat keine Verbindung zum Monitor', 0);
            }
            if ($n >= self::AB_FEHLERN) {
                $this->SetzeWert('Connected', false);
                $this->SetzeStatus($s === null ? 201 : 202);
            }
            return $s === null ? 'Die Bridge antwortet nicht.' : 'Die Bridge läuft, hat aber keine Verbindung zum Monitor.';
        }
        $this->SetBuffer('Fehler', '0');
        $this->SetzeWert('Connected', true);
        $this->SetzeStatus(IS_ACTIVE);

        // Neues Läuten? Die Bridge führt in last_ring.ts den Zeitpunkt des letzten Läutens.
        $ts = $s['last_ring']['ts'] ?? null;
        $neu = is_numeric($ts) ? sprintf('%.3f', (float) $ts) : '';
        if ($neu !== '' && $neu !== $this->GetBuffer('RingTs')) {
            $this->SetBuffer('RingTs', $neu);
            if (time() - (int) $ts <= self::MAX_ALTER) {
                $this->SendDebug('Klingel', 'Läuten von ' . ($s['last_ring']['entrance'] ?? '?'), 0);
                $this->SetValue('LastRing', (int) $ts);
                $this->SetValue('Ring', true);
                return 'Es hat geläutet.';
            }
        }
        return 'Verbunden. Türöffner laut Bridge: ' . implode(', ', array_map('strval', (array) ($s['doors'] ?? [])));
    }

    // ------------------------------------------------------------------ Schalten

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'OpenDoor' && $Value) {
            $this->OpenDoor();
        } elseif ($Ident === 'Lock') {
            if ($Value) {
                $this->SetzeWert('Lock', true);                      // verriegeln: nur die Anzeige, die Haustür fällt selbst ins Schloss
            } else {
                $this->OpenDoor();                                   // entriegeln = Tür öffnen
            }
        }
    }

    // Tür öffnen. „Tür öffnen“ wirkt als Taster: kurz ein, dann wieder aus. „Schloss“ zeigt danach für einige Sekunden
    // „entriegelt“. Rückgabe: true, wenn die Bridge bestätigt hat.
    public function OpenDoor()
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return false;
        }
        $tuer = trim($this->ReadPropertyString('Door'));
        $this->SetValue('OpenDoor', true);
        try {
            $r = $this->Anfrage('POST', '/door' . ($tuer === '' ? '' : '?name=' . rawurlencode($tuer)), 8000);
            $ok = is_array($r) && !empty($r['ok']);
            if ($ok) {
                $this->SetBuffer('Verriegeln', (string) (time() + self::ENTRIEGELT));
                $this->SetValue('Lock', false);
            } else {
                $this->SetzeWert('Lock', true);
            }
            $this->SendDebug('Tür öffnen', $ok ? 'bestätigt (' . ($r['door'] ?? '?') . ')' : 'fehlgeschlagen: ' . ($r['error'] ?? 'keine Antwort'), 0);
            return $ok;
        } finally {
            $this->SetValue('OpenDoor', false);
        }
    }

    // ------------------------------------------------------------------ Hilfen

    // Adresse als eigene Funktion, damit sie sich im Test umlenken lässt
    protected function BridgeUrl(): string
    {
        return rtrim(trim($this->ReadPropertyString('BridgeURL')), '/');
    }

    // Rückgabe: dekodiertes JSON oder null (nicht erreichbar / keine gültige Antwort)
    protected function Anfrage(string $methode, string $pfad, int $ms): ?array
    {
        $c = curl_init($this->BridgeUrl() . $pfad);
        curl_setopt_array($c, [
            CURLOPT_CUSTOMREQUEST     => $methode,
            CURLOPT_RETURNTRANSFER    => true,
            CURLOPT_TIMEOUT_MS        => $ms,
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_NOSIGNAL          => true,
        ]);
        $text = curl_exec($c);
        if ($text === false) {
            $this->SendDebug('Bridge', $methode . ' ' . $pfad . ': ' . curl_error($c), 0);
            return null;
        }
        $o = json_decode((string) $text, true);
        return is_array($o) ? $o : null;
    }

    // Nur schreiben, wenn sich der Wert ändert
    private function SetzeWert(string $ident, $wert): void
    {
        if ($this->GetValue($ident) !== $wert) {
            $this->SetValue($ident, $wert);
        }
    }

    private function SetzeStatus(int $status): void
    {
        if ($this->GetStatus() !== $status) {
            $this->SetStatus($status);
        }
    }
}
