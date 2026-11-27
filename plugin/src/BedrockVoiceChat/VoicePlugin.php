<?php
declare(strict_types=1);

namespace BedrockVoiceChat;

use DomainException;
use pocketmine\command\Command;
use pocketmine\command\CommandSender;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\player\Player;
use pocketmine\plugin\PluginBase;
use pocketmine\scheduler\ClosureTask;
use pocketmine\utils\Config;
use RuntimeException;

final class VoicePlugin extends PluginBase implements Listener{
    private const DEFAULTS = ['mode' => 'normal', 'enabled' => true, 'muted' => false, 'deafened' => false, 'volumes' => []];
    private const MODES = ['whisper' => 'Flüstern', 'normal' => 'Normal', 'shout' => 'Schreien'];
    private array $ranges = [];
    private array $sessions = [];
    private array $nextAction = [];
    private Config $preferences;
    private Groups $groups;
    private RelayConnection $connection;
    private string $endpoint;
    private string $boot;
    private bool $diagnostics = false;
    private bool $syncPending = false;
    private float $lastPublish = 0.0;
    private float $retryAfter = 0.0;
    private float $statusTime = 0.0;
    private array $connected = [];
    private array $speaking = [];
    private array $previous = [];

    protected function onEnable() : void{
        $this->saveDefaultConfig();
        foreach(self::MODES as $mode => $label){
            $radius = $this->getConfig()->getNested('ranges.' . $mode);
            if(!is_numeric($radius) || !is_finite((float) $radius) || $radius <= 0 || $radius > 1024){
                throw new RuntimeException("Ungültige Hörweite für $label (zulässig: > 0 bis 1024 Blöcke).");
            }
            $this->ranges[$mode] = (float) $radius;
        }
        $this->connection = RelayConnection::load($this->getDataFolder());
        $this->endpoint = RelayConnection::endpoint((string) $this->getConfig()->get('relay-url', ''));
        $this->diagnostics = $this->getConfig()->get('diagnostic-pairing', false) === true && $this->endpoint !== '';
        $this->boot = bin2hex(random_bytes(16));
        $this->preferences = new Config($this->getDataFolder() . '/preferences.json', Config::JSON);
        $this->groups = new Groups();
        foreach($this->getServer()->getOnlinePlayers() as $player){
            $this->register($player);
        }
        $this->getServer()->getPluginManager()->registerEvents($this, $this);
        if($this->diagnostics){
            $this->getScheduler()->scheduleRepeatingTask(new ClosureTask(fn() => $this->publish()), 5);
        }
    }

    public function onJoin(PlayerJoinEvent $event) : void{
        $this->register($event->getPlayer());
    }

    public function onQuit(PlayerQuitEvent $event) : void{
        $id = $event->getPlayer()->getUniqueId()->toString();
        unset($this->sessions[$id], $this->nextAction[$id]);
        $this->groups->leave($id);
        $this->publish();
    }

    private function register(Player $player) : void{
        if(!$player->isAuthenticated() || $player->getXuid() === ''){
            return;
        }
        $id = $player->getUniqueId()->toString();
        $this->sessions[$id] = [
            'lease' => bin2hex(random_bytes(16)), 'code_hash' => null, 'code_expires' => 0
        ];
    }

    private function profile(string $id) : array{
        $stored = $this->preferences->get($id, []);
        return (is_array($stored) ? array_intersect_key($stored, self::DEFAULTS) : []) + self::DEFAULTS;
    }

