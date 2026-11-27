# Kompatibilität

Die PHAR deklariert PocketMine-Plugin-API `5.0.0`. Für eine Verbindung muss der Minecraft-Client das Spielprotokoll der eingesetzten Serversoftware unterstützen. API-Version und Spielprotokoll sind getrennte Angaben.

| Plugin | Serversoftware | Serverversion | Bedrock-Version | Spielprotokoll | Prüfung |
| --- | --- | --- | --- | ---: | --- |
| 4.8.2 | PocketMine-MP | 5.44.3 | 1.26.30 | 1001 | PHAR beim Serverstart geladen |
| 4.8.2 | Altay | 5.45.2 | 1.26.60 | 2225 | PHAR beim Serverstart geladen |
| 4.8.2 | Altay | 5.45.3 | 1.26.60 | 2225 | PHAR beim Serverstart geladen |

Bedrock-Formulare und Statusanzeigen gehören zum Serverplugin. Die PHP-Integrationstests simulieren Spieler und prüfen deren Interaktionen. Ein erfolgreicher Serverstart belegt, dass die jeweilige Version die PHAR laden kann. Physische Konsolen, Mobilgeräte und Headsets waren nicht Teil dieser Prüfung.

Die öffentliche Bedrock-API bietet Zugriff auf benannte Sounds und Spielerpositionen. Eine Schnittstelle für das Streamen des Clientmikrofons durch ein PocketMine-Plugin ist dort nicht dokumentiert. Minecraft-Partys verwenden laut Mojang Textchat. Für normale Spieler steht deshalb auf allen Plattformen ausschließlich die Verwaltung im Spiel zur Verfügung. [Bedrock-Spieler-API](https://learn.microsoft.com/en-us/minecraft/creator/scriptapi/minecraft/server/player?view=minecraft-bedrock-stable) · [Mojangs Beschreibung der Minecraft-Partys](https://www.minecraft.net/en-us/updates/chaos-cubed-drop)
