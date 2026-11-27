# Bedrock Voice Chat

**Version 4.8.2 · Autor: GurkenDisco**

Mit `/voice` verwalten Bedrock-Spieler auf einem PocketMine-MP- oder Altay-Server ihre Gruppen, ihren Sprachmodus und die Lautstärke einzelner Mitspieler. Alle Bedienelemente erscheinen im Spiel. Spieler brauchen dafür keine zusätzliche Software.

**Die PHAR allein überträgt keine Sprache zwischen Spielern.** Die öffentliche Bedrock-Schnittstelle für unveränderte Clients auf Konsole, Handy und PC bietet dem Server keinen Mikrofonkanal. Push-to-Talk, Sprachaktivierung und hörbarer Umgebungschat sind deshalb im Spiel nicht verfügbar. Die Einstellungen und Gruppen lassen sich unabhängig davon verwenden. [Bedrock-Spieler-API](https://learn.microsoft.com/en-us/minecraft/creator/scriptapi/minecraft/server/player?view=minecraft-bedrock-stable)

## Auf dem Server installieren

1. Prüfe die Version der Serversoftware. [Getestete Versionen](COMPATIBILITY.md)
2. Lade die PHAR herunter. [BedrockVoiceChat.phar herunterladen](https://bedrock-voice-chat-relay.keysturm.workers.dev/downloads/BedrockVoiceChat.phar)
3. Stoppe den Minecraft-Server regulär, kopiere `BedrockVoiceChat.phar` nach `plugins/` und starte den Server wieder. In der Konsole zeigt `plugins` an, ob `BedrockVoiceChat` geladen wurde.
4. Melde dich im Spiel mit einem authentifizierten Xbox-Konto an und gib `/voice` ein. Die Berechtigung `bedrockvoicechat.use` ist standardmäßig für Spieler freigegeben.

Für die normale Installation genügt die PHAR. Sie öffnet keinen zusätzlichen Netzwerkport. Start und Stopp erfolgen mit dem Minecraft-Server.

## Bedienung im Spiel

| Befehl | Funktion |
| --- | --- |
| `/voice`, `/voice settings` | Menü für Einstellungen, Gruppen und persönliche Lautstärken öffnen |
| `/voice status` | Audiostatus in der Aktionsleiste anzeigen |
| `/voice mute`, `/voice unmute` | Eigene Mikrofoneinstellung auf stumm oder aktiv setzen |
| `/voice deafen`, `/voice undeafen` | Empfangseinstellung auf stumm oder aktiv setzen |
| `/voice off`, `/voice on` | Voice für das eigene Konto sperren oder freigeben |
| `/voice mode whisper`, `/voice mode normal`, `/voice mode shout` | Flüstern, normale Stimme oder Schreien wählen |
| `/voice volume`, `/voice volume <Spieler>` | Lautstärke für einen anderen Online-Spieler einstellen, von 0 bis 200 Prozent |
| `/voice group` | Eigene Gruppe und ihre Mitglieder anzeigen |
| `/voice create`, `/voice join` | Gruppe im Formular anlegen oder mit Name und Passwort beitreten |
| `/voice invite <Spieler>`, `/voice accept` | Online-Spieler einladen oder Einladung binnen 60 Sekunden annehmen |
| `/voice leave` | Gruppe verlassen |

Lege beim Erstellen einer Gruppe ein Passwort fest, wenn andere Spieler über `/voice join` beitreten dürfen. Bei leerem Passwort ist eine Einladung erforderlich. Mitglieder können weitere Spieler einladen. Wer den Server verlässt, verlässt auch die Gruppe. Sobald ihr letztes Mitglied geht, wird die Gruppe aufgelöst.

## Servereinstellungen

Beim ersten Start entsteht `plugin_data/BedrockVoiceChat/`. Die Datei `config.yml` enthält die drei Hörweiten in Blöcken. Voreingestellt sind 8 für `whisper`, 32 für `normal` und 64 für `shout`. Zulässig sind Werte größer als 0 bis einschließlich 1024. Änderungen gelten nach dem nächsten Serverstart.

Persönliche Lautstärken, Stummschaltungen, Sprachmodus und Freigabe speichert das Plugin in `preferences.json`. Diese Werte bleiben nach dem Neustart erhalten. Die Datei `identity.key` enthält das Geheimnis der jeweiligen Serverinstallation. Für einen zweiten, unabhängigen Server die PHAR separat installieren und den Datenordner dort neu erzeugen lassen.

Die Einstellung `diagnostic-pairing` ist standardmäßig ausgeschaltet. In diesem Zustand startet das Plugin keinen regelmäßigen Relay-Abgleich. Für einen gesonderten Transporttest kann ein Betreiber die Diagnose aktivieren. Nur Spieler mit `bedrockvoicechat.diagnostics` erhalten dann Zugang zur Diagnosekopplung. Der Abgleich läuft ausgehend per HTTPS. Das Relay verarbeitet Status, Position und Blickrichtung der berechtigten Teilnehmer. Der technische Test verwendet synthetische Daten. [Relay-Betrieb und Protokoll](cloud/README.md)

## Selbst prüfen

- **Menü und Rückmeldung.** Öffne `/voice`, schalte das Mikrofon stumm und prüfe die Meldung in der Aktionsleiste. Gib anschließend `/voice status` ein. Bei einem normalen Spieler meldet das Plugin den fehlenden Bedrock-Mikrofonkanal.
- **Gruppen.** Erstelle mit einem zweiten Spieler eine passwortgeschützte Gruppe. Prüfe den Beitritt mit falschem und anschließend mit richtigem Passwort. Unter `/voice group` stehen die aktuellen Mitglieder.
- **Lautstärke.** Stelle unter `/voice volume` für einen Mitspieler 35 Prozent ein. Öffne den Regler nach einem erneuten Login und kontrolliere den gespeicherten Wert. Jeder Zuhörer hat seine eigene Einstellung.
- **Der Befehl fehlt.** Prüfe die Startmeldung der PHAR und die Serverversion. Bei verweigertem Zugriff prüfe die Xbox-Anmeldung und `bedrockvoicechat.use`.

## Aus Quellen bauen

Für den Build wird PHP mit aktivierter Phar-Erweiterung benötigt. Im Projektverzeichnis ausführen.

```sh
php -d phar.readonly=0 plugin/build.php BedrockVoiceChat.phar
php tests/plugin_integration.php
```

Der PHP-Test verwendet die produktiven Plugin-Klassen mit simulierten PocketMine-Spielern und getrennten Datenverzeichnissen. Er prüft Formulare, Berechtigungen, Gruppen, individuelle Lautstärken und Statusanzeigen. [Versionsverlauf](CHANGELOG.md)