    private function publish(bool $force = false) : bool{
        $now = microtime(true);
        if(!$this->diagnostics || $this->syncPending || $this->retryAfter > $now || $now - $this->lastPublish < 0.25){
            return false;
        }
        $players = [];
        if($this->sessions !== []){
            foreach($this->getServer()->getOnlinePlayers() as $player){
                $id = $player->getUniqueId()->toString();
                if(!isset($this->sessions[$id]) || !$player->hasPermission('bedrockvoicechat.use')){
                    continue;
                }
                if($this->sessions[$id]['code_expires'] <= $now){
                    $this->sessions[$id]['code_hash'] = null;
                    $this->sessions[$id]['code_expires'] = 0;
                }
                if(!$player->hasPermission('bedrockvoicechat.diagnostics') || count($players) >= 128){
                    continue;
                }
                $position = $player->getLocation();
                $players[$id] = $this->sessions[$id] + $this->profile($id) + [
                    'name' => $player->getName(), 'world' => $position->getWorld()->getFolderName(),
                    'x' => $position->x, 'y' => $position->y, 'z' => $position->z,
                    'yaw' => $position->getYaw(), 'group' => $this->groups->of($id)
                ];
            }
        }
        foreach($players as &$record){
            $record['volumes'] = (object) array_intersect_key($record['volumes'], $players);
        }
        unset($record);
        if($players === [] && $this->previous === []){
            return true;
        }
        if(!$force && $players == $this->previous && $now - $this->lastPublish < 1.0){
            return true;
        }
        $this->syncPending = true;
        $this->lastPublish = $now;
        $this->previous = $players;
        $snapshot = ['version' => 1, 'updated' => $now, 'boot' => $this->boot, 'ranges' => $this->ranges, 'players' => (object) $players];
        $this->getServer()->getAsyncPool()->submitTask($this->connection->sync($this->endpoint, $snapshot, function(?array $reply) : void{
            $this->syncPending = false;
            if(!$this->isEnabled()){
                return;
            }
            if($reply === null || isset($reply['error'])){
                $this->connected = $this->speaking = [];
                $this->retryAfter = microtime(true) + 3;
                if(($reply['error'] ?? null) === 409){
                    $this->getLogger()->warning('Serveridentität bereits aktiv. Prüfe parallel gestartete Kopien des Plugin-Datenordners.');
                }
                return;
            }
            $this->statusTime = microtime(true);
            $this->connected = array_flip(array_filter($reply['connected'], 'is_string'));
            $this->speaking = array_flip(array_filter($reply['speaking'], 'is_string'));
        }));
        return true;
    }

    public function onCommand(CommandSender $sender, Command $command, string $label, array $args) : bool{
        if(!$sender instanceof Player){
            $sender->sendMessage('Öffne /voice als Spieler im Spiel.');
            return true;
        }
        $this->run($sender, strtolower(array_shift($args) ?? ''), implode(' ', $args));
        return true;
    }

    private function run(Player $player, string $action, string $argument = '') : void{
        $id = $player->getUniqueId()->toString();
        if(!isset($this->sessions[$id]) || !$player->hasPermission('bedrockvoicechat.use')){
            $player->sendMessage('Sprachchat erfordert ein angemeldetes Xbox-Konto und die Sprachchat-Berechtigung.');
            return;
        }
        $now = microtime(true);
        if(($this->nextAction[$id] ?? 0) > $now){
            return;
        }
        $this->nextAction[$id] = $now + 0.25;
        $profile = $this->profile($id);
        try{
            switch($action){
                case '':
                case 'settings':
                    $this->showSettings($player, $profile);
                    return;
                case 'status':
                    $player->sendActionBarMessage('● ' . $this->audioStatus($player));
                    return;
                case 'volume':
                    $this->volume($player, $argument);
                    return;
                case 'pair':
                    if(!$this->diagnostics || !$player->hasPermission('bedrockvoicechat.diagnostics')){
                        throw new DomainException('Im Spiel steht kein Mikrofonkanal zur Verfügung.');
                    }
                    if(!$profile['enabled']){
                        throw new DomainException('Aktiviere den Sprachchat zuerst mit /voice on.');
                    }
                    $this->pair($player, $id);
                    return;
                case 'group':
                    $this->showGroup($player, $id);
                    return;
                case 'create':
                case 'join':
                    $this->groupForm($player, $action === 'create');
                    return;
                case 'invite':
                    if($argument === ''){
                        $this->chooseGuest($player);
                        return;
                    }
                    $guest = $this->getServer()->getPlayerExact($argument);
                    if($guest === null || !isset($this->sessions[$guest->getUniqueId()->toString()]) || !$guest->hasPermission('bedrockvoicechat.use')){
                        throw new DomainException('Dieser Spieler ist für Sprachchat nicht erreichbar.');
                    }
                    $this->groups->invite($id, $guest->getUniqueId()->toString(), time());
                    $guest->sendMessage($player->getName() . ' lädt dich in eine Sprachgruppe ein. /voice accept (60 Sekunden)');
                    $player->sendMessage('Einladung an ' . $guest->getName() . ' gesendet.');
                    return;
                case 'accept':
                    $this->groups->accept($id, time());
                    $player->sendMessage('Du bist jetzt Mitglied der Gruppe.');
                    break;
                case 'leave':
                    $this->groups->leave($id);
                    $player->sendMessage('Du hast die Gruppe verlassen.');
                    break;
                case 'mode':
                    $argument = strtolower($argument);
                    if(!isset(self::MODES[$argument])){
                        throw new DomainException('Verwendung: /voice mode whisper|normal|shout');
                    }
                    $profile['mode'] = $argument;
                    $this->saveProfile($player, $profile);
                    break;
                case 'mute':
                case 'unmute':
                    $profile['muted'] = $action === 'mute';
                    $this->saveProfile($player, $profile);
                    break;
                case 'deafen':
                case 'undeafen':
                    $profile['deafened'] = $action === 'deafen';
                    $this->saveProfile($player, $profile);
                    break;
                case 'on':
                case 'off':
                    $profile['enabled'] = $action === 'on';
                    if(!$profile['enabled']){
                        $this->sessions[$id] = ['lease' => bin2hex(random_bytes(16)), 'code_hash' => null, 'code_expires' => 0];
                    }
                    $this->saveProfile($player, $profile);
                    break;
                default:
                    throw new DomainException('Öffne /voice für die Einstellungen oder /voice group für deine Gruppe.');
            }
            $this->publish();
        }catch(DomainException $e){
            $player->sendMessage($e->getMessage());
        }
    }

