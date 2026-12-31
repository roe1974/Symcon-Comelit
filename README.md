# Symcon-Comelit

Comelit-Innenstelle 6741W (Mini Wi-Fi, Simplebus 2) in IP-Symcon: **Klingelsignal und Türöffner**, lokal im eigenen Netz und ohne Cloud.

| | |
|---|---|
| Stand | Version 1.1, 30.12.2026 |
| Getestet mit | Comelit 6741W (Firmware 2.1.0), IP-Symcon 9.1 in Docker auf Synology DSM 7 |
| Mindestversion IP-Symcon | 8.0 eingetragen, unter 9.1 nicht getestet |

Inoffizielles Projekt, nicht mit Comelit verbunden.

## Was es kann

- **Klingel:** Eine Variable geht bei jedem Läuten an der Haustür auf ein und kurz danach wieder auf aus. Damit lassen sich Durchsagen, Benachrichtigungen oder Licht auslösen.
- **Türöffner:** Eine schaltbare Variable öffnet die Haustür, auch aus Skripten und Visualisierungen.
- **Status:** Eine Variable zeigt, ob die Verbindung zum Monitor steht.

Monitor und Comelit-App läuten und funktionieren daneben unverändert weiter.

Nicht enthalten: Videobild und Gegensprechen im Modul. Die Bridge stellt das Bild der Türstation aber als RTSP-Stream bereit (siehe unten).

## Wie es funktioniert

```
Türstation ── Hausbus ── Monitor 6741W ── WLAN ── Bridge (Docker) ── HTTP ── IP-Symcon
```

Der Monitor spricht im lokalen Netz das ICONA-Bridge-Protokoll (TCP-Port 64100). Das Projekt besteht aus zwei Teilen:

1. **Bridge:** die [ICONA-Bridge von atomi23](https://github.com/atomi23/ha-comelit-icona-bridge) als eigenständiger Docker-Container, ohne Home Assistant. Sie hält die Verbindung zum Monitor und bietet eine kleine HTTP-Schnittstelle.
2. **Modul „Comelit Türstation“** für IP-Symcon. Es fragt die Bridge alle 2 Sekunden ab und schickt den Befehl zum Öffnen.

## Voraussetzungen

- Comelit 6741W im WLAN, vom Docker-Host aus erreichbar (Ports 64100 und 8080)
- Passwort der Weboberfläche des Monitors (`http://<IP-des-Monitors>:8080`, Werkseinstellung oft `comelit` oder `admin`) und dort die Seite „Backup/Restore“
- Docker mit Compose, am einfachsten auf dem Rechner, auf dem auch IP-Symcon läuft

Andere Comelit-Innenstellen mit ICONA-Bridge (z. B. 6701W) sprechen dasselbe Protokoll, sind hier aber nicht getestet.

## Sicherheit

Die Schnittstelle der Bridge hat **kein Passwort**, und `POST /door` öffnet die Haustür. Deshalb gilt in diesem Projekt:

- Der Container läuft im Host-Netz, Schnittstelle (8099) und RTSP (8557) lauschen aber nur auf `127.0.0.1`. Erreichbar sind sie damit nur für Programme auf demselben Rechner.
- Der Stand der Bridge ist im Dockerfile fest eingetragen (`ARG COMMIT`). Neuer Code kommt nur durch ein bewusstes Update dazu.
- Die echte Konfiguration `data/options.json` enthält den Token des Monitors. Sie steht in der `.gitignore` und gehört nicht in ein öffentliches Repository.

## Teil 1: Bridge einrichten

Den Ordner `docs/docker/` dieses Repositorys auf den Docker-Host kopieren und alle Befehle dort als Root ausführen. (Der Ordner liegt unter `docs/`, weil IP-Symcon im Hauptverzeichnis eines Modul-Repositorys nur Modulordner zulässt.)

### 1. Image bauen

```
docker build -t comelit-bridge:a324b67 .
```

Der Bau lädt den Code der Bridge in einem festen Stand von GitHub.

### 2. Benutzer wählen und Token holen

Der Monitor kennt mehrere Benutzer: die Innenstelle selbst und jede gekoppelte App, jeder mit eigenem Token. Die Bridge braucht den Token eines dieser Benutzer.

```
bash token-holen.sh <IP-des-Monitors>
```

Das Skript meldet sich an der Weboberfläche an, legt ein Konfigurations-Backup an, zeigt die Benutzer mit Namen und schreibt den Token des gewählten Benutzers nach `data/options.json`. Der Token wird dabei nicht angezeigt. Die Datei wird nur für den Besitzer lesbar angelegt.

**Anderer Datenordner (optional):** Standard ist der Ordner `data` neben `compose.yaml`. Soll `options.json` woanders liegen, `.env.example` nach `.env` kopieren und dort `COMELIT_DATA=/absoluter/pfad` eintragen. `compose.yaml` und `token-holen.sh` verwenden beide diese Einstellung. Die `.env` gehört nicht zum Repository und bleibt bei Updates unberührt. Die Vorlage `options.example.json` sucht das Skript zuerst im Datenordner, dann in `data`. `bash token-holen.sh --pfad` zeigt, welcher Ordner gilt.

Welchen Benutzer nehmen:

- Am besten einen, dessen App nicht mehr verwendet wird. Teilt sich die Bridge einen Benutzer mit einem Handy, können sich Bridge und App gegenseitig aus der Verbindung werfen.
- Der Benutzer muss aktiv sein: Weboberfläche, Seite `users.html`, Kästchen ganz links in der Zeile.
- „Reset activation“ dort **nicht** anklicken, das verwirft den Token.

### 3. Starten und prüfen

```
docker compose up -d
curl -s http://127.0.0.1:8099/status
```

`"connected": true` heißt, die Bridge ist am Monitor angemeldet. Unter `"doors"` stehen die Namen der Türöffner.

Die Vorlage setzt `"log_level": "warning"`. Mit `"info"` schreibt die Bridge jede Abfrage des Symcon-Moduls ins Container-Log, bei 2 Sekunden Abstand rund 43.000 Zeilen am Tag. Bei `"warning"` bleiben am 6741W zwei Zeilen alle zwei Minuten für die Neuanmeldung am Monitor, mit `"error"` entfallen auch diese. Für die Fehlersuche vorübergehend auf `"info"` stellen und den Container neu starten.

### Schnittstelle der Bridge

| Aufruf | Zweck |
|---|---|
| `GET /status`, `GET /events` | Verbindungsstatus und Klingel-Ereignisse |
| `POST /door?name=<Name>` | Türöffner (ohne Namen: der erste) |
| `POST /start`, `POST /stop` | Livebild der Türstation starten und beenden |
| `rtsp://127.0.0.1:8557/intercom` | Videobild, z. B. als Quelle für go2rtc. Kein Dauerstream: Das Bild läuft nur nach `POST /start`. Soll die Bridge es auch bei jedem Läuten holen, in `data/options.json` `"auto_start_on_ring": true` setzen. Die Auflösung der Türstation ist niedrig. |

### IP-Symcon läuft auf einem anderen Rechner

Dann muss die Schnittstelle im Netz erreichbar sein. In `compose.yaml` beim Dienst ergänzen:

```yaml
    environment:
      - ICONA_API_BIND=0.0.0.0
```

Damit kann **jedes Gerät im Netz die Haustür öffnen**. Den Port 8099 deshalb per Firewall auf den Symcon-Rechner beschränken.

### Update der Bridge

1. Im `Dockerfile` bei `ARG COMMIT=` den neuen Stand eintragen und das Image-Tag in `compose.yaml` anpassen.
2. `docker compose up -d --build`

Der Bau bricht mit Fehler ab, wenn die Anpassung für `127.0.0.1` nicht mehr auf den neuen Code passt. Das Image wird lokal gebaut, Container-Verwaltungen zeigen dafür keine Updates an.

## Teil 2: Modul in IP-Symcon

1. Unter Kern-Instanzen das **Module Control** öffnen und diese Adresse hinzufügen: `https://github.com/roe1974/Symcon-Comelit`
2. Eine Instanz **Comelit Türstation** anlegen.
3. Im Formular auf **Jetzt abfragen** klicken. Erwartet wird `Verbunden. Türöffner laut Bridge: …`.

### Einstellungen

| Einstellung | Standard | Bedeutung |
|---|---|---|
| Aktiv | ein | Abfrage ein oder aus |
| Adresse der Bridge | `http://127.0.0.1:8099` | passt, wenn IP-Symcon auf demselben Rechner im Host-Netz läuft |
| Name des Türöffners | leer | leer = erster Türöffner der Bridge |
| Bridge abfragen alle | 2 s | bestimmt, wie schnell ein Läuten ankommt |
| „Klingel“ bleibt ein für | 10 s | danach geht die Variable wieder auf aus |

### Variablen

| Variable | Bedeutung |
|---|---|
| Klingel | geht bei jedem Läuten auf ein und nach der eingestellten Zeit wieder auf aus |
| Letztes Klingeln | Zeitpunkt des letzten Läutens |
| Bridge verbunden | aus, wenn die Bridge nicht antwortet oder keine Verbindung zum Monitor hat (erst nach drei Abfragen in Folge) |
| Tür öffnen | schaltbar, wirkt als Taster: öffnet und springt wieder auf aus |
| Schloss | ein = verriegelt, aus = entriegelt. Entriegeln öffnet die Tür, nach 5 Sekunden steht die Variable wieder auf verriegelt |

### Apple Home, Alexa und andere

Die Variable **Schloss** ist für Anbindungen gedacht, die ein Schloss mit Zustand erwarten. Mit dem Modul [Apple HomeKit](https://github.com/paresy/HomeKit) wird die Haustür so zu einem Schloss in der Home-App: In der HomeKit Bridge ein Gerät vom Typ „Schloss“ anlegen und als Variable „Schloss“ der Comelit-Instanz wählen.

### Funktionen für eigene Skripte

```php
Comelit_OpenDoor(12345);   // Tür öffnen, liefert true bei Erfolg
Comelit_Poll(12345);       // sofort abfragen, liefert den Stand als Text
```

Das Modul schreibt nichts ins Meldungslog. Läuten, Türöffnen und Störungen stehen in der Debug-Ausgabe der Instanz.

## Versionen

- **1.1:** Variable „Schloss“ für Apple Home und andere Anbindungen
- **1.0:** Erste Veröffentlichung

## Bekannte Einschränkungen

- Ein Läuten kommt mit bis zu 2 Sekunden Verzögerung an (Abfrage-Intervall).
- Die Bridge meldet sich im Leerlauf etwa alle zwei Minuten neu am Monitor an. Das dauert rund 0,3 Sekunden. Ein Läuten genau in diesem Moment könnte verloren gehen, beobachtet wurde das bisher nicht.
- Das Protokoll ist nicht dokumentiert. Ein Firmware-Update des Monitors kann die Anbindung brechen.
- Ein manuell gestartetes Livebild in einer Wohnanlage ist nicht getestet.

## Herkunft und Lizenz

Die Bridge stammt von [atomi23/ha-comelit-icona-bridge](https://github.com/atomi23/ha-comelit-icona-bridge) (Apache-2.0) und baut auf mnestrud/comelit-man und nicolas-fricke/ha-component-comelit-intercom auf. Dieses Repository enthält ihren Code nicht, das Dockerfile lädt ihn beim Bau.

Die Dateien dieses Repositorys stehen unter der MIT-Lizenz, siehe `LICENSE`.
