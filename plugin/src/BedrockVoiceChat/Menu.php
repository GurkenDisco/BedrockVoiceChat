<?php
declare(strict_types=1);

namespace BedrockVoiceChat;

use Closure;
use pocketmine\form\Form;
use pocketmine\player\Player;

final class Menu implements Form{
    public function __construct(
        private string $title,
        private string $content,
        private array $buttons,
        private Closure $select,
        private array $icons = []
    ){}

    public function jsonSerialize() : array{
        $buttons = [];
        foreach($this->buttons as $index => $text){
            $button = ['text' => $text];
            if(isset($this->icons[$index])){
                $button['image'] = ['type' => 'path', 'data' => $this->icons[$index]];
            }
            $buttons[] = $button;
        }
        return [
            'type' => 'form',
            'title' => $this->title,
            'content' => $this->content,
            'buttons' => $buttons
        ];
    }

    public function handleResponse(Player $player, $data) : void{
        if(is_int($data) && isset($this->buttons[$data])){
            ($this->select)($player, $data);
        }
    }
}