    private function pair(Player $player, string $id) : void{
        $code = bin2hex(random_bytes(8));
        $this->sessions[$id] = [
            'lease' => bin2hex(random_bytes(16)), 'code_hash' => hash('sha256', $code), 'code_expires' => time() + 120
        ];
        $this->publish(true);
        $token = 'BV1.' . $this->connection->id . '.' . $code;
        $text = "Einmalcode für den Relaistest, 2 Minuten gültig.\n\n" . $token;
        $player->sendForm(new Menu('Diagnosekopplung', $text, ['Schließen'], static function() : void{}));
    }

    private function saveProfile(Player $player, array $profile) : void{
        $this->preferences->set($player->getUniqueId()->toString(), $profile);
        $this->preferences->save();
        $player->sendActionBarMessage('● ' . $this->summary($profile));
    }

    private function summary(array $profile) : string{
        return sprintf('Vorgaben: Voice %s · Mikrofon %s · Empfang %s · %s',
            $profile['enabled'] ? 'an' : 'aus', $profile['muted'] ? 'stumm' : 'an',
            $profile['deafened'] ? 'stumm' : 'an', self::MODES[$profile['mode']]
        );
    }

    private function audioStatus(Player $player) : string{
        $id = $player->getUniqueId()->toString();
        if(!$this->diagnostics || !$player->hasPermission('bedrockvoicechat.diagnostics')){
            return 'Spielaudio: Kein Mikrofonkanal in Bedrock verfügbar.';
        }
        if(microtime(true) - $this->statusTime > 5){
            return 'Relaydiagnose: Kein aktueller Verbindungsstatus.';
        }
        if(isset($this->speaking[$id])){
            return 'Relaydiagnose: Audiodaten werden gesendet.';
        }
        return isset($this->connected[$id]) ? 'Relaydiagnose: Verbunden.' : 'Relaydiagnose: Kein Audiogerät verbunden.';
    }

    private function groupForm(Player $player, bool $create) : void{
        $fields = [
            ['type' => 'input', 'text' => 'Gruppenname', 'placeholder' => 'Name eingeben'],
            ['type' => 'input', 'text' => $create ? 'Gruppenpasswort (leer lassen für Beitritt nur per Einladung)' : 'Gruppenpasswort',
                'placeholder' => 'Nur für diese Gruppe']
        ];
        $player->sendForm(new InputForm($create ? 'Gruppe erstellen' : 'Gruppe beitreten', $fields, function(Player $sender, array $values) use ($create) : void{
            $id = $sender->getUniqueId()->toString();
            if(!isset($this->sessions[$id]) || !$sender->hasPermission('bedrockvoicechat.use') || !is_string($values[0]) || !is_string($values[1])){
                return;
            }
            try{
                if($create){
                    $this->groups->create($id, $values[0], $values[1]);
                }else{
                    $this->groups->join($id, $values[0], $values[1]);
                }
                $this->showGroup($sender, $id);
                $this->publish();
            }catch(DomainException $e){
                $sender->sendMessage($e->getMessage());
            }
        }));
    }

