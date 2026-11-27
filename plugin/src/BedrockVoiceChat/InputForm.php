<?php
declare(strict_types=1);

namespace BedrockVoiceChat;

use Closure;
use pocketmine\form\Form;
use pocketmine\player\Player;

final class InputForm implements Form{
    public function __construct(private string $title, private array $fields, private Closure $submit){}

    public function jsonSerialize() : array{
        return ['type' => 'custom_form', 'title' => $this->title, 'content' => $this->fields];
    }

    public function handleResponse(Player $player, $data) : void{
        if(is_array($data) && array_is_list($data) && count($data) === count($this->fields)){
            ($this->submit)($player, $data);
        }
    }
}
