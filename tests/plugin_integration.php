<?php
declare(strict_types=1);

use BedrockVoiceChat\RelayConnection;
use BedrockVoiceChat\VoicePlugin;
use pocketmine\command\Command;
use pocketmine\player\Player;

require __DIR__ . '/pocketmine_fixture.php';
spl_autoload_register(static function(string $name) : void{
    if(str_starts_with($name, 'BedrockVoiceChat\\')){
        require dirname(__DIR__) . '/plugin/src/' . str_replace('\\', '/', $name) . '.php';
    }
});

function check(bool $ok, string $message) : void{
    if(!$ok) throw new RuntimeException($message);
}

function command(VoicePlugin $plugin, Player $player, string ...$args) : void{
    usleep(270000);
    $player->form = null;
    $plugin->onCommand($player, new Command(), 'voice', $args);
}

function form(Player $player, string $type) : array{
    $form = $player->form?->jsonSerialize();
    check(($form['type'] ?? null) === $type, "Expected $type for " . $player->getName() . ': ' . end($player->messages));
    return $form;
}

function submit(Player $player, mixed $values) : void{
    usleep(270000);
    $current = $player->form;
    $player->form = null;
    $current->handleResponse($player, $values);
}

function groupForm(VoicePlugin $plugin, Player $player, string $action, string $name, string $password) : void{
    command($plugin, $player, $action);
    $fields = form($player, 'custom_form')['content'];
    check(array_column($fields, 'type') === ['input', 'input'], "$action must request name and password");
    submit($player, [$name, $password]);
}

function volume(VoicePlugin $plugin, Player $listener, string $speaker, ?int $value = null) : int{
    command($plugin, $listener, 'volume', $speaker);
    $fields = form($listener, 'custom_form')['content'];
    check(count($fields) === 1 && $fields[0]['type'] === 'slider', 'Missing personal volume slider');
    check($fields[0]['min'] === 0 && $fields[0]['max'] === 200, 'Invalid volume range');
    $old = $fields[0]['default'];
    if($value !== null) submit($listener, [$value]);
    return (int) $old;
}

function server(string $path, bool $diagnostics = false) : VoicePlugin{
    $plugin = new VoicePlugin($path);
    if($diagnostics){
        $plugin->getConfig()->set('diagnostic-pairing', true);
        $plugin->getConfig()->set('relay-url', 'http://127.0.0.1');
    }
    foreach(['Edda','Ben','Cai','Guest'] as $n => $name){
        $plugin->online[$name] = new Player($name, sprintf('00000000-0000-4000-8000-%012d', $n + 1), $name !== 'Guest', $n === 0);
    }
    $plugin->start();
    return $plugin;
}

