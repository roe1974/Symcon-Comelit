# Symcon-Comelit

Comelit 6741W (Mini Wi-Fi Innenstelle, Simplebus 2) in IP-Symcon einbinden: Klingelsignal und Türöffner, lokal und ohne Cloud.

> **Stand 30.12.2026:** Der Container läuft an einem 6741W (Firmware 2.1.0, Synology DSM 7). Getestet: Klingelsignal, Türöffner und Videostart beim Klingeln an der Bridge, Klingel und Türöffner über das Symcon-Modul (IP-Symcon 9.1).

## Wie es funktioniert

Der Monitor spricht im lokalen Netz das ICONA-Bridge-Protokoll (TCP-Port 64100). Dieses Projekt lässt dafür die [ICONA-Bridge von atomi23](https://github.com/atomi23/ha-comelit-icona-bridge) als eigenständigen Docker-Container laufen, ohne Home Assistant. Die Bridge hält die Verbindung zum Monitor und bietet eine kleine HTTP-Schnittstelle, die IP-Symcon abfragt.

```
Türstation ── Hausbus ── Monitor 6741W ── WLAN ── Bridge (Docker) ── HTTP ── IP-Symcon
```

| Schnittstelle der Bridge | Zweck |
|---|---|
| `GET /status`, `GET /events` | Verbindungsstatus und Klingel-Ereignisse |
| `POST /door` | Türöffner |
| `POST /start`, `POST /stop` | Livebild der Türstation starten und beenden |
| RTSP `rtsp://127.0.0.1:8557/intercom` | Videobild, z. B. für go2rtc |

## Voraussetzungen

- Comelit 6741W im WLAN, vom Docker-Host aus erreichbar (Ports 64100 und 8080)
- Passwort der Weboberfläche des Monitors (`http://<IP>:8080`) und dort die Funktion „Backup/Restore“
- Docker mit Compose auf dem Rechner, auf dem auch IP-Symcon läuft (z. B. Synology)

Geprüft an einem 6741W mit Firmware 2.1.0.

## Sicherheit

Die Schnittstelle der Bridge hat **kein Passwort**, und `POST /door` öffnet die Haustür. Deshalb gilt in diesem Projekt:

- Der Container läuft im Host-Netz, die Schnittstelle (8099) und RTSP (8557) lauschen aber nur auf `127.0.0.1`. Erreichbar sind sie damit nur für Programme auf demselben Rechner, etwa IP-Symcon im Host-Netz.
- Der Stand der Bridge ist im Dockerfile fest eingetragen (`ARG COMMIT`). Neuer Code kommt nur durch ein bewusstes Update dazu.
- Die echte Konfiguration `docs/docker/data/options.json` enthält den Token und steht in der `.gitignore`.

## Einrichtung

Alle Befehle im Ordner `docs/docker/` ausführen. (Der Ordner liegt unter `docs/`, weil IP-Symcon im Hauptverzeichnis eines Modul-Repositorys nur Modulordner zulässt.)

### 1. Image bauen

```
docker build -t comelit-bridge:a324b67 .
```

### 2. Token holen

Der Monitor kennt mehrere Benutzer (die Innenstelle selbst und jede gekoppelte App), jeder mit eigenem Token. Das Skript meldet sich an der Weboberfläche an, zieht ein Konfigurations-Backup, zeigt die Benutzer und schreibt den Token des gewählten Benutzers nach `data/options.json`. Der Token wird dabei nicht angezeigt.

```
./token-holen.sh 192.168.0.50
```

Teilt sich die Bridge einen Benutzer mit einem Handy, können sich Bridge und App gegenseitig aus der Verbindung werfen. Besser ist ein eigener Benutzer für die Bridge, zum Beispiel ein nicht mehr genutzter. Der Benutzer muss in der Weboberfläche unter `users.html` aktiv sein (Kästchen ganz links). „Reset activation“ verwirft den Token.

### 3. Starten

```
docker compose up -d
curl -s http://127.0.0.1:8099/status
```

`"connected": true` heißt, die Bridge ist am Monitor angemeldet.

## Update der Bridge

1. Im `Dockerfile` bei `ARG COMMIT=` den neuen Stand eintragen, in `compose.yaml` und beim Bauen das Image-Tag anpassen.
2. `docker compose up -d --build`

Der Bau bricht mit Fehler ab, wenn die Anpassung für `127.0.0.1` nicht mehr auf den neuen Code passt. Das Image wird lokal gebaut, Container-Verwaltungen zeigen dafür keine Updates an.

## IP-Symcon

Das Modul **Comelit Türstation** fragt die Bridge regelmäßig ab und führt vier Variablen:

| Variable | Bedeutung |
|---|---|
| Klingel | geht bei jedem Läuten auf ein und nach 10 Sekunden wieder auf aus |
| Letztes Klingeln | Zeitpunkt |
| Bridge verbunden | aus, wenn die Bridge nicht antwortet oder keine Verbindung zum Monitor hat (erst nach drei Abfragen in Folge) |
| Tür öffnen | schaltbar, wirkt als Taster |

Installation:

1. In IP-Symcon unter Kern-Instanzen das **Module Control** öffnen und diese Adresse hinzufügen: `https://github.com/roe1974/Symcon-Comelit`
2. Eine Instanz **Comelit Türstation** anlegen.
3. Im Formular der Instanz bei Bedarf anpassen: Adresse der Bridge (Standard `http://127.0.0.1:8099`), Name des Türöffners (leer = erster der Bridge), Abfrage-Intervall (Standard 2 s).

Voraussetzung: IP-Symcon erreicht die Bridge unter der eingestellten Adresse. Im Standard läuft es dafür auf demselben Rechner im Host-Netz.

Funktionen für eigene Skripte:

```php
Comelit_OpenDoor(12345);   // Tür öffnen, liefert true bei Erfolg
Comelit_Poll(12345);       // sofort abfragen, liefert den Stand als Text
```

Das Modul schreibt nichts ins Meldungslog, Einzelheiten stehen in der Debug-Ausgabe der Instanz.

## Herkunft und Lizenz

Die Bridge stammt von [atomi23/ha-comelit-icona-bridge](https://github.com/atomi23/ha-comelit-icona-bridge) (Apache-2.0) und baut auf mnestrud/comelit-man und nicolas-fricke/ha-component-comelit-intercom auf. Dieses Repository enthält ihren Code nicht, das Dockerfile lädt ihn beim Bau.

Die Dateien dieses Repositorys stehen unter der MIT-Lizenz, siehe `LICENSE`.

Inoffizielles Projekt, nicht mit Comelit verbunden. Das Protokoll ist nicht dokumentiert, ein Firmware-Update des Monitors kann die Anbindung brechen.
