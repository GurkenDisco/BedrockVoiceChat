<?php
declare(strict_types=1);

namespace pocketmine\command {
    interface CommandSender{}
    class Command{}
}

namespace pocketmine\event {
    interface Listener{}
}

namespace pocketmine\event\player {
    class PlayerJoinEvent{
        public function __construct(private \pocketmine\player\Player $player){}
        public function getPlayer(){ return $this->player; }
    }
    class PlayerQuitEvent extends PlayerJoinEvent{}
}

namespace pocketmine\form {
    interface Form extends \JsonSerializable{
        public function handleResponse(\pocketmine\player\Player $player, $data) : void;
    }
}

namespace pocketmine\scheduler {
    class ClosureTask{
        public function __construct(public \Closure $task){}
    }
    abstract class AsyncTask{
        private array $local = [];
        private mixed $result = null;
        public function storeLocal($key, $value){ $this->local[$key] = $value; }
        public function fetchLocal($key){ return $this->local[$key]; }
        public function setResult($value){ $this->result = $value; }
        public function getResult(){ return $this->result; }
    }
}

namespace pocketmine\utils {
    class Config{
        public const JSON = 1;
        private array $data;
        public function __construct(private string $file = '', int $format = 1, array $initial = []){
            $this->data = is_file($file) ? json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR) : $initial;
        }
        public function get(string $key, mixed $default = null) : mixed{ return $this->data[$key] ?? $default; }
        public function getNested(string $key, mixed $default = null) : mixed{
            $value = $this->data;
            foreach(explode('.', $key) as $segment){
                $value = $value[$segment] ?? $default;
            }
            return $value;
        }
        public function set(string $key, mixed $value) : void{ $this->data[$key] = $value; }
        public function save() : void{ file_put_contents($this->file, json_encode($this->data, JSON_THROW_ON_ERROR)); }
    }
}

namespace pocketmine\player {
    class Player implements \pocketmine\command\CommandSender{
        public ?\pocketmine\form\Form $form = null;
        public array $messages = [];
        public array $tips = [];
        public int $x = 0, $y = 64, $z = 0;
        public function __construct(private string $name, private string $uuid, private bool $authenticated = true, private bool $operator = false){}
        public function isAuthenticated(){ return $this->authenticated; }
        public function isConnected(){ return true; }
        public function getXuid(){ return $this->authenticated ? '1' : ''; }
        public function hasPermission(string $node){ return $node === 'bedrockvoicechat.use' || ($this->operator && $node === 'bedrockvoicechat.diagnostics'); }
        public function getName(){ return $this->name; }
        public function getUniqueId(){ return $this; }
        public function toString(){ return $this->uuid; }
        public function getLocation(){ return $this; }
        public function getYaw(){ return 0; }
        public function getWorld(){ return $this; }
        public function getFolderName(){ return 'world'; }
        public function sendForm($form){ $this->form = $form; }
        public function sendMessage(string $message){ $this->messages[] = $message; }
        public function sendActionBarMessage(string $message){ $this->tips[] = $message; }
        public function sendTip(string $message){ $this->tips[] = $message; }
    }
}

namespace pocketmine\plugin {
    class PluginBase{
        public array $online = [];
        public array $tasks = [];
        public array $submitted = [];
        public array $log = [];
        private \pocketmine\utils\Config $settings;
        public function __construct(private string $folder){
            $this->settings = new \pocketmine\utils\Config('', 1, [
                'ranges' => ['normal' => 32, 'whisper' => 8, 'shout' => 64],
                'relay-url' => '', 'diagnostic-pairing' => false
            ]);
        }
        public function getDataFolder(){ return $this->folder . DIRECTORY_SEPARATOR; }
        public function getConfig(){ return $this->settings; }
        public function getServer(){ return $this; }
        public function getScheduler(){ return $this; }
        public function getAsyncPool(){ return $this; }
        public function submitTask($task){ $this->submitted[] = $task; }
        public function getLogger(){ return $this; }
        public function info($message){ $this->log[] = $message; }
        public function warning($message){ $this->log[] = $message; }
        public function error($message){ throw new \RuntimeException($message); }
        public function getPluginManager(){ return $this; }
        public function getOnlinePlayers(){ return $this->online; }
        public function getPlayerExact(string $name){
            foreach($this->online as $player){
                if($player->getName() === $name) return $player;
            }
            return null;
        }
        public function registerEvents($listener, $plugin){}
        public function scheduleRepeatingTask($task, $interval){ $this->tasks[] = $task; }
        public function saveDefaultConfig(){}
        public function isEnabled(){ return true; }
        protected function onDisable() : void{}
        public function start(){ $this->onEnable(); }
        public function stop(){ $this->onDisable(); }
    }
}
