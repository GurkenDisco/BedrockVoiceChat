# Eine Version veröffentlichen

Die Versionsnummer steht in `plugin/plugin.yml`. Bei einer neuen Version müssen das Feld `project-version` in der Plugin-Konfiguration, `cloud/package.json` und die beiden Projektversionen in `cloud/package-lock.json` ebenfalls aktualisiert werden. Das Feld `api` im Manifest bezeichnet die PocketMine-API und hat einen eigenen Versionszyklus.

Die Tabelle in `CHANGELOG.md` braucht eine Zeile mit Datum, Versionsnummer und Änderungen. Die `COMPATIBILITY.md` nennt die Version und die getesteten Serverkombinationen. Unter Linux lassen sich die Kernprüfungen lokal aus dem Projektverzeichnis ausführen.

```sh
python3 scripts/release-version.py
find plugin tests -name '*.php' -exec php -l {} \;
php tests/plugin_integration.php
(cd cloud && npm ci && npm test)
php -d phar.readonly=0 plugin/build.php build/BedrockVoiceChat.phar
(cd build && sha256sum BedrockVoiceChat.phar > SHA256SUMS)
```

Ein Push auf `main` mit erhöhter Pluginversion, der erste Push einer Version oder ein passender Git-Tag `vX.Y.Z` löst nach bestandenen Prüfungen die Veröffentlichung aus. Ein Pull Request durchläuft die Prüfungen mit Leserechten. Nur der Release-Job erhält `contents: write` über das temporäre GitHub-Token. Repository-Regeln müssen diesem Job das Anlegen von Release-Tags und GitHub-Releases erlauben.

Der Workflow bindet den Tag an den geprüften Commit. Anschließend lädt er die geprüfte PHAR und `SHA256SUMS` aus dem Build-Artefakt in einen Release-Entwurf. Erst nachdem ein erneuter Download beider Dateien denselben Inhalt ergeben hat, wird der Entwurf öffentlich. Ein erneuter Lauf prüft bereits vorhandene Dateien. Falls Tagziel oder Inhalte abweichen, endet der Lauf mit einem Fehler. Bei einem unterbrochenen Upload ergänzt der nächste Lauf im bestehenden Entwurf die fehlenden Dateien.

Operatoren können beide Release-Dateien in denselben Ordner herunterladen und dort `sha256sum --check SHA256SUMS` ausführen. Der stabile Cloudflare-Download bezieht die PHAR aus dem öffentlichen GitHub-Release. Für eine gewöhnliche Pluginversion benötigt der GitHub-Workflow dafür keine Cloudflare-Zugangsdaten.