    private function volume(Player $player, string $name) : void{
        if($name === ''){
            $actions = [];
            foreach($this->getServer()->getOnlinePlayers() as $other){
                if($other !== $player && isset($this->sessions[$other->getUniqueId()->toString()])){
                    $actions[$other->getName()] = ['volume', $other->getName()];
                }
            }
            if($actions === []){
                throw new DomainException('Zurzeit ist kein weiterer Spieler online.');
            }
            $this->menu($player, 'Spielerlautstärke', 'Wähle einen Spieler.', $actions);
            return;
        }
        $other = $this->getServer()->getPlayerExact($name);
        if($other === null || $other === $player || !isset($this->sessions[$other->getUniqueId()->toString()])){
            throw new DomainException('Dieser Spieler ist nicht verfügbar.');
        }
        $listener = $player->getUniqueId()->toString();
        $speaker = $other->getUniqueId()->toString();
        $level = (int) round(100 * ($this->profile($listener)['volumes'][$speaker] ?? 1));
        $fields = [['type' => 'slider', 'text' => 'Wiedergabe (%)', 'min' => 0, 'max' => 200, 'step' => 5, 'default' => $level]];
        $player->sendForm(new InputForm($other->getName(), $fields, function(Player $sender, array $values) use ($speaker, $listener) : void{
            if(!isset($this->sessions[$listener]) || !$sender->hasPermission('bedrockvoicechat.use') || (!is_float($values[0]) && !is_int($values[0]))){
                return;
            }
            $value = $values[0];
            if(!is_finite((float) $value) || $value < 0 || $value > 200){
                return;
            }
            $settings = $this->profile($listener);
            if($value == 100){
                unset($settings['volumes'][$speaker]);
            }else{
                $settings['volumes'][$speaker] = $value / 100;
            }
            $this->saveProfile($sender, $settings);
            $this->publish();
        }));
    }

    private function showSettings(Player $player, array $profile) : void{
        $actions = [
            'Audiostatus anzeigen' => ['status'], 'Private Gruppe' => ['group'], 'Spielerlautstärke' => ['volume'],
            ($profile['muted'] ? 'Mikrofon einschalten' : 'Mikrofon stummschalten') => [$profile['muted'] ? 'unmute' : 'mute'],
            ($profile['deafened'] ? 'Empfang einschalten' : 'Empfang stummschalten') => [$profile['deafened'] ? 'undeafen' : 'deafen'],
            ($profile['enabled'] ? 'Voice ausschalten' : 'Voice einschalten') => [$profile['enabled'] ? 'off' : 'on']
        ];
        foreach(self::MODES as $mode => $label){
            $actions[$label . ' · ' . $this->ranges[$mode] . ' Blöcke'] = ['mode', $mode];
        }
        if($this->diagnostics && $player->hasPermission('bedrockvoicechat.diagnostics')){
            $actions['Diagnosekopplung'] = ['pair'];
        }
        $this->menu($player, 'Bedrock Voice Chat', $this->summary($profile) . "\n" . $this->audioStatus($player), $actions);
    }

    private function showGroup(Player $player, string $id) : void{
        $group = $this->groups->of($id);
        if($group === null){
            $this->menu($player, 'Private Gruppe', 'Du bist keiner Gruppe zugeordnet.', [
                'Gruppe erstellen' => ['create'], 'Mit Passwort beitreten' => ['join'], 'Einladung annehmen' => ['accept']
            ]);
            return;
        }
        $names = [];
        foreach($this->getServer()->getOnlinePlayers() as $other){
            if($this->groups->of($other->getUniqueId()->toString()) === $group){
                $names[] = $other->getName();
            }
        }
        $this->menu($player, $this->groups->name($group), implode(', ', $names), [
            'Spieler einladen' => ['invite'], 'Gruppe verlassen' => ['leave']
        ]);
    }

    private function chooseGuest(Player $player) : void{
        $actions = [];
        foreach($this->getServer()->getOnlinePlayers() as $other){
            $id = $other->getUniqueId()->toString();
            if($other !== $player && isset($this->sessions[$id]) && $this->groups->of($id) === null && $other->hasPermission('bedrockvoicechat.use')){
                $actions[$other->getName()] = ['invite', $other->getName()];
            }
        }
        if($actions === []){
            throw new DomainException('Gerade ist kein Spieler zum Einladen verfügbar.');
        }
        $this->menu($player, 'Spieler einladen', '', $actions);
    }

    private function menu(Player $player, string $title, string $text, array $actions) : void{
        $commands = array_values($actions);
        $buttons = array_map('strval', array_keys($actions));
        $icons = [
            'group' => 'name_tag', 'volume' => 'record_cat', 'pair' => 'redstone_dust',
            'mute' => 'redstone_dust', 'unmute' => 'glowstone_dust', 'mode' => 'feather',
            'create' => 'book_writable', 'join' => 'book_normal', 'invite' => 'paper', 'accept' => 'emerald',
            'leave' => 'door_wood', 'off' => 'redstone_dust', 'on' => 'glowstone_dust',
            'deafen' => 'redstone_dust', 'undeafen' => 'glowstone_dust'
        ];
        $paths = array_map(static fn(array $command) => 'textures/items/' . ($icons[$command[0]] ?? 'paper'), $commands);
        $player->sendForm(new Menu($title, $text, $buttons, function(Player $sender, int $index) use ($commands) : void{
            $this->run($sender, ...$commands[$index]);
        }, $paths));
    }
}