$dir = sys_get_temp_dir() . '/bedrockvoice-' . bin2hex(random_bytes(10));
mkdir($dir, 0700);
mkdir($dir . '/a', 0700);
mkdir($dir . '/b', 0700);
try{
    $a = server($dir . '/a');
    $b = server($dir . '/b');
    $firstId = RelayConnection::load($dir . '/a')->id;
    check($firstId !== RelayConnection::load($dir . '/b')->id, 'Server identities must be independent');
    ['Edda' => $edda, 'Ben' => $ben, 'Cai' => $cai, 'Guest' => $guest] = $a->online;
    command($a, $guest, 'settings');
    check($guest->form === null && $guest->messages !== [], 'Guest received settings');
    command($a, $edda, 'settings');
    $menu = form($edda, 'form');
    check(count($menu['buttons']) >= 4 && $menu['content'] !== '', 'Settings lack controls or status');
    check(str_contains($menu['content'], 'Kein Mikrofonkanal'), 'Menu incorrectly implies working microphone audio');
    $buttons = array_column($menu['buttons'], 'text');
    $mute = array_search('Mikrofon stummschalten', $buttons, true);
    check(is_int($mute), 'Native mute button missing');
    submit($edda, $mute);
    check(str_contains((string) end($edda->tips), 'Mikrofon stumm'), 'Mute status missing from action bar');
    command($a, $edda, 'status');
    check(str_contains((string) end($edda->tips), 'Kein Mikrofonkanal'), 'Action bar did not report native microphone capability');
    command($a, $edda, 'deafen');
    command($a, $edda, 'mode', 'whisper');

    groupForm($a, $edda, 'create', 'Werkstatt', 'gruen');
    groupForm($a, $ben, 'join', 'Werkstatt', 'falsch');
    groupForm($a, $cai, 'join', 'Werkstatt', 'gruen');
    command($a, $edda, 'group');
    $roster = form($edda, 'form')['content'];
    check(str_contains($roster, 'Cai') && !str_contains($roster, 'Ben'), 'Group admitted incorrect members');
    groupForm($b, $b->online['Cai'], 'join', 'Werkstatt', 'gruen');
    command($b, $b->online['Cai'], 'group');
    check(!str_contains(form($b->online['Cai'], 'form')['content'], 'Edda'), 'Group crossed server boundary');
    command($a, $edda, 'invite', 'Ben');
    command($a, $ben, 'accept');
    command($a, $edda, 'group');
    check(str_contains(form($edda, 'form')['content'], 'Ben'), 'Invitation was not accepted');
    command($a, $ben, 'leave');
    command($a, $edda, 'group');
    check(!str_contains(form($edda, 'form')['content'], 'Ben'), 'Leaving did not remove member');
    check(volume($a, $edda, 'Ben', 35) === 100, 'Initial volume');
    volume($a, $edda, 'Ben');
    submit($edda, null);
    check(volume($a, $edda, 'Ben') === 35, 'Cancelling a slider reset its value');
    check(volume($a, $cai, 'Ben', 150) === 100, 'Listener volume leaked');
    check(volume($a, $edda, 'Ben') === 35 && volume($a, $cai, 'Ben') === 150, 'Listener levels overwritten');
    check(volume($b, $b->online['Edda'], 'Ben') === 100, 'Preferences leaked to second server');
    $a->stop();
    $a = server($dir . '/a');
    $edda = $a->online['Edda'];
    check(RelayConnection::load($dir . '/a')->id === $firstId, 'Identity changed after restart');
    check(volume($a, $edda, 'Ben') === 35, 'Personal volume lost after restart');
    command($a, $edda, 'settings');
    $status = form($edda, 'form')['content'];
    check(str_contains($status, 'Flüstern') && substr_count($status, 'stumm') >= 2, 'Mute, deafen or mode lost');
    command($b, $b->online['Edda'], 'settings');
    $other = form($b->online['Edda'], 'form')['content'];
    check(!str_contains($other, 'Flüstern') && !str_contains($other, 'stumm'), 'Status crossed server boundary');
    check($a->tasks === [] && $b->tasks === [] && $a->submitted === [] && $b->submitted === [], 'Default installation unexpectedly sent telemetry or polled a relay');
    $a->stop();
    $b->stop();
    $diagnostic = server($dir . '/a', true);
    $operator = $diagnostic->online['Edda'];
    $peer = $diagnostic->online['Ben'];
    command($diagnostic, $operator, 'settings');
    check(str_contains(form($operator, 'form')['content'], 'Kein aktueller Verbindungsstatus'), 'Stale relay reported as live');
    ($diagnostic->tasks[0]->task)();
    $job = array_pop($diagnostic->submitted);
    check($job !== null, 'Missing diagnostic sync task');
    $id = $operator->getUniqueId()->toString();
    $job->setResult(['connected' => [$id], 'speaking' => [$id]]);
    $job->onCompletion();
    command($diagnostic, $operator, 'settings');
    check(str_contains(form($operator, 'form')['content'], 'Audiodaten werden gesendet'), 'Speaking status missing');
    command($diagnostic, $peer, 'settings');
    check(str_contains(form($peer, 'form')['content'], 'Kein Mikrofonkanal'), 'Ordinary player saw diagnostic audio status');
    $diagnostic->stop();
    echo "PASS: native forms, guest access, group passwords and invites, local status and volume, two-server isolation, restart.\n";
}finally{
    foreach(['a','b'] as $part){
        foreach(new DirectoryIterator("$dir/$part") as $file){
            if($file->isFile()) unlink($file->getPathname());
        }
        rmdir("$dir/$part");
    }
    rmdir($dir);
}
